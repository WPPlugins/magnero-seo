<?php
/**
 * Content analysis of posts as a service.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis;

use Closure;
use MagneroSEO\Domain\Analysis\AnalysisResult;
use MagneroSEO\Domain\Analysis\Analyzer;
use MagneroSEO\Domain\Analysis\Document;
use MagneroSEO\Domain\Analysis\Fold;
use MagneroSEO\Domain\Analysis\Focus;
use MagneroSEO\Domain\Analysis\Policy\EffectivePolicy;
use MagneroSEO\Infrastructure\Queue\Clock;
use MagneroSEO\Infrastructure\WordPress\Analysis\Policy\ContentLocale;
use MagneroSEO\Infrastructure\WordPress\Analysis\Policy\PolicyService;
use MagneroSEO\Infrastructure\WordPress\Analysis\Rendering\ContentSource;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use Throwable;
use WP_Post;

/**
 * Analyses one post, stores the result, and saves the editor's keyphrases. What an admin screen, the queue handler, a save hook,
 * a REST route or a command calls; it does not know any of them. analyze() and analyze_id() are internal batch operations that never
 * ask who is calling: a request (form, REST, WP-CLI, MCP) must go through Actions, which asks the right to edit that post first.
 *
 *  - Only published, password free posts of a supported type are analysed (anything else is `skipped` with a reason).
 *  - The analysis runs with the policy in force (PolicyService: the weights and the switches an administrator chose, the defaults when nothing was stored). A stored policy that
 *    this build cannot read stops the analysis ("policy_unreadable") instead of silently using other weights.
 *  - A result whose inputs (fingerprint: the text, the provenance of the text, the policy digest) and rules (version) are unchanged is not written again.
 *  - A stored result of a later version is never replaced, and one of an earlier version is read as it was stored and replaced only by this analysis.
 *  - save_focus() checks that the user may edit that very post, validates strictly, never changes a document of another version, and ASKS for a new analysis of the post
 *    (ANA-07): it never runs one in its own request, because rendering and analysing a page is not work for the request of a save. Given the proof of what the edits were made on
 *    (FocusExpectation) it writes conditionally and atomically on the exact row it read (FocusStore::save_from()); focus_basis() is the fresh exact read an editor shows.
 *
 * The state of a result and of a focus document is read by the exact, bounded read of the row (no meta cache of the post is filled by it).
 */
final class AnalysisService {

	/**
	 * Most rights checks keyword_reuse() makes on posts that are not public, in one call.
	 */
	private const MAX_RIGHTS_CHECKS = 50;

	/**
	 * Creates the service.
	 *
	 * @param PostSubjects       $subjects Builds the subject of a post.
	 * @param AnalysisStore      $store    Stored results.
	 * @param FocusStore         $focus    Stored keyphrases.
	 * @param Gates              $gates    Who may change a post's keyphrases.
	 * @param ObjectSupport      $support  Supported post types.
	 * @param Clock              $clock    The clock.
	 * @param PolicyService|null $policy   The analysis policy; null for the defaults, with no way to read or store another.
	 * @param Closure|null       $enqueue  Receives a post ID and the ID of the person who asks, and asks for a background analysis of that post for that person (true when it is asked for or already waiting); null while none is wired.
	 * @param ContentLocale|null $locale   Gives the locale of the content of a post; null for the site locale.
	 *
	 * @phpstan-param (Closure(int, int): bool)|null $enqueue
	 */
	public function __construct(
		private readonly PostSubjects $subjects,
		private readonly AnalysisStore $store,
		private readonly FocusStore $focus,
		private readonly Gates $gates,
		private readonly ObjectSupport $support,
		private readonly Clock $clock,
		private readonly ?PolicyService $policy = null,
		private readonly ?Closure $enqueue = null,
		private readonly ?ContentLocale $locale = null,
	) {
	}

	/**
	 * Why a post is not analysed, or null when it is.
	 *
	 * @param WP_Post $post The post.
	 */
	public function ineligible( WP_Post $post ): ?string {
		if ( 'publish' !== $post->post_status ) {
			return 'not_published';
		}

		if ( '' !== (string) $post->post_password ) {
			return 'password_protected';
		}

		return $this->support->supports_post_type( (string) $post->post_type ) ? null : 'unsupported_type';
	}

