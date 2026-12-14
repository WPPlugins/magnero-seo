<?php
/**
 * What an administrator chose for the visitor measurement.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Tracking;

/**
 * The versioned document of the choices, as plain data with no secret, no visitor fact and no consent in it: the module switch (OFF until somebody turns it on), the consent source, and one part per provider
 * (ProviderSettings). Nothing is measured because of a stored choice alone: a provider code is asked for only in a browser that holds an explicit allow of the consent source for the category of that provider (see
 * ClientPlan and the script of the browser), and only on a page that PagePolicy lets through.
 *
 * Every change makes the revision grow by one, so a form that was opened on an older revision is refused; every writer also names the exact stored text it is based on (Store). Switching the module on never switches a
 * provider on, and the switch of a provider never switches the module on: each is its own explicit choice, and each defaults to OFF on every site.
 *
 * The consent source is the WP Consent API (the only one this build reads): in the browser of the visitor the consent management plugin that reports through it records the visitor's choice per category (a cookie named by
 * the prefix the API itself gives the page, which is therefore never typed here and never assumed) and, in version 2 of the API, per service. The settings only hold what the product has to be told: which category a
 * provider is tied to and, if the administrator maps one, the name of its service.
 *
 * A stored value that is not exactly what to_array() writes (another version, another shape, a part that breaks its invariants) is not a Settings: from_stored() answers null and the caller keeps what is stored and
 * refuses to replace it.
 */
final class Settings implements Document {

	/**
	 * The version of the document.
	 */
	public const VERSION = 1;

	/**
	 * The consent source of this build.
	 */
	public const SOURCE = 'wp_consent_api';

	/**
	 * The words of support().
	 */
	public const SUPPORT_UNSUPPORTED  = 'unsupported_stop';
	public const SUPPORT_MODULE_OFF   = 'module_off';
	public const SUPPORT_OFF          = 'off';
	public const SUPPORT_UNCONFIGURED = 'not_configured';
	public const SUPPORT_READY        = 'ready';

	/**
	 * Creates the value; defaults() and from_stored() are the way in.
	 *
	 * @param int                             $revision  The revision.
	 * @param bool                            $enabled   The module switch.
	 * @param array<string, ProviderSettings> $providers The part of every provider, by id, in the order of Provider::all().
	 */
	private function __construct(
		private readonly int $revision,
		private readonly bool $enabled,
		private readonly array $providers,
	) {
	}

	/**
	 * The settings of a site that chose nothing: everything off, no target.
	 */
	public static function defaults(): self {
		$parts = array();

		foreach ( Provider::all() as $provider ) {
			$parts[ $provider ] = ProviderSettings::defaults( $provider );
		}

		return new self( 0, false, $parts );
	}

	/**
	 * Reads a stored document; null when it is not exactly what to_array() writes.
	 *
	 * @param array<array-key, mixed> $document The decoded document.
	 */
	public static function from_stored( array $document ): ?self {
		if ( ! Shape::exact( $document, array( 'version', 'revision', 'enabled', 'consent', 'providers' ) ) || self::VERSION !== $document['version'] ) {
			return null;
		}

		$consent   = $document['consent'];
		$providers = $document['providers'];

		// A document written before AdSense and Google Ads existed holds exactly the first three providers: it is read with the two newer ones off, and the next write stores all five.
		if ( ! Shape::whole( $document['revision'], 0, 2147483647 ) || ! is_bool( $document['enabled'] ) || ! Shape::exact( $consent, array( 'source' ) ) || ! ( Shape::exact( $providers, Provider::all() ) || Shape::exact( $providers, Provider::initial() ) ) ) {
			return null;
		}

		if ( self::SOURCE !== $consent['source'] ) {
			return null;
		}

		$parts = array();

		foreach ( Provider::all() as $provider ) {
			$part = ProviderSettings::defaults( $provider );

			if ( is_array( $providers ) && array_key_exists( $provider, $providers ) ) {
				$part = ProviderSettings::from_stored( $provider, $providers[ $provider ] );
			}

			if ( null === $part ) {
				return null;
			}

			$parts[ $provider ] = $part;
		}

		return new self( $document['revision'], $document['enabled'], $parts );
	}

