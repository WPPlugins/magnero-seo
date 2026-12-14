<?php
/**
 * The fixed words of a diagnostics observation.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Diagnostics;

/**
 * Every observation of the diagnostics (a served robots.txt, a sitemap file, a page of the live audit) ends in one STATUS and, for everything but a pass, one fixed CODE.
 * Both are plain words (lower case letters, digits and underscores), so that a screen, a tool and a stored row never carry a header, a body or a message of a server.
 *
 * The statuses keep apart what must never be mixed:
 *
 *  - PASS: something was really observed and it agrees with what the product expects. It is never given for work that did not happen.
 *  - ATTENTION: something was really observed and it differs from what the product expects (or is broken). The code says what.
 *  - INCONCLUSIVE: something was observed, but not completely or not reliably enough to decide (a body cut at its cap, a timeout, a server error, a page that is not HTML,
 *    structured data over its budget, a sitemap that was only scanned in part). Never reported as a pass and never as an absence of something.
 *  - UNAVAILABLE: the check cannot be made at all here (the HTTP opt-in is off, this server cannot make a pinned request, the page is not HTTPS, the sitemap is not served by
 *    this product). Nothing was asked of any server.
 *  - NOT_RUN: the check exists but has not been run, or was not reached by the run.
 *
 * "A canonical tag" is a signal the product compares with its own decision; none of these words says what a search engine selected, indexed or will rank.
 */
final class Status {

	public const PASS         = 'pass';
	public const ATTENTION    = 'attention';
	public const INCONCLUSIVE = 'inconclusive';
	public const UNAVAILABLE  = 'unavailable';
	public const NOT_RUN      = 'not_run';

	/**
	 * The statuses in the order a screen lists them.
	 */
	public const ALL = array( self::ATTENTION, self::INCONCLUSIVE, self::UNAVAILABLE, self::NOT_RUN, self::PASS );

	/**
	 * The most characters of a detail that is kept next to a code.
	 */
	public const DETAIL_CHARS = 200;

	/**
	 * Whether a value is a status.
	 *
	 * @param mixed $value The value.
	 */
	public static function is_status( mixed $value ): bool {
		return is_string( $value ) && in_array( $value, self::ALL, true );
	}

	/**
	 * Whether a value is a fixed word: lower case letters, digits and underscores, one to forty characters.
	 *
	 * @param mixed $value The value.
	 */
	public static function is_word( mixed $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/\A[a-z0-9_]{1,40}\z/D', $value );
	}

	/**
	 * A text that came from a page or a server, cleaned so that it may be kept and shown: valid UTF-8, no control character, no markup bracket, white space squeezed to single
	 * spaces, cut to DETAIL_CHARS characters. An empty text when nothing usable is left. It is data to look at and never an instruction.
	 *
	 * @param string $text   The text.
	 * @param int    $chars  The most characters to keep.
	 */
	public static function clean( string $text, int $chars = self::DETAIL_CHARS ): string {
		if ( ! mb_check_encoding( $text, 'UTF-8' ) ) {
			return '';
		}

		$text = preg_replace( '/[\x00-\x1F\x7F<>]+/u', ' ', $text );
		$text = is_string( $text ) ? preg_replace( '/\s+/u', ' ', $text ) : null;

		if ( ! is_string( $text ) ) {
			return '';
		}

		return mb_substr( trim( $text ), 0, max( 0, $chars ), 'UTF-8' );
	}
}
