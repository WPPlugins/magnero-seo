<?php
/**
 * Keeps analysis and link facts current when a post is saved, unpublished, deleted or rebuilt by a builder.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis;

use Closure;
use MagneroSEO\Infrastructure\Queue\CronScheduler;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use Throwable;
use WP_Post;

/**
 * The re-analysis on save (ANA-07). An event only ASKS for work: it schedules one cron event for that post and that person (WordPress keeps one event per hook and arguments, so repeated
 * saves, and the several meta rows a builder writes after a save, make one run) and never reads or renders anything. The event runs in the background, reads the post as it is THEN (the
 * text, the builder's data, the policy), analyses it and scans its links, so a builder that saves its data after save_post is seen at its final state, not at the state of the first hook.
 *
 * Whose work it is. Rendering and analysing a page runs the code of blocks, shortcodes and builders, so a background run is never anonymous: the event carries the ID of the person
 * whose save (or whose request for an analysis) asked for it, taken from the request that asked, and a request with nobody signed in (a cron run, an import, a command without a user)
 * asks for nothing: the post is analysed by the queue, which a person with the site-work right starts. When the event runs, the person is looked at again: they must still exist and
 * still hold the content right and the right to edit that very post, and for an event that a listener asked for the policy must still allow an automatic analysis; the work is done
 * as that person through the same permission-checked door the screens use (Actions), and the current user is put back afterwards. A person who lost a right between the save and the
 * run gets no analysis. No other person (the cron user, an administrator, the author of the post) stands in for them.
 *
 * What asks for a run, each only while the policy allows an automatic analysis on save (the closure of the constructor, asked when the event happens AND when it runs, never at
 * registration), and each only with a person signed in:
 *
 *  - a save of a post of a supported type (revisions, autosaves and auto-drafts are ignored);
 *  - a change of the one post meta that the analysis depends on that is not the content: the product's own meta document, the featured image and the data and the markers of the
 *    builders (a fixed list, matched by the key on the hooks that WordPress fires for every meta row: nothing of the meta of a post is loaded and no other key does anything);
 *  - the save hooks of Elementor ("elementor/document/after_save" and "elementor/editor/after_save"), whose names are written from its public documentation and were not checked
 *    against its source; if they never fire, the meta rows above still ask. Divi has no hook here: its content and its marker are rows of the post, so they are seen by the
 *    first two.
 *
 * A save of keyphrases by a person asks for the run of that post whatever the policy says (the person asked), under the same rules.
 *
 * Link cleanup is not that work. A post that stops being published, or is deleted, must leave the incoming lists of its targets whatever the policy and whoever caused it: that is the
 * system keeping its own lists true. It reads and renders nothing (it only removes entries), carries no person, and when the post is public again by the time it runs it does nothing.
 * A run is the cron event of the post (not a second queue: the job queue stays the way to analyse the whole site); it is registered by AnalysisFactory::register_cron(), so that a run
 * that was asked for by a save of keyphrases does happen, while the listeners of this class are registered only by AnalysisFactory::register_events().
 *
 * Bounded and deferred. Every automatic ask is ONE single cron event for one post and one person, run about ten seconds later at the earliest and never in the request that asked; and one request asks for
 * at most MAX_AUTO_ASKS different posts (a bulk import, a migration or a script that saves thousands of posts in one request asks for the first ones and leaves the rest, which the job queue of the
 * content analysis, started by somebody with the site-work right, covers), so a request can never fill the cron table with the whole site. The same post asked again in the request (a save and the
 * meta rows a builder writes after it) is the same ask. Nothing is asked at all while the policy does not allow it, whatever calls schedule().
 *
 * Not covered, and said so: a change of a shared template, a global widget or a field that the output of a post depends on does not ask for a run of the posts that use it (no reverse
 * dependencies are kept and the whole site is never scanned for them), but it makes their results old when they are looked at (the dependency stamp of the provenance, see ContentSource).
 */
final class PostEvents {

	/**
	 * A person asked (saved keyphrases): the run needs the rights of that person.
	 */
	public const KIND_ASKED = 'asked';

	/**
	 * A listener asked while the policy allows it: the rights of the person and the policy are both asked again when the run starts.
	 */
	public const KIND_AUTO = 'auto';

