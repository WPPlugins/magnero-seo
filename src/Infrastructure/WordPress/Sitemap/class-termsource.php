<?php
/**
 * The sitemap source of the terms of one taxonomy: the accepted term query, the stored archive facts, the shared SEO policy and
 * the normal address of a term, joined into real sitemap entries.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Sitemap;

use Closure;
use InvalidArgumentException;
use MagneroSEO\Domain\IndexDecision;
use MagneroSEO\Domain\Indexing;
use MagneroSEO\Domain\MetaSchema;
use MagneroSEO\Domain\Settings;
use MagneroSEO\Domain\Sitemap\Eligibility;
use MagneroSEO\Domain\Sitemap\Entry;
use MagneroSEO\Domain\Sitemap\Route;
use MagneroSEO\Domain\Sitemap\Source;
use MagneroSEO\Domain\Sitemap\SourceBatch;
use MagneroSEO\Domain\Sitemap\SourceError;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use MagneroSEO\Infrastructure\WordPress\Multilingual\LanguageService;
use MagneroSEO\Infrastructure\WordPress\Multilingual\OperationFrame;
use MagneroSEO\Infrastructure\WordPress\ObjectContexts;
use WP_Term;
use wpdb;

/**
 * Implements the Source contract for the terms of one registered, publicly viewable taxonomy: the ordered, resumable stream the
 * plan builder and the window renderer read. One call of next() reads one batch and returns it as a SourceBatch. It is the
 * taxonomy counterpart of PostSource and keeps the same contract (the scanned prefix, the cursor, the budgets, the errors); this
 * is NOT the wiring of taxonomy sitemaps (no route, no module, no HTTP, no cache).
 *
 * How a batch is made:
 *
 *  1. The terms come from TermQuery: the normal WP_Term_Query of the taxonomy (hide_empty off, term_id ascending, keyset after
 *     the cursor, never an unlimited query), with the complete raw rows read by TermRows within a memory budget. The scanned IDs
 *     and whether the SELECT has nothing after them are the query's, taken before the result filters: a term that a filter
 *     leaves out, that is excluded or that is rejected below is still SCANNED, and the cursor still moves.
 *  2. A term on the list of manual exclusions (Settings::sitemap_excluded_terms()) is rejected before anything else is done for it:
 *     no fact, no meta, no filter and no address.
 *  3. Whether the term has public content is a stored FACT, read once for the call by TermArchiveFacts for the whole taxonomy (its
 *     own published, password free posts of the viewable post types of the taxonomy, or those of a descendant, however deep). The
 *     count column of the term is never used. A term without it is rejected before its meta or its address is looked at; the
 *     fact of a term must exist and carry the term_taxonomy_id of the term, or the call fails (ORDER_BROKEN), and a hierarchy that
 *     is not sound or a taxonomy above the facts budget fails with the fixed reason of the reader. No persistent hierarchy option
 *     is read, built or written, and no parent is dropped.
 *  4. The per-term document is the stored row of the exact key "_magneroseo_meta" and nothing else of the term's meta: it is read by
 *     TermMetaScope over MetaRows::for_terms() (measured on the database server before any value reaches PHP, within a budget, the
 *     first row by meta_id, an exact byte match of the key) and then the ordinary way, with get_term_meta(), so that the filters and
 *     the defaults of core apply as they do for the head output; the stored text goes through the same MetaSchema::from_stored()
 *     as the head. A taxonomy default of "noindex" does not switch the source off: a term whose own explicit value is "index" is
 *     decided by the shared policy exactly as the head decides it.
 *  5. The term the policy judges is what get_term() makes of a CLONE of the raw term, with its normal get_term and
 *     get_{taxonomy} filters; the raw term held for the meta and the proofs is never given to a callback. A filtered term that is
 *     not a WP_Term fails the call (QUERY_FAILED) and one that is not the same term (term_id, term_taxonomy_id, taxonomy)
 *     fails it as well (ORDER_BROKEN); an identity is never repaired.
 *  6. The address is the one get_term_link() builds, with all its filters (pre_term_link, get_term, get_ancestors, tag_link,
 *     category_link, term_link): ObjectContexts::policy_term() describes page one of the term (no query variable, no main query,
 *     no global), and it runs inside a TermUrlScope, which lends the measured, proved rows of the ancestors to the cold term cache
 *     for that one call so that the walk of core never reads an unmeasured full row. Indexing::decide() decides with the stored
 *     per-term document and the settings, and Eligibility::accept() turns that decision into an entry or a fixed reason: noindex
 *     (the term's own value, the taxonomy setting or the default, privacy), a custom canonical that is not the page itself, an
 *     address of another host or outside the site path. Canonical, noindex, site path and host rules are those of the shared
 *     code; nothing is forked here. An entry of a term has no lastmod (the product keeps no modification time of a term, and none is
 *     made up) and no image: the taxonomy sitemap collects none.
 *  7. The entries of a batch are counted as they are made (the address with a fixed share per entry) and stop being collected when
 *     the next one would take them over the entry budget.
 *
 * What a batch holds: the scanned IDs are all the rows of the prefix that was processed, ascending, the first greater than the
 * requested cursor, which the batch echoes; the entries are the ascending subset that was accepted. A batch may scan fewer rows
 * than asked, when the row budget, the meta budget, the URL budget or the entry budget ends the prefix earlier: then it ends BEFORE
 * the first row that did not fit, every row up to there is in scanned_ids (the ones that were left out or rejected included), the
 * cursor never jumps over a row that was not processed, "exhausted" is false while such a row is left, and the next call reads it
 * again. A first row, a first value, a first ancestor row or a first entry that does not fit its budget is not skipped, shortened
 * or answered as "no meta": the call fails with the fixed SourceError MEMORY_BUDGET. Every other failure of the query, the readers or
 * the scopes is the SourceError they raise, unchanged; what a callback of WordPress or of another plugin throws reaches the caller
 * as it was thrown, after everything this class hooked or cached was removed.
 *
 * An optional last constructor argument, a Closure that is null by default, lets a caller that shows the entries to people (the
 * HTML sitemap) learn their labels without a second read: once the batch is built, the Closure is called with (source key, term ID,
 * plain name) for each entry of THAT batch, one at a time, from the name of the filtered term the policy judged (see 5), which is
 * still in memory (a name of invalid UTF-8 or of more than 8,192 raw bytes is passed as an empty text and a name otherwise goes
 * through Text::from_html() once). A term that was rejected, left out or cut from the batch is never announced, nothing is kept
 * between calls, and an exception of the Closure reaches the caller of next() as it was thrown, after the scopes of the batch were
 * closed. Without the Closure (the XML sitemap) no name is looked at, no text is made and nothing is called: the entries, the
 * budgets and the bytes of the XML are exactly what they were.
 *
 * Nothing is kept: the constructor only stores what it is given (no hook, no option, no query, no global, no cache), a call reads
 * the store as it is at that moment, and the same call on the same store gives the same batch. Whether a plan that was built from
 * one call still describes the store when a window is rendered is found by the window renderer; this class makes no snapshot. When
 * the sitemap is off (the module switch), the taxonomy is switched off in the settings, is not a registered viewable taxonomy
 * (any more) or the site is not public, next() answers with an empty batch that is exhausted and does nothing else: no query, no
 * fact, no meta, no address.
 *
 * Limits, none of them a promise of more: the budgets bound the loading the product does itself, not the peak memory of PHP and not
 * what a callback of another plugin allocates or reads (the filters of get_terms, get_term, get_{taxonomy}, get_ancestors and
 * the address, the callbacks of the term meta); the terms of a batch are all in memory at once (as many as the row budget allows,
 * at most 500); the facts are a read of the stored visibility of the posts of the taxonomy and not a query of WordPress, so a plugin
 * whose archive query lists other posts is not followed; a term that is not listed because it has no public content is not
 * reported as a reason, only left out; the whole graph of the taxonomy is read again for every call (it is bounded by the facts
 * budget, and a taxonomy above it fails with MEMORY_BUDGET); no object cache driver is claimed. Serving the XML (routes,
 * headers, robots.txt, caches) is not done here.
 */
