<?php
/**
 * The one way the product sends a request to another server.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\Http;

/**
 * Sends one request and answers one response; it never throws for a network problem (the answer carries the error code). The product's
 * services take a Transport, so a contract test hands them a scripted one and a real site hands them the guarded WordPress one.
 */
interface Transport {

	/**
	 * Sends the request.
	 *
	 * @param Request $request The request.
	 */
	public function send( Request $request ): Response;
}
