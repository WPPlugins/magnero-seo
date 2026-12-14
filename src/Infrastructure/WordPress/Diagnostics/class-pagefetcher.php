<?php
/**
 * The one adapter between the diagnostics and the pinned fetcher of the link checker.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Diagnostics;

use MagneroSEO\Domain\Crawler\Target;
use MagneroSEO\Infrastructure\Http\Crawler\Fetch;
use MagneroSEO\Infrastructure\Http\Crawler\Fetcher;

/**
 * The diagnostics make EVERY request through the safe fetcher of the link checker (PLT-08): the name is resolved by the bounded resolver of the checker and every address of the
 * answer is judged (one private, local or reserved address refuses the whole name), the connection is pinned to one judged address, the certificate is verified for the name, no
 * proxy, no cookie, no credential and no redirect is followed by the transport (a redirect comes back as an answer, and the caller judges the next hop), and the body is cut at its
 * bound and marked. A server that cannot make such a request (no cURL transport, a proxy, a private or local address such as a development site) answers with a fixed word and
 * nothing is sent: there is no fallback to another way of asking and no address is ever allowed because it is "the site's own".
 *
 * This class is the only place of the diagnostics that knows the shape of the answer of the fetcher. It turns it into plain data, so that everything above it reads one array:
 * ok, the fixed word of a failure, the status, the body (never kept by the callers beyond their own parse), the content type, the Location, whether the body was cut, the
 * Retry-After, and the allowlisted response headers with the word that says why they could not be read, when they could not.
 */
final class PageFetcher {

	public const PAGE     = 'page';
	public const DOCUMENT = 'document';
	public const ROBOTS   = 'robots';

	/**
	 * The address of the transport probe: nothing is asked of it, it only lets the transport say what it cannot do.
	 */
	private const PROBE = 'https://www.example.com/';

	/**
	 * Creates the adapter.
	 *
	 * @param Fetcher $fetcher The safe fetcher.
	 */
	public function __construct( private readonly Fetcher $fetcher ) {
	}

	/**
	 * Why this server cannot make a safe request at all, an empty text when it can. Nothing is sent to find out.
	 */
	public function unsupported(): string {
		$probe = Target::parse( self::PROBE );

		return is_string( $probe ) ? 'unsupported_transport' : $this->fetcher->unsupported( Fetch::head( $probe, 1 ) );
	}

	/**
	 * Sends one request.
	 *
	 * @param Target $target  The address.
	 * @param string $kind    PAGE, DOCUMENT or ROBOTS.
	 * @param int    $timeout Seconds to wait.
	 * @return array{ok: bool, error: string, status: int, body: string, type: string, location: string|null, truncated: bool, retry_after: int|null, headers: array<string, string[]>|null, headers_note: string}
	 */
	public function fetch( Target $target, string $kind, int $timeout ): array {
		$request = match ( $kind ) {
			self::DOCUMENT => Fetch::document( $target, $timeout ),
			self::ROBOTS => Fetch::robots( $target, $timeout ),
			default => Fetch::page( $target, $timeout ),
		};
		$response = $this->fetcher->fetch( $request );

		if ( ! $response->answered() ) {
			return array(
				'ok'           => false,
				'error'        => '' === $response->error ? 'transport_error' : $response->error,
				'status'       => 0,
				'body'         => '',
				'type'         => '',
				'location'     => null,
				'truncated'    => false,
				'retry_after'  => null,
				'headers'      => null,
				'headers_note' => 'unavailable',
			);
		}

		return array(
			'ok'           => true,
			'error'        => '',
			'status'       => $response->status,
			'body'         => $response->body,
			'type'         => null === $response->content_type ? '' : $response->content_type,
			'location'     => $response->location,
			'truncated'    => $response->truncated,
			'retry_after'  => $response->retry_after,
			'headers'      => $response->headers,
			'headers_note' => $response->headers_note,
		);
	}
}
