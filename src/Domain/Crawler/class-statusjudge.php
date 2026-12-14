<?php
/**
 * Turns what a server answered into the category and reason of a result.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Crawler;

/**
 * The rules of the status engine, in one pure place:
 *
 *  - 2xx is fine. 404 and 410 are broken, and only those. 401 and 403 are restricted (the server refuses this visitor; a person may well see the page) and
 *    so is any other 4xx that is not a missing page. 429 is throttled. A 408, a 5xx and every error without an answer (a refused connection, a name that
 *    does not resolve, a certificate that does not verify, a timeout) is unavailable: nothing is claimed about the page. An address the checker refuses to
 *    ask about, or an answer it does not trust, is "not checked".
 *  - HEAD comes first; GET is used only when the server says it does not support HEAD (405 or 501), never as a general second try after another status
 *    (a 403 to a HEAD is a 403, not a reason to ask again with a body).
 *  - A redirect (301, 302, 303, 307, 308) is followed one hop at a time: the Location is resolved against the address that answered, judged like any
 *    address (never a private one, never a secret query), must not be an address of the chain already, and the chain has at most Limits::HOPS redirects.
 *    A Location that cannot be used makes the result "not checked" with its own word; a loop and a chain that is too long have theirs.
 *
 * Pure: no network.
 */
final class StatusJudge {

	/**
	 * The statuses that are redirects the checker follows.
	 */
	private const REDIRECTS = array( 301, 302, 303, 307, 308 );

	/**
	 * The category and reason of a final answer (one that is not a redirect the checker follows).
	 *
	 * @param int $status The HTTP status.
	 * @return array{category: string, reason: string}
	 */
	public static function classify( int $status ): array {
		if ( $status >= 200 && $status < 300 ) {
			return self::pair( Reason::OK, Reason::REASON_OK );
		}

		return match ( true ) {
			404 === $status => self::pair( Reason::BROKEN, Reason::REASON_NOT_FOUND ),
			410 === $status => self::pair( Reason::BROKEN, Reason::REASON_GONE ),
			401 === $status => self::pair( Reason::RESTRICTED, Reason::REASON_UNAUTHORIZED ),
			403 === $status => self::pair( Reason::RESTRICTED, Reason::REASON_FORBIDDEN ),
			408 === $status => self::pair( Reason::UNAVAILABLE, Reason::REASON_TIMEOUT ),
			429 === $status => self::pair( Reason::THROTTLED, Reason::REASON_RATE_LIMITED ),
			$status >= 400 && $status < 500 => self::pair( Reason::RESTRICTED, Reason::REASON_CLIENT_ERROR ),
			$status >= 500 && $status < 600 => self::pair( Reason::UNAVAILABLE, Reason::REASON_SERVER_ERROR ),
			$status >= 300 && $status < 400 => self::pair( Reason::NOT_CHECKED, Reason::REASON_REDIRECT_INVALID ),
			default => self::pair( Reason::UNAVAILABLE, Reason::REASON_TRANSPORT_ERROR ),
		};
	}

	/**
	 * The category and reason of a request that ended without an answer, from the fixed word of the transport.
	 *
	 * @param string $error The word (see FetchResponse).
	 * @return array{category: string, reason: string}
	 */
	public static function from_error( string $error ): array {
		return match ( $error ) {
			Reason::REASON_TIMEOUT, Reason::REASON_CONNECTION_FAILED, Reason::REASON_TLS_FAILED, Reason::REASON_DNS_FAILED, Reason::REASON_TRANSPORT_ERROR => self::pair( Reason::UNAVAILABLE, $error ),
			Reason::REASON_UNSAFE_ADDRESS, Reason::REASON_UNSUPPORTED_TRANSPORT, Reason::REASON_UNSUPPORTED_PROXY, Reason::REASON_PIN_FAILED, Reason::REASON_EXTERNAL_BLOCKED => self::pair( Reason::NOT_CHECKED, $error ),
			default => self::pair( Reason::UNAVAILABLE, Reason::REASON_TRANSPORT_ERROR ),
		};
	}

	/**
	 * Whether a status is a redirect the checker follows.
	 *
	 * @param int $status The HTTP status.
	 */
	public static function is_redirect( int $status ): bool {
		return in_array( $status, self::REDIRECTS, true );
	}

	/**
	 * Whether the answer to a HEAD request says the server does not support HEAD, so that one GET may be made (only those two statuses do).
	 *
	 * @param int $status The HTTP status.
	 */
	public static function needs_get( int $status ): bool {
		return 405 === $status || 501 === $status;
	}

	/**
	 * The next address of a redirect chain, or the reason it cannot be followed.
	 *
	 * @param string                                    $location The Location header as the server wrote it.
	 * @param Target                                    $current  The address that answered.
	 * @param list<array{0: int, 1: string, 2: string}> $hops     The requests of the chain so far, the one that just answered included: its status, its address (for display) and its key.
	 * @param int                                       $max      The most redirects a chain may have (Limits::HOPS for a status check, Limits::ROBOTS_REDIRECTS for a robots file).
	 * @return Target|string The address to ask next, or the fixed word of Reason: redirect_invalid, unsafe_redirect, redirect_loop, too_many_redirects.
	 */
	public static function next_hop( string $location, Target $current, array $hops, int $max = Limits::HOPS ): Target|string {
		$location = trim( $location );

		if ( '' === $location || strlen( $location ) > Limits::URL_BYTES || 1 === preg_match( '/[\x00-\x20\x7f]/', $location ) ) {
			return Reason::REASON_REDIRECT_INVALID;
		}

		$next = Target::resolve( $location, $current );

		if ( is_string( $next ) ) {
			return in_array( $next, array( Reason::REASON_UNSUPPORTED_SCHEME, Reason::REASON_UNSUPPORTED_PORT ), true ) ? Reason::REASON_UNSAFE_REDIRECT : Reason::REASON_REDIRECT_INVALID;
		}

		if ( '' !== LinkCandidates::refusal( $next ) ) {
			return Reason::REASON_UNSAFE_REDIRECT;
		}

		foreach ( $hops as $hop ) {
			if ( $hop[2] === $next->key() ) {
				return Reason::REASON_REDIRECT_LOOP;
			}
		}

		return count( $hops ) > $max ? Reason::REASON_TOO_MANY_REDIRECTS : $next;
	}

	/**
	 * A category and a reason as one value.
	 *
	 * @param string $category The category.
	 * @param string $reason   The reason.
	 * @return array{category: string, reason: string}
	 */
	private static function pair( string $category, string $reason ): array {
		return array(
			'category' => $category,
			'reason'   => $reason,
		);
	}
}
