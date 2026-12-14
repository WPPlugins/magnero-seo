<?php
/**
 * The one facade of the visitor measurement: every change and every read, for administrators.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Tracking;

use Closure;
use MagneroSEO\Domain\Tracking\Category;
use MagneroSEO\Domain\Tracking\ClientPlan;
use MagneroSEO\Domain\Tracking\Contracts;
use MagneroSEO\Domain\Tracking\Limits;
use MagneroSEO\Domain\Tracking\PagePolicy;
use MagneroSEO\Domain\Tracking\Provider;
use MagneroSEO\Domain\Tracking\ProviderSettings;
use MagneroSEO\Domain\Tracking\Result;
use MagneroSEO\Domain\Tracking\Settings;

/**
 * Everything the screen, the tools and the commands do with the visitor measurement goes through this class, so they cannot disagree, and every call of it asks the one permission closure of the code that composes the
 * plugin (the connections permission, which only an administrator holds and no role policy can delegate: what is chosen here decides what runs in every visitor's browser). Nothing is read for a caller who is not allowed.
 *
 *  - Changes carry the revision they were based on and are written by compare-and-swap on the exact stored text: a form opened on an older revision, or a competing write, is STALE and changes nothing. The module switch,
 *    the target, the category, the service name and the switch of each provider are separate explicit choices; nothing switches another on. A provider is switched on only with its target, with the explicit statement
 *    that nothing else on the site sends the same pageviews, and only when its stop is established (Contracts): for a provider whose stop is not (today Clarity) the answer is UNSUPPORTED with the word
 *    "unsupported_stop", never a switch that is on and does nothing. A change of a target, of a category or of a service name switches that provider off again. After a change was stored the action
 *    "magneroseo_tracking_settings_changed" fires with the new revision only, so that a page cache can drop the pages that carry the old bootstrap.
 *  - Reads (the snapshot, the preview and the portable part) send nothing and call no other server: the preview shows the bootstrap a page would carry and the exact addresses the browser would ask for after a consent,
 *    and it does NOT request any of them. There is no way to read, record or grant the consent of a visitor through this class: it knows no visitor, and nothing that is stored here says "allowed".
 *  - Portability: portable() gives the typed targets, the categories and the service names, never a switch and never an ownership statement; import() applies them with every provider OFF, so a site that receives the
 *    settings of another has to choose again.
 *
 * Every answer is a Result: a fixed code, a fixed detail word, the revision to base the next change on, and counters and words. It never holds a secret, a visitor fact or a message of another server.
 */
final class Management {

	/**
	 * Creates the management.
	 *
	 * @param Store        $settings   The store of the settings.
	 * @param ConsentProbe $probe      The read-only look at the consent source.
	 * @param Closure      $can_manage Returns whether the current person may manage the measurement (the connections permission); anything but true is no.
	 *
	 * @phpstan-param Store<Settings> $settings
	 * @phpstan-param Closure(): bool $can_manage
	 */
	public function __construct(
		private readonly Store $settings,
		private readonly ConsentProbe $probe,
		private readonly Closure $can_manage,
	) {
	}

	/**
	 * Everything a screen or a tool shows of the measurement, or null when the caller may not look.
	 *
	 * @return array<string, mixed>|null
	 */
	public function snapshot(): ?array {
		if ( ! $this->allowed() ) {
			return null;
		}

		$read     = $this->settings->read( true );
		$settings = $read['doc'];
		$rows     = array();

		if ( null !== $settings ) {
			foreach ( $settings->providers() as $part ) {
				$rows[] = self::provider_view( $settings, $part );
			}
		}

		return array(
			'state'          => $read['state'],
			'enabled'        => null !== $settings && $settings->enabled(),
			'revision'       => null === $settings ? 0 : $settings->revision(),
			'consent'        => array(
				'source' => Settings::SOURCE,
				'types'  => ClientPlan::TYPES,
				'rule'   => 'explicit_allow',
				'probe'  => $this->probe->read(),
			),
			'providers'      => $rows,
			'page_rule'      => PagePolicy::REASONS,
			'before_consent' => 'no_provider_request',
			'limits'         => self::limits(),
		);
	}

