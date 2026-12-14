<?php
/**
 * The record a queued central Google tool unit keeps of its one broker operation: the first start, its deadline, the frozen request and, once the broker answered, the receipt.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analytics\GoogleTools;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Pure strict canonical validators and builders over plain arrays (no WordPress or Infrastructure class, no clock: the time is always a parameter, no request, no store). The record is exactly these members in this order:
 *
 *   state          "starting" or "started";
 *   kind           "inspection" or "watch" (the job kinds "inspection" and "watchlist");
 *   first_started  Unix time the record was written, which is BEFORE the first signed start request left;
 *   deadline       exactly first_started + Limits::CENTRAL_DEADLINE (900 seconds, the life of the broker's queue job). Nothing extends it: a poll, a renewal, a pending answer and a retry never change it;
 *   input          the canonical request: inspection {url}; watch {query, page, device, country, search_type, days} (null for no page, device or country filter), exactly what the typed request objects of the
 *                  broker transport accept (an address of printable ASCII within 2000 / 1000 characters, a keyword that is already normalized, 7/14/28/90 days...);
 *   receipt        null while "starting"; once the first checked broker answer was bound, {operation_id, provenance, echo}: the lowercase UUID of the stored operation, the six provenance values (which must equal the
 *                  job's identity) and the ENTIRE canonical echo of the request (inspection {kind, property_id, url}; watch {kind, property_id, query, page, device, country, search_type, days, window} with the
 *                  frozen window {start, end, timezone, lag_days}, whole Pacific days, as many as asked). The property is the job's. Once bound, nothing of it can be changed.
 *
 * A "starting" record without a receipt means a signed start may have left and its answer was lost: the next run never starts again by itself (action() says "unknown") and the runner ends the unit explicitly as
 * unknown; a person may start a new job on purpose. A "started" record is observed only through its receipt, at the earliest Limits::CENTRAL_POLL_FLOOR seconds after the last look and never after the deadline
 * (action() says "expired"). Nothing here sends, sleeps or polls. A terminal unit does not keep the record (the queue clears it: the result is the business of the result and history rows, never of the queue).
 *
 * Nothing is coerced, trimmed, lower-cased, defaulted or truncated: a value that is not exactly canonical (a key missing or extra, another order, a numeric text, a float, another case) is no record (null).
 * The size of one record is bounded by Limits::CENTRAL_RECORD_BYTES, from the bounds below: 2000 characters of address (twice, in the input and in the echo; two bytes each when a quote or a backslash must be escaped),
 * 1000 of page (twice), 200 of keyword (twice, four bytes each), a property of at most 668 bytes (twice counted generously), five UUIDs, a window and the fixed words.
 */
final class CentralToolOperation {

	public const STARTING = 'starting';
	public const STARTED  = 'started';

	public const INSPECTION = 'inspection';
	public const WATCH      = 'watch';

	/**
	 * What a run may do with a unit of this record: start (no record yet), look (poll) at the receipt, stop because the start answer is unknown, or stop because the deadline passed.
	 */
	public const ACTION_START   = 'start';
	public const ACTION_POLL    = 'poll';
	public const ACTION_UNKNOWN = 'unknown';
	public const ACTION_EXPIRED = 'expired';

	private const KEYS     = array( 'state', 'kind', 'first_started', 'deadline', 'input', 'receipt' );
	private const RECEIPT  = array( 'operation_id', 'provenance', 'echo' );
	private const DEVICES  = array( 'DESKTOP', 'MOBILE', 'TABLET' );
	private const TYPES    = array( 'web', 'image', 'video', 'news' );
	private const TIMEZONE = 'America/Los_Angeles';
	private const MAX_TIME = 4102444800;

	/**
	 * The operation kind of a job kind: "inspection" for an inspection job, "watch" for a watchlist job; null for PageSpeed (it never has one).
	 *
	 * @param string $job_kind The kind of the job.
	 */
	public static function kind_of_job( string $job_kind ): ?string {
		return match ( $job_kind ) {
			QueueState::INSPECTION => self::INSPECTION,
			QueueState::WATCHLIST => self::WATCH,
			default => null,
		};
	}

	/**
	 * The record that is written BEFORE the first signed start request leaves; null for a kind, a request or a time that is not canonical.
	 *
	 * @param string $kind  "inspection" or "watch".
	 * @param mixed  $input The canonical request.
	 * @param int    $now   The time (the first start).
	 * @return array<string, mixed>|null
	 */
	public static function starting( string $kind, mixed $input, int $now ): ?array {
		$clean = self::input( $kind, $input );

		if ( null === $clean || ! Shape::whole( $now, 1, self::MAX_TIME - Limits::CENTRAL_DEADLINE ) ) {
			return null;
		}

		return array(
			'state'         => self::STARTING,
			'kind'          => $kind,
			'first_started' => $now,
			'deadline'      => $now + Limits::CENTRAL_DEADLINE,
			'input'         => $clean,
			'receipt'       => null,
		);
	}

