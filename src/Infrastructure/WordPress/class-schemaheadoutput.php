<?php
/**
 * Front end schema output: the JSON-LD script of a public page.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress;

use Closure;
use InvalidArgumentException;
use MagneroSEO\Domain\Context;
use MagneroSEO\Domain\ImageCatalog;
use MagneroSEO\Domain\Resolution;
use MagneroSEO\Domain\Robots;
use MagneroSEO\Domain\Schema\Choice;
use MagneroSEO\Domain\Schema\GraphBuilder;
use MagneroSEO\Domain\Schema\GraphValidator;
use MagneroSEO\Domain\Schema\SiteEntity;
use MagneroSEO\Domain\Schema\SiteLogo;
use MagneroSEO\Domain\Settings;
use MagneroSEO\Infrastructure\Schema\JsonLd;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\AdvancedGraph;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\Composition;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\CompositionState;
use MagneroSEO\Infrastructure\WordPress\Schema\ArticleImages;
use MagneroSEO\Infrastructure\WordPress\Schema\PageOptions;
use MagneroSEO\Infrastructure\WordPress\Schema\SiteOwner;
use RuntimeException;
use Throwable;

/**
 * Prints the one JSON-LD script of the schema module in wp_head (priority 3, after the title and robots tag of core and
 * the tags of the metadata and social modules). The services are explicit; constructing the class reads nothing and
 * hooks nothing, and the schema module calls register() once, only when the module is on.
 *
 * Every call decides again from the current state, so a changed settings document, a changed query or a post that
 * changed visibility is followed. The order of the checks is the cheapest first, and the module's own switch comes
 * before anything is looked at: with the switch off no context, resolution or image is built. Then Magnero SEO must own the
 * head output (HeadOutput::should_run(), the same decision the other modules use) and the request must be a normal
 * front end page: admin, REST, ajax, feed, embed, preview, search and not found requests print nothing.
 *
 * The page facts are the shared ones. The resolution is HeadOutput::resolution(), the same answer the metadata and social
 * modules print from, so the URL and the privacy decision are never computed a second time and the module works while
 * the metadata and social modules are off. The context comes from the same ContextFactory, the same settings and the same
 * main query; the settings used for that read are a copy with the social switch off, so no social image candidate is
 * collected for a schema that does not use one. The copy is never stored. The builder (GraphBuilder) decides what the
 * graph holds, the JSON-LD writer (JsonLd) is the only place that writes it, and a failure to write prints nothing: the
 * page is never broken by structured data.
 *
 * The owner of the site is the explicit one of the settings. Every call builds a fresh SiteEntity (SiteOwner) from the
 * current type and name of the saved settings and the home URL of this call, so a changed setting or home URL is followed.
 * A closed type (none), an empty name of a Person, a refused name or a refused address give no entity and so no owner node, no publisher and
 * no note on the page; the account and the author of a post are never a fallback. The one fallback is the title of the site for an
 * Organization that has no typed name (an organisation site is named after the site; without it the node and the publisher would silently vanish). The first graph is
 * built with that entity, and the builder alone decides whether it belongs to this home URL.
 *
 * The images are optional work on top of that. It only starts when a media library catalog was given (the bootstrap gives
 * one only while the schema module is on), and what is asked is read from the first graph, which has already passed every
 * cheap check above and the validator. When it holds a validated BlogPosting (the first page of a public, indexable post),
 * the ArticleImages adapter is asked once, with the same context and resolution. When it holds an Organization owner and the
 * settings name a logo (an ID above zero), SiteLogo asks the catalog once, for that ID only. A Person owner, a closed or
 * refused owner, a page without a graph (noindex, private, not public) and a site without a chosen logo never ask the
 * catalog for a logo, and no featured image, social image or site icon is ever a substitute. The two choices are independent:
 * one that fails, throws or finds nothing leaves the other as it is, and neither can remove the owner, the dates, the author
 * or a publisher. When at least one was chosen, the graph is built again from the same context, resolution, home URL and
 * entity with what was chosen (no canonical, robots decision or address is computed a second time), and it is only used when
 * it keeps every node of the first graph. It works without the social module, makes no social tag and changes no setting.
 * When there is nothing to add, or anything in this optional work fails, the graph that was already built is printed
 * unchanged: no exception, address, identifier or name of a rejected value reaches the page.
 *
 * The choices of the owner of a page and its breadcrumb trail are one more optional input, only when the caller gave a
 * PageOptions adapter (the bootstrap gives one; an output made without it prints the graph it always printed). The choice (the
 * kind of page, the article type, the trail switch) is read once from the stored document of the object the context is about and
 * goes into the first graph; a trail is only asked for after that graph was built and kept a page, so a page that gets no
 * graph (noindex, private, not public) reads no hierarchy at all, and a page whose owner switched the trail off reads none
 * either. Its failure, like that of the images, leaves the graph that was already built as it is.
 *
 * The advanced schema is the last optional input, only when the caller gave an AdvancedGraph (the bootstrap gives one; an output made without it prints the
 * graph it always printed). It is asked only after the first graph was built and kept a page, so a page that is not public, noindex, protected, not a post
 * or any page while the schema switch is off never reaches it. It adds the typed entries of the post and of the templates that apply to it, and the nodes
 * of the shop and local modules (their separate scripts become one graph), to the one graph, and the shared validator judges them with everything else. The
 * result is only used when it keeps every node of the first graph. What the modules print is settled after the script was really echoed (commit()): only then
 * is a module taken for this page, so that its own script prints nothing; a graph that was not valid, not encoded or not printed takes nobody, and every module
 * prints its own script as it always did.
 *
 * A community page (BuddyPress: a directory, a member, a group or a single activity item) gets the generic WebSite and WebPage of the shared builder, with the explicit site owner (graph_for passes the SiteEntity; the builder appends the valid configured owner Person or Organization node and the WebSite publisher reference). Its context is the very one the shared resolution was made from (taken
 * over from the head output, never built a second time), so the graph and the resolution describe the same proven page; the choice, trail, article image, logo and advanced readers are never asked for it, so no post is read
 * by the ID of a member, group or activity item and no member Person, article, article author, breadcrumb or stored object extra is inferred (the configured site owner is not inferred from the page: it stays); and after the composition the page is proven again (still public, same identity) before any markup is released.
 *
 * The graph of a page is composed in ONE place, graph_for(), which takes the context, the shared resolution and the settings as arguments and reads nothing from the main query: script() asks
 * it for the page of the main query (after every ambient gate above) and the public projection of one stored object (a REST route, an MCP tool) asks it for the page its own explicit context
 * describes, so both get the same owner, choice, article image, logo, breadcrumb trail and advanced, shop and local nodes from the same code. graph_for() never sets or clears the pending
 * composition and never touches Composition, even when something fails: it hands the composition back as a value and only script() assigns it, and only print_schema() commits it after the
 * echo. The gates of a page view (the schema switch, the head ownership, a normal front end page view) stay in script(); a caller of graph_for() asks its own gates for its own page.
 *
 * The routed print (print_routed(), called by the shared SchemaHooks of the request for the graph of the site WordPress is on) does the very same preparation as script(), through one private method that hands the markup
 * and what the modules contributed back as a LOCAL value: it never reads or writes the mutable pending slot above, so a legacy script() that runs nested inside it (a contributor, a filter) cannot replace what this call
 * prepared. The caller's allow closure must answer the literal true before any work, after the preparation and immediately before the echo, and again after the echo, before the contributors are told; the SAME closure is
 * handed to AdvancedGraph::commit(). Markup that is empty, failed, refused or discarded takes nobody. The routed print has an instance latch set before the first question; a call from inside it prints nothing. With a
 * CompositionState the scope and the taking are the state's own (graph-owned, bound to the origin it was made for); without one (a standalone output) the static Composition is used exactly as before. What an output
 * handler or a contributor's emitted() did cannot be rolled back, and the guards are checks at boundaries, not atomicity.
 */
