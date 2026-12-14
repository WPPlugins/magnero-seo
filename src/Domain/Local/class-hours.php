<?php
/**
 * The opening hours of a location: a week and dated exceptions.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Local;

use InvalidArgumentException;
use MagneroSEO\Domain\Issue;

/**
 * Immutable opening hours: a stated-or-not day for each weekday (closed, "24h" = 00:00-23:59, or one to four ordered, non-overlapping
 * 24-hour intervals) and up to 40 dated exceptions ("date | state | note"). A day left empty is "not stated", never "closed". Any text
 * that cannot be read exactly is refused as a whole. The canonical text (week_text(), exceptions_text()) reads back to the same value.
 * "Today" is an argument: only exceptions dated today or later are explained or written as structured data. No clock, no time zone.
 *
 * Intervals that close after midnight. "18:00-03:00" (a closing time earlier than the opening time) opens on the day it is written for at 18:00 and closes
 * the NEXT day at 03:00; an interval belongs to the day it opens. This is new: every text that was accepted before (a closing time later than the opening
 * time, "24h", "closed") means exactly what it meant, and a closing time EQUAL to the opening time is still refused (it could be no time or a whole day;
 * a whole day is "24h"). The rules of overlap are HoursTimeline's: two intervals of a day, and the tail of a day running past the first opening of the next
 * day (Sunday into Monday too, and a dated exception against its neighbouring dates), are refused as OVERLAPPING_HOURS; "closed" and a day that is not
 * stated overlap nothing, and "closed" does not cancel the tail of the night before. A document that holds such an interval is not a document an older
 * build can read: see LocationBook (it is written as its version 2 only while one is in it).
 *
 * Structured data. Dated exceptions are written as "openingHoursSpecification" entries with validFrom and validThrough (the form Google documents for hours
 * on dates), next to the weekly entries; "specialOpeningHoursSpecification" of schema.org is not written. A closed date opens and closes at 00:00. An
 * interval that closes after midnight is written as it is stored (opens 18:00, closes 03:00) on the day it opens.
 */
final class Hours {

