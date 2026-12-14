<?php
/**
 * The central Google broker services of one site graph.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

use Closure;
use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\Analytics\Reports;
use MagneroSEO\Infrastructure\WordPress\Connections\OptionDocuments;
use MagneroSEO\Infrastructure\WordPress\Connections\PrefsStore;
use MagneroSEO\Infrastructure\WordPress\OptionRowFrame;
use MagneroSEO\Infrastructure\WordPress\Platform\PlatformConfig;
use MagneroSEO\Infrastructure\WordPress\Platform\PlatformServices;

/**
 * The holder and the one factory of the central broker parts of a site, built by Connections\Services::for_site() inside the facade of ONE graph (nothing is kept in a static field, and the caller of the facade memoizes it). It is made of
 * the accepted pieces only: BrokerStore, BrokerReportCache, a BrokerAuthority from the DEDICATED PlatformServices::broker_authority() factory (never the ambient memoized PlatformService, never the platform state of another frame), the
 * BrokerClient, BrokerReports (central reports), BrokerManagement and the ReportsRouter over the direct service and the central one.
 *
 * Construction effects. The two registered row names are HANDED IN by the integration (OwnedData::OPTION_CONNECTIONS_BROKER and OPTION_ANALYTICS_BROKER_CACHE); this class has no default or fallback name. Each row gets its own
 * OptionDocuments, never autoloaded, with the exact bound of its store (BrokerStore::MAX_BYTES, BrokerReportCache::MAX_BYTES) and its own copy of the one OptionRowFrame the facade captured, so a graph made in one site works only there.
 * No owned row is read or written, no request is sent, no token is touched, and nothing is hooked, scheduled or queued. The only environment reads are the ones the dedicated authority factory makes by contract (it pins its own site frame
 * and loads the server-owned PlatformConfig: constants and the operator filter, no option, no secret) and the construction of the client, which loads the same configuration; a configuration whose origin does not fit stays unusable and every
 * call then refuses (fail closed). The backend is not chosen here: it is resolved from the store row by the ReportsRouter at each use.
 *
 * Narrow rights, one each, and none grants another:
 *  - reports (BrokerReports): the right to read reports (the closure of the REPORTS permission) and the module switch read from its row at operation time (PrefsStore::enabled_now());
 *  - management (BrokerManagement): the connections right only, and it may synchronize while the module is off; nothing here lets the report right manage the backend or the pin;
 *  - router (ReportsRouter): the right to read reports; the direct service keeps its own module and permission handling.
 *
 * The authority's trusted policy (function ( string $operation, int $actor ): bool) is built here and is the only place that says which operation may be signed: STATUS for a person who currently holds the connections right OR the report right
 * (the status is also what identity checks use, and nothing but BrokerManagement and the local identity read ask for it); REPORT_GSC and REPORT_GA4 for a person who holds the report right while the module is on and the stored backend is
 * "central"; the six connect and account routes (authorize, read and finalize an authorization, properties, mapping, unlink) for a person who holds the connections right; the inspection and the watch routes, and every
 * unknown operation, are CLOSED for now. The policy first requires a positive actor that is exactly the current user, asks the rights of THAT user (the role policy closure, never the
 * request), reads the module and the store, and requires the same actor to still be the current user afterwards; the authority checks the actor again around its own callbacks. The policy and the actor closures are trusted, must be pure reads
 * and must not write: that is a contract of the composition, not something enforced here.
 *
 * This composition is PARTIAL and SOURCE-ONLY: the Google tools (URL Inspection, the keyword watchlist, PageSpeed) stay on their direct services and nothing says they are connected centrally; no screen, setup step or MCP tool offers the backend
 * choice or the synchronization yet. Rolling it out is blocked until the backend UI and the GoogleTools adapter and guards exist. Nothing has been run.
 */
final class BrokerServices {

	/**
	 * Creates the holder; use for_site().
	 *
	 * @param BrokerStore                 $store      The explicit backend and the saved pin.
	 * @param BrokerReportCache           $cache      The derived tables.
	 * @param BrokerReports               $central    The central implementation of the Reports port.
	 * @param BrokerManagement            $management The explicit management (choice, synchronization, pin).
	 * @param ReportsRouter               $router     The Reports port over the direct and the central implementation.
	 * @param BrokerLinking|null          $linking    The one-click Google connection (connect, complete, choose the properties, disconnect); none when the holder is made without it.
	 * @param BrokerSiteVerification|null $site       The "add this site to Search Console" flow (verification token, meta tag, verification, new property); none when the holder is made without it.
	 * @param BrokerAdsense|null          $adsense    The AdSense earnings of the connected Google account (the card of the Analytics screen: what is kept, and the explicit refresh); none when the holder is made without it.
	 * @param BrokerSitemaps|null         $sitemaps   The sitemap submission to Search Console (the row of the Sitemap screen: the listing, the submission and the automatic one); none when the holder is made without a record name.
	 */
	public function __construct(
		public readonly BrokerStore $store,
		public readonly BrokerReportCache $cache,
		public readonly BrokerReports $central,
		public readonly BrokerManagement $management,
		public readonly ReportsRouter $router,
		public readonly ?BrokerLinking $linking = null,
		public readonly ?BrokerSiteVerification $site = null,
		public readonly ?BrokerAdsense $adsense = null,
		public readonly ?BrokerSitemaps $sitemaps = null,
	) {
	}

