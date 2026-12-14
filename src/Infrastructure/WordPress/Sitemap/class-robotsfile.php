<?php
/**
 * Whether a physical robots.txt file sits next to WordPress.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Sitemap;

/**
 * Looks for a robots.txt file in the two folders where a web server may serve it from for a WordPress install: the folder of
 * WordPress itself (ABSPATH, where a normal install has its root) and the folder above it (where a Bedrock style install, whose
 * WordPress lives in a sub folder, has its web root). A file there is served by the web server as it is, before WordPress runs, so
 * the robots.txt that WordPress generates, and the sitemap line Magnero SEO adds to it, is never shown.
 *
 * It only asks whether a regular file exists. It reads no content, shows no path and never writes, creates or changes a file; a
 * folder it is not allowed to look in gives no answer (null) instead of "no file". It does not know the real document root of a
 * server that serves the site from somewhere else, and it is no substitute for opening /robots.txt in a browser: the screen that
 * shows its answer says so. Nothing is cached, so every call sees the files as they are now.
 */
final class RobotsFile {

	/**
	 * Whether a robots.txt file exists in the folder of WordPress or the one above it.
	 *
	 * @return bool|null True when one exists, false when neither does, null when the folders could not be looked at.
	 */
	public static function exists(): ?bool {
		if ( ! defined( 'ABSPATH' ) ) {
			return null;
		}

		$root       = rtrim( ABSPATH, '/\\' );
		$candidates = array( $root . '/robots.txt', dirname( $root ) . '/robots.txt' );
		$known      = false;

		foreach ( $candidates as $path ) {
			// A path that open_basedir does not allow is a warning-free false here, which says nothing about the file; the answer
			// is only "no file" when the folder itself could be looked at.
			if ( is_file( $path ) ) {
				return true;
			}

			$known = is_dir( dirname( $path ) ) || $known;
		}

		return $known ? false : null;
	}
}