	/**
	 * The policy an analysis runs with now, null when the stored policy cannot be read (see the class).
	 */
	public function policy(): ?EffectivePolicy {
		return null === $this->policy ? EffectivePolicy::defaults() : $this->policy->effective();
	}

	/**
	 * Whether something the text of a stored result was RENDERED with has changed since it was made: the WordPress version, the theme, the active plugins, or a shared item (a
	 * reusable block, a template part, a navigation, a template or global widget of a builder, the definition of a field). A lazy check made when somebody looks, never a scan of the pages
	 * that use the item; it is coarse (one change marks every rendered result) and blind to the values of fields and options (see ContentSource). Null when it cannot be said: the result
	 * records no provenance (made by an older version), its text is the saved text (nothing was rendered, so nothing is depended on), it holds no stamp, or the dependencies of the
	 * site cannot be named now (ContentSource::dependency_stamp() is empty: the site frame is not proven), in which case "unchanged" is not claimed either.
	 *
	 * A result for which this is true is replaced by the next analysis of the post (its fingerprint holds the stamp); nothing here recomputes it.
	 *
	 * @param AnalysisResult $result The stored result.
	 */
	public function dependencies_changed( AnalysisResult $result ): ?bool {
		$render = $result->render;

		if ( null === $render || $render->is_stored() || '' === $render->stamp ) {
			return null;
		}

		$current = ContentSource::dependency_stamp();

		return '' === $current ? null : $current !== $render->stamp;
	}

	/**
	 * Analyses a post and stores the result.
	 *
	 * @param WP_Post $post  The post.
	 * @param bool    $force Whether to write even when nothing changed.
	 */
	public function analyze( WP_Post $post, bool $force = false ): AnalysisOutcome {
		$reason = $this->ineligible( $post );

		if ( null !== $reason ) {
			return new AnalysisOutcome( AnalysisOutcome::SKIPPED, $reason );
		}

		$id   = (int) $post->ID;
		$read = $this->store->read_exact( $id );

		if ( ! $read['proven'] ) {
			return new AnalysisOutcome( AnalysisOutcome::FAILED, 'not_read' );
		}

		if ( Document::NEWER === $read['state'] ) {
			return new AnalysisOutcome( AnalysisOutcome::BLOCKED, 'newer_version' );
		}

		$policy = $this->policy();

		if ( null === $policy ) {
			return new AnalysisOutcome( AnalysisOutcome::BLOCKED, 'policy_unreadable' );
		}

		$turkish = Fold::is_turkish( $this->locale_of( $post ) );

		// A key made under the other rule is regenerated, so reuse never compares keys of two rules. The exact read says whether there is anything to do, without loading the post's meta.
		if ( ! $this->focus->key_current( $id, $turkish ) ) {
			$this->focus->refresh_key( $id, $turkish );
		}

		try {
			$result = Analyzer::analyze( $this->subjects->build( $post ), $this->clock->now(), $policy );
		} catch ( Throwable ) {
			return new AnalysisOutcome( AnalysisOutcome::FAILED, 'analysis_error' );
		}

		$stored = Document::CURRENT === $read['state'] ? AnalysisResult::from_document( $read['value'] ) : null;

		if ( ! $force && null !== $stored && ! $stored->is_stale() && $stored->fingerprint === $result->fingerprint ) {
			return new AnalysisOutcome( AnalysisOutcome::UNCHANGED, '', $stored );
		}

		$saved = $this->store->save( $id, $result );

		if ( AnalysisStore::BLOCKED === $saved ) {
			return new AnalysisOutcome( AnalysisOutcome::BLOCKED, 'newer_version' );
		}

		if ( AnalysisStore::FAILED === $saved ) {
			return new AnalysisOutcome( AnalysisOutcome::FAILED, 'not_stored', $result );
		}

		return new AnalysisOutcome( AnalysisStore::UNCHANGED === $saved ? AnalysisOutcome::UNCHANGED : AnalysisOutcome::ANALYZED, '', $result );
	}

