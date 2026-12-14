<?php
/**
 * The lazy composition and the hooks of the platform connection.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Platform;

use Closure;
use MagneroSEO\Infrastructure\WordPress\Access\AuthorityContext;
use MagneroSEO\Infrastructure\WordPress\Access\JsonDocument;
use MagneroSEO\Infrastructure\WordPress\Connections\Broker\BrokerAuthority;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Builds the PlatformService on first use and registers the two hooks that must exist outside the admin: the public proof route of the pairing and the callback of the
 * renewal event. Registering reads no option, builds nothing and sends nothing; the service (and with it the configuration, the state and the client) is made by the first
 * request that reaches one of them, so a page view of a visitor never reads or writes the connection and never calls the platform. The form targets of the administrator are in
 * the setup guide (SetupPanel), which is hooked on admin requests only.
 *
 * The route: GET /wp-json/magnero-seo/v1/connection-proof?pairing_id={uuid}, the path the platform fixes. Its permission callback is public because the platform is not a user; what
 * it can obtain is only the signature of the saved challenge of this site's own pending pairing, at this site's own address (PlatformService::proof()). Any other input (a challenge,
 * a body, a key, an extra argument) is refused, every refusal is the same 404 without a reason, and the answer is never cacheable.
 */
final class PlatformServices {

	public const ROUTE_NAMESPACE = 'magnero-seo/v1';

	public const PROOF_ROUTE = '/connection-proof';

	/**
	 * The service, once built.
	 *
	 * @var PlatformService|null
	 */
	private ?PlatformService $service = null;

	/**
	 * Creates the composition.
	 *
	 * @param Closure $can function (): bool, whether the current person may manage the connection (the settings permission of the gate).
	 */
	public function __construct( private readonly Closure $can ) {
	}

	/**
	 * Hooks the proof route and the renewal callback. Nothing else, and nothing is read here.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'rest_post_dispatch', array( $this, 'no_store' ), 10, 3 );
		add_action( PlatformRenewal::HOOK, array( $this, 'renew' ) );
	}

	/**
	 * The service of this request.
	 */
	public function service(): PlatformService {
		if ( null === $this->service ) {
			$config        = PlatformConfig::load();
			$this->service = new PlatformService(
				$config,
				new PlatformState(),
				new PlatformClient( $config ),
				new PlatformRenewal(),
				$this->can,
				static fn (): string => home_url(),
				static fn (): string => wp_salt( 'auth' ) . wp_salt( 'secure_auth' ),
				static fn (): int => get_current_user_id()
			);
		}

		return $this->service;
	}

	/**
	 * The signing authority of the running site for the central Google broker, composed for the site that is current NOW. Nothing calls this yet: it is the factory a later composition (backend selection, the
	 * report and tool ports) will use, and it is not memoized (each call pins the site it is made in, so a first use in another site can never inherit this one; a caller that wants one keeps its own).
	 *
	 * The site frame is pinned first (AuthorityContext::pinned(): the database object, the blog and the tables, environment only), then the configuration is read (constants and the operator filter, no option),
	 * then the frame is checked once more; a site that moved meanwhile gives an authority without a policy, which refuses everything. A PlatformService of its own is built over a store made WITH that context
	 * (the memoized service() reads the ambient options table and is never used here), with a `can` that is always false and a frame for the broker port, so this instance cannot connect, renew, disconnect or reset
	 * anything and the broker port exists only on it. Nothing is read from the owned row, no key is opened and nothing is sent when this method runs. Only the narrow BrokerAuthority leaves it.
	 *
	 * @param Closure|null $permit function ( string $operation, int $actor ): bool, the trusted policy of the composition (see PlatformBrokerAuthority); null: the authority refuses everything.
	 * @param Closure|null $actor  function (): int, the person the calls are made for; the current person of the request when null.
	 */
	public function broker_authority( ?Closure $permit, ?Closure $actor = null ): BrokerAuthority {
		$context = AuthorityContext::pinned();
		$config  = PlatformConfig::load();
		$service = new PlatformService(
			$config,
			new PlatformState( new JsonDocument( PlatformState::OPTION, $context ) ),
			new PlatformClient( $config ),
			new PlatformRenewal(),
			static fn (): bool => false,
			static fn (): string => home_url(),
			static fn (): string => wp_salt( 'auth' ) . wp_salt( 'secure_auth' ),
			static fn (): int => get_current_user_id(),
			null,
			$context
		);

		return new PlatformBrokerAuthority( $service, $context, $context->holds() ? $permit : null, $actor ?? static fn (): int => get_current_user_id() );
	}

	/**
	 * Registers the proof route.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::ROUTE_NAMESPACE,
			self::PROOF_ROUTE,
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'proof' ),
					'permission_callback' => '__return_true',
					'args'                => array(
						'pairing_id' => array(
							'type'              => 'string',
							'required'          => true,
							'validate_callback' => static fn ( $value ): bool => is_string( $value ) && 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $value ),
						),
					),
				),
			)
		);
	}

	/**
	 * The callback of the proof route.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	public function proof( WP_REST_Request $request ): WP_REST_Response {
		$refusal = self::refusal();

		// Nothing but the pairing id (and core's own rest_route of plain permalinks) is accepted: no challenge, key or body is ever read.
		foreach ( array_keys( $request->get_params() ) as $name ) {
			if ( 'pairing_id' !== $name && 'rest_route' !== $name ) {
				return $refusal;
			}
		}

		$pairing = $request->get_param( 'pairing_id' );
		$host    = $request->get_header( 'host' );

		if ( '' !== $request->get_body() || ! is_string( $pairing ) || ! is_string( $host ) ) {
			return $refusal;
		}

		$proof = $this->service()->proof( $pairing, $host );

		if ( null === $proof ) {
			return $refusal;
		}

		$response = new WP_REST_Response(
			array(
				'pairing_id' => $proof['pairing_id'],
				'signature'  => $proof['signature'],
			),
			200
		);

		return self::uncached( $response );
	}

	/**
	 * Marks every answer of the proof route as not cacheable: the success, the refusals of the callback and the errors core makes before it (an invalid pairing id), so that an early cached 404 cannot
	 * stand in the way of the verification of a pending pairing. Only this route is touched.
	 *
	 * @param mixed $result  The response.
	 * @param mixed $server  The REST server (not used).
	 * @param mixed $request The request.
	 * @return mixed
	 */
	public function no_store( mixed $result, mixed $server, mixed $request ): mixed {
		unset( $server );

		if ( $request instanceof WP_REST_Request && $result instanceof WP_REST_Response && self::ROUTE_NAMESPACE . self::PROOF_ROUTE === ltrim( $request->get_route(), '/' ) ) {
			self::uncached( $result );
		}

		return $result;
	}

	/**
	 * The one refusal of the route: a 404 with a fixed body and no reason, never cacheable.
	 */
	private static function refusal(): WP_REST_Response {
		return self::uncached(
			new WP_REST_Response(
				array(
					'code'    => 'magneroseo_platform_proof_unavailable',
					'message' => 'Not available.',
					'data'    => array( 'status' => 404 ),
				),
				404
			)
		);
	}

	/**
	 * Adds the no-store headers.
	 *
	 * @param WP_REST_Response $response The response.
	 */
	private static function uncached( WP_REST_Response $response ): WP_REST_Response {
		$response->header( 'Cache-Control', 'no-store, private' );
		$response->header( 'Pragma', 'no-cache' );

		return $response;
	}

	/**
	 * The callback of the renewal event.
	 */
	public function renew(): void {
		$this->service()->renew_scheduled();
	}
}