final class SchemaHeadOutput {

	/**
	 * What the last script() composed from the modules, until print_schema() has echoed it: the nodes of each module that are in the graph and the scope of the
	 * page. Null when nothing was composed. Only script(), print_schema() and the private commit() use this slot; the routed print never does.
	 *
	 * @var array{included: array<string, array<int, array<string, mixed>>>, scope: string}|null
	 */
	private ?array $pending = null;

	/**
	 * Whether a routed print is running (set before the first question it asks, cleared when it ends).
	 *
	 * @var bool
	 */
	private bool $routing = false;

	/**
	 * Creates the output.
	 *
	 * @param SettingsRepository    $settings    Settings repository.
	 * @param HeadOutput            $head        The shared head output, which owns the resolution and the ownership decision.
	 * @param ContextFactory        $contexts    Builder of the request context.
	 * @param ImageCatalog|null     $images      Media library facts for the image of an article; null for no image work at all.
	 * @param PageOptions|null      $options     Reader of the choices of the owner of a page and of the ancestors of its trail; null for neither (no choice, no trail).
	 * @param AdvancedGraph|null    $advanced    The runtime of the advanced schema (typed entries, templates, the nodes of the shop and local modules); null for none.
	 * @param CompositionState|null $composition The graph-owned state of the contributors that were taken for a page (the same one the advanced runtime and the contributors got); null keeps the static Composition of a standalone output.
	 */
	public function __construct(
		private readonly SettingsRepository $settings,
		private readonly HeadOutput $head,
		private readonly ContextFactory $contexts,
		private readonly ?ImageCatalog $images = null,
		private readonly ?PageOptions $options = null,
		private readonly ?AdvancedGraph $advanced = null,
		private readonly ?CompositionState $composition = null,
	) {
	}

