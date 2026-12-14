<?php
/**
 * Builds the visitor measurement services of a site.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Tracking;

use Closure;
use MagneroSEO\Domain\PageDefaults;
use MagneroSEO\Domain\Tracking\Limits;
use MagneroSEO\Domain\Tracking\Settings;
use MagneroSEO\Domain\Tracking\Shape;
use MagneroSEO\Infrastructure\WordPress\Connections\OptionDocuments;

/**
 * The one place that puts the measurement services together, so the bootstrap names the stored row (the registered option name), the permission closure, the path and version of the plugin and the optional page
 * defaults of a shop, and gets the services back. Nothing is read, written or sent here: every object is only built. No storage name is written in this class: it is an argument.
 *
 * - management: every change and every read of the module, for administrators (the closure the bootstrap gives: the connections permission);
 * - output: what a front end request carries (the one script and its closed bootstrap, or nothing).
 *
 * What the composition has to do (it is not done here): list the row (autoloaded) in the register of owned data and have the uninstaller delete it by its exact name, register the module under the id "tracking" with the
 * switch that enabled() reads, hand the shop's PageDefaults (and, if another module restricts pages, the closure for it) so that a cart, a checkout or an account page is never measured, list the script
 * assets/tracking/consent.js in the build, and give the management to the administration screen, the MCP tools, the command line and the settings file.
 */
final class Services {

	/**
	 * Creates the holder.
	 *
	 * @param Management   $management The changes and the reads.
	 * @param ClientOutput $output     What a front end request carries.
	 */
	public function __construct(
		public readonly Management $management,
		public readonly ClientOutput $output,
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
	 * The services of the running site.
	 *
	 * @param Names             $names       The registered name of the settings row.
	 * @param Closure           $can_manage  Returns whether the current person may manage the measurement (the connections permission).
	 * @param string            $plugin_file Path of the main plugin file, from which the address of the script is made.
	 * @param string            $version     The plugin version, added to the address of the script.
	 * @param PageDefaults|null $defaults    The defaults of single pages that optional modules know (the shop's cart, checkout and account pages), null for none.
	 * @param Closure|null      $restricted  Takes the post of the main query (a WP_Post, or null) and returns whether another module restricts the page; null for none.
	 * @param Closure|null      $sensitive   Takes the post of the main query (a WP_Post) and returns whether it is a sensitive page (such as a shop cart, checkout or account page) even when noindex defaults are off; null for none.
	 *
	 * @phpstan-param Closure(): bool $can_manage
	 * @phpstan-param (Closure(\WP_Post|null): bool)|null $restricted
	 * @phpstan-param (Closure(\WP_Post): bool)|null $sensitive
	 */
	public static function for_site( Names $names, Closure $can_manage, string $plugin_file, string $version, ?PageDefaults $defaults = null, ?Closure $restricted = null, ?Closure $sensitive = null ): self {
		$settings = self::settings_store( $names->settings );
		$output   = new ClientOutput( $settings, new RequestFacts( $defaults, $restricted, $sensitive ), new ClientAssets( $plugin_file, $version ) );

		return new self( new Management( $settings, new ConsentProbe(), $can_manage ), $output );
	}
}
