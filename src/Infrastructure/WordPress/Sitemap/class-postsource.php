<?php
/**
 * The sitemap source of the published posts of one post type: the accepted query, the shared SEO policy and the media
 * rules, joined into real sitemap entries.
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
use MagneroSEO\Domain\PageDefaults;
use MagneroSEO\Domain\Settings;
use MagneroSEO\Domain\Sitemap\Eligibility;
use MagneroSEO\Domain\Sitemap\Entry;
use MagneroSEO\Domain\Sitemap\Lastmod;
use MagneroSEO\Domain\Sitemap\Source;
use MagneroSEO\Domain\Sitemap\SourceBatch;
use MagneroSEO\Domain\Sitemap\SourceError;
use MagneroSEO\Domain\Text;
use MagneroSEO\Infrastructure\Sitemap\ImageResolver;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use MagneroSEO\Infrastructure\WordPress\Multilingual\LanguageService;
use MagneroSEO\Infrastructure\WordPress\Multilingual\OperationFrame;
use MagneroSEO\Infrastructure\WordPress\ObjectContexts;
use MagneroSEO\Infrastructure\WordPress\ObjectFacts;
use WP_Post;
use wpdb;

/**
 * Implements the Source contract for the posts of one registered, viewable post type (other than the media library): the
 * ordered, resumable stream the plan builder and the window renderer read. One call of next() reads one batch and returns
 * it as a SourceBatch.
 *
 * How a batch is made:
 *
 *  1. The posts come from SourceQuery: the normal WordPress post query of the type (published, no password, ID ascending,
 *     keyset after the cursor, no OFFSET, never an unlimited query), with the complete rows read by PostRows within a
 *     memory budget. The scanned IDs and whether the SELECT has nothing after them are the query's, taken before the result
 *     filters, so a post that a filter leaves out, or that is excluded below, is still SCANNED and the cursor still moves.
 *  2. A post that is on the list of manual exclusions is left out before anything else is done for it. Every other post is
 *     judged by the shared policy and nothing else: ObjectContexts::policy_post() describes page one of the STORED post
 *     (its status, its password, its address from ObjectFacts::post_url(), no main query, no query variable, no global post,
 *     so the page or comment page of the request that is running cannot reach the entry, and the default of an optional module
 *     for that page when a PageDefaults is given, asked by the post ID alone: a shop's cart, checkout and account pages),
 *     Indexing::decide() decides with the stored per-post document and the settings, and Eligibility::accept() turns that decision into an entry or a fixed
 *     reason: noindex (the post's own value, the type's setting or the default, privacy, restricted content), a custom
 *     canonical that is not the page itself, an address of another host or outside the site path. No second SEO decision
 *     is made here and no SEO title or description is read.
 *  3. The per-post document is the stored row of the exact key "_magneroseo_meta" and nothing else of the post's meta: it is
 *     read by MetaScope (MetaRows: measured on the database server before any value reaches PHP, within a budget, the first
 *     row by meta_id, an exact byte match of the key) and then read the ordinary way, with get_post_meta(), so that the
 *     filters, the defaults and the unwrapping of core apply as they do for the head output; the stored text goes through
 *     the same MetaSchema::from_stored() as the head. A restricted post, every post of a site that is not public and a post
 *     on the exclusion list never read it.
 *  4. The lastmod is never the time of the request or of the build of a map. With a ModificationStore given (the production
 *     wiring), the first choice is the modification record of the post (the row of the exact key "_magneroseo_modified", read
 *     in the same bounded scope as the document and so no query per post, plus one more statement for the whole batch that names
 *     the posts with more than one row of that key, whose records are not trusted: ModificationStore::duplicated()): the date a meaningful change of the post was seen
 *     (ModificationTracker), which moves for a changed content, title, excerpt, status, address, featured image or SEO field
 *     and does not move for a save that changed nothing. A record that is valid and not in the future (Lastmod::resolve(), the
 *     store's lastmod_of()) always wins, even over a later modification time of WordPress: that one moves for a save that
 *     changed nothing. Without such a record (a post that was never changed since the product started to watch, a record that
 *     is damaged, newer than this version or in the future, or no store) the fallback is the stored modification time in GMT
 *     of the post (Lastmod::parse(), strict: the zero date of a database is no date and gives none); when that cannot be read
 *     strictly either, the entry has no lastmod. No date is invented, and nothing is written while a map is read.
 *  5. When the sitemap images are switched on and a post is accepted, its featured image (the exact key "_thumbnail_id",
 *     read the same bounded way, then get_post_thumbnail_id() so that its filter applies) and the images of its stored body
 *     (ImageCandidates) go through the ImageResolver with the number of images the settings allow for one page; what it
 *     lists are the images its media library port accepts (for_type() builds it with BoundedMediaCatalog, whose rows are
 *     read within a budget), and the entry is made again by Eligibility::accept() with them. With the images off no
 *     thumbnail, body, media or attachment is looked at.
 *  6. The entries of a batch are counted as they are made (the address, the lastmod and every image URL of each, with a
 *     fixed share per entry and per image) and stop being collected when the next one would take them over the entry budget.
 *
 * What a batch holds: the scanned IDs are all the rows of the prefix that was processed, ascending, the first greater than
 * the requested cursor, which the batch echoes; the entries are the ascending subset that was accepted. A batch may scan fewer
 * rows than asked, when the row budget, the meta budget or the entry budget ends the prefix earlier: then it ends BEFORE
 * the first row that did not fit, every row up to there is in scanned_ids (the ones that were left out or rejected included),
 * the cursor never jumps over a row that was not processed, "exhausted" is false while such a row is left, and the next call
 * reads it again. It scans at least one unless the source is exhausted, and "exhausted" is the query's own word otherwise.
 * A first row, a first value or a first entry that does not fit its budget is not skipped, shortened or answered as "no
 * meta" or "no images": the call fails with the fixed SourceError MEMORY_BUDGET. The images of an entry are never cut below
 * what the settings say (one entry may take the whole entry budget, no more). Every other failure of the query, the readers
 * or the media port is the SourceError they raise, unchanged; what a callback of WordPress or of another plugin throws reaches
 * the caller as it was thrown.
 *
 * An optional last constructor argument, a Closure that is null by default, lets a caller that shows the entries to people (the
 * HTML sitemap) learn their labels without a second read: once the batch is built, the Closure is called with (source key, post ID,
 * plain title) for each entry of THAT batch, one at a time, from the title of the very post the entry was made from, which is
 * still in memory (a title of invalid UTF-8 or of more than 8,192 raw bytes is passed as an empty text and a title otherwise goes
 * through Text::from_html() once). A row that was rejected, left out or cut from the batch is never announced, nothing is
 * kept between calls, and an exception of the Closure reaches the caller of next() as it was thrown, after the scopes of the
 * batch were closed. Without the Closure (the XML sitemap) no title is looked at, no text is made and nothing is called: the
 * entries, the budgets and the bytes of the XML are exactly what they were.
 *
 * Nothing is kept: the constructor only stores what it is given (no hook, no option, no query, no global, no cache), a call
 * reads the store as it is at that moment, and the same call on the same store gives the same batch. Whether a plan that was
 * built from one call still describes the store when a window is rendered is found by the window renderer (a planned count,
 * byte, last ID or lastmod that is not met is SourceError WINDOW_MISMATCH); this class makes no snapshot. When the sitemap
 * is off (the module switch), the type is switched off in the settings, or the type is not a registered viewable type any
 * more, next() answers with an empty batch that is exhausted and does nothing else: no query, no context, no meta, no
 * image.
 *
 * Limits, none of them a promise of more: the budgets bound the loading the product does itself, not the peak memory of PHP
 * and not what a callback of another plugin allocates; the posts of a batch are all in memory at once (as many as the row
 * budget allows, at most 500); the permalink of a post is whatever WordPress builds for it (a structure that needs the terms
 * of the post reads them); the featured image and body image work of the posts that are accepted runs one post at a time, and
 * the one entry that does not fit is thrown away after its images were resolved; no object cache driver is claimed. Serving
 * the XML (routes, headers, robots.txt, caches) is not done here.
 */
