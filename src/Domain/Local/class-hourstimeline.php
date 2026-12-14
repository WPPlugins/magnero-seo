<?php
/**
 * The time arithmetic of opening hours: intervals that close after midnight and the overlaps they cause.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Local;

use DateTimeImmutable;
use DateTimeZone;

/**
 * The rules of time of Hours, kept apart so that they can be read, and judged, on their own. Pure: no clock (a date is only a calendar date, written
 * Y-m-d, and its weekday is calendar arithmetic in UTC) and no time zone.
 *
 * The one convention: an interval BELONGS TO THE DAY IT OPENS. Written "18:00-03:00" (a closing time earlier than the opening time) it opens that day at
 * 18:00 and closes the NEXT day at 03:00; its "tail" is the 03:00 that runs into the following day. A closing time equal to the opening time says nothing
 * (it could be no time at all or a whole day) and is not an interval; "24h" is the whole day, written 00:00-23:59. Everything that is stated about a day
 * is about the intervals that OPEN on it:
 *  - "closed" means nothing opens that day. It does not cancel the tail of the night before: a bar that is open on Friday 18:00-03:00 and "closed" on Saturday
 *    is still open on Saturday until 03:00. This is the same for a dated exception that is "closed";
 *  - a day that is not stated says nothing, and so conflicts with nothing;
 *  - what is refused is hours that overlap in time: two intervals of one day that overlap, and the tail of one day running past the first opening of the next
 *    day (a week is a circle: Sunday is followed by Monday), where the next day is the week's hours or, for a dated exception and its neighbours, what the exception says.
 * Intervals that only touch (one closes when the next opens) do not overlap.
 */
final class HoursTimeline {

	/**
	 * Minutes in a day.
	 */
	public const DAY = 1440;

	/**
	 * The minutes since midnight of a time written HH:MM on a 24-hour clock.
	 *
	 * @param string $time A time such as 09:30 that Hours already accepted.
	 */
	public static function minutes( string $time ): int {
		return ( (int) substr( $time, 0, 2 ) * 60 ) + (int) substr( $time, 3, 2 );
	}

	/**
	 * Whether an interval closes on the day after the one it opens: its closing time is earlier than its opening time.
	 *
	 * @param array{0: string, 1: string} $interval The opening and the closing time.
	 */
	public static function is_overnight( array $interval ): bool {
		return self::minutes( $interval[1] ) < self::minutes( $interval[0] );
	}

	/**
	 * The minute at which an interval ends, counted from midnight of the day it opens: a closing time of the next day is more than a day.
	 *
	 * @param array{0: string, 1: string} $interval The opening and the closing time.
	 */
	public static function end( array $interval ): int {
		return self::minutes( $interval[1] ) + ( self::is_overnight( $interval ) ? self::DAY : 0 );
	}

	/**
	 * How many minutes of a day run into the following day: the latest end of its intervals beyond midnight, 0 for none (a closing at exactly midnight runs into nothing).
	 *
	 * @param array<int, array{0: string, 1: string}> $intervals The intervals of one day.
	 */
	public static function tail( array $intervals ): int {
		$tail = 0;

		foreach ( $intervals as $interval ) {
			$tail = max( $tail, self::end( $interval ) - self::DAY );
		}

		return $tail;
	}

	/**
	 * The first opening of a day, in minutes since midnight, or null when no interval opens on it (closed, or not stated).
	 *
	 * @param array<int, array{0: string, 1: string}> $intervals The intervals of one day.
	 */
	public static function first_open( array $intervals ): ?int {
		$first = null;

		foreach ( $intervals as $interval ) {
			$open  = self::minutes( $interval[0] );
			$first = null === $first ? $open : min( $first, $open );
		}

		return $first;
	}

	/**
	 * Whether any interval of one day overlaps another of the same day. An interval that closes after midnight ends after every later opening of the day.
	 *
	 * @param array<int, array{0: string, 1: string}> $intervals The intervals of one day.
	 */
	public static function overlap_within_day( array $intervals ): bool {
		usort( $intervals, static fn ( array $left, array $right ): int => strcmp( $left[0], $right[0] ) );

		$previous_end = 0;

		foreach ( $intervals as $interval ) {
			if ( self::minutes( $interval[0] ) < $previous_end ) {
				return true;
			}

			$previous_end = self::end( $interval );
		}

		return false;
	}

