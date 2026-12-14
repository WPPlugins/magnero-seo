<?php
/**
 * The sitemap source of the author archives: the accepted bounded user query, the bounded user meta scope, the shared author
 * policy with its bounded post reader and the shared eligibility rules, joined into real sitemap entries.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Sitemap;

use Closure;
use InvalidArgumentException;
use MagneroSEO\Domain\Indexing;
use MagneroSEO\Domain\Settings;
use MagneroSEO\Domain\Sitemap\Eligibility;
use MagneroSEO\Domain\Sitemap\Entry;
use MagneroSEO\Domain\Sitemap\Source;
use MagneroSEO\Domain\Sitemap\SourceBatch;
use MagneroSEO\Domain\Sitemap\SourceError;
use MagneroSEO\Infrastructure\WordPress\Multilingual\LanguageService;
use MagneroSEO\Infrastructure\WordPress\Multilingual\OperationFrame;
use MagneroSEO\Infrastructure\WordPress\ObjectContexts;
use stdClass;
use WP_Post;
use WP_User;
use wpdb;

/**
 * Implements the Source contract for the author archives of a single site: the ordered, resumable stream the plan builder and
 * the window renderer read, with the key "users". One call of next() reads one batch and returns it as a SourceBatch. It is the
 * author counterpart of PostSource and TermSource and keeps the same contract (the scanned prefix, the cursor, the budgets, the
 * errors); this is NOT the wiring of an author sitemap (no route, no module, no HTTP, no cache, no robots.txt, no XML).
 *
 * How a batch is made:
 *
 *  1. The users come from UserQuery: the normal WP_User_Query of the site (ID ascending, keyset after the cursor, no OFFSET, never
 *     an unlimited query), with the complete raw rows (the ten core columns, plain stdClass objects) read by UserRows within a
 *     memory budget. The scanned IDs and whether the SELECT has nothing after them are the query's, taken before anything below
 *     decides about a user, so a user that is rejected, or that a filter leaves out, is still SCANNED and the cursor still moves.
 *     The rows are checked against the scanned IDs (the same count, the same order, the ID of each row the scanned ID, all above
 *     the cursor): a pair that does not correspond fails the call (ORDER_BROKEN), it is never repaired, sorted or skipped.
 *  2. The bounded user meta scope (UserMetaScope::prepare() with no key of its own) reads the one key every WP_User needs, the
 *     capabilities of the current site, within a budget, and covers the longest prefix of the rows that fits; for the time of
 *     one call it lends the measured raw rows to the user cache and answers that single key, so that the normal get_userdata()
 *     does not load the whole user meta of a user, a foreign megabyte value included. The prefix it does not cover is left for
 *     the next call. Nothing else of the user meta is asked for: no user has a stored per-user SEO document in this product, so
 *     none is read and none is made up, and the indexing decision gets no stored meta.
 *  3. Inside the scope, for every covered user in order, the normal get_userdata() gives the user (it must be a WP_User of the
 *     very ID that was measured; a user that is not one, or is another one, fails the call, QUERY_FAILED or ORDER_BROKEN) and the
 *     shared policy judges it: ObjectContexts::policy_author() describes page one of the archive of the stored user with the
 *     public display name (get_the_author_meta() and its filter, an e-mail as the name is no name), the author URL
 *     (get_author_posts_url() and its author_link filter) and the author archive policy (AuthorEligibility: archives open, a safe
 *     public name, a public site and at least one published, password free post of a viewable type the archive lists, "post"
 *     when no types are given, so a user with only pages or custom posts is not eligible). Nothing of that is repeated here.
 *     The candidate post of that policy is read by AuthorPostProbe, which measures the raw size of the one row before its body
 *     reaches PHP, and it is read only when the policy needs it (a user without a safe name is not looked up for posts).
 *  4. Indexing::decide() decides with the settings and the context, and Eligibility::accept() turns that decision into an entry
 *     or a fixed reason with the real home URL: noindex, a canonical that is not the page itself, an address of another host or
 *     outside the site path, a dot segment. The entry of a user is its address and its ID and nothing else: no lastmod (the
 *     registration date is not a modification date and the clock is never used) and no image.
 *  5. The entries are counted as they are made (the address with a fixed share per entry) and stop being collected when the next
 *     one would take them over the entry budget.
 *
 * What a batch holds: the scanned IDs are all the users of the prefix that was processed, ascending, the first greater than the
 * requested cursor, which the batch echoes; the entries are the ascending subset that was accepted. A batch may scan fewer rows than
 * asked, when the row budget, the meta scope or the entry budget ends the prefix earlier: then it ends BEFORE the first row that did
 * not fit, every row up to there is in scanned_ids (the rejected and the filtered out ones included), the cursor never jumps over a
 * row that was not processed, "exhausted" is false while such a row is left, and the next call reads it again. A first row, a first
 * capability value, a first entry or a first candidate post that does not fit its budget is not skipped, shortened or answered as an
 * empty result: the call fails with the fixed SourceError MEMORY_BUDGET (a candidate post that is too big raises it from the
 * reader, unchanged, and fails the call wherever in the batch that user is: the source never drops a user for it and never retries
 * with a shorter prefix, the next call would reach the same user as its first). Every other failure of the query, the scope or the
 * reader is the SourceError they raise; what a callback of WordPress or of another plugin throws reaches the caller as it was thrown,
 * after everything the scope and the readers hooked or lent was taken away.
 *
 * The four budgets are separate and bound only what the product itself loads: the rows of the users of a batch (UserRows, 8 MiB by
 * default), the capability values of a batch (the meta scope, 2 MiB), the one candidate post that is held at a time (AuthorPostProbe, 2
 * MiB for its raw row, not for the whole batch) and the entries of a batch (4 MiB). They are not a promise about the peak memory of PHP
 * or of the whole request and do not bound what a callback of another plugin allocates.
 *
 * An optional last constructor argument, a Closure that is null by default, lets a caller that shows the entries to people (the
 * HTML sitemap) learn their labels without a second read: once the batch is built, the Closure is called with (source key, user ID,
 * public name) for each entry of THAT batch, one at a time, with the very name the shared author policy validated for that user
 * (the "author" of the context of ObjectContexts::policy_author(): the public display name that is not empty, not an e-mail
 * address and was already judged safe by AuthorEligibility), never a second name filter, a second user query, the login, the
 * e-mail address or any other profile field. A user that was rejected, left out or cut from the batch is never announced,
 * nothing is kept between calls, and an exception of the Closure reaches the caller of next() as it was thrown, after the scope
 * of the batch was closed. Without the Closure (the XML sitemap) no name is collected and nothing is called: the entries, the
 * budgets and the bytes of the XML are exactly what they were.
 *
 * Nothing is kept: the constructor only stores what it is given (no hook, no option, no query, no global, no cache), a call reads the
 * store as it is at that moment, and the same call on the same store gives the same batch. Whether a plan that was built from one call
 * still describes the store when a window is rendered is found by the window renderer; this class makes no snapshot. When the sitemap
 * module is off, the author sitemap is not chosen, the author archives are noindex or the site is not public, next() answers with an
 * empty batch that is exhausted and does nothing else: no query, no user, no meta, no post, no address.
 *
 * Limits, none of them a promise of more: a single site only (UserQuery refuses a multisite network and nothing is claimed for one);
 * the public nicename that WordPress derives from the login is the normal address of a user archive and is not hidden here, so the
 * source makes no promise that a login stays private; metadata_exists() of a scoped key is not answered like core (see UserMetaScope);
 * the users of a batch are all in memory at once (at most 500); the raw user row of a user whose row was lent to the cache is the
 * measured one for as long as the call runs and no longer; a filter of get_users, of the name, of the address or of the candidate
 * query is trusted code and its work is outside the budgets; no object cache driver is claimed. Serving the XML (routes, headers,
 * robots.txt, caches) is not done here.
 */
