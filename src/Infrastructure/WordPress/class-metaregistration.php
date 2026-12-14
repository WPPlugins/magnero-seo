<?php
/**
 * Registration of the per object meta with WordPress.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress;

use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\CustomFields\Variables;
use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\MCP\ObjectSpec;
use MagneroSEO\Domain\MetaSchema;
use MagneroSEO\Domain\TemplateEngine;
use MagneroSEO\Domain\Url;
use MagneroSEO\Infrastructure\WordPress\Localization\MetaIssueMessages;
use ReflectionException;
use ReflectionMethod;
use WeakMap;
use WP_Error;
use WP_Post_Type;
use WP_REST_Attachments_Controller;
use WP_REST_Posts_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Terms_Controller;
use WP_Taxonomy;

/**
 * Registers "_magneroseo_meta" with WordPress so the core REST API (block editor) and the meta API treat it
 * correctly:
 *
 *  - typed schema, visible in the "edit" context only;
 *  - an auth callback that demands edit access to the object, and no read access in core REST responses
 *    for anyone who cannot edit the object (core does not call the auth callback for reads);
 *  - every write is a partial patch: fields missing from the new value keep their stored value, null (or
 *    empty text) unsets, delete_*_meta removes the whole document. This holds for core REST
 *    (PATCH /wp/v2/posts/{id} with meta._magneroseo_meta), update_post_meta() and WP-CLI alike;
 *  - core REST writes are validated strictly and answer 400 before anything is written: the raw guard below
 *    refuses unknown fields, wrong types (a switch is true, false or null and nothing else), over-long text,
 *    unknown template tokens, unsafe URLs, bad choices, moments and robots numbers for posts and terms alike,
 *    and for posts a pre-insert check adds the field level reasons (core's term controller ignores errors
 *    from rest_pre_insert_*); the registered schema stays as the second look. Every other writer gets a
 *    lenient sanitiser that drops invalid input instead of storing it;
 *  - the own document is judged on the value AS IT WAS SENT, field by field with the rules of the domain (MetaSchema::validate()), before core REST can convert it (see guard_endpoints()):
 *    core reads the text "false", "true", "0" and "1" and the numbers 0 and 1 as a boolean, and "0160", " 160", "1e2" and the whole decimal 160.0 as an integer, when it validates and sanitizes a
 *    meta value, and does so inside the create and update callbacks, after the permission check and, for a post or a term, after the object itself was already written (the terms controller
 *    cannot refuse a write in rest_pre_insert_*, so for a term the schema is the only other judge, and it judges after the write). The order in the local core (WP 7.1.3) is:
 *    dispatch() -> match_request_to_handler() (get_routes(), filter rest_endpoints) -> has_valid_params() (the validate_callback of every argument, raw) -> sanitize_params() (the "meta"
 *    argument has a null sanitize_callback) -> rest_request_before_callbacks -> the permission callback -> rest_dispatch_request -> create_item() / update_item() (the object is written, then
 *    WP_REST_Meta_Fields::update_value() validates, converts and stores). This class wraps the validate callback of the "meta" argument of the create and update handlers of the supported
 *    post types and taxonomies, so the verdict is made at the first step that holds the raw value, and refuses the request at rest_dispatch_request, after the permission callback and before
 *    any write;
 *  - a stored row of a newer or unknown version (or one that is not a document) is never written, replaced
 *    or deleted through any of these paths: the meta API filters answer "not written", and core REST
 *    answers 409 `magneroseo_unsupported_document` before anything changes. The stored value stays as it is. The
 *    same holds for adding: add_*_meta() beside an existing row is refused (one document per object).
 */
final class MetaRegistration {

	/**
	 * The mark that a "meta" argument of a route already has the raw guard (a key of the argument, which core ignores and never shows); its value is the kind of object the route writes, post or term.
	 * It has no storage prefix on purpose: it is not a stored name.
	 */
	private const RAW_GUARD = 'magnero-seo-raw-robots';

	/**
	 * The classes of core that declare the create_item() and the update_item() of the routes of a post type: the posts controller and the attachments controller of the media routes (WP 7.1.3: it
	 * extends the posts controller, declares both methods itself, writes the meta of a new attachment in its own create_item() and calls the parent's update_item()). The attachment is a post type
	 * that carries Magnero SEO data by default. A method that any other class declares is the code of a plugin or a theme.
	 */
	private const CORE_POST_WRITERS = array( WP_REST_Posts_Controller::class, WP_REST_Attachments_Controller::class );

	/**
	 * The class of core that declares the create_item() and the update_item() of the routes of a taxonomy: the terms controller.
	 */
	private const CORE_TERM_WRITERS = array( WP_REST_Terms_Controller::class );

	/**
	 * What the raw guard saw: for each request that went through its validate callback, whether the value of the row was a document (an object, or null for a reset) and the refusals of the domain for the
	 * fields of it (empty for none). A WeakMap holds nothing for a request that is gone, so nothing of one request survives into another in a process that serves many; it is only ever filled by the
	 * wrapped validate callback of a route that this class chose, and what it holds is overwritten by the next validation of the same request and dropped when that validation refuses. Beside each issue it
	 * holds, at the same position, the compact descriptor of MetaIssueMessages for it (null for an issue that is not a genuine issue of the schema for that very document): made in the same step from the same
	 * document and the same variable names, with no gettext, and holding no value of the document, so the sentence can be said at the refusal in the language of that moment without reading the request again.
	 *
	 * @var WeakMap<WP_REST_Request, array{document: bool, issues: Issue[], descriptors: list<array{kind: string, v: int, rule: string, path: string, tokens: list<string>, canonical: string}|null>}>|null
	 */
	private ?WeakMap $raw_verdicts = null;

	/**
	 * Creates the registrar.
	 *
	 * @param ObjectSupport           $support   Post type and taxonomy support list.
	 * @param Access                  $access    Capability checks.
	 * @param MetaRepository          $post_meta Post meta repository.
	 * @param MetaRepository          $term_meta Term meta repository.
	 * @param SettingsRepository|null $settings  The site settings, which say which template variables of the ACF mappings an object of a post type may use in its own templates (none without them: then only the seven names are known, as before).
	 */
	public function __construct(
		private readonly ObjectSupport $support,
		private readonly Access $access,
		private readonly MetaRepository $post_meta,
		private readonly MetaRepository $term_meta,
		private readonly ?SettingsRepository $settings = null,
	) {
	}

	/**
	 * The variable names of the registered ACF mappings that the templates of an object of a kind and a type may use: the mappings whose scope holds the post type for a post, none for a term and for
	 * anything unknown. Every write path of the own document (the meta API, core REST, the raw guard) asks this one function, so they all judge a template with the same allowed list.
	 *
	 * @param string $kind    Object type: post or term.
	 * @param string $subtype The post type (the taxonomy for a term, which takes none).
	 * @return list<string>
	 */
	private function tokens_for( string $kind, string $subtype ): array {
		return 'post' === $kind && null !== $this->settings && '' !== $subtype ? $this->settings->get()->acf_tokens( $subtype ) : array();
	}

