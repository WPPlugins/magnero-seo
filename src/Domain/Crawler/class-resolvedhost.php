<?php
/**
 * The public addresses a host name resolved to.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Crawler;

/**
 * What HostResolver answers for a host that passed every check: the name, every address it resolved to (all of them public: one unsafe address among
 * them refuses the whole name) and the names a CNAME chain passed through. The connection is pinned to exactly one of these addresses (pinned()); the
 * transport never resolves the name again.
 */
final class ResolvedHost {

	/**
	 * Creates the answer.
	 *
	 * @param string             $host      The host as asked.
	 * @param array<int, string> $addresses The public addresses, in their canonical text form, at least one.
	 * @param array<int, string> $chain     The CNAME targets that were followed, in order, empty when there were none.
	 * @phpstan-param list<string> $addresses
	 * @phpstan-param list<string> $chain
	 */
	public function __construct(
		public readonly string $host,
		public readonly array $addresses,
		public readonly array $chain = array(),
	) {
	}

	/**
	 * The address the connection is pinned to: the first IPv4 address when there is one (the most widely reachable), else the first IPv6 address.
	 */
	public function pinned(): string {
		foreach ( $this->addresses as $address ) {
			if ( IpRules::is_v4( $address ) ) {
				return $address;
			}
		}

		return $this->addresses[0];
	}
}