final class UserSource implements Source {

	/**
	 * The default budget for the rows of the users of one batch: 8 MiB.
	 */
	public const ROW_BUDGET = 8388608;

	/**
	 * The default budget for the capability values of the users of one batch: 2 MiB.
	 */
	public const META_BUDGET = 2097152;

	/**
	 * The default budget for the raw row of the one candidate post that is held at a time: 2 MiB.
	 */
	public const POST_BUDGET = 2097152;

	/**
	 * The default budget for the entries of one batch: 4 MiB.
	 */
	public const ENTRY_BUDGET = 4194304;

	/**
	 * The most rows one batch may scan, the limit of UserQuery.
	 */
	private const MAX_LIMIT = 500;

	/**
	 * The fixed text of the refusal of a cursor below 0 or a limit below 1.
	 */
	private const INVALID_ARGUMENTS = 'A sitemap user source needs a cursor of at least 0 and a limit of at least 1.';

	/**
	 * The fixed text of the refusal of a budget below 1.
	 */
	private const INVALID_BUDGET = 'The budgets of a sitemap user source must be whole numbers of at least 1.';

	/**
	 * Creates the source. It only stores what it is given.
	 *
	 * @param wpdb                 $database     The database of WordPress; it has to be the global one, for that is the one WP_User_Query and WP_Query ask.
	 * @param Settings             $settings     The settings of the product as they are for this source: the module switch, the author choice and the indexing settings.
	 * @param string|null          $home_url     The absolute home URL of the site as it is served (the external root, never the WordPress core path); null to ask WordPress for home_url( '/' ) at every call of next().
	 * @param int                  $row_budget   The most raw bytes the rows of a batch may take, at least 1; see UserRows.
	 * @param int                  $meta_budget  The most bytes the capability values of a batch may take, at least 1; see UserMetaScope.
	 * @param int                  $post_budget  The most raw bytes the one candidate post of a user may take, at least 1; see PostRows.
	 * @param int                  $entry_budget The most bytes the entries of a batch may take (addresses and a fixed share for each), at least 1.
	 * @param Closure|null         $labels       Called with (source key, user ID, public name) for each entry of a returned batch, after the batch was built; null (the default) for none: then nothing is collected.
	 * @param LanguageService|null $language     The multilingual layer, null for none; handed only to the AuthorPostProbe of the candidate post as it is, and never asked here. The user list (UserQuery) and the identity of the author index do not depend on a language.
	 * @param OperationFrame|null  $frame        The language of the operation (see OperationFrame), null for none; handed to AuthorPostProbe as the same object, never captured or resolved again here.
	 */
	public function __construct(
		private readonly wpdb $database,
		private readonly Settings $settings,
		private readonly ?string $home_url = null,
		private readonly int $row_budget = self::ROW_BUDGET,
		private readonly int $meta_budget = self::META_BUDGET,
		private readonly int $post_budget = self::POST_BUDGET,
		private readonly int $entry_budget = self::ENTRY_BUDGET,
		private readonly ?Closure $labels = null,
		private readonly ?LanguageService $language = null,
		private readonly ?OperationFrame $frame = null,
	) {
	}

