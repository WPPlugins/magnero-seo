<?php
/**
 * Front end output of the local business structured data.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Local;

use InvalidArgumentException;
use MagneroSEO\Domain\Context;
use MagneroSEO\Domain\ImageCatalog;
use MagneroSEO\Domain\Local\Location;
use MagneroSEO\Domain\Local\LocalPrefs;
use MagneroSEO\Domain\Local\LocalSchema;
use MagneroSEO\Domain\Local\MapLink;
use MagneroSEO\Domain\Resolution;
use MagneroSEO\Domain\Schema\SiteEntity;
use MagneroSEO\Domain\Schema\SiteLogo;
use MagneroSEO\Domain\Settings;
use MagneroSEO\Infrastructure\Schema\JsonLd;
use MagneroSEO\Infrastructure\WordPress\Compatibility\BuddyPress\Request as BuddyPressRequest;
use MagneroSEO\Infrastructure\WordPress\HeadOutput;
use MagneroSEO\Infrastructure\WordPress\PluginInspector;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\Composition;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\CompositionState;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\ExplicitContributor;
use MagneroSEO\Infrastructure\WordPress\Schema\SiteOwner;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use RuntimeException;
use Throwable;

/**
 * Prints the LocalBusiness structured data of the stored locations in wp_head (priority 4, after the schema module's script) as one
 * script of its own. Construction reads and hooks nothing; the local module calls register() once, only when the module is on.
 *
 * Checks, cheapest first, before anything is built: the module's own switch (LocalPrefs::$enabled, off by default), the schema switch of
 * the site settings, the shared competitor guard (HeadOutput::should_run()), a normal first-page front end view, readable stored
 * documents, and a shared resolution that exists and is not noindex (private site, restricted content, an explicit or default noindex).
 *
 * Locations: the primary one on the front page (output_home) and each one that names the viewed page as its own (output_pages), at most
 * five, none twice, a switched-off one never. Nodes come from LocalSchema (stored fields only); the logo is checked by the media catalog
 * (SiteLogo) when a catalog was given; an Organization identity is named as parent by "@id" only (link_organization). A failure to
 * write the JSON prints nothing.
 *
 * Composition into the one graph of the page (NodeContributor): the schema head output (priority 3) may ask for the nodes of this page through nodes(),
 * under exactly the gates above, and put them into its own graph. nodes() only reads and marks nothing. Only when the schema head output has really
 * printed a graph that holds every one of them is this output taken for the page (Composition::taken()) and its own script (below, priority 4) left
 * silent. If the graph could not be validated, encoded or printed, nothing was taken and this output prints its own script exactly as before.
 * When the graph gave this output its CompositionState, the scope and the answer come from that state (graph-owned, bound to its own site) instead of the static Composition; a state that refuses is "not taken". This
 * changes only that one question: the callback of this output is still the one of the graph that registered it, and routing it to the current site's graph is not done here.
 *
 * The same nodes can also be asked for a page that is described explicitly (ExplicitContributor::nodes_for(): the public projection of one stored object by a REST
 * route or an MCP tool, where there is no page view of the main query). It has the very gates above (the module switch and the two output choices, the schema
 * switch, the competitor guard, readable stored documents, a first-page context that is public, a resolution that is not noindex) and finds the locations of the
 * page from the context (the front page, or the ID of the post) instead of the conditional tags and the queried object; it marks nothing and takes nobody in Composition.
 */
final class LocalHeadOutput implements ExplicitContributor {

	/**
	 * The key of this contributor in Composition.
	 */
	public const KEY = 'local';

	/**
	 * The opening tag of the script.
	 */
	public const SCRIPT_OPEN = '<script type="application/ld+json" class="magnero-seo-local-schema">';

	/**
	 * The closing tag of the script.
	 */
	public const SCRIPT_CLOSE = '</script>';

	/**
	 * Most locations one page prints; each logo costs one media library lookup.
	 */
	public const MAX_PER_PAGE = 5;