	/**
	 * Hooks the print callback to wp_head at priority 3. Hooking it again changes nothing.
	 */
	public function register(): void {
		add_action( 'wp_head', array( $this, 'print_schema' ), 3 );
	}

	/**
	 * Prints the script of the current page, or nothing.
	 */
	public function print_schema(): void {
		$script = $this->script();

		if ( '' === $script ) {
			$this->pending = null;

			return;
		}

		echo '<script type="application/ld+json" class="magnero-seo-schema">' . wp_json_encode( JsonLd::data( $script, JsonLd::SCRIPT_OPEN ), JsonLd::OUTPUT_FLAGS ) . "</script>\n";

		$this->commit();
	}

	/**
	 * Settles what the printed script holds of the shop and local modules: they are taken for this page and told, once, and only now that the script
	 * was really echoed.
	 */
	private function commit(): void {
		$pending       = $this->pending;
		$this->pending = null;

		if ( null === $pending || null === $this->advanced || array() === $pending['included'] ) {
			return;
		}

		try {
			$this->advanced->commit( $pending['included'], $pending['scope'] );
		} catch ( Throwable ) {
			return;
		}
	}

	/**
	 * Prints the script of the current page through the routed path, or nothing. The caller (the shared SchemaHooks) hands over an allow closure that proves, for the site of the call, that the graph may still print;
	 * only the literal true lets anything go on. Order: the allow before any work; the preparation into a LOCAL value (never the pending slot); the allow again after it and immediately before the echo; the echo; the allow
	 * once more, and only then the contributors that are in the printed graph are told, through AdvancedGraph::commit() with the SAME closure. Markup that is empty or refused, a refused scope and a failed guard take
	 * nobody. A call from inside a running routed print, and anything that throws, prints and takes nothing. Nothing of another plugin's output, buffering or registration is touched, and what was echoed cannot be taken back.
	 *
	 * @param Closure $allow Answers the literal true while the print may go on.
	 *
	 * @phpstan-param Closure(): mixed $allow
	 */
	public function print_routed( Closure $allow ): void {
		if ( $this->routing ) {
			return;
		}

		// The latch is set before the allow closure or the preparation is asked anything.
		$this->routing = true;

		try {
			if ( ! self::permits( $allow ) ) {
				return;
			}

			$prepared = $this->prepare();
			$markup   = $prepared['markup'];

			// After the preparation, and immediately before the echo: the preparation is code outside of this class (contributors, filters), so the guard is asked again. Empty markup prints and takes nobody.
			if ( '' === $markup || ! self::permits( $allow ) ) {
				return;
			}

			echo '<script type="application/ld+json" class="magnero-seo-schema">' . wp_json_encode( JsonLd::data( $markup, JsonLd::SCRIPT_OPEN ), JsonLd::OUTPUT_FLAGS ) . "</script>\n";

			$pending = $prepared['pending'];

			if ( null === $pending || null === $this->advanced || array() === $pending['included'] || '' === $pending['scope'] || ! self::permits( $allow ) ) {
				return;
			}

			$this->advanced->commit( $pending['included'], $pending['scope'], $allow );
		} catch ( Throwable ) {
			return;
		} finally {
			$this->routing = false;
		}
	}

