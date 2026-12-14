<?php
/**
 * The On/Off switches of the overview cards of the modules that keep their own switch: technical, link checker, news, video and podcast.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use Closure;
use MagneroSEO\Domain\Commerce\CommercePrefs;
use MagneroSEO\Domain\Crawler\Document as CrawlerDocument;
use MagneroSEO\Domain\Crawler\Result as CrawlerResult;
use MagneroSEO\Domain\Diagnostics\Result as DiagnosticsResult;
use MagneroSEO\Domain\IndexNow\Config as IndexNowConfig;
use MagneroSEO\Domain\IndexNow\Result as IndexNowResult;
use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\Local\LocalPrefs;
use MagneroSEO\Domain\MCP\Prefs as McpPrefs;
use MagneroSEO\Domain\NotFound\MonitorSettings;
use MagneroSEO\Domain\Presentation\PresentationSettings;
use MagneroSEO\Domain\SpecialSitemaps\Config as SpecialConfig;
use MagneroSEO\Domain\SpecialSitemaps\Result as SpecialResult;
use MagneroSEO\Domain\Technical\TechnicalSettings;
use MagneroSEO\Infrastructure\WordPress\AI\Management as AiManagement;
use MagneroSEO\Infrastructure\WordPress\AIVisibility\Management as VisibilityManagement;
use MagneroSEO\Infrastructure\WordPress\Commerce\CommerceManagement;
use MagneroSEO\Infrastructure\WordPress\Crawler\Management as CrawlerManagement;
use MagneroSEO\Infrastructure\WordPress\Diagnostics\Management as DiagnosticsManagement;
use MagneroSEO\Infrastructure\WordPress\Hooks;
use MagneroSEO\Infrastructure\WordPress\IndexNow\Management as IndexNowManagement;
use MagneroSEO\Infrastructure\WordPress\Local\LocationManagement;
use MagneroSEO\Infrastructure\WordPress\Local\ManagementResult;
use MagneroSEO\Infrastructure\WordPress\MCP\PrefsStore as McpPrefsStore;
use MagneroSEO\Infrastructure\WordPress\Notifications\Management as NotificationsManagement;
use MagneroSEO\Infrastructure\WordPress\NotFound\Management as NotFoundManagement;
use MagneroSEO\Infrastructure\WordPress\NotFound\SettingsStore as NotFoundSettings;
use MagneroSEO\Infrastructure\WordPress\Presentation\Management as PresentationManagement;
use MagneroSEO\Infrastructure\WordPress\Presentation\Result as PresentationResult;
use MagneroSEO\Infrastructure\WordPress\RestController;
use MagneroSEO\Infrastructure\WordPress\SpecialSitemaps\Management as SpecialManagement;
use MagneroSEO\Infrastructure\WordPress\Technical\Management as TechnicalManagement;
use MagneroSEO\Infrastructure\WordPress\Technical\Result as TechnicalResult;
use MagneroSEO\Infrastructure\WordPress\Tracking\Management as TrackingManagement;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The one adapter between the switches in the headers of sixteen overview cards and the services that own those switches. The seven last ones (the 404 monitor, the local SEO module, the shop
 * preferences, the MCP server, IndexNow, the diagnostics and the public SEO output) are bound to the flag their own screen already saves, through the call that screen uses, never to a flag of this adapter:
 * the monitor through Management::switch_view() / set_enabled() (a 64 digit revision made from the exact stored row, the write refused as stale at once when the row is any other row), the local and the shop
 * preferences through preferences_view() / save_preferences_from() (64 digits, the whole stored choices sent back with the one flag replaced), the MCP server through the store of its screen (a whole
 * number, and the permission of that screen, the secrets permission, asked before the read and again before the write; the "changes" switch is never granted here), IndexNow through configure() (a whole
 * number, switch only), the diagnostics through configure() (a whole number, switch only, the opt-in to requests never given) and the public SEO output through update() (20 digits, the switch "enabled" only).
 * Nothing is ever sent, requested or consented to by any of them. The first nine: the technical module, the link checker, each of the three outputs
 * of the news, video and podcast sitemaps, the AI suggestions, the AI visibility family, the notifications and the visitor measurement keep their OWN saved flag in their OWN row; none of them is a field of the settings document, so the REST route of the settings cannot save them and
 * nothing here adds a second flag. Every change goes through the very service the screen of the module and the MCP tools call (the same object, behind the handle of the bootstrap), so the
 * rules, the rights, the revision check, the compare-and-swap and the side effects are theirs and nothing is repeated here:
 *
 *  - technical:   Management::update( array( 'enabled' => bool ), revision, false ), the revision is the text of that service (20 hexadecimal digits);
 *  - crawler:     Management::configure( bool, null, revision ), the revision is a whole number;
 *  - news, video, podcast: Management::config_patch( array( family => array( 'enabled' => bool ) ), revision, false ), the revision is the one of the configuration (20 hexadecimal digits). Each output has
 *    its own flag: there is no master flag, and a change to one family never touches another;
 *  - ai, ai-visibility, notifications, tracking: the management of the family (configure( bool, ... ), set_enabled( bool ), configure( bool, ... ), set_enabled( bool )), the revision is the whole number its
 *    snapshot gives. Switching one of them ON sends nothing, spends nothing and grants no consent: an AI call needs a model, a stored key, a budget and the consent of a person to the exact payload, a message needs a
 *    recipient or a webhook and a planned delivery, and a measurement needs a provider of its own and an explicit allow in the browser of each visitor.
 *
 * ONE scoped route (GET and PATCH of "magnero-seo/v1/module-switches"). It adds no write path of its own and no option, hook or schedule: PATCH is the only thing that changes anything, and only through
 * the service above. Who may use it: a signed in administrator (manage_options) with the REST nonce of the page (WordPress rejects a request without it and treats the person as signed out), and every
 * service asks its own right again, so a refusal of a service is a refusal here. The body is one closed JSON object with exactly three keys: "family" (one of the sixteen words), "enabled" (a JSON boolean, never a
 * text) and "revision" (the one the card was printed with); anything else is 400 and nothing is called.
 *
 * What is shown is what is SAVED, read from the stored row of each service (a fresh read, never the registry of the request that printed the page): "enabled" is the saved choice, never a statement
 * that a module runs. A saved On is different from serving: the three outputs write nothing while their family is incomplete, the site asks search engines to stay away or another SEO plugin owns the
 * front end, and the link checker cannot be switched on where this server cannot make a safe request; each of those is said in words with the state. A change to On of a family whose required
 * settings are missing is refused by the service as a whole (nothing is saved) and the answer names what is missing in fixed words, never an input value.
 *
 * Answers are bounded public status only: a family, the saved choice, the revision to base the next change on, a status word, one fixed sentence and one badge. No verification code, no address that was
 * configured, no row, no queue, no count and no message of a service ever leaves. Every answer to a change carries the state read again after the call: a switch is never painted on the word of the
 * request, a refused or failed change shows what is stored, an answer that does not match the request is "unconfirmed", and a stale change is never retried with a newer revision.
 *
 * Nothing here is a GET that changes anything, and nothing here starts a check, a scan, a queue or a request to any other server. What the services themselves do when the flag changes stays theirs and is
 * said in their own words: switching the link checker off clears its scheduled event and stops its runs (the queue, the results and the library are kept), switching it on asks for one tick of the
 * run again only while links wait; a news, video or podcast change tells the listeners of the configuration once.
 */
final class ModuleControl {

	/**
	 * The route of the adapter, under the namespace of the plugin's REST API.
	 */
	public const ROUTE = '/module-switches';

	public const TECHNICAL = 'technical';
	public const CRAWLER   = 'crawler';
	public const NEWS      = 'news';
	public const VIDEO     = 'video';
	public const PODCAST   = 'podcast';

	public const AI            = 'ai';
	public const AI_VISIBILITY = 'ai-visibility';
	public const NOTIFICATIONS = 'notifications';
	public const TRACKING      = 'tracking';