final class PostSource implements Source {

	/**
	 * The default budget for the rows of the posts of one batch: 8 MiB.
	 */
	public const ROW_BUDGET = 8388608;

	/**
	 * The default budget for the stored per-post documents of one batch: 2 MiB.
	 */
	public const META_BUDGET = 2097152;

	/**
	 * The default budget for the entries of one batch, with their image URLs: 4 MiB.
	 */
	public const ENTRY_BUDGET = 4194304;

	/**
	 * The budget for the featured image values of the accepted posts of one batch: 1 MiB.
	 */
	public const THUMBNAIL_BUDGET = 1048576;

	/**
	 * The most rows one batch may scan, the limit of SourceQuery.
	 */
	private const MAX_LIMIT = 500;

	/**
	 * The longest stored title that is turned into a label, in raw bytes.
	 */
	private const LABEL_BYTES = 8192;

	/**
	 * Bytes counted for every entry on top of its address and lastmod.
	 */
	private const ENTRY_OVERHEAD = 512;

	/**
	 * Bytes counted for every image of an entry on top of its URL.
	 */
	private const IMAGE_OVERHEAD = 64;

	/**
	 * The meta key of the featured image.
	 */
	private const THUMBNAIL_KEY = '_thumbnail_id';

	/**
	 * The fixed text of the refusal of a cursor below 0 or a limit below 1.
	 */
	private const INVALID_ARGUMENTS = 'A sitemap post source needs a cursor of at least 0 and a limit of at least 1.';

