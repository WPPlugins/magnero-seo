<?php
/**
 * The services the MCP tools delegate to, and the handlers that call them.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\MCP;

use Closure;
use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\MCP\Tool;
use MagneroSEO\Infrastructure\WordPress\Access;
use MagneroSEO\Infrastructure\WordPress\Access\Administration;
use MagneroSEO\Infrastructure\WordPress\Access\Gate;
use MagneroSEO\Infrastructure\WordPress\AI\Services as AiServices;
use MagneroSEO\Infrastructure\WordPress\AIVisibility\Services as AiVisibilityServices;
use MagneroSEO\Infrastructure\WordPress\Analysis\AnalysisFactory;
use MagneroSEO\Infrastructure\WordPress\Commerce\CommerceManagement;
use MagneroSEO\Infrastructure\WordPress\Connections\Services as ConnectionServices;
use MagneroSEO\Infrastructure\WordPress\Crawler\Management as CrawlerManagement;
use MagneroSEO\Infrastructure\WordPress\Diagnostics\Management as DiagnosticsManagement;
use MagneroSEO\Infrastructure\WordPress\IndexNow\Services as IndexNowServices;
use MagneroSEO\Infrastructure\WordPress\Local\LocationManagement;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use MagneroSEO\Infrastructure\WordPress\MigrationService;
use MagneroSEO\Infrastructure\WordPress\NotFound\Management as NotFoundManagement;
use MagneroSEO\Infrastructure\WordPress\Notifications\Management as NotificationsManagement;
use MagneroSEO\Infrastructure\WordPress\Notifications\Services as NotificationsServices;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use MagneroSEO\Infrastructure\WordPress\PluginInspector;
use MagneroSEO\Infrastructure\WordPress\Portability\Services as PortabilityServices;
use MagneroSEO\Infrastructure\WordPress\Presentation\Management as PresentationManagement;
use MagneroSEO\Infrastructure\WordPress\Redirects\Management as RedirectsManagement;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\Management as SchemaManagement;
use MagneroSEO\Infrastructure\WordPress\Setup\Guide;
use MagneroSEO\Infrastructure\WordPress\Setup\ProgressStore;
use MagneroSEO\Infrastructure\WordPress\Setup\RepositoryPort;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use MagneroSEO\Infrastructure\WordPress\SocialImageDiagnostics;
use MagneroSEO\Infrastructure\WordPress\SpecialSitemaps\Management as SpecialManagement;
use MagneroSEO\Infrastructure\WordPress\Technical\Management as TechnicalManagement;
use MagneroSEO\Infrastructure\WordPress\Tracking\Management as TrackingManagement;
use MagneroSEO\Infrastructure\WordPress\Tracking\Services as TrackingServices;
use MagneroSEO\Modules\Registry;

/**
 * One holder for everything a handler needs, built by the bootstrap from objects that already exist. Nothing is read or built at construction: the
 * services that need work to exist (the analysis factory, the connections, IndexNow, the management services of the redirects, the 404 log, the locations,
 * the shop, the advanced schema, the technical module, the link checker, the news, video and podcast outputs and the portability family) come as closures and are called the first time a handler that already
 * passed the Guard asks for them, never at boot and never for a caller that was refused. A closure the bootstrap leaves null means that part of the plugin is not wired: its tools are
 * listed, shown as "not wired" and never registered. The role Administration and the setup Guide are built here from the gate and the settings repository, only when a handler asks.
 *
 * Every handler is built lazily too, one per family.
 */
final class Services implements Handlers {

	/**
	 * What was built so far, by key.
	 *
	 * @var array<string, object>
	 */
	private array $built = array();

