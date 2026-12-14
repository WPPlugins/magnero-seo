<?php
/**
 * A transport that sends only what the allowlist accepts and answers only what the bounds accept.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\Http;

/**
 * Wraps a real transport. Before sending it asks the HostPolicy (a refused request is never sent and no credential leaves the site); after
 * receiving it refuses what the product must never follow or read: a redirect (nothing is revalidated hop by hop, nothing is followed, so a
 * credential can never reach a second host) and a body larger than the request's cap. Any inner transport, a scripted one included, is held
 * to the same rules.
 */
final class GuardedTransport implements Transport {

	/**
	 * Creates the guard.
	 *
	 * @param Transport  $inner  The transport that really sends.
	 * @param HostPolicy $policy The allowlist.
	 */
	public function __construct( private readonly Transport $inner, private readonly HostPolicy $policy ) {
	}

	/**
	 * Sends the request when the policy accepts it.
	 *
	 * @param Request $request The request.
	 */
	public function send( Request $request ): Response {
		if ( HostPolicy::OK !== $this->policy->check( $request->method, $request->url ) ) {
			return Response::failed( Response::BLOCKED );
		}

		$response = $this->inner->send( $request );

		if ( '' !== $response->error ) {
			return Response::failed( $response->error );
		}

		if ( $response->status >= 300 && $response->status < 400 ) {
			return Response::failed( Response::REDIRECT );
		}

		if ( strlen( $response->body ) > $request->max_bytes ) {
			return Response::failed( Response::TOO_LARGE );
		}

		return $response;
	}
}