	/**
	 * Builds the holder for the site of the captured frame.
	 *
	 * @param string         $store_name   The registered name of the backend row (OwnedData::OPTION_CONNECTIONS_BROKER).
	 * @param string         $cache_name   The registered name of the broker cache row (OwnedData::OPTION_ANALYTICS_BROKER_CACHE).
	 * @param OptionRowFrame $frame        The frame the facade captured (pinned or closed); each row works on its own copy.
	 * @param Reports        $direct       The direct implementation of the Reports port.
	 * @param PrefsStore     $prefs        The module switch.
	 * @param Closure        $can_manage   Returns whether the current person may manage the connections (the CONNECTIONS permission).
	 * @param Closure        $can_view     Returns whether the current person may read reports (the REPORTS permission).
	 * @param Closure        $allows       function ( int $user, string $permission ): bool, the role policy for a given person (what the authority's policy asks).
	 * @param string|null    $sitemap_name The registered name of the sitemap submission row (OwnedData::OPTION_SITEMAP_GOOGLE); none leaves the sitemap service out.
	 */
	public static function for_site( string $store_name, string $cache_name, OptionRowFrame $frame, Reports $direct, PrefsStore $prefs, Closure $can_manage, Closure $can_view, Closure $allows, ?string $sitemap_name = null ): self {
		$store         = new BrokerStore( new OptionDocuments( $store_name, false, BrokerStore::MAX_BYTES, $frame ) );
		$cache         = new BrokerReportCache( new OptionDocuments( $cache_name, false, BrokerReportCache::MAX_BYTES, $frame ) );
		$platform      = new PlatformServices( static fn (): bool => false );
		$authority     = $platform->broker_authority( self::policy( $store, $prefs, $allows ) );
		$client        = new BrokerClient( PlatformConfig::load(), $authority );
		$central       = new BrokerReports( $authority, $client, $store, $cache, $can_view, static fn (): bool => $prefs->enabled_now() );
		$managing      = new BrokerManagement( $authority, $client, $store, $can_manage );
		$adsense_cache = new BrokerAdsenseCache();
		$linking       = new BrokerLinking(
			$authority,
			$client,
			$managing,
			new BrokerLinkStore( static fn (): string => wp_salt( 'auth' ) . wp_salt( 'secure_auth' ) ),
			PlatformConfig::load(),
			$can_manage,
			module_on: static fn (): bool => $prefs->enabled_now(),
			enable: static fn (): string => $prefs->set( true ),
			on_adsense_change: static fn ( string $installation ) => $adsense_cache->clear( $installation )
		);

		return new self(
			$store,
			$cache,
			$central,
			$managing,
			new ReportsRouter( $direct, $central, $store, $can_view ),
			$linking,
			new BrokerSiteVerification( $authority, $client, $linking, $can_manage ),
			// The AdSense earnings: the reports right while the module is on and the central source is chosen (the same conditions as the central reports), with its own site-side cache.
			new BrokerAdsense(
				$authority,
				$client,
				$adsense_cache,
				static fn (): bool => true === $can_view() && $prefs->enabled_now() && BrokerStore::CENTRAL === $store->backend( true )
			),
			// The sitemap submission: the connections right (it changes what Search Console holds for this site), with its own small record (the automatic switch and the last result; never autoloaded).
			null === $sitemap_name ? null : new BrokerSitemaps(
				$authority,
				$client,
				$store,
				new BrokerSitemapStore( new OptionDocuments( $sitemap_name, false, BrokerSitemapStore::MAX_BYTES, $frame ) ),
				$can_manage
			)
		);
	}

	/**
	 * The trusted policy of the authority: which operation may be signed for which person.
	 *
	 * @param BrokerStore $store  The explicit backend.
	 * @param PrefsStore  $prefs  The module switch.
	 * @param Closure     $allows function ( int $user, string $permission ): bool.
	 * @return Closure function ( string $operation, int $actor ): bool
	 */
	private static function policy( BrokerStore $store, PrefsStore $prefs, Closure $allows ): Closure {
		return static function ( string $operation, int $actor ) use ( $store, $prefs, $allows ): bool {
			if ( ! self::is_current( $actor ) ) {
				return false;
			}

			$may = static fn ( string $permission ): bool => true === $allows( $actor, $permission );

			$permitted = match ( $operation ) {
				BrokerRoute::STATUS => $may( Permission::CONNECTIONS ) || $may( Permission::REPORTS ),
				// The AdSense earnings are a report too: the same right, module switch and central source as the Search Console and Analytics reports.
				BrokerRoute::REPORT_GSC, BrokerRoute::REPORT_GA4, BrokerRoute::ADSENSE => $may( Permission::REPORTS ) && $prefs->enabled_now() && BrokerStore::CENTRAL === $store->backend( true ),
				// The connect and account routes change what the broker holds for this site: only a person who holds the connections right (never the report right alone), whatever the saved backend (a connection is made
				// before the central backend is chosen) and whether the module switch is on.
				BrokerRoute::AUTHORIZE, BrokerRoute::AUTH_READ, BrokerRoute::AUTH_FINALIZE, BrokerRoute::PROPERTIES, BrokerRoute::MAPPING, BrokerRoute::UNLINK, BrokerRoute::SITE_TOKEN, BrokerRoute::SITE_VERIFY, BrokerRoute::SITEMAPS, BrokerRoute::SITEMAP_SUBMIT => $may( Permission::CONNECTIONS ),
				default => false,
			};

			return $permitted && self::is_current( $actor );
		};
	}

	/**
	 * Whether the positive actor still is the current user. It reads the live current user, and the rights and the store read in between may change it, so each call is a new question and is impure:
	 * the check before the rights and the one after them must both run.
	 *
	 * @phpstan-impure
	 *
	 * @param int $actor The person the policy was asked for.
	 */
	private static function is_current( int $actor ): bool {
		return $actor > 0 && get_current_user_id() === $actor;
	}
}
