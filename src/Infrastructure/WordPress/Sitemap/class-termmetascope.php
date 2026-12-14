<?php
/**
 * A scope in which the single reads of a few exact term meta keys are answered from bounded rows.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Sitemap;

use Closure;
use InvalidArgumentException;
use MagneroSEO\Domain\Sitemap\SourceError;
use Throwable;
use WP_Term;
use wpdb;

/**
 * The term counterpart of MetaScope. It lets WordPress code that reads term meta the normal way (get_term_meta( $id, $key, true ))
 * run over a batch of terms WITHOUT the meta API loading every key of every term: the rows of the wanted keys are read first by
 * MetaRows (the reader of the term meta table, MetaRows::for_terms(), measured on the database server, within a budget), and for
 * the time of one run() call a filter answers from them.
 *
 * The filter is "get_term_metadata" and it answers a single read of one of the scoped keys for one of the covered terms. It sits
 * at the very last priority, so everything that ran before it has had its say: a non-null value that an earlier filter returned
 * is returned as it is and nothing is answered here. The answer is a one element list holding the value, because core unwraps a
 * list that a filter returns for a single read (it takes its first element); so an array value (a stored document) comes out as
 * the document, exactly as the cache path of core returns it. The value is the first row of the exact key by meta_id, passed
 * through maybe_unserialize() as core does. A term without a row (or whose row holds NULL, which the meta API treats as no value)
 * gets what core gives for a missing one: the default of get_metadata_default() (an empty text, or what a
 * "default_term_metadata" filter or a registered default says). Nothing else is answered: another key, another term, a read of
 * all the values, a read that is not single and a term that is not covered fall through to core unchanged, and what core does
 * for them (it reads the whole meta of the term into the object cache, as it always does) is not bounded by this class and not
 * part of any budget. Nothing is written to a cache: no meta cache entry, not even a partial one that could pass for the whole
 * meta of a term, and no cache priming is short-circuited. As with every filter of this hook, metadata_exists() asks the same
 * question as a single read and gets the same answer.
 *
 * Reading ONE key of a term would also load the meta of every OTHER term that WordPress has queued (WP_Metadata_Lazyloader, filled by
 * ordinary queries; its callback loads the whole meta of all queued terms on the first read and ignores any answer). That
 * happens before this filter can do anything, so every run() also opens a TermLazyloadScope for the covered terms and keys,
 * which keeps exactly those reads away from that eager batch and leaves every other read, and the queue, as core has them.
 * A callback that the scope's own default filter (below) calls with the very value that is being computed falls through to
 * core, and is still protected from the batch.
 *
 * The default of a missing row may have to know the taxonomy of the term (a default registered for one taxonomy does). That
 * lookup goes through get_term(), which would read the whole row of the term (name, description, every shared taxonomy row) when it
 * is not cached, a read the budget has not measured. So, only while a "default_term_metadata" callback exists and only for the
 * term whose default is being asked, the term that the caller already holds is put into the term cache for that one call and
 * removed again afterwards, after a small statement proved that it is the one actual row: exactly one row of the term taxonomy
 * table has this term ID, and its term_taxonomy_id and taxonomy are the held term's (nothing else is read: no name, no
 * description). Anything else (no row, another taxonomy or id, more than one row because an old term ID is shared between taxonomies)
 * is refused with the fixed SourceError ORDER_BROKEN; a term shared between taxonomies is never given a taxonomy by guessing, even
 * where core would pick the one valid. A term that is cached already is not touched and core's normal cached path is used. A cache
 * that refuses the addition (wp_suspend_cache_addition(), a driver that says no) is never answered by letting the lookup read
 * the row: the read fails with the fixed SourceError QUERY_FAILED, with nothing left in the cache. get_term() and its filters
 * (get_term, get_{taxonomy}) and the get_object_subtype() path run as in core, so what they return still counts.
 *
 * Every run() installs its own closure and removes exactly that one, by its own reference, when it ends, whatever way it
 * ends (a callback that throws included), so other hooks, other scopes (also one that runs inside another, for the same
 * terms or for others) and every cache stay as they were. A default filter that asks for the very value it is computing is
 * not answered a second time: that nested read falls through to core.
 *
 * Site lifetime. A scope that covers at least one term is bound to the frame of its reader (MetaRows::frame(): the global database
 * object, the current blog and the term tables, captured at the first valid acquisition) and holds it. prepare() obtains the frame
 * before it reads anything, proves that it is a frame of the term tables of the very database it was given (so that the proof of a
 * term's identity cannot use another handle) and checks it after every reading; run() refuses a frame that changed (the fixed
 * SourceError ORDER_BROKEN) before anything is protected or installed or the body is called, checks it again once the filter is
 * installed and after the body returned, and hands it to the lazy-load protection, which then ignores its own token on another
 * site. A body that throws keeps its own exception: the frame is not checked then, and cleaning up never replaces it. The filter
 * answers only while the frame holds: a read that reaches it on another site (or when the frame cannot be told) gets the value it
 * was given, never a retained value or a default, so a scope of another site, one that runs inside this one included, can answer
 * it. In a frame that holds, the frame is checked again after every call to the outside (maybe_unserialize(), the default filters,
 * the cache, the statement that proves the identity of a term) before an owned value is returned. A scope with nothing covered has
 * no frame and just runs the body.
 *
 * Nothing here switches sites, and nothing deletes or restores a cache entry on a site the scope was not made for: when the frame
 * no longer holds, the term that was put into the term cache for a default stays where it is (a limit, not a promise that it is
 * gone). A term that was put there is taken away again only when the cache still holds exactly what was added (the same class and
 * the same properties of the same types, compared with a detached copy that no caller can reach); an entry that a callback
 * replaced or changed, and any entry that was there before, is left alone. The term is put there only when all its properties are
 * texts, numbers or null, as those of a raw row are.
 *
 * Limits, none of them a promise of more: only the values of the exact scoped keys are bounded; what any other callback of
 * WordPress or of another plugin reads or allocates while the scope runs is outside what the budget measures. A persistent object
 * cache that stores the term for the default call serializes its full row (description included), which the budget does not
 * count either. The scope is about the product's own loading, not about the peak memory of PHP. The scope does not sandbox the
 * body: a body that leaves the site and comes back between two checks, or an outside call that does the same, is not seen, and
 * what a body does before a change of site cannot be rolled back.
 */
