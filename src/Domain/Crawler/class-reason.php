<?php
/**
 * The fixed words of the link checker: the categories of a result and the reasons behind them.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Crawler;

/**
 * Every outcome of a check is one category and one reason, both fixed words (lower case letters, digits and underscores), so that a screen, a tool and a
 * stored row never carry a message of another server, a body or any text that came from outside.
 *
 * The categories keep apart what must never be mixed:
 *
 *  - OK: the address answered with a 2xx status.
 *  - REDIRECT: the address redirects (at most five hops, each judged on its own) and the chain ends with a 2xx answer. The chain and the final address are
 *    kept next to the word.
 *  - BROKEN: the address (or the end of its redirect chain) answered 404 or 410. Only this category is called broken.
 *  - RESTRICTED: the server refuses this kind of visitor (401, 403, or another 4xx that is not a missing page): the page may be fine for a person.
 *  - THROTTLED: the server asked to slow down (429).
 *  - UNAVAILABLE: no usable answer: a server error (5xx), a connection or name problem, a certificate problem, a timeout. Never reported as broken.
 *  - NOT_CHECKED: nothing was asked of the other server, or nothing it said is trusted: the robots file does not allow it or could not be used, the
 *    address or a redirect target is not safe, the redirect chain is a loop or too long, or the checker cannot make a safe request on this server. Never
 *    reported as broken.
 */
final class Reason {

	public const OK          = 'ok';
	public const REDIRECT    = 'redirect';
	public const BROKEN      = 'broken';
	public const RESTRICTED  = 'restricted';
	public const THROTTLED   = 'throttled';
	public const UNAVAILABLE = 'unavailable';
	public const NOT_CHECKED = 'not_checked';

	/**
	 * The categories, in the order a screen lists them.
	 */
	public const CATEGORIES = array( self::BROKEN, self::UNAVAILABLE, self::RESTRICTED, self::THROTTLED, self::NOT_CHECKED, self::REDIRECT, self::OK );

	// Reasons of OK, REDIRECT and BROKEN.
	public const REASON_OK         = 'ok';
	public const REASON_REDIRECTED = 'redirected';
	public const REASON_NOT_FOUND  = 'not_found';
	public const REASON_GONE       = 'gone';

	// Reasons of RESTRICTED and THROTTLED.
	public const REASON_UNAUTHORIZED = 'unauthorized';
	public const REASON_FORBIDDEN    = 'forbidden';
	public const REASON_CLIENT_ERROR = 'client_error';
	public const REASON_RATE_LIMITED = 'rate_limited';

	// Reasons of UNAVAILABLE.
	public const REASON_SERVER_ERROR      = 'server_error';
	public const REASON_TIMEOUT           = 'timeout';
	public const REASON_CONNECTION_FAILED = 'connection_failed';
	public const REASON_TLS_FAILED        = 'tls_failed';
	public const REASON_DNS_FAILED        = 'dns_failed';
	public const REASON_TRANSPORT_ERROR   = 'transport_error';

	// Reasons of NOT_CHECKED about the address.
	public const REASON_INVALID_URL        = 'invalid_url';
	public const REASON_UNSUPPORTED_SCHEME = 'unsupported_scheme';
	public const REASON_UNSUPPORTED_PORT   = 'unsupported_port';
	public const REASON_UNSUPPORTED_IDN    = 'unsupported_idn';
	public const REASON_UNSAFE_ADDRESS     = 'unsafe_address';
	public const REASON_LOCAL_ONLY         = 'local_only';
	public const REASON_SENSITIVE_QUERY    = 'sensitive_query';

	// Reasons of NOT_CHECKED about the redirect chain.
	public const REASON_UNSAFE_REDIRECT    = 'unsafe_redirect';
	public const REASON_REDIRECT_LOOP      = 'redirect_loop';
	public const REASON_TOO_MANY_REDIRECTS = 'too_many_redirects';
	public const REASON_REDIRECT_INVALID   = 'redirect_invalid';

	// Reasons of NOT_CHECKED about the robots file.
	public const REASON_ROBOTS_DISALLOWED  = 'robots_disallowed';
	public const REASON_ROBOTS_UNREACHABLE = 'robots_unreachable';
	public const REASON_ROBOTS_DENIED      = 'robots_denied';
	public const REASON_ROBOTS_THROTTLED   = 'robots_throttled';
	public const REASON_ROBOTS_TOO_LARGE   = 'robots_too_large';
	public const REASON_ROBOTS_INCOMPLETE  = 'robots_incomplete';
	public const REASON_ROBOTS_REDIRECT    = 'robots_redirect';

	// Reasons of NOT_CHECKED about the server the checker runs on.
	public const REASON_UNSUPPORTED_TRANSPORT = 'unsupported_transport';
	public const REASON_UNSUPPORTED_PROXY     = 'unsupported_proxy';
	public const REASON_PIN_FAILED            = 'pin_failed';
	public const REASON_EXTERNAL_BLOCKED      = 'external_blocked';

	/**
	 * Whether a word is a fixed word of the stored form: lower case letters, digits and underscores, one to forty characters.
	 *
	 * @param mixed $word The value.
	 */
	public static function is_word( mixed $word ): bool {
		return is_string( $word ) && 1 === preg_match( '/\A[a-z0-9_]{1,40}\z/D', $word );
	}

	/**
	 * Whether a word is a category.
	 *
	 * @param mixed $word The value.
	 */
	public static function is_category( mixed $word ): bool {
		return is_string( $word ) && in_array( $word, self::CATEGORIES, true );
	}

	/**
	 * Whether a result of this category and reason is a failure that may pass, so that the check is tried again later (with the backoff) and is not final.
	 * A throttled answer, a server error, a timeout and a connection, name or transport problem are; so is a robots file that could not be fetched.
	 *
	 * @param string $category The category.
	 * @param string $reason   The reason.
	 */
	public static function is_retryable( string $category, string $reason ): bool {
		if ( self::THROTTLED === $category || self::UNAVAILABLE === $category ) {
			return true;
		}

		return self::NOT_CHECKED === $category && in_array( $reason, array( self::REASON_ROBOTS_UNREACHABLE, self::REASON_ROBOTS_THROTTLED ), true );
	}

	/**
	 * Whether the address of a result of this category may be offered to the redirect action: only an address that really answered "missing".
	 *
	 * @param string $category The category.
	 */
	public static function is_broken( string $category ): bool {
		return self::BROKEN === $category;
	}
}