final class TermSource implements Source {

	/**
	 * The default budget for the rows of the terms of one batch: 8 MiB.
	 */
	public const ROW_BUDGET = 8388608;

	/**
	 * The default budget for the stored per-term documents of one batch: 2 MiB.
	 */
	public const META_BUDGET = 2097152;

	/**
	 * The default budget for the entries of one batch: 4 MiB.
	 */
	public const ENTRY_BUDGET = 4194304;

	/**
	 * The default budget for the graph of the facts of one call: 8 MiB.
	 */
	public const FACTS_BUDGET = 8388608;

	/**
	 * The default budget for the rows of the ancestors of the address of one term: 2 MiB.
	 */
	public const URL_BUDGET = 2097152;

	/**
	 * The most rows one batch may scan, the limit of TermQuery.
	 */
	private const MAX_LIMIT = 500;

	/**
	 * The fixed text of the refusal of a cursor below 0 or a limit below 1.
	 */
	private const INVALID_ARGUMENTS = 'A sitemap term source needs a cursor of at least 0 and a limit of at least 1.';

	/**
	 * The fixed text of the refusal of a budget below 1.
	 */
	private const INVALID_BUDGET = 'The budgets of a sitemap term source must be whole numbers of at least 1.';

	/**
	 * Creates the source. It only stores what it is given.
	 *
	 * @param wpdb                 $database      The database of WordPress; it has to be the global one, for that is the one WP_Term_Query asks.
	 * @param Settings             $settings      The settings of the product as they are for this source: the module switch, the taxonomy choice, the exclusions and the indexing settings.
	 * @param string               $taxonomy      The taxonomy: a registered, publicly viewable taxonomy, written as Route::is_subtype() wants a subtype.
	 * @param string|null          $home_url      The absolute home URL of the site as it is served (the external root, never the WordPress core path); null to ask WordPress for home_url( '/' ) at every call of next().
	 * @param int                  $row_budget    The most raw bytes the rows of a batch may take, at least 1; see TermRows.
	 * @param int                  $meta_budget   The most bytes the stored documents of a batch may take, at least 1; see MetaRows.
	 * @param int                  $entry_budget  The most bytes the entries of a batch may take (addresses and a fixed share for each), at least 1.
	 * @param int                  $facts_budget  The most bytes the graph of the facts of one call may take, at least 1; see TermArchiveFacts.
	 * @param int                  $url_budget    The most raw bytes the rows of the ancestors of the address of one term may take, at least 1; see TermUrlScope.
	 * @param Closure|null         $labels        Called with (source key, term ID, plain name) for each entry of a returned batch, after the batch was built; null (the default) for none: then nothing is read for it.
	 * @param LanguageService|null $language      The multilingual layer, null for none (then the term query is the one it always was); handed to TermQuery as it is, and never asked here.
	 * @param OperationFrame|null  $frame         The language of the operation (see OperationFrame), null for none; handed to TermQuery as the same object, never captured or resolved again here.
	 */
	public function __construct(
		private readonly wpdb $database,
		private readonly Settings $settings,
		private readonly string $taxonomy,
		private readonly ?string $home_url = null,
		private readonly int $row_budget = self::ROW_BUDGET,
		private readonly int $meta_budget = self::META_BUDGET,
		private readonly int $entry_budget = self::ENTRY_BUDGET,
		private readonly int $facts_budget = self::FACTS_BUDGET,
		private readonly int $url_budget = self::URL_BUDGET,
		private readonly ?Closure $labels = null,
		private readonly ?LanguageService $language = null,
		private readonly ?OperationFrame $frame = null,
	) {
	}

