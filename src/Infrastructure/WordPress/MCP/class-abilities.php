<?php
/**
 * Registers the abilities of the plugin and its one MCP server.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\MCP;

use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\MCP\Catalog;
use MagneroSEO\Domain\MCP\Concurrency;
use MagneroSEO\Domain\MCP\Outcome;
use MagneroSEO\Domain\MCP\Prefs;
use MagneroSEO\Domain\MCP\Tool;
use MagneroSEO\Infrastructure\WordPress\Localization\McpHelp;
use WP_Error;
use WP_REST_Request;

/**
 * The bridge to the WordPress Abilities API and the MCP Adapter plugin. Nothing here is hooked until McpModule::register() runs, which only happens
 * while the server is switched on; nothing is read, built or registered when the Abilities API or the adapter is missing (the screen says what is
 * missing and how to install it). The plugin registers ONE category ("magneroseo"), one ability per wired tool ("magnero-seo/<tool>") and ONE custom server
 * (/wp-json/magnero-seo-mcp/v1/server over the adapter's own HTTP transport); it implements no MCP protocol and bundles no adapter code.
 *
 * Every ability is private to the plugin: public, show_in_rest and mcp.public are all false, so neither the default server of the adapter nor the core
 * Abilities routes list or run it; only the custom server names them. That is a second line, not the first: each ability has its own permission callback
 * (the Guard: switches, signed-in user, HTTPS, object right, permission) and its execution asks the Guard again, so a route that reaches an ability some
 * other way meets the same rules. The transport check of the server asks only the part of them that needs no tool.
 */
final class Abilities {

	/**
	 * The states of the creation of the server in the current request.
	 */
	public const NOT_ATTEMPTED = 'not_attempted';
	public const SKIPPED       = 'skipped';
	public const CREATED       = 'created';
	public const FAILED        = 'failed';

	/**
	 * The help ability (not a tool of the catalog: it holds no data and changes nothing) and the name a client calls it by.
	 */
	public const HELP      = 'magnero-seo/help';
	public const HELP_NAME = 'magnero-seo-help';

	/**
	 * The runner of the tools, built once from the pieces above.
	 *
	 * @var Runner|null
	 */
	private ?Runner $runner = null;

	/**
	 * What happened to the creation of the server in this request: nothing yet, skipped for the dependency, created, or failed with a fixed code.
	 *
	 * @var array{state: string, code: string}
	 */
	private array $server = array(
		'state' => self::NOT_ATTEMPTED,
		'code'  => '',
	);

	/**
	 * Creates the bridge.
	 *
	 * @param Handlers        $services   The services: the handlers of the families, which tools are wired and the rights of the Guard (Services).
	 * @param PrefsStore      $prefs      The switches.
	 * @param AuditStore      $audit      The audit log.
	 * @param Dependency|null $dependency The check of the adapter; built here when null.
	 * @param Channel|null    $channel    The channel check; built here when null.
	 * @param RawShapes|null  $shapes     What is remembered of the JSON of the request of the server; built here when null.
	 */
	public function __construct(
		private readonly Handlers $services,
		private readonly PrefsStore $prefs,
		private readonly AuditStore $audit,
		private readonly ?Dependency $dependency = null,
		private readonly ?Channel $channel = null,
		private ?RawShapes $shapes = null,
	) {
	}

	/**
	 * Hooks the three registrations. Called by the module while it is on.
	 */
	public function register(): void {
		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
		add_action( 'mcp_adapter_init', array( $this, 'create_server' ) );

		// The one fact the typed schemas need and PHP arrays lose (a JSON object with the keys of a list is not a list) is read where the request of OUR server arrives and forgotten where its
		// dispatch ends; both only look at the route of the server and change nothing.
		add_filter( 'rest_pre_dispatch', array( $this, 'remember_shapes' ), 1, 3 );
		add_filter( 'rest_post_dispatch', array( $this, 'forget_shapes' ), PHP_INT_MAX, 3 );
	}

