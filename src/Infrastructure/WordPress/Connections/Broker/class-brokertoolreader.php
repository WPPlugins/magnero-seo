<?php
/**
 * The strict reading of a URL Inspection or keyword-watch answer of the central Google broker.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

/**
 * Reads "data" of POST /v1/installations/{uuid}/google/tools/{inspections|watch|operations/read} for the request that was sent under a pinned binding (the Search Console mapping). A BrokerOutcome comes back only when the frame
 * agrees (provenance equal to the pinned target for every state, kind, times, failure code, seconds to wait), the echo agrees ("request" is exactly what the request and the binding say, nothing more: another
 * property is a MISMATCH named property_mismatch, anything else request_mismatch) and, for ready and stale, the result has exactly the members and vocabularies of the broker's own reader (apps/api GoogleToolParser at 885505e).
 *
 * Inspection result (fifteen members, all present): index_status (whether the answer had an index status at all), verdict, coverage, robots, indexing, fetch, crawled_as, last_crawl (Unix time or null), google_canonical,
 * user_canonical, sitemaps (at most three), referring (at most three), amp, rich {verdict, items (null when not said)} and link (empty or an https Search Console address). It describes the INDEXED version only; an unknown word
 * is the explicit "unknown", never "indexed" or "healthy". Watch observation (six members): found, clicks, impressions, ctr, position, notes. No row is found=false with null figures and one note (no_rows or unmatched_rows):
 * never a position of 0 and never "not ranking". The window of a watch (Pacific calendar days, the broker's decision) is checked for its shape and arithmetic, never recomputed: whole days, as many as asked, none after
 * the UTC day of the request, in America/Los_Angeles.
 */
final class BrokerToolReader {

	private const VERDICTS = array( 'PASS', 'PARTIAL', 'FAIL', 'NEUTRAL', 'unknown' );
	private const ROBOTS   = array( 'ALLOWED', 'DISALLOWED', 'unknown' );
	private const INDEXING = array( 'INDEXING_ALLOWED', 'BLOCKED_BY_META_TAG', 'BLOCKED_BY_HTTP_HEADER', 'BLOCKED_BY_ROBOTS_TXT', 'unknown' );
	private const FETCH    = array( 'SUCCESSFUL', 'SOFT_404', 'BLOCKED_ROBOTS_TXT', 'NOT_FOUND', 'ACCESS_DENIED', 'SERVER_ERROR', 'REDIRECT_ERROR', 'ACCESS_FORBIDDEN', 'BLOCKED_4XX', 'INTERNAL_CRAWL_ERROR', 'INVALID_URL', 'unknown' );
	private const CRAWLERS = array( 'DESKTOP', 'MOBILE', 'unknown' );
	private const TIMEZONE = 'America/Los_Angeles';
	private const LINK     = '#^https://search\.google\.com/search-console/[A-Za-z0-9\-._~!$&()*+,;=:@%/?]*$#D';

	/**
	 * Reads the answer to a URL Inspection request.
	 *
	 * @param int                     $http    The HTTP status (2xx).
	 * @param string                  $text    The body.
	 * @param BrokerBinding           $binding The pinned target (a Search Console mapping).
	 * @param BrokerInspectionRequest $request The request that was sent.
	 * @param int                     $now     Unix time of the request.
	 */
	public static function inspection( int $http, string $text, BrokerBinding $binding, BrokerInspectionRequest $request, int $now ): BrokerReply {
		$data = BrokerReader::envelope( $text );

		if ( null === $data ) {
			return BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_envelope', 0, $http );
		}

		$frame = BrokerReader::frame( $http, $data, BrokerOutcome::INSPECTION, $binding, $now );

		if ( $frame instanceof BrokerReply ) {
			return $frame;
		}

		$expected = $request->expected( $binding );
		$echo     = $data['request'];

		if ( ! BrokerShape::same( $echo, $expected ) ) {
			$other = BrokerShape::is_map( $echo ) && ( $echo['property_id'] ?? null ) !== $binding->property;

			return BrokerReply::failure( BrokerReply::MISMATCH, $other ? 'property_mismatch' : 'request_mismatch', 0, $http );
		}

		return self::finish( $http, $data, $frame, BrokerOutcome::INSPECTION, $expected );
	}