	/**
	 * Creates the source. It only stores what it is given.
	 *
	 * @param SourceQuery            $query        The accepted bounded post query.
	 * @param MetaRows               $meta_rows    The bounded reader of the stored per-post document and of the featured image.
	 * @param ImageResolver          $images       The resolver of the sitemap images of a page (with the media port it was made with).
	 * @param Settings               $settings     The settings of the product as they are for this source: the module switch, the type choice, the exclusions, the images and the indexing settings.
	 * @param string                 $post_type    The post type: a registered, viewable type other than the media library, written as Route::is_subtype() wants a subtype.
	 * @param string|null            $home_url     The absolute home URL of the site as it is served (the external root, never the WordPress core path); null to ask WordPress for home_url( '/' ) at every call of next().
	 * @param int                    $row_budget   The most raw bytes the rows of a batch may take, at least 1; see PostRows.
	 * @param int                    $meta_budget  The most bytes the stored documents of a batch may take, at least 1; see MetaRows.
	 * @param int                    $entry_budget The most bytes the entries of a batch may take (addresses, lastmods, image URLs and a fixed share for each), at least 1.
	 * @param Closure|null           $labels       Called with (source key, post ID, plain title) for each entry of a returned batch, after the batch was built; null (the default) for none: then nothing is read for it.
	 * @param PageDefaults|null      $defaults     The defaults of single pages that optional modules know (the shop's own pages), asked once for each post that is judged; null (the default) for none: then every post is judged exactly as before.
	 * @param ModificationStore|null $stamps  The reader of the modification records (see point 4 of the class comment); null (the default) for none: then the lastmod is the modification time of the post and nothing else is read.
	 */
	public function __construct(
		private readonly SourceQuery $query,
		private readonly MetaRows $meta_rows,
		private readonly ImageResolver $images,
		private readonly Settings $settings,
		private readonly string $post_type,
		private readonly ?string $home_url = null,
		private readonly int $row_budget = self::ROW_BUDGET,
		private readonly int $meta_budget = self::META_BUDGET,
		private readonly int $entry_budget = self::ENTRY_BUDGET,
		private readonly ?Closure $labels = null,
		private readonly ?PageDefaults $defaults = null,
		private readonly ?ModificationStore $stamps = null,
	) {
	}

	/**
	 * The source of the posts of one type with the production defaults: the accepted query, the bounded readers and the
	 * bounded media port of the database, the default budgets and the home URL that WordPress reports at every call. It
	 * only builds objects: no hook, no option, no query and no cache is touched. The one thing it reads is the site it was
	 * called in, and that first of all: the reader of the per-post documents is MetaRows::pinned(), bound to that site
	 * before anything else is built: its metadata reader refuses with a fixed error when it is reached on another site, and
	 * a site that cannot be proven gives a reader that is closed for good. A path that never reaches that reader (an empty
	 * batch, a disabled module) is not refused, and the query, the media port and the other parts are not guarded by that
	 * frame.
	 *
	 * @param wpdb                   $database  The database of WordPress; it has to be the global one, for that is the one WP_Query asks.
	 * @param Settings               $settings  The settings of the product.
	 * @param string                 $post_type The post type, a registered viewable type other than the media library.
	 * @param Closure|null           $labels    The observer of the labels of the returned entries (see the constructor), null for none.
	 * @param PageDefaults|null      $defaults  The defaults of single pages that optional modules know (see the constructor), null for none.
	 * @param ModificationStore|null $stamps The reader of the modification records (see the constructor), null for none.
	 * @param LanguageService|null   $language  The multilingual layer, null for none: then the post query is the one it always was; it is handed to SourceQuery as it is and never asked here.
	 * @param OperationFrame|null    $frame     The language of the operation (see OperationFrame), null for none; handed to SourceQuery as the same object, never captured or resolved again here.
	 */
	public static function for_type( wpdb $database, Settings $settings, string $post_type, ?Closure $labels = null, ?PageDefaults $defaults = null, ?ModificationStore $stamps = null, ?LanguageService $language = null, ?OperationFrame $frame = null ): self {
		$meta_rows = MetaRows::pinned( $database );

		return new self( new SourceQuery( $database, $language, $frame ), $meta_rows, new ImageResolver( new BoundedMediaCatalog( $database ) ), $settings, $post_type, labels: $labels, defaults: $defaults, stamps: $stamps );
	}

