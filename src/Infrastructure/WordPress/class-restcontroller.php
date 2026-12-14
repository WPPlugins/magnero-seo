<?php
/**
 * The magnero-seo/v1 REST API.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress;

use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\CustomFields\Limits;
use MagneroSEO\Domain\ImageCatalog;
use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\MCP\ObjectSpec;
use MagneroSEO\Domain\Migration\Migrator;
use MagneroSEO\Domain\Migration\Report;
use MagneroSEO\Domain\MetaSchema;
use MagneroSEO\Domain\Settings;
use MagneroSEO\Domain\SettingsSchema;
use MagneroSEO\Domain\Technical\Directives;
use MagneroSEO\Domain\Url;
use MagneroSEO\Domain\VersionDecision;
use MagneroSEO\Infrastructure\WordPress\Localization\MetaIssueMessages;
use MagneroSEO\Infrastructure\WordPress\Localization\SettingsIssueMessages;
use MagneroSEO\Modules\Registry;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The magnero-seo/v1 REST API.
 *
 *   GET|PATCH /settings                              manage_options
 *   GET|PATCH /posts/{id}/meta                       edit_post on that post
 *   GET|PATCH /terms/{taxonomy}/{id}/meta            edit_term on that term
 *   GET       /diagnostics                           manage_options; with post_id (or term_id): and edit_post (edit_term) on that object
 *   GET       /data/status                           manage_options
 *   POST      /data/migrate                          manage_options (one batch of 1 to 100 records, explicit)
 *
 * Every handler checks authorisation itself in addition to its permission callback, and validates its
 * input with the domain schema itself in addition to the argument schema WordPress applies over HTTP,
 * so a handler called directly is exactly as strict as one reached through a request.
 *
 * The diagnostics also say which social image the policy would show (see SocialImage): for the site's default image,
 * or with "post_id" or "term_id" (never both) for one object. They carry fixed codes only: no URL, no file path, no
 * attachment ID and nothing of the content.
 *
 * PATCH is a partial update: a field that is not in the body is left alone; null (or "" for text) unsets. The switches of
 * the meta routes ("noindex", "nofollow" and the breadcrumb switch) take a JSON boolean or null only: the text "false", the
 * text "true", 0 and 1 are a 400 `rest_invalid_param`, never converted (WordPress would convert them before the handler),
 * and a refused patch changes nothing.
 *
 * The settings document carries the sitemap preferences next to the others (four switches, the URLs per file and images
 * per URL counts, two exclusion ID lists, and a "sitemap" choice inside each post type and taxonomy entry). The route only
 * stores them: it registers no sitemap and the diagnostics list no sitemap module. Each of them reaches the domain
 * schema exactly as sent, so that a number given as text, a float or a boolean is a 400 and never a coerced value. An
 * exclusion list sent as a JSON object ("{}" or {"0":7}) is a 400 as well: WordPress decodes a JSON body to arrays only,
 * where it could not be told from a list, so the settings handler looks at the raw body for that one shape.
 *
 * The two redirect settings follow the same rules: the switch "redirects_enabled" takes a JSON boolean or null and the list
 * "redirects_allowed_hosts" a JSON list of host names (or null for the empty list, which blocks every redirect to another
 * site), each exactly as sent. The text "false", the number 1, a bare text where a list is needed and a JSON object where a list
 * is needed ("{}" or {"0":"a.example"}) are a 400 `magneroseo_invalid_settings` and change nothing, the other fields of the same
 * patch included: nothing is converted, trimmed or split on the way, and the domain schema is the one judge of the list (its
 * length, its entries and their spelling). The route only stores them: it creates no rule and starts no watching of addresses,
 * and a changed choice takes effect on the next WordPress request.
 *
 * The meta routes. The fourteen base fields need the right to edit the object and nothing else; the eight advanced robots directives need the content permission of the role policy as well (the
 * technical module, the sidebar of the editor, the MCP tools and the registered meta of the core routes ask the same), and it is asked of an ACTUAL change of a directive (setting, changing or
 * removing it): a 403 `rest_forbidden` that writes nothing, the base fields of the same patch included. A patch is applied to the document as the database holds it when the write happens, by a
 * conditional write, so a field another writer added in between is kept; one that is overtaken at every attempt is a 409 `magneroseo_write_conflict` that wrote nothing. The settings route
 * writes the same way (SettingsRepository::patch()): the fields the patch names are applied to the settings as the database holds them when the write happens, what another administrator changed in
 * between is kept, and a patch that is overtaken at every attempt is the same 409.
 *

 * A write to a stored document of a newer, unknown or damaged version is a 409 `magneroseo_unsupported_document`
 * and changes nothing. In the same way a migration that finds the stored data version or checkpoint to be one
 * this build cannot read is a 409 `magneroseo_unsupported_data_state` (see GLOBAL_STATE_CODES): a refusal to touch
 * somebody else's data, not a server fault. Everything else that stops a migration for real (a write that
 * failed, a state that could not be saved or put back, an exception) stays a 500.
 */
final class RestController {

	public const ROUTE_NAMESPACE = 'magnero-seo/v1';

	/**
	 * The error code of a migration that refused to run over, or stopped before saving over, a stored data version
	 * or migration checkpoint that is not this build's to read.
	 */
	public const UNSUPPORTED_STATE = 'magneroseo_unsupported_data_state';

	/**
	 * The migration report codes that mean exactly that, whether the call was refused up front (rejected) or the
	 * marker turned up while it was running (failed). The data panel explains the same five codes.
	 *
	 * @var list<string>
	 */
	public const GLOBAL_STATE_CODES = array(
		Report::CODE_DATA_VERSION_NEWER,
		Report::CODE_DATA_VERSION_INVALID,
		Report::CODE_CHECKPOINT_NEWER,
		Report::CODE_CHECKPOINT_INVALID,
		Report::CODE_CHECKPOINT_UNKNOWN_STAGE,
	);