	/**
	 * Reads the answer to a keyword-watch request.
	 *
	 * @param int                $http    The HTTP status (2xx).
	 * @param string             $text    The body.
	 * @param BrokerBinding      $binding The pinned target (a Search Console mapping).
	 * @param BrokerWatchRequest $request The request that was sent.
	 * @param int                $now     Unix time of the request.
	 */
	public static function watch( int $http, string $text, BrokerBinding $binding, BrokerWatchRequest $request, int $now ): BrokerReply {
		$data = BrokerReader::envelope( $text );

		if ( null === $data ) {
			return BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_envelope', 0, $http );
		}

		$frame = BrokerReader::frame( $http, $data, BrokerOutcome::WATCH, $binding, $now );

		if ( $frame instanceof BrokerReply ) {
			return $frame;
		}

		$expected = $request->expected( $binding );
		$echo     = $data['request'];

		if ( ! BrokerShape::has_exactly( $echo, array_merge( array_keys( $expected ), array( 'window' ) ) ) ) {
			return BrokerReply::failure( BrokerReply::MISMATCH, 'request_mismatch', 0, $http );
		}

		$window = $echo['window'];

		unset( $echo['window'] );

		if ( ! BrokerShape::same( $echo, $expected ) ) {
			$other = ( $echo['property_id'] ?? null ) !== $binding->property;

			return BrokerReply::failure( BrokerReply::MISMATCH, $other ? 'property_mismatch' : 'request_mismatch', 0, $http );
		}

		$window = self::window( $window, $request->days, $now );

		if ( null === $window ) {
			return BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_window', 0, $http );
		}

		return self::finish( $http, $data, $frame, BrokerOutcome::WATCH, $expected + array( 'window' => $window ) );
	}

	/**
	 * Reads the answer to a read-only observation of a started operation. The frame is read exactly as for a start (members including the operation id, state and HTTP 202, provenance against the pinned binding, kind,
	 * times, failure code, seconds to wait), and the same payload, time and status rules finish it. Then the answer must be the very operation that was asked for, and nothing is accepted that merely looks alike:
	 * the operation id, the provenance (all six values) and the ENTIRE canonical request echo, the frozen watch window (start, end, time zone and lag) included, must equal what the typed request froze from the
	 * start answer. Another operation id is operation_mismatch, another provenance provenance_mismatch, another property property_mismatch and anything else in the echo (another address, keyword, filter, days or
	 * window) request_mismatch. Nothing is cut, repaired or recomputed, and no member of the answer replaces one of the request.
	 *
	 * @param int                      $http    The HTTP status (2xx).
	 * @param string                   $text    The body.
	 * @param BrokerBinding            $binding The pinned target (a Search Console mapping).
	 * @param BrokerObservationRequest $request The observation request that was sent.
	 * @param int                      $now     Unix time of the request.
	 */
	public static function observation_of( int $http, string $text, BrokerBinding $binding, BrokerObservationRequest $request, int $now ): BrokerReply {
		$data = BrokerReader::envelope( $text );

		if ( null === $data ) {
			return BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_envelope', 0, $http );
		}

		$frame = BrokerReader::frame( $http, $data, $request->kind, $binding, $now );

		if ( $frame instanceof BrokerReply ) {
			return $frame;
		}

		if ( $frame['operation'] !== $request->operation_id ) {
			return BrokerReply::failure( BrokerReply::MISMATCH, 'operation_mismatch', 0, $http );
		}

		if ( $frame['provenance']->to_array() !== $request->provenance->to_array() ) {
			return BrokerReply::failure( BrokerReply::MISMATCH, 'provenance_mismatch', 0, $http );
		}

		$echo = $data['request'];

		if ( ! BrokerShape::same( $echo, $request->echo ) ) {
			$other = BrokerShape::is_map( $echo ) && ( $echo['property_id'] ?? null ) !== $request->echo['property_id'];

			return BrokerReply::failure( BrokerReply::MISMATCH, $other ? 'property_mismatch' : 'request_mismatch', 0, $http );
		}

		return self::finish( $http, $data, $frame, $request->kind, $request->echo );
	}