	/**
	 * Asks the guard of the composition now: it must answer exactly true. The guard reads live state (the person, the site, the head ownership) and is asked again after the preparation and before the
	 * echo and the commit, so each ask is a new question and none is concluded from an earlier answer.
	 *
	 * @phpstan-impure
	 *
	 * @param Closure $allow The guard.
	 */
	private static function permits( Closure $allow ): bool {
		return true === $allow();
	}

	/**
	 * The script of the current page, or an empty string when the page gets none.
	 */
	public function script(): string {
		$this->pending = null;

		$prepared = $this->prepare();

		// The one place that assigns the composition, for print_schema() to settle after the echo: a graph that took no module (or whose extras were not used) leaves it empty.
		$this->pending = $prepared['pending'];

		return $prepared['markup'];
	}

	/**
	 * The preparation both script() and print_routed() share: every ambient gate, the shared resolution, the context, the graph of the page and its JSON-LD script, and what the modules contributed to the graph with the scope of
	 * the page. It writes no property and reads no mutable one (never the pending slot): the markup and the contributions come back as a value for the caller to keep, so that a script() that runs nested in it cannot change what this call returns. The markup is empty when
	 * the page gets none or the graph cannot be written. The contributions are null when no module took part, the graph did not use them, or the graph-owned state refused the scope of the page (then nothing can be taken).
	 *
	 * @return array{markup: string, pending: array{included: array<string, array<int, array<string, mixed>>>, scope: string}|null}
	 */
	private function prepare(): array {
		$none     = array(
			'markup'  => '',
			'pending' => null,
		);
		$settings = $this->settings->get();

		if ( ! $settings->schema_enabled() || ! $this->head->should_run() || ! $this->is_page_view() ) {
			return $none;
		}

		$resolution = $this->head->resolution();

		if ( null === $resolution ) {
			return $none;
		}

		// Snapshot the context inputs of THIS resolution BEFORE applying wp_robots: a third-party wp_robots callback may trigger another resolution on $this->head and replace its slots.
		$community         = $this->head->community_context();
		$language_snapshot = $this->head->language_snapshot();
		$language_frame    = $this->head->language_frame();

		// A page that is noindex through the wp_robots filter (any callback, whatever its priority: core's own decision is asked again, as HeadOutput does for the canonical link) prints no graph either.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- wp_robots is a WordPress core filter; applying it again is intended and the name must not be prefixed.
		$final = apply_filters( 'wp_robots', array() );

		if ( is_array( $final ) && Robots::is_noindex( $final ) ) {
			return $none;
		}

		// A community page (BuddyPress) takes over the very context the resolution above was made from: no second projection is built, so the graph and the resolution are about the SAME proven page, and nothing
		// about it is asked twice. Every other page is made with the very language frame the resolution above was made with (a null one included): the language is not asked again, and the context is made from the
		// same stored object the language was asked for.
		$context = $community ?? $this->contexts->from_main_query( $settings->with_patch( array( 'social_enabled' => false ) ), $language_snapshot, true, $language_frame );
		$graph     = $this->graph_for( $context, $resolution, $settings );
		$pending   = null;

		// The composition of the graph ran code that is not ours (filters on the home address): a community graph is released only when the very page it describes still stands (proven public again, same
		// identity). A page that no longer stands, or that cannot be proven, prints no graph.
		if ( null !== $community && array() !== $graph['nodes'] && null === $this->contexts->community_proof( $community ) ) {
			return $none;
		}

		if ( null !== $graph['included'] ) {
			// A graph-owned state issues the scope itself; a standalone output keeps the static scope it always had.
			$scope = null === $this->composition ? Composition::scope( $resolution->url ) : $this->composition->scope( $resolution->url );

			// The graph holds the nodes of contributors that can only be taken in an issued scope. When the state refuses it (an empty scope), nobody could be taken, and the combined graph would print the same nodes that
			// those contributors print again in their own scripts: the whole preparation is then empty, so nothing of this graph is printed. The standalone branch never has an empty scope.
			if ( '' === $scope && null !== $this->composition && array() !== $graph['included'] ) {
				return $none;
			}

			$pending = '' === $scope ? null : array(
				'included' => $graph['included'],
				'scope'    => $scope,
			);
		}

		try {
			return array(
				'markup'  => JsonLd::script( $graph['nodes'] ),
				'pending' => $pending,
			);
		} catch ( InvalidArgumentException | RuntimeException ) {
			return $none;
		}
	}