	/**
	 * Creates the output.
	 *
	 * @param SettingsRepository    $settings    Settings repository (the schema switch and the identity of the site).
	 * @param HeadOutput            $head        The shared head output: the ownership decision and the resolution.
	 * @param LocationRepository    $locations   The stored locations.
	 * @param LocalPrefsStore       $prefs       The stored preferences, which hold the module switch.
	 * @param ImageCatalog|null     $images      Media library facts for the logos, null for no logo at all.
	 * @param CompositionState|null $composition The graph-owned state that says whether the schema head output took this contributor for a page (the one the graph's schema output and advanced runtime got); null keeps the static Composition.
	 */
	public function __construct(
		private readonly SettingsRepository $settings,
		private readonly HeadOutput $head,
		private readonly LocationRepository $locations,
		private readonly LocalPrefsStore $prefs,
		private readonly ?ImageCatalog $images = null,
		private readonly ?CompositionState $composition = null,
	) {
	}

	/**
	 * Hooks the print callback to wp_head at priority 4. Hooking it again changes nothing.
	 */
	public function register(): void {
		add_action( 'wp_head', array( $this, 'print_schema' ), 4 );
	}

	/**
	 * Prints the script of the current page, or nothing.
	 */
	public function print_schema(): void {
		$script = $this->script();

		if ( '' !== $script ) {
			echo '<script type="application/ld+json" class="magnero-seo-local-schema">' . wp_json_encode( JsonLd::data( $script, self::SCRIPT_OPEN ), JsonLd::OUTPUT_FLAGS ) . "</script>\n";
		}
	}

	/**
	 * The stable name of this contributor.
	 */
	public function key(): string {
		return self::KEY;
	}

	/**
	 * The type of the advanced schema whose manual entries this output makes redundant on a page whose locations it writes.
	 *
	 * @return list<string>
	 */
	public function types(): array {
		return array( 'LocalBusiness' );
	}

	/**
	 * The nodes of the current page, or an empty list when the page gets none: the same nodes, under the same gates, as the script below. It only reads.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function nodes(): array {
		return $this->built( false ) ?? array();
	}

	/**
	 * The nodes of the page that a context describes, or an empty list when the page gets none: the same nodes, under the same gates, as nodes() has for a page view,
	 * with the front page or the post of the context instead of the conditional tags and the queried object. It only reads: it marks nothing and takes nobody in
	 * Composition.
	 *
	 * @param Context    $context    The context of the page, built from the stored object.
	 * @param Resolution $resolution The shared resolution of that same page.
	 * @return array<int, array<string, mixed>>
	 */
	public function nodes_for( Context $context, Resolution $resolution ): array {
		$prefs = $this->prefs->prefs();

		if ( null === $prefs || ! $prefs->enabled || ( ! $prefs->output_home && ! $prefs->output_pages ) ) {
			return array();
		}

		// A BuddyPress page (a virtual route) is never a stored object: it gets no location, whatever its backing page or the front page says. This reads nothing of the context's object.
		if ( Context::COMMUNITY === $context->type ) {
			return array();
		}

		$settings = $this->settings->get();

		// A first page that is public: the facts of the context stand where a page view has the query flags. Explicit projections run outside front-end page views too (admin diagnostics, REST, MCP), so competitor ownership is checked without is_admin() or $wp_query.
		if ( ! $settings->schema_enabled() || ! ( new PluginInspector() )->owns_frontend() || 1 !== $context->page || $context->is_restricted() || ! $this->locations->readable() ) {
			return array();
		}

		$chosen = $this->locations_for( $prefs, self::front_of( $context ), self::post_of( $context ) );

		if ( array() === $chosen || $resolution->noindex ) {
			return array();
		}

		return $this->nodes_of( $settings, $prefs, $chosen ) ?? array();
	}

	/**
	 * Called after the nodes of this output were printed in the graph of the page. Nothing depends on that here: the script of this output is silenced by
	 * Composition, which the schema head output sets, and no markup of another plugin is replaced.
	 *
	 * @param array<int, array<string, mixed>> $nodes The nodes of this contributor that are in the printed graph.
	 */
	public function emitted( array $nodes ): void {
		unset( $nodes );
	}

