<?php
/**
 * The one writer of post bodies: an exact compare-and-swap on the stored bytes, followed by what WordPress does after a save.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing;

use Closure;
use MagneroSEO\Domain\Analysis\LinkEditing\Claim;
use MagneroSEO\Domain\Analysis\LinkEditing\ObjectRow;
use MagneroSEO\Domain\Analysis\LinkEditing\Operation;
use MagneroSEO\Infrastructure\Queue\Clock;
use Throwable;
use WP_Post;

/**
 * Why a writer of its own: wp_update_post() reads the post, merges the new fields and updates the row by ID alone ("UPDATE ... WHERE ID = %d"). Nothing in it, and no
 * hook it fires before the update, can make the statement conditional on the body that was read, so a check before it is a read followed by an unconditional write: an
 * editor who saves between the two loses their change without a trace. That cannot be called a compare-and-swap, and link editing must never overwrite an editor.
 *
 * What this class does instead, in this order:
 *
 *  1. the stored body is read fresh (the post cache of the one post is dropped first) and compared with the body that was planned; any difference is STALE and nothing is
 *     written;
 *  2. a post that has no revision yet gets one of its current state (when its type keeps revisions), so that the text as it was is in WordPress's own history whatever
 *     happens to the journal; this is best effort and never blocks the write;
 *  3. the lease is read again, the times of the write are read and the statement is prepared (every read of time and settings that the write needs is done here), and then the FINAL
 *     GUARD of the caller runs (see below);
 *  4. the lease is read once more (the guard may have been slow), and ONE statement writes the new body and the modification times, and is conditional on the exact stored bytes
 *     ("post_content = CAST(... AS BINARY)", a byte comparison, not the collation-aware one of the column): the database applies it to the row only while the body is still exactly what
 *     was planned. Zero affected rows is CONFLICT (somebody changed the post after the check and nothing is written), or FENCED when the body is
 *     still the planned one (see the fence below); a database error is FAILED; none of them is ever reported as a write;
 *  5. only after a row was really changed, the events of a save are announced the way wp_insert_post() announces an update: the post cache is cleaned (which also moves the
 *     "last changed" stamp of posts), then the status transition, edit_post_{type}, edit_post, post_updated (with the post before and after, so core's own handler saves
 *     the revision of the new state and the slug and date handlers see no change), save_post_{type}, save_post, wp_insert_post and wp_after_insert_post (the event that carries
 *     the post before and after, which the modification record of the sitemap reads). A handler that throws does not undo the write: the result says so (events false).
 *
 * The fence: a caller that runs for a person under a run token and a claim (the batches of an operation) names the ledger option, the operation, its run token, the claim of
 * its batch and the end of its lease. Two things then stand between the batch and the write:
 *
 *  - the lease: right before the statement (after the baseline revision, which runs the hooks of other plugins and may take as long as it likes) the clock is read again; a batch
 *    whose lease is over writes nothing (EXPIRED);
 *  - the statement itself: it also requires, in ONE condition on the stored ledger, that the ledger still holds the head of THIS operation with THIS run
 *    (Operation::run_text(): "id":"<operation>","ru":"<run>") and, after it in the same text, the row of THIS post held by THIS claim (ObjectRow::claim_text():
 *    "i":<post>,"z":"<claim>"). The claim is the run followed by 128 random bits (Claim), minted by the claim step of this operation's batches only, so the row that carries it is a row
 *    of this operation under this run. Cancelling, resuming or finishing removes or replaces the run; a recovery, a release or a newer batch replaces or clears the claim of the
 *    row; each is one statement of its own. A write whose statement starts after such a change finds no matching ledger and changes nothing (FENCED).
 *
 * The final guard: every caller passes a Closure that is the last word on whether this body may be written by THIS person, NOW. It is required (there is no write without it and no default that
 * allows one), it runs once per write, after everything that runs the hooks of other plugins or reads the time and the settings (the journal of the caller, the baseline revision, the times of the
 * write), and its answer is the text it returns: "" lets the write go on; FORBIDDEN (the person lost the right), UNPROVEN (the right could not be proven either way: not a refusal of the person, the
 * write can be asked again), CONTEXT (the person, the site or the source of the write is no longer the one the
 * batch was made for) and CHANGED (the plan is no longer the approved one) refuse it; anything else (another text, an answer that is not a text, an exception, whose message is never read or
 * kept) is GUARD_FAILED. A refused write never started its statement: nothing was written, and none of these is a database error, a lease or a conflict of bytes, so the caller can tell them from
 * those and settle its row and its journal accordingly. The guard must not call this writer (a call from inside it is FAILED and writes nothing). After its answer the writer reads the lease once
 * more (a guard that took longer than the lease writes nothing: EXPIRED) and runs the statement; between the answer and the statement there is the clock, the preparation of the statement (no hook)
 * and the statement itself, whose own hooks (the "query" filter and the database layer) are not accounted for.
 *
 * What this does and does not settle, stated plainly. It settles every write whose statement starts after the change of the ledger has been committed: a batch that stalled for
 * any length of time inside a hook of another plugin, before the statement, finds its lease over or its claim gone. It is one condition of one statement, not a check followed
 * by a write, but it is NOT an exact atomic promise: (1) LIKE can not prove that the row lies inside the array of that very operation (the claim, which carries the run and
 * 128 random bits and is only ever stored by this operation's claim step, is what makes that so); (2) whether the sub-query on the options table sees a ledger change that was
 * committed while the statement was already executing depends on the engine and its isolation level (a consistent read of the statement's own snapshot does not); that window is
 * the time of one statement, and a recovery only judges a row GRACE seconds after its claim, which is LEASE plus a margin (90 seconds) larger than the default lock wait
 * timeout of the database (50 seconds), so only a statement that was blocked on a row lock for longer than that margin (a site that raised the timeout) can meet it; (3) the sub-query reads the options table on the connection that writes, so a ledger
 * change that is not visible there (a replica that is behind, another connection that has not committed) is not seen; (4) the answer of the final guard and the statement are not one atomic step: a
 * right, a role, a policy or a user that changes on another connection (or in another request) after the guard answered and before the statement runs is not seen, and the state the guard reads is the one
 * that WordPress and the product's own services give at that moment (their caches included, which a long request can hold), not a lock held through the statement; arbitrary PHP of other plugins that
 * the guard calls is not sandboxed. No concurrency test of this has been run (nothing of this feature has been executed yet), and it must be proved on the
 * real database before the feature is accepted.
 *
 * Limits that are stated, not hidden: the statement changes only the body and the two modification times; it does not run the filters of a normal save (content_save_pre and
 * the kses filters, wp_insert_post_data, wp_unique_post_slug, emoji encoding), because they would rewrite bytes that are not part of the change, and the changed bytes are an
 * address that was checked and encoded by link editing or the anchor around a phrase that was already in the text; a plugin that depends on one of those filters for every
 * write does not see this one. Nothing here takes any lock that an editor, the REST API or core takes: the guard is the conditional statement itself. A crash between the
 * statement and the announcement is recovered by the caller from the journal (announce() repeats the announcement once, so a handler may see one extra save).
 */
