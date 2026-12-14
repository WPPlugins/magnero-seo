<?php
/**
 * Whether a physical llms.txt file sits next to WordPress.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\AIVisibility;

use Closure;
use MagneroSEO\Domain\AIVisibility\LlmsState;

/**
 * Looks for a file named llms.txt in the two folders where a web server may serve it from for a WordPress install: the folder of WordPress itself (ABSPATH, where a normal install has its root) and the folder above it
 * (where a Bedrock style install, whose WordPress lives in a sub folder, has its web root). A file there is served by the web server as it is, before WordPress runs, so the guide of this product is then never seen at that
 * address. It only asks whether a regular file exists: it reads no content, shows no path and never writes, creates, changes or deletes a file. It does not know the real document root of a server that serves the site from
 * somewhere else (ABSPATH and the folder above it are not proof of the web root, and a document root that is neither is not looked at), so its answer is PRESENT (a file was found), ABSENT (a folder could be looked at and no
 * file was found: still no proof that the address is served by WordPress) or UNKNOWN (no folder could be looked at): a successful virtual guide is never claimed on ABSENT or UNKNOWN, only that no file was found.
 * Nothing is cached, so every call sees the files as they are now.
 */
final class LlmsFile {

	/**
	 * Whether a physical llms.txt file was found.
	 *
	 * @return string One of the FILE_* words of LlmsState.
	 */
	public static function state(): string {
		if ( ! defined( 'ABSPATH' ) ) {
			return LlmsState::FILE_UNKNOWN;
		}

		$root       = rtrim( ABSPATH, '/\\' );
		$candidates = array( $root . '/llms.txt' );

		$document_root = isset( $_SERVER['DOCUMENT_ROOT'] ) && is_string( $_SERVER['DOCUMENT_ROOT'] ) ? rtrim( sanitize_text_field( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) ), '/\\' ) : '';

		if ( '' === $document_root || $document_root !== $root ) {
			$candidates[] = dirname( $root ) . '/llms.txt';
		}

		$known = false;

		foreach ( $candidates as $path ) {
			if ( self::probe( static fn (): bool => is_file( $path ) ) ) {
				return LlmsState::FILE_PRESENT;
			}

			$known = self::probe( static fn (): bool => is_dir( dirname( $path ) ) ) || $known;
		}

		return $known ? LlmsState::FILE_ABSENT : LlmsState::FILE_UNKNOWN;
	}

	/**
	 * Runs one filesystem probe while swallowing only open_basedir E_WARNINGs.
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
}
