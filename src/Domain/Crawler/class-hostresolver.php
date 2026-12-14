<?php
/**
 * Resolves a host name to public addresses only, with a bounded CNAME chain.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Crawler;

/**
 * The name side of "pin the connection to a validated address". A host that is an IP address is judged as it stands. A name is looked up (A, AAAA and
 * CNAME), a CNAME is followed for at most Limits::DNS_DEPTH names (a loop is a failure), and EVERY address of the final answer is judged by IpRules: a
 * single private, loopback, link-local, reserved, multicast, documentation or wrapped (IPv4-mapped and the like) address in the answer refuses the whole
 * name (a mixed answer is how a rebinding trick offers one public and one internal address). What comes back is the list of public addresses; the
 * transport connects to one of them and never asks DNS again for this request.
 *
 * Nothing is judged by prefix: the DnsSource must hand over the whole answer (a source whose answer is larger than it can carry answers "not ok"), and an
 * answer with more than Limits::DNS_ADDRESSES addresses is refused whole as well. A failed lookup, an answer that is too large to be judged, a name
 * without addresses and a loop are "dns_failed" (the other server may be fine; nothing is claimed about it); an unsafe answer is "unsafe_address". Pure
 * apart from the DnsSource it is given.
 */
final class HostResolver {

	/**
	 * Creates the resolver.
	 *
	 * @param DnsSource $source The DNS lookups.
	 */
	public function __construct( private readonly DnsSource $source ) {
	}

	/**
	 * Resolves a host.
	 *
	 * @param string $host The host of a Target: a lower-case ASCII name or an IP address without brackets.
	 * @return ResolvedHost|string The public addresses, or the fixed word of Reason (dns_failed, unsafe_address) that says why not.
	 */
	public function resolve( string $host ): ResolvedHost|string {
		if ( IpRules::is_literal( $host ) ) {
			$address = IpRules::normalize( $host );

			return null !== $address && IpRules::is_public( $address ) ? new ResolvedHost( $host, array( $address ) ) : Reason::REASON_UNSAFE_ADDRESS;
		}

		$name  = $host;
		$seen  = array( $name => true );
		$chain = array();
		$pool  = array();

		for ( $depth = 0; $depth <= Limits::DNS_DEPTH; ++$depth ) {
			if ( ! isset( $pool[ $name ] ) ) {
				$answer = $this->source->lookup( $name );

				if ( ! $answer['ok'] ) {
					return Reason::REASON_DNS_FAILED;
				}

				foreach ( $answer['records'] as $record ) {
					$pool[ $record['host'] ][] = $record;
				}

				$pool[ $name ] ??= array();
			}

			$next      = null;
			$addresses = array();

			foreach ( $pool[ $name ] as $record ) {
				if ( 'CNAME' === $record['type'] ) {
					$next ??= $record['value'];
				} elseif ( 'A' === $record['type'] || 'AAAA' === $record['type'] ) {
					$addresses[] = $record['value'];
				}
			}

			// A name with a CNAME is an alias: its own addresses (a broken zone can have both) are not used, the chain is followed.
			if ( null !== $next ) {
				if ( isset( $seen[ $next ] ) || '' === $next || strlen( $next ) > Limits::HOST_BYTES ) {
					return Reason::REASON_DNS_FAILED;
				}

				$seen[ $next ] = true;
				$chain[]       = $next;
				$name          = $next;

				continue;
			}

			return $this->judge( $host, $addresses, $chain );
		}

		return Reason::REASON_DNS_FAILED;
	}

	/**
	 * Judges the addresses of the final name: none is a failure, one that is not public refuses everything.
	 *
	 * @param string             $host      The host that was asked.
	 * @param array<int, string> $addresses The addresses found, as the records wrote them.
	 * @param array<int, string> $chain     The CNAME targets that were followed.
	 * @phpstan-param list<string> $addresses
	 * @phpstan-param list<string> $chain
	 * @return ResolvedHost|string
	 */
	private function judge( string $host, array $addresses, array $chain ): ResolvedHost|string {
		if ( array() === $addresses ) {
			return Reason::REASON_DNS_FAILED;
		}

		// An answer with more addresses than are judged is refused whole (fail closed): a prefix is never judged in the name of the whole answer.
		if ( count( $addresses ) > Limits::DNS_ADDRESSES ) {
			return Reason::REASON_DNS_FAILED;
		}

		$public = array();

		foreach ( $addresses as $address ) {
			$normal = IpRules::normalize( $address );

			if ( null === $normal || ! IpRules::is_public( $normal ) ) {
				return Reason::REASON_UNSAFE_ADDRESS;
			}

			$public[ $normal ] = $normal;
		}

		return new ResolvedHost( $host, array_values( $public ), $chain );
	}
}
