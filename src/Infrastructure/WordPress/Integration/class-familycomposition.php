<?php
/**
 * Puts the AI suggestions, the AI visibility family, the notifications and the visitor measurement together: their stored rows, their modules, their services, their tools and their screens.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Integration;

use Closure;
use MagneroSEO\Domain\AI\Applier;
use MagneroSEO\Admin\AdsTxtPanel;
use MagneroSEO\Admin\AiPanel;
use MagneroSEO\Admin\NotificationsPanel;
use MagneroSEO\Admin\TrackingPanel;
use MagneroSEO\Contracts\Module;
use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\Notifications\Topic;
use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Domain\PageDefaults;
use MagneroSEO\Infrastructure\Lazy;
use MagneroSEO\Infrastructure\WordPress\AI\BatchApprovals;
use MagneroSEO\Infrastructure\WordPress\AI\Names as AiNames;
use MagneroSEO\Infrastructure\WordPress\AI\Services as AiServices;
use MagneroSEO\Infrastructure\WordPress\AdsTxt\Names as AdsTxtNames;
use MagneroSEO\Infrastructure\WordPress\AdsTxt\Services as AdsTxtServices;
use MagneroSEO\Infrastructure\WordPress\AIVisibility\Names as VisibilityNames;
use MagneroSEO\Infrastructure\WordPress\AIVisibility\Services as VisibilityServices;
use MagneroSEO\Infrastructure\WordPress\Access;
use MagneroSEO\Infrastructure\WordPress\Access\Gate;
use MagneroSEO\Infrastructure\WordPress\Analysis\AuditService;
use MagneroSEO\Infrastructure\WordPress\Analysis\Policy\ContentLocale;
use MagneroSEO\Infrastructure\WordPress\Commerce\Dependencies as CommerceDependencies;
use MagneroSEO\Infrastructure\WordPress\Commerce\Functions as CommerceFunctions;
use MagneroSEO\Infrastructure\WordPress\Commerce\PageIds as CommercePageIds;
use MagneroSEO\Infrastructure\WordPress\NotFound\SettingsStore as NotFoundSettings;
use MagneroSEO\Infrastructure\WordPress\NotFound\Store as NotFoundStore;
use MagneroSEO\Infrastructure\WordPress\Notifications\AuditFacts;
use MagneroSEO\Infrastructure\WordPress\Notifications\FactsReader;
use MagneroSEO\Infrastructure\WordPress\Notifications\Names as NotificationsNames;
use MagneroSEO\Infrastructure\WordPress\Notifications\NotFoundFacts;
use MagneroSEO\Infrastructure\WordPress\Notifications\Services as NotificationsServices;
use MagneroSEO\Infrastructure\WordPress\Notifications\SitemapFacts;
use MagneroSEO\Infrastructure\WordPress\PluginInspector;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use MagneroSEO\Infrastructure\WordPress\Tracking\Names as TrackingNames;
use MagneroSEO\Infrastructure\WordPress\Tracking\Services as TrackingServices;
use MagneroSEO\Modules\AdsTxtModule;
use MagneroSEO\Modules\AiModule;
use MagneroSEO\Modules\AiVisibilityModule;
use MagneroSEO\Modules\NotificationsModule;
use MagneroSEO\Modules\TrackingModule;
use WP_Post;
use wpdb;

/**
 * The one place that connects four families that were built as isolated services to the plugin, so that the bootstrap names the objects it already has and gets back what it registers. The eleven stored rows and the one
 * cron hook are named here from the register of owned data (OwnedData), so that the uninstall and the deactivation remove exactly what is written and nothing in the families names a row or a hook itself. A name that
 * the family refuses (Names::of() answers null) leaves that family out entirely: no module, no tool, no screen, never a service under an unregistered name.
 *
 *  - AI suggestions (id "ai"): four rows (the settings, which are autoloaded, the encrypted key, the drafts and the ledger, which are not). The module hooks nothing; what its switch decides is whether the services answer.
 *    The approved writer comes from a deferred factory over the one portability engine. Without that factory the NullApplier fallback keeps drafts pending; the normal single-site boot supplies the journalled and idempotent writer;
 *  - AI visibility (id "ai-visibility"): two rows (the settings, autoloaded, and the samples). The module hooks the address of the llms.txt guide only while it is on; the sampling shares the gateway, the key, the budget and
 *    the consent of the AI suggestions (it is built over their services), and the shop's page defaults keep a cart, a checkout and an account page out of the guide;
 *  - notifications (id "notifications"): four rows (the settings, autoloaded; the outbox, the history and the encrypted webhook, which are not) and the cron hook of the run. The module hooks the callback of that hook only
 *    while it is on; the facts of its three topics are read from the STORED audit state, the sitemap choices and the stored 404 URLs (nothing is requested, run or scanned for them), and the person a delivery runs
 *    under is judged by the role gate again at the moment of sending;
 *  - visitor measurement (id "tracking"): one autoloaded row. The module hooks the enqueue of the one front end script only while it is on; the shop's page defaults keep the cart, checkout and account pages out of it;
 *  - ads.txt (id "ads-txt"): one autoloaded row (the switch and the lines the administrator added). The module hooks the address "/ads.txt" only while it is on, and the file is made from the AdSense publisher ID that the
 *    visitor measurement keeps (read from its row whether or not that module is on) and the added lines. Its form is part of the AdSense ID form of the visitor measurement panel, so it has no panel of its own to place.
 *
 * Everything is off until an administrator switches it on (a stored switch that is exactly true; a missing, damaged or newer row is off), and switching a module on never grants a consent, sends a message, spends a token or
 * starts a measurement: those need a recipient or a webhook, a model, a key and a budget and the consent of a person to the exact payload, or an explicit allow in the browser of a visitor. The services sit behind handles
 * (Lazy) that are built when somebody asks (the module registering while its switch is on, an admin screen on an admin request, a tool after the Guard let its caller in) and are shared by all of them, so the screen,
 * the switch of the overview, the tools and the cron callback see the very same service state. Building a handle only builds objects.
 */
