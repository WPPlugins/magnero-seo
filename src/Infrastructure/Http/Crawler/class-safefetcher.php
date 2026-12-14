<?php
/**
 * The safe fetcher: judge the address, resolve the host, connect only to what was judged.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\Http\Crawler;

use MagneroSEO\Domain\Crawler\HostResolver;
use MagneroSEO\Domain\Crawler\IpRules;
use MagneroSEO\Domain\Crawler\Reason;

/**
 * The link checker's one way to talk to another server (PLT-08 for the checker), in this order for every request:
 *
 *  1. the transport says whether it can make a pinned, verified request on this server at all (Fetcher::unsupported); when it cannot, nothing is sent;
 *  2. the address is judged once more as an address (a name only inside a network, a private IP literal are refused: the intake and the redirect hops did it
 *     already, this is the last line);
 *  3. the host is resolved by HostResolver (A, AAAA and CNAME, a bounded chain, every address judged; a mixed answer is refused);
 *  4. the request goes to the pinned transport with exactly one of the judged addresses, which connects to it and to nothing else.
 *
 * A redirect is never followed here: it is an answer like any other, with its Location, and the caller judges and requests the next hop (so every hop is
 * resolved, judged and pinned again, and every hop passes the caller's rate and robots gates). This class does not touch the product's Google and
 * IndexNow transport and its allowlist (HostPolicy): that one stays exactly as strict as it is.
 */
final class SafeFetcher implements Fetcher {

	/**
	 * Creates the fetcher.
	 *
	 * @param HostResolver    $resolver  The name resolution.
	 * @param PinnedTransport $transport The transport that connects to one address.
	 */
	public function __construct( private readonly HostResolver $resolver, private readonly PinnedTransport $transport ) {
	}

	/**
	 * Why a request cannot be made safely on this server, an empty text when it can.
	 *
	 * @param Fetch $request The request that is about to be made.
	 */
	public function unsupported( Fetch $request ): string {
		return $this->transport->unsupported( $request->target );
	}

	/**
	 * Sends the request.
	 *
	 * @param Fetch $request The request.
	 */
	public function fetch( Fetch $request ): FetchResponse {
		$problem = $this->transport->unsupported( $request->target );

		if ( '' !== $problem ) {
			return FetchResponse::failed( $problem );
		}

		$target = $request->target;

		if ( $target->is_local_only() || ( $target->is_ip_literal() && ! IpRules::is_public( $target->host ) ) ) {
			return FetchResponse::failed( Reason::REASON_UNSAFE_ADDRESS );
		}

		$resolved = $this->resolver->resolve( $target->host );

		if ( is_string( $resolved ) ) {
			return FetchResponse::failed( $resolved );
		}

		return $this->transport->send( $request, $resolved->pinned() );
	}
}