	/**
	 * What a page would carry under the stored settings once the module is on (the module switch is reported beside it): the bootstrap, and the exact addresses the browser would ask for after an explicit allow. No address
	 * is requested to make it, and the real decision of a visitor is not simulated. Null when the caller may not look or the settings cannot be read.
	 *
	 * @return array<string, mixed>|null
	 */
	public function preview(): ?array {
		if ( ! $this->allowed() ) {
			return null;
		}

		$read     = $this->settings->read( true );
		$settings = $read['doc'];

		if ( null === $settings ) {
			return null;
		}

		// What the page would carry once the module is on: the switch of the module is shown beside it, not folded into it.
		$plan  = ClientPlan::of( $settings->with_enabled( true ) );
		$loads = array();

		foreach ( null === $plan ? array() : $plan['providers'] as $entry ) {
			$loads[] = array(
				'provider' => $entry['id'],
				'url'      => $entry['src'],
			);
		}

		return array(
			'state'          => $read['state'],
			'revision'       => $settings->revision(),
			'enabled'        => $settings->enabled(),
			'bootstrap'      => $plan,
			'loads_after'    => $loads,
			'before_consent' => 'no_provider_request',
			'requested'      => false,
			'page_rule'      => PagePolicy::REASONS,
		);
	}

	/**
	 * Changes the module switch. Switching the module on switches no provider on, and switching it off leaves the choices of the providers as they are (nothing is printed or measured while the module is off).
	 *
	 * @param bool $enabled  The module switch.
	 * @param int  $revision The revision of the settings the caller saw.
	 */
	public function set_enabled( bool $enabled, int $revision ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		return $this->change(
			$revision,
			static fn ( Settings $found ): Settings => $found->with_enabled( $enabled )
		);
	}

	/**
	 * Types the target of a provider (the GA4 measurement identifier, the Matomo origin and site number, the Clarity project identifier). The provider is switched off and its ownership statement is taken back.
	 *
	 * @param string $provider The id of the provider.
	 * @param mixed  $target   The target as it was typed.
	 * @param mixed  $site     The Matomo site number as it was typed (ignored by every other provider).
	 * @param int    $revision The revision of the settings the caller saw.
	 */
	public function set_target( string $provider, mixed $target, mixed $site, int $revision ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		return $this->change_part(
			$provider,
			$revision,
			static fn ( ProviderSettings $part ): ?ProviderSettings => $part->with_target( $target, $site ),
			'target'
		);
	}

	/**
	 * Chooses the consent category a provider is tied to. The provider is switched off.
	 *
	 * @param string $provider The id of the provider.
	 * @param string $category One of the closed list of categories (statistics, marketing).
	 * @param int    $revision The revision of the settings the caller saw.
	 */
	public function set_category( string $provider, string $category, int $revision ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		return $this->change_part(
			$provider,
			$revision,
			static fn ( ProviderSettings $part ): ?ProviderSettings => $part->with_category( $category ),
			'category'
		);
	}

	/**
	 * Maps a provider to the name of its service in the consent source (an empty text takes the mapping away). With a mapping, a denial the consent source records for that service wins over an allow of the category; the
	 * name is never inferred and is checked only for its shape, because nothing here can ask the consent source which services it knows. The provider is switched off.
	 *
	 * @param string $provider The id of the provider.
	 * @param mixed  $service  The name as it was typed, an empty text for none.
	 * @param int    $revision The revision of the settings the caller saw.
	 */
	public function set_service( string $provider, mixed $service, int $revision ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		return $this->change_part(
			$provider,
			$revision,
			static fn ( ProviderSettings $part ): ?ProviderSettings => $part->with_service( $service ),
			'service'
		);
	}

	/**
	 * Switches a provider on or off. On needs the target, the stop of the provider to be established and the explicit statement that nothing else on the site sends the same pageviews; off is always possible.
	 *
	 * @param string $provider  The id of the provider.
	 * @param bool   $on        The switch.
	 * @param bool   $exclusive The statement that nothing else on the site sends the same pageviews to the same property or site (needed to switch on).
	 * @param int    $revision  The revision of the settings the caller saw.
	 */
	public function switch_provider( string $provider, bool $on, bool $exclusive, int $revision ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		return $this->change_part(
			$provider,
			$revision,
			static fn ( ProviderSettings $part ): ProviderSettings|string => $part->with_on( $on, $exclusive ) ?? $part->refusal( $exclusive ),
			'switch',
			$on
		);
	}

