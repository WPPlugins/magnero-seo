<?php
/**
 * The media library port for the sitemap: the answers of MediaCatalog, with every row it needs read within a budget.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Sitemap;

use MagneroSEO\Domain\ImageCatalog;
use MagneroSEO\Domain\ImageFacts;
use MagneroSEO\Domain\Sitemap\SourceError;
use MagneroSEO\Domain\SocialImage;
use WP_Post;
use wpdb;

/**
 * Answers the sitemap's questions about image candidates exactly as MediaCatalog answers them, and differs in one thing
 * only: how the rows that the answers rest on reach PHP. The decisions are the same ones, written the same way (the lookup
 * of the registered image behind a URL, the uploads boundary that is drawn in one place, the full image and every generated
 * size with their stored type and size, the parent's visibility, the URL and the metadata of an attachment as core and its
 * filters build them): this is a copy of that logic around different reads, and a native check compares the two ports on
 * the same candidates.
 *
 * Why it exists: MediaCatalog reads the attachments, their parents and ALL the meta of the attachments through
 * _prime_post_caches(), which selects every column of every post that is not cached (a body of any size included) and
 * always primes the whole meta of the attachments, whatever else is stored on them. For a sitemap that walks thousands of
 * posts that is not a load the product can bound. This port reads instead:
 *
 *  1. the attachments that the candidates may stand for: the hinted IDs, and the attachments whose stored file is one of the
 *     paths below the uploads base (one prepared lookup that reads IDs only, run once);
 *  2. the complete rows of those that are not cached, through PostRows (the sizes are measured on the database server and the
 *     rows come back only while they fit the budget); each row is put into the post cache of WordPress for the time of the
 *     call so that the core functions that take an ID (wp_get_attachment_url() and the like) find it and read nothing;
 *  3. the stored values of "_wp_attached_file" and "_wp_attachment_metadata" of those attachments and nothing else of their
 *     meta, through MetaScope (MetaRows: measured, within a budget): the filters of core and the defaults apply to those
 *     reads as they always do, and no meta cache entry, whole or partial, is written;
 *  4. after the images are matched, the rows of the parents of the images that matched, the same bounded way, and nothing of
 *     their meta or terms;
 *  5. in the end it takes from the post cache the rows it put there (a row that was cached before is left where it was),
 *     whatever way the call ends.
 *
 * The answers (one ImageFacts for each key of the candidates, the same keys) are the ones MediaCatalog gives. Everything
 * the port loads itself is bounded by the two budgets: the complete rows of the attachments and the parents together (the
 * text columns and a fixed share per row, as PostRows counts them) and the stored values of each of the two meta keys. A row
 * or a value that does not fit is not skipped, shortened or treated as "not media": the call fails with the fixed SourceError
 * MEMORY_BUDGET (QUERY_FAILED for a database that fails or a post cache that refuses to hold a row, ORDER_BROKEN for a row
 * that changed between the two statements that read it), so an image is never dropped quietly. The budgets are not a promise
 * about the peak memory of PHP.
 *
 * A row that is already in the post cache is used as it is: it is in memory already, so it is neither read again, counted against the
 * row budget nor removed afterwards (only the rows this call put there are taken out, after a success and after an error alike).
 *
 * Limits: what a filter of WordPress or of another plugin allocates or reads (the URL or the metadata of an attachment, another
 * meta key of the attachment) is outside the budgets, and WordPress reads for it what it reads. A post cache that refuses
 * additions (wp_suspend_cache_addition()) is detected and the call fails closed. No object cache driver is claimed. Nothing is
 * kept between two calls, and no network request is made.
 */
final class BoundedMediaCatalog implements ImageCatalog {

	/**
	 * The default budget for the rows of the attachments and their parents: 4 MiB.
	 */
	public const ROW_BUDGET = 4194304;

	/**
	 * The default budget for the stored values of each of the two meta keys of the attachments: 2 MiB.
	 */
	public const META_BUDGET = 2097152;

	/**
	 * Most attachments the path lookup may return.
	 */
	private const MAX_HITS = 60;

