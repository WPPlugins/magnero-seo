<?php
/**
 * What the ads.txt file of a site is, as a fixed word.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AdsTxt;

/**
 * Says in one word whether the plugin answers for the address "/ads.txt" of the site, and why not when it does not. The words are what the screen, and anything else that reports the state, shows:
 *
 *  - "off": the switch is off; the address is whatever WordPress (or the server) makes of it;
 *  - "not_at_root": the address of the site has a folder in it (a site in a sub folder, or a site of a multisite network that lives in a path). An ads.txt file is read from the root of the domain, so a site that does
 *    not own the root has no ads.txt of its own and the plugin answers nothing for it;
 *  - "file_present": a file named ads.txt was found in the web root. The web server answers it before WordPress runs, so the plugin's file is never seen; it never reads, changes or removes that file;
 *  - "no_content": the switch is on but there is no line to serve (no AdSense publisher ID is saved and no line was added);
 *  - "serving": the plugin answers the address with the file.
 *
 * "serving" is what the plugin does when WordPress is asked; it is no proof that the address reaches WordPress (a server or a cache may answer first), and the screen says so beside a link that lets the person look.
 */
final class Status {

	/**
	 * The words of the state of the site.
	 */
	public const OFF         = 'off';
	public const NOT_AT_ROOT = 'not_at_root';
	public const FILE        = 'file_present';
	public const NO_CONTENT  = 'no_content';
	public const SERVING     = 'serving';

	/**
	 * What a look at the web root found.
	 */
	public const FILE_PRESENT = 'present';
	public const FILE_ABSENT  = 'absent';
	public const FILE_UNKNOWN = 'unknown';

	/**
	 * The state.
	 *
	 * @param bool   $enabled     Whether the switch is on.
	 * @param bool   $has_content Whether the file would hold a line.
	 * @param bool   $at_root     Whether the site owns the root of its domain.
	 * @param string $file        One of the FILE_* words.
	 */
	public static function of( bool $enabled, bool $has_content, bool $at_root, string $file ): string {
		if ( ! $enabled ) {
			return self::OFF;
		}

		if ( ! $at_root ) {
			return self::NOT_AT_ROOT;
		}

		if ( self::FILE_PRESENT === $file ) {
			return self::FILE;
		}

		return $has_content ? self::SERVING : self::NO_CONTENT;
	}

	/**
	 * Whether a home address is the root of its domain (no folder after the host).
	 *
	 * @param string $home The configured home address (home_url( '/' )).
	 */
	public static function at_root( string $home ): bool {
		if ( 1 !== preg_match( '~\A[A-Za-z][A-Za-z0-9+.-]*://[^/?\#]+(/[^?\#]*)?(?:\?[^\#]*)?(?:\#.*)?\z~D', trim( $home ), $parts ) ) {
			return false;
		}

		return ! isset( $parts[1] ) || '' === $parts[1] || '/' === $parts[1];
	}
}
