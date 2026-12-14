<?php
/**
 * How often a recipient hears from the site, and the periods of the digests.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Notifications;

/**
 * The closed set of the frequencies: EVENT (an alert when a topic that can alert changes, at most once per cooldown), DAILY and WEEKLY (one summary per period at the chosen hour of the site's time; weekly also on the
 * chosen weekday). A summary period is named by its start date ("d:2026-10-13", "w:2026-W42"); the name is what the "already planned" mark and the idempotency key hold, so the same period is planned once for one
 * recipient however many runs look at it and however many times the site was down.
 *
 * The method latest_due() finds the LAST moment a summary was due (not every moment that was missed): a site whose cron did not run for three days sends one daily summary when it wakes up, never three. The offset of the
 * site's time zone is an argument (this class calls no WordPress function), taken at the moment asked for, so a change of summer time moves the hour by at most the change itself.
 */
final class Frequency {

	public const EVENT  = 'event';
	public const DAILY  = 'daily';
	public const WEEKLY = 'weekly';

	/**
	 * The frequencies.
	 *
	 * @return list<string>
	 */
	public static function all(): array {
		return array( self::EVENT, self::DAILY, self::WEEKLY );
	}

	/**
	 * Whether a value is a frequency.
	 *
	 * @param mixed $value The value.
	 */
	public static function is_known( mixed $value ): bool {
		return is_string( $value ) && in_array( $value, self::all(), true );
	}

	/**
	 * Whether a frequency fits the topics: EVENT only when every topic can alert.
	 *
	 * @param string             $frequency The frequency.
	 * @param array<int, string> $topics    The topics.
	 *
	 * @phpstan-param list<string> $topics
	 */
	public static function fits( string $frequency, array $topics ): bool {
		if ( ! self::is_known( $frequency ) || array() === $topics ) {
			return false;
		}

		if ( self::EVENT !== $frequency ) {
			return true;
		}

		foreach ( $topics as $topic ) {
			if ( ! Topic::supports_event( $topic ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The last moment a summary was due at or before $now, with the name of its period. Null for EVENT (it has no period) and for a frequency that is not known.
	 *
	 * @param string $frequency DAILY or WEEKLY.
	 * @param int    $now       The Unix time.
	 * @param int    $offset    Seconds the site's time is ahead of UTC at $now (negative west of UTC).
	 * @param int    $hour      The hour of the day (0 to 23) in the site's time.
	 * @param int    $weekday   The day of the week (1 = Monday to 7 = Sunday) of the weekly summary.
	 * @return array{period: string, due: int}|null
	 */
	public static function latest_due( string $frequency, int $now, int $offset, int $hour, int $weekday ): ?array {
		if ( self::DAILY !== $frequency && self::WEEKLY !== $frequency ) {
			return null;
		}

		$hour  = max( 0, min( 23, $hour ) );
		$local = $now + $offset;
		$day   = $local - ( ( $local % 86400 ) + 86400 ) % 86400;
		$due   = $day + $hour * 3600;

		if ( self::DAILY === $frequency ) {
			if ( $due > $local ) {
				$due -= 86400;
			}

			return array(
				'period' => 'd:' . gmdate( 'Y-m-d', $due ),
				'due'    => $due - $offset,
			);
		}

		$weekday = max( 1, min( 7, $weekday ) );
		$back    = ( (int) gmdate( 'N', $day ) - $weekday + 7 ) % 7;
		$due     = $due - $back * 86400;

		if ( $due > $local ) {
			$due -= 7 * 86400;
		}

		return array(
			'period' => 'w:' . gmdate( 'o-\WW', $due ),
			'due'    => $due - $offset,
		);
	}

	/**
	 * The next moment a summary of this frequency is due after $now (Unix time), for the schedule of the next run. Null for EVENT.
	 *
	 * @param string $frequency DAILY or WEEKLY.
	 * @param int    $now       The Unix time.
	 * @param int    $offset    Seconds the site's time is ahead of UTC.
	 * @param int    $hour      The hour of the day in the site's time.
	 * @param int    $weekday   The day of the week of the weekly summary.
	 */
	public static function next_due( string $frequency, int $now, int $offset, int $hour, int $weekday ): ?int {
		$last = self::latest_due( $frequency, $now, $offset, $hour, $weekday );

		if ( null === $last ) {
			return null;
		}

		return $last['due'] + ( self::WEEKLY === $frequency ? 7 : 1 ) * 86400;
	}
}