	/**
	 * The identifier of the source for the plan: "posts:" and the post type.
	 */
	public function key(): string {
		return 'posts:' . $this->post_type;
	}

	/**
	 * Reads the next batch: the posts of the type whose ID is greater than $after_id, in ascending order, at most $limit of
	 * them (and at most 500), cut short where a budget ends.
	 *
	 * @param int $after_id The cursor: the last scanned ID before this batch, at least 0.
	 * @param int $limit    The most rows the batch may scan, at least 1.
	 * @return SourceBatch The batch.
	 * @throws InvalidArgumentException When the cursor is negative or the limit is below 1.
	 * @throws SourceError When the query, a reader or the media port fails; a first row, first value or first entry that does not fit its budget is MEMORY_BUDGET.
	 */
	public function next( int $after_id, int $limit ): SourceBatch {
		$this->check( $after_id, $limit );

		if ( ! $this->enabled() ) {
			return SourceBatch::create( $after_id, array(), array(), true );
		}

		$read = $this->query->posts( $this->post_type, $after_id, min( $limit, self::MAX_LIMIT ), $this->row_budget );

		if ( array() === $read['scanned_ids'] ) {
			return SourceBatch::create( $after_id, array(), array(), $read['exhausted'] );
		}

		$home        = $this->home_url ?? home_url( '/' );
		$site_public = (bool) get_option( 'blog_public' );
		$excluded    = array_flip( $this->settings->sitemap_excluded_posts() );
		$meta        = $this->stored_meta( $read['posts'], $excluded, $site_public );
		$decided     = $this->decided( $read['posts'], $excluded, $site_public, $home, $meta['values'], $meta['stop'], $meta['stamps'] );
		$final       = $this->finished( $decided, $home, $meta['stop'] );

		$batch = SourceBatch::create( $after_id, self::scanned_before( $read['scanned_ids'], $final['stop'] ), array_values( $final['entries'] ), $read['exhausted'] && null === $final['stop'] );

		if ( null !== $this->labels ) {
			self::announce( $this->labels, $this->key(), $batch, self::titles( $batch, $decided['posts'] ), true );
		}

		return $batch;
	}

	/**
	 * The label of a stored title or name for a person: nothing for a text of invalid UTF-8 or of more than 8,192 raw bytes
	 * (checked before any markup is looked at), Text::from_html() of it otherwise (the text WordPress APIs give is HTML), a
	 * pure function.
	 *
	 * @param string $raw The stored title or name.
	 */
	public static function label_of( string $raw ): string {
		if ( strlen( $raw ) > self::LABEL_BYTES || ! mb_check_encoding( $raw, 'UTF-8' ) ) {
			return '';
		}

		return Text::from_html( $raw );
	}

	/**
	 * Tells the observer the label of every entry of a returned batch, in the order of the entries, and nothing else: no row
	 * that was scanned and rejected, no entry that is not in the batch and no call at all without an observer, a pure
	 * function over its arguments. An entry without a text is announced with an empty one.
	 *
	 * @param Closure|null       $labels    The observer, called with (source key, identifier, label); null for none.
	 * @param string             $key       The key of the source.
	 * @param SourceBatch        $batch     The batch that is returned.
	 * @param array<int, string> $names     The text of each entry by identifier.
	 * @param bool               $normalize Whether the texts are stored ones that label_of() has to make plain (false for a name that is plain already).
	 */
	public static function announce( ?Closure $labels, string $key, SourceBatch $batch, array $names, bool $normalize ): void {
		if ( null === $labels ) {
			return;
		}

		foreach ( $batch->entries as $entry ) {
			$text = $names[ (int) $entry->id ] ?? '';

			$labels( $key, (int) $entry->id, $normalize ? self::label_of( $text ) : $text );
		}
	}