	/**
	 * Bytes counted for every row on top of its text, as PostRows counts them.
	 */
	private const ROW_OVERHEAD = 4096;

	/**
	 * The extensions an original upload may have when a generated size of it is in another format (a JPEG whose sizes
	 * WordPress wrote as WebP, for one): the lookup of a sized URL also tries the name with each of them.
	 */
	private const ORIGINAL_EXTENSIONS = array( 'jpg', 'jpeg', 'png', 'gif', 'webp' );

	/**
	 * The meta keys of an attachment that the answers rest on.
	 */
	private const META_KEYS = array( '_wp_attached_file', '_wp_attachment_metadata' );

	/**
	 * The 23 columns of the posts table, in the order of the table: the explicit projection PostRows needs.
	 */
	private const CORE_COLUMNS = array(
		'ID',
		'post_author',
		'post_date',
		'post_date_gmt',
		'post_content',
		'post_title',
		'post_excerpt',
		'post_status',
		'comment_status',
		'ping_status',
		'post_password',
		'post_name',
		'to_ping',
		'pinged',
		'post_modified',
		'post_modified_gmt',
		'post_content_filtered',
		'post_parent',
		'guid',
		'menu_order',
		'post_type',
		'post_mime_type',
		'comment_count',
	);

	/**
	 * The columns of variable length: their byte length is what the row budget measures, as PostRows measures it.
	 */
	private const TEXT_COLUMNS = array(
		'post_title',
		'post_content',
		'post_excerpt',
		'post_content_filtered',
		'post_name',
		'post_status',
		'post_type',
		'post_password',
		'post_mime_type',
		'guid',
		'to_ping',
		'pinged',
		'comment_status',
		'ping_status',
	);

	/**
	 * Creates the port.
	 *
	 * @param wpdb $database    The database of WordPress.
	 * @param int  $row_budget  The most bytes the rows of the attachments and their parents may take, at least 1.
	 * @param int  $meta_budget The most bytes the stored values of each of the two meta keys may take, at least 1.
	 */
	public function __construct(
		private readonly wpdb $database,
		private readonly int $row_budget = self::ROW_BUDGET,
		private readonly int $meta_budget = self::META_BUDGET,
	) {
	}

	/**
	 * Looks up the registered media behind every candidate, as one batch.
	 *
	 * @param array<int, array{url: string, id: int}> $candidates At most MAX_CANDIDATES candidates, keyed by their position.
	 * @return array<int, ImageFacts> One answer per candidate, with the same keys.
	 * @throws SourceError MEMORY_BUDGET when the rows or the stored values do not fit the budgets; QUERY_FAILED when the database fails or the post cache does not hold a row it was given; ORDER_BROKEN when a row changed between the two statements that read it.
	 */
	public function inspect( array $candidates ): array {
		$candidates = array_slice( $candidates, 0, self::MAX_CANDIDATES, true );
		$base       = $this->uploads_base();
		$ids        = $this->attachment_ids( $candidates, $base );
		$added      = array();
		$left       = $this->row_budget;

		try {
			$described = $this->described( $ids, $base, $added, $left );
			$matches   = array();

			foreach ( $candidates as $key => $candidate ) {
				$matches[ $key ] = $this->match( $candidate, $base, $ids, $described );
			}

			return $this->in_public( $matches, $added, $left );
		} finally {
			foreach ( $added as $id ) {
				wp_cache_delete( $id, 'posts' );
			}
		}
	}

	/**
	 * The attachments the candidates may stand for: the hinted IDs and the attachments whose stored file is one of the paths
	 * of the candidates. They are only the ones to look at; which URL belongs to which one is decided by match().
	 *
	 * @param array<int, array{url: string, id: int}> $candidates The candidates.
	 * @param string                                  $base       Uploads base URL, may be empty.
	 * @return int[] The IDs, ascending, without repeats.
	 */
	private function attachment_ids( array $candidates, string $base ): array {
		$ids   = array();
		$paths = array();

		foreach ( $candidates as $candidate ) {
			if ( $candidate['id'] > 0 ) {
				$ids[ $candidate['id'] ] = $candidate['id'];
			}

			foreach ( $this->paths_of( $candidate['url'], $base ) as $path ) {
				$paths[ $path ] = $path;
			}
		}

		foreach ( $this->attachments_with_files( array_values( $paths ) ) as $id ) {
			$ids[ $id ] = $id;
		}

		ksort( $ids );

		return array_values( $ids );
	}

