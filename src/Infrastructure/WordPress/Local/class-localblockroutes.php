<?php
/**
 * The two read-only routes of the editor of the local business blocks.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Local;

use Closure;
use MagneroSEO\Domain\Local\LocalPrefs;
use MagneroSEO\Domain\Local\Location;
use MagneroSEO\Domain\Local\Parts;
use MagneroSEO\Infrastructure\WordPress\RestController;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * The block editor's two reads, under /magnero-seo/v1/local-blocks: the bounded list of the locations a block may name (ID, name, locality: at most LocationBook::MAX_LOCATIONS
 * of them) and the PREVIEW of one block, which is the very facts the page would print (LocalProjection), as data the editor draws as text.
 *
 * Permission, asked on every call and before anything is read: a logged in person who may edit posts AND holds the local business permission of the role policy (the closure the
 * bootstrap gives is Gate::closure(Permission::LOCAL), the one the admin screen, the management service and the MCP tools ask). Nobody else gets the list or a preview: a request
 * without a session is 401, one without the right is 403 and nothing is read. The routes only read: they write nothing, schedule nothing, run no analysis and make no request to
 * anybody; the map is only the outward address MapLink makes, which the editor shows as a name, never loads.
 *
 * The preview says what the page would do: "public" is true only while the module is on, the shortcode and block preference is on and the stored locations can be read, and "reason"
 * names the first thing that stops it (module_off, blocks_off, prefs_unreadable, locations_unreadable). A person who may preview still sees the facts of a location while the page
 * prints nothing (that is what they manage), together with that reason. A location that does not exist, a damaged or newer document and a block whose preferences cannot be read
 * give a status and no facts, never an error and never a guess.
 */
final class LocalBlockRoutes {

	/**
	 * The version of the shape of the answers (the editor refuses a shape it does not know).
	 */
	public const VERSION = 1;

	/**
	 * The path of both routes, below the namespace.
	 */
	public const BASE = '/local-blocks';

	/**
	 * The path of the list, below BASE.
	 */
	public const LOCATIONS = '/locations';

	/**
	 * The path of the preview, below BASE.
	 */
	public const PREVIEW = '/preview';

	/**
	 * The kinds of block a preview can be asked for.
	 */
	public const KINDS = array( 'info', 'hours', 'locations' );

	/**
	 * Creates the routes. Nothing is read or hooked here.
	 *
	 * @param LocationRepository $locations  The stored locations.
	 * @param LocalPrefsStore    $prefs      The stored preferences, which hold the module switch.
	 * @param LocalProjection    $projection The facts of a location, worded.
	 * @param Closure            $authorize  Returns whether the person may manage the local data (the local business permission of the role policy).
	 */
	public function __construct(
		private readonly LocationRepository $locations,
		private readonly LocalPrefsStore $prefs,
		private readonly LocalProjection $projection,
		private readonly Closure $authorize,
	) {
	}