	/**
	 * Creates the controller.
	 *
	 * @param SettingsRepository  $settings  Settings repository.
	 * @param MetaRepository      $post_meta Post meta repository.
	 * @param MetaRepository      $term_meta Term meta repository.
	 * @param ObjectSupport       $support   Post type and taxonomy support list.
	 * @param Access              $access    Capability checks.
	 * @param PluginInspector     $inspector Detector of other SEO plugins.
	 * @param MigrationService    $migration Data migration service.
	 * @param Registry            $modules   Registry of the front end modules, as booted for this request.
	 * @param ImageCatalog|null   $images    Media library facts for the social image diagnostics; null uses the media catalog of the product.
	 * @param ContextFactory|null $contexts  Builder of the post context of the social image diagnostics; null uses a plain one.
	 */
	public function __construct(
		private readonly SettingsRepository $settings,
		private readonly MetaRepository $post_meta,
		private readonly MetaRepository $term_meta,
		private readonly ObjectSupport $support,
		private readonly Access $access,
		private readonly PluginInspector $inspector,
		private readonly MigrationService $migration,
		private readonly Registry $modules,
		private readonly ?ImageCatalog $images = null,
		private readonly ?ContextFactory $contexts = null,
	) {
	}

	/**
	 * Hooks the route registration and the body contract filter.
	 */
	public function register(): void {
		Hooks::on_action( 'rest_api_init', array( $this, 'register_routes' ) );

		add_filter( 'rest_pre_dispatch', array( $this, 'reject_non_object_body' ), 10, 3 );
	}

	/**
	 * The body contract of every write: a PATCH that declares JSON must send one JSON **object** ("{}" is an
	 * empty patch). An empty body, "null", a list ("[]", "[1,2]") and bare scalars ("x", 5, true) are a 400
	 * `magneroseo_invalid_body`. Besides being the contract, this keeps those bodies away from
	 * WP_REST_Request::sanitize_params(), which iterates a string/int body with `foreach` on every route that
	 * declares arguments (PHP warning, wp-includes/rest-api/class-wp-rest-request.php). Malformed JSON is
	 * left to core (rest_invalid_json); core answers it before the permission check as well.
	 *
	 * @param mixed $result  Short circuit value from earlier filters; null to proceed.
	 * @param mixed $server  REST server.
	 * @param mixed $request REST request.
	 */
	public function reject_non_object_body( mixed $result, mixed $server, mixed $request ): mixed {
		if ( null !== $result || ! $request instanceof WP_REST_Request ) {
			return $result;
		}

		if ( ! str_starts_with( (string) $request->get_route(), '/' . self::ROUTE_NAMESPACE . '/' ) ) {
			return $result;
		}

		return $this->json_body_problem( $request, false ) ?? $result;
	}

	/**
	 * Registers the magnero-seo/v1 routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::ROUTE_NAMESPACE,
			'/settings',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_settings' ),
					'permission_callback' => array( $this, 'can_manage_settings' ),
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'patch_settings' ),
					'permission_callback' => array( $this, 'can_manage_settings' ),
					'args'                => $this->settings_args(),
				),
			)
		);

		register_rest_route(
			self::ROUTE_NAMESPACE,
			'/posts/(?P<id>\d+)/meta',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_post_meta' ),
					'permission_callback' => array( $this, 'can_edit_post' ),
					'args'                => array( 'id' => $this->id_arg() ),
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'patch_post_meta' ),
					'permission_callback' => array( $this, 'can_edit_post' ),
					'args'                => array( 'id' => $this->id_arg() ) + $this->meta_args(),
				),
			)
		);

		register_rest_route(
			self::ROUTE_NAMESPACE,
			'/terms/(?P<taxonomy>[a-z0-9_-]+)/(?P<id>\d+)/meta',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_term_meta' ),
					'permission_callback' => array( $this, 'can_edit_term' ),
					'args'                => array(
						'id'       => $this->id_arg(),
						'taxonomy' => $this->taxonomy_arg(),
					),
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'patch_term_meta' ),
					'permission_callback' => array( $this, 'can_edit_term' ),
					'args'                => array(
						'id'       => $this->id_arg(),
						'taxonomy' => $this->taxonomy_arg(),
					) + $this->meta_args(),
				),
			)
		);

		register_rest_route(
			self::ROUTE_NAMESPACE,
			'/diagnostics',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_diagnostics' ),
					'permission_callback' => array( $this, 'can_manage_settings' ),
					'args'                => array(
						'post_id' => $this->object_arg(),
						'term_id' => $this->object_arg(),
					),
				),
			)
		);

		register_rest_route(
			self::ROUTE_NAMESPACE,
			'/data/status',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_data_status' ),
					'permission_callback' => array( $this, 'can_manage_settings' ),
				),
			)
		);

		register_rest_route(
			self::ROUTE_NAMESPACE,
			'/data/migrate',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'run_migration' ),
					'permission_callback' => array( $this, 'can_manage_settings' ),
					'args'                => array(
						'batch' => array(
							'type'     => 'integer',
							'minimum'  => Migrator::MIN_BATCH,
							'maximum'  => Migrator::MAX_BATCH,
							'required' => false,
						),
					),
				),
			)
		);
	}

	// ---------------------------------------------------------------- permissions

	/**
	 * Permission callback of the settings, diagnostics and data routes.
	 */
	public function can_manage_settings(): true|WP_Error {
		return $this->access->manage_settings();
	}

	/**
	 * Permission callback of the post meta routes.
	 *
	 * @param WP_REST_Request $request REST request.
	 */
	public function can_edit_post( WP_REST_Request $request ): true|WP_Error {
		return $this->access->edit_post( (int) $request->get_param( 'id' ) );
	}