	/**
	 * The source of the terms of one taxonomy with the production defaults: the accepted query, the bounded readers, the default
	 * budgets and the home URL that WordPress reports at every call. It only builds an object: no hook, no option, no query and no
	 * cache is touched.
	 *
	 * @param wpdb                 $database The database of WordPress; it has to be the global one.
	 * @param Settings             $settings The settings of the product.
	 * @param string               $taxonomy The taxonomy, a registered viewable one.
	 * @param Closure|null         $labels   The observer of the labels of the returned entries (see the constructor), null for none.
	 * @param LanguageService|null $language The multilingual layer (see the constructor), null for none.
	 * @param OperationFrame|null  $frame    The language of the operation (see the constructor), null for none.
	 */
	public static function for_taxonomy( wpdb $database, Settings $settings, string $taxonomy, ?Closure $labels = null, ?LanguageService $language = null, ?OperationFrame $frame = null ): self {
		return new self( $database, $settings, $taxonomy, labels: $labels, language: $language, frame: $frame );
	}

	/**
	 * The identifier of the source for the plan: "taxonomies:" and the taxonomy, the name that Plan and Route know for the sitemap
	 * of a taxonomy ("terms:" is not one of them).
	 */
	public function key(): string {
		return 'taxonomies:' . $this->taxonomy;
	}

