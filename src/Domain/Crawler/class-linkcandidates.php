<?php
/**
 * Turns the links of a source into the candidates the link checker may ask about.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Crawler;

use MagneroSEO\Domain\Analysis\LinkFact;

/**
 * The rules of the intake, in one pure place. Each link of a source (in the order of its content) is one of:
 *
 *  - not a web link (empty, only a fragment, or a scheme other than http and https: mailto, tel, javascript, data and the rest): counted as "skipped",
 *    never queued, never an error;
 *  - refused with a fixed word of Reason: the address cannot be parsed in the strict shape (invalid_url, unsupported_scheme, unsupported_port,
 *    unsupported_idn), the host exists only inside a network (local_only), it is a private or reserved IP address (unsafe_address), or its query has a word
 *    that may carry a secret or a one-time value (sensitive_query). A refusal is counted and reported, never hidden;
 *  - a duplicate of an address that is already a candidate of this source (the fragment does not count): counted;
 *  - a candidate, until Limits::LINKS_PER_POST are queued; the rest is counted as over the cap and the read is partial.
 *
 * The address of the link is resolved against the address of the page it is written on, the path and the query stay as written (see Target), and the
 * fragment is kept apart for display. Nothing here touches the network or asks DNS: a name that points at a private address is only found out when the
 * candidate is checked (HostResolver), before any connection. Pure.
 */
final class LinkCandidates {

	/**
	 * Judges the links of a source.
	 *
	 * @param array<int, LinkFact> $links     The anchors of the content, in order.
	 * @param Target               $base      The address of the source page.
	 * @param string               $home_host The host of this site, lower case.
	 * @param bool                 $truncated Whether the extractor already left something out (too many links, content cut).
	 * @return array{candidates: array<string, Candidate>, links: int, skipped: int, duplicate: int, over_cap: int, refused: array<string, int>, partial: bool}
	 */
	public static function build( array $links, Target $base, string $home_host, bool $truncated = false ): array {
		$candidates = array();
		$refused    = array();
		$skipped    = 0;
		$duplicate  = 0;
		$over_cap   = 0;
		$seen       = 0;

		foreach ( $links as $fact ) {
			++$seen;

			$href   = $fact->href;
			$scheme = Target::scheme_of( $href );

			if ( '' === $href || '#' === $href[0] || ( null !== $scheme && 'http' !== $scheme && 'https' !== $scheme ) ) {
				++$skipped;

				continue;
			}

			$target = Target::resolve( $href, $base );

			if ( is_string( $target ) ) {
				$refused[ $target ] = ( $refused[ $target ] ?? 0 ) + 1;

				continue;
			}

			$word = self::refusal( $target );

			if ( '' !== $word ) {
				$refused[ $word ] = ( $refused[ $word ] ?? 0 ) + 1;

				continue;
			}

			$key = $target->key();

			if ( isset( $candidates[ $key ] ) ) {
				++$duplicate;

				continue;
			}

			if ( count( $candidates ) >= Limits::LINKS_PER_POST ) {
				++$over_cap;

				continue;
			}

			$candidates[ $key ] = new Candidate( $target, $target->host === $home_host );
		}

		return array(
			'candidates' => $candidates,
			'links'      => $seen,
			'skipped'    => $skipped,
			'duplicate'  => $duplicate,
			'over_cap'   => $over_cap,
			'refused'    => $refused,
			'partial'    => $truncated || $over_cap > 0,
		);
	}

	/**
	 * Why an address that parsed is still not queued, an empty text when it may be.
	 *
	 * @param Target $target The address.
	 */
	public static function refusal( Target $target ): string {
		if ( $target->is_ip_literal() && ! IpRules::is_public( $target->host ) ) {
			return Reason::REASON_UNSAFE_ADDRESS;
		}

		if ( $target->is_local_only() ) {
			return Reason::REASON_LOCAL_ONLY;
		}

		return $target->has_sensitive_query() ? Reason::REASON_SENSITIVE_QUERY : '';
	}
}