	/**
	 * Permission callback of the term meta routes.
	 *
	 * @param WP_REST_Request $request REST request.
	 */
	public function can_edit_term( WP_REST_Request $request ): true|WP_Error {
		return $this->access->edit_term( (string) $request->get_param( 'taxonomy' ), (int) $request->get_param( 'id' ) );
	}

	// ---------------------------------------------------------------- settings

	/**
	 * Handler of GET /settings.
	 */
	public function get_settings(): WP_REST_Response|WP_Error {
		$allowed = $this->access->manage_settings();

		if ( $allowed instanceof WP_Error ) {
			return $allowed;
		}

		return rest_ensure_response( $this->settings->get()->to_array() );
	}

	/**
	 * Handler of PATCH /settings.
	 *
	 * @param WP_REST_Request $request REST request.
	 */
	public function patch_settings( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$allowed = $this->access->manage_settings();

		if ( $allowed instanceof WP_Error ) {
			return $allowed;
		}

		$body = $this->body( $request );

		if ( $body instanceof WP_Error ) {
			return $body;
		}

		$input = $this->with_sent_list_shapes( $request, $body );

		// The ACF field mapping decides which stored field of the site may be read into the head of every page, so changing it (the switch or the mappings) is the security
		// permission's (an administrator, never delegated) and not the settings permission's, which the route has already asked. It is asked before the input is judged.
		if ( array_key_exists( 'acf_enabled', $input ) || array_key_exists( 'acf_mappings', $input ) ) {
			$secure = $this->access->permission( Permission::SECURITY );

			if ( $secure instanceof WP_Error ) {
				return $secure;
			}
		}

		// The three reads are kept as they were (same calls, same order, once each) and held, so that a refusal is presented against exactly what was judged. They are not reused by patch_input() below.
		$post_types = $this->support->post_types();
		$taxonomies = $this->support->taxonomies();
		$basis      = $this->settings->get();
		$parsed     = SettingsSchema::parse( $input, $post_types, $taxonomies, $basis );

		if ( array() !== $parsed['issues'] ) {
			return $this->invalid( 'magneroseo_invalid_settings', SettingsIssueMessages::project( $parsed['issues'], $input, $post_types, $taxonomies, $basis ) );
		}

		// The input is judged again against the settings as the database holds them when the write happens, and the patch is applied to that same read by a conditional write on the exact bytes that were
		// read (SettingsRepository::patch_input()): what another administrator changed in between (the redirect hosts, the deletion of the data on uninstall, a field mapping that a template of this
		// input uses) is seen and kept, a document of a newer version is never replaced, and a patch that is overtaken at every attempt is a 409 that wrote nothing.
		$result = $this->settings->patch_input( $input, $this->support->post_types(), $this->support->taxonomies() );

		return match ( $result['status'] ) {
			SettingsRepository::WRITE_INVALID => $this->invalid( 'magneroseo_invalid_settings', $result['issues'] ),
			SettingsRepository::WRITE_WRITTEN, SettingsRepository::WRITE_UNCHANGED => rest_ensure_response( $this->settings->fresh()['settings']->to_array() ),
			SettingsRepository::WRITE_BLOCKED => null === $result['blocker'] ? new WP_Error( 'magneroseo_write_failed', __( 'The settings could not be saved.', 'magnero-seo' ), array( 'status' => 500 ) ) : Blocked::error( 'settings', $result['blocker'] ),
			SettingsRepository::WRITE_STALE => new WP_Error( 'magneroseo_write_conflict', __( 'The settings changed while they were being saved, so nothing was written. Read them again and retry.', 'magnero-seo' ), array( 'status' => 409 ) ),
			default => new WP_Error( 'magneroseo_write_failed', __( 'The settings could not be saved.', 'magnero-seo' ), array( 'status' => 500 ) ),
		};
	}

	// ---------------------------------------------------------------- post meta

	/**
	 * Handler of GET /posts/{id}/meta.
	 *
	 * @param WP_REST_Request $request REST request.
	 */
	public function get_post_meta( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id      = (int) $request->get_param( 'id' );
		$allowed = $this->access->edit_post( $id );

		if ( $allowed instanceof WP_Error ) {
			return $allowed;
		}

		return $this->post_response( $id, $this->post_meta->get( $id ) );
	}

	/**
	 * Handler of PATCH /posts/{id}/meta.
	 *
	 * @param WP_REST_Request $request REST request.
	 */
	public function patch_post_meta( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id      = (int) $request->get_param( 'id' );
		$allowed = $this->access->edit_post( $id );

		if ( $allowed instanceof WP_Error ) {
			return $allowed;
		}

		$document = $this->apply_meta_patch( $request, $this->post_meta, 'post', $id );

		return $document instanceof WP_Error ? $document : $this->post_response( $id, $document );
	}

	// ---------------------------------------------------------------- term meta

	/**
	 * Handler of GET /terms/{taxonomy}/{id}/meta.
	 *
	 * @param WP_REST_Request $request REST request.
	 */
	public function get_term_meta( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$taxonomy = (string) $request->get_param( 'taxonomy' );
		$id       = (int) $request->get_param( 'id' );
		$allowed  = $this->access->edit_term( $taxonomy, $id );

		if ( $allowed instanceof WP_Error ) {
			return $allowed;
		}

		return $this->term_response( $taxonomy, $id, $this->term_meta->get( $id ) );
	}

	/**
	 * Handler of PATCH /terms/{taxonomy}/{id}/meta.
	 *
	 * @param WP_REST_Request $request REST request.
	 */
	public function patch_term_meta( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$taxonomy = (string) $request->get_param( 'taxonomy' );
		$id       = (int) $request->get_param( 'id' );
		$allowed  = $this->access->edit_term( $taxonomy, $id );

		if ( $allowed instanceof WP_Error ) {
			return $allowed;
		}

		$document = $this->apply_meta_patch( $request, $this->term_meta, 'term', $id );

		return $document instanceof WP_Error ? $document : $this->term_response( $taxonomy, $id, $document );
	}