	/**
	 * Reads the next batch: the terms of the taxonomy whose ID is greater than $after_id, in ascending order, at most $limit of
	 * them (and at most 500), cut short where a budget ends.
	 *
	 * @param int $after_id The cursor: the last scanned ID before this batch, at least 0.
	 * @param int $limit    The most rows the batch may scan, at least 1.
	 * @return SourceBatch The batch.
	 * @throws InvalidArgumentException When the cursor is negative, the limit is below 1 or a budget is below 1; checked before anything is asked of WordPress or the database.
	 * @throws SourceError When the query, a reader or a scope fails; a first row, first value, first ancestor row or first entry that does not fit its budget is MEMORY_BUDGET.
	 */
	public function next( int $after_id, int $limit ): SourceBatch {
		$this->check( $after_id, $limit );

		if ( ! $this->enabled() ) {
			return SourceBatch::create( $after_id, array(), array(), true );
		}

		$read = ( new TermQuery( $this->database, $this->language, $this->frame ) )->terms( $this->taxonomy, $after_id, min( $limit, self::MAX_LIMIT ), $this->row_budget );

		if ( array() === $read['scanned_ids'] ) {
			return SourceBatch::create( $after_id, array(), array(), $read['exhausted'] );
		}

		$home     = $this->home_url ?? home_url( '/' );
		$excluded = array_flip( $this->settings->sitemap_excluded_terms() );
		$pending  = $this->with_content( $this->candidates( $read['terms'], $excluded ) );
		$meta     = $this->stored_meta( $pending );
		$decided  = $this->decided( $pending, $meta['values'], $meta['stop'], $home );

		$batch = SourceBatch::create( $after_id, PostSource::scanned_before( $read['scanned_ids'], $decided['stop'] ), array_values( $decided['entries'] ), $read['exhausted'] && null === $decided['stop'] );

		if ( null !== $this->labels ) {
			PostSource::announce( $this->labels, $this->key(), $batch, $decided['names'], true );
		}

		return $batch;
	}

	/**
	 * The fixed text of the refusal of the arguments, null when they are fine, a pure function. The cursor and the limit are
	 * judged first, then the five budgets.
	 *
	 * @param int $after_id     The cursor.
	 * @param int $limit        The limit.
	 * @param int $row_budget   The row budget.
	 * @param int $meta_budget  The meta budget.
	 * @param int $entry_budget The entry budget.
	 * @param int $facts_budget The facts budget.
	 * @param int $url_budget   The URL budget.
	 */
	public static function refusal( int $after_id, int $limit, int $row_budget, int $meta_budget, int $entry_budget, int $facts_budget, int $url_budget ): ?string {
		if ( $after_id < 0 || $limit < 1 ) {
			return self::INVALID_ARGUMENTS;
		}

		return min( $row_budget, $meta_budget, $entry_budget, $facts_budget, $url_budget ) < 1 ? self::INVALID_BUDGET : null;
	}

	/**
	 * Whether a term object has the shape of a complete raw term of a term query, a pure function over its properties: positive
	 * whole number IDs, the taxonomy that was asked for, texts for the name, the slug and the description, a whole number parent
	 * of at least 0 and the "raw" filter. The class of the object is not looked at.
	 *
	 * @param object $term     The term.
	 * @param string $taxonomy The taxonomy.
	 */
	public static function is_raw_term( object $term, string $taxonomy ): bool {
		return is_int( $term->term_id ?? null )
			&& $term->term_id > 0
			&& is_int( $term->term_taxonomy_id ?? null )
			&& $term->term_taxonomy_id > 0
			&& ( $term->taxonomy ?? null ) === $taxonomy
			&& is_string( $term->name ?? null )
			&& is_string( $term->slug ?? null )
			&& is_string( $term->description ?? null )
			&& is_int( $term->parent ?? null )
			&& $term->parent >= 0
			&& 'raw' === ( $term->filter ?? null );
	}