	/**
	 * The same list for a stored object: the post type of the post is read from the post itself; a term, an object that does not exist and an unknown repository take none.
	 *
	 * @param MetaRepository $repository Repository of the object type.
	 * @param int            $id         Post or term ID.
	 * @return list<string>
	 */
	private function tokens_for_object( MetaRepository $repository, int $id ): array {
		if ( $id < 1 || $repository === $this->term_meta ) {
			return array();
		}

		$type = get_post_type( $id );

		return is_string( $type ) ? $this->tokens_for( 'post', $type ) : array();
	}

	/**
	 * Hooks the meta API filters and the late meta registration.
	 */
	public function register(): void {
		add_filter( 'update_post_metadata', array( $this, 'merge_post_write' ), 10, 4 );
		add_filter( 'update_term_metadata', array( $this, 'merge_term_write' ), 10, 4 );
		add_filter( 'add_post_metadata', array( $this, 'guard_post_add' ), 10, 5 );
		add_filter( 'add_term_metadata', array( $this, 'guard_term_add' ), 10, 5 );
		add_filter( 'delete_post_metadata', array( $this, 'guard_post_delete' ), 10, 5 );
		add_filter( 'delete_term_metadata', array( $this, 'guard_term_delete' ), 10, 5 );
		add_filter( 'rest_request_before_callbacks', array( $this, 'guard_term_rest_write' ), 10, 3 );

		// The raw own document of the native REST routes (the switches and the robots numbers above all, which core would convert): the wrap runs last on the route table so that it wraps whatever
		// validate callback is there then, and the refusal runs first on the dispatch, which core reaches only after the permission callback said yes. Both are filters of the objects of this class:
		// hooking them again does not add a second one.
		add_filter( 'rest_endpoints', array( $this, 'guard_endpoints' ), PHP_INT_MAX );
		add_filter( 'rest_dispatch_request', array( $this, 'refuse_raw_document' ), 0, 4 );

		// The right to the advanced robots directives of the same routes, asked at the same step: after the permission callback and before the callback of the route writes the object (refuse_directives()).
		add_filter( 'rest_dispatch_request', array( $this, 'refuse_directives' ), 0, 4 );

		// Late enough for themes and plugins to have registered their post types and taxonomies.
		Hooks::on_action( 'init', array( $this, 'register_meta' ), 100 );
	}

	/**
	 * Registers the meta and the REST filters for every supported post type and taxonomy.
	 */
	public function register_meta(): void {
		$schema = self::rest_schema();

		foreach ( $this->support->post_types() as $post_type ) {
			register_post_meta( $post_type, MetaRepository::KEY, $this->args( $schema, 'authorize_post' ) );

			add_filter( 'rest_pre_insert_' . $post_type, array( $this, 'validate_rest_write' ), 10, 2 );
			add_filter( 'rest_prepare_' . $post_type, array( $this, 'hide_post_meta' ), 10, 2 );
		}

		foreach ( $this->support->taxonomies() as $taxonomy ) {
			register_term_meta( $taxonomy, MetaRepository::KEY, $this->args( $schema, 'authorize_term' ) );

			add_filter( 'rest_prepare_' . $taxonomy, array( $this, 'hide_term_meta' ), 10, 2 );
		}
	}

	/**
	 * Sanitiser run by the meta API on every write of the row. The result is a patch (null = unset,
	 * invalid input left out), which merge_write() then applies to the stored document. Idempotent.
	 *
	 * @param mixed $value          Value written to the meta row, any type.
	 * @param mixed $meta_key       Meta key (the meta API passes it; not looked at).
	 * @param mixed $object_type    Object type: post or term (the meta API passes it).
	 * @param mixed $object_subtype Post type or taxonomy the meta is registered for (the meta API passes it for a registered type).
	 * @return array<string, string|bool|int|null>
	 */
	public function sanitize( mixed $value, mixed $meta_key = null, mixed $object_type = null, mixed $object_subtype = null ): array {
		unset( $meta_key );

		$names = is_string( $object_type ) && is_string( $object_subtype ) ? $this->tokens_for( $object_type, $object_subtype ) : array();

		return array( 'v' => MetaSchema::VERSION ) + ( is_array( $value ) ? MetaSchema::sanitize_patch( $value, $names ) : array() );
	}

	/**
	 * Meta API pre-write filter for post meta: merges the write into the stored document.
	 *
	 * @param mixed $check      Short circuit value from earlier filters; null to proceed.
	 * @param mixed $object_id  Post ID.
	 * @param mixed $meta_key   Meta key being written.
	 * @param mixed $meta_value Value being written.
	 */
	public function merge_post_write( mixed $check, mixed $object_id, mixed $meta_key, mixed $meta_value ): mixed {
		return $this->merge_write( $this->post_meta, $check, $object_id, $meta_key, $meta_value );
	}

	/**
	 * Meta API pre-write filter for term meta: merges the write into the stored document.
	 *
	 * @param mixed $check      Short circuit value from earlier filters; null to proceed.
	 * @param mixed $object_id  Term ID.
	 * @param mixed $meta_key   Meta key being written.
	 * @param mixed $meta_value Value being written.
	 */
	public function merge_term_write( mixed $check, mixed $object_id, mixed $meta_key, mixed $meta_value ): mixed {
		return $this->merge_write( $this->term_meta, $check, $object_id, $meta_key, $meta_value );
	}

	/**
	 * Pre-write filter of update_metadata(): turns any write of the row into a patch of the stored
	 * document and short-circuits with whether the stored document now matches.
	 *
	 * @param MetaRepository $repository Repository of the object type.
	 * @param mixed          $check      Short circuit value from earlier filters; null to proceed.
	 * @param mixed          $object_id  Post or term ID.
	 * @param mixed          $meta_key   Meta key being written.
	 * @param mixed          $meta_value Value being written.
	 */
	private function merge_write( MetaRepository $repository, mixed $check, mixed $object_id, mixed $meta_key, mixed $meta_value ): mixed {
		if ( null !== $check || MetaRepository::KEY !== $meta_key || MetaRepository::is_writing() ) {
			return $check;
		}

		// A newer, unknown or damaged stored row is never written, whatever the value looks like.
		if ( $repository->blocker( (int) $object_id ) !== null ) {
			return false;
		}

		// Not a document: nothing is written. For a registered type the sanitiser has made it one already; for any
		// other type core would otherwise store the text over the document.
		if ( ! is_array( $meta_value ) ) {
			return false;
		}

		// The value was sanitised already when the post type is registered; sanitising again is idempotent and
		// keeps writes to other types (where the registered sanitiser does not run) from unsetting fields.
		return $this->write_patch( $repository, (int) $object_id, MetaSchema::sanitize_patch( $meta_value, $this->tokens_for_object( $repository, (int) $object_id ) ) );
	}