	/**
	 * The graph of the page that a context describes, with the owner of the site, the choice of the owner of the page, the image of its article, the logo of its owner, the
	 * breadcrumb trail of its page and the advanced nodes (the typed entries and templates of the post, and the nodes of the shop and local modules).
	 *
	 * It reads nothing from the main query and sets, clears and marks nothing: the context and the resolution are arguments, and what the modules contributed is handed back as a
	 * value ("included": the nodes of each module that is in the graph, null when none is), never kept here. The caller has asked its own gates (the schema switch, the head ownership and
	 * whether the page may be described at all); the pure builder still refuses what is not public, noindex or without an address. A graph without nodes is returned as such.
	 *
	 * @param Context    $context    The context of the page. Build it with the social switch off for a schema that uses no social image, as script() does.
	 * @param Resolution $resolution The shared resolution of that same page.
	 * @param Settings   $settings   The saved settings.
	 * @param bool       $explicit   Whether the page is given as a context alone (the shop and local modules are asked for it through ExplicitContributor), false for the page of the main query.
	 * @return array{nodes: array<int, array<string, mixed>>, diagnostics: string[], included: array<string, array<int, array<string, mixed>>>|null}
	 */
	public function graph_for( Context $context, Resolution $resolution, Settings $settings, bool $explicit = false ): array {
		$home  = home_url( '/' );
		$owner = SiteOwner::entity( $settings, $home );

		// A community page has no stored document: the choice of a page, a trail or an advanced entry is never read for it (no post is read by the ID of a member, group or activity item).
		$choice = Context::COMMUNITY === $context->type ? null : $this->choice( $context );

		return $this->with_extras( GraphBuilder::build( $context, $resolution, $home, true, null, $owner, null, $choice ), $context, $resolution, $settings, $home, $owner, $choice, $explicit );
	}