	/**
	 * Whether the term that the filters of get_term() returned is the same term as the raw one: the same term_id, term_taxonomy_id
	 * and taxonomy, of the same types. Nothing else of it is compared, a pure function.
	 *
	 * @param object $raw    The raw term.
	 * @param object $normal The filtered term.
	 */
	public static function same_identity( object $raw, object $normal ): bool {
		return ( $normal->term_id ?? null ) === $raw->term_id
			&& ( $normal->term_taxonomy_id ?? null ) === $raw->term_taxonomy_id
			&& ( $normal->taxonomy ?? null ) === $raw->taxonomy;
	}

	/**
	 * Refuses what the caller got wrong, with a fixed text.
	 *
	 * @param int $after_id The cursor.
	 * @param int $limit    The limit.
	 * @throws InvalidArgumentException When the cursor is negative, the limit is below 1 or a budget is below 1.
	 */
	private function check( int $after_id, int $limit ): void {
		$refusal = self::refusal( $after_id, $limit, $this->row_budget, $this->meta_budget, $this->entry_budget, $this->facts_budget, $this->url_budget );

		if ( null === $refusal ) {
			return;
		}

		$error = new InvalidArgumentException( $refusal );

		throw $error;
	}

	/**
	 * Whether the source is on: the module switch, the choice for the taxonomy, a taxonomy that is a registered, publicly viewable
	 * one, and a public site. Nothing is queried and no fact, meta or address is read to find out.
	 */
	private function enabled(): bool {
		return $this->settings->sitemap_enabled()
			&& false !== $this->settings->taxonomy_sitemap( $this->taxonomy )
			&& Route::is_subtype( $this->taxonomy )
			&& taxonomy_exists( $this->taxonomy )
			&& is_taxonomy_viewable( $this->taxonomy )
			&& (bool) get_option( 'blog_public' );
	}

	/**
	 * The terms of the answer of the query that are not on the exclusion list, each checked: a WP_Term of the complete raw shape
	 * (which is what TermMetaScope and TermUrlScope need). The excluded terms are not looked at any further.
	 *
	 * @param WP_Term[]       $terms    The terms of the answer, ascending.
	 * @param array<int, int> $excluded The excluded term IDs as keys.
	 * @return WP_Term[] A list, ascending.
	 * @throws SourceError QUERY_FAILED when a term that is not excluded is not a complete raw term.
	 */
	private function candidates( array $terms, array $excluded ): array {
		$kept = array();

		foreach ( $terms as $term ) {
			if ( ! $term instanceof WP_Term || ! self::is_raw_term( $term, $this->taxonomy ) ) {
				throw SourceError::query_failed();
			}

			if ( ! isset( $excluded[ $term->term_id ] ) ) {
				$kept[] = $term;
			}
		}

		return $kept;
	}

	/**
	 * The candidates that have public content, in the same order. Nothing is read when there is no candidate.
	 *
	 * @param WP_Term[] $candidates The terms that are not excluded, ascending.
	 * @return WP_Term[] A list, ascending.
	 * @throws SourceError ORDER_BROKEN when the facts of a term are missing or carry another term_taxonomy_id; what TermArchiveFacts raises.
	 */
	private function with_content( array $candidates ): array {
		if ( array() === $candidates ) {
			return array();
		}

		$facts   = ( new TermArchiveFacts( $this->database ) )->read( $this->taxonomy, $this->facts_budget );
		$content = array();

		foreach ( $candidates as $term ) {
			$fact = $facts[ $term->term_id ] ?? null;

			if ( null === $fact || $fact['term_taxonomy_id'] !== $term->term_taxonomy_id ) {
				throw SourceError::order_broken();
			}

			if ( $fact['content'] ) {
				$content[] = $term;
			}
		}

		return $content;
	}