	/**
	 * Builds the outcome from a checked frame and echo and the result of the answer.
	 *
	 * @param int                     $http  The HTTP status.
	 * @param array<array-key, mixed> $data  The "data" member.
	 * @param array<string, mixed>    $frame The checked frame.
	 * @param string                  $kind  INSPECTION or WATCH.
	 * @param array<string, mixed>    $echo  The checked echo of the request.
	 */
	private static function finish( int $http, array $data, array $frame, string $kind, array $echo ): BrokerReply {
		$has    = BrokerOutcome::READY === $frame['state'] || BrokerOutcome::STALE === $frame['state'];
		$result = null;

		if ( $has ) {
			$result = BrokerOutcome::INSPECTION === $kind ? self::inspection_result( $data['result'] ) : self::observation( $data['result'] );
		}

		if ( $has ? null === $result : null !== $data['result'] ) {
			return BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_result', 0, $http );
		}

		return BrokerReply::success(
			new BrokerOutcome( $kind, $frame['state'], $frame['provenance'], $echo, $result, $frame['fetched_at'], $frame['fresh_until'], $frame['failure'], $frame['retry_after'], $frame['operation'] ),
			$http
		);
	}

	/**
	 * The window of a watch: {start, end, timezone, lag_days}, whole Pacific days.
	 *
	 * @param mixed $window The decoded member.
	 * @param int   $days   The days that were asked for.
	 * @param int   $now    Unix time of the request.
	 * @return array{start: string, end: string, timezone: string, lag_days: int}|null
	 */
	private static function window( mixed $window, int $days, int $now ): ?array {
		$frozen = self::frozen_window( $window, $days );

		return null === $frozen || $frozen['end'] > gmdate( 'Y-m-d', $now ) ? null : $frozen;
	}

	/**
	 * The window of a watch by shape and arithmetic only (no clock): exactly {start, end, timezone, lag_days}, real Pacific calendar days, as many whole days as asked. This is what a typed observation request
	 * freezes from the start answer, and what an observation must then echo unchanged; the "not after the UTC day of the request" rule belongs to the start answer (window()) and is not asked again of a window that
	 * was already accepted there.
	 *
	 * @param mixed $window The decoded member.
	 * @param int   $days   The days that were asked for.
	 * @return array{start: string, end: string, timezone: string, lag_days: int}|null
	 */
	public static function frozen_window( mixed $window, int $days ): ?array {
		if ( ! BrokerShape::has_exactly( $window, array( 'start', 'end', 'timezone', 'lag_days' ) ) ) {
			return null;
		}

		$start = BrokerShape::date( $window['start'] );
		$end   = BrokerShape::date( $window['end'] );
		$lag   = BrokerShape::whole( $window['lag_days'], 14 );

		if ( null === $start || null === $end || null === $lag || self::TIMEZONE !== $window['timezone'] || BrokerShape::span( $start, $end ) !== $days ) {
			return null;
		}

		return array(
			'start'    => $start,
			'end'      => $end,
			'timezone' => self::TIMEZONE,
			'lag_days' => $lag,
		);
	}

	/**
	 * The indexed-version answer: exactly its fifteen members, each in its vocabulary and bounds.
	 *
	 * @param mixed $value The decoded member.
	 * @return array<string, mixed>|null
	 */
	private static function inspection_result( mixed $value ): ?array {
		$keys = array( 'index_status', 'verdict', 'coverage', 'robots', 'indexing', 'fetch', 'crawled_as', 'last_crawl', 'google_canonical', 'user_canonical', 'sitemaps', 'referring', 'amp', 'rich', 'link' );

		if ( ! BrokerShape::has_exactly( $value, $keys ) || ! is_bool( $value['index_status'] ) ) {
			return null;
		}

		$coverage  = BrokerShape::plain( $value['coverage'], 200, true );
		$google    = BrokerShape::plain( $value['google_canonical'], 500, true );
		$user      = BrokerShape::plain( $value['user_canonical'], 500, true );
		$sitemaps  = self::addresses( $value['sitemaps'] );
		$referring = self::addresses( $value['referring'] );
		$rich      = self::rich( $value['rich'] );
		$crawl     = null === $value['last_crawl'] ? null : self::unix( $value['last_crawl'] );
		$link      = self::link( $value['link'] );

		if ( ! self::word( $value['verdict'], self::VERDICTS ) || ! self::word( $value['robots'], self::ROBOTS ) || ! self::word( $value['indexing'], self::INDEXING )
			|| ! self::word( $value['fetch'], self::FETCH ) || ! self::word( $value['crawled_as'], self::CRAWLERS )
			|| ! ( '' === $value['amp'] || self::word( $value['amp'], self::VERDICTS ) )
			|| null === $coverage || null === $google || null === $user || null === $sitemaps || null === $referring || null === $rich || null === $link
			|| ( null !== $value['last_crawl'] && null === $crawl ) ) {
			return null;
		}

		return array(
			'index_status'     => $value['index_status'],
			'verdict'          => $value['verdict'],
			'coverage'         => $coverage,
			'robots'           => $value['robots'],
			'indexing'         => $value['indexing'],
			'fetch'            => $value['fetch'],
			'crawled_as'       => $value['crawled_as'],
			'last_crawl'       => $crawl,
			'google_canonical' => $google,
			'user_canonical'   => $user,
			'sitemaps'         => $sitemaps,
			'referring'        => $referring,
			'amp'              => $value['amp'],
			'rich'             => $rich,
			'link'             => $link,
		);
	}

