<?php
/**
 * Notices the meaningful changes of published pages and hands their IDs to the intake.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\IndexNow;

use MagneroSEO\Domain\Commerce\ChangeFacts;
use MagneroSEO\Domain\Commerce\Dependency;
use MagneroSEO\Domain\IndexNow\Limits;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use Throwable;
use WP_Post;

/**
 * The event side of the module, hooked only while the module is on. At the moment of a save it does no query of its own and reads no row: the
 * actions it listens to hand it the post objects the save already holds (a revision or an autosave is told by the type of that object, a supported
 * type by the registered post types, and the switch comes from the autoloaded options cache), and a page is only noted when the change is one a search
 * engine can see (five callbacks are hooked: the status transition, the update, the document announcement, the commerce announcement and the flush):
 *
 *  - a page that became published (transition_post_status to "publish" from anything else);
 *  - a page that stayed published and whose title, text, excerpt, address (slug, parent, date) or password changed (post_updated: the page before
 *    and after are compared; a save that changed none of these notes nothing, so "no-op" saves and reads queue nothing);
 *  - a published page whose own SEO document changed (the product's announcement after a write that changed the normalised document; the announcement
 *    carries only the ID, so the only thing looked at is the object cache: a post whose row WordPress already holds and that is not published is not
 *    noted, and anything else is noted as it is: the judge reads the post when it judges it, and refuses what is not a published page of a supported
 *    type. No query is made for this.)
 *  - a product the shop module announced as changed (magneroseo_commerce_changed, fired at shutdown priority 5, before the flush at 20): a CANDIDATE
 *    only. The announcement says that data feeding a public fact (price, availability, brand, identifiers, variants, images) was written, not that a
 *    rendered value differs, so a repeated or unchanged write may note the product again; no before/after digest is kept or invented here. Only the
 *    post ID, the provider and the names of the facts are validated (nothing of the values, the orders or the customers is read); a valid event goes
 *    through the same path as the document announcement, so the cached-draft exclusion, the switches, the ID de-duplication and the buffer of the
 *    intake are the same, and a failure of that path never breaks the product save. This is the consumer connection only: the routing of the event to
 *    the right site of a multisite network, the first graph being off, a shutdown on the wrong site, the bounded or re-entrant collector, a failed flush
 *    that loses its buffer and an earlier listener that throws stay OPEN and are not claimed here.
 *
 * The IDs are collected in memory during the request (at most EVENT_BUFFER at a time) and handed to the intake once, at the end of the request, so an
 * import costs one write per EVENT_BUFFER pages. That is where the work is, and it is bounded: the intake judges the noted pages with the shared
 * indexing policy (one query for their post rows, one bounded read of their stored SEO documents per round, never the whole meta of a post; what
 * WordPress itself reads to build an address is its own), so a page that is a draft by then, noindex or redirected is never queued. Nothing here sends
 * anything and nothing scans the site. A failure of the intake never breaks the save.
 */
final class ChangeWatcher {

	/**
	 * The end of the name of the action the product fires after the SEO document of a post or a term was changed (the front is added where it is
	 * hooked, so that the register of owned names has no second spelling of it).
	 */
	private const DOCUMENT_WRITTEN = 'meta_written';

	/**
	 * The pages noted in this request, by ID.
	 *
	 * @var array<int, true>
	 */
	private array $buffer = array();

	/**
	 * Creates the watcher. Nothing is read here.
	 *
	 * @param ConfigStore   $config  The stored configuration (the options cache is enough: it is autoloaded).
	 * @param Intake        $intake  The intake.
	 * @param ObjectSupport $support The post types that carry Magnero SEO data.
	 */
	public function __construct(
		private readonly ConfigStore $config,
		private readonly Intake $intake,
		private readonly ObjectSupport $support,
	) {
	}

	/**
	 * Hooks the five callbacks (the status transition, the update, the document announcement, the commerce announcement and the flush).
	 */
	public function register(): void {
		add_action( 'transition_post_status', array( $this, 'on_transition' ), 10, 3 );
		add_action( 'post_updated', array( $this, 'on_updated' ), 10, 3 );
		add_action( 'magneroseo_' . self::DOCUMENT_WRITTEN, array( $this, 'on_document' ), 10, 2 );
		add_action( 'magneroseo_commerce_changed', array( $this, 'on_commerce' ), 10, 4 );
		add_action( 'shutdown', array( $this, 'flush' ), 20 );
	}

	/**
	 * A post changed status: a page that is published now and was not before is noted.
	 *
	 * @param mixed $new_status The new status.
	 * @param mixed $old_status The old status.
	 * @param mixed $post       The post.
	 */
	public function on_transition( mixed $new_status, mixed $old_status, mixed $post ): void {
		if ( 'publish' === $new_status && 'publish' !== $old_status && $post instanceof WP_Post ) {
			$this->note( (int) $post->ID, $post );
		}
	}