	/**
	 * What WordPress reports for each of the attachments: reads their rows and the two meta values within the budgets, and
	 * describes every one of them with the core functions, in a scope where only those two values are answered from the
	 * bounded rows.
	 *
	 * @param int[]  $ids    The IDs, ascending.
	 * @param string $base   Uploads base URL, may be empty.
	 * @param int[]  &$added The IDs of the rows put into the post cache: this call adds to it.
	 * @param int    &$left  What is left of the row budget: this call subtracts what it reads.
	 * @return array<int, array{full: ImageFacts, urls: array<string, ImageFacts>}|null> What WordPress reports for each ID, null when it is not an attachment.
	 * @throws SourceError MEMORY_BUDGET when the rows or the stored values do not fit the budgets; QUERY_FAILED and ORDER_BROKEN as the readers raise them.
	 */
	private function described( array $ids, string $base, array &$added, int &$left ): array {
		if ( array() === $ids ) {
			return array();
		}

		$attachments = $this->warm( $ids, $added, $left );
		$scope       = MetaScope::prepare( new MetaRows( $this->database ), $attachments, self::META_KEYS, $this->meta_budget );

		if ( $scope->covered() < count( $attachments ) ) {
			throw SourceError::memory_budget();
		}

		$described = array();

		$scope->run(
			function () use ( $ids, $base, &$described ): void {
				foreach ( $ids as $id ) {
					$described[ $id ] = $this->describe( $id, $base );
				}
			}
		);

		return $described;
	}

	/**
	 * Makes sure that the posts of the IDs that exist are in the post cache: the ones that are not cached are read through
	 * PostRows within what is left of the row budget and put there. Returns the posts that exist.
	 *
	 * @param int[] $ids    The IDs, ascending.
	 * @param int[] &$added The IDs of the rows this call put into the cache, to take out again: this call adds to it.
	 * @param int   &$left  What is left of the row budget: this call subtracts what it reads.
	 * @return WP_Post[] The posts of the IDs that exist, a list in ascending order of ID.
	 * @throws SourceError MEMORY_BUDGET when the rows do not fit the budget; QUERY_FAILED when the database fails or the post cache does not hold a row that was put into it; ORDER_BROKEN as PostRows raises it.
	 */
	private function warm( array $ids, array &$added, int &$left ): array {
		$cached  = array() === $ids ? array() : wp_cache_get_multiple( $ids, 'posts' );
		$posts   = array();
		$missing = array();

		foreach ( $ids as $id ) {
			if ( false === ( $cached[ $id ] ?? false ) ) {
				$missing[] = $id;

				continue;
			}

			$post = get_post( $id );

			if ( $post instanceof WP_Post ) {
				$posts[ $id ] = $post;
			}
		}

		$reader = new PostRows( $this->database );
		$cursor = 0;

		while ( array() !== $missing ) {
			if ( $left < 1 ) {
				throw SourceError::memory_budget();
			}

			$read = $reader->read( $this->select( $missing, $cursor ), $cursor, count( $missing ) + 1, $left );

			foreach ( $read['posts'] as $post ) {
				$left -= self::cost( $post );

				$this->keep( $post, $added );

				$posts[ $post->ID ] = $post;
			}

			$last = array() === $read['scanned_ids'] ? null : $read['scanned_ids'][ count( $read['scanned_ids'] ) - 1 ];

			if ( $read['exhausted'] || null === $last ) {
				break;
			}

			$cursor  = $last;
			$missing = array_values( array_filter( $missing, static fn ( int $id ): bool => $id > $last ) );
		}

		ksort( $posts );

		return array_values( $posts );
	}