final class FamilyComposition {

	/**
	 * The ids of the five modules in the registry.
	 */
	public const AI            = 'ai';
	public const AI_VISIBILITY = 'ai-visibility';
	public const NOTIFICATIONS = 'notifications';
	public const TRACKING      = 'tracking';
	public const ADS_TXT       = 'ads-txt';

	/**
	 * The panels, built on the first call and kept.
	 *
	 * @var array{ai: AiPanel|null, notifications: NotificationsPanel|null, tracking: TrackingPanel|null}|null
	 */
	private ?array $panels = null;

	/**
	 * Holds the parts; use for_site().
	 *
	 * @param Lazy|null          $ai            The handle of the AI services, null when its names are refused.
	 * @param Lazy|null          $visibility    The handle of the AI visibility services, null when they cannot exist.
	 * @param Lazy|null          $notifications The handle of the notification services, null when its names are refused.
	 * @param Lazy|null          $tracking      The handle of the visitor measurement services, null when its name is refused.
	 * @param Lazy|null          $ads_txt       The handle of the ads.txt services, null when its name is refused.
	 * @param Closure            $can_manage    The connections permission of the gate (administrators only; no role policy delegates it).
	 * @param array<int, Module> $modules       The modules of the wired families, for the registry.
	 *
	 * @phpstan-param list<Module>                     $modules
	 * @phpstan-param Lazy<AiServices>|null            $ai
	 * @phpstan-param Lazy<VisibilityServices>|null    $visibility
	 * @phpstan-param Lazy<NotificationsServices>|null $notifications
	 * @phpstan-param Lazy<TrackingServices>|null      $tracking
	 * @phpstan-param Lazy<AdsTxtServices>|null        $ads_txt
	 */
	private function __construct(
		private readonly ?Lazy $ai,
		private readonly ?Lazy $visibility,
		private readonly ?Lazy $notifications,
		private readonly ?Lazy $tracking,
		private readonly ?Lazy $ads_txt,
		private readonly Closure $can_manage,
		public readonly array $modules,
	) {
	}

