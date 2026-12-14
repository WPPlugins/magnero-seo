<?php
/**
 * The REST routes of the public SEO projection.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Presentation;

use Closure;
use MagneroSEO\Domain\MCP\Schema;
use MagneroSEO\Domain\Presentation\Answer;
use MagneroSEO\Domain\Presentation\Budget;
use MagneroSEO\Domain\Presentation\Limits;
use MagneroSEO\Domain\Presentation\Reason;
use MagneroSEO\Domain\Presentation\Subject;
use MagneroSEO\Infrastructure\WordPress\Hooks;
use MagneroSEO\Infrastructure\WordPress\RestController;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Registers the routes under the REST namespace of the plugin (magnero-seo/v1), only while the switches of the projection say so, and answers them from the one projection service.
 *
 *   GET /head?url=...            the public projection of the page that an address of this site names. No sign-in. It gives only what a visitor may see: a draft, a private, a scheduled,
 *                                a trashed or a password protected post, a type the product does not describe, an address of another site, a closed site and an address that does not exist are one and the same
 *                                404, whoever asks (an administrator included, and a cookie or a nonce changes nothing), so the answer says nothing about what exists privately. The address is read, never
 *                                requested. There is no preview switch on it: an address with a preview argument is a 400.
 *   GET /head/preview?post_id=.. a SEPARATE route for a person who may edit one object: ?post_id=ID or ?term_id=ID&taxonomy=slug. It needs a signed in person (the REST nonce of a cookie, or an
 *                                application password), the WordPress right on THAT object and the content permission of the role policy, and it describes a post that is not public as what it is. Its
 *                                answers carry no-store and are never cached; its refusals carry the exact reason, which only an authorized person sees.
 *
 *   GET /head/status             what the projection is on this site (see Management::status()): the feature status for a signed in person who may read the reports, the same answer the status tool of the MCP
 *                                server and the admin screen give. It is there while the module is on; it is no-store and says nothing about any page.
 *
 * All three are GET and write nothing, schedule nothing and cache nothing on the server. The public answer has exactly the nine keys of Projection::public_array() and nothing else; the arguments are
 * validated by the schema of the route, the permission callback is explicit, and the callback asks the switch again (a route that was switched off between the registration and the call answers 404).
 *
 * Headers: the public answer is "Cache-Control: public, max-age=60" (it does not depend on who asks); every refusal, and everything of the preview route, is "no-store". Core adds its own no-cache
 * headers to any signed in request after ours, which is the safe direction. Nothing of the public route varies by cookie, header or user.
 */
final class RestRoutes {

	/**
	 * The public route, below the REST namespace of the plugin.
	 */
	public const HEAD = '/head';

	/**
	 * The preview route, below the REST namespace of the plugin.
	 */
	public const PREVIEW = '/head/preview';

	/**
	 * The status route, below the REST namespace of the plugin.
	 */
	public const STATUS = '/head/status';

	/**
	 * Creates the routes. Nothing is read or hooked here.
	 *
	 * @param SettingsStore     $store      The settings of the projection.
	 * @param ProjectionService $projection The one service that projects a page.
	 * @param Rights            $rights     Who may do what.
	 * @param Closure           $status     Gives what the management service says about the feature (Management::status()), null for a person who may not read it; called only by a request that already passed the permission callback.
	 *
	 * @phpstan-param Closure(): (array<string, mixed>|null) $status
	 */
	public function __construct(
		private readonly SettingsStore $store,
		private readonly ProjectionService $projection,
		private readonly Rights $rights,
		private readonly Closure $status,
	) {
	}