	/**
	 * The source of the author archives with the production defaults: the accepted query, the bounded readers, the default budgets
	 * and the home URL that WordPress reports at every call. It only builds an object: no hook, no option, no query and no cache is
	 * touched.
	 *
	 * @param wpdb                 $database The database of WordPress; it has to be the global one.
	 * @param Settings             $settings The settings of the product.
	 * @param Closure|null         $labels   The observer of the labels of the returned entries (see the constructor), null for none.
	 * @param LanguageService|null $language The multilingual layer (see the constructor), null for none.
	 * @param OperationFrame|null  $frame    The language of the operation (see the constructor), null for none.
	 */
	public static function for_users( wpdb $database, Settings $settings, ?Closure $labels = null, ?LanguageService $language = null, ?OperationFrame $frame = null ): self {
		return new self( $database, $settings, labels: $labels, language: $language, frame: $frame );
	}

	/**
	 * The identifier of the source for the plan: "users", the name that Plan and Route know for the sitemap of the authors.
	 */
	public function key(): string {
		return 'users';
	}

	/**
	 * Reads the next batch: the users whose ID is greater than $after_id, in ascending order, at most $limit of them (and at most
	 * 500), cut short where a budget ends.
	 *
	 * @param int $after_id The cursor: the last scanned ID before this batch, at least 0.
	 * @param int $limit    The most rows the batch may scan, at least 1.
	 * @return SourceBatch The batch.
	 * @throws InvalidArgumentException When the cursor is negative, the limit is below 1 or a budget is below 1; checked before anything is asked of WordPress or the database.
	 * @throws SourceError When the query, the scope or a reader fails or the rows do not correspond to the scanned IDs; a first row, first capability value, first candidate post or first entry that does not fit its budget is MEMORY_BUDGET.
	 */
	public function next( int $after_id, int $limit ): SourceBatch {
		$this->check( $after_id, $limit );

		if ( ! $this->enabled() ) {
			return SourceBatch::create( $after_id, array(), array(), true );
		}

		$read = ( new UserQuery( $this->database ) )->read( $after_id, min( $limit, self::MAX_LIMIT ), $this->row_budget );

		$this->corresponding( $after_id, $read['scanned_ids'], $read['rows'] );

		if ( array() === $read['scanned_ids'] ) {
			return SourceBatch::create( $after_id, array(), array(), $read['exhausted'] );
		}

		$scope   = $this->scope( $read['rows'] );
		$covered = $scope->covered();
		$users   = array_slice( $read['rows'], 0, $covered );
		$home    = $this->home_url ?? home_url( '/' );
		$decided = array(
			'entries' => array(),
			'stop'    => null,
			'names'   => array(),
		);

		$scope->run(
			function () use ( $users, $home, &$decided ): void {
				$decided = $this->decided( $users, $home );
			}
		);

		$stop = PostSource::earlier( PostSource::first_uncovered( $read['scanned_ids'], $covered ), $decided['stop'] );

		$batch = SourceBatch::create( $after_id, PostSource::scanned_before( $read['scanned_ids'], $stop ), $decided['entries'], $read['exhausted'] && null === $stop );

		if ( null !== $this->labels ) {
			PostSource::announce( $this->labels, $this->key(), $batch, $decided['names'], false );
		}

		return $batch;
	}