	/**
	 * Builds the parts for the running site. Nothing is read, written, scheduled, hooked or sent.
	 *
	 * @param Gate               $gate             The one gate every transport asks.
	 * @param Access             $access           The object rights (the WordPress right on a post).
	 * @param SettingsRepository $settings         The site settings (the sitemap switch and the robots choice the sitemap facts read).
	 * @param PluginInspector    $inspector        The detector of other SEO plugins.
	 * @param wpdb               $database         The database of WordPress (the bounded readers of the llms.txt guide read through it).
	 * @param Closure            $audit            Gives the audit service whose STORED state the audit facts read (called only when the notification services are built).
	 * @param NotFoundStore      $notfound_store   The 404 store (only its count and two single-row pages are read for the facts).
	 * @param NotFoundSettings   $notfound_options The settings of the 404 monitor.
	 * @param string             $plugin_file      The path of the main plugin file (the address of the front end script is made from it).
	 * @param string             $version          The plugin version.
	 * @param PageDefaults|null  $defaults         The page defaults of the optional modules (the shop's cart, checkout and account pages), null for none.
	 *
	 * @phpstan-param Closure(): AuditService $audit
	 * @param Closure|null       $ai_applier Deferred writer over the shared portability engine.
	 * @phpstan-param (Closure(): (Applier|null))|null $ai_applier
	 * @param Closure|null       $ai_batch Deferred approval of a reviewed draft batch, from the same portability graph as the writer; called only when the AI services are built, null for none.
	 * @phpstan-param (Closure(): (BatchApprovals|null))|null $ai_batch
	 * @param ContentLocale|null $locale The locale of the content of a post (the one resolver of the analysis), handed as the very same object to the AI services when they are built (the content reader of the suggestions); not asked and not built early here; null for the site locale, as before.
	 */
	public static function for_site( Gate $gate, Access $access, SettingsRepository $settings, PluginInspector $inspector, wpdb $database, Closure $audit, NotFoundStore $notfound_store, NotFoundSettings $notfound_options, string $plugin_file, string $version, ?PageDefaults $defaults = null, ?Closure $ai_applier = null, ?Closure $ai_batch = null, ?ContentLocale $locale = null ): self {
		$can_manage  = $gate->closure( Permission::CONNECTIONS );
		$can_suggest = $gate->closure( Permission::CONTENT );

		// The four AI rows. The writer is obtained only when this lazy service is built; a missing factory retains the explicit NullApplier fallback.
		$ai_names = AiNames::of( OwnedData::OPTION_AI_SETTINGS, OwnedData::OPTION_AI_KEY, OwnedData::OPTION_AI_DRAFTS, OwnedData::OPTION_AI_LEDGER );
		$ai       = null === $ai_names ? null : new Lazy(
			static fn (): AiServices => AiServices::for_site(
				$ai_names,
				$can_manage,
				$can_suggest,
				static fn ( int $user_id, int $post_id ): bool => $access->user_can_edit_post_with( $user_id, $post_id, Permission::CONTENT ),
				null === $ai_applier ? null : $ai_applier(),
				null,
				null,
				null,
				null === $ai_batch ? null : $ai_batch(),
				$locale
			)
		);

		// The two AI visibility rows. The sampling is built over the AI services (the gateway, the key, the budget and the consent are theirs), so the family needs them.
		$visibility_names = VisibilityNames::of( OwnedData::OPTION_AI_VISIBILITY_SETTINGS, OwnedData::OPTION_AI_VISIBILITY_SAMPLES );
		$visibility       = null === $visibility_names || null === $ai ? null : new Lazy(
			static fn (): VisibilityServices => VisibilityServices::for_site( $visibility_names, $ai->get(), $can_manage, $database, $settings, $defaults )
		);

		// The four rows and the cron hook of the notifications, and the stored facts of their three topics.
		$notification_names = NotificationsNames::of(
			array(
				'settings' => OwnedData::OPTION_NOTIFICATIONS_SETTINGS,
				'outbox'   => OwnedData::OPTION_NOTIFICATIONS_OUTBOX,
				'history'  => OwnedData::OPTION_NOTIFICATIONS_HISTORY,
				'key'      => OwnedData::OPTION_NOTIFICATIONS_KEY,
			),
			OwnedData::CRON_NOTIFICATIONS_TICK
		);
		$notifications      = null === $notification_names ? null : new Lazy(
			static fn (): NotificationsServices => NotificationsServices::for_site(
				$notification_names,
				$can_manage,
				new FactsReader(
					array(
						Topic::SEO_ALERT     => new AuditFacts( $audit() ),
						Topic::SITEMAP_ALERT => new SitemapFacts( $settings, $inspector ),
						Topic::NOTFOUND      => new NotFoundFacts( $notfound_store, $notfound_options ),
					)
				),
				static fn ( int $user_id, string $permission ): bool => $user_id > 0 && $gate->allows_user( $user_id, $permission )
			)
		);

		// The one row of the visitor measurement, with the shop's page defaults and direct shop page IDs so that cart, checkout and account pages are never measured even when the shop module is off.
		$tracking_names = TrackingNames::of( OwnedData::OPTION_TRACKING_SETTINGS );
		$tracking       = null === $tracking_names ? null : new Lazy(
			static function () use ( $tracking_names, $can_manage, $plugin_file, $version, $defaults, $gate ): TrackingServices {
				$api       = new CommerceFunctions();
				$pages     = new CommercePageIds( $api, new CommerceDependencies( $api ) );
				$sensitive = static function ( WP_Post $post ) use ( $pages, $gate ): bool {
					$table = $pages->ids_routed( static fn (): bool => $gate->is_bound() && $gate->in_site() );

					if ( null === $table ) {
						return true;
					}

					$id = (int) $post->ID;

					foreach ( $table as $ids ) {
						if ( in_array( $id, $ids, true ) ) {
							return true;
						}
					}

					return false;
				};

				return TrackingServices::for_site( $tracking_names, $can_manage, $plugin_file, $version, $defaults, null, $sensitive );
			}
		);

		// The one row of the ads.txt file. The AdSense publisher ID in it is read from the row of the visitor measurement (the registered name above), so the file needs that name to be accepted too.
		$ads_txt_names = AdsTxtNames::of( OwnedData::OPTION_ADS_TXT_SETTINGS );
		$ads_txt       = null === $ads_txt_names || null === $tracking_names ? null : new Lazy(
			static fn (): AdsTxtServices => AdsTxtServices::for_site( $ads_txt_names, $tracking_names->settings, $can_manage )
		);

		$modules = array();

		if ( null !== $ai ) {
			$modules[] = new AiModule();
		}

		if ( null !== $visibility ) {
			$modules[] = new AiVisibilityModule( $visibility );
		}

		if ( null !== $notifications ) {
			$modules[] = new NotificationsModule( $notifications, OwnedData::CRON_NOTIFICATIONS_TICK );
		}

		if ( null !== $tracking ) {
			$modules[] = new TrackingModule( $tracking );
		}

		if ( null !== $ads_txt ) {
			$modules[] = new AdsTxtModule( $ads_txt );
		}

		return new self( $ai, $visibility, $notifications, $tracking, $ads_txt, $can_manage, $modules );
	}