	/**
	 * Creates the holder.
	 *
	 * @param SettingsRepository $settings    The settings repository.
	 * @param MetaRepository     $post_meta   The post meta repository.
	 * @param MetaRepository     $term_meta   The term meta repository.
	 * @param ObjectSupport      $support     The supported post types and taxonomies.
	 * @param Access             $access      The object rights and the role policy.
	 * @param Gate               $gate        The gate over the role policy.
	 * @param PluginInspector    $inspector   The detector of other SEO plugins.
	 * @param MigrationService   $migration   The data migration service.
	 * @param Closure            $registry    Gives the module Registry.
	 * @param PrefsStore         $prefs       The switches of the MCP server.
	 * @param Closure|null       $analysis    Gives the AnalysisFactory.
	 * @param Closure|null       $connections Gives the connections Services, built lazily by the caller.
	 * @param Closure|null       $redirects   Gives the redirect rules Management, built with the redirects permission.
	 * @param Closure|null       $notfound    Gives the 404 log Management.
	 * @param Closure|null       $local       Gives the LocationManagement, built with the local permission.
	 * @param Closure|null       $commerce    Gives the CommerceManagement.
	 * @param Closure|null       $indexnow    Gives the IndexNow Services, built lazily by the caller.
	 * @param Closure|null       $schema      Gives the Management of the advanced schema (the very object the editor box, the template screen and the page output use), built lazily by the caller.
	 * @param Closure|null       $technical   Gives the Management of the technical module (the very object its screen and its editor boxes use), built lazily by the caller.
	 * @param Closure|null       $crawler     Gives the Management of the link checker (the very object its section and its queue use), built lazily by the caller.
	 * @param Closure|null       $special     Gives the Management of the news, video and podcast outputs (the very object its screen and its editor box use), built lazily by the caller.
	 * @param Closure|null       $portability Gives the Services of the portability family (the very facade the Data screen and the revision recorder use), or null while it cannot be built; the closure itself is null where the family is not offered (a multisite network).
	 * @param Closure|null       $diagnostics Gives the Management of the diagnostics (the very object its section of the audit screen uses), built lazily by the caller.
	 * @param Closure|null       $projection  Gives the Management of the public SEO output (the very object its screen uses), built lazily by the caller.
	 * @param Closure|null       $ai          Gives the Services of the AI suggestions (the very object its section of the Connections screen uses), built lazily by the caller; null while the family is not wired.
	 * @param Closure|null       $ai_visibility Gives the Services of the AI visibility family (the llms.txt guide and the brand sampling), built lazily by the caller; null while the family is not wired.
	 * @param Closure|null       $notifications Gives the Services of the notifications (the very object its section and its cron callback use), built lazily by the caller; null while the family is not wired.
	 * @param Closure|null       $tracking    Gives the Services of the visitor measurement (the very object its section and its front end output use), built lazily by the caller; null while the family is not wired.
	 * @param Closure|null       $social_image Gives the SocialImageDiagnostics (the very service the REST diagnostics route uses), built lazily by the caller and only after the Guard passed; null while it is not wired.
	 */
	public function __construct(
		public readonly SettingsRepository $settings,
		public readonly MetaRepository $post_meta,
		public readonly MetaRepository $term_meta,
		public readonly ObjectSupport $support,
		public readonly Access $access,
		public readonly Gate $gate,
		public readonly PluginInspector $inspector,
		public readonly MigrationService $migration,
		private readonly Closure $registry,
		public readonly PrefsStore $prefs,
		private readonly ?Closure $analysis = null,
		private readonly ?Closure $connections = null,
		private readonly ?Closure $redirects = null,
		private readonly ?Closure $notfound = null,
		private readonly ?Closure $local = null,
		private readonly ?Closure $commerce = null,
		private readonly ?Closure $indexnow = null,
		private readonly ?Closure $schema = null,
		private readonly ?Closure $technical = null,
		private readonly ?Closure $crawler = null,
		private readonly ?Closure $special = null,
		private readonly ?Closure $portability = null,
		private readonly ?Closure $diagnostics = null,
		private readonly ?Closure $projection = null,
		private readonly ?Closure $ai = null,
		private readonly ?Closure $ai_visibility = null,
		private readonly ?Closure $notifications = null,
		private readonly ?Closure $tracking = null,
		private readonly ?Closure $social_image = null,
	) {
	}