	/**
	 * The system keeps its lists true: no person, no render.
	 */
	public const KIND_CLEAN = 'clean';

	/**
	 * Seconds between a request and the background run.
	 */
	private const DELAY = 10;

	/**
	 * Seconds before a run that found the queue lock held is tried again, and how many times that is done.
	 */
	private const RETRY_DELAY = 90;
	private const RETRIES     = 3;

	/**
	 * The most different posts (for one person each) one request asks an automatic run for (see the class comment).
	 */
	private const MAX_AUTO_ASKS = 25;

	/**
	 * The post meta (besides the product's own document) whose change asks for a run: the featured image, and the data and the markers of the builders.
	 */
	private const WATCHED = array( '_thumbnail_id', '_elementor_data', '_elementor_edit_mode', '_et_pb_use_builder' );

	/**
	 * The automatic asks this request already made, by post and person (an ask that is repeated in the request is not a new one and does not use the bound).
	 *
	 * @var array<string, bool>
	 */
	private array $asked = array();

	/**
	 * Creates the hooks.
	 *
	 * @param LinkService   $links   Scans a post, and takes a post out of the lists of its targets.
	 * @param ObjectSupport $support Supported post types.
	 * @param CronScheduler $cron    Schedules the event.
	 * @param string        $hook    Cron hook of the event (from StorageNames).
	 * @param Closure|null  $enabled Gives whether an automatic analysis on save is allowed now (the policy); asked when an event happens and when it runs. Null means allowed.
	 * @param Actions|null  $actions The permission-checked door the run works through, as the person of the event; null: nothing that renders or analyses is ever run (only link cleanup).
	 *
	 * @phpstan-param (Closure(): bool)|null $enabled
	 */
	public function __construct(
		private readonly LinkService $links,
		private readonly ObjectSupport $support,
		private readonly CronScheduler $cron,
		private readonly string $hook,
		private readonly ?Closure $enabled = null,
		private readonly ?Actions $actions = null,
	) {
	}

	/**
	 * Hooks the listeners (not the run: see register_run()). AnalysisFactory registers the same listeners through closures that build this object only when one of them is
	 * actually needed, so that a request that saves nothing builds nothing; this method is for a caller that has the object already. Use one way, not both.
	 */
	public function register(): void {
		add_action( 'save_post', array( $this, 'on_save' ), 20, 2 );
		add_action( 'transition_post_status', array( $this, 'on_transition' ), 20, 3 );
		add_action( 'before_delete_post', array( $this, 'on_delete' ), 10, 1 );
		add_action( 'added_post_meta', array( $this, 'on_meta' ), 20, 3 );
		add_action( 'updated_post_meta', array( $this, 'on_meta' ), 20, 3 );
		add_action( 'deleted_post_meta', array( $this, 'on_meta' ), 20, 3 );
		add_action( 'elementor/document/after_save', array( $this, 'on_document' ), 20, 1 );
		add_action( 'elementor/editor/after_save', array( $this, 'on_editor' ), 20, 1 );
	}

	/**
	 * Hooks the run of the event only (no listener): what a save of keyphrases that asked for an analysis needs, whatever the listeners do. The hook is registered once,
	 * by whoever calls this or by AnalysisFactory::register_cron(), never by both.
	 */
	public function register_run(): void {
		add_action( $this->hook, array( $this, 'run' ), 10, 4 );
	}

	/**
	 * Whether a post meta key is one whose change asks for a run (a pure check of the key, with no object: a closure that is hooked on every meta write asks it first, so that
	 * nothing is built for a key that does nothing).
	 *
	 * @param mixed $meta_key The meta key.
	 */
	public static function watches( mixed $meta_key ): bool {
		return is_string( $meta_key ) && ( MetaRepository::KEY === $meta_key || in_array( $meta_key, self::WATCHED, true ) );
	}