	/**
	 * Writes a patch of the document: onto the document as the database holds it when the write happens, by a conditional write (MetaRepository::patch()), and, when a person is behind the write,
	 * with the right to the advanced robots directives asked on that very document (MetaRepository::patch_permitted()): a change of a directive without the content permission is refused and nothing
	 * is written, the base fields of the same write included. A write that no person is behind (WP-CLI, cron, the plugin's own code: nobody is signed in) is not a request of a person and is not judged
	 * by a permission it cannot hold; the routes of people (core REST, the screens) always have somebody signed in.
	 *
	 * @param MetaRepository                  $repository Repository of the object type.
	 * @param int                             $id         Post or term ID.
	 * @param array<string, string|bool|null> $patch      The sanitised patch.
	 * @return bool Whether the document now holds the patch.
	 */
	private function write_patch( MetaRepository $repository, int $id, array $patch ): bool {
		if ( get_current_user_id() < 1 ) {
			return null !== $repository->patch( $id, $patch );
		}

		$kind   = $this->kind_of( $repository );
		$result = $repository->patch_permitted( $id, $patch, fn (): bool => $this->may_change_directives( $kind, $id ) );

		return MetaRepository::WRITE_WRITTEN === $result['status'] || MetaRepository::WRITE_UNCHANGED === $result['status'];
	}

	/**
	 * Whether the person who is signed in may change the advanced robots directives of an object: the right on the object first and the content permission second. For an object that does not exist
	 * yet (the creation of a post or a term through a core route has no ID) it is the content permission alone: the right to create it was core's to ask.
	 *
	 * @param string $kind Object type: post or term.
	 * @param int    $id   Post or term ID, 0 for an object that does not exist yet.
	 */
	private function may_change_directives( string $kind, int $id ): bool {
		if ( $id < 1 ) {
			return true === $this->access->permission( Permission::CONTENT );
		}

		return 'term' === $kind
			? $this->access->user_can_edit_term_with( get_current_user_id(), $id, Permission::CONTENT )
			: $this->access->user_can_edit_post_with( get_current_user_id(), $id, Permission::CONTENT );
	}

	/**
	 * Which kind of object a repository holds the documents of.
	 *
	 * @param MetaRepository $repository Repository of the object type.
	 */
	private function kind_of( MetaRepository $repository ): string {
		return $repository === $this->term_meta ? 'term' : 'post';
	}

	/**
	 * Meta API pre-add filter for post meta: keeps one document per post.
	 *
	 * @param mixed $check      Short circuit value from earlier filters; null to proceed.
	 * @param mixed $object_id  Post ID.
	 * @param mixed $meta_key   Meta key being added.
	 * @param mixed $meta_value Value being added.
	 * @param mixed $unique     Whether the add must be unique per object.
	 */
	public function guard_post_add( mixed $check, mixed $object_id, mixed $meta_key, mixed $meta_value, mixed $unique ): mixed {
		return $this->guard_add( $this->post_meta, $check, $object_id, $meta_key, $meta_value, $unique );
	}

	/**
	 * Meta API pre-add filter for term meta: keeps one document per term.
	 *
	 * @param mixed $check      Short circuit value from earlier filters; null to proceed.
	 * @param mixed $object_id  Term ID.
	 * @param mixed $meta_key   Meta key being added.
	 * @param mixed $meta_value Value being added.
	 * @param mixed $unique     Whether the add must be unique per object.
	 */
	public function guard_term_add( mixed $check, mixed $object_id, mixed $meta_key, mixed $meta_value, mixed $unique ): mixed {
		return $this->guard_add( $this->term_meta, $check, $object_id, $meta_key, $meta_value, $unique );
	}

	/**
	 * An object has one document. add_post_meta()/add_term_meta() on an object that already has a row of exactly
	 * this key (a newer, unknown or damaged one above all, but a current one just the same) would put a second
	 * row beside it, which no merge can safely pick from, and would make a readable document unreadable. It is
	 * refused; the stored rows stay exactly as they are. Objects without such a row, and the repository's own
	 * writes, pass. Look-alike keys of the same object (`_MAGNERO_SEO_META`, `_magneroseo_meta `) do not count as a row.
	 *
	 * A plain add is an INSERT, which core does not check against existing rows, so it passes as it is. A unique
	 * add is checked by core with the collation-insensitive "meta_key = %s", where a look-alike row would make
	 * it refuse although the product's own row does not exist; that one is done exactly here instead.
	 *
	 * @param MetaRepository $repository Repository of the object type.
	 * @param mixed          $check      Short circuit value from earlier filters; null to proceed.
	 * @param mixed          $object_id  Post or term ID.
	 * @param mixed          $meta_key   Meta key being added.
	 * @param mixed          $meta_value Value being added.
	 * @param mixed          $unique     Whether the add must be unique per object.
	 */
	private function guard_add( MetaRepository $repository, mixed $check, mixed $object_id, mixed $meta_key, mixed $meta_value, mixed $unique ): mixed {
		if ( null !== $check || MetaRepository::KEY !== $meta_key || MetaRepository::is_writing() || (int) $object_id < 1 ) {
			return $check;
		}

		if ( $repository->has_row( (int) $object_id ) ) {
			return false;
		}

		if ( ! $unique ) {
			return $check;
		}

		if ( ! is_array( $meta_value ) || ! $this->write_patch( $repository, (int) $object_id, MetaSchema::sanitize_patch( $meta_value, $this->tokens_for_object( $repository, (int) $object_id ) ) ) ) {
			return false;
		}

		$meta_id = $repository->owned_meta_id( (int) $object_id );

		return $meta_id > 0 ? $meta_id : false;
	}

	/**
	 * Meta API pre-delete filter for post meta: deletes the exact row or refuses.
	 *
	 * @param mixed $delete     Short circuit value from earlier filters; null to proceed.
	 * @param mixed $object_id  Post ID.
	 * @param mixed $meta_key   Meta key being deleted.
	 * @param mixed $meta_value Value filter of the delete, empty for none.
	 * @param mixed $delete_all Whether every row of the key is to be deleted.
	 */
	public function guard_post_delete( mixed $delete, mixed $object_id, mixed $meta_key, mixed $meta_value, mixed $delete_all ): mixed {
		return $this->guard_delete( $this->post_meta, $delete, $object_id, $meta_key, $meta_value, $delete_all );
	}

	/**
	 * Meta API pre-delete filter for term meta: deletes the exact row or refuses.
	 *
	 * @param mixed $delete     Short circuit value from earlier filters; null to proceed.
	 * @param mixed $object_id  Term ID.
	 * @param mixed $meta_key   Meta key being deleted.
	 * @param mixed $meta_value Value filter of the delete, empty for none.
	 * @param mixed $delete_all Whether every row of the key is to be deleted.
	 */
	public function guard_term_delete( mixed $delete, mixed $object_id, mixed $meta_key, mixed $meta_value, mixed $delete_all ): mixed {
		return $this->guard_delete( $this->term_meta, $delete, $object_id, $meta_key, $meta_value, $delete_all );
	}