	/**
	 * The observation of one watched keyword: exactly its six members, found or not found, never an invented figure.
	 *
	 * @param mixed $value The decoded member.
	 * @return array{found: bool, clicks: int|float|null, impressions: int|float|null, ctr: int|float|null, position: int|float|null, notes: list<string>}|null
	 */
	private static function observation( mixed $value ): ?array {
		if ( ! BrokerShape::has_exactly( $value, array( 'found', 'clicks', 'impressions', 'ctr', 'position', 'notes' ) ) || ! is_bool( $value['found'] ) || ! is_array( $value['notes'] ) || ! array_is_list( $value['notes'] ) ) {
			return null;
		}

		if ( ! $value['found'] ) {
			$none = null === $value['clicks'] && null === $value['impressions'] && null === $value['ctr'] && null === $value['position'];

			return $none && ( array( 'no_rows' ) === $value['notes'] || array( 'unmatched_rows' ) === $value['notes'] ) ? array(
				'found'       => false,
				'clicks'      => null,
				'impressions' => null,
				'ctr'         => null,
				'position'    => null,
				'notes'       => $value['notes'],
			) : null;
		}

		$clicks      = BrokerShape::number( $value['clicks'] );
		$impressions = BrokerShape::number( $value['impressions'] );
		$ctr         = BrokerShape::number( $value['ctr'], 1.0 );
		$position    = BrokerShape::number( $value['position'] );

		// The broker never reports a position below 0.000001 for a row it found.
		if ( null === $clicks || null === $impressions || null === $ctr || null === $position || $position < 0.000001 || array() !== $value['notes'] ) {
			return null;
		}

		return array(
			'found'       => true,
			'clicks'      => $clicks,
			'impressions' => $impressions,
			'ctr'         => $ctr,
			'position'    => $position,
			'notes'       => array(),
		);
	}

	/**
	 * The rich results member: {verdict, items}.
	 *
	 * @param mixed $value The decoded member.
	 * @return array{verdict: string, items: int|null}|null
	 */
	private static function rich( mixed $value ): ?array {
		if ( ! BrokerShape::has_exactly( $value, array( 'verdict', 'items' ) ) || ! ( '' === $value['verdict'] || self::word( $value['verdict'], self::VERDICTS ) ) ) {
			return null;
		}

		$items = null === $value['items'] ? null : BrokerShape::whole( $value['items'], 1000 );

		return null !== $value['items'] && null === $items ? null : array(
			'verdict' => $value['verdict'],
			'items'   => $items,
		);
	}

	/**
	 * At most three plain addresses of at most 300 characters.
	 *
	 * @param mixed $value The decoded member.
	 * @return list<string>|null
	 */
	private static function addresses( mixed $value ): ?array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) > 3 ) {
			return null;
		}

		$texts = array();

		foreach ( $value as $one ) {
			$text = BrokerShape::plain( $one, 300 );

			if ( null === $text ) {
				return null;
			}

			$texts[] = $text;
		}

		return $texts;
	}

	/**
	 * The result link: empty, or an https Search Console address of at most 400 characters.
	 *
	 * @param mixed $value The decoded member.
	 */
	private static function link( mixed $value ): ?string {
		if ( ! is_string( $value ) || strlen( $value ) > 400 ) {
			return null;
		}

		return '' === $value || 1 === preg_match( self::LINK, $value ) ? $value : null;
	}

	/**
	 * A Unix time between the years 2000 and 2100.
	 *
	 * @param mixed $value The decoded value.
	 */
	private static function unix( mixed $value ): ?int {
		return is_int( $value ) && $value >= 946684800 && $value <= 4102444800 ? $value : null;
	}

	/**
	 * Whether a value is one of the words.
	 *
	 * @param mixed              $value The value.
	 * @param array<int, string> $words The vocabulary.
	 *
	 * @phpstan-param list<string> $words
	 */
	private static function word( mixed $value, array $words ): bool {
		return is_string( $value ) && in_array( $value, $words, true );
	}
}