	/**
	 * The stored title of the post of each entry of a batch, by ID.
	 *
	 * @param SourceBatch         $batch The batch.
	 * @param array<int, WP_Post> $posts The accepted posts of the call, by ID.
	 * @return array<int, string>
	 */
	private static function titles( SourceBatch $batch, array $posts ): array {
		$titles = array();

		foreach ( $batch->entries as $entry ) {
			$titles[ (int) $entry->id ] = (string) ( $posts[ (int) $entry->id ]->post_title ?? '' );
		}

		return $titles;
	}

	/**
	 * The ID of the first post that is not covered, or null when all are: the place where a batch has to end, a pure
	 * function.
	 *
	 * @param int[] $ids     The IDs of the posts that were asked about, in ascending order.
	 * @param int   $covered How many of them, from the first, are covered.
	 */
	public static function first_uncovered( array $ids, int $covered ): ?int {
		return $ids[ $covered ] ?? null;
	}

	/**
	 * The scanned IDs that come before the place where a batch ends: all of them when there is none, a pure function.
	 *
	 * @param int[]    $ids  The scanned IDs, ascending.
	 * @param int|null $stop The ID where the batch ends (that one and the ones after it are left for the next call), or null.
	 * @return int[] The IDs before it, a list.
	 */
	public static function scanned_before( array $ids, ?int $stop ): array {
		if ( null === $stop ) {
			return $ids;
		}

		$kept = array();

		foreach ( $ids as $id ) {
			if ( $id >= $stop ) {
				break;
			}

			$kept[] = $id;
		}

		return $kept;
	}

	/**
	 * The earlier of two places where a batch may end, a pure function; null means no end.
	 *
	 * @param int|null $first  A place or null.
	 * @param int|null $second Another place or null.
	 */
	public static function earlier( ?int $first, ?int $second ): ?int {
		if ( null === $first ) {
			return $second;
		}

		return null === $second ? $first : min( $first, $second );
	}

	/**
	 * What an entry costs against the entry budget: its address, its lastmod, every image URL and a fixed share for the entry
	 * and for each image, a pure function.
	 *
	 * @param Entry $entry The entry.
	 */
	public static function cost( Entry $entry ): int {
		$bytes = self::ENTRY_OVERHEAD + strlen( $entry->loc ) + strlen( (string) $entry->lastmod );

		foreach ( $entry->images as $image ) {
			$bytes += self::IMAGE_OVERHEAD + strlen( $image );
		}

		return $bytes;
	}

	/**
	 * Refuses a cursor or a limit that is not valid, with a fixed text.
	 *
	 * @param int $after_id The cursor.
	 * @param int $limit    The limit.
	 * @throws InvalidArgumentException When the cursor is negative or the limit is below 1.
	 */
	private function check( int $after_id, int $limit ): void {
		if ( $after_id >= 0 && $limit >= 1 ) {
			return;
		}

		$error = new InvalidArgumentException( self::INVALID_ARGUMENTS );

		throw $error;
	}

	/**
	 * Whether the source is on: the module switch, the choice for the type, and a type that is still a registered, viewable
	 * one other than the media library. Nothing is queried and no context is built to find out.
	 */
	private function enabled(): bool {
		return $this->settings->sitemap_enabled()
			&& false !== $this->settings->post_type_sitemap( $this->post_type )
			&& 'attachment' !== $this->post_type
			&& post_type_exists( $this->post_type )
			&& is_post_type_viewable( $this->post_type );
	}

