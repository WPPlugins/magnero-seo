<?php
/**
 * The REST route of the sidebar of the block editor.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Editor;

use LogicException;
use MagneroSEO\Domain\Editor\Limits;
use MagneroSEO\Domain\Editor\Outcome;
use MagneroSEO\Domain\Editor\SaveRequest;
use MagneroSEO\Domain\Issue;
use MagneroSEO\Infrastructure\Lazy;
use MagneroSEO\Infrastructure\WordPress\Access;
use MagneroSEO\Infrastructure\WordPress\Hooks;
use MagneroSEO\Infrastructure\WordPress\RestController;
use WP_Error;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;

/**
 * ONE route under magnero-seo/v1, "editor/{id}", for the sidebar of the block editor:
 *
 *  - GET reads everything the four tabs show of the post (EditorService::read()), or, with scope=reuse, the other pages that use its keyphrase (a separate, bounded read). It never writes,
 *    stores no default, schedules nothing and reaches no network.
 *  - POST saves the parts the JSON body names (EditorService::save()): "meta" (the SEO fields, robots directives included, in one compare-and-swap), "schema" (the entries, with the revision they
 *    were read at) and "focus" (the keyphrases). Every part is judged before any is written, and every written part has an outcome of its own (see EditorService).
 *
 * Authentication is WordPress's own: the REST cookie with its nonce (X-WP-Nonce, which core's REST client sends), no bypass of the product and nothing for an anonymous caller (401 first). The
 * permission callback is the WordPress right on THAT post for a supported type (Access::edit_post(): 401, 404 or 403), and every part asks its own right again, before the data is read and
 * before a write (the content permission for the robots fields, the entries and the keyphrases). A person who may edit the post but holds none of those still gets the base fields.
 *
 * The body is the contract of SaveRequest and nothing else: it must be a JSON object, it is read from the JSON body only (never from the query string or a form), a key that is not listed is a 400
 * with the path of the key, and a body over Limits::BODY_BYTES is a 413. A request that is refused whole answers a 400 (403 or 404 when a part is not allowed or not found) with `parts`, the issues of
 * each refused part; nothing was written then.
 */
final class EditorRoutes {

	/**
	 * The route below the namespace; the post ID follows.
	 */
	public const ROUTE = '/editor';

	/**
	 * Creates the routes. Nothing is hooked here.
	 *
	 * @param Access $access  The object rights.
	 * @param Lazy   $service The handle of the service (built when the first request reaches a handler).
	 *
	 * @phpstan-param Lazy<EditorService> $service
	 */
	public function __construct(
		private readonly Access $access,
		private readonly Lazy $service,
	) {
	}

	/**
	 * Hooks the route registration.
	 */
	public function register(): void {
		Hooks::on_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Registers the route.
	 */
	public function register_routes(): void {
		$id = array(
			'type'     => 'integer',
			'minimum'  => 1,
			'required' => true,
		);

		register_rest_route(
			RestController::ROUTE_NAMESPACE,
			self::ROUTE . '/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_editor' ),
					'permission_callback' => array( $this, 'can_edit_post' ),
					'args'                => array(
						'id'    => $id,
						'scope' => array(
							'type'     => 'string',
							'enum'     => array( 'full', 'reuse' ),
							'default'  => 'full',
							'required' => false,
						),
					),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'save_editor' ),
					'permission_callback' => array( $this, 'can_edit_post' ),
					'args'                => array( 'id' => $id ),
				),
			)
		);
	}

	/**
	 * The permission callback of both methods: the WordPress right on the post, for a type that carries the product's data.
	 *
	 * @param WP_REST_Request $request REST request.
	 */
	public function can_edit_post( WP_REST_Request $request ): true|WP_Error {
		return $this->access->edit_post( (int) $request->get_param( 'id' ) );
	}

	/**
	 * Handler of GET /editor/{id}.
	 *
	 * @param WP_REST_Request $request REST request.
	 */
	public function get_editor( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$allowed = $this->access->edit_post( (int) $request->get_param( 'id' ) );

		if ( $allowed instanceof WP_Error ) {
			return $allowed;
		}

		$post = get_post( (int) $request->get_param( 'id' ) );

		if ( ! $post instanceof WP_Post ) {
			return new WP_Error( 'magneroseo_not_found', __( 'The requested object does not exist.', 'magnero-seo' ), array( 'status' => 404 ) );
		}

		$service = $this->editor();

		return rest_ensure_response( 'reuse' === $request->get_param( 'scope' ) ? $service->reuse( $post ) : $service->read( $post ) );
	}

	/**
	 * Handler of POST /editor/{id}.
	 *
	 * @param WP_REST_Request $request REST request.
	 */
	public function save_editor( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$allowed = $this->access->edit_post( (int) $request->get_param( 'id' ) );

		if ( $allowed instanceof WP_Error ) {
			return $allowed;
		}

		$post = get_post( (int) $request->get_param( 'id' ) );

		if ( ! $post instanceof WP_Post ) {
			return new WP_Error( 'magneroseo_not_found', __( 'The requested object does not exist.', 'magnero-seo' ), array( 'status' => 404 ) );
		}

		// Only a JSON body is a save: never the query string, never a form, so no parameter of the URL can reach a write.
		if ( ! $request->is_json_content_type() ) {
			return new WP_Error( 'magneroseo_invalid_body', __( 'The request body must be a JSON object.', 'magnero-seo' ), array( 'status' => 400 ) );
		}

		$raw = $request->get_body();

		if ( strlen( $raw ) > Limits::BODY_BYTES ) {
			return new WP_Error( 'magneroseo_editor_too_large', __( 'The request body is larger than a save takes.', 'magnero-seo' ), array( 'status' => 413 ) );
		}

		$read = SaveRequest::read( $request->get_json_params() );

		if ( null === $read['request'] ) {
			return new WP_Error(
				'magneroseo_editor_invalid_request',
				__( 'The request is not valid. Nothing was saved.', 'magnero-seo' ),
				array(
					'status' => 400,
					'issues' => array_map( static fn ( Issue $issue ): array => $issue->to_array(), $read['issues'] ),
				)
			);
		}

		$result = $this->editor()->save( $post, $read['request'] );

		if ( true === $result['refused'] ) {
			return new WP_Error(
				'magneroseo_editor_refused',
				__( 'Nothing was saved: a part of the request was refused. Your edits are still in the sidebar.', 'magnero-seo' ),
				array(
					'status' => self::status_of( $result['parts'] ),
					'parts'  => $result['parts'],
				)
			);
		}

		return rest_ensure_response(
			array(
				'outcomes' => $result['outcomes'],
				'state'    => $result['state'],
			)
		);
	}

	/**
	 * The service, built on the first call.
	 *
	 * @throws LogicException When the handle holds another object than the editor service.
	 */
	private function editor(): EditorService {
		$service = $this->service->get();

		return $service instanceof EditorService ? $service : throw new LogicException( 'The handle of the editor service holds another object.' );
	}

	/**
	 * The HTTP status of a request that was refused whole: 403 when a part is not allowed, else 404 when something is not found, else 400.
	 *
	 * @param array<string, mixed> $parts The refusals by part.
	 */
	private static function status_of( array $parts ): int {
		$outcomes = array();

		foreach ( $parts as $part ) {
			if ( is_array( $part ) && is_string( $part['outcome'] ?? null ) ) {
				$outcomes[] = $part['outcome'];
			}
		}

		if ( in_array( Outcome::FORBIDDEN, $outcomes, true ) ) {
			return 403;
		}

		return in_array( Outcome::NOT_FOUND, $outcomes, true ) ? 404 : 400;
	}
}