	/**
	 * Asks for the background run of a post: one event for the post and the person, however many times it is asked. A run of a kind that renders needs a person (a user ID above 0);
	 * without one nothing is scheduled and the answer is false. KIND_CLEAN carries no person.
	 *
	 * @param int    $post_id Post id.
	 * @param int    $actor   The person whose rights the run is made under (a user that exists when the event is made; 0 for KIND_CLEAN).
	 * @param string $kind    KIND_ASKED, KIND_AUTO or KIND_CLEAN.
	 * @return bool Whether the event is scheduled (now, or already waiting).
	 */
	public function schedule( int $post_id, int $actor = 0, string $kind = self::KIND_ASKED ): bool {
		if ( $post_id < 1 ) {
			return false;
		}

		if ( self::KIND_CLEAN === $kind ) {
			$actor = 0;
		} elseif ( $actor < 1 || ! in_array( $kind, array( self::KIND_ASKED, self::KIND_AUTO ), true ) ) {
			return false;
		}

		// An automatic run exists only while the policy allows it (whoever calls this), and only for a bounded number of different posts per request.
		if ( self::KIND_AUTO === $kind ) {
			if ( ! $this->allowed() ) {
				return false;
			}

			$slot = $post_id . ':' . $actor;

			if ( ! isset( $this->asked[ $slot ] ) ) {
				if ( count( $this->asked ) >= self::MAX_AUTO_ASKS ) {
					return false;
				}

				$this->asked[ $slot ] = true;
			}
		}

		return $this->cron->once( $this->hook, array( $post_id, $actor, $kind, 0 ), self::DELAY );
	}

	/**
	 * Asks for the background run of a saved post, for the person who saved it.
	 *
	 * @param int     $post_id Post id.
	 * @param WP_Post $post    The post.
	 */
	public function on_save( int $post_id, WP_Post $post ): void {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || 'auto-draft' === $post->post_status || ! $this->support->supports_post_type( (string) $post->post_type ) ) {
			return;
		}