	/**
	 * A post was updated: a page that was and stays published is noted when something a search engine sees changed.
	 *
	 * @param mixed $post_id The ID of the post.
	 * @param mixed $after   The post as it is now.
	 * @param mixed $before  The post as it was.
	 */
	public function on_updated( mixed $post_id, mixed $after, mixed $before ): void {
		if ( ! $after instanceof WP_Post || ! $before instanceof WP_Post || 'publish' !== $after->post_status || 'publish' !== $before->post_status ) {
			return;
		}

		if ( self::changed( $before, $after ) ) {
			$this->note( (int) $after->ID, $after );
		}
	}

	/**
	 * The SEO document of an object was changed by the product.
	 *
	 * @param mixed $object_type "post" or "term".
	 * @param mixed $id          The ID.
	 */
	public function on_document( mixed $object_type, mixed $id ): void {
		if ( 'post' !== $object_type || ! is_int( $id ) || $id < 1 ) {
			return;
		}

		// The object cache only, never a query: a draft whose row is already at hand is not worth a judgement at the end of the request.
		$cached = wp_cache_get( $id, 'posts' );

		if ( is_object( $cached ) && isset( $cached->post_status ) && 'publish' !== $cached->post_status ) {
			return;
		}

		$this->note( $id, null );
	}

	/**
	 * The shop module announced that data feeding a public fact of a product was written. The product is only a candidate: nothing says that a rendered
	 * value changed. Input that is not a positive integer ID, a literal supported provider and an array (a list or not) of at most as many entries as there are facts with
	 * at least one of the fixed facts is left without a trace (no cache read, no configuration read); the origins are dropped unseen.
	 *
	 * @param mixed $post_id  The ID of the product post.
	 * @param mixed $provider The shop plugin id (Dependency::ids()).
	 * @param mixed $facts    The names of the facts that were fed (ChangeFacts::ALL).
	 * @param mixed $origins  What the announcement says about where the data came from; never inspected or stored.
	 */
	public function on_commerce( mixed $post_id = 0, mixed $provider = '', mixed $facts = array(), mixed $origins = array() ): void {
		unset( $origins );

		if ( ! is_int( $post_id ) || $post_id < 1 || ! is_string( $provider ) || ! in_array( $provider, Dependency::ids(), true ) || ! is_array( $facts ) ) {
			return;
		}

		if ( array() === $facts || count( $facts ) > count( ChangeFacts::ALL ) ) {
			return;
		}

		$known = false;

		foreach ( $facts as $fact ) {
			if ( ChangeFacts::is_fact( $fact ) ) {
				$known = true;
				break;
			}
		}

		if ( ! $known ) {
			return;
		}

		try {
			$this->on_document( 'post', $post_id );
		} catch ( Throwable ) {
			// The product save that announced the change is never broken by the candidate path; the failure is contained here, and no successful enqueue or delivery is claimed (the delegated path may have noted the ID before a later flush failed).
			return;
		}
	}

	/**
	 * Hands the noted pages to the intake. Called at the end of the request and whenever the buffer is full.
	 */
	public function flush(): void {
		if ( array() === $this->buffer ) {
			return;
		}

		$ids          = array_keys( $this->buffer );
		$this->buffer = array();

		try {
			$this->intake->add( $ids, Intake::EVENT );
		} catch ( Throwable ) {
			// A failure of the queue never breaks the save that noticed the change; the page is simply not queued (and a manual enqueue can add it).
			return;
		}
	}

	/**
	 * Notes one page, when the module is on and queues changes by itself. When the post object is at hand a revision (an autosave is one) and a type
	 * the product does not offer are left out here; without it the ID is noted as it is and the judge decides.
	 *
	 * @param int          $id   The ID of the page.
	 * @param WP_Post|null $post The post object the action handed over, null when it handed only the ID.
	 */
	private function note( int $id, ?WP_Post $post ): void {
		if ( $id < 1 || ( null !== $post && ( 'revision' === $post->post_type || ! $this->support->supports_post_type( (string) $post->post_type ) ) ) ) {
			return;
		}

		$config = $this->config->cached()['config'];

		if ( null === $config || ! $config->enabled || ! $config->auto ) {
			return;
		}

		$this->buffer[ $id ] = true;

		if ( count( $this->buffer ) >= Limits::EVENT_BUFFER ) {
			$this->flush();
		}
	}

	/**
	 * Whether anything a search engine sees differs between two states of a post: the title, the text, the excerpt (a line end counts as one),
	 * the address (slug, parent, date), the type and the password.
	 *
	 * @param WP_Post $before The post before.
	 * @param WP_Post $after  The post after.
	 */
	private static function changed( WP_Post $before, WP_Post $after ): bool {
		foreach ( array( 'post_title', 'post_content', 'post_excerpt' ) as $field ) {
			if ( str_replace( array( "\r\n", "\r" ), "\n", (string) $before->$field ) !== str_replace( array( "\r\n", "\r" ), "\n", (string) $after->$field ) ) {
				return true;
			}
		}

		foreach ( array( 'post_name', 'post_parent', 'post_date', 'post_type', 'post_password' ) as $field ) {
			if ( (string) $before->$field !== (string) $after->$field ) {
				return true;
			}
		}

		return false;
	}
}