	/**
	 * The record with the receipt of the first checked broker answer; null unless the record is "starting" (a bound receipt is never replaced) and the receipt is exactly this record's: the operation id a UUID,
	 * the provenance the job's, the echo the canonical echo of the frozen request under the job's property (the window of a watch included).
	 *
	 * @param array<string, mixed> $operation    A valid "starting" record.
	 * @param mixed                $operation_id The UUID the broker stated.
	 * @param mixed                $provenance   The six provenance values.
	 * @param mixed                $echo         The canonical echo.
	 * @param array<string, mixed> $ident        The job's valid central identity.
	 * @return array<string, mixed>|null
	 */
	public static function with_receipt( array $operation, mixed $operation_id, mixed $provenance, mixed $echo, array $ident ): ?array {
		// Exactly the shape of a "starting" record: its receipt member is present and null (an absent member is not a record, so no sentinel default is used).
		if ( self::STARTING !== ( $operation['state'] ?? null ) || ! array_key_exists( 'receipt', $operation ) || null !== $operation['receipt'] ) {
			return null;
		}

		return self::read(
			array_merge(
				$operation,
				array(
					'state'   => self::STARTED,
					'receipt' => array(
						'operation_id' => $operation_id,
						'provenance'   => $provenance,
						'echo'         => $echo,
					),
				)
			),
			$ident
		);
	}

	/**
	 * Reads a stored record strictly, for the central identity of its job; the value that is returned is the very value that was given. Null for anything that is not exactly canonical, a receipt that is not the
	 * job's (provenance) or not the echo of the frozen request (kind, property, address or keyword, filters, days, window), or a deadline that is not first_started + 900.
	 *
	 * @param mixed                $value The stored value.
	 * @param array<string, mixed> $ident The job's valid central identity.
	 * @return array<string, mixed>|null
	 */
	public static function read( mixed $value, array $ident ): ?array {
		if ( ! Shape::exact( $value, self::KEYS ) || ! Shape::word( $value['state'], array( self::STARTING, self::STARTED ) ) || ! Shape::word( $value['kind'], array( self::INSPECTION, self::WATCH ) ) ) {
			return null;
		}

		$kind  = (string) $value['kind'];
		$input = self::input( $kind, $value['input'] );

		if ( null === $input || ! Shape::whole( $value['first_started'], 1, self::MAX_TIME - Limits::CENTRAL_DEADLINE ) || $value['deadline'] !== $value['first_started'] + Limits::CENTRAL_DEADLINE ) {
			return null;
		}

		if ( self::STARTING === $value['state'] ) {
			return null === $value['receipt'] ? $value : null;
		}

		return self::receipt_holds( $value['receipt'], $kind, $input, $ident ) ? $value : null;
	}

	/**
	 * What a run may do now with a unit that carries this record (or none): start when there is none, never start again when only "starting" is known, look at the receipt until the deadline, and stop after it.
	 *
	 * @param array<string, mixed>|null $operation The stored record of the unit, null for none.
	 * @param int                       $now       The time.
	 */
	public static function action( ?array $operation, int $now ): string {
		if ( null === $operation ) {
			return self::ACTION_START;
		}

		if ( self::STARTED !== ( $operation['state'] ?? null ) ) {
			return self::ACTION_UNKNOWN;
		}

		return $now <= (int) $operation['deadline'] ? self::ACTION_POLL : self::ACTION_EXPIRED;
	}

	/**
	 * The time of the next look at a started operation: at least Limits::CENTRAL_POLL_FLOOR seconds after $now, and not before the time the broker asked for; null when it would fall after the deadline (nothing is
	 * asked after it) or the record is not "started". The deadline is never moved by this.
	 *
	 * @param array<string, mixed> $operation A valid record.
	 * @param int                  $now       The time.
	 * @param int|null             $retry_at  The time the broker asked to wait for, null for none.
	 */
	public static function poll_after( array $operation, int $now, ?int $retry_at = null ): ?int {
		if ( self::STARTED !== ( $operation['state'] ?? null ) ) {
			return null;
		}

		$at = max( $now + Limits::CENTRAL_POLL_FLOOR, (int) $retry_at );

		return $at <= (int) $operation['deadline'] ? $at : null;
	}

	/**
	 * The canonical request of a kind, or null: the given value is returned unchanged only when it is exactly canonical.
	 *
	 * @param string $kind  "inspection" or "watch".
	 * @param mixed  $input The value.
	 * @return array<string, mixed>|null
	 */
	public static function input( string $kind, mixed $input ): ?array {
		if ( self::INSPECTION === $kind ) {
			return Shape::exact( $input, array( 'url' ) ) && self::address( $input['url'], 2000 ) ? $input : null;
		}

		if ( self::WATCH !== $kind || ! Shape::exact( $input, array( 'query', 'page', 'device', 'country', 'search_type', 'days' ) ) ) {
			return null;
		}

		$valid = self::keyword( $input['query'] )
			&& ( null === $input['page'] || self::address( $input['page'], 1000 ) )
			&& ( null === $input['device'] || Shape::word( $input['device'], self::DEVICES ) )
			&& ( null === $input['country'] || ( is_string( $input['country'] ) && 1 === preg_match( '/^[A-Z]{3}$/D', $input['country'] ) ) )
			&& Shape::word( $input['search_type'], self::TYPES )
			&& is_int( $input['days'] ) && in_array( $input['days'], Limits::WATCH_DAYS, true );

		return $valid ? $input : null;
	}