	// ---------------------------------------------------------------- diagnostics

	/**
	 * Handler of GET /diagnostics. The optional "post_id" or "term_id" asks for the social image of that object; both
	 * together, or one that is not a positive whole number, is a 400. The administrator check comes first; then the
	 * ordinary object check (404 for a missing object, 403 for one the caller may not edit).
	 *
	 * @param WP_REST_Request|null $request REST request, null for the site level answer.
	 */
	public function get_diagnostics( ?WP_REST_Request $request = null ): WP_REST_Response|WP_Error {
		$allowed = $this->access->manage_settings();

		if ( $allowed instanceof WP_Error ) {
			return $allowed;
		}

		$social = $this->social_image( $request );

		if ( $social instanceof WP_Error ) {
			return $social;
		}

		$conflicts = $this->inspector->conflicts();
		$modules   = $this->modules->status();

		// Output needs a module that is on and no other full SEO plugin owning the head. A module that is registered
		// but prints nothing because another plugin owns the head is a state of the second condition, not of the module.
		$module_on = in_array( true, array_column( $modules, 'active' ), true );

		return rest_ensure_response(
			array(
				'plugin_version'          => defined( 'MAGNERO_SEO_VERSION' ) ? MAGNERO_SEO_VERSION : null,
				'settings_version'        => Settings::VERSION,
				'modules'                 => $modules,
				'frontend_output'         => $module_on && $this->inspector->owns_frontend(),
				'conflicts'               => $conflicts,
				'site_indexable'          => (bool) get_option( 'blog_public' ),
				// Whether the theme declares the feature, and whether WordPress will print a <title> at all: block
				// themes do not declare title-tag, WordPress prints their title unconditionally while rendering the
				// block template (wp-includes/block-template.php, _block_template_render_title_tag).
				'title_tag_supported'     => current_theme_supports( 'title-tag' ),
				'document_title_rendered' => current_theme_supports( 'title-tag' ) || wp_is_block_theme(),
				'supported_post_types'    => $this->support->post_types(),
				'supported_taxonomies'    => $this->support->taxonomies(),
				'social_image'            => $social,
			)
		);
	}

	/**
	 * The social image part of the diagnostics: what the social image policy chooses for the site's default image, or
	 * for the post or term that was asked for. The module being off is answered without looking at any image; the
	 * answer is built from the same catalog and the same policy as the front end and never changes the main query or
	 * any global. The identifiers are parsed here; the choice is made by SocialImageDiagnostics, which the MCP tool
	 * "diagnostics-get" asks as well.
	 *
	 * @param WP_REST_Request|null $request REST request, null for the site level answer.
	 * @return array<string, mixed>|WP_Error
	 */
	private function social_image( ?WP_REST_Request $request ): array|WP_Error {
		$post_id = null === $request ? null : $this->object_id( $request, 'post_id' );
		$term_id = null === $request ? null : $this->object_id( $request, 'term_id' );
		$issues  = SocialImageDiagnostics::issues( $post_id, $term_id );

		if ( array() !== $issues ) {
			return $this->invalid( SocialImageDiagnostics::INVALID_CODE, $issues );
		}

		$service = new SocialImageDiagnostics(
			$this->access,
			$this->settings,
			$this->post_meta,
			$this->term_meta,
			fn (): Registry => $this->modules,
			$this->images,
			$this->contexts
		);

		return $service->report( is_int( $post_id ) ? $post_id : null, is_int( $term_id ) ? $term_id : null );
	}

	/**
	 * A diagnostics object parameter as a positive whole number (an integer, or the digits of one as a query string
	 * carries them), null when it was not sent, false when it was sent as anything else: zero, a negative or decimal
	 * number, text, a list...
	 *
	 * @param WP_REST_Request $request REST request.
	 * @param string          $name    Parameter name.
	 */
	private function object_id( WP_REST_Request $request, string $name ): int|false|null {
		if ( ! $request->has_param( $name ) ) {
			return null;
		}

		$value = $request->get_param( $name );

		if ( is_int( $value ) ) {
			return $value > 0 ? $value : false;
		}

		return is_string( $value ) && 1 === preg_match( '/^[1-9][0-9]{0,17}$/', $value ) ? (int) $value : false;
	}

	// ---------------------------------------------------------------- data lifecycle

	/**
	 * Handler of GET /data/status.
	 */
	public function get_data_status(): WP_REST_Response|WP_Error {
		$allowed = $this->access->manage_settings();

		if ( $allowed instanceof WP_Error ) {
			return $allowed;
		}

		return rest_ensure_response( $this->migration->status() );
	}

