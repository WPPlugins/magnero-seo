<?php
/**
 * The strict, pure reading of what the central Google broker answered: HTTP result, envelope, status and the frame every report or tool outcome shares.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

use JsonException;

/**
 * Functions over the status line, the Retry-After header and the body text: no WordPress call, no storage, no network, no secret. Nothing of a body is returned except through a checked value
 * (BrokerStatus, BrokerOutcome) or a stable code word; the text of an error message of the broker, a header and the body are never kept, logged or passed on.
 *
 * The envelope is exactly {"data": {...}} for a success and {"error": {"code": ..., ...}} for a refusal, a JSON object nested at most MAX_DEPTH levels (the deepest legitimate member, a report row's key list, is
 * five levels down), read from a text that the transport already refused when it reached the answer limit of the route. The members of every object that is read are exactly those of the contract: the report
 * and tool answers as of the broker source checkpoint 885505e, the status as the accepted status scope change (task_a7e9d306f87c, API checkpoint 87cc98f: five members, with the account and product of the authenticated installation). A missing
 * or an additional member is a malformed answer, nothing is repaired or defaulted, so a broker that still answers the earlier status (three members, no scope) is refused as malformed/invalid_status, and a
 * later additive change of the broker has to come with a new reading here.
 *
 * The frame (frame()) is what a report and a tool answer share, and where the provenance is compared with the pinned binding, for all four states (pending and failed included), before the provider, the times, the
 * failure code, the echo of the query or request and the result are looked at: an answer of another identity never gets as far as having a state of its own.
 */
final class BrokerReader {

	/**
	 * Deepest nesting a body may have.
	 */
	public const MAX_DEPTH = 6;

	/**
	 * Most seconds a Retry-After header may ask for.
	 */
	public const MAX_RETRY = 3600;

	/**
	 * Seconds to wait after a 429 that stated none.
	 */
	public const DEFAULT_RETRY = 60;

	/**
	 * How far ahead of the local clock the time of a stored result may be before the answer is refused (seconds): clock skew, not a result from the future.
	 */
	public const SKEW = 300;

	private const REPORT_KEYS = array( 'status', 'provider', 'provenance', 'query', 'rows', 'truncated', 'total', 'notes', 'fetched_at', 'fresh_until', 'failure_code' );
	private const TOOL_KEYS   = array( 'operation_id', 'kind', 'status', 'provenance', 'request', 'result', 'fetched_at', 'fresh_until', 'failure_code', 'retry_after_seconds' );
	private const STATES      = array( BrokerOutcome::PENDING, BrokerOutcome::READY, BrokerOutcome::STALE, BrokerOutcome::FAILED );

	/**
	 * The stable code of the one terminal refusal of an observation: the stored operation is too old to be looked at (HTTP 410).
	 */
	public const EXPIRED = 'operation_expired';

	/**
	 * The stable code of the refusal of an action that is not part of the plan of this site (HTTP 403).
	 */
	public const PLAN_REQUIRED = 'plan_upgrade_required';

	/**
	 * The stable code of a spent budget and, as its reason, the keyword limit of the plan.
	 */
	public const BUDGET        = 'budget_exhausted';
	public const KEYWORD_LIMIT = 'keyword_limit';

	/**
	 * What a status other than a success of the observation route came to: everything error() says, except that HTTP 410 is accepted only as the terminal EXPIRED code (REJECTED, no retry, no wait) and any other
	 * 410 body is an unexpected error. The caller ends the operation on EXPIRED: no automatic restart, no new start and no Google retry follows from it. Every other code and status is read as error() reads it
	 * and, unknown, is not retried.
	 *
	 * @param int    $status The HTTP status.
	 * @param string $text   The body (only its error code is read).
	 * @param string $retry  The Retry-After header (seconds), or the empty text.
	 */
	public static function observe_error( int $status, string $text, string $retry ): BrokerReply {
		if ( 410 !== $status ) {
			return self::error( $status, $text, $retry );
		}

		return BrokerReply::failure( BrokerReply::REJECTED, self::error_code( $text ) === self::EXPIRED ? self::EXPIRED : 'unexpected_error', 0, $status );
	}