	/**
	 * The complete post SELECT PostRows reads: the 23 core columns by name, for the given IDs after the cursor.
	 *
	 * @param int[] $ids    The IDs that are not cached yet, ascending.
	 * @param int   $cursor The last ID that was scanned before, 0 at the start.
	 * @throws SourceError QUERY_FAILED when the database does not give a statement back.
	 */
	private function select( array $ids, int $cursor ): string {
		$posts   = $this->database->posts;
		$columns = array();

		foreach ( self::CORE_COLUMNS as $column ) {
			$columns[] = $posts . '.' . $column;
		}

		$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$where = $this->database->prepare( $posts . '.ID IN (' . $marks . ') AND ' . $posts . '.ID > %d', ...array_merge( $ids, array( $cursor ) ) );

		if ( ! is_string( $where ) ) {
			throw SourceError::query_failed();
		}

		return 'SELECT ' . implode( ', ', $columns ) . ' FROM ' . $posts . ' WHERE ' . $where;
	}

	/**
	 * Puts a row that was just read into the post cache and checks that the cache holds it. A cache that refuses additions
	 * would leave core to select the row again without a bound, so that is a failure and not a fallback.
	 *
	 * @param WP_Post $post   The post, as PostRows read it.
	 * @param int[]   &$added The IDs of the rows put into the cache by this call: a row that this call added is added to it.
	 * @throws SourceError QUERY_FAILED when the cache does not hold the row afterwards.
	 */
	private function keep( WP_Post $post, array &$added ): void {
		if ( wp_cache_add( $post->ID, $post, 'posts' ) ) {
			$added[] = $post->ID;
		}

		if ( false === wp_cache_get( $post->ID, 'posts' ) ) {
			throw SourceError::query_failed();
		}
	}

	/**
	 * What a row costs against the row budget: its text columns and a fixed share, as PostRows counts it.
	 *
	 * @param WP_Post $post The post.
	 */
	private static function cost( WP_Post $post ): int {
		$bytes = self::ROW_OVERHEAD;

		foreach ( self::TEXT_COLUMNS as $column ) {
			$bytes += strlen( (string) $post->$column );
		}

		return $bytes;
	}

	/**
	 * The uploads base URL WordPress reports, an empty string when the uploads folder has an error. Reading it is an option
	 * read from memory; the folder is not created.
	 */
	private function uploads_base(): string {
		$uploads = wp_get_upload_dir();

		return false === $uploads['error'] ? $uploads['baseurl'] : '';
	}

	/**
	 * The path of a URL below the uploads base URL: null for a URL outside it, one with a query or a fragment, and when
	 * there is no base. The schemes are not compared: WordPress itself moves an attachment URL to https on an https page.
	 * This is the one place that draws the boundary; every URL that can match goes through it.
	 *
	 * @param string $url  A URL.
	 * @param string $base Uploads base URL, may be empty.
	 */
	private function below_uploads( string $url, string $base ): ?string {
		if ( '' === $url || '' === $base ) {
			return null;
		}

		$prefix = (string) preg_replace( '#^https?:#i', '', trailingslashit( $base ) );
		$here   = (string) preg_replace( '#^https?:#i', '', $url );

		if ( ! str_starts_with( $here, $prefix ) ) {
			return null;
		}

		$path = substr( $here, strlen( $prefix ) );

		return '' === $path || false !== strpbrk( $path, '?#' ) ? null : $path;
	}

	/**
	 * The stored "_wp_attached_file" values a URL may stand for: the path below the uploads base, and for a sized URL
	 * ("-WxH" before the extension) the name of the original too, with the same and with every other usual extension. They
	 * only find the attachment that may own the URL; the exact URL match that proves it is made later. Nothing for a URL
	 * outside the uploads base or one the lookup cannot carry (a comma would split its list).
	 *
	 * @param string $url  Candidate URL, may be empty.
	 * @param string $base Uploads base URL, may be empty.
	 * @return string[]
	 */
	private function paths_of( string $url, string $base ): array {
		$path = $this->below_uploads( $url, $base );

		if ( null === $path || str_contains( $path, ',' ) ) {
			return array();
		}

		$paths = array( $path );

		if ( 1 === preg_match( '#^(.+)-[0-9]{1,5}x[0-9]{1,5}\.([A-Za-z0-9]{2,5})$#', $path, $parts ) ) {
			$paths[] = $parts[1] . '.' . $parts[2];

			foreach ( self::ORIGINAL_EXTENSIONS as $extension ) {
				if ( strtolower( $parts[2] ) !== $extension ) {
					$paths[] = $parts[1] . '.' . $extension;
				}
			}
		}

		return $paths;
	}