	/**
	 * The graph with the image of its article, the logo of its owner and the breadcrumb trail of its page, or the graph as it was.
	 *
	 * Each of the three is optional and independent: one that is not wanted, fails or finds nothing leaves the others as they are.
	 * Nothing is asked for a page that has no graph. When anything was chosen the graph is built again from the same context,
	 * resolution, home URL, owner and choice, and it is only used when it keeps every node of the first graph. What the modules
	 * contributed is returned with the graph ("included") and never kept: only a rebuilt graph that was used carries it, every other
	 * way out (nothing to add, a graph that lost a node, a failure) has null.
	 *
	 * @param array{nodes: array<int, array<string, mixed>>, diagnostics: string[]} $graph      The first graph, without images and trail.
	 * @param Context                                                               $context    The context it was built from.
	 * @param Resolution                                                            $resolution The shared resolution it was built from.
	 * @param Settings                                                              $settings   The saved settings.
	 * @param string                                                                $home       The home URL it was built with.
	 * @param SiteEntity|null                                                       $owner      The explicit owner it was built with, or null.
	 * @param Choice|null                                                           $choice     The choice of the owner of the page it was built with, or null.
	 * @param bool                                                                  $explicit   Whether the page is given as a context alone (see graph_for()).
	 * @return array{nodes: array<int, array<string, mixed>>, diagnostics: string[], included: array<string, array<int, array<string, mixed>>>|null}
	 */
	private function with_extras( array $graph, Context $context, Resolution $resolution, Settings $settings, string $home, ?SiteEntity $owner, ?Choice $choice, bool $explicit ): array {
		$plain = array(
			'nodes'       => $graph['nodes'],
			'diagnostics' => $graph['diagnostics'],
			'included'    => null,
		);

		// A community page keeps the first graph as built (the generic WebSite and WebPage plus the explicit site-owner node and publisher reference the builder already appended): no article image (it has no article), no logo work, no trail, no extra readers and no advanced, shop or local node, because none of
		// those readers may be asked about a post by the ID of a member, group or activity item. "included" stays null, so no module is taken for the page.
		if ( array() === $graph['nodes'] || Context::COMMUNITY === $context->type ) {
			return $plain;
		}

		$image = null;
		$logo  = null;

		if ( null !== $this->images ) {
			$image = $this->has_article( $graph ) ? $this->article_image( $context, $resolution, $settings ) : null;
			$logo  = null !== $owner && SiteEntity::ORGANIZATION === $owner->type() && $this->has_node( $graph, 'Organization', $owner->id() ) ? $this->owner_logo( $this->images, $settings->schema_site_logo_id() ) : null;
		}

		$trail    = null === $choice || $choice->breadcrumb ? $this->trail( $context ) : null;
		$composed = $this->composed( $context, $resolution, $home, $image, $owner, $logo, $choice, $trail, $explicit );

		if ( null === $image && null === $logo && null === $trail && null === $composed ) {
			return $plain;
		}

		try {
			$rebuilt = null === $composed ? GraphBuilder::build( $context, $resolution, $home, true, $image, $owner, $logo, $choice, $trail ) : $composed['graph'];

			if ( array() !== array_diff( array_column( $graph['nodes'], '@id' ), array_column( $rebuilt['nodes'], '@id' ) ) ) {
				return $plain;
			}

			return array(
				'nodes'       => $rebuilt['nodes'],
				'diagnostics' => $rebuilt['diagnostics'],
				'included'    => null === $composed ? null : $composed['included'],
			);
		} catch ( Throwable ) {
			return $plain;
		}
	}

	/**
	 * The graph with the advanced nodes (the typed entries and templates of the post, and the nodes of the shop and local modules) and the nodes of each
	 * module that is in it, or null when there is nothing to add, no runtime was given or it failed (the graph that was already built is then printed as it
	 * is). The graph is built by the same builder with the same arguments as everywhere else, plus the extra nodes.
	 *
	 * @param Context                                           $context    The context of the request.
	 * @param Resolution                                        $resolution The shared resolution.
	 * @param string                                            $home       The home URL.
	 * @param mixed                                             $image      The inline image of the article, or null.
	 * @param SiteEntity|null                                   $owner      The explicit owner, or null.
	 * @param mixed                                             $logo       The inline logo of the owner, or null.
	 * @param Choice|null                                       $choice     What the owner of the page chose, or null.
	 * @param array<int, array{name: string, url: string}>|null $trail The ancestors of the trail, or null.
	 * @param bool                                              $explicit   Whether the page is given as a context alone: the shop and local modules are then asked for the page of the context (ExplicitContributor).
	 * @return array{graph: array{nodes: array<int, array<string, mixed>>, diagnostics: string[]}, included: array<string, array<int, array<string, mixed>>>}|null
	 */
	private function composed( Context $context, Resolution $resolution, string $home, mixed $image, ?SiteEntity $owner, mixed $logo, ?Choice $choice, ?array $trail, bool $explicit ): ?array {
		if ( null === $this->advanced ) {
			return null;
		}

		try {
			return $this->advanced->build(
				$context,
				$resolution,
				null === $owner ? null : $owner->id(),
				static fn ( array $extra ): array => GraphBuilder::build( $context, $resolution, $home, true, $image, $owner, $logo, $choice, $trail, $extra ),
				$explicit
			);
		} catch ( Throwable ) {
			return null;
		}
	}