final class TermMetaScope {

	/**
	 * The most terms one scope may be asked about (the limit of MetaRows).
	 */
	private const MAX_TERMS = 500;

	/**
	 * The longest meta key the table can hold, in bytes (the limit of MetaRows).
	 */
	private const MAX_KEY_BYTES = 255;

	/**
	 * The fixed text of the refusal of a list of terms that is not a list of complete raw terms in strictly ascending positive order.
	 */
	private const INVALID_TERMS = 'The terms of a term meta scope must be a list of at most 500 raw terms with strictly ascending positive IDs.';

	/**
	 * The fixed text of the refusal of keys that are not a non-empty list of distinct non-empty texts.
	 */
	private const INVALID_KEYS = 'The keys of a term meta scope must be a non-empty list of distinct texts of 1 to 255 bytes.';

	/**
	 * The fixed text of the refusal of a budget below 1.
	 */
	private const INVALID_BUDGET = 'The budget of a term meta scope must be a whole number of at least 1.';

	/**
	 * Creates the scope; use prepare().
	 *
	 * @param wpdb                              $database The database the identity of a term is proved with.
	 * @param string[]                          $keys     The scoped keys.
	 * @param array<string, array<int, string>> $values   The stored text of the first row of each key, by key and term ID.
	 * @param array<int, WP_Term>               $terms    The covered terms by ID.
	 * @param int                               $covered  How many of the terms that were asked about are covered.
	 * @param MetaSiteFrame|null                $frame    The frame the scope is bound to; null only for a scope that covers no term.
	 */
	private function __construct(
		private readonly wpdb $database,
		private readonly array $keys,
		private readonly array $values,
		private readonly array $terms,
		private readonly int $covered,
		private readonly ?MetaSiteFrame $frame = null,
	) {
	}

