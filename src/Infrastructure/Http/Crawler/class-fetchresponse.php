<?php
/**
 * What came back from one request of the link checker.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\Http\Crawler;

/**
 * A response as plain data, for the link checker only: the status (0 when no answer was received), the few headers it reads (the Location of a redirect,
 * the content type, a Retry-After in whole seconds), the body (already within the cap of the request and used for a robots file only), whether the body was
 * cut at the cap, the address the connection really went to and a fixed word when the request did not end in an answer.
 *
 * The error words are the fixed words of Reason for what the transport can say: timeout, connection_failed, tls_failed, dns_failed, transport_error,
 * unsafe_address, unsupported_transport, unsupported_proxy, pin_failed, external_blocked. A body, a header value or a message of the other server is data and
 * never instructions: nothing prints it and nothing stores it except what a result row keeps (a status, a redirect target that was judged as an address).
 */
final class FetchResponse {

	/**
	 * Creates the response.
	 *
	 * @param int                          $status       The HTTP status, 0 when none arrived.
	 * @param string                       $body         The body, at most the cap of the request.
	 * @param string|null                  $location     The Location header as written, null when there was none.
	 * @param string|null                  $content_type The content type without parameters, null when there was none.
	 * @param int|null                     $retry_after  The Retry-After in seconds, null when there was none or it could not be read.
	 * @param string                       $error        A fixed word when the request did not end in an answer, an empty text otherwise.
	 * @param bool                         $truncated    Whether the body was longer than the cap and was cut.
	 * @param string                       $peer         The address the connection went to, an empty text when there was none.
	 * @param array<string, string[]>|null $headers      The allowlisted response headers (x-robots-tag and link) with EVERY value the server sent, in order, lower-case names; an allowlisted header the server did not send is not in the array. Null when the headers were not read completely (the transfer ended before the answer was complete, a value was malformed or larger than the bound of a value): never read as "the server sent none". Only the diagnostics of the site read it.
	 * @param string                       $headers_note A fixed word for null headers (unavailable, oversize, malformed), an empty text otherwise.
	 */
	public function __construct(
		public readonly int $status,
		public readonly string $body = '',
		public readonly ?string $location = null,
		public readonly ?string $content_type = null,
		public readonly ?int $retry_after = null,
		public readonly string $error = '',
		public readonly bool $truncated = false,
		public readonly string $peer = '',
		public readonly ?array $headers = null,
		public readonly string $headers_note = 'unavailable',
	) {
	}

	/**
	 * A request that ended without an answer.
	 *
	 * @param string $error The fixed word.
	 */
	public static function failed( string $error ): self {
		return new self( 0, '', null, null, null, $error );
	}

	/**
	 * Whether an answer arrived.
	 */
	public function answered(): bool {
		return '' === $this->error && $this->status > 0;
	}
}