	/**
	 * Analyses a post by id. Internal (see the class): no permission check.
	 *
	 * @param int  $post_id Post id.
	 * @param bool $force   Whether to write even when nothing changed.
	 */
	public function analyze_id( int $post_id, bool $force = false ): AnalysisOutcome {
		$post = $post_id > 0 ? get_post( $post_id ) : null;

		return $post instanceof WP_Post ? $this->analyze( $post, $force ) : new AnalysisOutcome( AnalysisOutcome::SKIPPED, 'not_found' );
	}

	/**
	 * The stored result of a post, without analysing anything.
	 *
	 * @param int $post_id Post id.
	 */
	public function result( int $post_id ): ?AnalysisResult {
		return $this->store->get( $post_id );
	}

	/**
	 * The stored focus of a post, read in the locale of THAT post (the site locale when no language is known for it, and for a post that does not exist). Without a ContentLocale this is the
	 * site locale and the post is not read.
	 *
	 * @param int $post_id Post id.
	 */
	public function focus( int $post_id ): ?Focus {
		return $this->focus->get( $post_id, Fold::is_turkish( null === $this->locale ? get_locale() : $this->locale->of_id( $post_id ) ) );
	}

	/**
	 * The stored focus document of a post as one fresh, exact read of its row (not the meta cache): absent, current, corrupt, future or unavailable, with the row's number and exact text, so that
	 * a screen can tell "no keyphrases" from a document it cannot read, and an edit can be made on exactly this document (see save_focus()). Nothing is stored, repaired or scheduled. The caller
	 * has checked who may look.
	 *
	 * @param WP_Post $post The post.
	 */
	public function focus_basis( WP_Post $post ): FocusBasis {
		return $this->focus->fresh( (int) $post->ID, Fold::is_turkish( $this->locale_of( $post ) ) );
	}

	/**
	 * Saves the focus keyphrases and the cornerstone mark of a post for a user, then asks for a new analysis of the post in the background (it never runs one now).
	 *
	 * Without an expectation (the older callers: the screens and the tools) the keyphrases are written over whatever valid document is stored, as before. With one (FocusExpectation: the proof of
	 * what the edits were made on) the write is the conditional one of FocusStore::save_from(): decided and pinned on one fresh exact read of the row, answering CONFLICT when that is no longer the
	 * basis, UNCHANGED when it already holds what is asked, BLOCKED for a corrupt or a future document and UNAVAILABLE when the database or the right of the person cannot be proven; and the right
	 * of the person is asked again, proven on facts read from the database now (Gates::work_on_proven()), right before the statement, so a person who lost it since the request began writes nothing.
	 * A change that was written asks for the background analysis once; any other answer asks for none.
	 *
	 * @param int                   $user_id     The user who asks.
	 * @param int                   $post_id     Post id.
	 * @param mixed                 $primary     Focus keyphrase as sent.
	 * @param mixed                 $extra       Additional keyphrases as sent.
	 * @param mixed                 $cornerstone Cornerstone mark as sent (a boolean).
	 * @param FocusExpectation|null $expect      What the edits were made on, null for none (the older, unconditional save).
	 */
	public function save_focus( int $user_id, int $post_id, mixed $primary, mixed $extra, mixed $cornerstone, ?FocusExpectation $expect = null ): FocusOutcome {
		$post = $post_id > 0 ? get_post( $post_id ) : null;

		if ( ! $post instanceof WP_Post || ! $this->support->supports_post_type( (string) $post->post_type ) ) {
			return new FocusOutcome( FocusOutcome::NOT_FOUND );
		}

		if ( ! $this->gates->can_edit_post( $user_id, $post_id ) ) {
			return new FocusOutcome( FocusOutcome::FORBIDDEN );
		}

		$turkish = Fold::is_turkish( $this->locale_of( $post ) );
		$parsed  = Focus::from_input( $primary, $extra, $cornerstone, $turkish );

		if ( null === $parsed['focus'] ) {
			return new FocusOutcome( FocusOutcome::INVALID, $parsed['errors'] );
		}

		if ( null !== $expect ) {
			return $this->save_focus_from( $user_id, $post, $parsed['focus'], $turkish, $expect );
		}

		$saved = $this->focus->save( $post_id, $parsed['focus'], $turkish );

		if ( FocusStore::BLOCKED === $saved ) {
			return new FocusOutcome( FocusOutcome::BLOCKED );
		}

		if ( FocusStore::FAILED === $saved ) {
			return new FocusOutcome( FocusOutcome::FAILED );
		}

		return new FocusOutcome( FocusStore::CLEARED === $saved ? FocusOutcome::CLEARED : FocusOutcome::SAVED, array(), $this->request_analysis( $post, $user_id ) );
	}