	/**
	 * Reads the rows of the keys for the longest prefix of the terms that fits the budget and makes the scope of them.
	 *
	 * Each key gets its own reading with the whole budget (see MetaRows::read(): two statements, none for no terms), and the
	 * scope covers the longest prefix that every key covers. A first term that does not fit is a failure of MetaRows, so the
	 * scope covers at least one term when it was given any. Everything is checked before any statement, hook or cache is
	 * touched, in the order terms, keys, budget.
	 *
	 * @param MetaRows  $rows     The reader of term meta rows: MetaRows::for_terms( $database ).
	 * @param wpdb      $database The same database; only the proof of a term's identity for a default uses it.
	 * @param WP_Term[] $terms    The terms, a list of at most 500 complete raw terms (as WP_Term_Query returns them, filter "raw") with strictly ascending positive IDs.
	 * @param string[]  $keys     The exact meta keys: a non-empty list of distinct texts of 1 to 255 bytes.
	 * @param int       $budget   The most bytes the values of each key may take for the prefix, at least 1.
	 * @return self The scope.
	 * @throws InvalidArgumentException When the terms, the keys or the budget are not valid, or MetaRows refuses them.
	 */
	public static function prepare( MetaRows $rows, wpdb $database, array $terms, array $keys, int $budget ): self {
		$refusal = self::refusal( $terms, $keys, $budget );

		if ( null !== $refusal ) {
			$error = new InvalidArgumentException( $refusal );

			throw $error;
		}

		$ids = array();

		foreach ( $terms as $term ) {
			$ids[] = $term->term_id;
		}

		$frame = array() === $ids ? null : self::bind( $rows, $database );

		$covered = count( $ids );
		$values  = array();

		foreach ( $keys as $key ) {
			$read = $rows->read( $key, $ids, $budget );

			$frame?->check();

			$values[ $key ] = $read['values'];
			$covered        = min( $covered, $read['covered'] );
		}

		$answered = array();

		foreach ( array_slice( $terms, 0, $covered ) as $term ) {
			$answered[ $term->term_id ] = $term;
		}

		$frame?->check();

		return new self( $database, $keys, $values, $answered, $covered, $frame );
	}

	/**
	 * The frame of the reader, proved to be one of the term tables of the very database that was given and to hold.
	 *
	 * @param MetaRows $rows     The reader.
	 * @param wpdb     $database The database the scope was asked to prove the identity of a term with.
	 * @throws SourceError ORDER_BROKEN when the frame is not a frame of the term tables of that database or does not hold; what the reader raises when it cannot make a frame.
	 */
	private static function bind( MetaRows $rows, wpdb $database ): MetaSiteFrame {
		$frame = $rows->frame();

		if ( ! $frame->uses( $database, MetaSiteFrame::TERMS ) ) {
			throw SourceError::order_broken();
		}

		$frame->check();

		return $frame;
	}

	/**
	 * How many of the terms that were given to prepare() are covered, counted from the first: the scope answers for those and
	 * for no other. Equal to the number of terms when everything fits.
	 */
	public function covered(): int {
		return $this->covered;
	}