	/**
	 * Runs one explicit batch (the optional "batch", 1 to 100, default 100) of the data migration. Nothing
	 * scans or migrates on its own; each call is one request by someone who may manage the settings.
	 *
	 * The answers: 400 for a bad request (checked before the migration is called), 501 multisite, 409 for a live
	 * lock (`magneroseo_migration_locked`) and for stored state that is not this build's to read
	 * (`magneroseo_unsupported_data_state`, with the reason code and the report's counters, never stored content), 500
	 * for any other stop (`magneroseo_migration_failed`).
	 *
	 * @param WP_REST_Request $request REST request.
	 */
	public function run_migration( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$allowed = $this->access->manage_settings();

		if ( $allowed instanceof WP_Error ) {
			return $allowed;
		}

		$body = $this->body( $request );

		if ( $body instanceof WP_Error ) {
			return $body;
		}

		$issues = array();

		foreach ( array_keys( $body ) as $key ) {
			if ( 'batch' !== $key ) {
				/* translators: %s: the name of a field that was sent and is not known, as it was sent */
				$issues[] = new Issue( (string) $key, 'unknown_key', sprintf( __( 'Unknown field "%s".', 'magnero-seo' ), (string) $key ) );
			}
		}

		$batch = $body['batch'] ?? Migrator::MAX_BATCH;

		// A form post carries numbers as strings.
		if ( is_string( $batch ) && preg_match( '/^[0-9]{1,3}$/', $batch ) === 1 ) {
			$batch = (int) $batch;
		}

		if ( ! is_int( $batch ) || $batch < Migrator::MIN_BATCH || $batch > Migrator::MAX_BATCH ) {
			/* translators: 1: the smallest batch size, 2: the largest batch size; "batch" is the name of the request field and stays as it is */
			$issues[] = new Issue( 'batch', 'invalid_batch', sprintf( __( '"batch" must be an integer from %1$d to %2$d.', 'magnero-seo' ), Migrator::MIN_BATCH, Migrator::MAX_BATCH ) );
		}

		if ( array() !== $issues || ! is_int( $batch ) ) {
			return $this->invalid( 'magneroseo_invalid_migration', $issues );
		}

		$report = $this->migration->run( $batch );

		if ( Report::CODE_MULTISITE === $report->code ) {
			return new WP_Error(
				'magneroseo_multisite_unsupported',
				__( 'The data migration supports single-site installs only.', 'magnero-seo' ),
				array(
					'status' => 501,
					'report' => $report->to_array(),
				)
			);
		}

		if ( Report::LOCKED === $report->status ) {
			return new WP_Error(
				'magneroseo_migration_locked',
				__( 'Another migration run is in progress.', 'magnero-seo' ),
				array(
					'status' => 409,
					'report' => $report->to_array(),
				)
			);
		}

		if ( in_array( $report->code, self::GLOBAL_STATE_CODES, true ) && ( Report::REJECTED === $report->status || Report::FAILED === $report->status ) ) {
			return new WP_Error(
				self::UNSUPPORTED_STATE,
				__( 'The stored data version or migration progress is not one this version of the plugin can read safely, so the migration stopped and left it as it was.', 'magnero-seo' ),
				array(
					'status' => 409,
					'reason' => $report->code,
					'report' => $report->to_array(),
				)
			);
		}

		if ( Report::FAILED === $report->status || Report::REJECTED === $report->status ) {
			return new WP_Error(
				'magneroseo_migration_failed',
				__( 'The migration stopped; no progress was saved.', 'magnero-seo' ),
				array(
					'status' => 500,
					'report' => $report->to_array(),
				)
			);
		}

		return rest_ensure_response( $report->to_array() );
	}

	// ---------------------------------------------------------------- helpers

	/**
	 * Validates the request body and applies it as a meta patch.
	 *
	 * The patch is written the way every writer without a basis of its own writes (MetaRepository::patch_permitted()): onto the document as the database holds it when the write happens, by a
	 * conditional write, so a field another writer added in between is kept and a document that is not writable is never replaced. The eight advanced robots directives need the content permission
	 * of the role policy on top of the right on the object (the permission callback and the handler ask that one), and it is asked of an ACTUAL change of a directive, on the document the write is
	 * based on: a 403 that writes nothing, the base fields of the same request included. A patch that is overtaken at every attempt is a 409 that wrote nothing.
	 *
	 * @param WP_REST_Request $request    REST request.
	 * @param MetaRepository  $repository Repository of the object type.
	 * @param string          $type       Object type: post or term.
	 * @param int             $id         Post or term ID.
	 * @return array<string, string|bool>|WP_Error The stored document after the patch.
	 */
	private function apply_meta_patch( WP_REST_Request $request, MetaRepository $repository, string $type, int $id ): array|WP_Error {
		$body = $this->body( $request );

		if ( $body instanceof WP_Error ) {
			return $body;
		}

		// The templates of a post may use the variables of the ACF mappings registered for ITS type (the current settings, asked for this very write); a term takes none.
		$post_type = 'post' === $type ? get_post_type( $id ) : false;
		$variables = is_string( $post_type ) ? $this->settings->get()->acf_tokens( $post_type ) : array();
		$issues    = MetaSchema::validate( $body, $variables );

		if ( array() !== $issues ) {
			// The sentence of each issue has the language of the person (the same body and variable names the validation used); the path, the code and the three-key row stay as they are.
			return $this->invalid(
				'magneroseo_invalid_meta',
				array_map( static fn ( Issue $issue ): Issue => new Issue( $issue->path, $issue->code, MetaIssueMessages::message( $issue, $body, $variables ) ), $issues )
			);
		}

		$blocked = $repository->blocker( $id );

		if ( null !== $blocked ) {
			return Blocked::error( 'meta', $blocked );
		}

		$permit = fn (): bool => 'term' === $type
			? $this->access->user_can_edit_term_with( get_current_user_id(), $id, Permission::CONTENT )
			: $this->access->user_can_edit_post_with( get_current_user_id(), $id, Permission::CONTENT );
		$result = $repository->patch_permitted( $id, MetaSchema::normalize_patch( $body ), $permit );

		return match ( $result['status'] ) {
			MetaRepository::WRITE_WRITTEN, MetaRepository::WRITE_UNCHANGED => $result['document'],
			MetaRepository::WRITE_FORBIDDEN => new WP_Error( 'rest_forbidden', __( 'You are not allowed to change the advanced robots directives.', 'magnero-seo' ), array( 'status' => 403 ) ),
			MetaRepository::WRITE_BLOCKED => Blocked::error( 'meta', $repository->blocker( $id ) ?? VersionDecision::blocked( VersionDecision::CORRUPT_DOCUMENT ) ),
			MetaRepository::WRITE_STALE => new WP_Error( 'magneroseo_write_conflict', __( 'The SEO data changed while it was being saved, so nothing was written. Read it again and retry.', 'magnero-seo' ), array( 'status' => 409 ) ),
			default => new WP_Error( 'magneroseo_write_failed', __( 'The SEO data could not be saved.', 'magnero-seo' ), array( 'status' => 500 ) ),
		};
	}

