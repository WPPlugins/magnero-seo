<?php
/**
 * What one request to the central Google broker came to: a transport or protocol result, and, only for a good answer, the typed data.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

/**
 * The result word says WHAT HAPPENED to the request, and is never mixed up with the typed state of a report (a pending, failed or stale BrokerOutcome is an OK reply):
 *
 *   OK               a good, checked answer: data is a BrokerStatus or a BrokerOutcome.
 *   REFUSED          nothing was sent: the configuration is not usable, the pinned identity is not the current one, the request does not fit the route, or the authority refused to sign. code says which.
 *   RATE_LIMITED     HTTP 429; retry is the seconds asked for (bounded 1 to 3600, 60 when none was stated).
 *   UNAUTHENTICATED  HTTP 401: the signature, the clock or the key was not accepted (clock skew is the usual cause).
 *   DENIED           HTTP 403: the installation is not active, or the broker refuses the action (installation_not_active, forbidden).
 *   UPGRADE          HTTP 403 plan_upgrade_required: the action is part of a plan this site does not have. Nothing is wrong with the installation, the grant or the Google link, and nothing of them may be cleared on its account;
 *                   the person is shown the plans.
 *   NOT_FOUND        HTTP 404: unknown installation, or no property chosen for the site (google_not_mapped).
 *   CONFLICT         HTTP 409: the broker's state forbids it (google_needs_reconnect, google_not_connected, google_mapping_stale, google_provider_not_granted, google_property_access_removed).
 *   REJECTED         HTTP 422 or another 4xx: the request itself was refused (invalid_date_range, inspection_url_denied, ...).
 *   UNAVAILABLE      the broker or the network could not answer: a failed call, 5xx, an answer that is not a plain JSON envelope, a redirect, or an answer that reaches its size limit.
 *   MALFORMED        a success status whose body is not exactly what the contract says (nothing of it is used).
 *   MISMATCH         a well formed answer of ANOTHER identity or request than the pinned one (another mapping, connection revision, installation, property or query): it is discarded before anything of it is
 *                    returned, and the caller reads the status again before it asks again.
 *
 * code is a stable word (lowercase letters and underscores) and never a message of the broker, a header, a key or a body; retry is seconds, 0 when none; status is the HTTP status, 0 when none was received.
 */
final class BrokerReply {

	public const OK              = 'ok';
	public const REFUSED         = 'refused';
	public const RATE_LIMITED    = 'rate_limited';
	public const UNAUTHENTICATED = 'unauthenticated';
	public const DENIED          = 'denied';
	public const NOT_FOUND       = 'not_found';
	public const UPGRADE         = 'upgrade_required';
	public const CONFLICT        = 'conflict';
	public const REJECTED        = 'rejected';
	public const UNAVAILABLE     = 'unavailable';
	public const MALFORMED       = 'malformed';
	public const MISMATCH        = 'mismatch';

	/**
	 * Creates the reply; use success() or failure().
	 *
	 * @param string                                         $result The result word.
	 * @param string                                         $code   A stable code, or the empty text.
	 * @param int                                            $retry  Seconds to wait before asking again; 0 when none.
	 * @param int                                            $status The HTTP status; 0 when none was received.
	 * @param BrokerStatus|BrokerOutcome|BrokerLinkData|null $data   The checked data of a good answer.
	 */
	private function __construct(
		public readonly string $result,
		public readonly string $code,
		public readonly int $retry,
		public readonly int $status,
		public readonly BrokerStatus|BrokerOutcome|BrokerLinkData|null $data,
	) {
	}

	/**
	 * A good, checked answer.
	 *
	 * @param BrokerStatus|BrokerOutcome|BrokerLinkData $data   The checked data.
	 * @param int                                       $status The HTTP status.
	 */
	public static function success( BrokerStatus|BrokerOutcome|BrokerLinkData $data, int $status ): self {
		return new self( self::OK, '', 0, $status, $data );
	}

	/**
	 * Anything that is not a good answer.
	 *
	 * @param string $result The result word (not OK).
	 * @param string $code   A stable code, or the empty text.
	 * @param int    $retry  Seconds to wait before asking again; 0 when none.
	 * @param int    $status The HTTP status; 0 when none was received.
	 */
	public static function failure( string $result, string $code = '', int $retry = 0, int $status = 0 ): self {
		return new self( $result, 1 === preg_match( '/^[a-z_]{0,48}$/D', $code ) ? $code : '', max( 0, min( 3600, $retry ) ), max( 0, $status ), null );
	}

	/**
	 * Whether the request got a good answer.
	 */
	public function is_ok(): bool {
		return self::OK === $this->result;
	}

	/**
	 * The status of the installation, when that is what the good answer was.
	 */
	public function status_data(): ?BrokerStatus {
		return $this->data instanceof BrokerStatus ? $this->data : null;
	}

	/**
	 * The outcome of a report or tool request, when that is what the good answer was.
	 */
	public function outcome(): ?BrokerOutcome {
		return $this->data instanceof BrokerOutcome ? $this->data : null;
	}

	/**
	 * The checked answer of a connect or account route (BrokerLinkReader), when that is what the good answer was.
	 */
	public function link_data(): ?BrokerLinkData {
		return $this->data instanceof BrokerLinkData ? $this->data : null;
	}
}