	public const NOTFOUND     = 'notfound';
	public const LOCAL        = 'local';
	public const COMMERCE     = 'commerce';
	public const MCP          = 'mcp';
	public const INDEXNOW     = 'indexnow';
	public const DIAGNOSTICS  = 'diagnostics';
	public const PRESENTATION = 'presentation';

	/**
	 * The families, in the order of the cards.
	 */
	public const FAMILIES = array( self::TECHNICAL, self::CRAWLER, self::NEWS, self::VIDEO, self::PODCAST, self::AI, self::AI_VISIBILITY, self::NOTIFICATIONS, self::TRACKING, self::NOTFOUND, self::LOCAL, self::COMMERCE, self::MCP, self::INDEXNOW, self::DIAGNOSTICS, self::PRESENTATION );

	/**
	 * The families whose revision is a whole number (the other ones carry hexadecimal digits).
	 */
	private const COUNTER_FAMILIES = array( self::CRAWLER, self::AI, self::AI_VISIBILITY, self::NOTIFICATIONS, self::TRACKING, self::MCP, self::INDEXNOW, self::DIAGNOSTICS );

	/**
	 * The families whose revision is 64 hexadecimal digits (the monitor of the 404 log, the local and the shop preferences); the technical module, the three outputs and the public output carry 20.
	 */
	private const LONG_HASH_FAMILIES = array( self::NOTFOUND, self::LOCAL, self::COMMERCE );

	/**
	 * Creates the adapter. Nothing is read, hooked or built here: the services are only asked when a call needs them.
	 *
	 * @param Closure      $technical     The service of the technical module (its screen and the tools use this very object).
	 * @param Closure      $crawler       The service of the link checker.
	 * @param Closure      $special       The service of the news, video and podcast outputs.
	 * @param Closure|null $can           Returns whether the current person may use the adapter; manage_options when none is given.
	 * @param Closure|null $ai            The management of the AI suggestions, null while that family is not wired.
	 * @param Closure|null $ai_visibility The management of the AI visibility family, null while it is not wired.
	 * @param Closure|null $notifications The management of the notifications, null while that family is not wired.
	 * @param Closure|null $tracking      The management of the visitor measurement, null while it is not wired.
	 * @param Closure|null $notfound      The management of the 404 monitor, null while it is not wired.
	 * @param Closure|null $local         The management of the local SEO locations and preferences, null while it is not wired.
	 * @param Closure|null $commerce      The management of the shop preferences, null while it is not wired.
	 * @param Closure|null $mcp           The store of the MCP switches (the very store the MCP screen writes), null while it is not wired.
	 * @param Closure|null $mcp_can       Returns whether the current person may change the MCP switches: the very permission of the MCP screen (the secrets permission). The switch of the MCP card is never usable without it.
	 * @param Closure|null $indexnow      The management of IndexNow, null while it is not wired.
	 * @param Closure|null $diagnostics   The management of the diagnostics, null while it is not wired.
	 * @param Closure|null $presentation  The management of the public SEO output, null while it is not wired.
	 *
	 * @phpstan-param Closure(): TechnicalManagement $technical
	 * @phpstan-param Closure(): CrawlerManagement   $crawler
	 * @phpstan-param Closure(): SpecialManagement   $special
	 * @phpstan-param (Closure(): AiManagement)|null            $ai
	 * @phpstan-param (Closure(): VisibilityManagement)|null    $ai_visibility
	 * @phpstan-param (Closure(): NotificationsManagement)|null $notifications
	 * @phpstan-param (Closure(): TrackingManagement)|null      $tracking
	 * @phpstan-param (Closure(): NotFoundManagement)|null      $notfound
	 * @phpstan-param (Closure(): LocationManagement)|null      $local
	 * @phpstan-param (Closure(): CommerceManagement)|null      $commerce
	 * @phpstan-param (Closure(): McpPrefsStore)|null           $mcp
	 * @phpstan-param (Closure(): mixed)|null                   $mcp_can
	 * @phpstan-param (Closure(): IndexNowManagement)|null      $indexnow
	 * @phpstan-param (Closure(): DiagnosticsManagement)|null   $diagnostics
	 * @phpstan-param (Closure(): PresentationManagement)|null  $presentation
	 */
	public function __construct(
		private readonly Closure $technical,
		private readonly Closure $crawler,
		private readonly Closure $special,
		private readonly ?Closure $can = null,
		private readonly ?Closure $ai = null,
		private readonly ?Closure $ai_visibility = null,
		private readonly ?Closure $notifications = null,
		private readonly ?Closure $tracking = null,
		private readonly ?Closure $notfound = null,
		private readonly ?Closure $local = null,
		private readonly ?Closure $commerce = null,
		private readonly ?Closure $mcp = null,
		private readonly ?Closure $mcp_can = null,
		private readonly ?Closure $indexnow = null,
		private readonly ?Closure $diagnostics = null,
		private readonly ?Closure $presentation = null,
	) {
	}