	/**
	 * The attachments whose stored file is one of the paths, in one prepared query that reads IDs only. The comparison of
	 * the database is not case sensitive; the exact match that counts is made on the URLs afterwards.
	 *
	 * @param string[] $paths Stored file paths, below the uploads folder, without commas.
	 * @return int[]
	 */
	private function attachments_with_files( array $paths ): array {
		if ( array() === $paths ) {
			return array();
		}

		$marks     = implode( ', ', array_fill( 0, count( $paths ), '%s' ) );
		$statement = $this->database->prepare(
			'SELECT post_id FROM %i WHERE meta_key = %s AND meta_value IN (' . $marks . ') ORDER BY post_id ASC LIMIT %d',
			...array_merge( array( $this->database->postmeta, '_wp_attached_file' ), $paths, array( self::MAX_HITS ) )
		);

		if ( ! is_string( $statement ) ) {
			throw SourceError::query_failed();
		}

		$this->database->flush();

		$found = $this->database->get_col( $statement );

		if ( '' !== $this->database->last_error || ! is_array( $found ) ) {
			throw SourceError::query_failed();
		}

		$ids = array_map( 'intval', $found );

		return array_values( array_unique( array_filter( $ids, static fn ( int $id ): bool => $id > 0 ) ) );
	}

	/**
	 * The stored cached post of an ID, null when it does not exist. A missing post is recognised by its absence from the post
	 * cache that warm() has just filled, so WordPress is never asked for an ID that is not there.
	 *
	 * @param int $id Post ID.
	 */
	private function cached_post( int $id ): ?WP_Post {
		if ( $id < 1 || false === wp_cache_get( $id, 'posts' ) ) {
			return null;
		}

		$post = get_post( $id );

		return $post instanceof WP_Post ? $post : null;
	}

	/**
	 * What WordPress reports for one attachment: the URL of the full image and of each generated size, each with its
	 * facts (or the rejection that the stored values earn).
	 *
	 * @param int    $id   Attachment ID.
	 * @param string $base Uploads base URL, may be empty.
	 * @return array{full: ImageFacts, urls: array<string, ImageFacts>}|null Null when it is not an attachment.
	 */
	private function describe( int $id, string $base ): ?array {
		$post = $this->cached_post( $id );

		if ( null === $post || 'attachment' !== $post->post_type ) {
			return null;
		}

		$file = get_post_meta( $id, '_wp_attached_file', true );
		$url  = wp_get_attachment_url( $id );

		if ( ! is_string( $file ) || '' === $file || ! is_string( $url ) || '' === $url ) {
			return array(
				'full' => ImageFacts::rejected( SocialImage::REASON_NO_METADATA ),
				'urls' => array(),
			);
		}

		if ( null === $this->below_uploads( $url, $base ) ) {
			// WordPress reports an address outside the uploads folder (a CDN, a query...): not verifiable here.
			return array(
				'full' => ImageFacts::rejected( SocialImage::REASON_NOT_MEDIA ),
				'urls' => array(),
			);
		}

		$stored = wp_get_attachment_metadata( $id, true );
		$stored = is_array( $stored ) ? $stored : array();
		$full   = $this->full_facts( $url, $file, strtolower( trim( (string) $post->post_mime_type ) ), $stored );
		$urls   = array( $url => $full );
		$sizes  = $stored['sizes'] ?? array();

		if ( ! is_array( $sizes ) ) {
			return array(
				'full' => $full,
				'urls' => $urls,
			);
		}

		foreach ( $sizes as $size ) {
			if ( ! is_array( $size ) ) {
				continue;
			}

			$name = $size['file'] ?? null;

			if ( ! is_string( $name ) || '' === $name ) {
				continue;
			}

			// The URL of a size, built the two ways WordPress builds it (image_downsize() and image_get_intermediate_size()).
			foreach ( array( str_replace( wp_basename( $url ), $name, $url ), path_join( dirname( $url ), $name ) ) as $variant ) {
				if ( ! isset( $urls[ $variant ] ) && null !== $this->below_uploads( $variant, $base ) ) {
					$urls[ $variant ] = $this->size_facts( $variant, $name, $size );
				}
			}
		}

		return array(
			'full' => $full,
			'urls' => $urls,
		);
	}