	/**
	 * Runs the body with the filter installed, and removes it again whatever way the body ends. With no covered term nothing is
	 * installed and the body just runs.
	 *
	 * Besides the SourceError below, any other Throwable can leave this method: what the removal of the filter or the closing of
	 * the protection throws, only when nothing else is failing; both are always attempted. That broader contract is declared for
	 * the static analyser in the tag after the standard one.
	 *
	 * @param callable $body The code that reads the meta; what it returns is not used (it keeps its results itself).
	 * @throws SourceError ORDER_BROKEN before anything is protected or installed and before the body runs when the frame of the scope changed, and after the filter was installed, after the body returned or after the cleanup of a normal run when it changed meanwhile (what the body throws is not replaced by it); QUERY_FAILED before the body runs when the lazy-load hook of WordPress has a shape that cannot be protected.
	 * @phpstan-throws SourceError|Throwable
	 */
	public function run( callable $body ): void {
		if ( array() === $this->terms ) {
			$body();

			return;
		}

		$frame = $this->frame;

		if ( null === $frame ) {
			throw SourceError::order_broken();
		}

		$frame->check();

		$busy   = array();
		$answer = $this->answering( $busy, $frame );
		$guard  = TermLazyloadScope::open( array_keys( $this->terms ), $this->keys, $frame );
		$failed = true;

		try {
			add_filter( 'get_term_metadata', $answer, PHP_INT_MAX, 4 );

			$frame->check();

			$body();

			$frame->check();

			$failed = false;
		} finally {
			$cleanup = null;

			try {
				remove_filter( 'get_term_metadata', $answer, PHP_INT_MAX );
			} catch ( Throwable $error ) {
				$cleanup = $error;
			}

			try {
				$guard->close();
			} catch ( Throwable $error ) {
				$cleanup ??= $error;
			}

			if ( null !== $cleanup && ! $failed ) {
				throw $cleanup;
			}
		}

		// Reached only when nothing is failing: the cleanup is an outside call too, so a normal return is owned only if the frame still holds after it.
		$frame->check();
	}

	/**
	 * The fixed text of the refusal of the arguments, null when they are fine.
	 *
	 * @param mixed[] $terms  The terms.
	 * @param mixed[] $keys   The keys.
	 * @param int     $budget The budget.
	 */
	private static function refusal( array $terms, array $keys, int $budget ): ?string {
		if ( count( $terms ) > self::MAX_TERMS || ! array_is_list( $terms ) ) {
			return self::INVALID_TERMS;
		}

		$previous = 0;

		foreach ( $terms as $term ) {
			if ( ! $term instanceof WP_Term || ! self::complete( $term ) || $term->term_id <= $previous ) {
				return self::INVALID_TERMS;
			}

			$previous = $term->term_id;
		}

		if ( array() === $keys || ! array_is_list( $keys ) || count( array_unique( $keys ) ) !== count( $keys ) ) {
			return self::INVALID_KEYS;
		}

		foreach ( $keys as $key ) {
			if ( ! is_string( $key ) || '' === $key || strlen( $key ) > self::MAX_KEY_BYTES ) {
				return self::INVALID_KEYS;
			}
		}

		return $budget < 1 ? self::INVALID_BUDGET : null;
	}

	/**
	 * Whether the term has the shape of a complete raw term of the term query: whole number IDs, texts for the taxonomy, the name,
	 * the slug and the description, and the "raw" filter.
	 *
	 * @param WP_Term $term The term.
	 */
	private static function complete( WP_Term $term ): bool {
		return is_int( $term->term_id )
			&& $term->term_id > 0
			&& is_int( $term->term_taxonomy_id )
			&& $term->term_taxonomy_id > 0
			&& is_string( $term->taxonomy )
			&& '' !== $term->taxonomy
			&& is_string( $term->name )
			&& is_string( $term->slug )
			&& is_string( $term->description )
			&& 'raw' === $term->filter;
	}

	/**
	 * The callback of "get_term_metadata": the answer for a single read of a scoped key of a covered term that no earlier
	 * filter answered.
	 *
	 * A read that reaches it while the frame of the scope does not hold (another site, or a frame that cannot be told) is not
	 * answered: the value it was given is returned, with no retained value, no default and no cache touched.
	 *
	 * @param array<string, true> &$busy The reads whose default is being computed right now, by term ID and key.
	 * @param MetaSiteFrame       $frame The frame of the scope.
	 * @return Closure The callback; it (not this method) throws the SourceError ORDER_BROKEN when the frame stops holding while an owned answer is being made.
	 */
	private function answering( array &$busy, MetaSiteFrame $frame ): Closure {
		return function ( mixed $check, mixed $object_id = 0, mixed $meta_key = '', mixed $single = false ) use ( &$busy, $frame ): mixed {
			if ( null !== $check || ! $single || ! is_int( $object_id ) || ! is_string( $meta_key ) || ! isset( $this->terms[ $object_id ] ) || ! in_array( $meta_key, $this->keys, true ) ) {
				return $check;
			}

			$guard = $object_id . ':' . $meta_key;

			if ( isset( $busy[ $guard ] ) ) {
				return $check;
			}

			if ( ! $frame->holds() ) {
				return $check;
			}

			$stored = $this->values[ $meta_key ][ $object_id ] ?? null;

			if ( is_string( $stored ) ) {
				$value = maybe_unserialize( $stored );

				$frame->check();

				return array( $value );
			}

			$busy[ $guard ] = true;

			try {
				$value = $this->default_of( $this->terms[ $object_id ], $meta_key, $frame );
			} finally {
				unset( $busy[ $guard ] );
			}

			// The default and its cleanup have both returned: the answer is owned only if the frame still holds after them.
			$frame->check();

			return array( $value );
		};
	}

