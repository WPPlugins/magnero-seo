<?php
/**
 * The identities that name a stored result, a snapshot or a job's target.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analytics\GoogleTools;

use MagneroSEO\Domain\Connections\Service;

/**
 * Pure digests of non-secret parts, so that a stored entry says exactly which connection it was made under and is reachable only while that connection is the current one. A target
 * identity of Search Console work is made of the whole identity of the report binding (the service, the site, the client, the authorization, the scope and the selected property): a
 * disconnect, a new consent, another client or another property is another identity, and everything stored under the old one is neither found, listed nor shown any more (it is not
 * deleted by a lookup; retention removes it). A PageSpeed identity is made of the site and the binding of the stored key (never the key): saving or removing the key makes another
 * identity. The digests hold nothing that opens anything: no token, no secret, no client ID, no key.
 *
 * The GRANT identity (grant()) is the same without the property: it names one authorization of one client on one site, whatever property was chosen under it. A new entry of a URL
 * Inspection result or of a snapshot of the watchlist carries it beside its target identity, so that a disconnect can remove everything that one authorization made across every property it
 * ever had, and nothing of another authorization, another client, another site or of PageSpeed. A target digest cannot be turned back into a grant (a hash has no inverse): an entry written
 * before the grant identity existed has none, and is attributed only by the exact target digests that can be rebuilt from what the disconnected connection still names (targets()).
 */
final class Identity {

	/**
	 * The grant identity of the Search Console connection a piece of work belongs to: the digest of the service, the site, the client, the authorization and the scope, with no property.
	 * Null when a part is not what it must be (an unknown service, a site below zero, a client or an authorization that is not sixteen hexadecimal characters, a scope of another shape): an
	 * identity that cannot be made is never replaced by a guess.
	 *
	 * @param array{service: string, site: int, client: string, authorization: string, scope: string} $grant The parts of a report binding (its to_array() has them, and a property, which is left out).
	 * @return string|null Sixteen hexadecimal characters.
	 */
	public static function grant( array $grant ): ?string {
		$valid = Service::is_known( $grant['service'] ) && $grant['site'] >= 0
			&& 1 === preg_match( '/^[0-9a-f]{16}$/D', $grant['client'] )
			&& 1 === preg_match( '/^[0-9a-f]{16}$/D', $grant['authorization'] )
			&& 1 === preg_match( '#^[\x21-\x7e ]{0,300}$#D', $grant['scope'] );

		return $valid ? substr( hash( 'sha256', 'magneroseo-gtools-grant|' . implode( '|', array( $grant['service'], (string) $grant['site'], $grant['client'], $grant['authorization'], $grant['scope'] ) ) ), 0, 16 ) : null;
	}

	/**
	 * The target identities of one grant for the properties that its connection still names (the one that was chosen and the ones its list offered), each exactly what target() makes for the
	 * grant and that property. It is the only way an entry that has no grant identity can be attributed to a grant: by an exact match with a digest that this very grant makes, never by a guess about
	 * the others.
	 *
	 * @param array{service: string, site: int, client: string, authorization: string, scope: string} $grant      The parts of a report binding.
	 * @param array<int, string>                                                                      $properties The properties the connection named.
	 * @return list<string> Sixteen hexadecimal characters each, without repeats.
	 *
	 * @phpstan-param list<string> $properties
	 */
	public static function targets( array $grant, array $properties ): array {
		$targets = array();

		foreach ( $properties as $property ) {
			if ( '' === $property || ! Service::is_property( $grant['service'], $property ) ) {
				continue;
			}

			$target = self::target(
				array(
					'service'       => $grant['service'],
					'site'          => $grant['site'],
					'client'        => $grant['client'],
					'authorization' => $grant['authorization'],
					'scope'         => $grant['scope'],
					'property'      => $property,
				)
			);

			$targets[ $target ] = $target;
		}

		return array_values( $targets );
	}

	/**
	 * The identity of the Search Console connection a piece of work belongs to.
	 *
	 * @param array{service: string, site: int, client: string, authorization: string, scope: string, property: string} $binding The to_array() of the report binding.
	 * @return string Sixteen hexadecimal characters.
	 */
	public static function target( array $binding ): string {
		return substr( hash( 'sha256', 'magneroseo-gtools-target|' . implode( '|', array( $binding['service'], (string) $binding['site'], $binding['client'], $binding['authorization'], $binding['scope'], $binding['property'] ) ) ), 0, 16 );
	}

	/**
	 * The identity of the PageSpeed key a piece of work belongs to.
	 *
	 * @param int    $site    The ID of the site.
	 * @param string $binding The binding of the stored key (16 hexadecimal characters).
	 * @return string Sixteen hexadecimal characters.
	 */
	public static function key_target( int $site, string $binding ): string {
		return substr( hash( 'sha256', 'magneroseo-gtools-key|' . $site . '|' . $binding ), 0, 16 );
	}

	/**
	 * The key of a stored URL Inspection result.
	 *
	 * @param string $target The identity of the connection (target()).
	 * @param string $url    The inspected address (the normalized form).
	 * @return string Thirty-two hexadecimal characters.
	 */
	public static function inspection_key( string $target, string $url ): string {
		return substr( hash( 'sha256', 'magneroseo-gtools-inspection|' . $target . '|' . $url ), 0, 32 );
	}

	/**
	 * The key of a stored PageSpeed measurement.
	 *
	 * @param string $target   The identity of the key (key_target()).
	 * @param string $strategy The strategy.
	 * @param string $category The category.
	 * @param string $url      The measured address (the normalized form).
	 * @return string Thirty-two hexadecimal characters.
	 */
	public static function pagespeed_key( string $target, string $strategy, string $category, string $url ): string {
		return substr( hash( 'sha256', 'magneroseo-gtools-pagespeed|' . $target . '|' . $strategy . '|' . $category . '|' . $url ), 0, 32 );
	}
}