	/**
	 * Whether the tail of one day runs past the first opening of the day that follows it.
	 *
	 * @param array<int, array{0: string, 1: string}> $day  The intervals of the day.
	 * @param array<int, array{0: string, 1: string}> $next The intervals of the following day, empty when it is closed or not stated.
	 */
	public static function runs_into( array $day, array $next ): bool {
		$first = self::first_open( $next );

		return null !== $first && self::tail( $day ) > $first;
	}

	/**
	 * The days of the regular week whose tail runs past the first opening of the following day (Sunday is followed by Monday).
	 *
	 * @param array<string, array<int, array{0: string, 1: string}>> $week The stated days of the week by day name; a day that is not stated is not a key.
	 * @return array<int, array{0: string, 1: string}> Pairs of day names, the day with the tail first.
	 */
	public static function week_conflicts( array $week ): array {
		$conflicts = array();

		foreach ( Hours::DAYS as $index => $day ) {
			$next = Hours::DAYS[ ( $index + 1 ) % 7 ];

			if ( isset( $week[ $day ], $week[ $next ] ) && self::runs_into( $week[ $day ], $week[ $next ] ) ) {
				$conflicts[] = array( $day, $next );
			}
		}

		return $conflicts;
	}

	/**
	 * The pairs of neighbouring dates, at least one of which is a dated exception, whose hours overlap: the tail of the first date runs past the first opening of the
	 * second. A date without an exception has the regular hours of its weekday (nothing when the weekday is not stated).
	 *
	 * @param array<string, array<int, array{0: string, 1: string}>>                                            $week       The stated days of the week by day name.
	 * @param array<int, array{date: string, intervals: array<int, array{0: string, 1: string}>, note: string}> $exceptions The exceptions, whose dates are real dates written Y-m-d.
	 * @return array<int, array{0: string, 1: string}> Pairs of dates, in date order, the date with the tail first.
	 */
	public static function exception_conflicts( array $week, array $exceptions ): array {
		$by_date = array();

		foreach ( $exceptions as $exception ) {
			$by_date[ $exception['date'] ] = $exception['intervals'];
		}

		$pairs = array();

		foreach ( array_keys( $by_date ) as $date ) {
			$before = self::shift( $date, -1 );
			$after  = self::shift( $date, 1 );

			if ( null !== $before ) {
				$pairs[ $before . '|' . $date ] = array( $before, $date );
			}

			if ( null !== $after ) {
				$pairs[ $date . '|' . $after ] = array( $date, $after );
			}
		}

		ksort( $pairs );

		$conflicts = array();

		foreach ( $pairs as $pair ) {
			if ( self::runs_into( self::effective( $pair[0], $week, $by_date ), self::effective( $pair[1], $week, $by_date ) ) ) {
				$conflicts[] = $pair;
			}
		}

		return $conflicts;
	}

	/**
	 * The intervals that open on a date: the exception of the date when there is one, else the regular hours of its weekday, else none.
	 *
	 * @param string                                                 $date    A date written Y-m-d.
	 * @param array<string, array<int, array{0: string, 1: string}>> $week    The stated days of the week by day name.
	 * @param array<string, array<int, array{0: string, 1: string}>> $by_date The intervals of the exceptions by date.
	 * @return array<int, array{0: string, 1: string}>
	 */
	private static function effective( string $date, array $week, array $by_date ): array {
		if ( isset( $by_date[ $date ] ) ) {
			return $by_date[ $date ];
		}

		$day = self::weekday( $date );

		return null === $day ? array() : ( $week[ $day ] ?? array() );
	}

	/**
	 * The day name of a calendar date, or null when the text is not a date written Y-m-d.
	 *
	 * @param string $date A date written Y-m-d.
	 */
	private static function weekday( string $date ): ?string {
		$moment = DateTimeImmutable::createFromFormat( '!Y-m-d', $date, new DateTimeZone( 'UTC' ) );

		return false === $moment ? null : Hours::DAYS[ (int) $moment->format( 'N' ) - 1 ];
	}

	/**
	 * The calendar date some days before or after a date, or null when the text is not a date written Y-m-d.
	 *
	 * @param string $date A date written Y-m-d.
	 * @param int    $days Days to add, negative for days before.
	 */
	private static function shift( string $date, int $days ): ?string {
		$moment = DateTimeImmutable::createFromFormat( '!Y-m-d', $date, new DateTimeZone( 'UTC' ) );

		return false === $moment ? null : $moment->modify( sprintf( '%+d day', $days ) )->format( 'Y-m-d' );
	}
}
