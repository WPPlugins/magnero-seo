<?php
/**
 * One incoming response.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\Http;

/**
 * A response as plain data: the status (0 when none was received), the body (already within the cap), the few headers the product reads
 * (lower-case names) and a fixed error code when the request did not end in a usable answer. A body is data, never instructions, and is
 * never printed.
 */
final class Response {

	/**
	 * The request was refused before it was sent (the address or the method is not on the allowlist).
	 */
	public const BLOCKED = 'blocked';

	/**
	 * No answer arrived: the connection, the certificate or the time failed.
	 */
	public const TRANSPORT = 'transport';

	/**
	 * The server answered with a redirect, which is never followed.
	 */
	public const REDIRECT = 'redirect';

	/**
	 * The body is larger than the cap.
	 */
	public const TOO_LARGE = 'too_large';

	/**
	 * Creates the response.
	 *
	 * @param int                   $status  The HTTP status, 0 when none arrived.
	 * @param string                $body    The body.
	 * @param array<string, string> $headers The lower-case header names with their values.
	 * @param string                $error   One of the codes above, an empty text when the request ended in an answer.
	 */
	public function __construct(
		public readonly int $status,
		public readonly string $body = '',
		public readonly array $headers = array(),
		public readonly string $error = '',
	) {
	}

	/**
	 * A failure without an answer.
	 *
	 * @param string $error One of the codes above.
	 */
	public static function failed( string $error ): self {
		return new self( 0, '', array(), $error );
	}

	/**
	 * Whether an answer arrived with a 2xx status.
	 */
	public function ok(): bool {
		return '' === $this->error && $this->status >= 200 && $this->status < 300;
	}

	/**
	 * The body as a JSON object or list, null when it is empty, not JSON or deeper than the product reads.
	 *
	 * @return array<array-key, mixed>|null
	 */
	public function json(): ?array {
		$data = json_decode( $this->body, true, 12 );

		return is_array( $data ) ? $data : null;
	}
}
