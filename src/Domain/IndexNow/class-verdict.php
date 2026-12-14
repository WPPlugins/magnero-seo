<?php
/**
 * What an answer of the IndexNow endpoint means for the batch that was sent.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\IndexNow;

/**
 * The classification of one answer (or of the lack of one) into what the queue does next, with a fixed word that says why. The statuses are the
 * documented ones of the IndexNow endpoint:
 *
 *  - 200: the URLs were received. That is all it says: nothing is said about crawling or indexing, and the product never claims either.
 *  - 202: received, and the key is checked later (the key file must be reachable). Recorded apart from 200.
 *  - 400: the request was malformed. The batch is given up (the same body would fail again) and counted.
 *  - 403: the key is not valid for the host. Sending is halted until a person acts (a new key, a reachable key file); the pages stay queued.
 *  - 422: the URLs do not belong to the host or the scheme is wrong. Sending is halted for the same reason.
 *  - 429, 408, any 5xx, no answer (the connection, the certificate, the time), a redirect or an answer that was too large: a failure that may pass,
 *    tried again after a growing wait (Backoff).
 *  - any other status (including a 2xx the documentation does not list): the batch is given up and counted; guessing that it worked would invent
 *    a result.
 *  - a request the product's own allowlist refused: sending is halted, because every further try would be refused the same way.
 *
 * Pure: the status, the code of a failed transport and a Retry-After in seconds go in, nothing else.
 */
final class Verdict {

	/**
	 * What the queue does next.
	 */
	public const RECEIVED  = 'received';
	public const VERIFYING = 'verifying';
	public const RETRY     = 'retry';
	public const DROP      = 'drop';
	public const HALT      = 'halt';

	/**
	 * Creates the verdict; classify() is the way in.
	 *
	 * @param string   $kind        One of the constants above.
	 * @param string   $code        The fixed word that says why.
	 * @param int      $status      The HTTP status, 0 when none arrived.
	 * @param int|null $retry_after The seconds the service asked to wait, null for none.
	 */
	private function __construct( public readonly string $kind, public readonly string $code, public readonly int $status, public readonly ?int $retry_after ) {
	}

	/**
	 * Classifies an answer.
	 *
	 * @param int      $status      The HTTP status, 0 when none arrived.
	 * @param string   $error       The code of a failed transport ('blocked', 'transport', 'redirect', 'too_large'), an empty text when an answer arrived.
	 * @param int|null $retry_after The Retry-After header in seconds, null when there is none.
	 */
	public static function classify( int $status, string $error, ?int $retry_after = null ): self {
		if ( '' !== $error ) {
			return match ( $error ) {
				'blocked' => new self( self::HALT, 'request_blocked', 0, null ),
				'redirect' => new self( self::RETRY, 'redirect', 0, null ),
				'too_large' => new self( self::RETRY, 'answer_too_large', 0, null ),
				default => new self( self::RETRY, 'transport', 0, null ),
			};
		}

		return match ( true ) {
			200 === $status => new self( self::RECEIVED, 'received', $status, null ),
			202 === $status => new self( self::VERIFYING, 'verification_pending', $status, null ),
			429 === $status => new self( self::RETRY, 'rate_limited', $status, $retry_after ),
			408 === $status => new self( self::RETRY, 'timeout', $status, $retry_after ),
			$status >= 500 && $status <= 599 => new self( self::RETRY, 'server_error', $status, $retry_after ),
			400 === $status => new self( self::DROP, 'invalid_payload', $status, null ),
			403 === $status => new self( self::HALT, 'key_rejected', $status, null ),
			422 === $status => new self( self::HALT, 'host_rejected', $status, null ),
			default => new self( self::DROP, 'unexpected_status', max( 0, min( 999, $status ) ), null ),
		};
	}

	/**
	 * The verdict of a batch that was refused before anything was sent (a body that cannot be written, one over the limits): it is given up, since
	 * sending the same list again would be refused the same way.
	 *
	 * @param string $code The fixed word that says why.
	 */
	public static function not_sent( string $code ): self {
		return new self( self::DROP, 1 === preg_match( '/\A[a-z0-9_]{1,40}\z/', $code ) ? $code : 'payload_refused', 0, null );
	}

	/**
	 * The verdict of a problem that stops the sending until a person acts (the key file is missing, says something else, redirects).
	 *
	 * @param string $code The fixed word that says why.
	 */
	public static function halted( string $code ): self {
		return new self( self::HALT, 1 === preg_match( '/\A[a-z0-9_]{1,40}\z/', $code ) ? $code : 'halted', 0, null );
	}

	/**
	 * The verdict of a problem that may pass by itself (nothing could be reached): the batch is tried again after the backoff.
	 *
	 * @param string $code The fixed word that says why.
	 */
	public static function retry_later( string $code ): self {
		return new self( self::RETRY, 1 === preg_match( '/\A[a-z0-9_]{1,40}\z/', $code ) ? $code : 'retry', 0, null );
	}

	/**
	 * Whether the service took the URLs (200 or 202).
	 */
	public function took(): bool {
		return self::RECEIVED === $this->kind || self::VERIFYING === $this->kind;
	}
}
