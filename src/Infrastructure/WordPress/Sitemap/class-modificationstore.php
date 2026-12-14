<?php
/**
 * The store of the derived modification record of a post: one small post meta row, written one exact row at a time.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Sitemap;

use Closure;
use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Domain\Sitemap\Lastmod;
use MagneroSEO\Domain\Sitemap\ModificationRecord;
use MagneroSEO\Infrastructure\WordPress\Access\AuthorityContext;
use MagneroSEO\Infrastructure\WordPress\Analysis\MetaDocuments;
use Throwable;
use wpdb;

/**
 * Reads and writes the modification record of a post (ModificationRecord): the row of the exact key "_magneroseo_modified", one
 * per post, 128 bytes at most, a hash, the recipe that made it and a time and never the text of the post. A record that an older recipe
 * of MeaningfulChange made (the recipe 1, 2, 3 or 4) is read as it is (the sitemap never writes) and is settled only by a write that carries the
 * fingerprint of the same state by THAT recipe, decided inside the compare-and-swap of its exact row (see ModificationRecord): a new recipe moves no date.
 * The writer hands in the evidence of every older recipe (the exact map of MeaningfulChange::historical_fingerprints(), computed from one snapshot of the
 * state), and the callback, which runs on the exact text the row holds, picks the one of the recipe of THAT record: the store never reads the row before the
 * compare-and-swap to choose a recipe, because the row can change in between. It is derived data and the product does not
 * need it: a missing, refused or lost record only means that the sitemap uses the modification time WordPress keeps.
 *
 * Every change is decided on a fresh read of the exact row (found on bytes, never by the collation-insensitive "key and object"
 * lookup, so a look-alike key of the same post is never touched) and written with a compare-and-swap on its exact stored text
 * (MetaDocuments::update() for the store of for_site(), the legacy path, unchanged; ModificationRows::update() for the store of for_origin(), the adapter that holds
 * a clone of a captured site and proves it: this class only supplies the pure callback of ModificationRecord, the recipes and the compare-and-swap rules of the domain
 * stay the same on both). So a writer that
 * changed the row in between costs a refused write (CONFLICT after three tries), never an overwrite. Two rows of the key are a
 * damaged state (CORRUPT) that is reported and left alone; a stored text that is not a valid record of this version, or whose
 * stamp is after the clock, is refused (REFUSED) and never replaced. Known limit, the one of MetaDocuments: post meta has no
 * unique index, so two requests that create the first row of one post at the same moment can both insert; each looks again and
 * takes back its own row, so normally one record remains and in the worst interleaving none (the next meaningful change writes it).
 *
 * The clock is injected (a Closure that answers Unix seconds) so a test never waits for a second to pass; an answer that is not
 * a whole number from 1 to 253402300799 is no time, and then nothing is written and no stamp is trusted. There is no allowance
 * for a future: a stamp after the clock is not published and not overwritten. Nothing here is a counter and nothing claims more
 * than the compare-and-swap of one row: two requests that change one post in the same second give the same second.
 *
 * Reading for a sitemap (lastmod_of(), duplicated()) writes nothing, ever. lastmod_of() decodes the text that a bounded reader
 * gives it; because that reader (MetaRows) answers the first row of the key only, duplicated() is the second half of the read: one
 * bounded statement for the whole batch of posts that names those that have more than one row of the key (a damaged state, not a
 * record), so that a duplicate is never trusted by the reader while the writer calls it corrupt.
 */
final class ModificationStore {

	/**
	 * The post meta key of the record.
	 */
	public const KEY = OwnedData::META_MODIFIED;

	/**
	 * A new or changed record was stored.
	 */
	public const WRITTEN = MetaDocuments::WRITTEN;

	/**
	 * Nothing had to be written: the state is the recorded one, a record exists that a pin leaves, or the text is the same.
	 */
	public const UNCHANGED = MetaDocuments::UNCHANGED;

	/**
	 * The stored text is not this version's to replace (not a valid record, or after the clock), or the arguments were not valid.
	 */
	public const REFUSED = MetaDocuments::REFUSED;

	/**
	 * Another writer kept changing the row, and the write gave up after its tries.
	 */
	public const CONFLICT = MetaDocuments::CONFLICT;

	/**
	 * The post has more than one row of the key.
	 */
	public const CORRUPT = MetaDocuments::CORRUPT;

	/**
	 * The row could not be written, or there is no clock.
	 */
	public const FAILED = MetaDocuments::FAILED;

	/**
	 * The most posts one call of duplicated() may ask about: the most posts of one batch of a post source.
	 */
	public const MAX_POSTS = 500;

