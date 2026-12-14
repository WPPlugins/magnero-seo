<?php
/**
 * The bounds every report request keeps.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analytics;

use DateTimeImmutable;
use DateTimeZone;

/**
 * The shared limits of a report request, so that no screen, route or tool can ask for an unbounded one: a date range of real calendar days that is
 * at most 92 days long, ends today or earlier and starts within the last 16 months (what Search Console keeps); at most two dimensions; one
 * filter; at most 100 rows a page and ten pages. The checks only read; every function answers the cleaned value or null and never repairs one.
 */
final class Bounds {

	/**
	 * Longest date range, in days.
	 */
	public const MAX_DAYS = 92;

	/**
	 * Furthest back a range may start, in days (16 months).
	 */
	public const MAX_AGE_DAYS = 480;

	/**
	 * Most dimensions of a request.
	 */
	public const MAX_DIMENSIONS = 2;

	/**
	 * Most rows of a page.
	 */
	public const MAX_ROWS = 100;

	/**
	 * Most pages of a request.
	 */
	public const MAX_PAGES = 10;

	/**
	 * Longest filter text.
	 */
	public const MAX_FILTER = 200;

	/**
	 * Today in UTC, at midnight.
	 *
	 * @param int $now The time.
	 */
	public static function today( int $now ): DateTimeImmutable {
		return ( new DateTimeImmutable( '@' . $now ) )->setTimezone( new DateTimeZone( 'UTC' ) )->setTime( 0, 0 );
	}

	/**
	 * A date range inside the bounds.
	 *
	 * @param mixed             $start The first day, "YYYY-MM-DD".
	 * @param mixed             $end   The last day, "YYYY-MM-DD".
	 * @param DateTimeImmutable $today Today, at midnight UTC.
	 * @return array{start: string, end: string}|null
	 */
	public static function dates( mixed $start, mixed $end, DateTimeImmutable $today ): ?array {
		$first = self::day( $start );
		$last  = self::day( $end );

		if ( null === $first || null === $last || $first > $last || $last > $today ) {
			return null;
		}

		$days = (int) $first->diff( $last )->format( '%a' ) + 1;
		$age  = (int) $first->diff( $today )->format( '%a' );

		if ( $days > self::MAX_DAYS || $age > self::MAX_AGE_DAYS ) {
			return null;
		}

		return array(
			'start' => $first->format( 'Y-m-d' ),
			'end'   => $last->format( 'Y-m-d' ),
		);
	}

	/**
	 * The range of the last days that ended a few days ago.
	 *
	 * @param int               $days  How many days (at most MAX_DAYS).
	 * @param int               $lag   How many days back the range ends.
	 * @param DateTimeImmutable $today Today, at midnight UTC.
	 * @return array{start: string, end: string}
	 */
	public static function last_days( int $days, int $lag, DateTimeImmutable $today ): array {
		$days = max( 1, min( self::MAX_DAYS, $days ) );
		$end  = $today->modify( '-' . max( 0, $lag ) . ' days' );

		return array(
			'start' => $end->modify( '-' . ( $days - 1 ) . ' days' )->format( 'Y-m-d' ),
			'end'   => $end->format( 'Y-m-d' ),
		);
	}

	/**
	 * A whole number from $min to $max, read from a number or from plain digits; null otherwise.
	 *
	 * @param mixed $value   The value.
	 * @param int   $min     The smallest.
	 * @param int   $max     The largest.
	 * @param int   $fallback What a missing value (null or an empty text) means.
	 */
	public static function number( mixed $value, int $min, int $max, int $fallback ): ?int {
		if ( null === $value || '' === $value ) {
			$value = $fallback;
		}

		if ( is_string( $value ) && 1 === preg_match( '/^(?:0|[1-9][0-9]{0,8})$/D', $value ) ) {
			$value = (int) $value;
		}

		return is_int( $value ) && $value >= $min && $value <= $max ? $value : null;
	}

	/**
	 * A list of distinct names from a fixed list, in the order given.
	 *
	 * @param mixed    $value   The names, an array or one text of names separated by commas.
	 * @param string[] $allowed The names that exist.
	 * @param int      $min     The fewest.
	 * @param int      $max     The most.
	 * @param string[] $fallback What a missing value (null or empty) means.
	 * @return list<string>|null
	 */
	public static function names( mixed $value, array $allowed, int $min, int $max, array $fallback ): ?array {
		if ( is_string( $value ) ) {
			$value = '' === trim( $value ) ? null : array_map( 'trim', explode( ',', $value ) );
		}

		$list = null === $value ? $fallback : $value;

		if ( ! is_array( $list ) ) {
			return null;
		}

		$clean = array();

		foreach ( $list as $name ) {
			if ( ! is_string( $name ) || ! in_array( $name, $allowed, true ) || in_array( $name, $clean, true ) ) {
				return null;
			}

			$clean[] = $name;
		}

		return count( $clean ) >= $min && count( $clean ) <= $max ? $clean : null;
	}

	/**
	 * A filter text: valid UTF-8, 1 to MAX_FILTER characters, no control or format character, no leading or trailing space.
	 *
	 * @param mixed $value The text.
	 */
	public static function text( mixed $value ): ?string {
		if ( ! is_string( $value ) || ! mb_check_encoding( $value, 'UTF-8' ) || trim( $value ) !== $value ) {
			return null;
		}

		$length = mb_strlen( $value, 'UTF-8' );

		return $length >= 1 && $length <= self::MAX_FILTER && 1 !== preg_match( '/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', $value ) ? $value : null;
	}

	/**
	 * One day as a date at midnight UTC; null when it is not a real calendar day written "YYYY-MM-DD".
	 *
	 * @param mixed $value The text.
	 */
	private static function day( mixed $value ): ?DateTimeImmutable {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $value ) ) {
			return null;
		}

		$day = DateTimeImmutable::createFromFormat( '!Y-m-d', $value, new DateTimeZone( 'UTC' ) );

		return false !== $day && $day->format( 'Y-m-d' ) === $value ? $day : null;
	}
}
