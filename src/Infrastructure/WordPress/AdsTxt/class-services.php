<?php
/**
 * Builds the ads.txt services of a site.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\AdsTxt;

use Closure;
use MagneroSEO\Domain\AdsTxt\Limits;
use MagneroSEO\Domain\AdsTxt\Settings;
use MagneroSEO\Domain\Tracking\Identifiers;
use MagneroSEO\Domain\Tracking\Provider;
use MagneroSEO\Domain\Tracking\Settings as TrackingSettings;
use MagneroSEO\Domain\Tracking\Shape;
use MagneroSEO\Infrastructure\WordPress\Connections\OptionDocuments;
use MagneroSEO\Infrastructure\WordPress\Tracking\Services as TrackingServices;
use MagneroSEO\Infrastructure\WordPress\Tracking\Store;

/**
 * The one place that puts the ads.txt services together, so the bootstrap names the stored row (the registered option name) and the permission closure, and gets the services back. Nothing is read, written or sent here:
 * every object is only built. No storage name is written in this class: it is an argument, except that the AdSense publisher ID is read from the row of the visitor measurement (the name the composition gives for it).
 *
 * - management: the switch, the added lines and the state of the address, for administrators (the closure the bootstrap gives: the connections permission);
 * - output: the one address the file is served at (hooked only while the module is on).
 *
 * What the composition has to do (it is not done here): list the row (autoloaded) in the register of owned data and have the uninstaller delete it by its exact name, register the module under the id "ads-txt" with the
 * switch that enabled() reads, and give the management to the screen that holds the AdSense publisher ID.
 */
final class Services {

	/**
	 * Creates the holder.
	 *
	 * @param Management $management The changes and the reads.
	 * @param Output     $output     The address of the file.
	 */
	public function __construct(
		public readonly Management $management,
		public readonly Output $output,
	) {
	}

	/**
	 * The store of the settings: what the bootstrap reads once, from one autoloaded row, to give the module registry its choice. Nothing else of the module is built for it.
	 *
	 * @param string $option The registered name of the settings row.
	 * @return Store<Settings>
	 */
	public static function settings_store( string $option ): Store {
		return new Store(
			new OptionDocuments( $option, true, Limits::SETTINGS_BYTES ),
			static fn (): Settings => Settings::defaults(),
			static fn ( array $document ): ?Settings => Settings::from_stored( $document ),
			static fn ( array $document ): string => Shape::version_state( $document, Settings::VERSION )
		);
	}

	/**
	 * Whether the module switch is on, from the options cache (the row is autoloaded). A row that cannot be read, is damaged or is of a newer version is off: the module is on only for a document that says exactly so.
	 *
	 * @param string $option The registered name of the settings row.
	 */
	public static function enabled( string $option ): bool {
		$doc = self::settings_store( $option )->read( false )['doc'];

		return null !== $doc && true === $doc->enabled();
	}

	/**
	 * The AdSense publisher ID that the visitor measurement keeps, read through the options cache, or null when none is saved or the row cannot be used (damaged, newer, missing).
	 *
	 * @param string $tracking_option The registered name of the visitor measurement's settings row.
	 */
	public static function publisher( string $tracking_option ): ?string {
		$doc = TrackingServices::settings_store( $tracking_option )->read( false )['doc'];

		if ( ! $doc instanceof TrackingSettings ) {
			return null;
		}

		return Identifiers::adsense( $doc->provider( Provider::ADSENSE )->target() );
	}

	/**
	 * The services of the running site.
	 *
	 * @param Names        $names           The registered name of the settings row.
	 * @param string       $tracking_option The registered name of the visitor measurement's settings row (where the AdSense publisher ID is kept).
	 * @param Closure      $can_manage      Returns whether the current person may manage the file (the connections permission).
	 * @param Closure|null $finish          Ends the request after the file was sent; null for the real exit.
	 *
	 * @phpstan-param Closure(): bool $can_manage
	 */
	public static function for_site( Names $names, string $tracking_option, Closure $can_manage, ?Closure $finish = null ): self {
		$settings  = self::settings_store( $names->settings );
		$publisher = static fn (): ?string => self::publisher( $tracking_option );
		$home      = static fn (): string => home_url( '/' );
		$file      = new File();

		return new self(
			new Management( $settings, $publisher, $home, $file, $can_manage ),
			new Output( $settings, $publisher, $home, $finish, $file )
		);
	}
}