	/**
	 * Creates the store.
	 *
	 * @param Closure $update     Changes the document of a post with a compare-and-swap: ( int $post_id, string $key, callable $change, int $tries ): string, the contract of MetaDocuments::update().
	 * @param Closure $read       The cached view of the document of a post: ( int $post_id, string $key ): array{count: int, value: string|null}, the contract of MetaDocuments::read().
	 * @param Closure $clock      Answers the time in Unix seconds, with nothing.
	 * @param Closure $duplicates Names the posts of a list that have more than one row of the key: ( list<int> $post_ids ): list<int>|null, null when that cannot be told.
	 */
	public function __construct(
		private readonly Closure $update,
		private readonly Closure $read,
		private readonly Closure $clock,
		private readonly Closure $duplicates,
	) {
	}

	/**
	 * The store of this site: the rows of the post meta table through MetaDocuments, the database for the duplicate check, and the
	 * clock of the server unless one is given. It only builds objects: nothing is read.
	 *
	 * @param wpdb         $database The database of WordPress (the global one).
	 * @param Closure|null $clock    Answers the time in Unix seconds; null for the clock of the server.
	 */
	public static function for_site( wpdb $database, ?Closure $clock = null ): self {
		$documents = new MetaDocuments();

		return new self(
			$documents->update( ... ),
			$documents->read( ... ),
			$clock ?? static fn (): int => time(),
			static fn ( array $post_ids ): ?array => self::duplicated_rows( $database, $post_ids )
		);
	}

	/**
	 * The store bound to a captured site: the rows go through ModificationRows, an adapter that holds a clone of the origin, so every read and write is proved against the
	 * site the origin was captured for and never against whatever site WordPress happens to be on. The origin is cloned here (never pinned, rebound or used for row input and output), the
	 * adapter gets that same clone, and the clock asks the clone whether it still holds before and after the injected callback (or the time of the server) and answers null,
	 * which is no time, when it does not or when anything throws: no stamp is invented and a clock of the wrong site never makes a write. It only builds objects: nothing is read.
	 * The clock does not serialize the store; the compare-and-swap of the adapter is the only guard of a row.
	 *
	 * @param AuthorityContext $origin The captured site (AuthorityContext::pinned()).
	 * @param Closure|null     $clock  Answers the time in Unix seconds; null for the clock of the server.
	 */
	public static function for_origin( AuthorityContext $origin, ?Closure $clock = null ): self {
		$owned = clone $origin;
		$rows  = new ModificationRows( $owned );

		return new self(
			$rows->update( ... ),
			$rows->read( ... ),
			static function () use ( $owned, $clock ): ?int {
				try {
					if ( ! $owned->holds() ) {
						return null;
					}

					$now = null === $clock ? time() : $clock();

					if ( ! $owned->holds() ) {
						return null;
					}

					return is_int( $now ) ? $now : null;
				} catch ( Throwable ) {
					return null;
				}
			},
			$rows->duplicates( ... )
		);
	}

	/**
	 * The clock, or null when it does not answer a time that a stamp can hold.
	 */
	public function now(): ?int {
		$now = ( $this->clock )();

		return is_int( $now ) && $now >= 1 && $now <= Lastmod::MAX_TIMESTAMP ? $now : null;
	}

	/**
	 * Records that a post was seen in a meaningful state: creates the record, or replaces it when the state changed (see
	 * ModificationRecord::advance()), with the time of the clock. The decision is made inside the compare-and-swap, on the exact
	 * text that is stored now.
	 *
	 * A record that an older recipe of MeaningfulChange made is settled in the same compare-and-swap (see ModificationRecord::advance()): the caller hands in the fingerprint of
	 * the same state by each older recipe, and the callback, which runs on the exact text of the row (again, when the row changed in between), picks the one of the recipe of the
	 * record it finds there and decides whether the state is the one the old record describes (the old date is kept) or not (the clock). Nothing is read before the
	 * compare-and-swap that could race it, and a recipe whose evidence is not given is never judged by another recipe's.
	 *
	 * @param int                          $post_id     Post ID.
	 * @param string                       $fingerprint The fingerprint of the state (MeaningfulChange::fingerprint()).
	 * @param bool                         $changed     Whether the caller has proof that the state differs from the one before the event.
	 * @param string|null                  $legacy      The fingerprint of the same state by the first recipe (MeaningfulChange::legacy_fingerprint()), the evidence of the recipe 1 and of no other recipe; null when the caller can not give it. The signature of the callers that only know the first recipe.
	 * @param array<array-key, mixed>|null $historical  The exact evidence map of the older recipes, MeaningfulChange::historical_fingerprints(): the keys 1 to 4, each the fingerprint of the same state by that recipe, from the same post, SEO document, featured image, schema digest and digest of the template nodes as $fingerprint. With none for the recipe of the record that is stored, a record of an older recipe is left as it is (unless $changed). An invalid map, or one that contradicts $legacy, is REFUSED.
	 * @return string WRITTEN, UNCHANGED, REFUSED, CONFLICT, CORRUPT or FAILED.
	 */
	public function stamp( int $post_id, string $fingerprint, bool $changed, ?string $legacy = null, ?array $historical = null ): string {
		$now = $this->now();

		if ( null === $now || $post_id < 1 ) {
			return self::FAILED;
		}

		return $this->change( $post_id, static fn ( ?string $current ): string|false|null => ModificationRecord::advance( $current, $fingerprint, $now, $changed, $legacy, $historical ) );
	}