	/**
	 * Whether the parts a tool needs are wired.
	 *
	 * @param Tool $tool The tool.
	 */
	public function wired( Tool $tool ): bool {
		return match ( self::needs( $tool ) ) {
			'analysis' => null !== $this->analysis,
			'connections' => null !== $this->connections,
			'redirects' => null !== $this->redirects,
			'notfound' => null !== $this->notfound,
			'local' => null !== $this->local,
			'commerce' => null !== $this->commerce,
			'indexnow' => null !== $this->indexnow,
			'schema' => null !== $this->schema,
			'technical' => null !== $this->technical,
			'crawler' => null !== $this->crawler,
			'special' => null !== $this->special,
			'portability' => null !== $this->portability,
			'diagnostics' => null !== $this->diagnostics,
			'presentation' => null !== $this->projection,
			'ai' => null !== $this->ai,
			'ai_visibility' => null !== $this->ai_visibility,
			'notifications' => null !== $this->notifications,
			'tracking' => null !== $this->tracking,
			default => true,
		};
	}

	/**
	 * The part a tool needs from the bootstrap: a key of the closures, or an empty text when it needs none.
	 *
	 * @param Tool $tool The tool.
	 */
	public static function needs( Tool $tool ): string {
		return match ( true ) {
			Tool::FAMILY_ANALYSIS === $tool->family => 'analysis',
			Tool::FAMILY_CONNECTIONS === $tool->family => 'connections',
			Tool::FAMILY_INDEXNOW === $tool->family => 'indexnow',
			Tool::FAMILY_SCHEMA === $tool->family => 'schema',
			Tool::FAMILY_TECHNICAL === $tool->family => 'technical',
			Tool::FAMILY_CRAWLER === $tool->family => 'crawler',
			Tool::FAMILY_SPECIAL_SITEMAPS === $tool->family => 'special',
			Tool::FAMILY_PORTABILITY === $tool->family => 'portability',
			Tool::FAMILY_DIAGNOSTICS === $tool->family => 'diagnostics',
			Tool::FAMILY_PRESENTATION === $tool->family => 'presentation',
			Tool::FAMILY_AI === $tool->family => 'ai',
			Tool::FAMILY_AI_VISIBILITY === $tool->family => 'ai_visibility',
			Tool::FAMILY_NOTIFICATIONS === $tool->family => 'notifications',
			Tool::FAMILY_TRACKING === $tool->family => 'tracking',
			str_starts_with( $tool->name, 'redirects-' ) => 'redirects',
			str_starts_with( $tool->name, 'notfound-' ) => 'notfound',
			str_starts_with( $tool->name, 'local-' ) => 'local',
			str_starts_with( $tool->name, 'commerce-' ) => 'commerce',
			default => '',
		};
	}

