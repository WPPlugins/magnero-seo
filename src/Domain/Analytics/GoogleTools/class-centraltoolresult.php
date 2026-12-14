<?php
/**
 * The typed, strict records of a central Google tool result: one stored inspection and one snapshot of a watch series.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analytics\GoogleTools;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Pure (no WordPress or Infrastructure class, no clock, no request, no store). Two factories build a record from what the queue already proved and the broker already checked: a STARTED CentralToolOperation of a job
 * (its receipt binds the operation UUID, the provenance and the whole echo, the frozen window of a watch included, to the job's identity), the checked payload of the answer, and the provider's own fetched_at and
 * fresh_until. No Google response is made up, nothing is stamped with a "now", and nothing is rounded, cut, defaulted or made zero: a payload that is not exactly a valid InspectionResult / Observation (the domain's
 * stricter text rules may refuse an answer the broker accepted: it is refused whole and never normalized) gives null. A pending or failed answer has no payload and is not a result. The readers read stored records strictly.
 *
 * Inspection record (stored in the central bucket of Results): {k, d, x, o, u, op, fa, fu, r}: key, identity digest, the WHOLE identity (exact equality is how it is found), object, the inspected address (it
 * is the frozen request and the echo's url), operation UUID, provider times, the result. Snapshot (stored in a central series of History, whose head keeps the identity and the canonical request ONCE): {op, fa, fu, ws, we,
 * lag, s, c, m, r, p, n}: operation UUID, provider times, the frozen window (start, end, lag; the zone is always America/Los_Angeles and the days are the series'), state and the four figures as they were checked
 * (int or float or null). The full receipt is never copied to a snapshot.
 */
final class CentralToolResult {

	private const INSPECTION_KEYS = array( 'k', 'd', 'x', 'o', 'u', 'op', 'fa', 'fu', 'r' );
	private const SNAP_KEYS       = array( 'op', 'fa', 'fu', 'ws', 'we', 'lag', 's', 'c', 'm', 'r', 'p', 'n' );
	private const MIN_TIME        = 946684800;
	private const MAX_TIME        = 4102444800;

	/**
	 * The key of a central inspection: 32 hexadecimal characters of a domain-separated digest of the identity digest and the address.
	 *
	 * @param string $digest The CentralToolIdentity::digest().
	 * @param string $url    The inspected address.
	 */
	public static function inspection_key( string $digest, string $url ): string {
		return substr( hash( 'sha256', 'magneroseo-gtools-central-inspection|' . $digest . '|' . $url ), 0, 32 );
	}

	/**
	 * The inspection record of a started operation and its checked answer; null for anything that is not exactly valid (see the class).
	 *
	 * @param mixed                        $operation   The unit's stored CentralToolOperation record, "started".
	 * @param array<string, mixed>         $ident       The job's valid central identity.
	 * @param mixed                        $payload     The checked inspection payload (the fifteen members).
	 * @param mixed                        $fetched_at  The provider's fetched_at.
	 * @param mixed                        $fresh_until The provider's fresh_until.
	 * @param array{kind: string, id: int} $owner       The object the address belongs to.
	 * @return array<string, mixed>|null
	 */
	public static function inspection( mixed $operation, array $ident, mixed $payload, mixed $fetched_at, mixed $fresh_until, array $owner ): ?array {
		$op = self::started( $operation, $ident, CentralToolOperation::INSPECTION );

		if ( null === $op || ! is_array( $payload ) || ! self::times( $fetched_at, $fresh_until ) ) {
			return null;
		}

		$result = InspectionResult::from_array( $payload );

		if ( null === $result || $result->to_array() !== $payload ) {
			return null;
		}

		$url    = (string) $op['input']['url'];
		$digest = CentralToolIdentity::digest( $ident );

		return self::read_inspection(
			array(
				'k'  => self::inspection_key( $digest, $url ),
				'd'  => $digest,
				'x'  => $ident,
				'o'  => $owner,
				'u'  => $url,
				'op' => $op['receipt']['operation_id'],
				'fa' => $fetched_at,
				'fu' => $fresh_until,
				'r'  => $payload,
			)
		);
	}

	/**
	 * The watch snapshot of a started operation and its checked answer, with the canonical request of the series head.
	 *
	 * @param mixed                $operation   The unit's stored CentralToolOperation record, "started".
	 * @param array<string, mixed> $ident       The job's valid central identity.
	 * @param mixed                $payload     The checked watch payload (the six members).
	 * @param mixed                $fetched_at  The provider's fetched_at.
	 * @param mixed                $fresh_until The provider's fresh_until.
	 * @return array{input: array<string, mixed>, snap: array<string, mixed>}|null
	 */
	public static function snapshot( mixed $operation, array $ident, mixed $payload, mixed $fetched_at, mixed $fresh_until ): ?array {
		$op = self::started( $operation, $ident, CentralToolOperation::WATCH );

		if ( null === $op || ! self::times( $fetched_at, $fresh_until ) ) {
			return null;
		}

		$seen   = Observation::from_checked( $payload );
		$window = $op['receipt']['echo']['window'];

		if ( null === $seen ) {
			return null;
		}

		$snap = self::read_snap(
			array(
				'op'  => $op['receipt']['operation_id'],
				'fa'  => $fetched_at,
				'fu'  => $fresh_until,
				'ws'  => $window['start'],
				'we'  => $window['end'],
				'lag' => $window['lag_days'],
				's'   => $seen->found ? History::DATA : History::NO_DATA,
				'c'   => $seen->clicks,
				'm'   => $seen->impressions,
				'r'   => $seen->ctr,
				'p'   => $seen->position,
				'n'   => $seen->notes,
			),
			(int) $op['input']['days']
		);

		return null === $snap ? null : array(
			'input' => $op['input'],
			'snap'  => $snap,
		);
	}