	/**
	 * The part of the settings that travels to another site: for every provider whose stop is established and that has a target, the target, the site number, the category and the service name. Never a switch and never
	 * an ownership statement. Null when the caller may not look or the settings cannot be read.
	 *
	 * @return array{providers: array<string, array{target: string, site: int, category: string, service: string}>}|null
	 */
	public function portable(): ?array {
		if ( ! $this->allowed() ) {
			return null;
		}

		$settings = $this->settings->read( true )['doc'];

		if ( null === $settings ) {
			return null;
		}

		$parts = array();

		foreach ( $settings->providers() as $part ) {
			if ( Contracts::ready( $part->provider() ) && $part->configured() ) {
				$parts[ $part->provider() ] = array(
					'target'   => $part->target(),
					'site'     => $part->site(),
					'category' => $part->category(),
					'service'  => $part->service(),
				);
			}
		}

		return array( 'providers' => $parts );
	}

	/**
	 * Applies a part that portable() gave (of this site or of another) with every provider it names OFF and without any ownership statement. A part that is not exactly that shape, names a provider whose stop is not
	 * established, or holds a target that is not a target of its provider is refused as a whole and nothing is changed.
	 *
	 * @param array<array-key, mixed> $part     The part.
	 * @param int                     $revision The revision of the settings the caller saw.
	 */
	public function import( array $part, int $revision ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		$providers = $part['providers'] ?? null;

		if ( array( 'providers' ) !== array_keys( $part ) || ! is_array( $providers ) ) {
			return new Result( Result::INVALID, 'shape' );
		}

		foreach ( $providers as $id => $entry ) {
			if ( ! is_string( $id ) || ! Provider::is( $id ) || ! Contracts::ready( $id ) || ! is_array( $entry ) || array( 'target', 'site', 'category', 'service' ) !== array_keys( $entry ) ) {
				return new Result( Result::INVALID, 'providers' );
			}
		}

		return $this->change(
			$revision,
			static function ( Settings $found ) use ( $providers ): Settings|string {
				$out = $found;

				foreach ( $providers as $id => $entry ) {
					$step = $out->provider( (string) $id )->with_target( $entry['target'], $entry['site'] );
					$step = null === $step ? null : $step->with_category( $entry['category'] );
					$step = null === $step ? null : $step->with_service( $entry['service'] );
					$next = null === $step ? null : $out->with_part( $step );

					if ( null === $next ) {
						return 'providers';
					}

					$out = $next;
				}

				return $out;
			}
		);
	}

	/**
	 * Whether the current person may use the management.
	 */
	private function allowed(): bool {
		return true === ( $this->can_manage )();
	}

	/**
	 * The view of one provider.
	 *
	 * @param Settings         $settings The settings.
	 * @param ProviderSettings $part     The part of the provider.
	 * @return array<string, mixed>
	 */
	private static function provider_view( Settings $settings, ProviderSettings $part ): array {
		$id = $part->provider();

		return array(
			'id'         => $id,
			'support'    => $settings->support( $id ),
			'on'         => $part->on(),
			'configured' => $part->configured(),
			'target'     => $part->target(),
			'site'       => $part->site(),
			'category'   => $part->category(),
			'service'    => $part->service(),
			'exclusive'  => $part->exclusive(),
			'stop'       => Contracts::stop( $id ),
			'evidence'   => Contracts::evidence( $id ),
			'blocked_by' => $part->refusal( true ),
		);
	}

	/**
	 * The bounds, for a screen or a tool to show.
	 *
	 * @return array<string, mixed>
	 */
	private static function limits(): array {
		return array(
			'categories' => Category::all(),
			'service'    => Limits::SERVICE_CHARS,
			'ga4'        => Limits::GA4_ID_CHARS,
			'clarity'    => Limits::CLARITY_CHARS,
			'adsense'    => Limits::ADSENSE_CHARS,
			'gads'       => Limits::GADS_ID_CHARS,
			'origin'     => Limits::ORIGIN_CHARS,
			'site'       => Limits::MATOMO_SITE_MAX,
			'bootstrap'  => Limits::BOOTSTRAP_BYTES,
		);
	}