	/**
	 * The stored switch of each wired module, which is all the boot reads of these families: one autoloaded row each, read once to give the registry its choice. A module is on only for a stored document that says
	 * exactly so; a row that is missing, damaged or of a newer version is off. A family that is not wired has no entry (the registry has no module of that id).
	 *
	 * @return array<string, bool>
	 */
	public function enabled(): array {
		$out = array();

		if ( null !== $this->ai ) {
			$out[ self::AI ] = AiServices::enabled( OwnedData::OPTION_AI_SETTINGS );
		}

		if ( null !== $this->visibility ) {
			$out[ self::AI_VISIBILITY ] = VisibilityServices::enabled( OwnedData::OPTION_AI_VISIBILITY_SETTINGS );
		}

		if ( null !== $this->notifications ) {
			$out[ self::NOTIFICATIONS ] = NotificationsServices::enabled( OwnedData::OPTION_NOTIFICATIONS_SETTINGS );
		}

		if ( null !== $this->tracking ) {
			$out[ self::TRACKING ] = TrackingServices::enabled( OwnedData::OPTION_TRACKING_SETTINGS );
		}

		if ( null !== $this->ads_txt ) {
			$out[ self::ADS_TXT ] = AdsTxtServices::enabled( OwnedData::OPTION_ADS_TXT_SETTINGS );
		}

		return $out;
	}