	/**
	 * Deleting the row of one object (core REST "meta._magneroseo_meta: null", delete_post_meta()) is a write too:
	 * refused for a blocked row, done by meta_id for a readable one. Removing every row of the key at once
	 * ($delete_all) is not a write to one document and is left to core.
	 *
	 * @param MetaRepository $repository Repository of the object type.
	 * @param mixed          $delete     Short circuit value from earlier filters; null to proceed.
	 * @param mixed          $object_id  Post or term ID.
	 * @param mixed          $meta_key   Meta key being deleted.
	 * @param mixed          $meta_value Value filter of the delete, empty for none.
	 * @param mixed          $delete_all Whether every row of the key is to be deleted.
	 */
	private function guard_delete( MetaRepository $repository, mixed $delete, mixed $object_id, mixed $meta_key, mixed $meta_value, mixed $delete_all ): mixed {
		if ( null !== $delete || MetaRepository::KEY !== $meta_key || MetaRepository::is_writing() || (bool) $delete_all || (int) $object_id < 1 ) {
			return $delete;
		}

		if ( $repository->blocker( (int) $object_id ) !== null ) {
			return false;
		}

		// Core would delete "this key of this object" with a collation-insensitive match and take a look-alike
		// row of the same object with it. The product's own row is deleted by its meta_id instead; the answer is
		// core's own: true when something was deleted, false when there was nothing to delete.
		// Removing the document removes every advanced robots directive it holds, so for a request of a person (somebody is signed in) the row is deleted only when the right to those directives is held,
		// on the bytes of the row that are deleted (see MetaRepository::delete_owned()); a delete that no person is behind is what it always was.
		if ( get_current_user_id() < 1 ) {
			return $repository->delete_owned( (int) $object_id, $meta_value );
		}

		$kind = $this->kind_of( $repository );

		return $repository->delete_owned( (int) $object_id, $meta_value, fn (): bool => $this->may_change_directives( $kind, (int) $object_id ) );
	}

	/**
	 * Core's term endpoints ignore errors from rest_pre_insert_*, and would answer a refused meta write with a
	 * generic 500. So a write that carries our row to a term whose stored document is blocked is answered here,
	 * before the handler runs, with the defined 409. Only someone who may edit that term learns anything.
	 * Only the handlers that the raw guard marked are answered for: the create and update handlers of the core
	 * terms controller (guard_endpoints()). The handler of a controller of a plugin or a theme at the route of a
	 * taxonomy answers for itself, whatever it does with the row, as it does for every other rule of this class.
	 *
	 * The fields of the document (the switches and the numbers of the robots directives above all) are NOT judged here: this filter runs after sanitize_params(), so it cannot prove what the request
	 * carried before core's handling of the arguments, and it does nothing for the creation of a term (the route names no term yet). They are judged by the raw guard (guard_endpoints() and
	 * refuse_raw_document()), for the creation and the update of terms and posts alike.
	 *
	 * @param mixed $response Response or error from earlier callbacks.
	 * @param mixed $handler  Matched route handler.
	 * @param mixed $request  REST request.
	 */
	public function guard_term_rest_write( mixed $response, mixed $handler, mixed $request ): mixed {
		if ( $response instanceof WP_Error || ! $request instanceof WP_REST_Request || ! in_array( $request->get_method(), array( 'POST', 'PUT', 'PATCH' ), true ) ) {
			return $response;
		}

		$kind = is_array( $handler ) ? ( $handler['args']['meta'][ self::RAW_GUARD ] ?? null ) : null;
		$meta = $request->get_param( 'meta' );

		if ( 'term' !== $kind || ! is_array( $meta ) || ! array_key_exists( MetaRepository::KEY, $meta ) ) {
			return $response;
		}

		$term_id = $this->term_id_from_route( (string) $request->get_route() );

		if ( null === $term_id || ! $this->access->user_can_edit_term( get_current_user_id(), $term_id ) ) {
			return $response;
		}

		$blocked = $this->term_meta->blocker( $term_id );

		return null === $blocked ? $response : Blocked::error( 'meta', $blocked );
	}

	/**
	 * Wraps the validate callback of the "meta" argument of the create and update handlers of the supported post types and taxonomies, on the route table (the filter rest_endpoints, which core
	 * applies in WP_REST_Server::get_routes() every time the routes are asked for, starting from the registered table, so a wrapper is never put on top of a wrapper by this class).
	 *
	 * Which handlers: exactly the routes core itself registers for a supported post type or taxonomy, found by the namespace and the base that the type declares (rest_namespace, rest_base,
	 * the defaults of the core controllers), and of those only the handlers whose callback is the create_item() or update_item() that a controller of core declares (the posts controller and the
	 * attachments controller of the media routes for a post type, the terms controller for a taxonomy), on an object of the core controller of the kind or of a class that only inherits the method,
	 * and that have a "meta" argument. A route of another namespace or base, a handler of another controller (a custom one, the autosaves, the revisions), a handler of a subclass that declares
	 * the method itself and is not a class of core, and a type that is not shown in REST are not touched, and no route is guessed from a path.
	 *
	 * What is wrapped: the validate callback that is there (core's check that "meta" is an array, or whatever a plugin put in its place) is called first with the same arguments and, when it
	 * refuses, its answer is returned unchanged (and no verdict of an earlier validation of the request is kept); otherwise the wrapper only RECORDS what the domain makes of the own document in the
	 * value it was given (note_raw_document()) and returns the answer of the callback it wraps: it never refuses itself, because it runs before the permission callback and a person who may not
	 * write must get the answer of the permission and nothing about the value. The schema, its type list and its other callbacks are not changed.
	 *
	 * @param mixed $endpoints The route table: the path pattern of each route mapped to its handlers.
	 */
	public function guard_endpoints( mixed $endpoints ): mixed {
		if ( ! is_array( $endpoints ) ) {
			return $endpoints;
		}

		foreach ( $this->support->post_types() as $post_type ) {
			$endpoints = $this->guard_object_routes( $endpoints, get_post_type_object( $post_type ), WP_REST_Posts_Controller::class );
		}

		foreach ( $this->support->taxonomies() as $taxonomy ) {
			$endpoints = $this->guard_object_routes( $endpoints, get_taxonomy( $taxonomy ), WP_REST_Terms_Controller::class );
		}

		return $endpoints;
	}

