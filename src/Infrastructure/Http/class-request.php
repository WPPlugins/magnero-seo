<?php
/**
 * One outgoing request.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\Http;

/**
 * An outgoing request as plain data. Nothing here sends anything or judges the address: the guarded transport does. The timeout and the
 * response cap are clamped, so no caller can ask for an unbounded wait or an unbounded body.
 */
final class Request {

	/**
	 * Longest wait for an answer, in seconds.
	 */
	public const MAX_TIMEOUT = 20;

	/**
	 * Largest response body that is ever read, in bytes.
	 */
	public const MAX_BYTES = 1048576;

	/**
	 * Seconds to wait for an answer, from 1 to MAX_TIMEOUT.
	 *
	 * @var int
	 */
	public readonly int $timeout;

	/**
	 * Largest response body to accept, in bytes, from 1024 to MAX_BYTES.
	 *
	 * @var int
	 */
	public readonly int $max_bytes;

	/**
	 * Creates the request.
	 *
	 * @param string                $method    GET or POST.
	 * @param string                $url       The absolute address.
	 * @param array<string, string> $headers   The headers, name to value.
	 * @param string                $body      The body of a POST, already encoded.
	 * @param int                   $timeout   Seconds to wait.
	 * @param int                   $max_bytes Largest body to accept.
	 */
	public function __construct(
		public readonly string $method,
		public readonly string $url,
		public readonly array $headers = array(),
		public readonly string $body = '',
		int $timeout = 10,
		int $max_bytes = self::MAX_BYTES,
	) {
		$this->timeout   = max( 1, min( self::MAX_TIMEOUT, $timeout ) );
		$this->max_bytes = max( 1024, min( self::MAX_BYTES, $max_bytes ) );
	}

	/**
	 * A POST with a form body.
	 *
	 * @param string                $url     The absolute address.
	 * @param array<string, string> $fields  The form fields.
	 * @param array<string, string> $headers More headers.
	 */
	public static function form( string $url, array $fields, array $headers = array() ): self {
		return new self( 'POST', $url, array_merge( $headers, array( 'Content-Type' => 'application/x-www-form-urlencoded' ) ), http_build_query( $fields, '', '&', PHP_QUERY_RFC3986 ) );
	}

	/**
	 * A POST with a JSON body.
	 *
	 * @param string                $url     The absolute address.
	 * @param array<string, mixed>  $payload The document.
	 * @param array<string, string> $headers More headers.
	 */
	public static function json( string $url, array $payload, array $headers = array() ): self {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure writer of an outgoing body (no WordPress call here); wp_json_encode() retries a failed encoding on a sanitised copy, which would send something other than what was given, while this must fail closed (an empty body is refused by the API).
		$body = json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

		return new self( 'POST', $url, array_merge( $headers, array( 'Content-Type' => 'application/json' ) ), is_string( $body ) ? $body : '' );
	}
}