	/**
	 * Reads a stored inspection record strictly; null when it is not exactly what inspection() builds.
	 *
	 * @param mixed $entry The stored record.
	 * @return array<string, mixed>|null
	 */
	public static function read_inspection( mixed $entry ): ?array {
		if ( ! Shape::exact( $entry, self::INSPECTION_KEYS ) ) {
			return null;
		}

		$ident  = CentralToolIdentity::from_array( $entry['x'] );
		$object = $entry['o'];
		$url    = $entry['u'];
		$result = is_array( $entry['r'] ) ? InspectionResult::from_array( $entry['r'] ) : null;

		if ( null === $ident || null === $result || ! is_string( $url ) || ! Shape::exact( $object, array( 'kind', 'id' ) ) || ! Shape::word( $object['kind'], Results::KINDS ) || ! Shape::whole( $object['id'], 1, 9007199254740991 ) ) {
			return null;
		}

		$judged = UrlPolicy::inspect( $url );
		$digest = CentralToolIdentity::digest( $ident );

		if ( ! $judged['ok'] || $judged['url'] !== $url || $entry['d'] !== $digest || $entry['k'] !== self::inspection_key( $digest, $url ) || ! CentralToolIdentity::is_uuid( $entry['op'] ) || ! self::times( $entry['fa'], $entry['fu'] ) ) {
			return null;
		}

		return array(
			'k'  => (string) $entry['k'],
			'd'  => $digest,
			'x'  => $ident,
			'o'  => array(
				'kind' => (string) $object['kind'],
				'id'   => (int) $object['id'],
			),
			'u'  => $url,
			'op' => (string) $entry['op'],
			'fa' => (int) $entry['fa'],
			'fu' => (int) $entry['fu'],
			'r'  => $result->to_array(),
		);
	}

	/**
	 * Reads a stored snapshot strictly for a series of this many days; null when it is not exactly what snapshot() builds: UUID, provider times (fresh_until not before fetched_at), a window of real days, as many as the series
	 * asks, a lag of 0 to 14, and the figures of data (every one a whole number or finite float, ctr at most 1, position above 0, no note) or of no data (all null, one known note).
	 *
	 * @param mixed $snap The stored snapshot.
	 * @param int   $days The days of the series' request.
	 * @return array<string, mixed>|null
	 */
	public static function read_snap( mixed $snap, int $days ): ?array {
		if ( ! Shape::exact( $snap, self::SNAP_KEYS ) || ! CentralToolIdentity::is_uuid( $snap['op'] ) || ! self::times( $snap['fa'], $snap['fu'] ) || ! Shape::whole( $snap['lag'], 0, 14 ) || ! Shape::word( $snap['s'], array( History::DATA, History::NO_DATA ) ) ) {
			return null;
		}

		$start = self::day( $snap['ws'] );
		$end   = self::day( $snap['we'] );

		if ( null === $start || null === $end || $start > $end || (int) $start->diff( $end )->days + 1 !== $days ) {
			return null;
		}

		$seen = Observation::from_checked(
			array(
				'found'       => History::DATA === $snap['s'],
				'clicks'      => $snap['c'],
				'impressions' => $snap['m'],
				'ctr'         => $snap['r'],
				'position'    => $snap['p'],
				'notes'       => $snap['n'],
			)
		);

		if ( null === $seen ) {
			return null;
		}

		return array(
			'op'  => (string) $snap['op'],
			'fa'  => (int) $snap['fa'],
			'fu'  => (int) $snap['fu'],
			'ws'  => (string) $snap['ws'],
			'we'  => (string) $snap['we'],
			'lag' => (int) $snap['lag'],
			's'   => (string) $snap['s'],
			'c'   => $seen->clicks,
			'm'   => $seen->impressions,
			'r'   => $seen->ctr,
			'p'   => $seen->position,
			'n'   => $seen->notes,
		);
	}

	/**
	 * The record of a started operation of a kind for an identity, or null: the record must read strictly for the identity (CentralToolOperation::read()), be "started" with its receipt, and be of the kind.
	 *
	 * @param mixed                $operation The stored record.
	 * @param array<string, mixed> $ident     The job's identity.
	 * @param string               $kind      "inspection" or "watch".
	 * @return array<string, mixed>|null
	 */
	private static function started( mixed $operation, array $ident, string $kind ): ?array {
		if ( null === CentralToolIdentity::from_array( $ident ) ) {
			return null;
		}

		$read = CentralToolOperation::read( $operation, $ident );

		return null !== $read && CentralToolOperation::STARTED === $read['state'] && $kind === $read['kind'] ? $read : null;
	}

	/**
	 * Whether the given times are whole numbers inside 2000 to 2100 and the data does not expire before it was fetched: shape, range and order only. It cannot prove that they ARE the provider's times; the caller must
	 * pass the checked broker outcome's fetched_at and fresh_until, and no clock is read or substituted here.
	 *
	 * @param mixed $fetched_at  The time the broker fetched the result.
	 * @param mixed $fresh_until The time it stops being fresh.
	 */
	private static function times( mixed $fetched_at, mixed $fresh_until ): bool {
		return Shape::whole( $fetched_at, self::MIN_TIME, self::MAX_TIME ) && Shape::whole( $fresh_until, self::MIN_TIME, self::MAX_TIME ) && $fresh_until >= $fetched_at;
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
}
