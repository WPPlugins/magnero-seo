<?php
/**
 * Whether a physical ads.txt file sits in the web root of the site.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\AdsTxt;

use Closure;
use MagneroSEO\Domain\AdsTxt\Status;

/**
 * Looks for a file named ads.txt in the folders where a web server may serve it from for a WordPress install: the folder of WordPress itself (ABSPATH, where a normal install has its root), the folder above it (where a
 * Bedrock style install, whose WordPress lives in a sub folder, has its web root) and the document root the server reports for this request. A file there is served by the web server as it is, before WordPress runs, so the
 * file of this product is then never seen at that address. It only asks whether a regular file exists: it reads no content, shows no path and never writes, creates, changes or deletes a file. A document root that is
 * none of the three places (a server that serves the site from somewhere else without saying so) is not looked at, so its answer is PRESENT (a file was found), ABSENT (a folder could be looked at and no file was
 * found: still no proof that the address is served by WordPress) or UNKNOWN (no folder could be looked at). Nothing is cached, so every call sees the files as they are now.
 */
final class File {

	/**
	 * Creates the look.
	 *
	 * @param Closure|null $roots Returns the folders to look in (a list of paths, no trailing slash needed); null for the real ones (a test gives its own).
	 *
	 * @phpstan-param (Closure(): list<string>)|null $roots
	 */
	public function __construct( private readonly ?Closure $roots = null ) {
	}

	/**
	 * Whether a physical ads.txt file was found.
	 *
	 * @return string One of the FILE_* words of Status.
	 */
	public function state(): string {
		$known = false;

		foreach ( null === $this->roots ? self::real_roots() : ( $this->roots )() as $folder ) {
			$folder = rtrim( $folder, '/\\' );

			if ( '' === $folder ) {
				continue;
			}

			if ( self::probe( static fn (): bool => is_file( $folder . '/ads.txt' ) ) ) {
				return Status::FILE_PRESENT;
			}

			$known = self::probe( static fn (): bool => is_dir( $folder ) ) || $known;
		}

		return $known ? Status::FILE_ABSENT : Status::FILE_UNKNOWN;
	}

	/**
	 * Runs one filesystem probe while swallowing only open_basedir E_WARNINGs so output headers are never broken on shared hosts.
	 *
	 * @param Closure $check The probe closure.
	 *
	 * @phpstan-param Closure(): bool $check
	 */
	private static function probe( Closure $check ): bool {
		/**
		 * Previous error handler, forwarded for any non-open_basedir error.
		 *
		 * @var (callable(int, string, string, int): (bool|null))|null $previous
		 */
		$previous = null;
		$handler  = static function ( int $errno, string $errstr, string $errfile, int $errline ) use ( &$previous ): bool {
			if ( E_WARNING === $errno && str_contains( $errstr, 'open_basedir' ) ) {
				return true;
			}

			return null !== $previous && false !== $previous( $errno, $errstr, $errfile, $errline );
		};

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Swallows only open_basedir E_WARNING during a single filesystem probe and restores the previous handler in finally.
		$previous = set_error_handler( $handler );

		try {
			return $check();
		} finally {
			restore_error_handler();
		}
	}

	/**
	 * The folders of a real request: the folder of WordPress, the one above it (when DOCUMENT_ROOT does not already point directly at ABSPATH) and the document root the server reports (a plain absolute path only).
	 *
	 * @return list<string>
	 */
	private static function real_roots(): array {
		$roots = array();

		$document_root = isset( $_SERVER['DOCUMENT_ROOT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) ) : '';
		$doc_root      = is_string( $document_root ) && '' !== $document_root && ! str_contains( $document_root, "\0" ) && ( str_starts_with( $document_root, '/' ) || 1 === preg_match( '#\A[A-Za-z]:[\\\\/]#', $document_root ) )
			? rtrim( $document_root, '/\\' )
			: '';

		if ( defined( 'ABSPATH' ) ) {
			$root    = rtrim( ABSPATH, '/\\' );
			$roots[] = $root;

			if ( '' === $doc_root || $doc_root !== $root ) {
				$roots[] = dirname( $root );
			}
		}

		if ( '' !== $doc_root && ! in_array( $doc_root, $roots, true ) ) {
			$roots[] = $doc_root;
		}

		return $roots;
	}
}