	/**
	 * The conditional save of the keyphrases (see save_focus()): the store decides and writes on one fresh exact read, asking the right of the person again right before the statement, and
	 * the answer is the fixed word of what came of it. Only a change that was really written (saved or cleared) asks for the background analysis, once.
	 *
	 * @param int              $user_id The person.
	 * @param WP_Post          $post    The post (of a supported type, and the person may edit it).
	 * @param Focus            $focus   The validated keyphrases.
	 * @param bool             $turkish Whether the Turkish rule for I applies.
	 * @param FocusExpectation $expect  What the edits were made on.
	 */
	private function save_focus_from( int $user_id, WP_Post $post, Focus $focus, bool $turkish, FocusExpectation $expect ): FocusOutcome {
		$post_id = (int) $post->ID;
		$saved   = $this->focus->save_from( $post_id, $focus, $turkish, $expect, fn (): string => $this->commit_right( $user_id, $post_id ) );

		return match ( $saved['status'] ) {
			FocusStore::SAVED => new FocusOutcome( FocusOutcome::SAVED, array(), $this->request_analysis( $post, $user_id ) ),
			FocusStore::CLEARED => new FocusOutcome( FocusOutcome::CLEARED, array(), $this->request_analysis( $post, $user_id ) ),
			FocusStore::UNCHANGED => new FocusOutcome( FocusOutcome::UNCHANGED ),
			FocusStore::CONFLICT => new FocusOutcome( FocusOutcome::CONFLICT, array(), null, $saved['note'] ),
			FocusStore::BLOCKED => new FocusOutcome( FocusOutcome::BLOCKED, array(), null, $saved['note'] ),
			FocusStore::DENIED => new FocusOutcome( FocusOutcome::FORBIDDEN, array(), null, $saved['note'] ),
			FocusStore::UNAVAILABLE => new FocusOutcome( FocusOutcome::UNAVAILABLE, array(), null, $saved['note'] ),
			default => new FocusOutcome( FocusOutcome::FAILED, array(), null, $saved['note'] ),
		};
	}

	/**
	 * The right of a person to change the keyphrases of a post, asked again right before a write: the content right and the right to edit that very post, decided on facts read from the
	 * database in that call (Gates::work_on_proven(), which has no fall back to the ordinary, cache-bound answer).
	 *
	 * @param int $user_id The person.
	 * @param int $post_id The post.
	 * @return string '' when they may, 'forbidden' when they may not, 'unavailable' when it could not be proven.
	 */
	private function commit_right( int $user_id, int $post_id ): string {
		$answer = $this->gates->work_on_proven( $user_id, $post_id );

		if ( $answer['allowed'] ) {
			return '';
		}

		return 'forbidden' === $answer['reason'] ? 'forbidden' : 'unavailable';
	}

	/**
	 * Asks for a background analysis of a post FOR A PERSON (it is never run here): queued when it is asked for (WordPress keeps one event per post and person, so repeated asks make
	 * one run), skipped when the post is not analysed at all or nobody asks (a background run needs the person whose rights it is made under: it is checked again when it runs),
	 * deferred when no way to ask is wired or asking failed.
	 *
	 * @param WP_Post $post    The post.
	 * @param int     $user_id The person who asks (a user that exists; 0 is nobody).
	 */
	public function request_analysis( WP_Post $post, int $user_id = 0 ): AnalysisOutcome {
		$reason = $this->ineligible( $post );

		if ( null !== $reason ) {
			return new AnalysisOutcome( AnalysisOutcome::SKIPPED, $reason );
		}

		if ( $user_id < 1 ) {
			return new AnalysisOutcome( AnalysisOutcome::SKIPPED, 'no_actor' );
		}

		if ( null === $this->enqueue ) {
			return new AnalysisOutcome( AnalysisOutcome::DEFERRED, 'not_scheduled' );
		}

		try {
			$queued = true === ( $this->enqueue )( (int) $post->ID, $user_id );
		} catch ( Throwable ) {
			$queued = false;
		}

		return $queued ? new AnalysisOutcome( AnalysisOutcome::QUEUED ) : new AnalysisOutcome( AnalysisOutcome::DEFERRED, 'not_scheduled' );
	}