	/**
	 * Wraps the two routes of one post type or taxonomy: its collection ("create") and its single item ("update"), under the keys core gives them (register_rest_route() trims the namespace and
	 * the route of their slashes and joins them).
	 *
	 * @param array<array-key, mixed>             $endpoints  The route table.
	 * @param WP_Post_Type|WP_Taxonomy|false|null $rest_type  The post type or taxonomy, as WordPress has it.
	 * @param class-string                        $controller The core controller whose handlers are wrapped.
	 * @return array<array-key, mixed>
	 */
	private function guard_object_routes( array $endpoints, mixed $rest_type, string $controller ): array {
		if ( ! ( $rest_type instanceof WP_Post_Type || $rest_type instanceof WP_Taxonomy ) || ! $rest_type->show_in_rest ) {
			return $endpoints;
		}

		$namespace = trim( ! empty( $rest_type->rest_namespace ) ? (string) $rest_type->rest_namespace : 'wp/v2', '/' );
		$base      = ! empty( $rest_type->rest_base ) ? (string) $rest_type->rest_base : (string) $rest_type->name;

		foreach ( array( '/' . $base, '/' . $base . '/(?P<id>[\d]+)' ) as $route ) {
			$key = '/' . $namespace . '/' . trim( $route, '/' );

			if ( isset( $endpoints[ $key ] ) && is_array( $endpoints[ $key ] ) ) {
				$endpoints[ $key ] = $this->guard_handlers( $endpoints[ $key ], $controller, (string) $rest_type->name );
			}
		}

		return $endpoints;
	}

	/**
	 * Puts the raw guard on the "meta" argument of each create or update handler of a core controller in the handlers of one route; every other entry (a route option, a handler of another
	 * kind, a handler without a "meta" argument, a "meta" argument that already has the guard, a handler whose create or update method a class of a plugin or a theme declares) comes back as it was.
	 *
	 * @param array<array-key, mixed> $handlers   The handlers of one route and its options.
	 * @param class-string            $controller The core controller whose handlers are wrapped.
	 * @param string                  $subtype    The post type or taxonomy whose routes these are (it says which template variables of the ACF mappings the templates of the written object may use).
	 * @return array<array-key, mixed>
	 */
	private function guard_handlers( array $handlers, string $controller, string $subtype = '' ): array {
		$kind = WP_REST_Terms_Controller::class === $controller ? 'term' : 'post';

		foreach ( $handlers as $index => $handler ) {
			if ( ! is_int( $index ) || ! is_array( $handler ) || ! isset( $handler['args']['meta'] ) || ! is_array( $handler['args']['meta'] ) || ! empty( $handler['args']['meta'][ self::RAW_GUARD ] ) ) {
				continue;
			}

			$callback = $handler['callback'] ?? null;
			$target   = is_array( $callback ) ? ( $callback[0] ?? null ) : null;
			$method   = is_array( $callback ) ? ( $callback[1] ?? null ) : null;

			if ( ! $target instanceof $controller || ! in_array( $method, array( 'create_item', 'update_item' ), true ) || ! self::declared_by_core( $target, (string) $method, $kind ) ) {
				continue;
			}

			$handlers[ $index ]['args']['meta'] = $this->with_raw_guard( $handler['args']['meta'], $kind, $subtype );
		}

		return $handlers;
	}

	/**
	 * Whether the method that a handler names is declared by a controller of core for the kind of object of the route (CORE_POST_WRITERS, CORE_TERM_WRITERS). A class that extends a core controller and
	 * only inherits its create_item() or update_item() runs exactly the core code, so its handler is a core handler; a class that declares the method itself and is not one of core (a controller of a
	 * plugin or a theme, which may write the object in any way and read the value of the row as it likes) runs code this class cannot know, and is not touched even though it is an instance of the
	 * core controller.
	 *
	 * @param object $target The controller object of the handler.
	 * @param string $method The name of its method.
	 * @param string $kind   Object type of the route: post or term.
	 */
	private static function declared_by_core( object $target, string $method, string $kind ): bool {
		try {
			return in_array( ( new ReflectionMethod( $target, $method ) )->getDeclaringClass()->getName(), 'term' === $kind ? self::CORE_TERM_WRITERS : self::CORE_POST_WRITERS, true );
		} catch ( ReflectionException ) {
			return false;
		}
	}

	/**
	 * The "meta" argument of a route with its validate callback wrapped (see guard_endpoints()) and marked, so that it is not wrapped again. The mark is the kind of object the route writes (post or
	 * term), which the refusal of the directives needs to know at the dispatch (refuse_directives()).
	 *
	 * @param array<array-key, mixed> $argument The argument as the route has it.
	 * @param string                  $kind     Object type of the route: post or term.
	 * @param string                  $subtype  The post type or taxonomy of the route (the templates of a post may use the variables of the ACF mappings of its type).
	 * @return array<array-key, mixed>
	 */
	private function with_raw_guard( array $argument, string $kind, string $subtype = '' ): array {
		$prior = $argument['validate_callback'] ?? null;

		$argument['validate_callback'] = function ( mixed $value, mixed $request = null, mixed $param = '' ) use ( $prior, $kind, $subtype ): mixed {
			$checked = is_callable( $prior ) ? call_user_func( $prior, $value, $request, $param ) : true;

			if ( false === $checked || is_wp_error( $checked ) ) {
				$this->forget_raw_verdict( $request );

				return $checked;
			}

			$this->note_raw_document( $request, $value, $this->tokens_for( $kind, $subtype ) );

			return $checked;
		};

		$argument[ self::RAW_GUARD ] = $kind;

		return $argument;
	}

	/**
	 * Records what the domain makes of the own document in the "meta" value that a validate callback was given. Core calls validate callbacks in WP_REST_Request::has_valid_params(), before
	 * sanitize_params(), with the value that get_param() finds by the parameter order of the request (the JSON body first for a JSON request, then the form body, the query string and the URL),
	 * which is also the value the controller reads at "$request['meta']" later. Only the row of this class (the key "_magneroseo_meta") is looked at; nothing is stored in the request or anywhere
	 * that outlives it, and the verdict is only applied after the permission check (refuse_raw_document()). A request that carries no row has no verdict to give: the verdict of an earlier
	 * validation of the same request object is replaced, never added to.
	 *
	 * @param mixed                   $request    The request that is being validated.
	 * @param mixed                   $meta       The "meta" value as the request carries it.
	 * @param array<array-key, mixed> $additional The variable names of the registered ACF mappings that the templates of the written object may also use.
	 */
	private function note_raw_document( mixed $request, mixed $meta, array $additional = array() ): void {
		if ( ! $request instanceof WP_REST_Request ) {
			return;
		}

		$this->raw_verdicts ??= new WeakMap();

		$document = is_array( $meta ) ? ( $meta[ MetaRepository::KEY ] ?? null ) : null;
		$issues   = self::raw_document_issues( $document, $additional );

		// The same document without its version (the one the validation judged) and the same variable names give each issue its descriptor; nothing is translated here.
		$judged = is_array( $document ) ? $document : array();

		unset( $judged['v'] );

		$this->raw_verdicts[ $request ] = array(
			'document'    => null === $document || is_array( $document ),
			'issues'      => $issues,
			// A list by position, as issue_rows() reads it (the descriptor "at the same position" as the issue).
			'descriptors' => array_values( array_map( static fn ( Issue $issue ): ?array => MetaIssueMessages::describe( $issue, $judged, $additional ), $issues ) ),
		);
	}

