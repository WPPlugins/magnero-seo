<?php
/**
 * Strict lastmod values for sitemaps.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Sitemap;

/**
 * Turns explicit stored modification values into the one lastmod format a sitemap carries, or into null.
 *
 * Everything here is a pure function of its arguments. There is no clock: nothing reads the current time, the build
 * time of a map or the PHP default timezone, and only gmdate() with an explicit timestamp is used, so the result is the
 * same whatever timezone the process runs in. A value that cannot be read strictly is not repaired and not replaced by
 * another date: it gives null, and the caller leaves lastmod out. A future date cannot be judged without a clock, so
 * it passes; the source adapter that provides the value is responsible for it meaning a real content change.
 *
 * Old dates are real dates: 1965-04-03 02:01:00 and the Unix epoch string 1970-01-01 00:00:00 are valid. Only the zero
 * date of a database column (year 0000) and an invalid calendar date or time are not. A numeric timestamp of 0 or less is
 * different: for the number Magnero SEO stores it means "no value", an explicit contract that is not applied to date strings.
 *
 * The format is ISO 8601 / W3C datetime in UTC with a fixed "+00:00" suffix, for example 2026-10-10T13:45:18+00:00.
 * Terms and users have no modification date of their own and get none invented: the caller passes nothing and gets
 * null. This class never reads a setting and never changes a value it was given beyond rewriting it into that format.
 */
final class Lastmod {

	/**
	 * The latest Unix timestamp that still has a four digit year (9999-12-31T23:59:59Z).
	 */
	public const MAX_TIMESTAMP = 253402300799;

	/**
	 * Reads one stored value strictly.
	 *
	 * Accepted: an int Unix timestamp in seconds, 1 or more (0 and negative numbers mean no value); a string
	 * "Y-m-d H:i:s" (the GMT value WordPress stores in post_modified_gmt); a string "Y-m-dTH:i:s+00:00" or
	 * "Y-m-dTH:i:sZ". Anything else is rejected: an invalid calendar date or time (year 0000, month 13, February 30, hour
	 * 24, second 60), every other offset, a fraction, any other type.
	 *
	 * @param mixed $value The stored value, any type.
	 * @return string|null The canonical value, null when the value is absent or not strictly valid.
	 */
	public static function parse( mixed $value ): ?string {
		if ( is_int( $value ) ) {
			return self::from_timestamp( $value );
		}

		if ( ! is_string( $value ) ) {
			return null;
		}

		$parts = array();

		if ( 1 === preg_match( '/\A(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})\z/', $value, $parts ) ) {
			return self::from_parts( $parts );
		}

		if ( 1 === preg_match( '/\A(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\+00:00|Z)\z/', $value, $parts ) ) {
			return self::from_parts( $parts );
		}

		return null;
	}

	/**
	 * Whether the value is a canonical lastmod: exactly what parse() returns for a valid value.
	 *
	 * @param string $value Candidate lastmod.
	 */
	public static function is_valid( string $value ): bool {
		return self::parse( $value ) === $value;
	}

	/**
	 * The Unix timestamp of a stored value that parse() accepts, null for every other value and for an instant before the
	 * first second of 1970 (a timestamp of 0 or less means "no value").
	 *
	 * @param mixed $value The stored value, any type.
	 * @return int|null Seconds since the Unix epoch, 1 or more; null when the value is not strictly valid.
	 */
	public static function timestamp( mixed $value ): ?int {
		$canonical = self::parse( $value );

		if ( null === $canonical ) {
			return null;
		}

		$seconds = gmmktime( (int) substr( $canonical, 11, 2 ), (int) substr( $canonical, 14, 2 ), (int) substr( $canonical, 17, 2 ), (int) substr( $canonical, 5, 2 ), (int) substr( $canonical, 8, 2 ), (int) substr( $canonical, 0, 4 ) );

		return false === $seconds || $seconds < 1 ? null : $seconds;
	}

	/**
	 * The lastmod of a post that may have a tracked modification stamp: a stamp that is known (a canonical lastmod) always
	 * wins, even when the modification time WordPress keeps is later (WordPress moves that one for a save that changed
	 * nothing, so a later value there is no evidence of a change); without a known stamp the post's own modification time
	 * is the honest fallback, and when that cannot be read strictly the result is null: no date is invented.
	 *
	 * @param string|null $stamp             The canonical lastmod of the tracked stamp, null when there is none that can be trusted.
	 * @param mixed       $post_modified_gmt The post's modification time, GMT; any type.
	 * @return string|null The canonical lastmod, null when there is no trustworthy date.
	 */
	public static function resolve( ?string $stamp, mixed $post_modified_gmt ): ?string {
		if ( null !== $stamp && self::is_valid( $stamp ) ) {
			return $stamp;
		}

		return self::parse( $post_modified_gmt );
	}

	/**
	 * The later of two stored values: the post's own modification time and a second stamp. A pure helper that the post source
	 * does NOT use: a later modification time of the post is not evidence of a meaningful change, so the source reads a
	 * tracked stamp with resolve(), where the known stamp wins. A value that cannot be read strictly is ignored; when neither
	 * can be read the result is null.
	 *
	 * @param mixed $post_modified_gmt The post's modification time, GMT; any type.
	 * @param mixed $magnero_seo_modified  The Magnero SEO modification stamp; any type.
	 * @return string|null The later canonical value, null when neither value is valid.
	 */
	public static function choose( mixed $post_modified_gmt, mixed $magnero_seo_modified ): ?string {
		$first  = self::parse( $post_modified_gmt );
		$second = self::parse( $magnero_seo_modified );

		if ( null === $first ) {
			return $second;
		}

		if ( null === $second ) {
			return $first;
		}

		return strcmp( $first, $second ) >= 0 ? $first : $second;
	}

	/**
	 * The canonical value of a Unix timestamp, or null outside 1 to 253402300799 (0 and negative numbers mean no value).
	 *
	 * @param int $timestamp Seconds since the Unix epoch.
	 */
	private static function from_timestamp( int $timestamp ): ?string {
		if ( $timestamp < 1 || $timestamp > self::MAX_TIMESTAMP ) {
			return null;
		}

		return gmdate( 'Y-m-d\TH:i:s', $timestamp ) . '+00:00';
	}

	/**
	 * Checks the calendar and the clock of the six matched digit groups and writes them in the canonical format.
	 *
	 * @param string[] $parts Result of preg_match(): the whole match, then year, month, day, hour, minute, second.
	 */
	private static function from_parts( array $parts ): ?string {
		$year   = (int) $parts[1];
		$month  = (int) $parts[2];
		$day    = (int) $parts[3];
		$hour   = (int) $parts[4];
		$minute = (int) $parts[5];
		$second = (int) $parts[6];

		if ( ! checkdate( $month, $day, $year ) || $hour > 23 || $minute > 59 || $second > 59 ) {
			return null;
		}

		return sprintf( '%04d-%02d-%02dT%02d:%02d:%02d+00:00', $year, $month, $day, $hour, $minute, $second );
	}
}