final class ContentWriter {

	public const WRITTEN   = 'written';
	public const STALE     = 'stale';
	public const NOT_FOUND = 'not_found';
	public const CONFLICT  = 'conflict';
	public const FENCED    = 'fenced';
	public const EXPIRED   = 'expired';
	public const FAILED    = 'failed';

	/**
	 * The answers of the final guard that refuse a write (see the class comment), and what the writer answers for them: nothing was written, the statement never ran.
	 *
	 * FORBIDDEN: the person the write is for no longer holds the right. UNPROVEN: whether the person holds the right could not be proven (the database did not answer provably, or what WordPress holds
	 * is not what the database holds): neither a yes nor a no, and the write can be asked again. CONTEXT: the person, the site or the source of the write is no longer the one the batch was made for.
	 * CHANGED: the plan is no longer the approved one (the target, the rules, the settings or the text give another result). GUARD_FAILED: the guard broke its contract (it threw, or answered
	 * something that is no answer).
	 */
	public const FORBIDDEN    = 'forbidden';
	public const UNPROVEN     = 'unproven';
	public const CONTEXT      = 'context';
	public const CHANGED      = 'changed';
	public const GUARD_FAILED = 'guard_failed';

	/**
	 * Whether the final guard is running right now (a call of write() from inside it is refused).
	 *
	 * @var bool
	 */
	private bool $guarding = false;