	/**
	 * Filter of the REST dispatch: for a POST to the route of the server, remembers which objects of the tool arguments only look like lists. The result passes through unchanged.
	 *
	 * @param mixed $result  The result so far (not looked at).
	 * @param mixed $server  The REST server (not looked at).
	 * @param mixed $request The request.
	 */
	public function remember_shapes( mixed $result, mixed $server = null, mixed $request = null ): mixed {
		unset( $server );

		if ( $request instanceof WP_REST_Request && 'POST' === $request->get_method() && self::is_server_route( $request ) ) {
			$this->shapes()->capture( (string) $request->get_body() );
		}

		return $result;
	}

	/**
	 * Filter of the end of the REST dispatch: forgets what was remembered when the dispatch that ends is the POST to the route of the server. The end of any OTHER dispatch (a tool that
	 * runs a REST request of its own, inside the one being served) forgets nothing. The response passes through unchanged.
	 *
	 * @param mixed $response The response (not looked at).
	 * @param mixed $server   The REST server (not looked at).
	 * @param mixed $request  The request.
	 */
	public function forget_shapes( mixed $response, mixed $server = null, mixed $request = null ): mixed {
		unset( $server );

		if ( $request instanceof WP_REST_Request && 'POST' === $request->get_method() && self::is_server_route( $request ) ) {
			$this->shapes()->forget();
		}

		return $response;
	}

	/**
	 * Whether the request is for the route of the server of the plugin. The REST server matches a route without regard to the case of its letters (the pattern it builds ends in the i flag), so
	 * "/magnero-seo-mcp/v1/SERVER" reaches the same server and is the same route here; a longer route, a shorter one and another prefix are not.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	private static function is_server_route( WP_REST_Request $request ): bool {
		return 0 === strcasecmp( '/' . Catalog::ROUTE_NAMESPACE . '/' . Catalog::ROUTE, $request->get_route() );
	}

	/**
	 * The names of the abilities this build registers: one per tool whose parts are wired.
	 *
	 * @return list<string>
	 */
	public function names(): array {
		$names = array();

		foreach ( Catalog::tools() as $tool ) {
			if ( $this->services->wired( $tool ) ) {
				$names[] = $tool->ability();
			}
		}

		return $names;
	}

	/**
	 * Registers the category of the abilities.
	 */
	public function register_category(): void {
		if ( ! function_exists( 'wp_register_ability_category' ) || ! $this->dependency()->ready() ) {
			return;
		}

		wp_register_ability_category(
			Catalog::NAMESPACE,
			array(
				'label'       => 'Magnero SEO',
				'description' => __( 'SEO tools of this site: settings, SEO data of posts and terms, redirects, local business, analysis and reports.', 'magnero-seo' ),
			)
		);
	}