	/**
	 * Settles a post whose save changed nothing meaningful (see ModificationRecord::reconcile()), decided inside the compare-and-swap
	 * on the exact stored text: with no record, the date the post had before the save is pinned (when there is one); with a record
	 * of the same state nothing is written; with a record of another state (a change that was not seen when it happened) the record
	 * is replaced with the state and the clock; whatever is not this version's to replace is refused and left.
	 *
	 * A record of an older recipe is judged by that recipe inside the same compare-and-swap (the same rule as stamp(), the evidence of the recipe of the record found there): a
	 * save that changed nothing then keeps the date of the old record and only gives it the current form; the one thing a recipe change never does is move a date.
	 *
	 * @param int                          $post_id     Post ID.
	 * @param string                       $fingerprint The fingerprint of the state, the same before and after the save.
	 * @param int|null                     $pin         The date to pin when there is no record, Unix seconds; null for none.
	 * @param string|null                  $legacy      The fingerprint of the same state by the first recipe (MeaningfulChange::legacy_fingerprint()), the evidence of the recipe 1 only; null when the caller can not give it.
	 * @param array<array-key, mixed>|null $historical  The exact evidence map of the older recipes, keys 1 to 4 (see stamp()); null for none.
	 * @return string WRITTEN, UNCHANGED, REFUSED, CONFLICT, CORRUPT or FAILED.
	 */
	public function reconcile( int $post_id, string $fingerprint, ?int $pin, ?string $legacy = null, ?array $historical = null ): string {
		$now = $this->now();

		if ( null === $now || $post_id < 1 ) {
			return self::FAILED;
		}

		return $this->change( $post_id, static fn ( ?string $current ): string|false|null => ModificationRecord::reconcile( $current, $fingerprint, $pin, $now, $legacy, $historical ) );
	}

	/**
	 * Records the effect of a commit of the schema template library on a post (see ModificationRecord::propagate()), decided inside the compare-and-swap on the exact stored text:
	 * the date is the time of the commit and not the time the post is looked at, a second run of the same arguments writes nothing, and a date never moves back. Nothing is read
	 * before the compare-and-swap that could race it.
	 *
	 * @param int                          $post_id     Post ID.
	 * @param string                       $fingerprint The fingerprint of the state of the page now, the template nodes under the live library included (MeaningfulChange::fingerprint()).
	 * @param int                          $at          The time of the commit, Unix seconds.
	 * @param bool                         $proof       Whether the template nodes of the page differ before and after the commit.
	 * @param array<array-key, mixed>|null $historical  The exact evidence map of the older recipes, keys 1 to 4 (see stamp()); null for none.
	 * @param int|null                     $floor       The date the sitemap shows for the post without a record (the modification time WordPress keeps), Unix seconds; null for none.
	 * @return string WRITTEN, UNCHANGED, REFUSED, CONFLICT, CORRUPT or FAILED.
	 */
	public function propagate( int $post_id, string $fingerprint, int $at, bool $proof, ?array $historical = null, ?int $floor = null ): string {
		$now = $this->now();

		if ( null === $now || $post_id < 1 ) {
			return self::FAILED;
		}

		return $this->change( $post_id, static fn ( ?string $current ): string|false|null => ModificationRecord::propagate( $current, $fingerprint, $at, $now, $proof, $historical, $floor ) );
	}

	/**
	 * The canonical lastmod of a stored record for a sitemap, or null when there is no record, it is not a valid record of this
	 * version, its stamp is after the clock or there is no clock. It reads nothing and writes nothing: the text comes from the caller.
	 *
	 * @param mixed $raw The stored value of the key, any type (an empty text for a post without a row).
	 */
	public function lastmod_of( mixed $raw ): ?string {
		$now = $this->now();

		return null === $now ? null : ModificationRecord::lastmod_of( $raw, $now );
	}