	/**
	 * Drops what the raw guard saw of a request: the validation of its "meta" argument was refused by the callback that was there first, so the request ends with that answer and a verdict of an
	 * earlier validation of the same request object must not outlive it.
	 *
	 * @param mixed $request The request whose validation was refused.
	 */
	private function forget_raw_verdict( mixed $request ): void {
		if ( $request instanceof WP_REST_Request && null !== $this->raw_verdicts ) {
			unset( $this->raw_verdicts[ $request ] );
		}
	}

	/**
	 * Refuses the request, with the 400 of an invalid document, when the raw guard saw an own document that the domain does not take (a field that is no field, a switch that is not true, false or
	 * null, a number that is not exactly one, a text that is too long, an address or a moment or a choice that is none, and a value of the row that is no object). The filter rest_dispatch_request is
	 * applied by core only after the permission callback allowed the request (and not when an earlier step already ended in an error), and before the callback of the route runs, so an unauthenticated or
	 * unauthorized caller gets the answer core gives, nothing is read of a stored document for them, and nothing is written for a request that is refused here: no post, no term and no meta.
	 *
	 * The verdict is applied only when the handler that core matched for this dispatch is one whose "meta" argument this class wrapped (the mark is in the handler array the server passes, which no
	 * request can write to), and only while the request still carries the row: a request object that was validated through a wrapped route and is dispatched again to another route, or without the
	 * row, is not judged by the verdict of the first. A post whose stored document is of a newer or unknown version is answered with the 409 that nothing may be written over it, first, as it always
	 * was for a post (a term has been answered so by guard_term_rest_write() before the dispatch is reached).
	 *
	 * @param mixed $result  The answer of an earlier filter, null for none; any answer is left as it is.
	 * @param mixed $request The request that is about to be handled.
	 * @param mixed $route   The matched route pattern (not looked at).
	 * @param mixed $handler The matched handler of the route.
	 */
	public function refuse_raw_document( mixed $result, mixed $request = null, mixed $route = null, mixed $handler = null ): mixed {
		unset( $route );

		if ( null !== $result || ! $request instanceof WP_REST_Request || null === $this->raw_verdicts || ! isset( $this->raw_verdicts[ $request ] ) ) {
			return $result;
		}

		$kind = is_array( $handler ) ? ( $handler['args']['meta'][ self::RAW_GUARD ] ?? null ) : null;
		$meta = $request->get_param( 'meta' );

		if ( ( 'post' !== $kind && 'term' !== $kind ) || ! is_array( $meta ) || ! array_key_exists( MetaRepository::KEY, $meta ) ) {
			return $result;
		}

		$verdict = $this->raw_verdicts[ $request ];

		if ( $verdict['document'] && array() === $verdict['issues'] ) {
			return $result;
		}

		$id = (int) $request->get_param( 'id' );

		if ( 'post' === $kind && $id > 0 ) {
			$blocked = $this->post_meta->blocker( $id );

			if ( null !== $blocked ) {
				return Blocked::error( 'meta', $blocked );
			}
		}

		if ( ! $verdict['document'] ) {
			return new WP_Error( 'magneroseo_invalid_meta', __( 'meta._magneroseo_meta must be an object.', 'magnero-seo' ), array( 'status' => 400 ) );
		}

		// Said only now, in the language of the person at this moment: the sentences come from what the guard recorded of the value as it was sent, never from the request as core converted it.
		return new WP_Error(
			'magneroseo_invalid_meta',
			__( 'The request contains invalid fields.', 'magnero-seo' ),
			array(
				'status' => 400,
				'issues' => self::issue_rows( $verdict['issues'], $verdict['descriptors'] ),
			)
		);
	}

	/**
	 * The rows of a refusal: the path, the code and the sentence of each issue, the sentence in the language of the moment when a recorded descriptor belongs to the issue (the same path, and the English
	 * sentence it carries is the one of the issue) and is accepted by MetaIssueMessages::render(), the sentence of the issue as it is otherwise. A missing, null, foreign or malformed descriptor is not an error.
	 *
	 * @param Issue[]                                     $issues      The refusals of the domain.
	 * @param array<array-key, array<string, mixed>|null> $descriptors The descriptor recorded for the issue at the same position.
	 * @return list<array{path: string, code: string, message: string}>
	 */
	private static function issue_rows( array $issues, array $descriptors ): array {
		$rows = array();

		foreach ( array_values( $issues ) as $index => $issue ) {
			$descriptor = $descriptors[ $index ] ?? null;
			$message    = is_array( $descriptor ) && ( $descriptor['path'] ?? null ) === $issue->path && ( $descriptor['canonical'] ?? null ) === $issue->message ? MetaIssueMessages::render( $descriptor ) : null;

			$rows[] = ( new Issue( $issue->path, $issue->code, $message ?? $issue->message ) )->to_array();
		}

		return $rows;
	}

	/**
	 * Refuses, before anything is written, a request to a core route that would change an advanced robots directive of a person who does not hold the content permission. The filter
	 * rest_dispatch_request is applied by core only after the permission callback allowed the request, and before the callback of the route runs; the callback writes the post or the term FIRST and
	 * its meta afterwards, so a refusal that waited for the meta write would leave the object changed while the request answered with an error. Here a refused request changes neither the object nor its
	 * meta: the answer is a 403 `rest_forbidden`.
	 *
	 * What is judged is what the request would CHANGE of the directives, on the document as the database holds it now (one fresh read), the same measure the write itself takes (the meta API filters ask
	 * again on the document they write over, so a document that changes between this check and the write is judged again): a value that is not the stored one, a directive removed, the directives of the
	 * document when the request resets it ("meta._magneroseo_meta: null"), and, for a request that creates the object (no document yet), every directive it names. A document that is blocked or whose
	 * state is not proven is judged on what the request names alone (the other guards refuse such a document on their own). Only the handlers this class wrapped are looked at (the mark of the argument
	 * says which kind of object they write); a value that is not a document is left to the validation of core and of this class.
	 *
	 * @param mixed $result  The answer of an earlier filter, null for none; any answer is left as it is.
	 * @param mixed $request The request that is about to be handled.
	 * @param mixed $route   The matched route pattern (not looked at).
	 * @param mixed $handler The matched handler of the route.
	 */
	public function refuse_directives( mixed $result, mixed $request = null, mixed $route = null, mixed $handler = null ): mixed {
		unset( $route );

		if ( null !== $result || ! $request instanceof WP_REST_Request || ! is_array( $handler ) || get_current_user_id() < 1 ) {
			return $result;
		}

		$kind = $handler['args']['meta'][ self::RAW_GUARD ] ?? null;
		$meta = $request->get_param( 'meta' );

		if ( ( 'post' !== $kind && 'term' !== $kind ) || ! is_array( $meta ) || ! array_key_exists( MetaRepository::KEY, $meta ) ) {
			return $result;
		}

		$value = $meta[ MetaRepository::KEY ];

		if ( null !== $value && ! is_array( $value ) ) {
			return $result;
		}

		$id = (int) $request->get_param( 'id' );

		if ( array() === $this->directives_requested( 'term' === $kind ? $this->term_meta : $this->post_meta, $id, $value ) || $this->may_change_directives( $kind, $id ) ) {
			return $result;
		}

		return new WP_Error( 'rest_forbidden', __( 'You are not allowed to change the advanced robots directives.', 'magnero-seo' ), array( 'status' => 403 ) );
	}

