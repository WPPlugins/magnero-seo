<?php
/**
 * Builds the AI visibility services of a site.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\AIVisibility;

use Closure;
use MagneroSEO\Domain\AI\Shape;
use MagneroSEO\Domain\AIVisibility\Limits;
use MagneroSEO\Domain\AIVisibility\Samples;
use MagneroSEO\Domain\AIVisibility\Settings;
use MagneroSEO\Domain\PageDefaults;
use MagneroSEO\Infrastructure\WordPress\AI\Services as AiServices;
use MagneroSEO\Infrastructure\WordPress\AI\Store;
use MagneroSEO\Infrastructure\WordPress\Connections\Context;
use MagneroSEO\Infrastructure\WordPress\Connections\OptionDocuments;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use MagneroSEO\Infrastructure\WordPress\Sitemap\MetaRows;
use MagneroSEO\Infrastructure\WordPress\Sitemap\SourceQuery;
use wpdb;

/**
 * The one place that puts the AI visibility services together, so the bootstrap names the two stored rows (the registered option names), the permission closure, the AI services whose consent, budget, key and gateway the
 * sampling shares, the database, the settings of the site and the optional page defaults of a shop, and gets the services back. Nothing is read, written or sent here: every object is only built, except that the
 * metadata reader of the pages is MetaRows::pinned(), bound to the site this was called on before anything else is built (its metadata reader refuses with a fixed error when it is reached on another site, and a site that
 * cannot be proven gives a reader that is closed for good). That binds this one reader only: a path that never reaches it is not refused, and the query, the settings, the option stores, the permission and the gateway are not guarded by that frame. No storage name is written
 * in this class: they are all arguments.
 *
 * - management: the settings and the llms.txt guide, for administrators (the closure the bootstrap gives: the connections permission);
 * - sampling: the brand sampling (preview, consented run, samples), for the same administrators;
 * - output: the one address the guide is served at (hooked only while the module is on).
 *
 * What the composition has to do (it is not done here): list the two rows (settings autoloaded, the other not) in the register of owned data, register the module under the id "ai-visibility" with the switch that enabled()
 * reads, hand the shop's PageDefaults so that a cart, a checkout or an account page is never named in the guide, and name the tools of AiVisibilitySpec in the MCP catalog with the handler that takes these services.
 */
final class Services {

	/**
	 * Creates the holder.
	 *
	 * @param Management $management The settings and the guide.
	 * @param Sampling   $sampling   The brand sampling.
	 * @param LlmsOutput $output     The address of the guide.
	 */
	public function __construct(
		public readonly Management $management,
		public readonly Sampling $sampling,
		public readonly LlmsOutput $output,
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
	 * @param Names              $names      The registered names of the rows.
	 * @param AiServices         $ai         The services of the AI family (its gateway and its settings).
	 * @param Closure            $can_manage Returns whether the current person may manage the AI visibility (the connections permission).
	 * @param wpdb               $database   The database of WordPress (the global one: the bounded readers of the posts read through it).
	 * @param SettingsRepository $site       The settings of the site (what the indexing decision reads).
	 * @param PageDefaults|null  $defaults   The defaults of single pages that optional modules know (the shop's cart, checkout and account pages), null for none.
	 * @param Closure|null       $finish     Ends the request after the guide was sent; null for the real exit.
	 *
	 * @phpstan-param Closure(): bool $can_manage
	 */
	public static function for_site( Names $names, AiServices $ai, Closure $can_manage, wpdb $database, SettingsRepository $site, ?PageDefaults $defaults = null, ?Closure $finish = null ): self {
		$meta_rows = MetaRows::pinned( $database );

		$context   = Context::for_request( '' );
		$settings  = self::settings_store( $names->settings );
		$samples   = new Store(
			new OptionDocuments( $names->samples, false, Limits::SAMPLES_BYTES ),
			static fn (): Samples => Samples::defaults(),
			static fn ( array $document ): ?Samples => Samples::from_stored( $document ),
			static fn ( array $document ): string => Shape::version_state( $document, Samples::VERSION )
		);
		$guide     = new LlmsGuide( new SourceQuery( $database ), $meta_rows, $site, $defaults );
		$site_name = static fn (): string => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$home      = static fn (): string => home_url( '/' );

		return new self(
			new Management( $settings, $samples, $guide, $context, $site_name, $home, $can_manage ),
			new Sampling( $settings, $samples, $ai->settings, $ai->gateway, $context, $can_manage ),
			new LlmsOutput( $settings, $guide, $site_name, $finish )
		);
	}
}
