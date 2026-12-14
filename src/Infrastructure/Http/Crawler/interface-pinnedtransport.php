<?php
/**
 * A transport that connects to exactly one address it was given.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\Http\Crawler;

use MagneroSEO\Domain\Crawler\Target;

/**
 * The lowest layer of the safe fetcher: it is handed an address that was already judged public (HostResolver) and must connect to exactly that address
 * (the name stays the host of the request, so the certificate is verified for the name and the Host header and the server name indication are the name's),
 * and to nothing else: the name is not resolved again by anything between the check and the connection. A transport that cannot promise that says so before
 * any request (unsupported()), and the fetcher then makes none: there is no fallback to a transport that would resolve the name itself.
 */
interface PinnedTransport {

	/**
	 * Why this server cannot make a request that is pinned to an address, an empty text when it can. Nothing is sent to find out.
	 *
	 * @param Target $target The address that is about to be asked about.
	 * @return string An empty text, or a word of Reason: unsupported_transport, unsupported_proxy, external_blocked.
	 */
	public function unsupported( Target $target ): string;

	/**
	 * Sends the request over a connection to the given address.
	 *
	 * @param Fetch  $fetch The request.
	 * @param string $ip    The public address to connect to (from ResolvedHost::pinned()).
	 */
	public function send( Fetch $fetch, string $ip ): FetchResponse;
}
