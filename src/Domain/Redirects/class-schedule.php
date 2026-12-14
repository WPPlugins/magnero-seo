<?php
/**
 * The UTC time window in which a redirect rule is in force.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Redirects;

use InvalidArgumentException;

/**
 * The optional start and end of a rule, as UTC date and time texts, and whether a given moment is inside them. It is a pure,
 * immutable value: it reads no clock, no time zone setting, no WordPress function and no database, and it takes the current
 * moment as an argument, so the same call always gives the same answer.
 *
 * A bound is null (no bound) or an exact "Y-m-d H:i:s" text of 19 characters that is a real UTC date and time: a four digit year
 * from 1000 to 9999 (the range of a DATETIME column), a month 01 to 12, a day that exists in that month of that year (leap
 * years included), an hour 00 to 23, a minute and a second 00 to 59, written with every zero in place and a single space and
 * colons as shown. Anything else is refused and never repaired, normalized, trimmed or cut: another type, a text with a
 * time zone, a "T", a fraction, a missing zero, a padding space, a day that does not exist, a text that is longer or shorter.
 * When both bounds are there the start has to be earlier than the end (not equal).
 *
 * In force means: not before the start (the start is in force: start <= now) and before the end (the end is not in force:
 * end > now); a null bound is open. The texts are zero-padded and fixed in width, so comparing them as bytes is comparing the
 * moments.
 */
final class Schedule {

	/**
	 * Builds a schedule; use create() or unbounded().
	 *
	 * @param string|null $starts_at The start, or null.
	 * @param string|null $ends_at   The end, or null.
	 */
	private function __construct( public readonly ?string $starts_at, public readonly ?string $ends_at ) {
	}

	/**
	 * A schedule that is always in force.
	 */
	public static function unbounded(): self {
		return new self( null, null );
	}

	/**
	 * Validates the bounds and builds the schedule.
	 *
	 * @param mixed $starts_at The first moment the rule is in force: null, or "Y-m-d H:i:s" in UTC.
	 * @param mixed $ends_at   The first moment the rule is no longer in force: null, or "Y-m-d H:i:s" in UTC.
	 * @throws InvalidArgumentException When a bound is not null or an exact valid text, or the start is not before the end; the message is fixed and never carries the value.
	 */
	public static function create( mixed $starts_at = null, mixed $ends_at = null ): self {
		foreach ( array( $starts_at, $ends_at ) as $bound ) {
			if ( null !== $bound && ! self::is_timestamp( $bound ) ) {
				throw new InvalidArgumentException( 'A schedule bound is null or an exact UTC date and time written as Y-m-d H:i:s.' );
			}
		}

		if ( is_string( $starts_at ) && is_string( $ends_at ) && strcmp( $starts_at, $ends_at ) >= 0 ) {
			throw new InvalidArgumentException( 'The start of a schedule is earlier than its end.' );
		}

		return new self( is_string( $starts_at ) ? $starts_at : null, is_string( $ends_at ) ? $ends_at : null );
	}

	/**
	 * Whether a value is an exact, valid "Y-m-d H:i:s" UTC date and time (see the class comment).
	 *
	 * @param mixed $value Anything.
	 */
	public static function is_timestamp( mixed $value ): bool {
		if ( ! is_string( $value ) || 19 !== strlen( $value ) ) {
			return false;
		}

		// The fixed marks between the parts, then digits and nothing else in every part; strspn() reads bytes, so no multibyte digit and no locale matter.
		foreach ( array(
			4  => '-',
			7  => '-',
			10 => ' ',
			13 => ':',
			16 => ':',
		) as $position => $mark ) {
			if ( $mark !== $value[ $position ] ) {
				return false;
			}
		}

		foreach ( array( array( 0, 4 ), array( 5, 2 ), array( 8, 2 ), array( 11, 2 ), array( 14, 2 ), array( 17, 2 ) ) as $part ) {
			if ( strspn( $value, '0123456789', $part[0], $part[1] ) !== $part[1] ) {
				return false;
			}
		}

		$year   = (int) substr( $value, 0, 4 );
		$month  = (int) substr( $value, 5, 2 );
		$day    = (int) substr( $value, 8, 2 );
		$hour   = (int) substr( $value, 11, 2 );
		$minute = (int) substr( $value, 14, 2 );
		$second = (int) substr( $value, 17, 2 );

		return $year >= 1000 && $month >= 1 && $month <= 12 && $day >= 1 && $day <= self::days_in( $year, $month ) && $hour <= 23 && $minute <= 59 && $second <= 59;
	}

	/**
	 * Whether the rule is in force at a moment.
	 *
	 * @param mixed $now The moment: an exact "Y-m-d H:i:s" UTC text.
	 * @throws InvalidArgumentException When the moment is not an exact valid text; nothing is read from a clock instead.
	 */
	public function is_active( mixed $now ): bool {
		if ( ! is_string( $now ) || ! self::is_timestamp( $now ) ) {
			throw new InvalidArgumentException( 'The current time is an exact UTC date and time written as Y-m-d H:i:s.' );
		}

		return ( null === $this->starts_at || strcmp( $this->starts_at, $now ) <= 0 ) && ( null === $this->ends_at || strcmp( $this->ends_at, $now ) > 0 );
	}

	/**
	 * The number of days of a month of a year in the Gregorian calendar.
	 *
	 * @param int $year  The year.
	 * @param int $month The month, 1 to 12.
	 */
	private static function days_in( int $year, int $month ): int {
		if ( 2 === $month ) {
			return ( 0 === $year % 4 && ( 0 !== $year % 100 || 0 === $year % 400 ) ) ? 29 : 28;
		}

		return in_array( $month, array( 4, 6, 9, 11 ), true ) ? 30 : 31;
	}
}