	/**
	 * What a status other than a success came to.
	 *
	 * @param int    $status The HTTP status.
	 * @param string $text   The body (only its error code is read).
	 * @param string $retry  The Retry-After header (seconds), or the empty text.
	 */
	public static function error( int $status, string $text, string $retry ): BrokerReply {
		$seconds = 1 === preg_match( '/^[0-9]{1,5}$/D', $retry ) ? max( 1, min( self::MAX_RETRY, (int) $retry ) ) : 0;
		$stated  = self::error_code( $text );
		$result  = match ( true ) {
			429 === $status => BrokerReply::RATE_LIMITED,
			401 === $status => BrokerReply::UNAUTHENTICATED,
			403 === $status && self::PLAN_REQUIRED === $stated => BrokerReply::UPGRADE,
			403 === $status => BrokerReply::DENIED,
			404 === $status => BrokerReply::NOT_FOUND,
			409 === $status => BrokerReply::CONFLICT,
			$status >= 400 && $status < 500 => BrokerReply::REJECTED,
			default => BrokerReply::UNAVAILABLE,
		};

		if ( $status >= 300 && $status < 400 ) {
			$code = 'redirect_refused';
		} else {
			// A spent budget that the broker says is the plan's keyword limit is its own code: it is not a wait, a retry changes nothing.
			$code = self::BUDGET === $stated && self::KEYWORD_LIMIT === self::error_reason( $text ) ? self::KEYWORD_LIMIT : $stated;
		}

		$waits = BrokerReply::RATE_LIMITED === $result && self::KEYWORD_LIMIT !== $code;

		return BrokerReply::failure( $result, $code, $waits && 0 === $seconds ? self::DEFAULT_RETRY : ( self::KEYWORD_LIMIT === $code ? 0 : $seconds ), $status );
	}

	/**
	 * The "data" member of a success envelope; null for anything that is not exactly {"data": {...}}.
	 *
	 * @param string $text The body.
	 * @return array<array-key, mixed>|null
	 */
	public static function envelope( string $text ): ?array {
		try {
			$json = json_decode( $text, true, self::MAX_DEPTH, JSON_THROW_ON_ERROR );
		} catch ( JsonException ) {
			return null;
		}

		return BrokerShape::has_exactly( $json, array( 'data' ) ) && BrokerShape::is_map( $json['data'] ) ? $json['data'] : null;
	}

	/**
	 * Reads the answer to the status request (HTTP 200 only). The installation the answer states must be the one the request was made for (another one is a MISMATCH, before anything else is looked at); then the
	 * five members are read by BrokerStatus::from_data(), the account and product among them. Those two ids become the scope of the bindings made from the returned status and are read from no other answer. An
	 * answer of the earlier status contract, without them, is malformed/invalid_status.
	 *
	 * @param int                $http         The HTTP status (2xx).
	 * @param string             $text         The body.
	 * @param BrokerInstallation $installation The installation the request was made for.
	 */
	public static function status( int $http, string $text, BrokerInstallation $installation ): BrokerReply {
		if ( 200 !== $http ) {
			return BrokerReply::failure( BrokerReply::MALFORMED, 'unexpected_status', 0, $http );
		}

		$data = self::envelope( $text );

		if ( null === $data ) {
			return BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_envelope', 0, $http );
		}

		$stated = BrokerShape::uuid( $data['installation_id'] ?? null );

		if ( null !== $stated && $stated !== $installation->installation_id ) {
			return BrokerReply::failure( BrokerReply::MISMATCH, 'installation_mismatch', 0, $http );
		}

		$status = BrokerStatus::from_data( $data, $installation );

		return null === $status ? BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_status', 0, $http ) : BrokerReply::success( $status, $http );
	}