	/**
	 * The handler of a family, built the first time it is asked for.
	 *
	 * @param string $family One of the Tool::FAMILY constants.
	 */
	public function handler( string $family ): ?Handler {
		$handler = $this->once(
			'handler_' . $family,
			fn (): ?Handler => match ( $family ) {
				Tool::FAMILY_SITE => new SiteHandler( $this ),
				Tool::FAMILY_ACCESS => new AccessHandler( $this ),
				Tool::FAMILY_SEO => new ObjectHandler( $this ),
				Tool::FAMILY_REDIRECTS => new RedirectHandler( $this ),
				Tool::FAMILY_LOCAL => new LocalHandler( $this ),
				Tool::FAMILY_ANALYSIS => new AnalysisHandler( $this ),
				Tool::FAMILY_CONNECTIONS => new ConnectionHandler( $this ),
				Tool::FAMILY_INDEXNOW => new IndexNowHandler( $this ),
				Tool::FAMILY_SCHEMA => $this->schema_handler(),
				Tool::FAMILY_TECHNICAL => $this->technical_handler(),
				Tool::FAMILY_CRAWLER => $this->crawler_handler(),
				Tool::FAMILY_SPECIAL_SITEMAPS => $this->special_sitemaps_handler(),
				Tool::FAMILY_PORTABILITY => $this->portability_handler(),
				Tool::FAMILY_DIAGNOSTICS => $this->diagnostics_handler(),
				Tool::FAMILY_PRESENTATION => $this->presentation_handler(),
				Tool::FAMILY_AI => null === $this->ai ? null : new AiHandler( fn (): ?AiServices => $this->ai() ),
				Tool::FAMILY_AI_VISIBILITY => null === $this->ai_visibility ? null : new AiVisibilityHandler( fn (): ?AiVisibilityServices => $this->ai_visibility() ),
				Tool::FAMILY_NOTIFICATIONS => null === $this->notifications ? null : new NotificationsHandler( fn (): ?NotificationsManagement => $this->notifications()?->management ),
				Tool::FAMILY_TRACKING => null === $this->tracking ? null : new TrackingHandler( fn (): ?TrackingManagement => $this->tracking()?->management ),
				default => null,
			}
		);

		return $handler instanceof Handler ? $handler : null;
	}

	/**
	 * The rights the Guard asks: the object rights of WordPress and the role policy, through Access.
	 */
	public function rights(): Rights {
		$value = $this->once( 'rights', fn (): Rights => new AccessRights( $this->access ) );

		return $value instanceof Rights ? $value : new AccessRights( $this->access );
	}

	/**
	 * The module registry.
	 */
	public function registry(): Registry {
		return ( $this->registry )();
	}

	/**
	 * The analysis factory, null when it is not wired.
	 */
	public function analysis(): ?AnalysisFactory {
		$value = $this->call( 'analysis', $this->analysis );

		return $value instanceof AnalysisFactory ? $value : null;
	}

	/**
	 * The connections services, null when they are not wired.
	 */
	public function connections(): ?ConnectionServices {
		$value = $this->call( 'connections', $this->connections );

		return $value instanceof ConnectionServices ? $value : null;
	}

	/**
	 * The IndexNow services, null when they are not wired.
	 */
	public function indexnow(): ?IndexNowServices {
		$value = $this->call( 'indexnow', $this->indexnow );

		return $value instanceof IndexNowServices ? $value : null;
	}

	/**
	 * The management of the advanced schema (the entries of a post and the template library), null when it is not wired. The same object serves the editor box, the
	 * template screen and the page output; every operation of it asks the rights it was built with.
	 */
	public function schema(): ?SchemaManagement {
		$value = $this->call( 'schema', $this->schema );

		return $value instanceof SchemaManagement ? $value : null;
	}

	/**
	 * The management of the technical module (the site settings and the advanced robots directives of a post or a term), null when it is not wired. The same object serves its screen and
	 * its editor boxes; every operation of it asks the rights it was built with.
	 */
	public function technical(): ?TechnicalManagement {
		$value = $this->call( 'technical', $this->technical );

		return $value instanceof TechnicalManagement ? $value : null;
	}

	/**
	 * The management of the link checker, null when it is not wired. The same object serves its section of the links screen and its queue; every operation of it asks who is asking.
	 */
	public function crawler(): ?CrawlerManagement {
		$value = $this->call( 'crawler', $this->crawler );

		return $value instanceof CrawlerManagement ? $value : null;
	}

	/**
	 * The management of the news sitemap, the video sitemap and the podcast feed, null when it is not wired. The same object serves its screen and its editor box.
	 */
	public function special_sitemaps(): ?SpecialManagement {
		$value = $this->call( 'special', $this->special );

		return $value instanceof SpecialManagement ? $value : null;
	}

