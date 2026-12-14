<?php
/**
 * The sitemap source of the archive pages of the public custom post types.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Sitemap;

use InvalidArgumentException;
use MagneroSEO\Domain\Context;
use MagneroSEO\Domain\Indexing;
use MagneroSEO\Domain\Settings;
use MagneroSEO\Domain\Sitemap\Eligibility;
use MagneroSEO\Domain\Sitemap\Entry;
use MagneroSEO\Domain\Sitemap\Lastmod;
use MagneroSEO\Domain\Sitemap\Route;
use MagneroSEO\Domain\Sitemap\Source;
use MagneroSEO\Domain\Sitemap\SourceBatch;
use MagneroSEO\Domain\Sitemap\SourceError;
use MagneroSEO\Domain\Url;
use MagneroSEO\Infrastructure\WordPress\Multilingual\OperationFrame;
use wpdb;

/**
 * One small file that lists the archive page of every registered, viewable custom post type that has an archive (has_archive), next to the
 * files of the single posts: a "projeler" archive whose single projects are in the sitemap is a page a search engine should find too.
 *
 * What is listed: a type other than the built in "post" (its archive is the blog page or the home page, and a static posts page is a page
 * of the site that the page files already list) and other than the media library, whose key is a valid subtype, that is viewable, that has
 * an archive address, whose sitemap choice is not off (a type left out of the sitemap leaves its archive out with it) and that has at least
 * one published post without a password (an archive without content is not offered). The page is judged by the shared indexing policy as the
 * archive page it is (Indexing::decide() with the archive context of the type), so a type that is noindex in the settings has no archive
 * entry either, and Eligibility::accept() turns the decision into an entry or leaves it out. The lastmod is the newest modification time in GMT
 * among the published posts of the type: no other date is invented.
 *
 * The identifier of an entry is the 1-based position of its type in the order of the type names, so the stream is ordered and resumable like
 * every other source. The key is "posts:" and a fixed name that no registered type may use (a type of that name makes the source empty); the
 * file therefore has the address of a post type file, and the index names it only when it has an entry.
 *
 * Nothing is listed while a multilingual layer is active for the answer: the address of an archive depends on the language there, and a file
 * that names the archive of one language in the file of another is worse than none. Nothing is kept between calls.
 */
final class ArchiveSource implements Source {

	/**
	 * The subtype of the file: a valid subtype (Route::is_subtype()) that is longer than the 20 characters WordPress allows a post type.
	 */
	public const SUBTYPE = 'post-type-archives-of-the-site';

	/**
	 * Creates the source; it stores what it is given and nothing else.
	 *
	 * @param wpdb                $database The database of WordPress.
	 * @param Settings            $settings The settings of the request.
	 * @param OperationFrame|null $frame    The language of the operation, null for none.
	 */
	public function __construct(
		private readonly wpdb $database,
		private readonly Settings $settings,
		private readonly ?OperationFrame $frame = null,
	) {
	}

	/**
	 * The identifier of the source: "posts:" and the fixed subtype.
	 */
	public function key(): string {
		return 'posts:' . self::SUBTYPE;
	}

	/**
	 * Reads the next batch: the archive entries of the types whose position is greater than $after_id, at most $limit positions.
	 *
	 * @param int $after_id The cursor: the last scanned position before this batch, at least 0.
	 * @param int $limit    The most positions the batch may scan, at least 1.
	 * @throws InvalidArgumentException When the cursor is negative or the limit is below 1.
	 * @throws SourceError              When the newest modification time of a type cannot be read.
	 */
	public function next( int $after_id, int $limit ): SourceBatch {
		if ( $after_id < 0 || $limit < 1 ) {
			$error = new InvalidArgumentException( 'A sitemap archive source needs a cursor of at least 0 and a limit of at least 1.' );

			throw $error;
		}

		$types = $this->types();
		$total = count( $types );

		if ( $after_id >= $total ) {
			return SourceBatch::create( $after_id, array(), array(), true );
		}

		$home        = home_url( '/' );
		$site_public = (bool) get_option( 'blog_public' );
		$scanned     = array();
		$entries     = array();
		$last        = min( $total, $after_id + $limit );

		for ( $position = $after_id + 1; $position <= $last; ++$position ) {
			$scanned[] = $position;
			$type      = $types[ $position - 1 ];
			$link      = get_post_type_archive_link( $type );

			if ( ! is_string( $link ) || '' === $link ) {
				continue;
			}

			$decision = Indexing::decide(
				new Context(
					type: Context::POST_TYPE_ARCHIVE,
					subtype: $type,
					url: Url::sanitize( $link ),
					site_public: $site_public,
				),
				$this->settings
			);

			if ( $decision->noindex ) {
				continue;
			}

			$modified = $this->newest( $type );

			if ( null === $modified ) {
				continue;
			}

			$entry = Eligibility::accept( $position, $decision, $home, true, false, Lastmod::parse( $modified ) );

			if ( $entry instanceof Entry ) {
				$entries[] = $entry;
			}
		}

		return SourceBatch::create( $after_id, $scanned, $entries, $last >= $total );
	}

	/**
	 * The sorted keys of the types whose archive may be offered, from what is registered now. Empty while the sitemap is off, while a multilingual layer is active or
	 * when a registered type already has the key of this source.
	 *
	 * @return list<string>
	 */
	private function types(): array {
		if ( ! $this->settings->sitemap_enabled() || ( null !== $this->frame && $this->frame->is_active() ) || post_type_exists( self::SUBTYPE ) ) {
			return array();
		}

		$types = array();

		foreach ( get_post_types() as $type ) {
			$type = (string) $type;

			if ( 'post' === $type || 'attachment' === $type || ! Route::is_subtype( $type ) || ! is_post_type_viewable( $type ) || false === $this->settings->post_type_sitemap( $type ) ) {
				continue;
			}

			$object = get_post_type_object( $type );

			if ( null !== $object && ! empty( $object->has_archive ) ) {
				$types[] = $type;
			}
		}

		sort( $types, SORT_STRING );

		return $types;
	}

	/**
	 * The newest modification time in GMT of the published posts of a type that have no password, null when there is none.
	 *
	 * @param string $type The post type.
	 * @throws SourceError QUERY_FAILED when the database reports an error.
	 */
	private function newest( string $type ): ?string {
		$this->database->last_error = '';

		$value = $this->database->get_var(
			$this->database->prepare(
				'SELECT MAX( post_modified_gmt ) FROM %i WHERE post_type = %s AND post_status = %s AND post_password = %s',
				$this->database->posts,
				$type,
				'publish',
				''
			)
		);

		if ( '' !== (string) $this->database->last_error ) {
			throw SourceError::query_failed();
		}

		return is_string( $value ) && '' !== $value ? $value : null;
	}
}