	/**
	 * The other posts that use the focus keyphrase of a post, as ONE PERSON may see them (ANA-08). Nothing of this is stored and nothing is shared between persons: a stored result
	 * holds only the number of public posts, and this is asked again, for the person, every time.
	 *
	 * The person needs the right to edit the post (the same object right that reading its analysis needs). A match is listed when the post is public (published, without a password,
	 * of a public type: anybody may see it) or when the person may edit it (a draft, a pending, a private or a scheduled post of a supported type); a match the person may not see
	 * is not listed and not counted, and nothing says that there is one. The search is the bounded one of FocusStore::scan_sharing(): "complete" is false when it stopped on a limit or
	 * could not read a candidate (then the list is what was found, never a statement that nothing else uses the keyphrase), and "limited" is true when the checks of the person's rights
	 * were stopped by their own bound.
	 *
	 * @param int $user_id The person.
	 * @param int $post_id The post.
	 * @return array{matches: list<array{id: int, title: string, status: string, public: bool}>, complete: bool, capped: bool, limited: bool}|null Null when the post is not found, not of a supported type, has no focus keyphrase, or the person may not work on it.
	 */
	public function keyword_reuse( int $user_id, int $post_id ): ?array {
		$post = $post_id > 0 ? get_post( $post_id ) : null;

		if ( ! $post instanceof WP_Post || ! $this->support->supports_post_type( (string) $post->post_type ) || ! $this->gates->can_edit_post( $user_id, $post_id ) ) {
			return null;
		}

		$turkish = Fold::is_turkish( $this->locale_of( $post ) );
		$focus   = $this->focus->get_exact( $post_id, $turkish );

		if ( null === $focus || null === $focus->primary ) {
			return null;
		}

		$checks  = 0;
		$limited = false;
		$visible = function ( array $facts ) use ( $user_id, &$checks, &$limited ): bool {
			if ( 'publish' === $facts['status'] && ! $facts['password'] && is_post_type_viewable( $facts['type'] ) ) {
				return true;
			}

			if ( ! in_array( $facts['status'], array( 'draft', 'pending', 'private', 'future', 'publish' ), true ) || ! $this->support->supports_post_type( $facts['type'] ) ) {
				return false;
			}

			if ( $checks >= self::MAX_RIGHTS_CHECKS ) {
				$limited = true;

				return false;
			}

			++$checks;

			return user_can( $user_id, 'edit_post', $facts['id'] );
		};

		$scan    = $this->focus->scan_sharing( $post_id, $focus, $turkish, $visible );
		$matches = array();

		foreach ( $scan['ids'] as $id ) {
			$match = get_post( $id );

			if ( ! $match instanceof WP_Post ) {
				continue;
			}

			$matches[] = array(
				'id'     => $id,
				'title'  => wp_strip_all_tags( get_the_title( $match ) ),
				'status' => (string) $match->post_status,
				'public' => 'publish' === $match->post_status && '' === (string) $match->post_password,
			);
		}

		return array(
			'matches'  => $matches,
			'complete' => $scan['complete'] && ! $limited,
			'capped'   => $scan['capped'],
			'limited'  => $limited,
		);
	}

	/**
	 * The locale of the content of a post, or of the site.
	 *
	 * @param WP_Post|null $post The post, null for the site.
	 */
	private function locale_of( ?WP_Post $post ): string {
		return null === $this->locale ? get_locale() : $this->locale->of( $post );
	}
}