	/**
	 * The social image diagnostics of the default image, a post or a term, null when it is not wired. It reads nothing until it is asked, and every call of it asks the settings right first and the object right
	 * second.
	 */
	public function social_image(): ?SocialImageDiagnostics {
		$value = $this->call( 'social_image', $this->social_image );

		return $value instanceof SocialImageDiagnostics ? $value : null;
	}

	/**
	 * The management of the diagnostics (the virtual robots.txt rules, the served-output checks, the live phase of the audit and the visible breadcrumb), null when it is not wired. The same object serves its
	 * section of the audit screen; every operation of it asks who is asking, and nothing is built, read or sent by asking for it.
	 */
	public function diagnostics(): ?DiagnosticsManagement {
		$value = $this->call( 'diagnostics', $this->diagnostics );

		return $value instanceof DiagnosticsManagement ? $value : null;
	}

	/**
	 * The management of the public SEO output (its four switches, its status and the projection of an address, a post or a term), null when it is not wired. The same object serves its screen; every
	 * operation of it asks the rights it was built with, and nothing is requested, rendered, written or scheduled by asking for it.
	 */
	public function presentation(): ?PresentationManagement {
		$value = $this->call( 'presentation', $this->projection );

		return $value instanceof PresentationManagement ? $value : null;
	}

	/**
	 * The services of the AI suggestions (settings, key, budget and suggestions), null when they are not wired. The same object serves the AI section of the Connections screen; every operation of it asks the
	 * closures it was built with, and asking for it reads, writes and sends nothing.
	 */
	public function ai(): ?AiServices {
		$value = $this->call( 'ai', $this->ai );

		return $value instanceof AiServices ? $value : null;
	}

	/**
	 * The services of the AI visibility family (the llms.txt guide and the brand sampling), null when they are not wired. The same object serves the section of the Connections screen and the address of the guide.
	 */
	public function ai_visibility(): ?AiVisibilityServices {
		$value = $this->call( 'ai_visibility', $this->ai_visibility );

		return $value instanceof AiVisibilityServices ? $value : null;
	}

	/**
	 * The services of the notifications, null when they are not wired. The same object serves the section of the Connections screen and the callback of the cron hook; asking for it sends and schedules nothing.
	 */
	public function notifications(): ?NotificationsServices {
		$value = $this->call( 'notifications', $this->notifications );

		return $value instanceof NotificationsServices ? $value : null;
	}

	/**
	 * The services of the visitor measurement, null when they are not wired. The same object serves the section of the Analytics screen and the front end output; asking for it reads and prints nothing.
	 */
	public function tracking(): ?TrackingServices {
		$value = $this->call( 'tracking', $this->tracking );

		return $value instanceof TrackingServices ? $value : null;
	}

	/**
	 * The facade of the portability family (imports, the settings file, CSV, the bulk editor, the field revisions and the journal of their operations), null when it is not wired or cannot be built. The same
	 * object serves the Data screen and the revision recorder; every method of it asks the rights of the user it is given.
	 */
	public function portability(): ?PortabilityServices {
		$value = $this->call( 'portability', $this->portability );

		return $value instanceof PortabilityServices ? $value : null;
	}

	/**
	 * The management of the redirect rules, null when it is not wired.
	 */
	public function redirects(): ?RedirectsManagement {
		$value = $this->call( 'redirects', $this->redirects );

		return $value instanceof RedirectsManagement ? $value : null;
	}

	/**
	 * The management of the 404 log, null when it is not wired.
	 */
	public function notfound(): ?NotFoundManagement {
		$value = $this->call( 'notfound', $this->notfound );

		return $value instanceof NotFoundManagement ? $value : null;
	}

	/**
	 * The management of the locations, null when it is not wired.
	 */
	public function local(): ?LocationManagement {
		$value = $this->call( 'local', $this->local );

		return $value instanceof LocationManagement ? $value : null;
	}

	/**
	 * The management of the shop settings, null when it is not wired.
	 */
	public function commerce(): ?CommerceManagement {
		$value = $this->call( 'commerce', $this->commerce );

		return $value instanceof CommerceManagement ? $value : null;
	}