	/**
	 * Hooks the registration of the routes. Hooking it again changes nothing.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Registers the two routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			RestController::ROUTE_NAMESPACE,
			self::BASE . self::LOCATIONS,
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_locations' ),
				'permission_callback' => array( $this, 'permission' ),
			)
		);

		register_rest_route(
			RestController::ROUTE_NAMESPACE,
			self::BASE . self::PREVIEW,
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'preview' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array(
					'kind' => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => self::KINDS,
					),
					'id'   => array(
						'type'              => 'string',
						'default'           => '',
						'validate_callback' => static fn ( mixed $value ): bool => null !== Parts::id( $value ),
					),
					'show' => array(
						'type'              => 'string',
						'default'           => '',
						'validate_callback' => static fn ( mixed $value ): bool => is_string( $value ) && strlen( $value ) <= Parts::MAX_SHOW_CHARS,
					),
				),
			)
		);
	}

	/**
	 * The permission of both routes: a session, the right to edit posts and the local business permission.
	 *
	 * @return true|WP_Error
	 */
	public function permission(): bool|WP_Error {
		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'magneroseo_local_blocks_unauthenticated', __( 'You must be logged in.', 'magnero-seo' ), array( 'status' => 401 ) );
		}

		if ( ( ! current_user_can( 'edit_posts' ) && ! current_user_can( 'edit_pages' ) ) || ! $this->allowed() ) {
			return new WP_Error( 'magneroseo_local_blocks_forbidden', __( 'You may not choose or preview local business locations.', 'magnero-seo' ), array( 'status' => 403 ) );
		}

		return true;
	}

	/**
	 * The list of locations a block may name.
	 */
	public function list_locations(): WP_REST_Response {
		$prefs    = $this->prefs->prefs();
		$readable = $this->locations->readable();
		$book     = $this->locations->book();
		$items    = array();

		foreach ( $readable ? $book->all() : array() as $location ) {
			$items[] = array(
				'id'       => $location->id,
				'name'     => $location->name,
				'locality' => $location->locality,
			);
		}

		return new WP_REST_Response(
			array(
				'version'    => self::VERSION,
				'state'      => $this->locations->state(),
				'primary_id' => $readable ? $book->primary_id() : 0,
				'locations'  => $items,
				'output'     => array(
					'module'       => null !== $prefs && $prefs->enabled,
					'blocks'       => null !== $prefs && $prefs->shortcodes,
					'map_provider' => null === $prefs ? 'none' : $prefs->map_provider,
				),
			)
		);
	}

	/**
	 * The preview of one block: the facts the page would print, and whether it would print them.
	 *
	 * @param WP_REST_Request $request The request: "kind", "id" (a plain whole number or none, none is the primary location) and "show" (the parts, for the info block).
	 */
	public function preview( WP_REST_Request $request ): WP_REST_Response {
		$kind     = (string) $request->get_param( 'kind' );
		$id       = Parts::id( $request->get_param( 'id' ) );
		$show     = $request->get_param( 'show' );
		$parts    = 'info' === $kind ? Parts::from_text( is_string( $show ) ? $show : '' ) : array();
		$prefs    = $this->prefs->prefs();
		$readable = $this->locations->readable();
		$reason   = $this->reason( $prefs, $readable );
		$answer   = array(
			'version'      => self::VERSION,
			'kind'         => $kind,
			'state'        => $this->locations->state(),
			'status'       => $readable ? 'ok' : 'unreadable',
			'public'       => '' === $reason,
			'reason'       => $reason,
			'parts'        => $parts,
			'map_provider' => null === $prefs ? 'none' : $prefs->map_provider,
			'location'     => null,
			'locations'    => array(),
		);

		if ( ! $readable ) {
			return new WP_REST_Response( $answer );
		}

		if ( 'locations' === $kind ) {
			$all = $this->locations->book()->all();

			$this->projection->prime_pages( $all );

			foreach ( $all as $location ) {
				$answer['locations'][] = $this->projection->facts( $location, null, true );
			}

			return new WP_REST_Response( $answer );
		}

		$location = $this->location_of( $id );

		if ( null === $location ) {
			$answer['status'] = 'no_location';

			return new WP_REST_Response( $answer );
		}

		$answer['location'] = $this->projection->facts( $location, $prefs );

		return new WP_REST_Response( $answer );
	}

	/**
	 * The first thing that stops the page from printing the blocks, or an empty string when nothing does.
	 *
	 * @param LocalPrefs|null $prefs    The preferences, null when they cannot be read.
	 * @param bool            $readable Whether the stored locations can be read.
	 */
	private function reason( ?LocalPrefs $prefs, bool $readable ): string {
		if ( null === $prefs ) {
			return 'prefs_unreadable';
		}

		if ( ! $prefs->enabled ) {
			return 'module_off';
		}

		if ( ! $prefs->shortcodes ) {
			return 'blocks_off';
		}

		return $readable ? '' : 'locations_unreadable';
	}

	/**
	 * The location an ID names: the one with that ID, the primary one for no ID, nothing for an ID that is not readable or names no location.
	 *
	 * @param int|null $id The ID, 0 for the primary location, null when the value was not an ID.
	 */
	private function location_of( ?int $id ): ?Location {
		if ( null === $id ) {
			return null;
		}

		$book = $this->locations->book();

		return 0 === $id ? $book->primary() : $book->get( $id );
	}

	/**
	 * Whether the local business permission allows the person now.
	 */
	private function allowed(): bool {
		try {
			return true === ( $this->authorize )();
		} catch ( Throwable ) {
			return false;
		}
	}
}