	/**
	 * The fixed text of the refusal of the arguments, null when they are fine, a pure function. The cursor and the limit are judged
	 * first, then the four budgets.
	 *
	 * @param int $after_id     The cursor.
	 * @param int $limit        The limit.
	 * @param int $row_budget   The row budget.
	 * @param int $meta_budget  The meta budget.
	 * @param int $post_budget  The post budget.
	 * @param int $entry_budget The entry budget.
	 */
	public static function refusal( int $after_id, int $limit, int $row_budget, int $meta_budget, int $post_budget, int $entry_budget ): ?string {
		if ( $after_id < 0 || $limit < 1 ) {
			return self::INVALID_ARGUMENTS;
		}

		return min( $row_budget, $meta_budget, $post_budget, $entry_budget ) < 1 ? self::INVALID_BUDGET : null;
	}

	/**
	 * Whether the rows of a query answer correspond to its scanned IDs, a pure function over the two lists: both are lists of the
	 * same length, the scanned IDs are whole numbers that rise strictly from above the cursor, every row is a plain stdClass and the
	 * ID cell of each row (a whole number, or the canonical digits of one) is the scanned ID at the same place. Nothing is repaired
	 * or sorted, and no other cell of a row is read.
	 *
	 * @param int          $after_id The cursor the rows follow.
	 * @param array<mixed> $ids      The scanned IDs.
	 * @param array<mixed> $rows     The raw rows.
	 */
	public static function rows_correspond( int $after_id, array $ids, array $rows ): bool {
		if ( ! array_is_list( $ids ) || ! array_is_list( $rows ) || count( $ids ) !== count( $rows ) ) {
			return false;
		}

		$previous = $after_id;

		foreach ( $ids as $position => $id ) {
			$row = $rows[ $position ];

			if ( ! is_int( $id ) || $id <= $previous || ! $row instanceof stdClass || self::row_id( $row ) !== $id ) {
				return false;
			}

			$previous = $id;
		}

		return true;
	}

	/**
	 * The ID of a raw row: its ID cell when that is a positive whole number or the canonical digits of one, null otherwise, a pure
	 * function.
	 *
	 * @param stdClass $row The raw row.
	 */
	private static function row_id( stdClass $row ): ?int {
		$cell = $row->ID ?? null;

		if ( is_int( $cell ) ) {
			return $cell > 0 ? $cell : null;
		}

		return is_string( $cell ) && 1 === preg_match( '/^[1-9][0-9]*$/D', $cell ) && (string) (int) $cell === $cell ? (int) $cell : null;
	}

	/**
	 * Refuses what the caller got wrong, with a fixed text.
	 *
	 * @param int $after_id The cursor.
	 * @param int $limit    The limit.
	 * @throws InvalidArgumentException When the cursor is negative, the limit is below 1 or a budget is below 1.
	 */
	private function check( int $after_id, int $limit ): void {
		$refusal = self::refusal( $after_id, $limit, $this->row_budget, $this->meta_budget, $this->post_budget, $this->entry_budget );

		if ( null === $refusal ) {
			return;
		}

		$error = new InvalidArgumentException( $refusal );

		throw $error;
	}

