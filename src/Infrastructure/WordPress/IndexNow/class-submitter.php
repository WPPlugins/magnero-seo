<?php
/**
 * Everything IndexNow sends or fetches: the notification and the check of the key file.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\IndexNow;

use MagneroSEO\Domain\IndexNow\Limits;
use MagneroSEO\Domain\IndexNow\Origin;
use MagneroSEO\Domain\IndexNow\Payload;
use MagneroSEO\Domain\IndexNow\Verdict;
use MagneroSEO\Infrastructure\Http\GuardedTransport;
use MagneroSEO\Infrastructure\Http\HostPolicy;
use MagneroSEO\Infrastructure\Http\Request;
use MagneroSEO\Infrastructure\Http\Response;
use MagneroSEO\Infrastructure\Http\Transport;

/**
 * The two requests of the module, and no other:
 *
 *  - verify_key(): one GET of the key file on the site's own configured host, exactly at the key location, to see that the file the service will fetch
 *    is there and says the key. It is made before a real submission, never from a constructor, a status or a read.
 *  - send(): one POST of the JSON document to the fixed IndexNow endpoint.
 *
 * Both go through the guarded transport with the exact policy HostPolicy::indexnow(): the endpoint is a constant of the product and the key file is
 * the one path of the site's own host. Nothing is built from input, a redirect is never followed (a redirect is an answer that is refused) and the
 * answers are cut at a small cap. The inner transport is whatever the caller gives (the WordPress one for a real site, a scripted one for a
 * contract test, held to the same allowlist). The key is only ever in the body of the POST and in the address of the GET; it is never returned,
 * logged or put into an error.
 */
final class Submitter {

	/**
	 * Largest answer of the endpoint that is read, in bytes.
	 */
	private const ANSWER_BYTES = 4096;

	/**
	 * Seconds to wait for the key file and for the endpoint.
	 */
	private const KEY_TIMEOUT  = 10;
	private const POST_TIMEOUT = 20;

	/**
	 * Creates the submitter.
	 *
	 * @param Transport $inner The transport that really sends.
	 */
	public function __construct( private readonly Transport $inner ) {
	}

	/**
	 * Fetches the key file of the site and compares it with the key.
	 *
	 * @param Origin $origin The site origin.
	 * @param string $key    The current key.
	 * @return string An empty text when the file is there and holds exactly the key, else one of: key_missing, key_redirect, key_unreachable, key_wrong_body, key_request_blocked.
	 */
	public function verify_key( Origin $origin, #[\SensitiveParameter] string $key ): string {
		$guard    = new GuardedTransport( $this->inner, HostPolicy::indexnow( $origin->host, $origin->key_path( $key ) ) );
		$response = $guard->send( new Request( 'GET', $origin->key_location( $key ), array( 'Accept' => 'text/plain, */*;q=0.1' ), '', self::KEY_TIMEOUT, Limits::KEY_BODY_BYTES ) );

		if ( '' !== $response->error ) {
			return match ( $response->error ) {
				Response::BLOCKED => 'key_request_blocked',
				Response::REDIRECT => 'key_redirect',
				Response::TOO_LARGE => 'key_wrong_body',
				default => 'key_unreachable',
			};
		}

		if ( 404 === $response->status || 410 === $response->status ) {
			return 'key_missing';
		}

		if ( 200 !== $response->status ) {
			return 'key_unreachable';
		}

		// The file is the key and nothing else; one line end after it is what an editor or an edge may add, nothing more is tolerated.
		return hash_equals( $key, rtrim( $response->body, "\r\n" ) ) && strlen( $response->body ) <= strlen( $key ) + 2 ? '' : 'key_wrong_body';
	}

	/**
	 * Sends one POST: at most 10,000 URLs and the byte limit of the product. A list outside the limits is refused before anything is sent.
	 *
	 * @param Origin             $origin The site origin.
	 * @param string             $key    The current key.
	 * @param array<int, string> $urls   The URLs of one POST, each already admitted by the origin.
	 *
	 * @phpstan-param list<string> $urls
	 */
	public function send( Origin $origin, #[\SensitiveParameter] string $key, array $urls ): Verdict {
		if ( array() === $urls || count( $urls ) > Limits::MAX_URLS_PER_POST ) {
			return Verdict::not_sent( 'payload_refused' );
		}

		$body = Payload::body( $origin->host, $key, $origin->key_location( $key ), $urls );

		if ( null === $body || strlen( $body ) > Limits::MAX_PAYLOAD_BYTES ) {
			return Verdict::not_sent( 'payload_refused' );
		}

		$guard    = new GuardedTransport( $this->inner, HostPolicy::indexnow( $origin->host, $origin->key_path( $key ) ) );
		$response = $guard->send(
			new Request(
				'POST',
				Limits::ENDPOINT,
				array(
					'Content-Type' => 'application/json; charset=utf-8',
					'Accept'       => 'application/json, text/plain, */*;q=0.1',
				),
				$body,
				self::POST_TIMEOUT,
				self::ANSWER_BYTES
			)
		);

		$wait = $response->headers['retry-after'] ?? '';
		$hold = 1 === preg_match( '/\A\d{1,6}\z/', $wait ) ? (int) $wait : null;

		return Verdict::classify( $response->status, $response->error, $hold );
	}
}