	/**
	 * What core gives for a term that has no row of the key: the default of get_metadata_default(). Without any
	 * "default_term_metadata" callback that is the empty text of core and nothing is asked of WordPress. With one, the term that
	 * the caller holds stands in the term cache for that one call (when it is not cached already and a small statement proved it
	 * is the one actual row), so that a default that depends on the taxonomy does not read the whole row of the term again; when
	 * the proof fails or the cache will not hold it the answer is not attempted. A trusted callback of the default or of the term
	 * lookup (get_term and the like) may put another value into the cache while the default is computed: the entry is removed
	 * afterwards only if it is still exactly what was added (same class, same properties with the same types, compared as values
	 * because the object cache clones objects, so object identity says nothing), and a replacement that differs is left alone. A
	 * replacement that is identical to what was added cannot be told from it and is removed with it; that costs nothing but one
	 * read of the row by core later.
	 *
	 * The frame is checked before and after every call to the outside (the filter lookup, the cache, the statement of the proof, the
	 * default) and before the default is returned. The addition to the cache is owned from the moment the cache says it was made, so
	 * the cleanup knows about it whatever fails next; the cleanup never replaces an exception that is already on its way.
	 *
	 * @param WP_Term       $term  The term.
	 * @param string        $key   The scoped key.
	 * @param MetaSiteFrame $frame The frame of the scope.
	 * @throws SourceError ORDER_BROKEN when the term is not cached and is not the unique actual row, when the frame stops holding, or when the term has a property that is not a text, a number or null and could not be told apart from a replacement; QUERY_FAILED when the proof cannot be read or the cache refuses to hold the term.
	 */
	private function default_of( WP_Term $term, string $key, MetaSiteFrame $frame ): mixed {
		$frame->check();

		$filtered = has_filter( 'default_term_metadata' );

		$frame->check();

		if ( false === $filtered ) {
			return '';
		}

		$primed = false;
		$added  = null;
		$failed = true;

		try {
			$present = $this->cached( $term->term_id );

			$frame->check();

			if ( ! $present ) {
				$added = self::detached( $term );

				if ( null === $added ) {
					throw SourceError::order_broken();
				}

				$this->prove( $term, $frame );

				$primed = wp_cache_add( $term->term_id, $term, 'terms' );

				$frame->check();

				$present = $this->cached( $term->term_id );

				$frame->check();

				if ( ! $present ) {
					throw SourceError::query_failed();
				}
			}

			$value = get_metadata_default( 'term', $term->term_id, $key, true );

			$frame->check();

			$failed = false;

			return $value;
		} finally {
			if ( $primed && null !== $added ) {
				$this->release( $term->term_id, $added, $frame, $failed );
			}
		}
	}

	/**
	 * The detached copy of a raw term that stands for what was added to the cache: its class and its properties, which are all
	 * texts, numbers, booleans or null. Null when a property is anything else (an object, a resource, a list), because a copy
	 * that shares or can share state with the caller could not tell a replacement from the original.
	 *
	 * @param WP_Term $term The term.
	 * @return array{class: class-string, properties: array<string, bool|float|int|string|null>}|null
	 */
	private static function detached( WP_Term $term ): ?array {
		$properties = get_object_vars( $term );

		foreach ( $properties as $value ) {
			if ( null !== $value && ! is_scalar( $value ) ) {
				return null;
			}
		}

		return array(
			'class'      => $term::class,
			'properties' => $properties,
		);
	}