		if ( $this->allowed() ) {
			$this->schedule( $post_id, get_current_user_id(), self::KIND_AUTO );
		}
	}

	/**
	 * Asks for the cleanup of a post that stops being published, so its links leave the lists of their targets. This is not an analysis on save: it is asked whatever the policy
	 * says and whoever caused it, because the lists of other posts depend on it, and it renders nothing.
	 *
	 * @param string  $new_status New status.
	 * @param string  $old_status Old status.
	 * @param WP_Post $post       The post.
	 */
	public function on_transition( string $new_status, string $old_status, WP_Post $post ): void {
		if ( 'publish' === $old_status && 'publish' !== $new_status && $this->support->supports_post_type( (string) $post->post_type ) ) {
			$this->schedule( (int) $post->ID, 0, self::KIND_CLEAN );
		}
	}

	/**
	 * Removes a post that is about to be deleted from the incoming lists of its targets.
	 *
	 * @param int $post_id Post id.
	 */
	public function on_delete( int $post_id ): void {
		$this->links->forget( $post_id );
	}

	/**
	 * Asks for the run of a post one of whose watched meta rows changed (added, updated or deleted). Only the key is looked at.
	 *
	 * @param mixed $meta_id   The ID of the meta row (not looked at).
	 * @param mixed $object_id The ID of the post.
	 * @param mixed $meta_key  The meta key.
	 */
	public function on_meta( mixed $meta_id = 0, mixed $object_id = 0, mixed $meta_key = '' ): void {
		if ( ! self::watches( $meta_key ) ) {
			return;
		}

		$this->ask( is_int( $object_id ) ? $object_id : 0 );
	}

	/**
	 * Asks for the run of the post of an Elementor document that was saved.
	 *
	 * @param mixed $document The document (an object with get_main_id()).
	 */
	public function on_document( mixed $document = null ): void {
		if ( is_object( $document ) && is_callable( array( $document, 'get_main_id' ) ) ) {
			$id = call_user_func( array( $document, 'get_main_id' ) );

			$this->ask( is_int( $id ) ? $id : 0 );
		}
	}

	/**
	 * Asks for the run of the post that the Elementor editor saved.
	 *
	 * @param mixed $post_id The post ID.
	 */
	public function on_editor( mixed $post_id = 0 ): void {
		$this->ask( is_int( $post_id ) ? $post_id : 0 );
	}

	/**
	 * The background run for one post.
	 *
	 * KIND_CLEAN (and an event of an older build, which carried a post ID only) is the system's cleanup: the post leaves the lists of its targets when it is gone or no longer analysed, and
	 * nothing is rendered. KIND_ASKED and KIND_AUTO are made as the person of the event, through Actions: the policy is asked again for KIND_AUTO, the right to work on that very post is
	 * asked again for the person (the current user is the person while the door answers), then the analysis (a result that is still current is left as it is) and the scan of the links
	 * are made. One of the two failing does not stop the other. A scan that finds the queue lock held is asked again later, a few times, as the same event.
	 *
	 * @param int    $post_id Post id.
	 * @param int    $actor   The person of the event, 0 for none.
	 * @param string $kind    The kind of the event.
	 * @param int    $attempt How many times the run was already put off.
	 */
	public function run( int $post_id, int $actor = 0, string $kind = self::KIND_CLEAN, int $attempt = 0 ): void {
		if ( $post_id < 1 ) {
			return;
		}

		if ( $actor < 1 || ! in_array( $kind, array( self::KIND_ASKED, self::KIND_AUTO ), true ) ) {
			$this->clean( $post_id );

			return;
		}

		if ( null === $this->actions || ( self::KIND_AUTO === $kind && ! $this->allowed() ) ) {
			return;
		}

		$actions = $this->actions;

		$this->as_user(
			$actor,
			function () use ( $actions, $post_id, $actor, $kind, $attempt ): void {
				$this->analyse( $actions, $post_id );

				try {
					$scan = $actions->scan_post( $post_id );
				} catch ( Throwable ) {
					// Whatever stopped is repeated by the next run of the post.
					return;
				}

				if ( LinkOutcome::FAILED === $scan->status && Actions::BUSY === $scan->reason && $attempt < self::RETRIES ) {
					$this->cron->once( $this->hook, array( $post_id, $actor, $kind, $attempt + 1 ), self::RETRY_DELAY );
				}
			}
		);
	}

	/**
	 * The analysis step of a run, through the door, for the current user. Whatever it throws is repeated by the next run of the post and never stops the scan that follows.
	 *
	 * @param Actions $actions The permission-checked door.
	 * @param int     $post_id Post id.
	 */
	private function analyse( Actions $actions, int $post_id ): void {
		try {
			$actions->analyze_post( $post_id, false );
		} catch ( Throwable ) {
			return;
		}
	}

	/**
	 * The system's cleanup of one post: a post that is gone or is no longer analysed leaves the lists of its targets. A post that is public is not touched and not rendered.
	 *
	 * @param int $post_id Post id.
	 */
	private function clean( int $post_id ): void {
		try {
			$post = get_post( $post_id );

			if ( ! $post instanceof WP_Post || null !== $this->links->ineligible( $post ) ) {
				$this->links->forget( $post_id );
			}
		} catch ( Throwable ) {
			// The lists are made true again by the next scan or cleanup of the post.
			return;
		}
	}

	/**
	 * Runs work as a person: the current user is the person while it runs and is put back afterwards, an error included.
	 *
	 * @param int     $user_id The person.
	 * @param Closure $work    The work; it receives nothing.
	 */
	private function as_user( int $user_id, Closure $work ): void {
		$previous = get_current_user_id();

		wp_set_current_user( $user_id );

		try {
			$work();
		} finally {
			wp_set_current_user( $previous );
		}
	}

	/**
	 * Asks for a run of a post of a supported type, for the person of this request, when the policy allows it. Nobody signed in, a revision, an auto-draft and a post that is not of a
	 * supported type ask for nothing.
	 *
	 * @param int $post_id Post id.
	 */
	private function ask( int $post_id ): void {
		if ( $post_id < 1 || ! $this->allowed() || false !== wp_is_post_revision( $post_id ) ) {
			return;
		}

		$type = get_post_type( $post_id );

		if ( is_string( $type ) && $this->support->supports_post_type( $type ) ) {
			$this->schedule( $post_id, get_current_user_id(), self::KIND_AUTO );
		}
	}

	/**
	 * Whether the policy allows an automatic analysis on save now.
	 */
	private function allowed(): bool {
		return null === $this->enabled || true === ( $this->enabled )();
	}
}