	/**
	 * Reads the stored per-post document of the posts that can use it, in the normal way, through the bounded scope. A post
	 * on the exclusion list, a post that is not public and every post of a site that is not public never read it: the
	 * policy ignores a document for restricted content and forces noindex for a private site.
	 *
	 * With modification records wired, the row of the exact key of the record is read in the same scope, by the same bounded reader
	 * (the budget of the documents applies to it as it does to each key: a record is 128 bytes at most, so it never ends a batch
	 * earlier than the document does). That reader answers the FIRST row of a key only, so one more bounded statement for the whole
	 * list of covered posts (never one per post) names those that have more than one row of the record key: a duplicate is a damaged
	 * state that the writer calls corrupt, so the record of such a post is not trusted here either (its lastmod is the modification
	 * time of WordPress). When that statement cannot be answered (a database error), no record of the batch is trusted. Nothing is
	 * written.
	 *
	 * @param WP_Post[]       $posts       The posts of the batch, ascending.
	 * @param array<int, int> $excluded    The excluded post IDs as keys.
	 * @param bool            $site_public Whether the site is public.
	 * @return array{values: array<int, mixed>, stamps: array<int, mixed>, stop: int|null} What get_post_meta() answered for each post that was read, by ID, the stored modification records the same way (empty without a store of records), and the ID of the first post whose document did not fit the budget (null when all did).
	 * @throws SourceError MEMORY_BUDGET when the document of the first post that needs one does not fit; the errors of MetaRows.
	 */
	private function stored_meta( array $posts, array $excluded, bool $site_public ): array {
		$pending = array();
		$ids     = array();

		foreach ( $posts as $post ) {
			if ( $site_public && ! isset( $excluded[ $post->ID ] ) && ! ObjectFacts::visibility( $post )['restricted'] ) {
				$pending[] = $post;
				$ids[]     = $post->ID;
			}
		}

		$tracked = null !== $this->stamps;
		$scope   = MetaScope::prepare( $this->meta_rows, $pending, $tracked ? array( MetaRepository::KEY, ModificationStore::KEY ) : array( MetaRepository::KEY ), $this->meta_budget );
		$covered = $scope->covered();
		$list    = array_slice( $pending, 0, $covered );
		$values  = array();
		$stamps  = array();

		$scope->run(
			static function () use ( $list, $tracked, &$values, &$stamps ): void {
				foreach ( $list as $post ) {
					$values[ $post->ID ] = get_post_meta( $post->ID, MetaRepository::KEY, true );

					if ( $tracked ) {
						$stamps[ $post->ID ] = get_post_meta( $post->ID, ModificationStore::KEY, true );
					}
				}
			}
		);

		if ( null !== $this->stamps && array() !== $stamps ) {
			$stamps = $this->trusted( $this->stamps, $stamps );
		}

		return array(
			'values' => $values,
			'stamps' => $stamps,
			'stop'   => self::first_uncovered( $ids, $covered ),
		);
	}

	/**
	 * Drops the stored modification records that must not be trusted: those of the posts that have more than one row of the record
	 * key, and every record of the batch when the duplicate check cannot be answered. One statement for the whole batch, asked only about
	 * the posts that returned a record text (a post without a first row has no duplicate), and none when there is no such post.
	 *
	 * @param ModificationStore $store  The store of the records.
	 * @param array<int, mixed> $stamps The stored records as get_post_meta() answered them, by post ID.
	 * @return array<int, mixed> The records that may be used, by post ID.
	 */
	private function trusted( ModificationStore $store, array $stamps ): array {
		$stored = array();

		foreach ( $stamps as $id => $text ) {
			if ( is_string( $text ) && '' !== $text ) {
				$stored[] = $id;
			}
		}

		// A post without a first row has no duplicate: with no stored record in the batch nothing is asked.
		if ( array() === $stored ) {
			return $stamps;
		}

		$duplicated = $store->duplicated( $stored );

		if ( null === $duplicated ) {
			return array();
		}

		return array_diff_key( $stamps, array_flip( $duplicated ) );
	}