	/**
	 * Adds the route registration (once WordPress builds its routes). It only hooks.
	 */
	public function register(): void {
		Hooks::on_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Registers the routes that the stored switches ask for.
	 */
	public function register_routes(): void {
		$settings = $this->store->settings();

		if ( null !== $settings && $settings->rest_on() ) {
			register_rest_route(
				RestController::ROUTE_NAMESPACE,
				self::HEAD,
				array(
					array(
						'methods'             => 'GET',
						'callback'            => array( $this, 'get_head' ),
						'permission_callback' => array( $this, 'permit_public' ),
						'args'                => array(
							'url' => array(
								'description' => 'An address of this site.',
								'type'        => 'string',
								'required'    => true,
								'minLength'   => 1,
								'maxLength'   => Limits::URL_BYTES,
							),
						),
					),
				)
			);
		}

		// The status of the feature, for a signed in person who may read the reports: it is there while the module is on, whatever the switches of the two routes say.
		if ( null !== $settings && $settings->enabled() ) {
			register_rest_route(
				RestController::ROUTE_NAMESPACE,
				self::STATUS,
				array(
					array(
						'methods'             => 'GET',
						'callback'            => array( $this, 'get_status' ),
						'permission_callback' => array( $this, 'permit_status' ),
					),
				)
			);
		}

		if ( null !== $settings && $settings->preview_on() ) {
			register_rest_route(
				RestController::ROUTE_NAMESPACE,
				self::PREVIEW,
				array(
					array(
						'methods'             => 'GET',
						'callback'            => array( $this, 'get_preview' ),
						'permission_callback' => array( $this, 'permit_preview' ),
						'args'                => array(
							'post_id'  => array(
								'description' => 'The ID of the post to preview.',
								'type'        => 'integer',
								'minimum'     => 1,
								'maximum'     => Schema::MAX_ID,
							),
							'term_id'  => array(
								'description' => 'The ID of the term to preview (with its taxonomy).',
								'type'        => 'integer',
								'minimum'     => 1,
								'maximum'     => Schema::MAX_ID,
							),
							'taxonomy' => array(
								'description' => 'The taxonomy of the term to preview.',
								'type'        => 'string',
								'pattern'     => '^[a-z0-9_-]{1,32}$',
							),
						),
					),
				)
			);
		}
	}

	/**
	 * Permission callback of the public route: everybody, while the route is on. The answer is the same for everybody, and what it may say is decided by the projection, not by who asks.
	 */
	public function permit_public(): true|WP_Error {
		$settings = $this->store->settings();

		return null !== $settings && $settings->rest_on() ? true : self::no_route();
	}

	/**
	 * Permission callback of the preview route: the route is on, somebody is signed in (a cookie without its nonce is signed out for core), exactly one object is named and the person may
	 * edit that very object with the content permission. A person without the right, an object that does not exist and a type that is not supported are all the same 403.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	public function permit_preview( WP_REST_Request $request ): true|WP_Error {
		$settings = $this->store->settings();

		if ( null === $settings || ! $settings->preview_on() ) {
			return self::no_route();
		}

		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'rest_forbidden', 'Authentication is required.', array( 'status' => 401 ) );
		}

		$object = self::object_of( $request );

		if ( null === $object ) {
			return new WP_Error( 'magneroseo_invalid_request', 'Name exactly one post (post_id) or one term (term_id and taxonomy).', array( 'status' => 400 ) );
		}

		$allowed = Subject::SINGULAR === $object->kind ? $this->rights->post( $object->id ) : $this->rights->term( $object->id );

		return $allowed ? true : new WP_Error( 'rest_forbidden', 'You are not allowed to do that.', array( 'status' => 403 ) );
	}

	/**
	 * Permission callback of the status route: the module is on, somebody is signed in and the person may read the reports of the role policy. Nothing about any page is behind it.
	 */
	public function permit_status(): true|WP_Error {
		$settings = $this->store->settings();

		if ( null === $settings || ! $settings->enabled() ) {
			return self::no_route();
		}

		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'rest_forbidden', 'Authentication is required.', array( 'status' => 401 ) );
		}

