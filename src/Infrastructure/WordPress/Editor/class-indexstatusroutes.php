<?php
/**
 * The REST routes of the "Google index" box of the block editor.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Editor;

use Closure;
use MagneroSEO\Admin\GoogleToolsPanel;
use MagneroSEO\Admin\UpgradeNotice;
use MagneroSEO\Domain\Connections\Result;
use MagneroSEO\Infrastructure\WordPress\Access;
use MagneroSEO\Infrastructure\WordPress\Analytics\GoogleTools\IndexStatusSource;
use MagneroSEO\Infrastructure\WordPress\Hooks;
use MagneroSEO\Infrastructure\WordPress\RestController;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Two routes under magnero-seo/v1 for the box that shows the last stored URL Inspection verdict of the post being edited:
 *
 *  - GET "index-status/{id}" reads the stored result of the post (IndexStatusService::read(): one stored read, nothing asked of Google, nothing written). The answer says whether the box can show anything
 *    ("available" and, when it cannot, a code and a sentence), whether the post has a stored result ("inspected") and, when it has, the status word, the coverage sentence Google gave, the time of the last
 *    crawl, the time the result was observed and whether it is old.
 *  - POST "index-status/{id}/inspect" is the existing inspection flow for that one post (Actions::inspect(): its budget, its entitlement, its address policy and its storing) and answers with the same read
 *    after it (direct backend), or says the unit was queued (central backend: never shown as finished). It carries no body: the post is the one in the address.
 *
 * Authentication is WordPress's own (the REST cookie and its nonce). The permission callback is the WordPress right on THAT post for a supported type (Access::edit_post(): 401, 404 or 403) AND the reports
 * permission of the product; the stored read and the inspection ask the same rights again (the right on the object, the connection) before anything is read or sent.
 */
final class IndexStatusRoutes {

	/**
	 * The route below the namespace; the post ID follows.
	 */
	public const ROUTE = '/index-status';

	/**
	 * Creates the routes. Nothing is hooked here.
	 *
	 * @param Access            $access  The object rights.
	 * @param IndexStatusSource $index   The door to the stored results and the inspection.
	 * @param Closure           $allowed Answers whether the current person holds the reports permission.
	 *
	 * @phpstan-param Closure(): bool $allowed
	 */
	public function __construct(
		private readonly Access $access,
		private readonly IndexStatusSource $index,
		private readonly Closure $allowed,
	) {
	}

	/**
	 * Hooks the route registration.
	 */
	public function register(): void {
		Hooks::on_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Registers the two routes.
	 */
	public function register_routes(): void {
		$args = array(
			'id' => array(
				'type'     => 'integer',
				'minimum'  => 1,
				'required' => true,
			),
		);

		register_rest_route(
			RestController::ROUTE_NAMESPACE,
			self::ROUTE . '/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_status' ),
				'permission_callback' => array( $this, 'can_read' ),
				'args'                => $args,
			)
		);

		register_rest_route(
			RestController::ROUTE_NAMESPACE,
			self::ROUTE . '/(?P<id>\d+)/inspect',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'inspect' ),
				'permission_callback' => array( $this, 'can_read' ),
				'args'                => $args,
			)
		);
	}

	/**
	 * The permission callback of both routes: the WordPress right on the post, and the reports permission.
	 *
	 * @param WP_REST_Request $request REST request.
	 */
	public function can_read( WP_REST_Request $request ): true|WP_Error {
		$allowed = $this->access->edit_post( (int) $request->get_param( 'id' ) );

		if ( $allowed instanceof WP_Error ) {
			return $allowed;
		}

		return true === ( $this->allowed )() ? true : new WP_Error( 'magneroseo_forbidden', __( 'You are not allowed to read the Google index status.', 'magnero-seo' ), array( 'status' => 403 ) );
	}

	/**
	 * Handler of GET /index-status/{id}.
	 *
	 * @param WP_REST_Request $request REST request.
	 */
	public function get_status( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return rest_ensure_response( $this->view( (int) $request->get_param( 'id' ) ) );
	}

	/**
	 * Handler of POST /index-status/{id}/inspect.
	 *
	 * @param WP_REST_Request $request REST request.
	 */
	public function inspect( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id  = (int) $request->get_param( 'id' );
		$run = $this->index->inspect( $id );

		if ( ! $run['ok'] ) {
			// A plan refusal names the plans in its own words: the editor shows this message as it is, so the address is part of it.
			$message = GoogleToolsPanel::message( $run['code'], $run['detail'] ) . ( Result::UPGRADE === $run['code'] ? ' ' . UpgradeNotice::plans_url() : '' );

			return new WP_Error(
				'magneroseo_inspection_refused',
				$message,
				array(
					'status' => self::status_of( $run['code'] ),
					'code'   => $run['code'],
				)
			);
		}

		return rest_ensure_response( array( 'queued' => $run['queued'] ) + $this->view( $id ) );
	}

	/**
	 * What the box shows of one post.
	 *
	 * @param int $id The post ID.
	 * @return array<string, mixed>
	 */
	private function view( int $id ): array {
		$read = $this->index->read( array( $id ) );

		if ( ! $read['ok'] ) {
			return array(
				'available' => false,
				'code'      => $read['code'],
				'message'   => 'unavailable' === $read['code'] ? __( 'The Google tools are not available on this site.', 'magnero-seo' ) : GoogleToolsPanel::message( $read['code'] ),
				'inspected' => false,
				'status'    => null,
			);
		}

		return array(
			'available' => true,
			'code'      => '',
			'message'   => '',
			'inspected' => isset( $read['rows'][ $id ] ),
			'status'    => $read['rows'][ $id ] ?? null,
		);
	}

	/**
	 * The HTTP status of a refused inspection.
	 *
	 * @param string $code A code of Result.
	 */
	private static function status_of( string $code ): int {
		return match ( $code ) {
			Result::FORBIDDEN => 403,
			Result::NOT_FOUND => 404,
			Result::UPGRADE => 402,
			Result::INVALID => 400,
			Result::BUSY, Result::QUOTA => 429,
			Result::NOT_CONNECTED, Result::DISABLED, Result::AUTH, Result::STALE, Result::BLOCKED, Result::LOCKED => 409,
			default => 502,
		};
	}
}