	/**
	 * Adds the route registration (once WordPress builds its routes). Called on every request by the bootstrap; it only hooks.
	 */
	public function register(): void {
		Hooks::on_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Registers the one route.
	 */
	public function register_routes(): void {
		register_rest_route(
			RestController::ROUTE_NAMESPACE,
			self::ROUTE,
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'rest_get' ),
					'permission_callback' => array( $this, 'permit' ),
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'rest_patch' ),
					'permission_callback' => array( $this, 'permit' ),
				),
			)
		);
	}

	/**
	 * Permission callback of the route: signed in, and allowed to manage the plugin; the REST nonce is checked by WordPress before this runs.
	 */
	public function permit(): true|WP_Error {
		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'rest_forbidden', __( 'Authentication is required.', 'magnero-seo' ), array( 'status' => 401 ) );
		}

		return $this->allowed() ? true : new WP_Error( 'rest_forbidden', __( 'You are not allowed to do that.', 'magnero-seo' ), array( 'status' => 403 ) );
	}

	/**
	 * Whether the current person may use the adapter.
	 */
	public function allowed(): bool {
		return null === $this->can ? current_user_can( 'manage_options' ) : true === ( $this->can )();
	}

	/**
	 * GET: the state of the sixteen switches as it is saved now.
	 */
	public function rest_get(): WP_REST_Response {
		return new WP_REST_Response( array( 'families' => $this->states() ), 200 );
	}

	/**
	 * PATCH: one change of one switch, through the service that owns it, and the state read again.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	public function rest_patch( WP_REST_Request $request ): WP_REST_Response {
		$given = $this->read_body( $request );

		if ( null === $given ) {
			return new WP_REST_Response(
				array(
					'code'    => 'invalid',
					'message' => __( 'The request was not understood, so nothing was changed.', 'magnero-seo' ),
				),
				400
			);
		}

		$done  = $this->change( $given['family'], $given['enabled'], $given['revision'] );
		$state = $this->state_of( $given['family'] );
		$code  = $done['code'];

		// An answer that says it worked is believed only when the state read again after the call agrees with what was asked: the saved choice is the one that was asked for and can be read.
		if ( in_array( $code, array( 'ok', 'unchanged' ), true ) && ( 'ok' !== $state['status'] || $state['enabled'] !== $given['enabled'] ) ) {
			$code = 'unconfirmed';
		}

		$message = 'unconfirmed' === $code ? self::message( 'unconfirmed', '' ) : $done['message'];

		return new WP_REST_Response(
			array(
				'code'    => $code,
				'message' => $message,
				'state'   => $state,
			),
			self::http( $code )
		);
	}

	/**
	 * The saved state of the sixteen switches, each read fresh from the row of the service that owns it. Reads only: nothing is written, scheduled or sent.
	 *
	 * @return array<string, array{family: string, enabled: bool, revision: string, status: string, note: string, badge: array{class: string, word: string}|null}>
	 */
	public function states(): array {
		return array(
			self::TECHNICAL => $this->technical_state(),
			self::CRAWLER   => $this->crawler_state(),
		) + $this->special_states() + array(
			self::AI            => $this->family_state( self::AI ),
			self::AI_VISIBILITY => $this->family_state( self::AI_VISIBILITY ),
			self::NOTIFICATIONS => $this->family_state( self::NOTIFICATIONS ),
			self::TRACKING      => $this->family_state( self::TRACKING ),
			self::NOTFOUND      => $this->notfound_state(),
			self::LOCAL         => $this->preferences_state( self::LOCAL ),
			self::COMMERCE      => $this->preferences_state( self::COMMERCE ),
			self::MCP           => $this->mcp_state(),
			self::INDEXNOW      => $this->indexnow_state(),
			self::DIAGNOSTICS   => $this->diagnostics_state(),
			self::PRESENTATION  => $this->presentation_state(),
		);
	}

	/**
	 * The saved state of one family.
	 *
	 * @param string $family One of FAMILIES.
	 * @return array{family: string, enabled: bool, revision: string, status: string, note: string, badge: array{class: string, word: string}|null}
	 */
	public function state_of( string $family ): array {
		return match ( $family ) {
			self::TECHNICAL => $this->technical_state(),
			self::CRAWLER => $this->crawler_state(),
			self::AI, self::AI_VISIBILITY, self::NOTIFICATIONS, self::TRACKING => $this->family_state( $family ),
			self::NOTFOUND => $this->notfound_state(),
			self::LOCAL, self::COMMERCE => $this->preferences_state( $family ),
			self::MCP => $this->mcp_state(),
			self::INDEXNOW => $this->indexnow_state(),
			self::DIAGNOSTICS => $this->diagnostics_state(),
			self::PRESENTATION => $this->presentation_state(),
			default => $this->special_states()[ $family ] ?? self::view( $family, false, '', 'unavailable', 'unavailable' ),
		};
	}

	/**
	 * The name of a family on its card.
	 *
	 * @param string $family One of FAMILIES.
	 */
	public static function label( string $family ): string {
		return match ( $family ) {
			self::TECHNICAL => __( 'Technical SEO', 'magnero-seo' ),
			self::CRAWLER => __( 'Link checker', 'magnero-seo' ),
			self::NEWS => __( 'News sitemap', 'magnero-seo' ),
			self::VIDEO => __( 'Video sitemap', 'magnero-seo' ),
			self::PODCAST => __( 'Podcast feed', 'magnero-seo' ),
			self::AI => __( 'AI suggestions', 'magnero-seo' ),
			self::AI_VISIBILITY => __( 'llms.txt and brand sampling', 'magnero-seo' ),
			self::NOTIFICATIONS => __( 'Notifications', 'magnero-seo' ),
			self::TRACKING => __( 'Visitor measurement', 'magnero-seo' ),
			self::NOTFOUND => __( '404 monitor', 'magnero-seo' ),
			self::LOCAL => __( 'Local SEO', 'magnero-seo' ),
			self::COMMERCE => __( 'WooCommerce', 'magnero-seo' ),
			self::MCP => __( 'MCP', 'magnero-seo' ),
			self::INDEXNOW => __( 'IndexNow', 'magnero-seo' ),
			self::DIAGNOSTICS => __( 'Diagnostics', 'magnero-seo' ),
			self::PRESENTATION => __( 'Public SEO output', 'magnero-seo' ),
			default => '',
		};
	}

	/**
	 * The sentence that says a setting of a switched-off module does nothing yet, with the module named.
	 *
	 * @param string $family One of FAMILIES.
	 */
	public static function off_text( string $family ): string {
		/* translators: %s: name of a module, as its card names it */
		return sprintf( __( 'This module is off, so these settings have no effect on the site. Turn on %s in Modules.', 'magnero-seo' ), self::label( $family ) );
	}

	/**
	 * The address of the Modules screen, where the switches are.
	 */
	public static function modules_url(): string {
		return add_query_arg( 'page', AdminNavigation::SLUG_PREFIX . 'modules', admin_url( 'admin.php' ) );
	}

	/**
	 * The warning line of a settings area whose module is off: the sentence and a link to the Modules screen, escaped, ready to print.
	 *
	 * @param string $family One of FAMILIES.
	 */
	public static function off_notice( string $family ): string {
		return '<p class="magneroseo-note" data-state="warning">' . esc_html( self::off_text( $family ) ) . ' <a class="magneroseo-link" href="' . esc_url( self::modules_url() ) . '">' . esc_html__( 'Open Modules', 'magnero-seo' ) . '</a></p>';
	}

	/**
	 * The modules whose settings a screen holds, by screen id. The technical screen prints its own warning inside its forms and is not listed.
	 */
	public const SCREEN_FAMILIES = array(
		'links'            => array( self::CRAWLER ),
		'404'              => array( self::NOTFOUND ),
		'local'            => array( self::LOCAL ),
		'commerce'         => array( self::COMMERCE ),
		'presentation'     => array( self::PRESENTATION ),
		'mcp'              => array( self::MCP ),
		'analytics'        => array( self::TRACKING ),
		'connections'      => array( self::AI, self::AI_VISIBILITY, self::NOTIFICATIONS, self::INDEXNOW ),
		'special-sitemaps' => array( self::NEWS, self::VIDEO, self::PODCAST ),
	);

	/**
	 * The warning line of a screen for the modules it holds that are off, escaped and ready to print, or the empty text when none of them is off. One module gets the plain sentence; several are named in one line.
	 *
	 * @param string                                                    $screen Screen id.
	 * @param array<string, array{enabled?: bool, status?: string}|mixed> $states The saved state of the families (states()); a family that is missing or not ok (unavailable, forbidden, blocked) is not warned about.
	 */
	public static function off_notice_for( string $screen, array $states ): string {
		$off = array();

		foreach ( self::SCREEN_FAMILIES[ $screen ] ?? array() as $family ) {
			if ( ! isset( $states[ $family ] ) || ! is_array( $states[ $family ] ) ) {
				continue;
			}

			$status = $states[ $family ]['status'] ?? 'ok';

			if ( ! in_array( $status, array( 'forbidden', 'unavailable', 'blocked' ), true ) && false === ( $states[ $family ]['enabled'] ?? true ) ) {
				$off[] = $family;
			}
		}

		if ( array() === $off ) {
			return '';
		}

		if ( 1 === count( $off ) ) {
			return self::off_notice( $off[0] );
		}

		$names = implode( ', ', array_map( self::label( ... ), $off ) );

		/* translators: %s: names of modules, separated by commas */
		$text = sprintf( __( 'These modules are off, so their settings have no effect on the site: %s. Turn them on in Modules.', 'magnero-seo' ), $names );

		return '<p class="magneroseo-note" data-state="warning">' . esc_html( $text ) . ' <a class="magneroseo-link" href="' . esc_url( self::modules_url() ) . '">' . esc_html__( 'Open Modules', 'magnero-seo' ) . '</a></p>';
	}

	/**
	 * Whether the state of a family is shown by the badge that the page prints from the registry of its request (the technical module, the link checker, the AI suggestions, the AI visibility family, the
	 * notifications and the visitor measurement, each of which has a module of its own) or by the saved state (an output of the news, video or podcast family, which share one module in the registry and so cannot
	 * be told apart there).
	 *
	 * @param string $family One of FAMILIES.
	 */
	public static function uses_registry( string $family ): bool {
		return in_array( $family, array( self::TECHNICAL, self::CRAWLER, self::AI, self::AI_VISIBILITY, self::NOTIFICATIONS, self::TRACKING, self::NOTFOUND, self::LOCAL, self::COMMERCE, self::MCP, self::INDEXNOW, self::DIAGNOSTICS, self::PRESENTATION ), true );
	}

	/**
	 * The closed body of a change: exactly "family", "enabled" and "revision", with the types of each; null for anything else.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return array{family: string, enabled: bool, revision: string}|null
	 */
	private function read_body( WP_REST_Request $request ): ?array {
		$body = $request->is_json_content_type() ? $request->get_json_params() : null;

		if ( ! is_array( $body ) || 3 !== count( $body ) || ! isset( $body['family'], $body['enabled'], $body['revision'] ) ) {
			return null;
		}

		$family   = $body['family'];
		$enabled  = $body['enabled'];
		$revision = $body['revision'];

		if ( ! is_string( $family ) || ! in_array( $family, self::FAMILIES, true ) || ! is_bool( $enabled ) || ! is_string( $revision ) ) {
			return null;
		}

		// Each service compares the revision itself; the shape is only checked so that nothing odd is handed on (a whole number for the counter families, 64 hexadecimal digits for the 404 monitor, the local and the shop preferences, 20 for the others).
		$shape = '/^[0-9a-f]{20}$/D';

		if ( in_array( $family, self::COUNTER_FAMILIES, true ) ) {
			$shape = '/^(?:0|[1-9][0-9]{0,15})$/D';
		} elseif ( in_array( $family, self::LONG_HASH_FAMILIES, true ) ) {
			$shape = '/^[0-9a-f]{64}$/D';
		}

		return 1 === preg_match( $shape, $revision )
			? array(
				'family'   => $family,
				'enabled'  => $enabled,
				'revision' => $revision,
			)
			: null;
	}

	/**
	 * Makes the change through the service of the family and says what came of it, as a fixed code and a fixed sentence.
	 *
	 * @param string $family   One of FAMILIES.
	 * @param bool   $enabled  The saved choice that is asked for.
	 * @param string $revision The revision the change is based on.
	 * @return array{code: string, message: string}
	 */
	private function change( string $family, bool $enabled, string $revision ): array {
		try {
			if ( self::TECHNICAL === $family ) {
				$result = ( $this->technical )()->update( array( 'enabled' => $enabled ), $revision, false );

				return self::answer( self::from_technical( $result ), $family, '' );
			}

			if ( self::CRAWLER === $family ) {
				$result = ( $this->crawler )()->configure( $enabled, null, (int) $revision );

				return self::answer( self::from_crawler( $result ), $family, '' );
			}

			if ( in_array( $family, array( self::AI, self::AI_VISIBILITY, self::NOTIFICATIONS, self::TRACKING ), true ) ) {
				return self::answer( $this->change_family( $family, $enabled, (int) $revision ), $family, '' );
			}

			if ( in_array( $family, array( self::NOTFOUND, self::LOCAL, self::COMMERCE, self::MCP, self::INDEXNOW, self::DIAGNOSTICS, self::PRESENTATION ), true ) ) {
				return $this->change_added( $family, $enabled, $revision );
			}

			$result = ( $this->special )()->config_patch( array( $family => array( 'enabled' => $enabled ) ), $revision, false );

			return self::answer( self::from_special( $result ), $family, self::needs( $family, $result->issues ) );
		} catch ( Throwable ) {
			return self::answer( 'failed', $family, '' );
		}
	}

	/**
	 * The code of an answer of the technical service.
	 *
	 * @param TechnicalResult $result The answer.
	 */
	private static function from_technical( TechnicalResult $result ): string {
		return match ( $result->code ) {
			TechnicalResult::OK => 'ok',
			TechnicalResult::UNCHANGED => 'unchanged',
			TechnicalResult::FORBIDDEN => 'forbidden',
			TechnicalResult::INVALID => 'invalid',
			TechnicalResult::STALE => 'stale',
			TechnicalResult::BLOCKED => 'blocked',
			default => 'failed',
		};
	}

	/**
	 * The code of an answer of the link checker's service.
	 *
	 * @param CrawlerResult $result The answer.
	 */
	private static function from_crawler( CrawlerResult $result ): string {
		return match ( $result->code ) {
			CrawlerResult::OK => 'unchanged' === $result->detail ? 'unchanged' : 'ok',
			CrawlerResult::FORBIDDEN => 'forbidden',
			CrawlerResult::INVALID => 'invalid',
			CrawlerResult::STALE => 'stale',
			CrawlerResult::BLOCKED => 'blocked',
			CrawlerResult::BUSY => 'busy',
			CrawlerResult::UNAVAILABLE => 'unavailable',
			default => 'failed',
		};
	}

	/**
	 * The code of an answer of the service of the outputs.
	 *
	 * @param SpecialResult $result The answer.
	 */
	private static function from_special( SpecialResult $result ): string {
		return match ( $result->code ) {
			SpecialResult::OK => 'ok',
			SpecialResult::UNCHANGED => 'unchanged',
			SpecialResult::FORBIDDEN => 'forbidden',
			SpecialResult::INVALID => 'invalid',
			SpecialResult::STALE => 'stale',
			SpecialResult::BLOCKED => 'blocked',
			default => 'failed',
		};
	}

	/**
	 * What an output still needs before it can be switched on, in fixed words: the required fields that the service named, from a closed list (nothing the person typed is ever repeated). An empty
	 * text when the refusal named none of them.
	 *
	 * @param string  $family One of the outputs.
	 * @param Issue[] $issues The issues of the refused change.
	 */
	private static function needs( string $family, array $issues ): string {
		$labels = array(
			'news.name'           => __( 'the publication name', 'magnero-seo' ),
			'news.language'       => __( 'the language', 'magnero-seo' ),
			'news.post_types'     => __( 'at least one post type', 'magnero-seo' ),
			'video.post_types'    => __( 'at least one post type', 'magnero-seo' ),
			'podcast.title'       => __( 'the title', 'magnero-seo' ),
			'podcast.link'        => __( 'the link', 'magnero-seo' ),
			'podcast.description' => __( 'the description', 'magnero-seo' ),
			'podcast.language'    => __( 'the language', 'magnero-seo' ),
			'podcast.post_type'   => __( 'the post type of the episodes', 'magnero-seo' ),
		);
		$found  = array();

		foreach ( $issues as $issue ) {
			if ( isset( $labels[ $issue->path ] ) && str_starts_with( $issue->path, $family . '.' ) ) {
				$found[ $issue->path ] = $labels[ $issue->path ];
			}
		}

		return array() === $found ? '' : implode( ', ', array_values( $found ) );
	}

	/**
	 * The answer of a change: the fixed code and its fixed sentence.
	 *
	 * @param string $code   The code.
	 * @param string $family One of FAMILIES.
	 * @param string $needs  What an output still needs, in words ("" when not known).
	 * @return array{code: string, message: string}
	 */
	private static function answer( string $code, string $family, string $needs ): array {
		$detail = 'invalid' === $code ? $needs : ( 'unavailable' === $code && self::CRAWLER === $family ? 'transport' : '' );

		return array(
			'code'    => $code,
			'message' => self::message( $code, $detail ),
		);
	}

	/**
	 * The sentence of a code. Every sentence is fixed text; the only thing that is ever put in one is a list of required fields from a closed list of labels.
	 *
	 * @param string $code   The code.
	 * @param string $detail "transport", or what an output still needs in words, or "".
	 */
	private static function message( string $code, string $detail ): string {
		return match ( $code ) {
			'ok' => '',
			'unchanged' => __( 'Nothing changed: it already was that way.', 'magnero-seo' ),
			'forbidden' => __( 'You are not allowed to change this.', 'magnero-seo' ),
			'stale' => __( 'This was changed somewhere else after the page was opened, so nothing was changed. The switch now shows what is saved.', 'magnero-seo' ),
			'blocked' => __( 'The stored settings were written by a newer version of this plugin or are damaged, so they were not changed.', 'magnero-seo' ),
			'busy' => __( 'Another change is being saved, so nothing was changed. Try again in a moment.', 'magnero-seo' ),
			'unavailable' => 'transport' === $detail
				? __( 'This server cannot make safe requests to other sites, so the link checker cannot be switched on here. Nothing was changed.', 'magnero-seo' )
				: __( 'It cannot be switched on here right now. Nothing was changed.', 'magnero-seo' ),
			'invalid' => '' === $detail
				? __( 'The change was refused and nothing was saved. Open its screen to check its settings.', 'magnero-seo' )
				/* translators: %s: the required settings that are missing, such as "the publication name, the language" */
				: sprintf( __( 'It cannot be switched on yet; nothing was saved. It still needs: %s. Complete its settings on its screen first.', 'magnero-seo' ), $detail ),
			'unconfirmed' => __( 'The change could not be confirmed. The switch shows what is saved now.', 'magnero-seo' ),
			default => __( 'The change could not be saved. The switch shows what is saved now.', 'magnero-seo' ),
		};
	}

	/**
	 * The HTTP status of a code.
	 *
	 * @param string $code The code.
	 */
	private static function http( string $code ): int {
		return match ( $code ) {
			'ok', 'unchanged' => 200,
			'invalid' => 400,
			'forbidden' => 403,
			'stale', 'blocked', 'busy', 'unconfirmed' => 409,
			'unavailable' => 503,
			default => 500,
		};
	}

	/**
	 * The state of the technical module, read fresh from its row.
	 *
	 * @return array{family: string, enabled: bool, revision: string, status: string, note: string, badge: array{class: string, word: string}|null}
	 */
	private function technical_state(): array {
		try {
			$snapshot = ( $this->technical )()->snapshot();
		} catch ( Throwable ) {
			return self::view( self::TECHNICAL, false, '', 'unavailable', 'unavailable' );
		}

		if ( null === $snapshot ) {
			return self::view( self::TECHNICAL, false, '', 'forbidden', 'forbidden' );
		}

		$stored = $snapshot['state'] ?? '';
		$config = $snapshot['settings'] ?? null;

		if ( ! in_array( $stored, array( TechnicalSettings::ABSENT, TechnicalSettings::CURRENT ), true ) || ! is_array( $config ) ) {
			return self::view( self::TECHNICAL, false, '', 'blocked', TechnicalSettings::NEWER === $stored ? 'newer' : 'invalid' );
		}

		return self::view( self::TECHNICAL, true === ( $config['enabled'] ?? false ), is_string( $snapshot['revision'] ?? null ) ? $snapshot['revision'] : '', 'ok', '' );
	}

	/**
	 * The state of the link checker, read fresh from its configuration row (the same snapshot the screen of the checker shows; no request is made and nothing is scheduled to read it).
	 *
	 * @return array{family: string, enabled: bool, revision: string, status: string, note: string, badge: array{class: string, word: string}|null}
	 */
	private function crawler_state(): array {
		try {
			$snapshot = ( $this->crawler )()->snapshot();
		} catch ( Throwable ) {
			return self::view( self::CRAWLER, false, '', 'unavailable', 'unavailable' );
		}

		if ( null === $snapshot ) {
			return self::view( self::CRAWLER, false, '', 'forbidden', 'forbidden' );
		}

		$stored = $snapshot['config_state'] ?? '';

		if ( ! in_array( $stored, array( CrawlerDocument::ABSENT, CrawlerDocument::CURRENT ), true ) || ! is_int( $snapshot['revision'] ?? null ) ) {
			return self::view( self::CRAWLER, false, '', 'blocked', CrawlerDocument::NEWER === $stored ? 'newer' : 'invalid' );
		}

		$transport = $snapshot['transport'] ?? null;
		$supported = is_array( $transport ) && true === ( $transport['supported'] ?? false );

		return self::view( self::CRAWLER, true === ( $snapshot['enabled'] ?? false ), (string) $snapshot['revision'], 'ok', $supported ? '' : 'transport' );
	}

	/**
	 * The closure that gives the management of one of the four newer families, null while that family is not wired.
	 *
	 * @param string $family One of AI, AI_VISIBILITY, NOTIFICATIONS, TRACKING.
	 */
	private function family_closure( string $family ): ?Closure {
		return match ( $family ) {
			self::AI => $this->ai,
			self::AI_VISIBILITY => $this->ai_visibility,
			self::NOTIFICATIONS => $this->notifications,
			default => $this->tracking,
		};
	}

	/**
	 * Makes the change through the management of one of the four newer families (the very object its screen and its tools use) and says what came of it. Nothing but the switch is given: a model, a key, a budget,
	 * a recipient, a webhook, a target and a provider switch are each a choice of the family's own screen, so switching the module on never starts a call, a message or a measurement.
	 *
	 * @param string $family  One of AI, AI_VISIBILITY, NOTIFICATIONS, TRACKING.
	 * @param bool   $enabled The saved choice that is asked for.
	 * @param int    $revision The revision the change is based on.
	 */
	private function change_family( string $family, bool $enabled, int $revision ): string {
		$make = $this->family_closure( $family );

		if ( null === $make ) {
			return 'unavailable';
		}

		$management = $make();
		$result     = match ( true ) {
			$management instanceof AiManagement => $management->configure( $enabled, null, null, null, null, $revision ),
			$management instanceof VisibilityManagement => $management->set_enabled( $enabled, $revision ),
			$management instanceof NotificationsManagement => $management->configure( $enabled, null, null, null, null, null, $revision ),
			$management instanceof TrackingManagement => $management->set_enabled( $enabled, $revision ),
			default => null,
		};

		return null === $result ? 'unavailable' : self::from_family( $result->code );
	}

	/**
	 * The code of an answer of one of the four newer families (their results share these words).
	 *
	 * @param string $code The code of the result.
	 */
	private static function from_family( string $code ): string {
		return match ( $code ) {
			'ok' => 'ok',
			'nothing' => 'unchanged',
			'forbidden' => 'forbidden',
			'invalid' => 'invalid',
			'stale' => 'stale',
			'blocked', 'locked' => 'blocked',
			'busy' => 'busy',
			'unavailable', 'disabled' => 'unavailable',
			default => 'failed',
		};
	}

	/**
	 * The state of one of the four newer families, read fresh from the row of its management (the same snapshot its screen shows; nothing is requested, planned or sent to read it).
	 *
	 * @param string $family One of AI, AI_VISIBILITY, NOTIFICATIONS, TRACKING.
	 * @return array{family: string, enabled: bool, revision: string, status: string, note: string, badge: array{class: string, word: string}|null}
	 */
	private function family_state( string $family ): array {
		$make = $this->family_closure( $family );

		if ( null === $make ) {
			return self::view( $family, false, '', 'unavailable', 'unavailable' );
		}

		try {
			$management = $make();
			$snapshot   = $management instanceof NotificationsManagement ? $management->snapshot( true ) : ( $management instanceof AiManagement || $management instanceof VisibilityManagement || $management instanceof TrackingManagement ? $management->snapshot() : false );
		} catch ( Throwable ) {
			return self::view( $family, false, '', 'unavailable', 'unavailable' );
		}

		if ( false === $snapshot ) {
			return self::view( $family, false, '', 'unavailable', 'unavailable' );
		}

		if ( null === $snapshot ) {
			return self::view( $family, false, '', 'forbidden', 'forbidden' );
		}

		$stored = $snapshot['state'] ?? '';

		if ( ! in_array( $stored, array( 'absent', 'current' ), true ) || ! is_int( $snapshot['revision'] ?? null ) ) {
			return self::view( $family, false, '', 'blocked', 'newer' === $stored ? 'newer' : 'invalid' );
		}

		$on = true === ( $snapshot['enabled'] ?? false );

		return self::view( $family, $on, (string) $snapshot['revision'], 'ok', '' );
	}

	/**
	 * The management behind one of the seven added families, null while it is not wired or cannot be built.
	 *
	 * @param string $family One of NOTFOUND, LOCAL, COMMERCE, INDEXNOW, DIAGNOSTICS, PRESENTATION.
	 */
	private function added_service( string $family ): ?object {
		$make = match ( $family ) {
			self::NOTFOUND => $this->notfound,
			self::LOCAL => $this->local,
			self::COMMERCE => $this->commerce,
			self::INDEXNOW => $this->indexnow,
			self::DIAGNOSTICS => $this->diagnostics,
			default => $this->presentation,
		};

		if ( null === $make ) {
			return null;
		}

		// A handle that cannot be resolved is "not available", never an error that would break the state of every card or the answer of a change.
		try {
			$service = $make();
		} catch ( Throwable ) {
			return null;
		}

		return is_object( $service ) ? $service : null;
	}

	/**
	 * Whether the current person may change the MCP switches: the very permission closure of the MCP screen. Without that closure, or when it throws or answers anything but true, nobody may.
	 */
	private function mcp_allowed(): bool {
		if ( null === $this->mcp_can ) {
			return false;
		}

		try {
			return true === ( $this->mcp_can )();
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Makes the change through the owner of one of the seven added families and says what came of it, as a fixed code and a fixed sentence. Each branch makes one fresh read, compares the revision of the
	 * card (never a newer one), calls the owner's own write with nothing but the one flag and never tries again; the permission of the owner is asked again by the owner.
	 *
	 * @param string $family   One of NOTFOUND, LOCAL, COMMERCE, MCP, INDEXNOW, DIAGNOSTICS, PRESENTATION.
	 * @param bool   $enabled  The saved choice that is asked for.
	 * @param string $revision The revision the change is based on.
	 * @return array{code: string, message: string}
	 */
	private function change_added( string $family, bool $enabled, string $revision ): array {
		$needs = '';
		$code  = match ( $family ) {
			self::NOTFOUND => $this->change_notfound( $enabled, $revision ),
			self::LOCAL, self::COMMERCE => $this->change_preferences( $family, $enabled, $revision ),
			self::MCP => $this->change_mcp( $enabled, $revision ),
			self::INDEXNOW => $this->change_indexnow( $enabled, $revision, $needs ),
			self::DIAGNOSTICS => $this->change_diagnostics( $enabled, $revision ),
			default => $this->change_presentation( $enabled, $revision ),
		};

		return self::answer( $code, $family, $needs );
	}

	/**
	 * The change of the 404 monitor: the owner binds the write to the revision of the row (a different row is stale at once, never rebased).
	 *
	 * @param bool   $enabled  The saved choice that is asked for.
	 * @param string $revision The revision of the row the card was printed with.
	 */
	private function change_notfound( bool $enabled, string $revision ): string {
		$service = $this->added_service( self::NOTFOUND );

		if ( ! $service instanceof NotFoundManagement ) {
			return 'unavailable';
		}

		$saved = $service->set_enabled( $enabled, $revision );

		return match ( $saved['status'] ) {
			NotFoundSettings::SAVED => $saved['written'] ? 'ok' : 'unchanged',
			NotFoundSettings::DENIED, NotFoundManagement::FORBIDDEN => 'forbidden',
			NotFoundSettings::INVALID => 'invalid',
			NotFoundSettings::STALE => 'stale',
			NotFoundSettings::BLOCKED => 'blocked',
			default => 'failed',
		};
	}

	/**
	 * The change of the local or the shop preferences: the revision is compared with a fresh read first (a different one is stale and nothing is called), then the whole stored choices go back with the
	 * one flag replaced, bound to the same revision by the service, so no other choice is touched.
	 *
	 * @param string $family   LOCAL or COMMERCE.
	 * @param bool   $enabled  The saved choice that is asked for.
	 * @param string $revision The revision of the stored preferences the card was printed with.
	 */
	private function change_preferences( string $family, bool $enabled, string $revision ): string {
		$service = $this->added_service( $family );

		if ( ! $service instanceof LocationManagement && ! $service instanceof CommerceManagement ) {
			return 'unavailable';
		}

		$view = $service->preferences_view();

		if ( null === $view ) {
			return 'forbidden';
		}

		$prefs = $view['preferences'];

		if ( null === $prefs ) {
			return 'blocked';
		}

		if ( ! hash_equals( $view['revision'], $revision ) ) {
			return 'stale';
		}

		$choices = $prefs->choices();

		if ( $choices['enabled'] === $enabled ) {
			return 'unchanged';
		}

		$result = $service->save_preferences_from( array_replace( $choices, array( 'enabled' => $enabled ) ), $revision );

		return match ( $result->code ) {
			ManagementResult::OK => 'ok',
			ManagementResult::FORBIDDEN => 'forbidden',
			ManagementResult::INVALID => 'invalid',
			ManagementResult::STALE => 'stale',
			ManagementResult::BLOCKED => 'blocked',
			default => 'failed',
		};
	}

	/**
	 * The change of the MCP server switch, with the rules of the MCP screen: the permission of that screen is asked before the fresh read and again right before the write, the stored state must be
	 * readable, the revision (a whole number) must be the stored one, and the write is the store's compare-and-swap. The second switch (changes) is never granted here: the new preferences carry it off,
	 * as turning the server on or off does on the screen.
	 *
	 * @param bool   $enabled  The saved choice that is asked for.
	 * @param string $revision The revision of the stored switches the card was printed with.
	 */
	private function change_mcp( bool $enabled, string $revision ): string {
		if ( null === $this->mcp ) {
			return 'unavailable';
		}

		if ( ! $this->mcp_allowed() ) {
			return 'forbidden';
		}

		$store = ( $this->mcp )();

		if ( ! $store instanceof McpPrefsStore ) {
			return 'unavailable';
		}

		$basis = $store->fresh();

		if ( ! in_array( $basis['state'], array( McpPrefs::ABSENT, McpPrefs::CURRENT ), true ) ) {
			return 'blocked';
		}

		$prefs = $basis['prefs'];

		if ( (string) $prefs->revision !== $revision ) {
			return 'stale';
		}

		if ( $prefs->enabled === $enabled ) {
			return 'unchanged';
		}

		if ( ! $this->mcp_allowed() ) {
			return 'forbidden';
		}

		$next = $prefs->with( $enabled, false, gmdate( 'Y-m-d\TH:i:s\Z' ), get_current_user_id() );

		return match ( $store->save( $next, $basis ) ) {
			McpPrefsStore::SAVED => 'ok',
			McpPrefsStore::STALE => 'stale',
			McpPrefsStore::BLOCKED => 'blocked',
			default => 'failed',
		};
	}

	/**
	 * The change of the IndexNow switch: the management's own configure() with the switch only (the automatic queueing stays as stored) and the revision of its configuration. A refusal because there is
	 * no usable key or site address is "invalid" with what is missing, in fixed words; no key is made, no address is asked and nothing is sent.
	 *
	 * @param bool   $enabled  The saved choice that is asked for.
	 * @param string $revision The revision of the configuration the card was printed with.
	 * @param string $needs    Receives what is still needed, in fixed words, when the change was refused for that.
	 */
	private function change_indexnow( bool $enabled, string $revision, string &$needs ): string {
		$service = $this->added_service( self::INDEXNOW );

		if ( ! $service instanceof IndexNowManagement ) {
			return 'unavailable';
		}

		$result = $service->configure( $enabled, null, (int) $revision );

		if ( IndexNowResult::NO_KEY === $result->code ) {
			$needs = __( 'a verification key', 'magnero-seo' );

			return 'invalid';
		}

		if ( IndexNowResult::ORIGIN === $result->code ) {
			$needs = __( 'a usable site address', 'magnero-seo' );

			return 'invalid';
		}

		return match ( $result->code ) {
			IndexNowResult::OK => 'unchanged' === $result->detail ? 'unchanged' : 'ok',
			IndexNowResult::NOTHING => 'unchanged',
			IndexNowResult::FORBIDDEN => 'forbidden',
			IndexNowResult::INVALID => 'invalid',
			IndexNowResult::STALE => 'stale',
			IndexNowResult::BLOCKED, IndexNowResult::LOCKED => 'blocked',
			IndexNowResult::BUSY => 'busy',
			IndexNowResult::DISABLED, IndexNowResult::UNAVAILABLE => 'unavailable',
			default => 'failed',
		};
	}

	/**
	 * The change of the diagnostics switch: configure() with the module switch only (the opt-in to requests and the gap stay as stored, and the opt-in is never confirmed here) and the revision of its configuration.
	 *
	 * @param bool   $enabled  The saved choice that is asked for.
	 * @param string $revision The revision of the configuration the card was printed with.
	 */
	private function change_diagnostics( bool $enabled, string $revision ): string {
		$service = $this->added_service( self::DIAGNOSTICS );

		if ( ! $service instanceof DiagnosticsManagement ) {
			return 'unavailable';
		}

		$result = $service->configure( $enabled, null, null, (int) $revision, false );

		return match ( $result->code ) {
			DiagnosticsResult::OK => 'ok',
			DiagnosticsResult::NOTHING => 'unchanged',
			DiagnosticsResult::FORBIDDEN => 'forbidden',
			DiagnosticsResult::INVALID => 'invalid',
			DiagnosticsResult::STALE => 'stale',
			DiagnosticsResult::BLOCKED => 'blocked',
			DiagnosticsResult::BUSY => 'busy',
			DiagnosticsResult::DISABLED, DiagnosticsResult::UNAVAILABLE => 'unavailable',
			default => 'failed',
		};
	}

	/**
	 * The change of the public SEO output switch: update() with the one switch "enabled" (the other three stay as stored) and the revision of its settings.
	 *
	 * @param bool   $enabled  The saved choice that is asked for.
	 * @param string $revision The revision of the settings the card was printed with.
	 */
	private function change_presentation( bool $enabled, string $revision ): string {
		$service = $this->added_service( self::PRESENTATION );

		if ( ! $service instanceof PresentationManagement ) {
			return 'unavailable';
		}

		$result = $service->update( array( 'enabled' => $enabled ), $revision, false );

		return match ( $result->code ) {
			PresentationResult::OK => 'ok',
			PresentationResult::UNCHANGED => 'unchanged',
			PresentationResult::FORBIDDEN => 'forbidden',
			PresentationResult::INVALID => 'invalid',
			PresentationResult::STALE => 'stale',
			PresentationResult::BLOCKED => 'blocked',
			default => 'failed',
		};
	}

	/**
	 * The state of the 404 monitor, read fresh from its row by the management (the same read the change is bound to).
	 *
	 * @return array{family: string, enabled: bool, revision: string, status: string, note: string, badge: array{class: string, word: string}|null}
	 */
	private function notfound_state(): array {
		$service = $this->added_service( self::NOTFOUND );

		if ( ! $service instanceof NotFoundManagement ) {
			return self::view( self::NOTFOUND, false, '', 'unavailable', 'unavailable' );
		}

		try {
			$view = $service->switch_view();
		} catch ( Throwable ) {
			return self::view( self::NOTFOUND, false, '', 'unavailable', 'unavailable' );
		}

		if ( null === $view ) {
			return self::view( self::NOTFOUND, false, '', 'forbidden', 'forbidden' );
		}

		if ( NotFoundSettings::FRESH_BLOCKED === $view['state'] ) {
			return self::view( self::NOTFOUND, false, '', 'blocked', MonitorSettings::STATE_NEWER === $view['blocker'] ? 'newer' : 'invalid' );
		}

		if ( ! in_array( $view['state'], array( NotFoundSettings::FRESH_ABSENT, NotFoundSettings::FRESH_ROW ), true ) || '' === $view['revision'] ) {
			return self::view( self::NOTFOUND, false, '', 'unavailable', 'unavailable' );
		}

		return self::view( self::NOTFOUND, $view['enabled'], $view['revision'], 'ok', '' );
	}

	/**
	 * The state of the local or the shop preferences, read fresh from the stored row by the management (the revision is made from the bytes of that same read).
	 *
	 * @param string $family LOCAL or COMMERCE.
	 * @return array{family: string, enabled: bool, revision: string, status: string, note: string, badge: array{class: string, word: string}|null}
	 */
	private function preferences_state( string $family ): array {
		$service = $this->added_service( $family );

		if ( ! $service instanceof LocationManagement && ! $service instanceof CommerceManagement ) {
			return self::view( $family, false, '', 'unavailable', 'unavailable' );
		}

		try {
			$view = $service->preferences_view();
		} catch ( Throwable ) {
			return self::view( $family, false, '', 'unavailable', 'unavailable' );
		}

		if ( null === $view ) {
			return self::view( $family, false, '', 'forbidden', 'forbidden' );
		}

		$prefs = $view['preferences'];

		if ( null === $prefs || '' === $view['revision'] ) {
			$newer = self::LOCAL === $family ? LocalPrefs::NEWER : CommercePrefs::NEWER;

			return self::view( $family, false, '', 'blocked', $newer === $view['state'] ? 'newer' : 'invalid' );
		}

		return self::view( $family, true === $prefs->choices()['enabled'], $view['revision'], 'ok', '' );
	}

	/**
	 * The state of the MCP server switch, read fresh from the stored row (never the options cache), for a person who has the permission of the MCP screen.
	 *
	 * @return array{family: string, enabled: bool, revision: string, status: string, note: string, badge: array{class: string, word: string}|null}
	 */
	private function mcp_state(): array {
		if ( null === $this->mcp || null === $this->mcp_can ) {
			return self::view( self::MCP, false, '', 'unavailable', 'unavailable' );
		}

		if ( ! $this->mcp_allowed() ) {
			return self::view( self::MCP, false, '', 'forbidden', 'forbidden' );
		}

		try {
			$store = ( $this->mcp )();
			$basis = $store instanceof McpPrefsStore ? $store->fresh() : null;
		} catch ( Throwable ) {
			return self::view( self::MCP, false, '', 'unavailable', 'unavailable' );
		}

		if ( null === $basis ) {
			return self::view( self::MCP, false, '', 'unavailable', 'unavailable' );
		}

		if ( ! in_array( $basis['state'], array( McpPrefs::ABSENT, McpPrefs::CURRENT ), true ) ) {
			return self::view( self::MCP, false, '', 'blocked', McpPrefs::NEWER === $basis['state'] ? 'newer' : 'invalid' );
		}

		return self::view( self::MCP, $basis['prefs']->enabled, (string) $basis['prefs']->revision, 'ok', '' );
	}

	/**
	 * The state of IndexNow, read fresh from its configuration row by the management (nothing is sent, no key is made or read out). A saved On whose key is not ready is said in words.
	 *
	 * @return array{family: string, enabled: bool, revision: string, status: string, note: string, badge: array{class: string, word: string}|null}
	 */
	private function indexnow_state(): array {
		$service = $this->added_service( self::INDEXNOW );

		if ( ! $service instanceof IndexNowManagement ) {
			return self::view( self::INDEXNOW, false, '', 'unavailable', 'unavailable' );
		}

		try {
			$snapshot = $service->snapshot();
		} catch ( Throwable ) {
			return self::view( self::INDEXNOW, false, '', 'unavailable', 'unavailable' );
		}

		if ( null === $snapshot ) {
			return self::view( self::INDEXNOW, false, '', 'forbidden', 'forbidden' );
		}

		$stored = $snapshot['config_state'] ?? '';

		if ( ! in_array( $stored, array( IndexNowConfig::ABSENT, IndexNowConfig::CURRENT ), true ) || ! is_int( $snapshot['revision'] ?? null ) ) {
			return self::view( self::INDEXNOW, false, '', 'blocked', IndexNowConfig::NEWER === $stored ? 'newer' : 'invalid' );
		}

		$on  = true === ( $snapshot['enabled'] ?? false );
		$key = is_array( $snapshot['key'] ?? null ) ? ( $snapshot['key']['state'] ?? '' ) : '';

		return self::view( self::INDEXNOW, $on, (string) $snapshot['revision'], 'ok', $on && 'ready' !== $key ? 'key_not_ready' : '' );
	}

	/**
	 * The state of the diagnostics, read fresh from their configuration by the management (nothing is requested or scheduled). Only the site scope may change the switch, so a narrower scope is "forbidden".
	 *
	 * @return array{family: string, enabled: bool, revision: string, status: string, note: string, badge: array{class: string, word: string}|null}
	 */
	private function diagnostics_state(): array {
		$service = $this->added_service( self::DIAGNOSTICS );

		if ( ! $service instanceof DiagnosticsManagement ) {
			return self::view( self::DIAGNOSTICS, false, '', 'unavailable', 'unavailable' );
		}

		try {
			$snapshot = $service->snapshot();
		} catch ( Throwable ) {
			return self::view( self::DIAGNOSTICS, false, '', 'unavailable', 'unavailable' );
		}

		if ( null === $snapshot || 'site' !== ( $snapshot['scope'] ?? '' ) ) {
			return self::view( self::DIAGNOSTICS, false, '', 'forbidden', 'forbidden' );
		}

		$stored = $snapshot['config_state'] ?? '';
		$config = $snapshot['config'] ?? null;

		if ( ! in_array( $stored, array( CrawlerDocument::ABSENT, CrawlerDocument::CURRENT ), true ) || ! is_array( $config ) || ! is_int( $config['revision'] ?? null ) ) {
			return self::view( self::DIAGNOSTICS, false, '', 'blocked', CrawlerDocument::NEWER === $stored ? 'newer' : 'invalid' );
		}

		return self::view( self::DIAGNOSTICS, true === ( $config['enabled'] ?? false ), (string) $config['revision'], 'ok', '' );
	}

	/**
	 * The state of the public SEO output, read fresh from its stored settings by the management (the revision is made from the bytes of that same read).
	 *
	 * @return array{family: string, enabled: bool, revision: string, status: string, note: string, badge: array{class: string, word: string}|null}
	 */
	private function presentation_state(): array {
		$service = $this->added_service( self::PRESENTATION );

		if ( ! $service instanceof PresentationManagement ) {
			return self::view( self::PRESENTATION, false, '', 'unavailable', 'unavailable' );
		}

		try {
			$snapshot = $service->snapshot();
		} catch ( Throwable ) {
			return self::view( self::PRESENTATION, false, '', 'unavailable', 'unavailable' );
		}

		if ( null === $snapshot ) {
			return self::view( self::PRESENTATION, false, '', 'forbidden', 'forbidden' );
		}

		$stored   = $snapshot['state'] ?? '';
		$settings = $snapshot['settings'] ?? null;

		if ( ! in_array( $stored, array( PresentationSettings::ABSENT, PresentationSettings::CURRENT ), true ) || ! is_array( $settings ) || ! is_string( $snapshot['revision'] ?? null ) ) {
			return self::view( self::PRESENTATION, false, '', 'blocked', PresentationSettings::NEWER === $stored ? 'newer' : 'invalid' );
		}

		return self::view( self::PRESENTATION, true === ( $settings['enabled'] ?? false ), $snapshot['revision'], 'ok', '' );
	}

	/**
	 * The state of the three outputs, read fresh from the one configuration row: the saved choice of each, whether it is on and complete, and what would stop a file from being written.
	 *
	 * @return array<string, array{family: string, enabled: bool, revision: string, status: string, note: string, badge: array{class: string, word: string}|null}>
	 */
	private function special_states(): array {
		$out = array();

		try {
			$status = ( $this->special )()->status();
		} catch ( Throwable ) {
			$status = false;
		}

		foreach ( SpecialConfig::FAMILIES as $family ) {
			if ( false === $status ) {
				$out[ $family ] = self::view( $family, false, '', 'unavailable', 'unavailable' );
			} elseif ( null === $status ) {
				$out[ $family ] = self::view( $family, false, '', 'forbidden', 'forbidden' );
			} elseif ( true !== ( $status['readable'] ?? false ) || ! is_string( $status['revision'] ?? null ) || ! is_array( $status['families'][ $family ] ?? null ) ) {
				$why            = SpecialConfig::NEWER === ( $status['state'] ?? '' ) ? 'newer' : 'invalid';
				$out[ $family ] = self::view( $family, false, '', 'blocked', $why );
			} else {
				$each    = $status['families'][ $family ];
				$enabled = true === ( $each['enabled'] ?? false );
				$serving = is_array( $status['serving'] ?? null ) ? $status['serving'] : array();
				$note    = '';

				if ( $enabled && true !== ( $each['ready'] ?? false ) ) {
					$note = 'incomplete';
				} elseif ( $enabled && true !== ( $serving['site_public'] ?? false ) ) {
					$note = 'site_private';
				} elseif ( $enabled && true !== ( $serving['owns_frontend'] ?? false ) ) {
					$note = 'frontend_owned';
				}

				$out[ $family ] = self::view( $family, $enabled, $status['revision'], 'ok', $note );
			}
		}

		return $out;
	}

	/**
	 * One state as the page and the answers carry it: the saved choice, the revision, a status word, one fixed sentence and, for an output, the badge.
	 *
	 * @param string $family   One of FAMILIES.
	 * @param bool   $enabled  The saved choice (false when it cannot be read).
	 * @param string $revision The revision to base the next change on, "" when it cannot be read.
	 * @param string $status   "ok" (the switch can be used), "blocked" (the stored settings are newer or damaged), "unavailable" or "forbidden".
	 * @param string $note     A closed word for the sentence, "" for none.
	 * @return array{family: string, enabled: bool, revision: string, status: string, note: string, badge: array{class: string, word: string}|null}
	 */
	private static function view( string $family, bool $enabled, string $revision, string $status, string $note ): array {
		return array(
			'family'   => $family,
			'enabled'  => $enabled,
			'revision' => $revision,
			'status'   => $status,
			'note'     => self::sentence( $note ),
			'badge'    => self::uses_registry( $family ) ? null : self::badge( $enabled, $status, $note ),
		);
	}

	/**
	 * The sentence of a note word.
	 *
	 * @param string $note The closed word.
	 */
	private static function sentence( string $note ): string {
		return match ( $note ) {
			'newer' => __( 'The stored settings were written by a newer version of this plugin, so they are not used and cannot be changed from here.', 'magnero-seo' ),
			'invalid' => __( 'The stored settings are damaged, so they are not used and cannot be changed from here.', 'magnero-seo' ),
			'unavailable' => __( 'The settings could not be read right now. Reload the page to try again.', 'magnero-seo' ),
			'forbidden' => __( 'You are not allowed to change this.', 'magnero-seo' ),
			'transport' => __( 'This server cannot make safe requests to other sites, so the link checker cannot be switched on here.', 'magnero-seo' ),
			'incomplete' => __( 'It is on, but its required settings are not complete, so nothing is written. Open its screen to finish them.', 'magnero-seo' ),
			'site_private' => __( 'It is on, but the site asks search engines not to index it (Settings → Reading), so no file is written.', 'magnero-seo' ),
			'frontend_owned' => __( 'It is on, but another SEO plugin owns the front end of this site, so no file is written.', 'magnero-seo' ),
			'key_not_ready' => __( 'It is on, but its key is not ready, so it cannot send anything. Open its screen to finish it.', 'magnero-seo' ),
			default => '',
		};
	}

	/**
	 * The badge of an output: what is saved and whether anything stops it, never that it runs.
	 *
	 * @param bool   $enabled The saved choice.
	 * @param string $status  The status word.
	 * @param string $note    The closed word of what stops it, "" for nothing.
	 * @return array{class: string, word: string}
	 */
	private static function badge( bool $enabled, string $status, string $note ): array {
		if ( 'blocked' === $status ) {
			return array(
				'class' => 'is-danger',
				'word'  => __( 'Blocked', 'magnero-seo' ),
			);
		}

		if ( 'ok' !== $status ) {
			return array(
				'class' => 'is-warning',
				'word'  => __( 'Status unavailable', 'magnero-seo' ),
			);
		}

		if ( ! $enabled ) {
			return array(
				'class' => 'is-neutral',
				'word'  => __( 'Off', 'magnero-seo' ),
			);
		}

		return '' === $note
			? array(
				'class' => 'is-success',
				'word'  => __( 'On', 'magnero-seo' ),
			)
			: array(
				'class' => 'is-warning',
				'word'  => __( 'On, not serving', 'magnero-seo' ),
			);
	}
}