	/**
	 * What the owner of the page chose, or null when no reader of the stored choices was given. A failure to read it is no choice.
	 *
	 * @param Context $context The context of the request.
	 */
	private function choice( Context $context ): ?Choice {
		if ( null === $this->options ) {
			return null;
		}

		try {
			return $this->options->choice( $context );
		} catch ( Throwable ) {
			return null;
		}
	}

	/**
	 * The ancestors of the breadcrumb trail of the page, or null when there are none to give, no reader was given or the read failed.
	 *
	 * @param Context $context The context of the request.
	 * @return array<int, array{name: string, url: string}>|null
	 */
	private function trail( Context $context ): ?array {
		if ( null === $this->options ) {
			return null;
		}

		try {
			return $this->options->ancestors( $context );
		} catch ( Throwable ) {
			return null;
		}
	}

	/**
	 * The inline image of the article, or null when there is none or the choice failed.
	 *
	 * @param Context    $context    The context of the request.
	 * @param Resolution $resolution The shared resolution of the same request.
	 * @param Settings   $settings   The saved settings.
	 * @return array{'@type': string, url: string, width: int, height: int}|null
	 */
	private function article_image( Context $context, Resolution $resolution, Settings $settings ): ?array {
		if ( null === $this->images ) {
			return null;
		}

		try {
			return ( new ArticleImages( $this->images ) )->for_article( $context, $resolution, $settings )['image'];
		} catch ( Throwable ) {
			return null;
		}
	}

	/**
	 * The inline logo the settings name, or null when none is chosen, it is refused or the choice failed. Only an ID above
	 * zero reaches the catalog.
	 *
	 * @param ImageCatalog $catalog Media library facts.
	 * @param int          $id      The attachment ID of the chosen logo; zero for none.
	 * @return array{'@type': string, url: string, width: int, height: int}|null
	 */
	private function owner_logo( ImageCatalog $catalog, int $id ): ?array {
		if ( $id < 1 ) {
			return null;
		}

		try {
			return SiteLogo::choose( $catalog, $id )['logo'];
		} catch ( Throwable ) {
			return null;
		}
	}

	/**
	 * Whether a graph holds a node of a type, with the identifier when one is given.
	 *
	 * @param array{nodes: array<int, array<string, mixed>>, diagnostics: string[]} $graph A graph.
	 * @param string                                                                $type  The "@type" to look for.
	 * @param string|null                                                           $id    The "@id" it must have, or null for any.
	 */
	private function has_node( array $graph, string $type, ?string $id ): bool {
		foreach ( $graph['nodes'] as $node ) {
			if ( $type === $node['@type'] && ( null === $id || $id === $node['@id'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a graph holds an article node, of any of the three article types.
	 *
	 * @param array{nodes: array<int, array<string, mixed>>, diagnostics: string[]} $graph A graph.
	 */
	private function has_article( array $graph ): bool {
		foreach ( $graph['nodes'] as $node ) {
			if ( in_array( $node['@type'], GraphValidator::ARTICLE_TYPES, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the request is a normal front end page view. Admin screens are already excluded by the ownership check;
	 * the other requests that can reach wp_head or its main query without being a page are left out here.
	 */
	private function is_page_view(): bool {
		if ( wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}

		return ! ( is_feed() || is_embed() || is_robots() || is_trackback() || is_preview() || is_search() || is_404() );
	}
}