	/**
	 * Creates the writer.
	 *
	 * @param Clock $clock The clock (the lease of a batch is read from it right before the write).
	 */
	public function __construct( private readonly Clock $clock ) {
	}

	/**
	 * Writes a body when the stored body is exactly the expected one, and the final guard of the caller lets it.
	 *
	 * @param int                                                                                 $post_id  Post ID.
	 * @param string                                                                              $expected The body the change was planned for.
	 * @param string                                                                              $content  The new body.
	 * @param array{option: string, operation: string, run: string, claim: string, deadline: int} $fence The ledger option, the operation, its run token, the claim token of the batch that holds the post and the Unix time at which the lease of that batch ends: the head of that operation with that run and the row of THIS post with that claim must still be stored, and the lease must not be over, for the write to happen. There is no write without it: a caller that has no run and no claim to name has no business writing a body here.
	 * @param Closure                                                                             $guard    The final guard, required: a function without arguments that answers a text, "" to let the write go on or FORBIDDEN, UNPROVEN, CONTEXT or CHANGED to refuse it (see the class comment). It runs once, after the baseline revision and every read of the time and the settings of the write; after it only the lease is read once more and the statement is prepared and run. It is run as the person the batch is for (the caller sets that up) and must not call this writer.
	 * @return array{status: string, events: bool} One of the status constants, and whether the events of the save ran without an error (only meaningful for WRITTEN).
	 */
	public function write( int $post_id, string $expected, string $content, array $fence, Closure $guard ): array {
		global $wpdb;

		if ( $this->guarding || $post_id < 1 || $content === $expected || ! Claim::belongs_to( $fence['claim'], $fence['run'] ) || 1 !== preg_match( '/^[0-9a-f]{32}$/D', $fence['operation'] ) ) {
			return $this->result( self::FAILED );
		}

		clean_post_cache( $post_id );

		$before = get_post( $post_id );

		if ( ! $before instanceof WP_Post ) {
			return $this->result( self::NOT_FOUND );
		}

		if ( (string) $before->post_content !== $expected ) {
			return $this->result( self::STALE );
		}

		$this->baseline_revision( $before );

		// The lease is read again here, after every step that runs the hooks of other plugins (the journal of the caller, the baseline revision above): a batch that was held up
		// there for longer than its lease writes nothing.
		if ( $this->clock->now() >= $fence['deadline'] ) {
			return $this->result( self::EXPIRED );
		}

		// Every read of the time and of the settings that the write needs is made here, before the final guard, so that nothing of that kind is left between the guard and the statement.
		$now = current_time( 'mysql' );
		$gmt = current_time( 'mysql', true );

		// ONE pattern, in the order of the stored text: the head of this operation with this run, then (later in the same text) the row of this post held by this claim.
		$held = '%' . $wpdb->esc_like( Operation::run_text( $fence['operation'], $fence['run'] ) ) . '%' . $wpdb->esc_like( ObjectRow::claim_text( $post_id, $fence['claim'] ) ) . '%';

		// The final guard: the last word on whether THIS person may write THIS body now. Its answer is a text; anything else, and an exception, refuses the write (the message of an exception is never read).
		$this->guarding = true;

		try {
			$verdict = $guard();
		} catch ( Throwable ) {
			$verdict = self::GUARD_FAILED;
		} finally {
			$this->guarding = false;
		}

		if ( ! is_string( $verdict ) ) {
			return $this->result( self::GUARD_FAILED );
		}

		if ( '' !== $verdict ) {
			return $this->result( in_array( $verdict, array( self::FORBIDDEN, self::UNPROVEN, self::CONTEXT, self::CHANGED ), true ) ? $verdict : self::GUARD_FAILED );
		}

		// The lease once more: a guard that was slow (the checks of rights and settings run the code of other plugins) must not let a batch write after its lease ended.
		if ( $this->clock->now() >= $fence['deadline'] ) {
			return $this->result( self::EXPIRED );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The compare-and-swap of a post body with the fence of the run: wp_update_post() updates by ID alone and cannot be made conditional on the bytes that were read, and the same statement requires that the ledger still holds this operation under this run with the row of this post held by this claim, so a cancelled, replaced or finished run changes nothing; the cache of the post is cleaned right after.
		$affected = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET post_content = %s, post_modified = %s, post_modified_gmt = %s WHERE ID = %d AND post_content = CAST(%s AS BINARY) AND EXISTS (SELECT 1 FROM %i WHERE option_name = %s AND option_value LIKE BINARY %s)', $wpdb->posts, $content, $now, $gmt, $post_id, $expected, $wpdb->options, $fence['option'], $held ) );

		if ( false === $affected ) {
			return $this->result( self::FAILED );
		}

		if ( 1 !== $affected ) {
			clean_post_cache( $post_id );

			$current = get_post( $post_id );

			// Nothing changed and the body is still the planned one: the fence was closed (the run was cancelled, replaced or finished, or the claim is gone), not an editor.
			if ( $current instanceof WP_Post && (string) $current->post_content === $expected ) {
				return $this->result( self::FENCED );
			}

			return $this->result( self::CONFLICT );
		}

		return $this->result( self::WRITTEN, $this->announce_update( $post_id, $before ) );
	}

	/**
	 * Announces an update that a crash may have left unannounced: the events of a save are fired for the post as it is now, with a copy of the post
	 * that has the body it had before. Used only by recovery, after the stored body was found to be exactly the written one.
	 *
	 * @param int    $post_id        Post ID.
	 * @param string $before_content The body before the change.
	 * @return bool Whether the events ran without an error.
	 */
	public function announce( int $post_id, string $before_content ): bool {
		clean_post_cache( $post_id );

		$post = get_post( $post_id );

		if ( ! $post instanceof WP_Post ) {
			return false;
		}

		$before               = new WP_Post( $post );
		$before->post_content = $before_content;

		return $this->announce_update( $post_id, $before );
	}

	/**
	 * The answer of a write.
	 *
	 * @param string $status One of the status constants.
	 * @param bool   $events Whether the events ran without an error.
	 * @return array{status: string, events: bool}
	 */
	private function result( string $status, bool $events = false ): array {
		return array(
			'status' => $status,
			'events' => $events,
		);
	}

	/**
	 * Gives a post that has no revision one of its current state, when its type keeps revisions. Best effort: nothing that goes wrong here stops the write.
	 *
	 * @param WP_Post $post The post as it is stored now.
	 */
	private function baseline_revision( WP_Post $post ): void {
		if ( ! function_exists( 'wp_revisions_enabled' ) || ! function_exists( '_wp_put_post_revision' ) || ! post_type_supports( (string) $post->post_type, 'revisions' ) || ! wp_revisions_enabled( $post ) ) {
			return;
		}

		try {
			$existing = wp_get_post_revisions(
				(int) $post->ID,
				array(
					'posts_per_page' => 1,
					'fields'         => 'ids',
					'check_enabled'  => false,
				)
			);

			if ( array() === $existing ) {
				_wp_put_post_revision( $post );
			}
		} catch ( Throwable ) {
			return;
		}
	}

	/**
	 * Fires the events that follow an update of a post in WordPress, in the order wp_insert_post() fires them.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $before  The post as it was before the update.
	 * @return bool Whether every handler ran without an error.
	 */
	private function announce_update( int $post_id, WP_Post $before ): bool {
		clean_post_cache( $post_id );

		$after = get_post( $post_id );

		if ( ! $after instanceof WP_Post ) {
			return false;
		}

		$type = (string) $after->post_type;

		try {
			// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound,WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- These are the core hooks that wp_insert_post() fires after it updates a post, fired for the same event with the same arguments, so their names must not be prefixed.
			wp_transition_post_status( (string) $after->post_status, (string) $before->post_status, $after );

			do_action( "edit_post_{$type}", $post_id, $after );
			do_action( 'edit_post', $post_id, $after );

			$updated = get_post( $post_id );

			do_action( 'post_updated', $post_id, $updated instanceof WP_Post ? $updated : $after, $before );
			do_action( "save_post_{$type}", $post_id, $after, true );
			do_action( 'save_post', $post_id, $after, true );
			do_action( 'wp_insert_post', $post_id, $after, true );
			// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound,WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound

			wp_after_insert_post( $after, true, $before );
		} catch ( Throwable ) {
			return false;
		}

		return true;
	}
}