		return $this->rights->reports() ? true : new WP_Error( 'rest_forbidden', 'You are not allowed to do that.', array( 'status' => 403 ) );
	}

	/**
	 * GET /head/status: what the projection is on this site (the switches and what they make true, the modules of the site it describes, the routes, the fields, the blocks and attributes, the kinds
	 * of page and the limits): the very answer of the status tool and of the admin screen. It reads nothing about any page and starts nothing.
	 */
	public function get_status(): WP_REST_Response {
		$settings = $this->store->settings();

		if ( null === $settings || ! $settings->enabled() ) {
			return self::gone();
		}

		// Asked again: a callback that is called directly is as strict as one reached through a request, and the service refuses a person who may not read the reports.
		$status = ( $this->status )();

		if ( null === $status ) {
			return $this->refusal( Reason::NOT_FOUND, true );
		}

		$response = new WP_REST_Response( $status, 200 );

		self::no_store( $response );

		return $response;
	}

	/**
	 * GET /head: the public projection of an address.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	public function get_head( WP_REST_Request $request ): WP_REST_Response {
		$settings = $this->store->settings();

		if ( null === $settings || ! $settings->rest_on() ) {
			return self::gone();
		}

		$url = $request->get_param( 'url' );

		if ( ! is_string( $url ) ) {
			return $this->refusal( Reason::INVALID_URL, false );
		}

		$run = $this->projection->by_url( $url );

		return $this->respond( $run['answer'], false );
	}

	/**
	 * GET /head/preview: the projection of one object for a person who may edit it.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	public function get_preview( WP_REST_Request $request ): WP_REST_Response {
		$settings = $this->store->settings();

		if ( null === $settings || ! $settings->preview_on() ) {
			return self::gone();
		}

		// The right is asked again here: a callback that is called directly is as strict as one reached through a request.
		$object = self::object_of( $request );

		if ( null === $object || ! ( Subject::SINGULAR === $object->kind ? $this->rights->post( $object->id ) : $this->rights->term( $object->id ) ) ) {
			return $this->refusal( Reason::NOT_FOUND, true );
		}

		return $this->respond( $this->projection->by_subject( $object, true ), true );
	}

	/**
	 * The one object a preview request names: a post by "post_id" or a term by "term_id" and "taxonomy", never both and never neither.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	private static function object_of( WP_REST_Request $request ): ?Subject {
		$post_id  = $request->get_param( 'post_id' );
		$term_id  = $request->get_param( 'term_id' );
		$taxonomy = $request->get_param( 'taxonomy' );

		if ( null !== $post_id && null === $term_id && null === $taxonomy && is_int( $post_id ) ) {
			return Subject::singular( $post_id );
		}

		if ( null === $post_id && is_int( $term_id ) && is_string( $taxonomy ) ) {
			return Subject::term( $term_id, $taxonomy );
		}

		return null;
	}

	/**
	 * The response of an answer: the projection with its headers, or the refusal.
	 *
	 * @param Answer $answer     The answer of the projection service.
	 * @param bool   $is_preview Whether this is the preview route (the exact reason is shown, and nothing is cached).
	 */
	private function respond( Answer $answer, bool $is_preview ): WP_REST_Response {
		if ( null === $answer->projection ) {
			return $this->refusal( $answer->reason, $is_preview );
		}

		$body = $answer->projection->public_array();
		$text = wp_json_encode( $body );

		if ( ! is_string( $text ) || ! Budget::response_fits( $text ) ) {
			return $this->refusal( Reason::OVER_BUDGET, $is_preview );
		}

		$response = new WP_REST_Response( $body, 200 );

		if ( $is_preview ) {
			self::no_store( $response );
			$response->header( 'Vary', 'Authorization, Cookie' );
		} else {
			$response->header( 'Cache-Control', 'public, max-age=' . Limits::PUBLIC_MAX_AGE );
		}

		return $response;
	}

	/**
	 * The response of a refusal. The public route gives one fixed word, one status and one fixed sentence for every reason that could tell a visitor something about a page they may not see
	 * (see Reason); the preview route also names the exact reason, which only an authorized person reads. A refusal is never cached.
	 *
	 * @param string $reason     One of the Reason constants.
	 * @param bool   $is_preview Whether this is the preview route.
	 */
	private function refusal( string $reason, bool $is_preview ): WP_REST_Response {
		$word = Reason::public_word( $reason );
		$body = array(
			'code'    => $word,
			'message' => self::message( $word ),
		);

		if ( $is_preview ) {
			$body['reason'] = $reason;
		}

		$response = new WP_REST_Response( $body, Reason::public_status( $reason ) );

		self::no_store( $response );

		if ( $is_preview ) {
			$response->header( 'Vary', 'Authorization, Cookie' );
		}

		return $response;
	}

	/**
	 * The answer of a route that was switched off after it was registered: not there.
	 */
	private static function gone(): WP_REST_Response {
		$response = new WP_REST_Response(
			array(
				'code'    => 'rest_no_route',
				'message' => __( 'No route was found matching the URL and request method.', 'magnero-seo' ),
			),
			404
		);

		self::no_store( $response );

		return $response;
	}

	/**
	 * The error of a route that is not on.
	 */
	private static function no_route(): WP_Error {
		return new WP_Error( 'rest_no_route', 'No route was found matching the URL and request method.', array( 'status' => 404 ) );
	}

	/**
	 * Marks a response as one that no cache may keep.
	 *
	 * @param WP_REST_Response $response The response.
	 */
	private static function no_store( WP_REST_Response $response ): void {
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, private' );
		$response->header( 'Pragma', 'no-cache' );
	}

	/**
	 * The fixed sentence of a public word.
	 *
	 * @param string $word One of the Reason::PUBLIC_ constants.
	 */
	private static function message( string $word ): string {
		return match ( $word ) {
			Reason::PUBLIC_INVALID => __( 'The address is not a valid address of this site.', 'magnero-seo' ),
			Reason::PUBLIC_NOT_FOUND => __( 'Nothing is available for this address.', 'magnero-seo' ),
			Reason::PUBLIC_PROVIDER => __( 'Another SEO plugin owns the head of this site.', 'magnero-seo' ),
			default => __( 'The answer is not available right now.', 'magnero-seo' ),
		};
	}
}
