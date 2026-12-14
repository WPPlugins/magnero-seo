<?php
/**
 * The body of one URL Inspection request to the central Google broker, and the canonical request the broker must echo for it.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

/**
 * Exactly one address, as the broker wants it: {"url": "<canonical public address>"} and nothing else. There is no property id in the request (the property is the installation's current Search Console
 * mapping on the broker's side, and the pinned binding says which one that has to be), no site, no token. The broker judges the address itself (canonical spelling, a public registered host, inside
 * the mapped property and on the paired site, apps/api GoogleUrlPolicy and InspectionTarget) and never fetches it; the answer describes the INDEXED version only, not a live test and not an indexing request.
 *
 * Here only the shape is checked (a plain http or https address of printable ASCII, at most 2000 characters), so that the body is a safe JSON text of the size the route allows. The product's own address policy
 * (Domain\Analytics\GoogleTools\UrlPolicy) is the caller's rule before this object is made; an address the broker finds not canonical or out of scope is refused there with 422 and is never repaired here.
 */
final class BrokerInspectionRequest {

	/**
	 * Most characters of the address.
	 */
	public const MAX_URL = 2000;

	/**
	 * Creates the request; use of().
	 *
	 * @param string $url The address.
	 */
	private function __construct( public readonly string $url ) {
	}

	/**
	 * Makes a request; null when the address is not a plain http or https address of printable ASCII within the bound.
	 *
	 * @param string $url The canonical public address.
	 */
	public static function of( string $url ): ?self {
		return strlen( $url ) <= self::MAX_URL && 1 === preg_match( '#^https?://[\x21-\x7E]+$#D', $url ) ? new self( $url ) : null;
	}

	/**
	 * The operation (route) of the request.
	 */
	public function operation(): string {
		return BrokerRoute::INSPECTION;
	}

	/**
	 * The exact body bytes: {"url": "..."}. Null when it cannot be encoded.
	 */
	public function body(): ?string {
		$text = wp_json_encode( array( 'url' => $this->url ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

		return is_string( $text ) ? $text : null;
	}

	/**
	 * The canonical request the broker stores and must echo as "request" of its answer: kind, the property of the pinned binding and the address. An answer whose request is anything else (another
	 * property, another address, an extra member) is not the answer to this request under this binding.
	 *
	 * @param BrokerBinding $binding The binding the request is sent under.
	 * @return array{kind: string, property_id: string, url: string}
	 */
	public function expected( BrokerBinding $binding ): array {
		return array(
			'kind'        => 'inspection',
			'property_id' => $binding->property,
			'url'         => $this->url,
		);
	}
}