	/**
	 * The document that is stored.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		$parts = array();

		foreach ( $this->providers as $provider => $part ) {
			$parts[ $provider ] = $part->to_array();
		}

		return array(
			'version'   => self::VERSION,
			'revision'  => $this->revision,
			'enabled'   => $this->enabled,
			'consent'   => array( 'source' => self::SOURCE ),
			'providers' => $parts,
		);
	}

	/**
	 * The revision.
	 */
	public function revision(): int {
		return $this->revision;
	}

	/**
	 * The module switch.
	 */
	public function enabled(): bool {
		return $this->enabled;
	}

	/**
	 * The part of a provider; the part nobody chose anything for when the id is not a provider.
	 *
	 * @param string $provider The id of the provider.
	 */
	public function provider( string $provider ): ProviderSettings {
		return $this->providers[ $provider ] ?? ProviderSettings::defaults( $provider );
	}

	/**
	 * The parts of every provider, in the order of Provider::all().
	 *
	 * @return list<ProviderSettings>
	 */
	public function providers(): array {
		return array_values( $this->providers );
	}

	/**
	 * What a provider can do under these settings, as a fixed word: "unsupported_stop" (no stop of a running instance is established: it cannot be switched on, whatever else is chosen), "module_off", "off", "not_configured"
	 * (switched on without what its code needs: it does not run) or "ready" (its code is asked for in a browser that holds the explicit allow of its category, on a page that PagePolicy lets through).
	 *
	 * @param string $provider The id of the provider.
	 */
	public function support( string $provider ): string {
		$part = $this->provider( $provider );

		if ( ! Contracts::ready( $provider ) ) {
			return self::SUPPORT_UNSUPPORTED;
		}

		if ( ! $this->enabled ) {
			return self::SUPPORT_MODULE_OFF;
		}

		if ( ! $part->on() ) {
			return self::SUPPORT_OFF;
		}

		return $part->configured() ? self::SUPPORT_READY : self::SUPPORT_UNCONFIGURED;
	}

	/**
	 * The providers whose code a page may ask for (after a consent): the module is on, the provider is on and configured, and its stop is established.
	 *
	 * @return list<ProviderSettings>
	 */
	public function active(): array {
		$active = array();

		foreach ( $this->providers as $provider => $part ) {
			if ( self::SUPPORT_READY === $this->support( $provider ) ) {
				$active[] = $part;
			}
		}

		return $active;
	}

	/**
	 * Whether another value holds exactly the same choices (the revision is not a choice).
	 *
	 * @param self $other The other settings.
	 */
	public function same_choices( self $other ): bool {
		$mine   = $this->to_array();
		$theirs = $other->to_array();

		unset( $mine['revision'], $theirs['revision'] );

		return $mine === $theirs;
	}

	/**
	 * The settings with the module switch changed.
	 *
	 * @param bool $enabled The module switch.
	 */
	public function with_enabled( bool $enabled ): self {
		return new self( $this->revision + 1, $enabled, $this->providers );
	}

	/**
	 * The settings with another part for one provider; null when it is not a provider.
	 *
	 * @param ProviderSettings $part The new part.
	 */
	public function with_part( ProviderSettings $part ): ?self {
		if ( ! Provider::is( $part->provider() ) ) {
			return null;
		}

		$parts                      = $this->providers;
		$parts[ $part->provider() ] = $part;

		return new self( $this->revision + 1, $this->enabled, $parts );
	}

	/**
	 * The same choices with the revision that follows the revision of the settings a write was based on: a change made of several steps still grows the revision by exactly one.
	 *
	 * @param self $base The settings the change was based on.
	 */
	public function settled( self $base ): self {
		return new self( $base->revision + 1, $this->enabled, $this->providers );
	}
}
