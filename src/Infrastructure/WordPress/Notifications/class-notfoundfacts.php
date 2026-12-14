<?php
/**
 * The facts of the 404 topic, from the stored 404 table.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Notifications;

use DateTimeImmutable;
use DateTimeZone;
use MagneroSEO\Domain\Notifications\Topic;
use MagneroSEO\Domain\Notifications\TopicFacts;
use MagneroSEO\Infrastructure\WordPress\NotFound\SettingsStore;
use MagneroSEO\Infrastructure\WordPress\NotFound\Store;

/**
 * Reads the 404 table as it is stored and says only what the table can say: how many URLs are stored (a count of rows), the largest cumulative counter among them and the time a 404 was last seen. It is NOT the
 * number of 404 requests of a day or a week: the table keeps one row per path with a counter that only grows and the first and the last time that path was seen, so a period count would have to be invented, and a
 * period that was pruned or never collected would read as "no errors". The message says so, and this class gives no number that is not one of the three above plus the capacity and the retention of the monitor.
 *
 * It never reads a path or an address (only the counter and the time of the newest and the most counted row), and it makes no request and writes nothing. UNKNOWN when the monitor is switched off ("monitor_off") or the
 * table cannot be read ("table_unavailable": the schema marker is not current, the database did not answer). A counter above what a PHP integer holds is cut there and the facts carry the code "counter_capped".
 */
final class NotFoundFacts {

	/**
	 * Creates the source.
	 *
	 * @param Store         $store    The 404 store (only its count and two single-row pages are read).
	 * @param SettingsStore $settings The settings of the monitor (the switch, the capacity and the retention).
	 */
	public function __construct( private readonly Store $store, private readonly SettingsStore $settings ) {
	}

	/**
	 * The facts of the topic.
	 *
	 * @param int $now The time.
	 */
	public function __invoke( int $now ): TopicFacts {
		$monitor = $this->settings->get();

		if ( ! $monitor->enabled() ) {
			return TopicFacts::unknown( Topic::NOTFOUND, 'monitor_off', $now );
		}

		$count  = $this->store->count();
		$recent = $this->store->page( 1, 1, Store::ORDER_RECENT );
		$top    = $this->store->page( 1, 1, Store::ORDER_HITS );

		if ( Store::OK !== $count['status'] || Store::OK !== $recent['status'] || Store::OK !== $top['status'] ) {
			return TopicFacts::unknown( Topic::NOTFOUND, 'table_unavailable', $now );
		}

		$seen   = $recent['items'][0]['entry']['last_seen_at'] ?? null;
		$hits   = $top['items'][0]['entry']['hits'] ?? null;
		$at     = is_string( $seen ) ? self::time_of( $seen ) : 0;
		$counts = self::counter( is_string( $hits ) ? $hits : '0' );
		$codes  = $counts['capped'] ? array( 'counter_capped' ) : array();

		return TopicFacts::make(
			Topic::NOTFOUND,
			$at,
			$now,
			array(
				'stored'      => $count['count'],
				'capacity'    => $monitor->max_rows(),
				'days'        => $monitor->ttl_days(),
				'counter_max' => $counts['value'],
			),
			$codes,
			true
		);
	}

	/**
	 * The Unix time of a "Y-m-d H:i:s" text in UTC, 0 when it is not one.
	 *
	 * @param string $text The text.
	 */
	private static function time_of( string $text ): int {
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $text, new DateTimeZone( 'UTC' ) );

		return false === $date ? 0 : max( 0, $date->getTimestamp() );
	}

	/**
	 * A counter (the digits of an unsigned number the table keeps) as a PHP integer, cut at the largest one when it does not fit.
	 *
	 * @param string $digits The digits.
	 * @return array{value: int, capped: bool}
	 */
	private static function counter( string $digits ): array {
		if ( 1 !== preg_match( '/^(?:0|[1-9][0-9]*)$/D', $digits ) ) {
			return array(
				'value'  => 0,
				'capped' => false,
			);
		}

		$largest = (string) PHP_INT_MAX;
		$capped  = strlen( $digits ) > strlen( $largest ) || ( strlen( $digits ) === strlen( $largest ) && strcmp( $digits, $largest ) > 0 );

		return array(
			'value'  => $capped ? PHP_INT_MAX : (int) $digits,
			'capped' => $capped,
		);
	}
}