	/**
	 * The advanced robots directives that a request would change (see refuse_directives()).
	 *
	 * @param MetaRepository               $repository Repository of the object type.
	 * @param int                          $id         Post or term ID, 0 for a request that creates the object.
	 * @param array<array-key, mixed>|null $value      The value of the row as the request carries it: a patch, or null for a reset.
	 * @return list<string>
	 */
	private function directives_requested( MetaRepository $repository, int $id, ?array $value ): array {
		$document = array();
		$known    = true;

		if ( $id > 0 ) {
			$basis = $repository->fresh( $id );
			$known = MetaRepository::FRESH_ROW === $basis['state'] || MetaRepository::FRESH_ABSENT === $basis['state'];

			if ( $known ) {
				$document = $basis['document'];
			}
		}

		if ( null === $value ) {
			return $known ? MetaRepository::directives_changed( $document, array() ) : MetaSchema::ROBOTS_FIELDS;
		}

		$patch = MetaSchema::sanitize_patch( $value, $this->tokens_for_object( $repository, $id ) );

		if ( ! $known ) {
			return array_values( array_intersect( MetaSchema::ROBOTS_FIELDS, array_keys( $patch ) ) );
		}

		return MetaRepository::directives_changed( $document, MetaSchema::merge( $document, $patch ) );
	}

	/**
	 * The refusals of the domain (MetaSchema::validate()) for the fields of a document, judged on the value as it was sent: a switch (MetaSchema::BOOL_FIELDS) is true, false or null and nothing
	 * else, so the text "false", "true", "0" and "1" and the numbers 0 and 1, which core REST reads as a boolean and turns into one, are all refused; a number (MetaSchema::NUMBER_FIELDS) is a
	 * whole number from -1 to MetaSchema::NUMBER_MAX or exactly its digits, and a decimal that is whole (160.0, 1e2), a leading zero, a space, a switch and a list are all refused (core REST reads
	 * a whole decimal as an integer and turns it into one); the empty text and null unset a field, which is no refusal. Every other field gets the rules it always had, so a field that is no field,
	 * a text that is too long or has an unknown token, an address, a moment and a choice that are none are refused here too. Nothing is converted. The version ("v") is no field of the document
	 * (the schema of the row takes it and the sanitiser drops it) and is left out, as validate_rest_write() leaves it out.
	 *
	 * @param mixed                   $document   The value of the row as it was sent: an array, or null (a reset), or anything else, which is not a document and has no fields to judge here.
	 * @param array<array-key, mixed> $additional The variable names of the registered ACF mappings that the templates of the object may also use (see MetaSchema::validate()); none by default.
	 * @return Issue[]
	 */
	public static function raw_document_issues( mixed $document, array $additional = array() ): array {
		if ( ! is_array( $document ) ) {
			return array();
		}

		unset( $document['v'] );

		return MetaSchema::validate( $document, $additional );
	}

	/**
	 * The term id of a core term route ("/wp/v2/{rest_base}/{id}") of a taxonomy that carries our data.
	 *
	 * @param string $route Request route.
	 */
	private function term_id_from_route( string $route ): ?int {
		foreach ( $this->support->taxonomies() as $taxonomy ) {
			$object = get_taxonomy( $taxonomy );

			if ( ! $object instanceof WP_Taxonomy || ! $object->show_in_rest ) {
				continue;
			}

			$base      = is_string( $object->rest_base ) && '' !== $object->rest_base ? $object->rest_base : $taxonomy;
			$namespace = is_string( $object->rest_namespace ) && '' !== $object->rest_namespace ? $object->rest_namespace : 'wp/v2';

			if ( preg_match( '#^/' . preg_quote( $namespace . '/' . $base, '#' ) . '/([0-9]+)$#', $route, $match ) === 1 ) {
				return (int) $match[1];
			}
		}

		return null;
	}

	/**
	 * Meta auth callback: whether the user may edit the SEO meta of the post.
	 *
	 * @param mixed $allowed  Result computed by core.
	 * @param mixed $meta_key Meta key.
	 * @param mixed $post_id  Post ID.
	 * @param mixed $user_id  User ID.
	 */
	public function authorize_post( mixed $allowed, mixed $meta_key, mixed $post_id, mixed $user_id ): bool {
		return $this->access->user_can_edit_post( (int) $user_id, (int) $post_id );
	}

	/**
	 * Meta auth callback: whether the user may edit the SEO meta of the term.
	 *
	 * @param mixed $allowed  Result computed by core.
	 * @param mixed $meta_key Meta key.
	 * @param mixed $term_id  Term ID.
	 * @param mixed $user_id  User ID.
	 */
	public function authorize_term( mixed $allowed, mixed $meta_key, mixed $term_id, mixed $user_id ): bool {
		return $this->access->user_can_edit_term( (int) $user_id, (int) $term_id );
	}

	/**
	 * Field level validation of core REST writes of posts (and custom post types). Runs before anything is
	 * written, so a rejected request changes nothing, not even the rest of the post. It runs inside the create
	 * and update callbacks, after the permission check and after the raw guard has already refused a field
	 * that the domain does not take (refuse_raw_document()); it stays as the field level check of every
	 * field and as the second look at the document.
	 *
	 * @param mixed $prepared Prepared post data or an earlier error.
	 * @param mixed $request  REST request.
	 */
	public function validate_rest_write( mixed $prepared, mixed $request ): mixed {
		if ( $prepared instanceof WP_Error || ! $request instanceof WP_REST_Request ) {
			return $prepared;
		}

		$meta = $request->get_param( 'meta' );

		if ( ! is_array( $meta ) || ! array_key_exists( MetaRepository::KEY, $meta ) ) {
			return $prepared;
		}

		// A newer, unknown or damaged stored document is neither merged into nor reset: nothing is written.
		$post_id = (int) $request->get_param( 'id' );
		$blocked = $post_id > 0 ? $this->post_meta->blocker( $post_id ) : null;

		if ( null !== $blocked ) {
			return Blocked::error( 'meta', $blocked );
		}

		if ( null === $meta[ MetaRepository::KEY ] ) {
			// null: core deletes the whole document (a full reset).
			return $prepared;
		}

		$value = $meta[ MetaRepository::KEY ];

		if ( ! is_array( $value ) ) {
			return new WP_Error( 'magneroseo_invalid_meta', __( 'meta._magneroseo_meta must be an object.', 'magnero-seo' ), array( 'status' => 400 ) );
		}

		unset( $value['v'] );

		// The templates of a post may use the variables of the ACF mappings of ITS type: the type of a post that is being created is in the prepared data, that of one that exists is its own.
		// The variable names are asked once: the same list judges the document and gives each refusal its sentence.
		$post_type = is_object( $prepared ) && isset( $prepared->post_type ) && is_string( $prepared->post_type ) ? $prepared->post_type : get_post_type( $post_id );
		$variables = $this->tokens_for( 'post', is_string( $post_type ) ? $post_type : '' );
		$issues    = MetaSchema::validate( $value, $variables );

		if ( array() === $issues ) {
			return $prepared;
		}

		return new WP_Error(
			'magneroseo_invalid_meta',
			__( 'The request contains invalid fields.', 'magnero-seo' ),
			array(
				'status' => 400,
				'issues' => array_map( static fn ( Issue $issue ): array => ( new Issue( $issue->path, $issue->code, MetaIssueMessages::message( $issue, $value, $variables ) ) )->to_array(), $issues ),
			)
		);
	}