	/**
	 * Judges every post before the end of the batch with the shared policy: the entry (without images) of each accepted
	 * post, and what the images need to know of it again.
	 *
	 * @param WP_Post[]         $posts       The posts of the batch, ascending.
	 * @param array<int, int>   $excluded    The excluded post IDs as keys.
	 * @param bool              $site_public Whether the site is public.
	 * @param string            $home        The absolute home URL.
	 * @param array<int, mixed> $values      The stored per-post documents as get_post_meta() answered them, by post ID.
	 * @param int|null          $stop        The ID where the batch ends, null for none.
	 * @param array<int, mixed> $stamps      The stored modification records as get_post_meta() answered them, by post ID (empty without a store of records).
	 * @return array{entries: array<int, Entry>, decisions: array<int, IndexDecision>, posts: array<int, WP_Post>} For each accepted post, by ID in ascending order: its entry, its decision and the post.
	 */
	private function decided( array $posts, array $excluded, bool $site_public, string $home, array $values, ?int $stop, array $stamps ): array {
		$entries   = array();
		$decisions = array();
		$accepted  = array();

		foreach ( $posts as $post ) {
			if ( null !== $stop && $post->ID >= $stop ) {
				break;
			}

			if ( isset( $excluded[ $post->ID ] ) ) {
				continue;
			}

			$decision = Indexing::decide( ObjectContexts::policy_post( $post, $site_public, null !== $this->defaults && $this->defaults->noindex( $post->ID ) ), $this->settings, MetaSchema::from_stored( $values[ $post->ID ] ?? null ) );
			$entry    = Eligibility::accept( $post->ID, $decision, $home, true, false, Lastmod::resolve( $this->stamps?->lastmod_of( $stamps[ $post->ID ] ?? null ), $post->post_modified_gmt ) );

			if ( $entry instanceof Entry ) {
				$entries[ $post->ID ]   = $entry;
				$decisions[ $post->ID ] = $decision;
				$accepted[ $post->ID ]  = $post;
			}
		}

		return array(
			'entries'   => $entries,
			'decisions' => $decisions,
			'posts'     => $accepted,
		);
	}

	/**
	 * Makes the final entries of the accepted posts: with the images on, the featured image and the images of the stored body
	 * go through the resolver and the entry is made again with them by the same eligibility function; with the images off,
	 * or nothing accepted, nothing is read and nothing is asked. The entries are counted against the entry budget as they
	 * are made, and collecting stops before the first one that does not fit after the others.
	 *
	 * @param array{entries: array<int, Entry>, decisions: array<int, IndexDecision>, posts: array<int, WP_Post>} $decided The accepted posts.
	 * @param string                                                                                              $home    The absolute home URL.
	 * @param int|null                                                                                            $stop    The ID where the batch ends, null for none.
	 * @return array{entries: array<int, Entry>, stop: int|null} The final entries by ID, and where the batch ends now (earlier when the featured image values or the entries did not fit their budgets).
	 * @throws SourceError MEMORY_BUDGET when the featured image value of the first accepted post, or the first entry, does not fit its budget; the errors of MetaRows and of the media port.
	 */
	private function finished( array $decided, string $home, ?int $stop ): array {
		$target   = $this->settings->sitemap_images() ? $this->settings->sitemap_images_per_url() : 0;
		$end      = $stop;
		$featured = array();

		if ( $target > 0 && array() !== $decided['entries'] ) {
			$posts   = array_values( $decided['posts'] );
			$scope   = MetaScope::prepare( $this->meta_rows, $posts, array( self::THUMBNAIL_KEY ), self::THUMBNAIL_BUDGET );
			$covered = $scope->covered();
			$list    = array_slice( $posts, 0, $covered );

			$scope->run(
				static function () use ( $list, &$featured ): void {
					foreach ( $list as $post ) {
						$featured[ $post->ID ] = (int) get_post_thumbnail_id( $post );
					}
				}
			);

			$end = self::earlier( $stop, self::first_uncovered( array_keys( $decided['posts'] ), $covered ) );
		}

		$entries = array();
		$left    = $this->entry_budget;

		foreach ( $decided['posts'] as $id => $post ) {
			if ( null !== $end && $id >= $end ) {
				break;
			}

			$entry = $decided['entries'][ $id ];

			if ( $target > 0 ) {
				$made = Eligibility::accept( $id, $decided['decisions'][ $id ], $home, true, false, $entry->lastmod, $this->images->resolve( ImageCandidates::of( $post, $featured[ $id ] ?? 0 ), $target ) );

				if ( ! $made instanceof Entry ) {
					continue;
				}

				$entry = $made;
			}

			$cost = self::cost( $entry );

			if ( $cost > $left ) {
				if ( array() === $entries ) {
					throw SourceError::memory_budget();
				}

				// This entry does not fit after the others: it, and every row after it, is left for the next call.
				$end = $id;

				break;
			}

			$left -= $cost;

			$entries[ $id ] = $entry;
		}

		return array(
			'entries' => $entries,
			'stop'    => $end,
		);
	}
}
