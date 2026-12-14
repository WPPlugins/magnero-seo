<?php
/**
 * What an administrator chose for one provider.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Tracking;

/**
 * One provider's part of the settings, as an immutable value: its switch (OFF until somebody turns it on), its typed target (the GA4 measurement identifier, the Matomo origin and site number, the Clarity project
 * identifier, the AdSense publisher identifier, the Google Ads tag identifier; empty while none was typed), the consent category it is tied to, the name of its service in the consent source (empty for none) and the administrator's explicit statement that nothing else on the site
 * sends pageviews to the same property or site ("exclusive").
 *
 * The service name is an explicit mapping and is never inferred: when it is set, a denial that the consent source records for that service wins over an allow of the category (the consent source keeps a denial per
 * service next to the category it belongs to). When it is empty, only the category decides, and a category that is not allowed is no consent.
 *
 * The statement about ownership is a choice and not a measurement: nothing in a page can prove that no other plugin, theme or tag manager sends the same pageview, and a search of the page for another script would be a
 * guess that can be wrong in both directions, so it is never used to decide. Without the statement the provider cannot be switched on, and every change of the target, of the category or of the service name switches the
 * provider off again (and a change of the target takes the statement back), so that what was confirmed is always what runs.
 *
 * Invariants of a value: a switch that is on has a target (and a site number for Matomo) and the ownership statement; the site number is 0 for every provider but Matomo; the target is always in the canonical spelling
 * of Identifiers. A stored part that breaks one of them is not read (from_stored() answers null). Whether the provider CAN run is not stored: it is the answer of Contracts.
 */
final class ProviderSettings {

	/**
	 * Creates the value; defaults() and from_stored() are the way in.
	 *
	 * @param string $provider  The id of the provider.
	 * @param bool   $on        The switch of the provider.
	 * @param string $target    The canonical target, empty for none.
	 * @param int    $site      The Matomo site number, 0 for every other provider and for none.
	 * @param string $category  The consent category the provider is tied to.
	 * @param string $service   The name of the provider's service in the consent source, empty for none.
	 * @param bool   $exclusive Whether the administrator stated that nothing else sends the same pageviews.
	 */
	private function __construct(
		private readonly string $provider,
		private readonly bool $on,
		private readonly string $target,
		private readonly int $site,
		private readonly string $category,
		private readonly string $service,
		private readonly bool $exclusive,
	) {
	}

	/**
	 * The part of a provider nobody has chosen anything for: off, no target, the default category, no service, no statement.
	 *
	 * @param string $provider The id of the provider.
	 */
	public static function defaults( string $provider ): self {
		return new self( $provider, false, '', 0, Category::default_for( $provider ), '', false );
	}

	/**
	 * Reads a stored part; null when it is not exactly what to_array() writes or breaks an invariant.
	 *
	 * @param string $provider The id of the provider the part is stored under.
	 * @param mixed  $stored   The decoded part.
	 */
	public static function from_stored( string $provider, mixed $stored ): ?self {
		if ( ! Provider::is( $provider ) || ! Shape::exact( $stored, array( 'on', 'target', 'site', 'category', 'service', 'exclusive' ) ) ) {
			return null;
		}

		if ( ! is_bool( $stored['on'] ) || ! is_string( $stored['target'] ) || ! is_int( $stored['site'] ) || ! Shape::word( $stored['category'], Category::allowed_for( $provider ) ) || ! is_string( $stored['service'] ) || ! is_bool( $stored['exclusive'] ) ) {
			return null;
		}

		if ( '' !== $stored['target'] && self::canonical( $provider, $stored['target'] ) !== $stored['target'] ) {
			return null;
		}

		if ( '' !== $stored['service'] && Identifiers::service( $stored['service'] ) !== $stored['service'] ) {
			return null;
		}

		if ( Provider::MATOMO === $provider ) {
			// A Matomo part has both its origin and its site number, or neither.
			if ( ( '' === $stored['target'] ) !== ( 0 === $stored['site'] ) || ( 0 !== $stored['site'] && null === Identifiers::matomo_site( $stored['site'] ) ) ) {
				return null;
			}
		} elseif ( 0 !== $stored['site'] ) {
			return null;
		}

		$value = new self( $provider, $stored['on'], $stored['target'], $stored['site'], $stored['category'], $stored['service'], $stored['exclusive'] );

		return ! $value->on || ( $value->configured() && $value->exclusive ) ? $value : null;
	}

	/**
	 * The part as it is stored.
	 *
	 * @return array{on: bool, target: string, site: int, category: string, service: string, exclusive: bool}
	 */
	public function to_array(): array {
		return array(
			'on'        => $this->on,
			'target'    => $this->target,
			'site'      => $this->site,
			'category'  => $this->category,
			'service'   => $this->service,
			'exclusive' => $this->exclusive,
		);
	}