	/**
	 * The script of the current page, or an empty string when the page gets none or its nodes are already in the graph the schema head output printed.
	 */
	public function script(): string {
		$nodes = $this->built( true );

		if ( null === $nodes ) {
			return '';
		}

		try {
			$json = JsonLd::encode( $nodes );
		} catch ( InvalidArgumentException | RuntimeException ) {
			return '';
		}

		return '' === $json ? '' : self::SCRIPT_OPEN . $json . self::SCRIPT_CLOSE . "\n";
	}

	/**
	 * The nodes of the current page, under the gates the output has always had, cheapest first; null when the page gets none.
	 *
	 * @param bool $skip_composed Whether a page whose nodes the schema head output already printed in its graph gives nothing (the script asks with true, a preview or a composer with false).
	 * @return array<int, array<string, mixed>>|null
	 */
	private function built( bool $skip_composed ): ?array {
		$prefs = $this->prefs->prefs();

		if ( null === $prefs || ! $prefs->enabled || ( ! $prefs->output_home && ! $prefs->output_pages ) ) {
			return null;
		}

		$settings = $this->settings->get();

		if ( ! $settings->schema_enabled() || ! $this->head->should_run() || ! $this->is_first_page_view() || ! $this->locations->readable() ) {
			return null;
		}

		// A route that BuddyPress claims (or has not told yet, or that is unknown) is a virtual page: its backing page or the front page must never select a location, so the conditional tags and the queried
		// object are not even asked. A native page (BuddyPress absent or idle) goes on exactly as before.
		if ( self::virtual_route() ) {
			return null;
		}

		$chosen = $this->locations_of_page( $prefs );

		if ( array() === $chosen ) {
			return null;
		}

		$resolution = $this->head->resolution();

		if ( null === $resolution || $resolution->noindex ) {
			return null;
		}

		if ( $skip_composed && $this->composed( $resolution->url ) ) {
			return null;
		}

		return $this->nodes_of( $settings, $prefs, $chosen );
	}

	/**
	 * Whether the schema head output already took this contributor for the page of an address. With an injected graph-owned state the scope and the answer are the state's own (a refused scope or a state that does not hold
	 * for the current site is "not taken", so this output prints its own script as it does whenever nothing was taken); without one the static Composition answers, exactly as before.
	 *
	 * @param string|null $url The address of the page, as the shared resolution gives it.
	 */
	private function composed( ?string $url ): bool {
		if ( null === $this->composition ) {
			return Composition::taken( self::KEY, Composition::scope( $url ) );
		}

		$scope = $this->composition->scope( $url );

		return '' !== $scope && $this->composition->taken( self::KEY, $scope );
	}

	/**
	 * The nodes of the chosen locations, once every gate of the caller allowed the work: the owner of the site named as parent by "@id" only (link_organization), the
	 * checked logo of each location, the map link and the node that LocalSchema makes from the stored fields; null when no location gives a node. The one piece that a
	 * page view and an explicit page share, so they cannot disagree about what a location node is.
	 *
	 * @param Settings   $settings The site settings (the schema identity of the site).
	 * @param LocalPrefs $prefs    The preferences.
	 * @param Location[] $chosen   The locations the page prints.
	 * @return array<int, array<string, mixed>>|null
	 */
	private function nodes_of( Settings $settings, LocalPrefs $prefs, array $chosen ): ?array {
		$home     = home_url( '/' );
		$owner    = SiteOwner::entity( $settings, $home );
		$owner_id = $prefs->link_organization && null !== $owner && SiteEntity::ORGANIZATION === $owner->type() ? $owner->id() : null;
		$today    = wp_date( 'Y-m-d' );
		$today    = is_string( $today ) ? $today : gmdate( 'Y-m-d' );
		$nodes    = array();

		foreach ( $chosen as $location ) {
			$logo  = $this->logo( $location );
			$built = LocalSchema::node( $location, $home, $logo, $owner_id, MapLink::url( $prefs->map_provider, $location ), $today );

			if ( null !== $built['node'] ) {
				$nodes[] = $built['node'];
			}
		}

		return array() === $nodes ? null : $nodes;
	}