	/**
	 * The facts of the full image: its stored type, and its stored size, file name and URL that must agree. The attachment's
	 * own MIME type is the type; the size is the one stored for the full image, never one of a variant.
	 *
	 * @param string                  $url    URL WordPress reports for the full image.
	 * @param string                  $file   Stored "_wp_attached_file".
	 * @param string                  $mime   Lowercase MIME type of the attachment.
	 * @param array<array-key, mixed> $stored Stored attachment metadata.
	 */
	private function full_facts( string $url, string $file, string $mime, array $stored ): ImageFacts {
		if ( ! isset( SocialImage::MIME_EXTENSIONS[ $mime ] ) ) {
			// The policy turns a type it does not support into its own reason.
			return ImageFacts::of( $url, $mime, 0, 0 );
		}

		$width  = $stored['width'] ?? null;
		$height = $stored['height'] ?? null;
		$named  = $stored['file'] ?? null;

		if ( null === $width || null === $height || null === $named ) {
			return ImageFacts::rejected( SocialImage::REASON_NO_METADATA );
		}

		if ( ! is_int( $width ) || ! is_int( $height ) || $width < 1 || $height < 1 || $named !== $file ) {
			return ImageFacts::rejected( SocialImage::REASON_INCONSISTENT );
		}

		if ( ! SocialImage::extension_fits( $mime, $file ) || ! str_ends_with( (string) strtok( $url, '?#' ), '/' . wp_basename( $file ) ) ) {
			return ImageFacts::rejected( SocialImage::REASON_INCONSISTENT );
		}

		return ImageFacts::of( $url, $mime, $width, $height );
	}

	/**
	 * The facts of one generated size: its own stored type and size, never the original's.
	 *
	 * @param string                  $url  URL of this size.
	 * @param string                  $name Stored file name of this size.
	 * @param array<array-key, mixed> $size One entry of the stored "sizes".
	 */
	private function size_facts( string $url, string $name, array $size ): ImageFacts {
		$mime   = $size['mime-type'] ?? null;
		$width  = $size['width'] ?? null;
		$height = $size['height'] ?? null;

		if ( null === $mime || null === $width || null === $height ) {
			return ImageFacts::rejected( SocialImage::REASON_NO_METADATA );
		}

		if ( ! is_string( $mime ) || ! is_int( $width ) || ! is_int( $height ) ) {
			return ImageFacts::rejected( SocialImage::REASON_INCONSISTENT );
		}

		$mime = strtolower( trim( $mime ) );

		if ( ! isset( SocialImage::MIME_EXTENSIONS[ $mime ] ) ) {
			// The policy turns a type it does not support into its own reason.
			return ImageFacts::of( $url, $mime, 0, 0 );
		}

		if ( $width < 1 || $height < 1 || ! SocialImage::extension_fits( $mime, $name ) ) {
			return ImageFacts::rejected( SocialImage::REASON_INCONSISTENT );
		}

		return ImageFacts::of( $url, $mime, $width, $height );
	}