	/**
	 * The closure the MCP services are given for the AI suggestions: it answers the very services of the screen, and is called only by a tool that already passed the Guard. Null when the family is not wired.
	 *
	 * @return (Closure(): AiServices)|null
	 */
	public function ai_mcp(): ?Closure {
		$handle = $this->ai;

		return null === $handle ? null : static fn (): AiServices => $handle->get();
	}

	/**
	 * The closure the MCP services are given for the AI visibility family (null when it is not wired).
	 *
	 * @return (Closure(): VisibilityServices)|null
	 */
	public function visibility_mcp(): ?Closure {
		$handle = $this->visibility;

		return null === $handle ? null : static fn (): VisibilityServices => $handle->get();
	}

	/**
	 * The closure the MCP services are given for the notifications (null when they are not wired).
	 *
	 * @return (Closure(): NotificationsServices)|null
	 */
	public function notifications_mcp(): ?Closure {
		$handle = $this->notifications;

		return null === $handle ? null : static fn (): NotificationsServices => $handle->get();
	}

	/**
	 * The closure the MCP services are given for the visitor measurement (null when it is not wired).
	 *
	 * @return (Closure(): TrackingServices)|null
	 */
	public function tracking_mcp(): ?Closure {
		$handle = $this->tracking;

		return null === $handle ? null : static fn (): TrackingServices => $handle->get();
	}

	/**
	 * The management of one family as a closure for the switches of the overview (the very object the screen and the tools use), called only when a switch is read or changed; null when the family is not wired.
	 *
	 * @param string $id One of AI, AI_VISIBILITY, NOTIFICATIONS, TRACKING, ADS_TXT.
	 */
	public function control( string $id ): ?Closure {
		$handle = match ( $id ) {
			self::AI => $this->ai,
			self::AI_VISIBILITY => $this->visibility,
			self::NOTIFICATIONS => $this->notifications,
			self::TRACKING => $this->tracking,
			self::ADS_TXT => $this->ads_txt,
			default => null,
		};

		return null === $handle ? null : static fn (): object => $handle->get()->management;
	}

	/**
	 * The panels of the families, on an admin request: the AI sections and the notifications go to the Connections screen, the visitor measurement to the Analytics screen. Each is built over the very services the
	 * tools and the switches use, with the connections permission as its capability; none prints, hooks or reads anything until the screen that holds it is the page (their form targets are hooked by the screens that
	 * hold them). A family that is not wired has no panel.
	 *
	 * @return array{ai: AiPanel|null, notifications: NotificationsPanel|null, tracking: TrackingPanel|null}
	 */
	public function panels(): array {
		if ( null === $this->panels ) {
			$this->panels = array(
				'ai'            => null === $this->ai ? null : new AiPanel( $this->ai->get(), null === $this->visibility ? null : $this->visibility->get(), $this->can_manage ),
				'notifications' => null === $this->notifications ? null : new NotificationsPanel( $this->notifications->get()->management, $this->can_manage ),
				// The ads.txt form is printed inside the AdSense ID form of the visitor measurement, and its form target is hooked with that panel's: the panel is handed to it.
				'tracking'      => null === $this->tracking ? null : new TrackingPanel( $this->tracking->get()->management, $this->can_manage, null === $this->ads_txt ? null : new AdsTxtPanel( $this->ads_txt->get()->management, $this->can_manage ) ),
			);
		}

		return $this->panels;
	}
}