	/**
	 * The id of the provider.
	 */
	public function provider(): string {
		return $this->provider;
	}

	/**
	 * Whether the switch of the provider is on.
	 */
	public function on(): bool {
		return $this->on;
	}

	/**
	 * The canonical target, an empty text for none.
	 */
	public function target(): string {
		return $this->target;
	}

	/**
	 * The Matomo site number, 0 for none and for every other provider.
	 */
	public function site(): int {
		return $this->site;
	}

	/**
	 * The consent category the provider is tied to.
	 */
	public function category(): string {
		return $this->category;
	}

	/**
	 * The name of the provider's service in the consent source, an empty text for none.
	 */
	public function service(): string {
		return $this->service;
	}

	/**
	 * Whether the administrator stated that nothing else sends the same pageviews.
	 */
	public function exclusive(): bool {
		return $this->exclusive;
	}

	/**
	 * Whether the provider has everything its code needs: a target, and for Matomo a site number as well.
	 */
	public function configured(): bool {
		return '' !== $this->target && ( Provider::MATOMO !== $this->provider || $this->site > 0 );
	}

	/**
	 * The part with another target. Both the target and (for Matomo) the site number are checked; the part is switched off and the ownership statement is taken back. Null when the target is not a target of this provider.
	 *
	 * @param mixed $target The target as it was typed.
	 * @param mixed $site   The Matomo site number as it was typed (ignored by every other provider).
	 */
	public function with_target( mixed $target, mixed $site ): ?self {
		$canonical = self::canonical( $this->provider, $target );

		if ( null === $canonical ) {
			return null;
		}

		$number = 0;

		if ( Provider::MATOMO === $this->provider ) {
			$checked = Identifiers::matomo_site( $site );

			if ( null === $checked ) {
				return null;
			}

			$number = $checked;
		}

		return new self( $this->provider, false, $canonical, $number, $this->category, $this->service, false );
	}

	/**
	 * The part with another category; it is switched off. Null when the category is not one of the closed list.
	 *
	 * @param mixed $category The category as it was given.
	 */
	public function with_category( mixed $category ): ?self {
		if ( ! Shape::word( $category, Category::allowed_for( $this->provider ) ) ) {
			return null;
		}

		return new self( $this->provider, false, $this->target, $this->site, $category, $this->service, $this->exclusive );
	}

	/**
	 * The part with another service name (an empty text takes the mapping away); it is switched off. Null when the name is not a name of a service.
	 *
	 * @param mixed $service The name as it was typed, an empty text for none.
	 */
	public function with_service( mixed $service ): ?self {
		$name = is_string( $service ) && '' === trim( $service ) ? '' : Identifiers::service( $service );

		return null === $name ? null : new self( $this->provider, false, $this->target, $this->site, $this->category, $name, $this->exclusive );
	}

	/**
	 * Why the provider cannot be switched on now, as a fixed word: "unsupported_stop" (no stop of a running instance is established, see Contracts), "not_configured" (no target) or "ownership" (the statement was not given).
	 * An empty text says it can.
	 *
	 * @param bool $exclusive Whether the caller states that nothing else sends the same pageviews.
	 */
	public function refusal( bool $exclusive ): string {
		if ( ! Contracts::ready( $this->provider ) ) {
			return Contracts::UNSUPPORTED_STOP;
		}

		if ( ! $this->configured() ) {
			return 'not_configured';
		}

		return $exclusive ? '' : 'ownership';
	}

	/**
	 * The part with the switch on (it needs refusal() to say nothing) or off (the ownership statement is taken back). Null when the switch cannot be turned on.
	 *
	 * @param bool $on        The switch.
	 * @param bool $exclusive The ownership statement that goes with turning it on.
	 */
	public function with_on( bool $on, bool $exclusive ): ?self {
		if ( ! $on ) {
			return new self( $this->provider, false, $this->target, $this->site, $this->category, $this->service, false );
		}

		return '' === $this->refusal( $exclusive ) ? new self( $this->provider, true, $this->target, $this->site, $this->category, $this->service, true ) : null;
	}

	/**
	 * The canonical spelling of a target of a provider, or null.
	 *
	 * @param string $provider The id of the provider.
	 * @param mixed  $target   The target.
	 */
	private static function canonical( string $provider, mixed $target ): ?string {
		return match ( $provider ) {
			Provider::GA4 => Identifiers::ga4( $target ),
			Provider::MATOMO => Identifiers::matomo_origin( $target ),
			Provider::CLARITY => Identifiers::clarity( $target ),
			Provider::ADSENSE => Identifiers::adsense( $target ),
			Provider::GADS => Identifiers::gads( $target ),
			default => null,
		};
	}
}