	/**
	 * Registers one ability per wired tool. The three human slots of an ability (label, description, input schema) are the presentation copy of the tool in the language of the moment, made here for a wired tool only; the
	 * callbacks close over the original canonical tool, so what is permitted, validated and run never depends on the language.
	 */
	public function register_abilities(): void {
		if ( ! function_exists( 'wp_register_ability' ) || ! $this->dependency()->ready() ) {
			return;
		}

		$prefs     = $this->prefs->current();
		$read_only = ! $prefs->writes;

		foreach ( Catalog::tools() as $tool ) {
			if ( ! $this->listed( $tool, $prefs ) ) {
				continue;
			}

			$help = McpHelp::listing( $tool, $read_only );

			wp_register_ability(
				$tool->ability(),
				array(
					'label'               => $help['label'],
					'description'         => $help['description'],
					'category'            => Catalog::NAMESPACE,
					'input_schema'        => $help['input_schema'],
					'execute_callback'    => fn ( #[\SensitiveParameter] mixed $input = null ): mixed => $this->runner()->run( $tool, $input ),
					'permission_callback' => fn ( #[\SensitiveParameter] mixed $input = null ): mixed => $this->runner()->permit( $tool, $input ),
					'meta'                => self::meta( $tool ),
				)
			);
		}

		$this->register_help();
	}

	/**
	 * Whether a tool is offered in the tool list right now: it is wired and, while changes are switched off, it is not a tool that can only change something (a write tool WITHOUT a dry run would
	 * refuse every call, so it is left out of the list; one with a dry run stays, marked as read-only mode). The Guard still refuses the call whatever the list said, so this is about honesty and size, never about permission.
	 *
	 * @param Tool  $tool  The tool.
	 * @param Prefs $prefs The switches of the moment.
	 */
	private function listed( Tool $tool, Prefs $prefs ): bool {
		return $this->services->wired( $tool ) && ( ! $tool->is_write() || $prefs->writes || $tool->has_dry_run() );
	}

	/**
	 * The names of the abilities of the server's tool list right now: the listed tools and the help tool.
	 *
	 * @param Prefs $prefs The switches of the moment.
	 * @return list<string>
	 */
	private function server_names( Prefs $prefs ): array {
		$names = array();

		foreach ( Catalog::tools() as $tool ) {
			if ( $this->listed( $tool, $prefs ) ) {
				$names[] = $tool->ability();
			}
		}

		$names[] = self::HELP;

		return $names;
	}

	/**
	 * What the server tells a client when it connects, in the language of the moment: the CURRENT mode (off, read-only or changes allowed) and what a change needs, and where the long text of a tool is.
	 *
	 * @param Prefs $prefs The switches of the moment.
	 */
	public static function instructions( Prefs $prefs ): string {
		if ( ! $prefs->enabled ) {
			return __( 'SEO tools of this site. Mode: SWITCHED OFF. Every tool refuses until an administrator switches the server on (Magnero SEO, MCP screen).', 'magnero-seo' );
		}

		if ( ! $prefs->writes ) {
			return __( 'SEO tools of this site. Mode: READ-ONLY. Reads and dry runs (dry_run:true) work; changes are switched off until an administrator allows them (Magnero SEO, MCP screen). Tool descriptions are short and large nested fields are shown as a plain object or list: call magnero-seo-help with a tool name for the full text and the full structure.', 'magnero-seo' );
		}

		return __( 'SEO tools of this site. Mode: CHANGES ALLOWED. A change needs the permission of the tool and the right to edit that very post or term; use dry_run:true first where a tool has it, send expected_fingerprint from the read tool so a stale change is refused, and every change is audited. Tool descriptions are short and large nested fields are shown as a plain object or list: call magnero-seo-help with a tool name for the full text and the full structure.', 'magnero-seo' );
	}

	/**
	 * Registers the help ability: the full text of one tool (or the names of all tools by family), so the tool list can stay short. It reads only the catalog, so it asks the transport questions only (the server is on,
	 * somebody is signed in, a secure channel) and no tool right.
	 */
	private function register_help(): void {
		wp_register_ability(
			self::HELP,
			array(
				'label'               => __( 'Help for a tool', 'magnero-seo' ),
				'description'         => __( 'Read-only. The full description and the full input schema of one tool of this server, or, without a tool, the tool names by family and the current mode.', 'magnero-seo' ),
				'category'            => Catalog::NAMESPACE,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'tool' => array(
							'type'        => 'string',
							'maxLength'   => 80,
							'description' => __( 'The tool name, with or without the magnero-seo- prefix. Leave it out to list the tools.', 'magnero-seo' ),
						),
					),
					'additionalProperties' => false,
				),
				'execute_callback'    => fn ( #[\SensitiveParameter] mixed $input = null ): mixed => $this->help( $input ),
				'permission_callback' => fn ( #[\SensitiveParameter] mixed $input = null ): mixed => $this->help_permit(),
				'meta'                => array(
					'show_in_rest' => false,
					'public'       => false,
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
					'mcp'          => array(
						'public' => false,
						'type'   => 'tool',
					),
				),
			)
		);
	}

	/**
	 * The permission of the help ability: the server is on, somebody is signed in, the channel is secure, and the caller holds a base capability to use the MCP tools (edit_posts or manage_options),
	 * so a subscriber or customer never learns the server's mode or tool list.
	 */
	private function help_permit(): true|WP_Error {
		if ( ! $this->prefs->current()->enabled ) {
			return Fail::error( 'mcp_disabled', 'The MCP server is switched off on this site.', 403 );
		}

		if ( get_current_user_id() < 1 ) {
			return Fail::error( 'mcp_unauthenticated', 'Authentication is required.', 401 );
		}

		if ( ! ( $this->channel ?? new Channel() )->secure() ) {
			return Fail::error( 'mcp_insecure_transport', 'This tool is only served over HTTPS.', 403 );
		}

		return current_user_can( 'edit_posts' ) || current_user_can( 'manage_options' )
			? true
			: Fail::error( 'mcp_forbidden', 'You are not allowed to do that.', 403 );
	}

	/**
	 * Whether the caller holds the tool-level permission and capability required to inspect a tool's schema through the help ability.
	 *
	 * @param Tool $tool The tool.
	 */
	private function help_allows_tool( Tool $tool ): bool {
		if ( null !== $tool->permission && true !== $this->services->rights()->permission( $tool->permission ) ) {
			return false;
		}

		if ( null !== $tool->capability && ! current_user_can( $tool->capability ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Runs the help ability: asks the permission again (a route that reaches the ability some other way meets the same rule), then answers from the catalog, filtered to the tools the caller may use.
	 *
	 * @param mixed $input The arguments as they arrived.
	 * @return array<string, mixed>|WP_Error
	 */
	private function help( mixed $input ): array|WP_Error {
		$allowed = $this->help_permit();

		if ( $allowed instanceof WP_Error ) {
			return $allowed;
		}

		if ( null !== $input && ! is_array( $input ) ) {
			return Fail::from( Outcome::refused( Outcome::INVALID, array( new Issue( 'tool', 'invalid_type', 'Only "tool" (a text) is accepted.' ) ) ) );
		}

		$prefs = $this->prefs->current();
		$mode  = ! $prefs->enabled ? 'off' : ( $prefs->writes ? 'changes_allowed' : 'read_only' );
		$args  = is_array( $input ) ? $input : array();

		if ( array() !== array_diff( array_keys( $args ), array( 'tool' ) ) || ( isset( $args['tool'] ) && ( ! is_string( $args['tool'] ) || strlen( $args['tool'] ) > 80 ) ) ) {
			return Fail::from( Outcome::refused( Outcome::INVALID, array( new Issue( 'tool', 'invalid_type', 'Only "tool" (a text) is accepted.' ) ) ) );
		}

		if ( ! isset( $args['tool'] ) || '' === $args['tool'] ) {
			$families = array();

			foreach ( Catalog::tools() as $tool ) {
				if ( $this->services->wired( $tool ) && $this->help_allows_tool( $tool ) ) {
					$families[ McpHelp::text( Catalog::FAMILIES[ $tool->family ] ) ][] = $tool->tool_name();
				}
			}

			return array(
				'tool'     => self::HELP_NAME,
				'status'   => Outcome::OK,
				'mode'     => $mode,
				'families' => $families,
			);
		}

		$name = preg_replace( '/\A' . preg_quote( Catalog::NAMESPACE, '/' ) . '[-\/]/', '', strtolower( $args['tool'] ) );
		$tool = Catalog::find( is_string( $name ) ? $name : '' );

		if ( null === $tool ) {
			return Fail::from( Outcome::refused( Outcome::NOT_FOUND ) );
		}

		if ( ! $this->help_allows_tool( $tool ) ) {
			return Fail::error( 'mcp_forbidden', 'You are not allowed to do that.', 403 );
		}

		if ( ! $this->services->wired( $tool ) ) {
			return Fail::from( Outcome::refused( Outcome::NOT_FOUND ) );
		}

		$text = McpHelp::full( $tool );

		return array(
			'tool'         => self::HELP_NAME,
			'status'       => Outcome::OK,
			'mode'         => $mode,
			'name'         => $tool->tool_name(),
			'label'        => $text['label'],
			'description'  => $text['description'],
			'input_schema' => $text['input_schema'],
			'changes_data' => $tool->is_write(),
			'dry_run'      => $tool->has_dry_run(),
			'destructive'  => $tool->destructive,
			'listed'       => $this->listed( $tool, $prefs ),
			'expects'      => null === Concurrency::own_name( $tool ) ? null : Concurrency::NAME,
			'read_tool'    => null === Concurrency::own_name( $tool ) ? null : Concurrency::read_tool( $tool ),
		);
	}

	/**
	 * Creates the one server of the plugin, during the action of the adapter that exists for that.
	 *
	 * @param object $adapter The MCP Adapter instance the action passes.
	 */
	public function create_server( object $adapter ): void {
		if ( ! $this->dependency()->ready() ) {
			$this->server = array(
				'state' => self::SKIPPED,
				'code'  => 'dependency',
			);

			return;
		}

		$create = array( $adapter, 'create_server' );

		if ( ! is_callable( $create ) ) {
			$this->server = array(
				'state' => self::FAILED,
				'code'  => 'no_create_server',
			);

			return;
		}

		// A null error handler and a null observability handler stand for the adapter's null handlers: nothing of a call is logged by the adapter.
		$result = call_user_func(
			$create,
			Catalog::SERVER_ID,
			Catalog::ROUTE_NAMESPACE,
			Catalog::ROUTE,
			'Magnero SEO',
			self::instructions( $this->prefs->current() ),
			'v1.0.0',
			array( Dependency::TRANSPORT ),
			null,
			null,
			$this->server_names( $this->prefs->current() ),
			array(),
			array(),
			array( $this, 'transport_allowed' )
		);

		// The adapter answers itself on success and a WP_Error on failure. Only the fixed code of the error is kept: its message can carry names and
		// internal text, and a failed creation must never be reported as a registered server.
		$this->server = is_wp_error( $result )
			? array(
				'state' => self::FAILED,
				'code'  => self::fixed_code( $result->get_error_code() ),
			)
			: array(
				'state' => self::CREATED,
				'code'  => '',
			);
	}

	/**
	 * What happened to the creation of the server in this request. It is only ever "created" or "failed" in a request in which the adapter fired its action
	 * (a REST request or a command line run); an admin page never fires it, so this is never proof that a client can connect.
	 *
	 * @return array{state: string, code: string}
	 */
	public function server_state(): array {
		return $this->server;
	}

	/**
	 * The transport check of the server: switched on, somebody signed in, secure channel. It answers a plain yes or no (the adapter turns a no into a
	 * refusal without saying why); the rights of the tool are asked by the tool itself.
	 *
	 * @param WP_REST_Request $request The request (not looked at).
	 */
	public function transport_allowed( WP_REST_Request $request ): bool {
		unset( $request );

		return $this->prefs->current()->enabled && get_current_user_id() > 0 && ( $this->channel ?? new Channel() )->secure();
	}

	/**
	 * What the screen shows about the registration: the dependency, the configured endpoint, the names of the tools and what happened to the creation of the
	 * server in this request (which is nothing on an admin page).
	 *
	 * @return array{dependency: array<string, mixed>, endpoint: string, tools: list<string>, abilities_api: bool, server: array{state: string, code: string}}
	 */
	public function status(): array {
		return array(
			'server'        => $this->server,
			'dependency'    => $this->dependency()->status(),
			'endpoint'      => rest_url( Catalog::ROUTE_NAMESPACE . '/' . Catalog::ROUTE ),
			'tools'         => $this->names(),
			'abilities_api' => function_exists( 'wp_register_ability' ),
		);
	}

	/**
	 * The metadata of an ability: private everywhere but the custom server, with explicit booleans.
	 *
	 * @param Tool $tool The tool.
	 * @return array<string, mixed>
	 */
	public static function meta( Tool $tool ): array {
		return array(
			'show_in_rest' => false,
			'public'       => false,
			'annotations'  => array(
				'readonly'    => ! $tool->is_write(),
				'destructive' => $tool->destructive,
				'idempotent'  => $tool->idempotent,
			),
			'mcp'          => array(
				'public' => false,
				'type'   => 'tool',
			),
		);
	}

	/**
	 * The dependency check, built the first time it is asked.
	 */
	private function dependency(): Dependency {
		return $this->dependency ?? new Dependency();
	}

	/**
	 * A code of the adapter reduced to plain characters: lowercase letters, digits and underscores, at most 40.
	 *
	 * @param mixed $code The code of a WP_Error.
	 */
	private static function fixed_code( mixed $code ): string {
		$text = is_string( $code ) ? strtolower( $code ) : '';

		return 1 === preg_match( '/\A[a-z0-9_]{1,40}\z/D', $text ) ? $text : 'unknown';
	}

	/**
	 * The runner, built the first time a call needs it.
	 */
	private function runner(): Runner {
		$this->runner ??= new Runner( new Guard( $this->prefs->current( ... ), $this->services->rights(), $this->channel ?? new Channel() ), $this->services, $this->audit, null, $this->shapes() );

		return $this->runner;
	}

	/**
	 * What is remembered of the JSON of the request being served, built the first time it is asked.
	 */
	private function shapes(): RawShapes {
		$this->shapes ??= new RawShapes();

		return $this->shapes;
	}
}