	/**
	 * The request body as a field map. Query and URL parameters are not part of a patch.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return array<array-key, mixed>|WP_Error
	 */
	private function body( WP_REST_Request $request ): array|WP_Error {
		$problem = $this->json_body_problem( $request, true );

		if ( null !== $problem ) {
			return $problem;
		}

		$json = $request->get_json_params();

		// A JSON request is its JSON object ("{}" is an empty patch); anything else (form encoded) is its body params.
		return is_array( $json ) ? $json : $request->get_body_params();
	}

	/**
	 * The settings body with the lists in the shape the client sent them. WordPress decodes a JSON body to arrays
	 * only (json_decode with the assoc flag), so "{}" arrives as an empty list and {"0":7} as the list [7]: a JSON object
	 * would pass for a list and silently clear or replace the preference. A list field (the two exclusion lists and the list of
	 * external hosts of the redirects) that was sent as a JSON object is handed to the domain schema as that object, which
	 * refuses it like any value that is not a list. A list, null and every other field stay as they are, and a body that is not
	 * JSON is not looked at.
	 *
	 * @param WP_REST_Request         $request REST request.
	 * @param array<array-key, mixed> $body    The body fields as decoded to arrays.
	 * @return array<array-key, mixed>
	 */
	private function with_sent_list_shapes( WP_REST_Request $request, array $body ): array {
		$raw = $request->is_json_content_type() ? $request->get_body() : null;

		return self::list_shapes_as_sent( $body, is_string( $raw ) ? $raw : null );
	}

	/**
	 * The part of with_sent_list_shapes() that needs no request: the decoded body and the raw JSON text it came from (null when
	 * the body is not JSON). Without the assoc flag objects stay objects and lists stay arrays, so the raw text tells them apart.
	 *
	 * @param array<array-key, mixed> $body The body fields as decoded to arrays.
	 * @param string|null             $raw  The raw body, null when it is not JSON.
	 * @return array<array-key, mixed>
	 */
	private static function list_shapes_as_sent( array $body, ?string $raw ): array {
		$lists = array( ...array_keys( Settings::SITEMAP_EXCLUDE_LIMITS ), 'redirects_allowed_hosts', 'acf_mappings' );

		if ( null === $raw || array() === array_intersect( $lists, array_keys( $body ) ) ) {
			return $body;
		}

		$sent = json_decode( $raw );

		if ( ! $sent instanceof \stdClass ) {
			return $body;
		}

		foreach ( $lists as $field ) {
			if ( isset( $sent->{$field} ) && $sent->{$field} instanceof \stdClass ) {
				$body[ $field ] = $sent->{$field};
			}
		}

		// The list of the field mappings holds objects that carry a list of their own, the post types they apply to: a "post_types" that was sent as a JSON object ({"0":"post"})
		// is handed on as that object, which the mapping refuses, and not as the list it would decode to.
		if ( isset( $sent->acf_mappings ) && is_array( $sent->acf_mappings ) && isset( $body['acf_mappings'] ) && is_array( $body['acf_mappings'] ) ) {
			foreach ( $sent->acf_mappings as $index => $item ) {
				if ( $item instanceof \stdClass && isset( $item->post_types ) && $item->post_types instanceof \stdClass && isset( $body['acf_mappings'][ $index ] ) && is_array( $body['acf_mappings'][ $index ] ) ) {
					$body['acf_mappings'][ $index ]['post_types'] = $item->post_types;
				}
			}
		}

		return $body;
	}

	/**
	 * The 400 for a PATCH or POST that declares JSON but does not send exactly one JSON object, null otherwise.
	 * Requests that do not declare JSON (form encoded) are not judged here.
	 *
	 * @param WP_REST_Request $request         REST request.
	 * @param bool            $judge_malformed Whether malformed JSON is an error here (handlers) or left to core (pre-dispatch).
	 */
	private function json_body_problem( WP_REST_Request $request, bool $judge_malformed ): ?WP_Error {
		if ( ! in_array( $request->get_method(), array( 'PATCH', 'POST' ), true ) || ! $request->is_json_content_type() ) {
			return null;
		}

		// Made only when a problem is found, so the sentence is said in the language of the request at that moment and not for every valid body.
		$problem = static fn (): WP_Error => new WP_Error( 'magneroseo_invalid_body', __( 'The request body must be a JSON object.', 'magnero-seo' ), array( 'status' => 400 ) );
		$body    = $request->get_body();

		if ( ! is_string( $body ) || trim( $body ) === '' ) {
			return $problem();
		}

		// Without the assoc flag objects decode to stdClass and lists to arrays, so "{}" and "[]" stay apart.
		$decoded = json_decode( $body );

		if ( json_last_error() !== JSON_ERROR_NONE ) {
			return $judge_malformed ? $problem() : null;
		}

		return $decoded instanceof \stdClass ? null : $problem();
	}

	/**
	 * Builds the 400 error for invalid input.
	 *
	 * @param string  $code   Error code.
	 * @param Issue[] $issues Issues found.
	 */
	private function invalid( string $code, array $issues ): WP_Error {
		return new WP_Error(
			$code,
			__( 'The request contains invalid fields.', 'magnero-seo' ),
			array(
				'status' => 400,
				'issues' => array_map( static fn ( Issue $issue ): array => $issue->to_array(), $issues ),
			)
		);
	}

	/**
	 * Builds the response of a post meta route.
	 *
	 * @param int                        $id       Post ID.
	 * @param array<string, string|bool> $document Stored document.
	 */
	private function post_response( int $id, array $document ): WP_REST_Response {
		$post = get_post( $id );

		return rest_ensure_response(
			array(
				'id'        => $id,
				'type'      => 'post',
				'post_type' => $post ? $post->post_type : null,
				'meta'      => MetaSchema::expand( $document ),
			)
		);
	}