	/**
	 * Changes the part of one provider.
	 *
	 * @param string  $provider The id of the provider.
	 * @param int     $revision The revision the caller saw.
	 * @param Closure $make     Takes the part and returns the new part, a fixed word that refuses the change, or null for "not valid". It must be pure.
	 * @param string  $field    The detail of the answer when the part is refused as not valid.
	 * @param bool    $turning  Whether the change is a switch to ON (the only change of an unsupported provider that is not refused outright is a switch to OFF).
	 *
	 * @phpstan-param Closure(ProviderSettings): (ProviderSettings|string|null) $make
	 */
	private function change_part( string $provider, int $revision, Closure $make, string $field, bool $turning = false ): Result {
		if ( ! Provider::is( $provider ) ) {
			return new Result( Result::INVALID, 'provider' );
		}

		$refuse_unsupported = ! Contracts::ready( $provider ) && ( 'switch' !== $field || $turning );

		return $this->change(
			$revision,
			static function ( Settings $found ) use ( $provider, $make, $field, $refuse_unsupported ): Settings|string|null {
				if ( $refuse_unsupported ) {
					return Contracts::UNSUPPORTED_STOP;
				}

				$made = $make( $found->provider( $provider ) );

				if ( is_string( $made ) ) {
					return $made;
				}

				return null === $made ? $field : $found->with_part( $made );
			}
		);
	}

	/**
	 * Changes the settings: the change is made on the settings that were read, must be based on the revision the caller saw, and is written by compare-and-swap on the exact stored text with the same pure change made
	 * again on a fresh read when it loses.
	 *
	 * @param int     $revision The revision the caller saw.
	 * @param Closure $make     Takes the settings and returns the new settings, a fixed word that refuses the change (the detail of an INVALID answer, or "unsupported_stop" for an UNSUPPORTED one), or null for "not valid". It must be pure.
	 *
	 * @phpstan-param Closure(Settings): (Settings|string|null) $make
	 */
	private function change( int $revision, Closure $make ): Result {
		$basis   = $this->settings->read( true );
		$current = $basis['doc'];

		if ( null === $current ) {
			return Store::UNAVAILABLE === $basis['state'] ? new Result( Result::FAILED, 'unavailable' ) : new Result( Result::BLOCKED, $basis['state'] );
		}

		if ( $current->revision() !== $revision ) {
			return new Result( Result::STALE, '', $current->revision() );
		}

		$made = $make( $current );

		if ( is_string( $made ) ) {
			return Contracts::UNSUPPORTED_STOP === $made ? new Result( Result::UNSUPPORTED, $made, $current->revision() ) : new Result( Result::INVALID, $made, $current->revision() );
		}

		if ( null === $made ) {
			return new Result( Result::INVALID, 'input', $current->revision() );
		}

		if ( $made->same_choices( $current ) ) {
			return new Result( Result::NOTHING, '', $current->revision() );
		}

		$done = $this->settings->update(
			static function ( Settings $found ) use ( $revision, $make ): ?Settings {
				if ( $found->revision() !== $revision ) {
					return null;
				}

				$out = $make( $found );

				return $out instanceof Settings && ! $out->same_choices( $found ) ? $out->settled( $found ) : null;
			}
		);

		if ( Store::APPLIED !== $done['status'] || null === $done['doc'] ) {
			return match ( $done['status'] ) {
				Store::BLOCKED => new Result( Result::BLOCKED, $done['state'] ),
				Store::FAILED => new Result( Result::FAILED ),
				default => new Result( Result::STALE, '', null === $done['doc'] ? 0 : $done['doc']->revision() ),
			};
		}

		/**
		 * Fires after a change of the measurement settings was stored. A page that carries the bootstrap and was kept by a cache still holds the old one until it is dropped, so a cache that wants the change to
		 * show at once drops its pages here. Nothing about a visitor, a consent or a provider's data is passed: only the new revision.
		 *
		 * @param int $revision The revision of the settings that are stored now.
		 */
		do_action( 'magneroseo_tracking_settings_changed', $done['doc']->revision() );

		return new Result( Result::OK, '', $done['doc']->revision() );
	}
}