	/**
	 * Core REST exposes registered meta to every reader of a post, in the "edit" context even to any
	 * user who may edit posts of the type. SEO data is only for people who can edit this very post.
	 *
	 * @param mixed $response REST response of the post.
	 * @param mixed $post     The post.
	 */
	public function hide_post_meta( mixed $response, mixed $post ): mixed {
		if ( ! $response instanceof WP_REST_Response || ! is_object( $post ) || ! isset( $post->ID ) ) {
			return $response;
		}

		return $this->access->user_can_edit_post( get_current_user_id(), (int) $post->ID ) ? $response : $this->without_meta( $response );
	}

	/**
	 * Removes the SEO meta from a term response for people who cannot edit the term.
	 *
	 * @param mixed $response REST response of the term.
	 * @param mixed $term     The term.
	 */
	public function hide_term_meta( mixed $response, mixed $term ): mixed {
		if ( ! $response instanceof WP_REST_Response || ! is_object( $term ) || ! isset( $term->term_id ) ) {
			return $response;
		}

		return $this->access->user_can_edit_term( get_current_user_id(), (int) $term->term_id ) ? $response : $this->without_meta( $response );
	}

	/**
	 * JSON schema of the stored document for the core REST API.
	 *
	 * @return array<string, mixed>
	 */
	public static function rest_schema(): array {
		$properties = array( 'v' => array( 'type' => 'integer' ) );

		foreach ( MetaSchema::FIELDS as $field ) {
			if ( in_array( $field, MetaSchema::BOOL_FIELDS, true ) ) {
				$properties[ $field ] = array( 'type' => array( 'boolean', 'null' ) );
			} elseif ( in_array( $field, MetaSchema::NUMBER_FIELDS, true ) ) {
				// A number is a whole number or exactly its digits (the one rule of the domain, written once in ObjectSpec). The text is the first type of the list on purpose:
				// core REST converts a value to the first type that fits it, so a stored "160" stays "160" in a response and a text such as "0160" is judged by the pattern
				// instead of being read as the integer 160. Reads and writes are validated by the very same schema.
				$properties[ $field ] = ObjectSpec::robots_number();
			} elseif ( in_array( $field, MetaSchema::DATETIME_FIELDS, true ) ) {
				// A moment is a date and time WITH its zone (the canonical stored text is UTC with Z); the domain judges the calendar and the range. The template tokens of the
				// text fields do not apply to it.
				$properties[ $field ] = array(
					'type'      => array( 'string', 'null' ),
					'maxLength' => MetaSchema::TEXT_LIMITS[ $field ],
					// Empty (unset) or a date, a time and a zone ("Z" or an offset); the domain rules do the exact check.
					'pattern'   => '^(?:[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:Z|[+-][0-9]{2}:[0-9]{2}))?$(?!\\n)',
				);
			} elseif ( isset( MetaSchema::CHOICE_FIELDS[ $field ] ) ) {
				$properties[ $field ] = array(
					'type'      => array( 'string', 'null' ),
					'maxLength' => max( array_map( 'strlen', MetaSchema::CHOICE_FIELDS[ $field ] ) ),
					// Empty (unset) or exactly one of the listed words; the domain rules do the exact check.
					'pattern'   => '^(?:' . implode( '|', MetaSchema::CHOICE_FIELDS[ $field ] ) . ')?$',
				);
			} elseif ( in_array( $field, MetaSchema::URL_FIELDS, true ) ) {
				$properties[ $field ] = array(
					'type'      => array( 'string', 'null' ),
					'maxLength' => Url::MAX_LENGTH,
					// Empty (unset) or an absolute http(s) URL without credentials; the domain rules do the exact check.
					'pattern'   => '^(?:(?i:https?)://(?![^/?#]*@)[^\\s<>"\\\\`]+)?$',
				);
			} else {
				$properties[ $field ] = array(
					'type'      => array( 'string', 'null' ),
					'maxLength' => MetaSchema::TEXT_LIMITS[ $field ],
					// No {token} outside the known list; the variable of an ACF mapping has the exact shape of Variables (the registry of the site and the type of the object decide the rest, in the domain).
					'pattern'   => '(?s)^(?!.*\\{(?!(?:' . implode( '|', TemplateEngine::TOKENS ) . '|' . Variables::PREFIX . '[a-z][a-z0-9_]{0,31})\\})[A-Za-z_][A-Za-z0-9_]*\\}).*$',
				);
			}
		}

		return array(
			'type'                 => 'object',
			// Never part of a public (view context) response.
			'context'              => array( 'edit' ),
			'properties'           => $properties,
			'additionalProperties' => false,
		);
	}

	/**
	 * The registration arguments shared by post and term meta.
	 *
	 * @param array<string, mixed> $schema      JSON schema of the document.
	 * @param string               $auth_method Name of the auth callback method.
	 * @return array<string, mixed>
	 */
	private function args( array $schema, string $auth_method ): array {
		return array(
			'type'              => 'object',
			'single'            => true,
			'description'       => 'Magnero SEO metadata.',
			'show_in_rest'      => array( 'schema' => $schema ),
			'sanitize_callback' => array( $this, 'sanitize' ),
			'auth_callback'     => array( $this, $auth_method ),
		);
	}

	/**
	 * Removes the SEO meta from a response.
	 *
	 * @param WP_REST_Response $response REST response.
	 */
	private function without_meta( WP_REST_Response $response ): WP_REST_Response {
		$data = $response->get_data();

		if ( is_array( $data ) && isset( $data['meta'] ) && is_array( $data['meta'] ) && array_key_exists( MetaRepository::KEY, $data['meta'] ) ) {
			unset( $data['meta'][ MetaRepository::KEY ] );
			$response->set_data( $data );
		}

		return $response;
	}
}
