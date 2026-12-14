<?php
/**
 * Reads the links of one source post for the link checker, from the content that is stored.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Crawler;

use Closure;
use MagneroSEO\Domain\Analysis\HtmlExtractor;
use MagneroSEO\Domain\Crawler\LinkCandidates;
use MagneroSEO\Domain\Crawler\Limits;
use MagneroSEO\Domain\Crawler\SourceScan;
use MagneroSEO\Domain\Crawler\Target;
use MagneroSEO\Infrastructure\WordPress\ObjectFacts;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use WP_Post;

/**
 * The one reader of a source post, used by the intake (what to queue) and by the worker (is the queued link still in the source, and what is its address).
 * It reads the stored content of one published, password-free post of a supported type, through the same HTML reader the link analysis uses (no
 * request, nothing executed or rendered, shortcodes not expanded), and nothing else: no meta, no term, no remote content.
 *
 *  - A post that is not published, is password protected, is not of a supported type, has no address or whose stored content is larger than
 *    Limits::SOURCE_BYTES is refused with its own status (a large post is refused whole, never cut: a cut post would look fully read).
 *  - The hash of the source is the hash of its address and its stored content: when either changes, every candidate queued under the old hash is outdated
 *    and is discarded instead of being checked.
 *  - The links go through LinkCandidates (the strict rules of the intake). A partial read (the reader left links out, or more than
 *    Limits::LINKS_PER_POST addresses) says so.
 *
 * Reading the same post again under the same hash in one request does not extract again (a small memory of the last few reads).
 */
final class SourceReader {

	/**
	 * Most reads that are remembered.
	 */
	private const MEMORY = 8;

	/**
	 * The reads of this request, by post ID: the hash and the result.
	 *
	 * @var array<int, array{0: string, 1: SourceScan}>
	 */
	private array $memory = array();

	/**
	 * Creates the reader.
	 *
	 * @param ObjectSupport $support The post types that carry Magnero SEO data.
	 * @param Closure       $home    Returns the home address of the site (home_url( '/' )).
	 */
	public function __construct( private readonly ObjectSupport $support, private readonly Closure $home ) {
	}

	/**
	 * Reads one source post by its ID.
	 *
	 * @param int $post_id The post ID.
	 */
	public function read( int $post_id ): SourceScan {
		$post = $post_id > 0 ? get_post( $post_id ) : null;

		return $post instanceof WP_Post ? $this->read_post( $post ) : new SourceScan( SourceScan::NOT_FOUND );
	}

	/**
	 * Reads one source post.
	 *
	 * @param WP_Post $post The post.
	 */
	public function read_post( WP_Post $post ): SourceScan {
		if ( 'publish' !== $post->post_status ) {
			return new SourceScan( SourceScan::NOT_PUBLISHED );
		}

		if ( '' !== (string) $post->post_password ) {
			return new SourceScan( SourceScan::PASSWORD_PROTECTED );
		}

		if ( ! $this->support->supports_post_type( (string) $post->post_type ) ) {
			return new SourceScan( SourceScan::UNSUPPORTED_TYPE );
		}

		$url     = ObjectFacts::post_url( $post );
		$content = (string) $post->post_content;

		if ( null === $url ) {
			return new SourceScan( SourceScan::NO_ADDRESS );
		}

		if ( strlen( $content ) > Limits::SOURCE_BYTES ) {
			return new SourceScan( SourceScan::TOO_LARGE );
		}

		if ( ! HtmlExtractor::available() ) {
			return new SourceScan( SourceScan::NO_DOM );
		}

		$hash = self::hash( $url, $content );
		$id   = (int) $post->ID;

		if ( isset( $this->memory[ $id ] ) && $this->memory[ $id ][0] === $hash ) {
			return $this->memory[ $id ][1];
		}

		$base = Target::parse( $url );
		$home = Target::parse( (string) ( $this->home )() );

		if ( is_string( $base ) ) {
			$base = $home;
		}

		if ( is_string( $base ) ) {
			return new SourceScan( SourceScan::NO_ADDRESS );
		}

		$facts = HtmlExtractor::extract( strip_shortcodes( $content ), Limits::SOURCE_BYTES );
		$built = LinkCandidates::build( $facts->links, $base, is_string( $home ) ? '' : $home->host, $facts->truncated || ! $facts->parsed );
		$scan  = new SourceScan( SourceScan::OK, $hash, $built['candidates'], $built['links'], $built['skipped'], $built['duplicate'], $built['over_cap'], $built['refused'], $built['partial'] );

		// The oldest read goes. The key of the first entry is removed instead of calling array_shift(), which would renumber the integer keys, and those are post IDs.
		if ( count( $this->memory ) >= self::MEMORY ) {
			unset( $this->memory[ array_key_first( $this->memory ) ] );
		}

		$this->memory[ $id ] = array( $hash, $scan );

		return $scan;
	}

	/**
	 * The hash of a source: 20 hexadecimal characters of the SHA-256 of its address and its stored content.
	 *
	 * @param string $url     The address of the post.
	 * @param string $content The stored content.
	 */
	public static function hash( string $url, string $content ): string {
		return substr( hash( 'sha256', $url . "\0" . $content ), 0, 20 );
	}
}