	/**
	 * The posts of a list that have more than one row of the key: a damaged state, so none of their records is to be trusted. One
	 * statement for the whole list (at most MAX_POSTS posts, no query per post), which reads only the IDs of the posts that have a
	 * duplicate, on the exact bytes of the key; nothing is written.
	 *
	 * @param int[] $post_ids The posts, positive whole numbers.
	 * @return int[]|null The IDs among them that have more than one row of the key; null when that could not be told (a database
	 *                    error, an answer that is not what was asked, a list that is too long or not made of posts), in which case no
	 *                    record of the list may be trusted.
	 */
	public function duplicated( array $post_ids ): ?array {
		$ids = array_values( $post_ids );

		if ( array() === $ids ) {
			return array();
		}

		foreach ( $ids as $id ) {
			if ( ! is_int( $id ) || $id < 1 ) {
				return null;
			}
		}

		if ( count( $ids ) > self::MAX_POSTS ) {
			return null;
		}

		$found = ( $this->duplicates )( $ids );

		if ( ! is_array( $found ) ) {
			return null;
		}

		$wanted = array_flip( $ids );
		$named  = array();

		foreach ( $found as $id ) {
			if ( ! is_int( $id ) || ! isset( $wanted[ $id ] ) ) {
				return null;
			}

			$named[ $id ] = $id;
		}

		return array_values( $named );
	}

	/**
	 * The record of a post through the cached view of the meta API, null when the post has no row, several rows or a text that
	 * is not a valid record. For diagnostics and for tests; a write never decides on it.
	 *
	 * @param int $post_id Post ID.
	 */
	public function record_of( int $post_id ): ?ModificationRecord {
		$read = ( $this->read )( $post_id, self::KEY );

		return 1 === $read['count'] ? ModificationRecord::decode( $read['value'] ) : null;
	}

	/**
	 * Runs one compare-and-swap of the row of a post with a pure callback.
	 *
	 * @param int      $post_id Post ID.
	 * @param callable $change  Receives the exact stored text (null for none) and returns the text to store, null or false.
	 * @return string The status of the write.
	 */
	private function change( int $post_id, callable $change ): string {
		return ( $this->update )( $post_id, self::KEY, $change, 3 );
	}

	/**
	 * Asks the database which of the posts have more than one row of the exact key (the production side of duplicated()): one
	 * prepared statement, the IDs only, the key matched on its bytes next to the collation aware match that lets the index be used.
	 *
	 * @param wpdb  $database The database.
	 * @param int[] $post_ids The posts, a list of 1 to MAX_POSTS positive whole numbers.
	 * @return int[]|null The IDs that have more than one row, ascending; null when the database reports an error or the answer is not a list of IDs.
	 */
	private static function duplicated_rows( wpdb $database, array $post_ids ): ?array {
		$marks     = implode( ',', array_fill( 0, count( $post_ids ), '%d' ) );
		$statement = self::statement(
			$database,
			'SELECT %i AS object_id FROM %i WHERE %i IN (' . $marks . ') AND meta_key = %s AND meta_key = CAST( %s AS BINARY ) GROUP BY %i HAVING COUNT(*) > 1 ORDER BY %i ASC',
			...array_merge( array( 'post_id', $database->postmeta, 'post_id' ), $post_ids, array( self::KEY, self::KEY, 'post_id', 'post_id' ) )
		);

		if ( null === $statement ) {
			return null;
		}

		$found = $database->get_results( $statement, ARRAY_A );

		if ( '' !== $database->last_error || ! is_array( $found ) ) {
			return null;
		}

		$ids = array();

		foreach ( $found as $row ) {
			$cell = is_array( $row ) && array( 'object_id' ) === array_keys( $row ) ? $row['object_id'] : null;

			if ( is_int( $cell ) ) {
				$ids[] = $cell;
			} elseif ( is_string( $cell ) && 1 === preg_match( '/\A[1-9][0-9]{0,17}\z/', $cell ) ) {
				$ids[] = (int) $cell;
			} else {
				return null;
			}
		}

		return $ids;
	}

	/**
	 * Fills the placeholders of a statement made of literal text and placeholders only: whole numbers, texts and table names.
	 *
	 * @param wpdb       $database The database.
	 * @param string     $format   Statement with %d, %s and %i placeholders only.
	 * @param int|string ...$values One value for each placeholder.
	 * @return string|null The statement, null when the database gives none.
	 */
	private static function statement( wpdb $database, string $format, int|string ...$values ): ?string {
		$statement = $database->prepare( $format, ...$values );

		return is_string( $statement ) ? $statement : null;
	}
}