	/**
	 * Whether the request is a BuddyPress virtual route: pending (not told yet), claimed (a community route) or unknown. BuddyPress absent and a native page (idle) are not. It uses the existing read-only
	 * route capture, never a URI, a site flag or an ID as a post ID, and keeps nothing; a failure of the capture counts as a virtual route (withheld, never guessed).
	 */
	private static function virtual_route(): bool {
		try {
			$frame = BuddyPressRequest::capture();

			return $frame->is_pending() || $frame->claims_route();
		} catch ( Throwable ) {
			return true;
		}
	}

	/**
	 * The locations the viewed page prints, at most MAX_PER_PAGE, none twice: the primary one on the front page and the ones that name this page. The page is the one of
	 * the main query (the conditional tags and the queried object).
	 *
	 * @param LocalPrefs $prefs The preferences.
	 * @return Location[]
	 */
	private function locations_of_page( LocalPrefs $prefs ): array {
		return $this->locations_for( $prefs, is_front_page(), is_singular() ? (int) get_queried_object_id() : null );
	}

	/**
	 * The locations a page prints, at most MAX_PER_PAGE, none twice: the primary one on the front page and the ones that name the post of the page. The page is given as
	 * facts (whether it is the front page, the ID of its post or null when it is not a singular page), so that a page view and an explicit page ask the same question.
	 *
	 * @param LocalPrefs $prefs   The preferences.
	 * @param bool       $front   Whether the page is the front page.
	 * @param int|null   $post_id The ID of the post of a singular page, null for a page that is not one.
	 * @return Location[]
	 */
	private function locations_for( LocalPrefs $prefs, bool $front, ?int $post_id ): array {
		$book   = $this->locations->book();
		$chosen = array();

		if ( $prefs->output_home && $front ) {
			$primary = $book->primary();

			if ( null !== $primary ) {
				$chosen[ $primary->id ] = $primary;
			}
		}

		if ( $prefs->output_pages && null !== $post_id ) {
			foreach ( $book->for_page( $post_id ) as $location ) {
				$chosen[ $location->id ] = $location;
			}
		}

		return array_slice( array_values( $chosen ), 0, self::MAX_PER_PAGE );
	}

	/**
	 * Whether the page a context describes is the front page, as is_front_page() answers for a page view: the posts front page, or the page that is chosen to be the
	 * front page.
	 *
	 * @param Context $context The context of the page.
	 */
	private static function front_of( Context $context ): bool {
		if ( Context::HOME === $context->type ) {
			return true;
		}

		return Context::SINGULAR === $context->type && 'page' === get_option( 'show_on_front' ) && $context->object_id > 0 && (int) get_option( 'page_on_front' ) === $context->object_id;
	}

	/**
	 * The ID of the post of the page a context describes, as is_singular() and the queried object answer for a page view; null for a page that is not a singular one. The page
	 * that shows the latest posts (the posts page) is a singular context of the product but not a singular page of the query, so it has no post here either.
	 *
	 * @param Context $context The context of the page.
	 */
	private static function post_of( Context $context ): ?int {
		if ( Context::SINGULAR !== $context->type || $context->object_id < 1 ) {
			return null;
		}

		if ( 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_for_posts' ) === $context->object_id ) {
			return null;
		}

		return $context->object_id;
	}

	/**
	 * The checked logo ImageObject of a location, or null when it has none, no catalog was given or the choice failed.
	 *
	 * @param Location $location The location.
	 * @return array{'@type': string, url: string, width: int, height: int}|null
	 */
	private function logo( Location $location ): ?array {
		if ( null === $this->images || $location->logo_id < 1 ) {
			return null;
		}

		try {
			return SiteLogo::choose( $this->images, $location->logo_id )['logo'];
		} catch ( Throwable ) {
			return null;
		}
	}

	/**
	 * Whether the request is the first page of a normal front end page view. Admin screens are already excluded by the ownership
	 * check; the other requests that can reach wp_head without being a page, and every later page of a list, are left out here.
	 */
	private function is_first_page_view(): bool {
		if ( wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}

		return ! ( is_feed() || is_embed() || is_robots() || is_trackback() || is_preview() || is_search() || is_404() || is_paged() );
	}
}