	/**
	 * Reads the stored per-term document of the terms that can use it, in the normal way, through the bounded scope.
	 *
	 * @param WP_Term[] $pending The terms that have public content, ascending.
	 * @return array{values: array<int, mixed>, stop: int|null} What get_term_meta() answered for each term that was read, by ID, and the ID of the first term whose document did not fit the budget (null when all did).
	 * @throws SourceError MEMORY_BUDGET when the document of the first term does not fit; the errors of MetaRows.
	 */
	private function stored_meta( array $pending ): array {
		$ids = array();

		foreach ( $pending as $term ) {
			$ids[] = $term->term_id;
		}

		$scope   = TermMetaScope::prepare( MetaRows::for_terms( $this->database ), $this->database, $pending, array( MetaRepository::KEY ), $this->meta_budget );
		$covered = $scope->covered();
		$list    = array_slice( $pending, 0, $covered );
		$values  = array();

		$scope->run(
			static function () use ( $list, &$values ): void {
				foreach ( $list as $term ) {
					$values[ $term->term_id ] = get_term_meta( $term->term_id, MetaRepository::KEY, true );
				}
			}
		);

		return array(
			'values' => $values,
			'stop'   => PostSource::first_uncovered( $ids, $covered ),
		);
	}

	/**
	 * Judges every term before the end of the batch with the shared policy and makes the entries of the accepted ones, counting
	 * them against the entry budget as they are made.
	 *
	 * @param WP_Term[]         $pending The terms that have public content, ascending.
	 * @param array<int, mixed> $values  The stored per-term documents as get_term_meta() answered them, by term ID.
	 * @param int|null          $stop    The ID where the batch ends already (the meta budget), null for none.
	 * @param string            $home    The absolute home URL.
	 * @return array{entries: array<int, Entry>, stop: int|null, names: array<int, string>} The entries by ID, ascending, where the batch ends (earlier when an address or an entry did not fit its budget after the others), and, only while an observer of the labels is given, the name of the filtered term of each entry by ID (empty otherwise).
	 * @throws SourceError MEMORY_BUDGET when the ancestors of the first address, or the first entry, do not fit their budgets; the errors of the term filters and of the address scope.
	 */
	private function decided( array $pending, array $values, ?int $stop, string $home ): array {
		$entries = array();
		$names   = array();
		$left    = $this->entry_budget;
		$end     = $stop;
		$worked  = false;

		foreach ( $pending as $raw ) {
			if ( null !== $end && $raw->term_id >= $end ) {
				break;
			}

			$normal   = $this->normal( $raw );
			$scope    = TermUrlScope::prepare( $this->database, $raw, $this->url_budget );
			$decision = null;
			$document = MetaSchema::from_stored( $values[ $raw->term_id ] ?? null );

			try {
				$scope->run(
					function () use ( $normal, $document, &$decision ): void {
						// The source answers only for a public site (see enabled()), so the context says so.
						$decision = Indexing::decide( ObjectContexts::policy_term( $normal, true ), $this->settings, $document );
					}
				);
			} catch ( SourceError $error ) {
				if ( ! $worked || ! $scope->exceeded() ) {
					throw $error;
				}

				// The ancestors of this address do not fit after the work of the terms before it: it, and every row after it, is left for the next call.
				$end = $raw->term_id;

				break;
			}

			$worked = true;

			if ( ! $decision instanceof IndexDecision ) {
				throw SourceError::query_failed();
			}

			$entry = Eligibility::accept( $raw->term_id, $decision, $home );

			if ( ! $entry instanceof Entry ) {
				continue;
			}

			$cost = PostSource::cost( $entry );

			if ( $cost > $left ) {
				if ( array() === $entries ) {
					throw SourceError::memory_budget();
				}

				// This entry does not fit after the others: it, and every row after it, is left for the next call.
				$end = $raw->term_id;

				break;
			}

			$left -= $cost;

			$entries[ $raw->term_id ] = $entry;

			if ( null !== $this->labels ) {
				$names[ $raw->term_id ] = (string) $normal->name;
			}
		}

		return array(
			'entries' => $entries,
			'stop'    => $end,
			'names'   => $names,
		);
	}

	/**
	 * The term the policy judges: what get_term() makes of a clone of the raw term with its normal get_term and get_{taxonomy}
	 * filters. The raw term is never given to a callback.
	 *
	 * @param WP_Term $raw The raw term.
	 * @throws SourceError QUERY_FAILED when the filters return something that is not a WP_Term; ORDER_BROKEN when it is not the same term.
	 */
	private function normal( WP_Term $raw ): WP_Term {
		$normal = get_term( clone $raw, $this->taxonomy );

		if ( ! $normal instanceof WP_Term ) {
			throw SourceError::query_failed();
		}

		if ( ! self::same_identity( $raw, $normal ) ) {
			throw SourceError::order_broken();
		}

		return $normal;
	}
}