	/**
	 * The role policy service: administrators only, through the policy permission.
	 */
	public function roles(): Administration {
		$value = $this->once( 'roles', fn (): Administration => new Administration( $this->gate->policy(), $this->gate->closure( Permission::POLICY ) ) );

		return $value instanceof Administration ? $value : new Administration( $this->gate->policy(), $this->gate->closure( Permission::POLICY ) );
	}

	/**
	 * The setup guide: administrators only, through the settings permission; it writes the settings only through the settings repository.
	 */
	public function setup(): Guide {
		$make  = fn (): Guide => new Guide( new ProgressStore(), new RepositoryPort( $this->settings ), $this->gate->closure( Permission::SETTINGS ) );
		$value = $this->once( 'setup', $make );

		return $value instanceof Guide ? $value : $make();
	}

	/**
	 * The handler of the advanced schema tools over the one management object, null when the schema is not wired (a tool of it is then unavailable, never a fake success).
	 */
	private function schema_handler(): ?Handler {
		$management = $this->schema();

		return $management instanceof SchemaManagement ? new SchemaHandler( $management ) : null;
	}

	/**
	 * The handler of the technical tools over the one management object, null when the module is not wired (a tool of it is then unavailable, never a fake success).
	 */
	private function technical_handler(): ?Handler {
		$management = $this->technical();

		return $management instanceof TechnicalManagement ? new TechnicalHandler( $management ) : null;
	}

	/**
	 * The handler of the diagnostics tools over the one management object, null when the diagnostics are not wired.
	 */
	private function diagnostics_handler(): ?Handler {
		$management = $this->diagnostics();

		return $management instanceof DiagnosticsManagement ? new DiagnosticsHandler( $management ) : null;
	}

	/**
	 * The handler of the public SEO output tools over the one management object, null when it is not wired.
	 */
	private function presentation_handler(): ?Handler {
		$management = $this->presentation();

		return $management instanceof PresentationManagement ? new PresentationHandler( $management ) : null;
	}

	/**
	 * The handler of the link checker tools over the one management object, null when the checker is not wired.
	 */
	private function crawler_handler(): ?Handler {
		$management = $this->crawler();

		return $management instanceof CrawlerManagement ? new CrawlerHandler( $management ) : null;
	}

	/**
	 * The handler of the news, video and podcast tools. It asks for the management service at every call (a closure), so a service that is not wired is an unavailable answer there and
	 * never a fake success; the handler itself exists only while the closure of the bootstrap does.
	 */
	private function special_sitemaps_handler(): ?Handler {
		return null === $this->special ? null : new SpecialSitemapsHandler( fn (): ?SpecialManagement => $this->special_sitemaps() );
	}

	/**
	 * The handler of the portability tools. It asks for the facade at every call (a closure), so a facade that cannot be built is an unavailable answer there and never a fake success; the handler itself exists
	 * only while the closure of the bootstrap does.
	 */
	private function portability_handler(): ?Handler {
		return null === $this->portability ? null : new PortabilityHandler( fn (): ?PortabilityServices => $this->portability() );
	}

	/**
	 * Calls a closure of the bootstrap once.
	 *
	 * @param string       $key     The key.
	 * @param Closure|null $closure The closure, null when it is not wired.
	 */
	private function call( string $key, ?Closure $closure ): ?object {
		return null === $closure ? null : $this->once( $key, $closure );
	}

	/**
	 * Builds an object once.
	 *
	 * @param string  $key  The key.
	 * @param Closure $make Gives the object.
	 */
	private function once( string $key, Closure $make ): ?object {
		if ( ! array_key_exists( $key, $this->built ) ) {
			$built = $make();

			if ( null === $built ) {
				return null;
			}

			$this->built[ $key ] = $built;
		}

		return $this->built[ $key ];
	}
}