	/**
	 * Builds the response of a term meta route.
	 *
	 * @param string                     $taxonomy Taxonomy slug.
	 * @param int                        $id       Term ID.
	 * @param array<string, string|bool> $document Stored document.
	 */
	private function term_response( string $taxonomy, int $id, array $document ): WP_REST_Response {
		return rest_ensure_response(
			array(
				'id'       => $id,
				'type'     => 'term',
				'taxonomy' => $taxonomy,
				'meta'     => MetaSchema::expand( $document ),
			)
		);
	}

	/**
	 * Argument schema of the id route parameter.
	 *
	 * @return array<string, mixed>
	 */
	private function id_arg(): array {
		return array(
			'type'     => 'integer',
			'minimum'  => 1,
			'required' => true,
		);
	}

	/**
	 * Argument schema of the optional object parameters of the diagnostics. The value reaches the handler as sent
	 * (see keep_as_sent()): a bad value is the handler's 400, and only after the administrator check, so a caller
	 * that may not see the diagnostics is told 401 or 403 and nothing else.
	 *
	 * @return array<string, mixed>
	 */
	private function object_arg(): array {
		return array(
			'type'              => 'integer',
			'required'          => false,
			'validate_callback' => '__return_true',
			'sanitize_callback' => array( $this, 'keep_as_sent' ),
		);
	}

	/**
	 * Argument schema of the taxonomy route parameter.
	 *
	 * @return array<string, mixed>
	 */
	private function taxonomy_arg(): array {
		return array(
			'type'     => 'string',
			'pattern'  => '^[a-z0-9_-]+$',
			'required' => true,
		);
	}

	/**
	 * Sanitise callback that changes nothing: the value is judged later, as sent, by the domain schema.
	 *
	 * @param mixed $value Value as sent.
	 */
	public function keep_as_sent( mixed $value ): mixed {
		return $value;
	}

	/**
	 * Validate callback of the switches of a meta patch ("noindex", "nofollow" and the breadcrumb switch): only a JSON boolean
	 * or null is a switch. The type of the argument alone is not enough: WordPress reads the text "false", the text "true",
	 * 0 and 1 (and "0", "1") as booleans and turns them into one before the handler runs (WP_REST_Request::sanitize_params()
	 * -> rest_parse_request_arg() replaces the decoded JSON value), so a patch with "false" for a switch would be stored as an
	 * explicit false, where the document schema says a switch is true, false or null.
	 *
	 * @param mixed $value The value as sent.
	 */
	public function is_json_flag( mixed $value ): bool {
		return null === $value || is_bool( $value );
	}

	/**
	 * Validate callback of the two numbers of the robots directives (MetaSchema::NUMBER_FIELDS): exactly what the domain takes (Directives::number()), judged on the value as it was sent. A
	 * whole number from -1 to MetaSchema::NUMBER_MAX or exactly its digits is a number, and the empty text and null unset the field; a decimal (also a whole one such as 160.0), an exponent, a
	 * leading zero, a space, a sign other than the one of -1, a switch, a list and a number out of range are refused as the 400 `rest_invalid_param`. The type of the argument alone would not do:
	 * WordPress reads the text "0160", " 160" and "1e2" and the decimal 160.0 as an integer and turns them into 160 before the handler runs (WP_REST_Request::sanitize_params() ->
	 * rest_parse_request_arg()), which the domain would then take for a well formed number. With this callback and keep_as_sent() the value reaches the handler as it was sent.
	 *
	 * @param mixed $value The value as sent.
	 */
	public function is_robots_number( mixed $value ): bool {
		return null === $value || '' === $value || null !== Directives::number( $value );
	}