	/**
	 * Whether a receipt is exactly the receipt of this request under this job: the shape, the provenance, the echo.
	 *
	 * @param mixed                $receipt The stored receipt.
	 * @param string               $kind    "inspection" or "watch".
	 * @param array<string, mixed> $input   The canonical request.
	 * @param array<string, mixed> $ident   The job's valid central identity.
	 */
	private static function receipt_holds( mixed $receipt, string $kind, array $input, array $ident ): bool {
		if ( ! Shape::exact( $receipt, self::RECEIPT ) || ! CentralToolIdentity::is_uuid( $receipt['operation_id'] ) || $receipt['provenance'] !== CentralToolIdentity::provenance_of( $ident ) ) {
			return false;
		}

		$echo   = $receipt['echo'];
		$window = null;

		if ( self::WATCH === $kind ) {
			$window = is_array( $echo ) ? self::window( $echo['window'] ?? null, (int) $input['days'] ) : null;

			if ( null === $window ) {
				return false;
			}
		}

		return $echo === self::echo_of( $kind, $input, (string) $ident['property'], $window );
	}

	/**
	 * The canonical echo the broker states for a request under a property (the members and their order of the broker's "request"): inspection {kind, property_id, url}; watch {kind, property_id, query, page, device,
	 * country, search_type, days, window}.
	 *
	 * @param string                    $kind     "inspection" or "watch".
	 * @param array<string, mixed>      $input    The canonical request.
	 * @param string                    $property The property of the job.
	 * @param array<string, mixed>|null $window   The frozen window of a watch.
	 * @return array<string, mixed>
	 */
	private static function echo_of( string $kind, array $input, string $property, ?array $window ): array {
		if ( self::INSPECTION === $kind ) {
			return array(
				'kind'        => 'inspection',
				'property_id' => $property,
				'url'         => $input['url'],
			);
		}

		return array(
			'kind'        => 'watch',
			'property_id' => $property,
			'query'       => $input['query'],
			'page'        => $input['page'],
			'device'      => $input['device'],
			'country'     => $input['country'],
			'search_type' => $input['search_type'],
			'days'        => $input['days'],
			'window'      => $window,
		);
	}

	/**
	 * The frozen window of a watch by shape and arithmetic: exactly {start, end, timezone, lag_days}, real calendar days, America/Los_Angeles, a lag of 0 to 14 days, as many whole days as asked. No clock.
	 *
	 * @param mixed $window The value.
	 * @param int   $days   The days that were asked for.
	 * @return array{start: string, end: string, timezone: string, lag_days: int}|null
	 */
	private static function window( mixed $window, int $days ): ?array {
		if ( ! Shape::exact( $window, array( 'start', 'end', 'timezone', 'lag_days' ) ) || self::TIMEZONE !== $window['timezone'] || ! Shape::whole( $window['lag_days'], 0, 14 ) ) {
			return null;
		}

		$start = self::day( $window['start'] );
		$end   = self::day( $window['end'] );

		if ( null === $start || null === $end || $start > $end || (int) $start->diff( $end )->days + 1 !== $days ) {
			return null;
		}

		return array(
			'start'    => (string) $window['start'],
			'end'      => (string) $window['end'],
			'timezone' => self::TIMEZONE,
			'lag_days' => (int) $window['lag_days'],
		);
	}

	/**
	 * A real calendar day written exactly YYYY-MM-DD.
	 *
	 * @param mixed $value The value.
	 */
	private static function day( mixed $value ): ?DateTimeImmutable {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $part ) || ! checkdate( (int) $part[2], (int) $part[3], (int) $part[1] ) ) {
			return null;
		}

		$day = DateTimeImmutable::createFromFormat( '!Y-m-d', $value, new DateTimeZone( 'UTC' ) );

		return false === $day ? null : $day;
	}

	/**
	 * A plain http or https address of printable ASCII within a bound.
	 *
	 * @param mixed $value The value.
	 * @param int   $max   The most bytes.
	 */
	private static function address( mixed $value, int $max ): bool {
		return is_string( $value ) && strlen( $value ) <= $max && 1 === preg_match( '#^https?://[\x21-\x7E]+$#D', $value );
	}

	/**
	 * Whether a keyword is already in the form the broker keeps: valid UTF-8, one space between words and none at the ends, lower case, no control, format, line or paragraph separator or angle bracket, 1 to 200 characters.
	 *
	 * @param mixed $value The value.
	 */
	private static function keyword( mixed $value ): bool {
		if ( ! is_string( $value ) || '' === $value || ! mb_check_encoding( $value, 'UTF-8' ) ) {
			return false;
		}

		return trim( (string) preg_replace( '/\s+/u', ' ', $value ) ) === $value
			&& 1 !== preg_match( '/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}<>]/u', $value )
			&& mb_strtolower( $value, 'UTF-8' ) === $value
			&& mb_strlen( $value, 'UTF-8' ) <= 200;
	}
}