	/**
	 * The attachment and the facts one candidate stands for. A candidate with a URL has to be a URL that an attachment
	 * reports for itself and that lies below the uploads base without a query or fragment (the hinted attachment is tried
	 * first, and a hint never replaces the URL match); a candidate with an ID only is that attachment's full image.
	 *
	 * @param array{url: string, id: int}                                               $candidate The candidate.
	 * @param string                                                                    $base      Uploads base URL, may be empty.
	 * @param int[]                                                                     $ids       The attachments that were looked at, lowest ID first.
	 * @param array<int, array{full: ImageFacts, urls: array<string, ImageFacts>}|null> $described What WordPress reports for each of them.
	 * @return array{id: int, facts: ImageFacts} The attachment ID, 0 when there is none, and the facts or the rejection.
	 */
	private function match( array $candidate, string $base, array $ids, array $described ): array {
		if ( '' === $candidate['url'] ) {
			$entry = $candidate['id'] > 0 ? ( $described[ $candidate['id'] ] ?? null ) : null;

			return null === $entry ? $this->unmatched() : array(
				'id'    => $candidate['id'],
				'facts' => $entry['full'],
			);
		}

		if ( null === $this->below_uploads( $candidate['url'], $base ) ) {
			return $this->unmatched();
		}

		$order = $candidate['id'] > 0 ? array_unique( array_merge( array( $candidate['id'] ), $ids ) ) : $ids;

		foreach ( $order as $id ) {
			$entry = $described[ $id ] ?? null;
			$facts = null === $entry ? null : ( $entry['urls'][ $candidate['url'] ] ?? null );

			if ( $facts instanceof ImageFacts ) {
				return array(
					'id'    => $id,
					'facts' => $facts,
				);
			}
		}

		return $this->unmatched();
	}

	/**
	 * The answer for a candidate that no registered image stands behind.
	 *
	 * @return array{id: int, facts: ImageFacts}
	 */
	private function unmatched(): array {
		return array(
			'id'    => 0,
			'facts' => ImageFacts::rejected( SocialImage::REASON_NOT_MEDIA ),
		);
	}

	/**
	 * Takes the images that belong to non-public content out of the answers. An attachment is public when its status is
	 * "inherit" or "publish" and the post it is attached to is published, not password protected and of a viewable post
	 * type; an attachment that is attached to nothing is public. Only the parents of images that matched are read, in one
	 * bounded batch.
	 *
	 * @param array<int, array{id: int, facts: ImageFacts}> $matches The matched attachment and the facts, by candidate position.
	 * @param int[]                                         &$added  The IDs of the rows put into the post cache: this call adds to it.
	 * @param int                                           &$left   What is left of the row budget: this call subtracts what it reads.
	 * @return array<int, ImageFacts>
	 * @throws SourceError MEMORY_BUDGET when the parents do not fit what is left of the row budget; QUERY_FAILED and ORDER_BROKEN as the readers raise them.
	 */
	private function in_public( array $matches, array &$added, int &$left ): array {
		$parents = array();

		foreach ( $matches as $match ) {
			$post = $match['id'] > 0 ? $this->cached_post( $match['id'] ) : null;

			if ( null !== $post && (int) $post->post_parent > 0 && (int) $post->post_parent !== $match['id'] ) {
				$parents[ (int) $post->post_parent ] = (int) $post->post_parent;
			}
		}

		if ( array() !== $parents ) {
			ksort( $parents );

			$this->warm( array_values( $parents ), $added, $left );
		}

		$answers = array();

		foreach ( $matches as $key => $match ) {
			$post = $match['id'] > 0 ? $this->cached_post( $match['id'] ) : null;

			$answers[ $key ] = null !== $post && ! $this->is_public( $post ) ? ImageFacts::rejected( SocialImage::REASON_NOT_PUBLIC ) : $match['facts'];
		}

		return $answers;
	}

	/**
	 * Whether an attachment may be shown on a public page.
	 *
	 * @param WP_Post $attachment An attachment whose parent (if any) is in the post cache or does not exist.
	 */
	private function is_public( WP_Post $attachment ): bool {
		if ( ! in_array( $attachment->post_status, array( 'inherit', 'publish' ), true ) ) {
			return false;
		}

		$parent_id = (int) $attachment->post_parent;

		if ( $parent_id < 1 || $parent_id === (int) $attachment->ID ) {
			return true;
		}

		$parent = $this->cached_post( $parent_id );

		// Like WordPress itself, an attachment whose parent is gone counts as attached to nothing. A parent counts as public
		// only when it is published, has no password and is of a post type that has public pages at all.
		return null === $parent || ( 'publish' === $parent->post_status && '' === (string) $parent->post_password && is_post_type_viewable( $parent->post_type ) );
	}
}