	/**
	 * Takes the term this call added out of the term cache, only when the frame still holds before the entry is read and again
	 * before it is deleted, and only when the entry is still exactly what was added. A frame that does not hold (the site changed)
	 * leaves the entry where it is: the cache now belongs to another site, and nothing is deleted there. A cache driver that
	 * throws is not allowed to replace the exception of a failing read; when nothing is failing, it surfaces.
	 *
	 * @param int           $id     Term ID.
	 * @param array         $added  The detached copy of what was added.
	 * @param MetaSiteFrame $frame  The frame of the scope.
	 * @param bool          $failed Whether a failure is already on its way.
	 * @phpstan-param array{class: class-string, properties: array<string, bool|float|int|string|null>} $added
	 * @throws Throwable What the cache driver throws, when no failure is on its way.
	 */
	private function release( int $id, array $added, MetaSiteFrame $frame, bool $failed ): void {
		try {
			if ( ! $frame->holds() ) {
				return;
			}

			$entry = wp_cache_get( $id, 'terms' );

			if ( ! $frame->holds() ) {
				return;
			}

			if ( is_object( $entry ) && $entry::class === $added['class'] && get_object_vars( $entry ) === $added['properties'] ) {
				wp_cache_delete( $id, 'terms' );
			}
		} catch ( Throwable $error ) {
			if ( ! $failed ) {
				throw $error;
			}
		}
	}

	/**
	 * Proves with one small statement (the identifiers and the taxonomy of at most two rows of the term taxonomy table, no name, no
	 * description) that the held term is the only row of its ID and is what the table says.
	 *
	 * @param WP_Term       $term  The term.
	 * @param MetaSiteFrame $frame The frame of the scope, checked before the table is named, after the statement is made and after it ran.
	 * @throws SourceError QUERY_FAILED when the statement cannot be made or fails or its answer is not made of the two cells; ORDER_BROKEN when there is no row, more than one, the row is not the term's, or the frame does not hold.
	 */
	private function prove( WP_Term $term, MetaSiteFrame $frame ): void {
		$frame->check();

		$table = (string) $this->database->term_taxonomy;

		if ( '' === $table ) {
			throw SourceError::query_failed();
		}

		$query = $this->database->prepare( 'SELECT term_taxonomy_id, taxonomy FROM %i WHERE term_id = %d LIMIT 2', $table, $term->term_id );

		$frame->check();

		if ( ! is_string( $query ) ) {
			throw SourceError::query_failed();
		}

		$found = $this->database->get_results( $query, ARRAY_A );

		$frame->check();

		if ( '' !== $this->database->last_error || ! is_array( $found ) || ! array_is_list( $found ) ) {
			throw SourceError::query_failed();
		}

		if ( 1 !== count( $found ) ) {
			throw SourceError::order_broken();
		}

		$row = $found[0];

		if ( array( 'term_taxonomy_id', 'taxonomy' ) !== array_keys( $row ) || ! is_string( $row['taxonomy'] ) ) {
			throw SourceError::query_failed();
		}

		if ( self::whole( $row['term_taxonomy_id'] ) !== $term->term_taxonomy_id || $row['taxonomy'] !== $term->taxonomy ) {
			throw SourceError::order_broken();
		}
	}

	/**
	 * Whether the term cache holds the term right now. The cache is state that this class changes between two reads, so the
	 * answer is not a pure function of the argument.
	 *
	 * @phpstan-impure
	 *
	 * @param int $id Term ID.
	 */
	private function cached( int $id ): bool {
		return false !== wp_cache_get( $id, 'terms' );
	}

	/**
	 * A whole number from a cell of the database: an integer, or the digits of one without sign, space or leading zero that fit
	 * an integer. Null for anything else.
	 *
	 * @param mixed $value The cell.
	 */
	private static function whole( mixed $value ): ?int {
		if ( is_int( $value ) ) {
			return $value;
		}

		if ( ! is_string( $value ) || 1 !== preg_match( '/^[1-9][0-9]{0,17}$/D', $value ) ) {
			return null;
		}

		return (int) $value;
	}
}