	/**
	 * The frame every report and tool answer shares, checked in this order: the exact members of the object; the state, and that HTTP 202 is the pending state and only that; the provenance, which must be
	 * exactly the pinned binding (installation, account, product, mapping, connection and revision: all six, with no member left out and none learned from the answer; the binding was made from a status, never from this
	 * payload) or the whole answer is a MISMATCH; the provider (report) or kind (tool); the times, which the broker states for ready and stale and for no other state; the failure code, which the broker states for
	 * failed and for no other state; the seconds to wait (tools only).
	 *
	 * @param int                     $http    The HTTP status (200 or 202).
	 * @param array<array-key, mixed> $data    The "data" member.
	 * @param string                  $kind    BrokerOutcome::REPORT, INSPECTION or WATCH (the tool shape has the operation id, a lowercase UUID in every state, as its first member; a report has none).
	 * @param BrokerBinding           $binding The pinned target.
	 * @param int                     $now     Unix time of the request.
	 * @return BrokerReply|array{state: string, provenance: BrokerProvenance, fetched_at: int|null, fresh_until: int|null, failure: string, retry_after: int|null, operation: string|null} A reply for anything that is not a good frame.
	 */
	public static function frame( int $http, array $data, string $kind, BrokerBinding $binding, int $now ): BrokerReply|array {
		$report = BrokerOutcome::REPORT === $kind;

		if ( 200 !== $http && 202 !== $http ) {
			return BrokerReply::failure( BrokerReply::MALFORMED, 'unexpected_status', 0, $http );
		}

		if ( ! BrokerShape::has_exactly( $data, $report ? self::REPORT_KEYS : self::TOOL_KEYS ) ) {
			return BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_shape', 0, $http );
		}

		$state = $data['status'];

		if ( ! is_string( $state ) || ! in_array( $state, self::STATES, true ) || ( 202 === $http ) !== ( BrokerOutcome::PENDING === $state ) ) {
			return BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_state', 0, $http );
		}

		$provenance = BrokerProvenance::from_array( $data['provenance'] );

		if ( null === $provenance ) {
			return BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_provenance', 0, $http );
		}

		if ( ! $binding->accepts( $provenance ) ) {
			return BrokerReply::failure( BrokerReply::MISMATCH, 'provenance_mismatch', 0, $http );
		}

		if ( $report && ( ! is_string( $data['provider'] ) || ! BrokerProvider::is_known( $data['provider'] ) ) ) {
			return BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_provider', 0, $http );
		}

		if ( ( $report && $data['provider'] !== $binding->provider ) || ( ! $report && $data['kind'] !== $kind ) ) {
			return BrokerReply::failure( BrokerReply::MISMATCH, $report ? 'provider_mismatch' : 'kind_mismatch', 0, $http );
		}

		$operation = $report ? null : BrokerShape::uuid( $data['operation_id'] );

		if ( ! $report && null === $operation ) {
			return BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_operation_id', 0, $http );
		}

		$has     = BrokerOutcome::READY === $state || BrokerOutcome::STALE === $state;
		$fetched = BrokerShape::time( $data['fetched_at'] );
		$fresh   = BrokerShape::time( $data['fresh_until'] );

		if ( $has ? ( null === $fetched || null === $fresh || $fresh < $fetched || $fetched > $now + self::SKEW ) : ( null !== $data['fetched_at'] || null !== $data['fresh_until'] ) ) {
			return BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_times', 0, $http );
		}

		$failed  = BrokerOutcome::FAILED === $state;
		$failure = BrokerShape::failure_code( $data['failure_code'] );

		if ( $failed ? null === $failure : null !== $data['failure_code'] ) {
			return BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_failure', 0, $http );
		}

		$retry = null;

		if ( ! $report ) {
			$raw   = $data['retry_after_seconds'];
			$retry = null === $raw ? null : BrokerShape::whole( $raw, 86400 );

			if ( $failed ? ( null !== $raw && null === $retry ) : null !== $raw ) {
				return BrokerReply::failure( BrokerReply::MALFORMED, 'invalid_retry', 0, $http );
			}
		}

		return array(
			'state'       => $state,
			'provenance'  => $provenance,
			'fetched_at'  => $has ? $fetched : null,
			'fresh_until' => $has ? $fresh : null,
			'failure'     => $failed ? (string) $failure : '',
			'retry_after' => $retry,
			'operation'   => $operation,
		);
	}

	/**
	 * The error code of a refusal body ({"error": {"code": "..."}}); the empty text for anything else. The message and every other member are ignored and never kept.
	 *
	 * @param string $text The body.
	 */
	private static function error_code( string $text ): string {
		try {
			$json = json_decode( $text, true, self::MAX_DEPTH, JSON_THROW_ON_ERROR );
		} catch ( JsonException ) {
			return '';
		}

		if ( ! BrokerShape::is_map( $json ) || ! BrokerShape::is_map( $json['error'] ?? null ) ) {
			return '';
		}

		return BrokerShape::code( $json['error']['code'] ?? null ) ?? '';
	}

	/**
	 * The optional stable reason word of an error body ({"error": {"code": ..., "reason": ...}}); the empty text when there is none or it is not a plain code.
	 *
	 * @param string $text The body.
	 */
	private static function error_reason( string $text ): string {
		try {
			$json = json_decode( $text, true, self::MAX_DEPTH, JSON_THROW_ON_ERROR );
		} catch ( JsonException ) {
			return '';
		}

		if ( ! BrokerShape::is_map( $json ) || ! BrokerShape::is_map( $json['error'] ?? null ) ) {
			return '';
		}

		return BrokerShape::code( $json['error']['reason'] ?? null ) ?? '';
	}
}