	/**
	 * Whether the source is on: the module switch, the choice of the author sitemap, author archives that are not noindex, and a
	 * public site. Nothing is queried and no user, meta, post or address is read to find out.
	 */
	private function enabled(): bool {
		return $this->settings->sitemap_enabled()
			&& $this->settings->sitemap_authors()
			&& ! $this->settings->noindex_author_archives()
			&& (bool) get_option( 'blog_public' );
	}

	/**
	 * Requires the rows of the query answer to correspond to its scanned IDs.
	 *
	 * @param int          $after_id The cursor.
	 * @param array<mixed> $ids      The scanned IDs.
	 * @param array<mixed> $rows     The raw rows.
	 * @throws SourceError ORDER_BROKEN when they do not.
	 */
	private function corresponding( int $after_id, array $ids, array $rows ): void {
		if ( ! self::rows_correspond( $after_id, $ids, $rows ) ) {
			throw SourceError::order_broken();
		}
	}

	/**
	 * The meta scope of the rows of the batch, which has to cover at least the first of them: a first row whose capability value
	 * does not fit is a failure of the reader already, and a scope that covers none would stall the cursor.
	 *
	 * @param stdClass[] $rows The raw rows, ascending, at least one.
	 * @throws SourceError MEMORY_BUDGET when the scope covers no row; what UserMetaScope::prepare() raises.
	 */
	private function scope( array $rows ): UserMetaScope {
		$scope = UserMetaScope::prepare( $this->database, $rows, array(), $this->meta_budget );

		if ( $scope->covered() < 1 ) {
			throw SourceError::memory_budget();
		}

		return $scope;
	}

	/**
	 * The candidate post of the author policy: the one post that makes an author eligible, read with its row measured against the
	 * post budget. The policy calls this only when the answer can matter.
	 *
	 * @param int      $user_id The author.
	 * @param string[] $types   The post types the archive lists.
	 * @throws SourceError What AuthorPostProbe raises (MEMORY_BUDGET when the row alone is above the budget); it reaches the caller as it is.
	 */
	private function candidate( int $user_id, array $types ): ?WP_Post {
		return ( new AuthorPostProbe( $this->database, $this->language, $this->frame ) )->read( $user_id, $types, $this->post_budget );
	}

	/**
	 * The user that get_userdata() gives for a measured row: a WP_User of that very ID. Nothing is repaired.
	 *
	 * @param int $id The ID of the measured row.
	 * @throws SourceError QUERY_FAILED when the answer is not a WP_User; ORDER_BROKEN when it is the user of another ID.
	 */
	private function user( int $id ): WP_User {
		$user = get_userdata( $id );

		if ( ! $user instanceof WP_User ) {
			throw SourceError::query_failed();
		}

		if ( $user->ID !== $id ) {
			throw SourceError::order_broken();
		}

		return $user;
	}

	/**
	 * Judges every covered user with the shared policy and makes the entries of the accepted ones, counting them against the entry
	 * budget as they are made. It runs inside the meta scope.
	 *
	 * @param stdClass[] $users The raw rows of the covered users, ascending.
	 * @param string     $home  The absolute home URL.
	 * @return array{entries: Entry[], stop: int|null, names: array<int, string>} The entries in ascending order, the ID where the batch ends because an entry did not fit after the others (null for none), and, only while an observer of the labels is given, the public name the policy validated for each entry by ID (empty otherwise).
	 * @throws SourceError MEMORY_BUDGET when the first entry does not fit the budget; the errors of the user, of the policy and of the candidate reader.
	 */
	private function decided( array $users, string $home ): array {
		$entries = array();
		$names   = array();
		$left    = $this->entry_budget;
		$stop    = null;

		foreach ( $users as $row ) {
			$id       = (int) $row->ID;
			$context  = ObjectContexts::policy_author( $this->user( $id ), $this->settings, true, '', $this->candidate( ... ) );
			$decision = Indexing::decide( $context, $this->settings );

			$entry = Eligibility::accept( $id, $decision, $home );

			if ( ! $entry instanceof Entry ) {
				continue;
			}

			$cost = PostSource::cost( $entry );

			if ( $cost > $left ) {
				if ( array() === $entries ) {
					throw SourceError::memory_budget();
				}

				// This entry does not fit after the others: it, and every row after it, is left for the next call.
				$stop = $id;

				break;
			}

			$left -= $cost;

			$entries[] = $entry;

			if ( null !== $this->labels ) {
				$names[ $id ] = $context->author;
			}
		}

		return array(
			'entries' => $entries,
			'stop'    => $stop,
			'names'   => $names,
		);
	}
}
