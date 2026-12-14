<?php
/**
 * The one way the link checker sends a request to another server.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\Http\Crawler;

/**
 * Sends one request and answers one response; it never throws for a network problem (the answer carries the fixed word). The link checker's services take a
 * Fetcher, so a contract check hands them a scripted one and a real site hands them the safe one (SafeFetcher). It sits next to the product's other
 * Transport on purpose and does not widen it: the Google and IndexNow transport stays HTTPS-only, allowlisted and redirect-refusing.
 */
interface Fetcher {

	/**
	 * Why a request cannot be made safely on this server, an empty text when it can (no request is made to find out). A word of Reason.
	 *
	 * @param Fetch $request The request that is about to be made.
	 */
	public function unsupported( Fetch $request ): string;

	/**
	 * Sends the request.
	 *
	 * @param Fetch $request The request.
	 */
	public function fetch( Fetch $request ): FetchResponse;
}