	/**
	 * Argument schema WordPress enforces over HTTP before the handler runs. Unknown fields are not
	 * listed here on purpose: the domain schema rejects them with a field level message. A switch reaches the
	 * handler exactly as sent (see is_json_flag()) and anything but a JSON boolean or null is the 400 `rest_invalid_param`;
	 * a robots number reaches it exactly as sent too (see is_robots_number(): a whole number or exactly its digits, the same rule as the
	 * tools and the registered meta); a text or a list for the other fields is judged by WordPress, which converts none of them.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function meta_args(): array {
		$args = array();

		foreach ( MetaSchema::FIELDS as $field ) {
			if ( in_array( $field, MetaSchema::BOOL_FIELDS, true ) ) {
				$args[ $field ] = array(
					'type'              => array( 'boolean', 'null' ),
					'required'          => false,
					'validate_callback' => array( $this, 'is_json_flag' ),
					'sanitize_callback' => array( $this, 'keep_as_sent' ),
				);
			} elseif ( in_array( $field, MetaSchema::NUMBER_FIELDS, true ) ) {
				$args[ $field ] = ObjectSpec::robots_number( ObjectSpec::ROBOTS_NUMBER_WORDS ) + array(
					'required'          => false,
					'validate_callback' => array( $this, 'is_robots_number' ),
					'sanitize_callback' => array( $this, 'keep_as_sent' ),
				);
			} else {
				$args[ $field ] = array(
					'type'      => array( 'string', 'null' ),
					'maxLength' => MetaSchema::TEXT_LIMITS[ $field ] ?? Url::MAX_LENGTH,
					'required'  => false,
				);
			}
		}

		return $args;
	}

	/**
	 * Argument schema of the settings routes. The per type and per taxonomy entries are an object without a property
	 * schema: WordPress hands the values inside them on as decoded (rest_sanitize_value_from_schema() only walks declared
	 * properties), so the "sitemap" choice of an entry reaches the domain schema as sent and a text, a number or a list for
	 * it is refused there; no argument of its own is needed for it.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function settings_args(): array {
		$text    = static fn ( int $max ): array => array(
			'type'      => array( 'string', 'null' ),
			'maxLength' => $max,
			'required'  => false,
		);
		$bool    = array(
			'type'     => array( 'boolean', 'null' ),
			'required' => false,
		);
		$entries = array(
			'type'     => array( 'object', 'null' ),
			'required' => false,
		);
		// The module switches (the redirect one too) and the sitemap switches reach the handler exactly as sent, for the reason given at
		// delete_data_on_uninstall below: without explicit callbacks WordPress would turn 1, "1" or "true" into true
		// before the domain schema sees it.
		$switch = array(
			'type'              => array( 'boolean', 'null' ),
			'required'          => false,
			'validate_callback' => '__return_true',
			'sanitize_callback' => array( $this, 'keep_as_sent' ),
		);
		// The whole number and ID list preferences of the sitemap reach the handler exactly as sent too. WordPress would
		// otherwise read "20" or 20.0 as 20, true as 1 and a bare value as a one item list before the domain schema sees
		// it; the schema accepts only a real JSON integer (and a JSON list of positive integers) and refuses the rest.
		$count = array(
			'type'              => array( 'integer', 'null' ),
			'required'          => false,
			'validate_callback' => '__return_true',
			'sanitize_callback' => array( $this, 'keep_as_sent' ),
		);
		$ids   = array(
			'type'              => array( 'array', 'null' ),
			'required'          => false,
			'validate_callback' => '__return_true',
			'sanitize_callback' => array( $this, 'keep_as_sent' ),
		);
		// The three site identity settings are declared so that a client can discover their names and types from the route.
		// They reach the handler exactly as sent too (same callbacks as above): "type" and "enum" here only describe the
		// field, WordPress does not enforce them, and the domain schema stays the one judge of the value. The name is not
		// given a maxLength on purpose: its limit is a byte limit applied after the markup is stripped, not a character count.
		$site_type = array(
			'type'              => array( 'string', 'null' ),
			'enum'              => array( ...Settings::SCHEMA_SITE_TYPES, null ),
			'required'          => false,
			'validate_callback' => '__return_true',
			'sanitize_callback' => array( $this, 'keep_as_sent' ),
		);
		$site_name = array(
			'type'              => array( 'string', 'null' ),
			'required'          => false,
			'validate_callback' => '__return_true',
			'sanitize_callback' => array( $this, 'keep_as_sent' ),
		);
		// The list of external hosts of the redirects is described as a list of at most 100 texts, but, like the ID lists above, it
		// reaches the handler exactly as sent: WordPress would otherwise turn a bare text into a one item list (and split it at
		// commas) before the domain schema sees it. The schema refuses what is not a list of host names, as a whole.
		$hosts = array(
			'type'              => array( 'array', 'null' ),
			'items'             => array( 'type' => 'string' ),
			'maxItems'          => Settings::REDIRECT_HOSTS_MAX,
			'required'          => false,
			'validate_callback' => '__return_true',
			'sanitize_callback' => array( $this, 'keep_as_sent' ),
		);

		// The list of the ACF field mappings is described as a list of at most 32 objects, but it reaches the handler exactly as sent as well: its shape (a list of objects that name an
		// alias, a field key, a type and a list of post types) is judged by the domain, and the raw JSON is looked at again for a list or an object that was sent in the wrong shape.
		$mappings = array(
			'type'              => array( 'array', 'null' ),
			'items'             => array( 'type' => 'object' ),
			'maxItems'          => Limits::MAX_MAPPINGS,
			'required'          => false,
			'validate_callback' => '__return_true',
			'sanitize_callback' => array( $this, 'keep_as_sent' ),
		);

		return array(
			'separator'                 => array(
				'type'     => array( 'string', 'null' ),
				'enum'     => array( ...Settings::SEPARATORS, null ),
				'required' => false,
			),
			'title_template'            => $text( 300 ),
			'description_template'      => $text( 500 ),
			'home_title_template'       => $text( 300 ),
			'home_description_template' => $text( 500 ),
			'description_from_content'  => $bool,
			'noindex_author_archives'   => $bool,
			'noindex_date_archives'     => $bool,
			'noindex_search'            => $bool,
			'default_social_image'      => $text( Url::MAX_LENGTH ),
			'twitter_card'              => array(
				'type'     => array( 'string', 'null' ),
				'enum'     => array( ...Settings::TWITTER_CARDS, null ),
				'required' => false,
			),
			// The one switch that decides whether data is deleted must reach the handler exactly as sent. For an
			// argument that has a type and no sanitize_callback, WordPress validates it loosely and then converts it
			// (WP_REST_Request::sanitize_params() -> rest_parse_request_arg(): 1, "1" and "true" become true) before the
			// handler runs, which would turn a number or a text into "delete everything". With explicit callbacks the
			// raw value is kept, and the domain schema accepts only a JSON boolean (or null, which resets to keep):
			// anything else is the same 400 as through a direct call of the handler.
			'delete_data_on_uninstall'  => array(
				'type'              => array( 'boolean', 'null' ),
				'required'          => false,
				'validate_callback' => '__return_true',
				'sanitize_callback' => array( $this, 'keep_as_sent' ),
			),
			'metadata_enabled'          => $switch,
			'social_enabled'            => $switch,
			'schema_enabled'            => $switch,
			'schema_site_type'          => $site_type,
			'schema_site_name'          => $site_name,
			'schema_site_logo_id'       => $count,
			'sitemap_enabled'           => $switch,
			'sitemap_authors'           => $switch,
			'sitemap_images'            => $switch,
			'sitemap_robots_line'       => $switch,
			'sitemap_urls_per_file'     => $count,
			'sitemap_images_per_url'    => $count,
			'sitemap_exclude_posts'     => $ids,
			'sitemap_exclude_terms'     => $ids,
			'redirects_enabled'         => $switch,
			'redirects_allowed_hosts'   => $hosts,
			'acf_enabled'               => $switch,
			'acf_mappings'              => $mappings,
			'post_types'                => $entries,
			'taxonomies'                => $entries,
		);
	}
}