	/**
	 * The days of the week in the order they are shown, Monday first.
	 */
	public const DAYS = array( 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday' );

	/**
	 * Most intervals of one day.
	 */
	public const MAX_INTERVALS = 4;

	/**
	 * Most exceptions.
	 */
	public const MAX_EXCEPTIONS = 40;

	/**
	 * Most characters of the note of an exception.
	 */
	public const MAX_NOTE_CHARS = 100;

	/**
	 * Most bytes of the text of one day.
	 */
	public const MAX_DAY_BYTES = 200;

	/**
	 * Most bytes of one line of the exceptions, and of all of them.
	 */
	public const MAX_LINE_BYTES = 400;

	/**
	 * Most bytes of the whole text of the exceptions.
	 */
	public const MAX_EXCEPTIONS_BYTES = 16384;

	/**
	 * The code of a day or a line that cannot be read as hours.
	 */
	public const INVALID_HOURS = 'invalid_hours';

	/**
	 * The code of intervals that overlap each other.
	 */
	public const OVERLAPPING_HOURS = 'overlapping_hours';

	/**
	 * The code of an exception whose date is not a real date.
	 */
	public const INVALID_DATE = 'invalid_date';

	/**
	 * The code of a date that two exceptions share.
	 */
	public const DUPLICATE_DATE = 'duplicate_date';

	/**
	 * The path of the text of the exceptions.
	 */
	public const EXCEPTIONS_PATH = 'hours_exceptions';

	/**
	 * The opening time that stands for a whole day.
	 */
	private const ALL_DAY_OPENS = '00:00';

	/**
	 * The closing time that stands for a whole day.
	 */
	private const ALL_DAY_CLOSES = '23:59';

	/**
	 * The pattern of one interval, with the hyphen or the en dash between the two times of a 24-hour clock.
	 */
	private const INTERVAL = '/\A((?:[01][0-9]|2[0-3]):[0-5][0-9])\s*[-–]\s*((?:[01][0-9]|2[0-3]):[0-5][0-9])\z/u';

	/**
	 * Creates the value from parts that were already checked.
	 *
	 * @param array<string, array<int, array{0: string, 1: string}>>                                            $week       The stated days: day to its intervals, an empty list for closed.
	 * @param array<int, array{date: string, intervals: array<int, array{0: string, 1: string}>, note: string}> $exceptions The exceptions, by date.
	 */
	private function __construct( private readonly array $week, private readonly array $exceptions ) {
	}

	/**
	 * Hours that say nothing: no day is stated and there is no exception.
	 */
	public static function none(): self {
		return new self( array(), array() );
	}

	/**
	 * Reads the texts of the seven days and of the exceptions.
	 *
	 * @param array<array-key, mixed> $week       The text of each day by day name ("monday" to "sunday"); a missing, null or empty one is "not stated".
	 * @param mixed                   $exceptions The text of the exceptions, one per line; null and an empty text are none.
	 * @param Issue[]                 $issues     The issues found so far; this call appends to it. Paths are "hours_<day>" and "hours_exceptions".
	 */
	public static function from_texts( array $week, mixed $exceptions, array &$issues ): self {
		$days = array();

		foreach ( self::DAYS as $day ) {
			$path = 'hours_' . $day;
			$text = $week[ $day ] ?? '';

			if ( ! is_string( $text ) ) {
				$issues[] = Fields::issue( $path, Fields::INVALID );

				continue;
			}

			if ( strlen( $text ) > self::MAX_DAY_BYTES || ! mb_check_encoding( $text, 'UTF-8' ) ) {
				$issues[] = Fields::issue( $path, strlen( $text ) > self::MAX_DAY_BYTES ? Fields::TOO_LONG : Fields::INVALID_UTF8 );

				continue;
			}

			$text = trim( $text );

			if ( '' === $text ) {
				continue;
			}

			$read = self::read_day( $text );

			if ( null === $read['intervals'] ) {
				$issues[] = self::issue( $path, $read['code'], 'The hours of this day are not "closed", "24h" or intervals such as 09:00-12:00, 13:00-18:00 or 18:00-03:00 (closing the next day) (24-hour clock, at most four, not overlapping).' );

				continue;
			}

			$days[ $day ] = $read['intervals'];
		}

		$dated = self::read_exceptions( $exceptions, $issues );

		self::check_overlaps( $days, $dated, $issues );

		return new self( $days, $dated );
	}

	/**
	 * Whether any interval of the week or of an exception closes on the day after it opens. Such hours are written as the second version of the stored document.
	 */
	public function has_overnight(): bool {
		foreach ( $this->week as $intervals ) {
			foreach ( $intervals as $interval ) {
				if ( HoursTimeline::is_overnight( $interval ) ) {
					return true;
				}
			}
		}

		foreach ( $this->exceptions as $exception ) {
			foreach ( $exception['intervals'] as $interval ) {
				if ( HoursTimeline::is_overnight( $interval ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Whether an interval closes on the day after the one it opens: its closing time is earlier than its opening time.
	 *
	 * @param array{0: string, 1: string} $interval The opening and the closing time.
	 */
	public static function is_overnight( array $interval ): bool {
		return HoursTimeline::is_overnight( $interval );
	}

	/**
	 * Whether nothing is stated: no day and no exception.
	 */
	public function is_empty(): bool {
		return array() === $this->week && array() === $this->exceptions;
	}

	/**
	 * The canonical text of one day, empty when the day is not stated: "closed", "24h" or the intervals.
	 *
	 * @param string $day A day name from DAYS.
	 */
	public function week_text( string $day ): string {
		return isset( $this->week[ $day ] ) ? self::day_text( $this->week[ $day ] ) : '';
	}

	/**
	 * The canonical text of the exceptions, one line each, in date order.
	 */
	public function exceptions_text(): string {
		$lines = array();

		foreach ( $this->exceptions as $exception ) {
			$lines[] = $exception['date'] . ' | ' . self::day_text( $exception['intervals'] ) . ( '' === $exception['note'] ? '' : ' | ' . $exception['note'] );
		}

		return implode( "\n", $lines );
	}

	/**
	 * The stated days as groups of neighbouring days with the same hours, for people. A day that is not stated is no group and
	 * ends the group before it.
	 *
	 * @return array<int, array{days: string[], intervals: array<int, array{0: string, 1: string}>}> "intervals" is empty for closed.
	 */
	public function groups(): array {
		$groups = array();
		$last   = null;

		foreach ( self::DAYS as $day ) {
			if ( ! isset( $this->week[ $day ] ) ) {
				$last = null;

				continue;
			}

			$intervals = $this->week[ $day ];

			if ( null !== $last && $groups[ $last ]['intervals'] === $intervals ) {
				$groups[ $last ]['days'][] = $day;

				continue;
			}

			$groups[] = array(
				'days'      => array( $day ),
				'intervals' => $intervals,
			);
			$last     = count( $groups ) - 1;
		}

		return $groups;
	}

	/**
	 * The exceptions dated $today or later, in date order.
	 *
	 * @param string $today A date written Y-m-d: the first day that still counts.
	 * @return array<int, array{date: string, intervals: array<int, array{0: string, 1: string}>, note: string}>
	 * @throws InvalidArgumentException When $today is not a date written Y-m-d; the message is fixed.
	 */
	public function upcoming( string $today ): array {
		if ( ! self::is_date( $today, false ) ) {
			throw new InvalidArgumentException( 'Today is a date written Y-m-d.' );
		}

		return array_values( array_filter( $this->exceptions, static fn ( array $exception ): bool => strcmp( $exception['date'], $today ) >= 0 ) );
	}

	/**
	 * The hours as schema.org "openingHoursSpecification" entries: one entry per interval with every day that has it, then one
	 * per interval of each upcoming exception (a closed exception opens and closes at 00:00, the way Google documents a day
	 * that is closed). Days that are closed or not stated give no entry of the week.
	 *
	 * @param string $today A date written Y-m-d: exceptions before it are left out.
	 * @return array<int, array<string, mixed>>
	 * @throws InvalidArgumentException When $today is not a date written Y-m-d; the message is fixed.
	 */
	public function specifications( string $today ): array {
		$upcoming = $this->upcoming( $today );
		$by_times = array();

		foreach ( self::DAYS as $day ) {
			foreach ( $this->week[ $day ] ?? array() as $interval ) {
				$key = $interval[0] . '-' . $interval[1];

				if ( ! isset( $by_times[ $key ] ) ) {
					$by_times[ $key ] = array(
						'interval' => $interval,
						'days'     => array(),
					);
				}

				$by_times[ $key ]['days'][] = ucfirst( $day );
			}
		}

		$specs = array();

		foreach ( $by_times as $entry ) {
			$specs[] = array(
				'@type'     => 'OpeningHoursSpecification',
				'dayOfWeek' => $entry['days'],
				'opens'     => $entry['interval'][0],
				'closes'    => $entry['interval'][1],
			);
		}

		foreach ( $upcoming as $exception ) {
			$intervals = array() === $exception['intervals'] ? array( array( '00:00', '00:00' ) ) : $exception['intervals'];

			foreach ( $intervals as $interval ) {
				$spec = array(
					'@type'        => 'OpeningHoursSpecification',
					'opens'        => $interval[0],
					'closes'       => $interval[1],
					'validFrom'    => $exception['date'],
					'validThrough' => $exception['date'],
				);

				if ( '' !== $exception['note'] ) {
					$spec['name'] = $exception['note'];
				}

				$specs[] = $spec;
			}
		}

		return $specs;
	}

	/**
	 * The canonical text of a list of intervals: "closed" for none, "24h" for the whole day, else the intervals.
	 *
	 * @param array<int, array{0: string, 1: string}> $intervals The intervals of one day.
	 */
	public static function day_text( array $intervals ): string {
		if ( array() === $intervals ) {
			return 'closed';
		}

		if ( array( array( self::ALL_DAY_OPENS, self::ALL_DAY_CLOSES ) ) === $intervals ) {
			return '24h';
		}

		return implode(
			', ',
			array_map( static fn ( array $interval ): string => $interval[0] . '-' . $interval[1], $intervals )
		);
	}

	/**
	 * Reads the text of one day.
	 *
	 * @param string $text A trimmed, non-empty text.
	 * @return array{intervals: array<int, array{0: string, 1: string}>|null, code: string} The intervals (empty for closed), or null and the code of the problem.
	 */
	private static function read_day( string $text ): array {
		$lower = strtolower( $text );

		if ( 'closed' === $lower ) {
			return array(
				'intervals' => array(),
				'code'      => '',
			);
		}

		if ( '24h' === $lower ) {
			return array(
				'intervals' => array( array( self::ALL_DAY_OPENS, self::ALL_DAY_CLOSES ) ),
				'code'      => '',
			);
		}

		$parts     = explode( ',', $text );
		$intervals = array();

		if ( count( $parts ) > self::MAX_INTERVALS ) {
			return self::refused( self::INVALID_HOURS );
		}

		foreach ( $parts as $part ) {
			// A closing time EQUAL to the opening time says nothing (no time, or a whole day) and is refused; an earlier one closes the next day.
			if ( preg_match( self::INTERVAL, trim( $part ), $found ) !== 1 || $found[1] === $found[2] ) {
				return self::refused( self::INVALID_HOURS );
			}

			$intervals[] = array( $found[1], $found[2] );
		}

		usort( $intervals, static fn ( array $left, array $right ): int => strcmp( $left[0], $right[0] ) );

		if ( HoursTimeline::overlap_within_day( $intervals ) ) {
			return self::refused( self::OVERLAPPING_HOURS );
		}

		return array(
			'intervals' => $intervals,
			'code'      => '',
		);
	}

	/**
	 * Adds an issue for every place where the hours of a day run past midnight into hours that open earlier than they end: the week's days one by one (Sunday is followed
	 * by Monday), then the dated exceptions against the dates next to them. Nothing is refused for a day that is closed or not stated (see HoursTimeline).
	 *
	 * @param array<string, array<int, array{0: string, 1: string}>>                                            $week       The stated days of the week by day name.
	 * @param array<int, array{date: string, intervals: array<int, array{0: string, 1: string}>, note: string}> $exceptions The exceptions that could be read.
	 * @param Issue[]                                                                                           $issues     The issues found so far; this call appends to it.
	 */
	private static function check_overlaps( array $week, array $exceptions, array &$issues ): void {
		foreach ( HoursTimeline::week_conflicts( $week ) as $pair ) {
			$issues[] = self::issue( 'hours_' . $pair[0], self::OVERLAPPING_HOURS, sprintf( 'The hours of this day run past midnight into %s, which opens before they end.', ucfirst( $pair[1] ) ) );
		}

		foreach ( HoursTimeline::exception_conflicts( $week, $exceptions ) as $pair ) {
			$issues[] = self::issue( self::EXCEPTIONS_PATH, self::OVERLAPPING_HOURS, sprintf( 'The hours of %1$s run past midnight and overlap the hours of %2$s.', $pair[0], $pair[1] ) );
		}
	}

	/**
	 * The result of a text that cannot be read.
	 *
	 * @param string $code The code of the problem.
	 * @return array{intervals: null, code: string}
	 */
	private static function refused( string $code ): array {
		return array(
			'intervals' => null,
			'code'      => $code,
		);
	}

	/**
	 * Reads the text of the exceptions: one per line, by date, none twice.
	 *
	 * @param mixed   $text   The text, any type.
	 * @param Issue[] $issues The issues found so far; this call appends to it.
	 * @return array<int, array{date: string, intervals: array<int, array{0: string, 1: string}>, note: string}>
	 */
	private static function read_exceptions( mixed $text, array &$issues ): array {
		if ( null === $text || '' === $text ) {
			return array();
		}

		if ( ! is_string( $text ) ) {
			$issues[] = Fields::issue( self::EXCEPTIONS_PATH, Fields::INVALID );

			return array();
		}

		if ( strlen( $text ) > self::MAX_EXCEPTIONS_BYTES || ! mb_check_encoding( $text, 'UTF-8' ) ) {
			$issues[] = Fields::issue( self::EXCEPTIONS_PATH, strlen( $text ) > self::MAX_EXCEPTIONS_BYTES ? Fields::TOO_LONG : Fields::INVALID_UTF8 );

			return array();
		}

		$lines      = preg_split( '/\r\n|\r|\n/', $text );
		$exceptions = array();
		$seen       = array();
		$number     = 0;

		foreach ( false === $lines ? array() : $lines as $line ) {
			++$number;

			$line = trim( $line );

			if ( '' === $line ) {
				continue;
			}

			if ( count( $exceptions ) >= self::MAX_EXCEPTIONS ) {
				$issues[] = Fields::issue( self::EXCEPTIONS_PATH, Fields::TOO_MANY );

				return array();
			}

			$exception = self::read_exception( $line, $number, $issues );

			if ( null === $exception ) {
				continue;
			}

			if ( isset( $seen[ $exception['date'] ] ) ) {
				$issues[] = self::issue( self::EXCEPTIONS_PATH, self::DUPLICATE_DATE, sprintf( 'Line %d: this date is already in the list.', $number ) );

				continue;
			}

			$seen[ $exception['date'] ] = true;
			$exceptions[]               = $exception;
		}

		usort( $exceptions, static fn ( array $left, array $right ): int => strcmp( $left['date'], $right['date'] ) );

		return $exceptions;
	}

	/**
	 * Reads one line "date | state | note".
	 *
	 * @param string  $line   A trimmed, non-empty line.
	 * @param int     $number Its line number, for the message.
	 * @param Issue[] $issues The issues found so far; this call appends to it.
	 * @return array{date: string, intervals: array<int, array{0: string, 1: string}>, note: string}|null
	 */
	private static function read_exception( string $line, int $number, array &$issues ): ?array {
		if ( strlen( $line ) > self::MAX_LINE_BYTES ) {
			$issues[] = Fields::issue( self::EXCEPTIONS_PATH, Fields::TOO_LONG );

			return null;
		}

		$parts = array_map( 'trim', array_pad( explode( '|', $line, 3 ), 3, '' ) );

		if ( ! self::is_date( $parts[0], true ) ) {
			$issues[] = self::issue( self::EXCEPTIONS_PATH, self::INVALID_DATE, sprintf( 'Line %d: the date is not a real date written Y-m-d (2000 to 2100).', $number ) );

			return null;
		}

		$read = '' === $parts[1] ? self::refused( self::INVALID_HOURS ) : self::read_day( $parts[1] );

		if ( null === $read['intervals'] ) {
			$issues[] = self::issue( self::EXCEPTIONS_PATH, $read['code'], sprintf( 'Line %d: the state is not "closed", "24h" or intervals such as 09:00-13:00 or 18:00-03:00 (closing the next day) (24-hour clock, not overlapping).', $number ) );

			return null;
		}

		$before = count( $issues );
		$note   = Fields::text( $parts[2], self::EXCEPTIONS_PATH, self::MAX_NOTE_CHARS, false, $issues );

		if ( count( $issues ) > $before ) {
			return null;
		}

		return array(
			'date'      => $parts[0],
			'intervals' => $read['intervals'],
			'note'      => $note,
		);
	}

	/**
	 * Whether a text is a real calendar date written Y-m-d, with a year from 2000 to 2100 when asked for.
	 *
	 * @param string $text       The text.
	 * @param bool   $bound_year Whether the year has to be from 2000 to 2100.
	 */
	private static function is_date( string $text, bool $bound_year ): bool {
		if ( preg_match( '/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $text, $found ) !== 1 ) {
			return false;
		}

		$year = (int) $found[1];

		if ( $bound_year && ( $year < 2000 || $year > 2100 ) ) {
			return false;
		}

		return checkdate( (int) $found[2], (int) $found[3], $year );
	}

	/**
	 * An issue with a message that names its line or its rule.
	 *
	 * @param string $path    Path of the field.
	 * @param string $code    The code of the problem.
	 * @param string $message The fixed message.
	 */
	private static function issue( string $path, string $code, string $message ): Issue {
		return new Issue( $path, $code, $message );
	}
}
