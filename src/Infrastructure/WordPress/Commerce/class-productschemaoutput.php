<?php
/**
 * Front end output of the Product structured data.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Commerce;

use Closure;
use InvalidArgumentException;
use MagneroSEO\Domain\Commerce\ProductSchema;
use MagneroSEO\Domain\Commerce\ProductSource;
use MagneroSEO\Domain\Context;
use MagneroSEO\Domain\Resolution;
use MagneroSEO\Infrastructure\Schema\JsonLd;
use MagneroSEO\Infrastructure\WordPress\Compatibility\BuddyPress\Request as BuddyPressRequest;
use MagneroSEO\Infrastructure\WordPress\HeadOutput;
use MagneroSEO\Infrastructure\WordPress\PluginInspector;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\Composition;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\CompositionState;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\ExplicitContributor;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use RuntimeException;
use Throwable;
use WP_Post;

/**
 * Prints the Product structured data of a product page in wp_head (priority 4) as one script, from a shop plugin's reported facts
 * (ProductSchema). Checks, cheapest first: the module switch and preference, the schema switch, the competitor guard
 * (HeadOutput::should_run()), a first-page view of a singular post of a product type, and a resolution that exists, is not noindex
 * and has a canonical URL. The shop plugin's own Product (and, with reviews written, Review) markup of that same product is emptied
 * (woocommerce_structured_data_product / _review) only after our script was built for it in this request, and only while
 * "replace_core_schema" is on; everything else stays.
 *
 * Composition into the one graph of the page (NodeContributor): the schema head output (priority 3) may ask for the node of this page through nodes(),
 * under exactly the gates above, and put it into its own graph. nodes() only reads: it marks nothing and replaces nothing. Only when the schema head output
 * has really printed a graph that holds the node does it call emitted(), and only then is the shop plugin's markup of that product replaced and is this
 * output's own script (below, priority 4) left silent for the page (Composition::taken()). If the graph could not be validated, encoded or printed,
 * nothing was taken and this output prints its own script exactly as before.
 *
 * The Product of Easy Digital Downloads is replaced by a stricter rule than WooCommerce's (core_download()): EDD builds it in wp_footer, long after the head, and hands it to the
 * filter edd_generate_download_structured_data with the download it is for. It is emptied only for that very download, only while the module switch, the Product preference, the
 * schema switch and "replace_core_schema" are all on, and only after our node was really printed in this request: the script that print_schema() echoed, or the graph that the schema
 * head output echoed (emitted()). A script() that was only asked for, nodes() and nodes_for() never count, and neither does a build, a validation or an encoding that failed:
 * then EDD's own markup stays exactly as it was built. No hook of EDD is removed and no output is buffered or rewritten.
 *
 * A product that has variants is a ProductGroup with its variants inline ("hasVariant"), see ProductSchema. The shared graph validator (NodeShape) has a shape for that type, so a valid group can be composed
 * into the shared graph like any other product node. Only when the composition fails or refuses the node (the contributor fails, nothing is taken, emitted() is never called) does this output's own script
 * (priority 4) carry the node, exactly as it does whenever a graph could not take it. The print-only promise (nothing is emptied for a node that was merely built, asked for or offered to a graph) holds for the routed shop filters
 * (core_product_routed(), core_review_routed(), core_download_routed(), which read only the routed records) and for the legacy EDD filter (core_download(), which needs the printed record). The legacy WooCommerce filters keep their standalone semantics:
 * script() records the product as written before print_schema() echoes it, and core_product() / core_review() use that written record. In every path a product whose node was not made (a capped set of variants, a price list over the bound, no price) keeps its own output.
 *
 * The same node can also be asked for a page that is described explicitly (ExplicitContributor::nodes_for(): the public projection of one stored object by a REST
 * route or an MCP tool, where there is no page view of the main query). It has the very gates above (the module switch and preference, the schema switch, the
 * competitor guard, a first-page singular context of a product type, a resolution that is not noindex and has a canonical URL) and reads the post by the ID of the
 * context, never the queried object, a conditional tag or the global post; it marks nothing, takes nobody in Composition and replaces no markup of the shop plugin.
 *
 * When the graph gave this output its CompositionState, the question "was this product taken for the page" is answered by that state (its own scope, its own record, a refusal is "not taken"), and emitted() has a latch of its own (set before the first
 * origin or getter call, neutral on reentry, always released) and proves the origin of the state around the read of the queried object and immediately before it changes the written and printed records. It also refuses to run while a routed operation (below) is running.
 *
 * The routed operations (print_routed(), core_product_routed(), core_review_routed(), core_download_routed()) are the entry points of the shared callbacks of the site WordPress is on. They need the injected state. Each starts with ONE instance latch shared by all four (set before the allow closure, the
 * origin or any getter is asked anything, released in finally), and before the first and after every explicit external call (the preferences, the settings, the head ownership, each conditional tag, the queried object, each source's post type and availability, the resolution, the scope and "taken" of the state, the
 * facts of the source, the ID of a shop object) it needs the literal true from the state's origin, the caller's allow closure and the state's origin again; the first refusal stops before the next external call. A null state, a refusal, a reentrant call, anything that throws and invalid input print nothing and
 * return the ORIGINAL filter input; they never fall back to the unguarded methods above. print_routed() prepares the node into a LOCAL value (a plain positive ID, the encoded markup, the review bit: never the pending slot, never script() or print_schema()), proves the guards again immediately before the echo and
 * after it, and only then marks the product in two graph-local records that nothing else writes: routed_written (ID to review bit) and routed_printed (ID to true). Those records are filled only after a real guarded echo, and by emitted() of a graph that really echoed; script(), nodes(), nodes_for(), the
 * previews and the records of the methods above never touch them, so a nested legacy script() cannot suppress a shop plugin's markup of a product that was not printed. The routed shop filters read only these records. Not claimed: the source facts and the head resolution are compound calls whose own getters are not
 * guarded, an invisible switch away and back is not seen, an echo cannot be undone when an output handler drifts or throws (then no evidence is made), and the public emitted() is no authorization boundary against other trusted plugins.
 */
final class ProductSchemaOutput implements ExplicitContributor {

	/**
	 * The key of this contributor in Composition.
	 */
	public const KEY = 'product';

	/**
	 * The opening tag of the script.
	 */
	public const SCRIPT_OPEN = '<script type="application/ld+json" class="magnero-seo-product-schema">';

	/**
	 * The closing tag of the script.
	 */
	public const SCRIPT_CLOSE = '</script>';

	/**
	 * The products written in this request: post ID to whether the node carried written reviews.
	 *
	 * @var array<int, bool>
	 */
	private array $written = array();

	/**
	 * The products whose node was really printed in this request (post ID): the one record that the replacement of Easy Digital Downloads trusts. It is set only after
	 * print_schema() echoed the script and by emitted(), which the schema head output calls only after it echoed its graph.
	 *
	 * @var array<int, true>
	 */
	private array $printed = array();

	/**
	 * The ID of the product that the last script() was built for, until print_schema() has echoed it; null otherwise, and always after another script() that gave nothing.
	 *
	 * @var int|null
	 */
	private ?int $pending = null;

	/**
	 * Whether emitted() is running with an injected state (set before its first origin or getter call, always released). Not used without a state.
	 *
	 * @var bool
	 */
	private bool $emitting = false;

	/**
	 * Whether a routed operation (print_routed() or one of the three routed shop filters) is running: ONE latch for all four, set before the first question any of them asks, always released.
	 *
	 * @var bool
	 */
	private bool $routing = false;

	/**
	 * The products whose node was really echoed by a guarded print_routed() or recorded by emitted() of a graph that really echoed (post ID to whether the node carried written reviews). Nothing else writes it.
	 *
	 * @var array<int, bool>
	 */
	private array $routed_written = array();

	/**
	 * The products whose node was really echoed by a guarded print_routed() or recorded by emitted() of a graph that really echoed (post ID). Nothing else writes it.
	 *
	 * @var array<int, true>
	 */
	private array $routed_printed = array();

	/**
	 * Creates the output.
	 *
	 * @param SettingsRepository    $settings    The site settings (the schema switch).
	 * @param HeadOutput            $head        The shared head output: the ownership decision and the resolution.
	 * @param CommercePrefsStore    $prefs       The stored preferences, which hold the module switch.
	 * @param ProductSource[]       $sources     The shop plugin adapters.
	 * @param CompositionState|null $composition The graph-owned state that says whether the schema head output took this contributor for a page and whose origin emitted() proves (the one the graph's schema output and advanced runtime got); null keeps the static Composition and no origin proof.
	 */
	public function __construct(
		private readonly SettingsRepository $settings,
		private readonly HeadOutput $head,
		private readonly CommercePrefsStore $prefs,
		private readonly array $sources,
		private readonly ?CompositionState $composition = null,
	) {
	}

	/**
	 * Hooks the script and the three filters of the replacement: the Product and the Review of WooCommerce, and the Product of Easy Digital Downloads. Hooking again changes nothing.
	 */
	public function register(): void {
		add_action( 'wp_head', array( $this, 'print_schema' ), 4 );
		add_filter( 'woocommerce_structured_data_product', array( $this, 'core_product' ), PHP_INT_MAX, 2 );
		add_filter( 'woocommerce_structured_data_review', array( $this, 'core_review' ), PHP_INT_MAX, 2 );
		add_filter( 'edd_generate_download_structured_data', array( $this, 'core_download' ), PHP_INT_MAX, 2 );
	}

	/**
	 * Prints the script of the current page, or nothing. Only after the echo is the product recorded as printed.
	 */
	public function print_schema(): void {
		$script = $this->script();

		if ( '' !== $script ) {
			echo '<script type="application/ld+json" class="magnero-seo-product-schema">' . wp_json_encode( JsonLd::data( $script, self::SCRIPT_OPEN ), JsonLd::OUTPUT_FLAGS ) . "</script>\n";

			if ( null !== $this->pending ) {
				$this->printed[ $this->pending ] = true;
			}
		}

		$this->pending = null;
	}

	/**
	 * Prints the script of the current page through the routed path, or nothing. Needs the injected state. The latch is set before anything is asked; the preparation (prepare_routed()) is a LOCAL value and never the pending slot; the guard is proven again
	 * immediately before the echo and once more right after it, and only then is the product recorded in the two routed records, under the plain ID captured during the preparation. Without a real echo there is no evidence; an echo cannot be undone if an output handler drifts or throws, and then nothing is recorded.
	 * A refusal, a reentrant call and anything that throws print nothing and record nothing.
	 *
	 * @param Closure $allow Answers the literal true while the work may go on.
	 *
	 * @phpstan-param Closure(): mixed $allow
	 */
	public function print_routed( Closure $allow ): void {
		if ( $this->routing || $this->emitting ) {
			return;
		}

		// The latch is set before the allow closure, the state or the environment is asked anything.
		$this->routing = true;

		try {
			$prepared = $this->prepare_routed( $allow );

			if ( null === $prepared || ! $this->guarded( $allow ) ) {
				return;
			}

			echo '<script type="application/ld+json" class="magnero-seo-product-schema">' . wp_json_encode( JsonLd::data( $prepared['markup'], self::SCRIPT_OPEN ), JsonLd::OUTPUT_FLAGS ) . "</script>\n";

			if ( ! $this->guarded( $allow ) ) {
				return;
			}

			$this->routed_written[ $prepared['id'] ] = $prepared['review'];
			$this->routed_printed[ $prepared['id'] ] = true;
		} catch ( Throwable ) {
			return;
		} finally {
			$this->routing = false;
		}
	}

	/**
	 * The stable name of this contributor.
	 */
	public function key(): string {
		return self::KEY;
	}

	/**
	 * The type of the advanced schema whose manual entries this output makes redundant on a product page it writes.
	 *
	 * @return list<string>
	 */
	public function types(): array {
		return array( 'Product', 'ProductGroup' );
	}

	/**
	 * The node of the current page, as a list of one, or an empty list when the page gets none: the same node, under the same gates, as the script below. It
	 * only reads. Nothing is recorded as written and nothing of the shop plugin is replaced by asking for it.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function nodes(): array {
		$built = $this->built( false );

		return null === $built ? array() : array( $built['node'] );
	}

	/**
	 * The node of the page that a context describes, as a list of one, or an empty list when the page gets none: the same node, under the same gates, as nodes() has
	 * for a page view, with the post of the context instead of the queried object. It only reads: nothing is recorded as written, nobody is taken in Composition and
	 * nothing of the shop plugin is replaced by asking for it.
	 *
	 * @param Context    $context    The context of the page, built from the stored post.
	 * @param Resolution $resolution The shared resolution of that same page.
	 * @return array<int, array<string, mixed>>
	 */
	public function nodes_for( Context $context, Resolution $resolution ): array {
		$prefs = $this->prefs->prefs();

		if ( null === $prefs || ! $prefs->enabled || ! $prefs->product_schema || ! $this->settings->get()->schema_enabled() || ! ( new PluginInspector() )->owns_frontend() ) {
			return array();
		}

		// A first page of one stored, public post: the context says so and the post is read by its ID, never taken from the query.
		if ( Context::SINGULAR !== $context->type || $context->object_id < 1 || 1 !== $context->page || $context->is_restricted() ) {
			return array();
		}

		$post   = get_post( $context->object_id );
		$source = $post instanceof WP_Post ? $this->source_for( $post->post_type ) : null;

		if ( ! $post instanceof WP_Post || null === $source || $context->object_id !== (int) $post->ID || $context->subtype !== $post->post_type ) {
			return array();
		}

		if ( $resolution->noindex || null === $resolution->url ) {
			return array();
		}

		$built = $this->node_of( $source, $post, $resolution->url, $prefs->include_reviews );

		return null === $built ? array() : array( $built['node'] );
	}

	/**
	 * Records that the node of the current page is in a graph that was really printed: the product counts as written and as printed, so that the shop plugin's own
	 * markup of it is replaced (when that preference is on) and nothing else. Only the schema head output calls it, and only after it echoed the graph.
	 *
	 * @param array<int, array<string, mixed>> $nodes The nodes of this contributor that are in the printed graph.
	 */
	public function emitted( array $nodes ): void {
		// Without a state nothing is proven (standalone): exactly what this method always did.
		if ( null === $this->composition ) {
			// A BuddyPress virtual route never records a backing post as written or printed.
			if ( self::virtual_route() ) {
				return;
			}

			$post = get_queried_object();
			$node = reset( $nodes );

			if ( $post instanceof WP_Post && is_array( $node ) ) {
				$this->written[ $post->ID ] = array_key_exists( 'review', $node );
				$this->printed[ $post->ID ] = true;
			}

			return;
		}

		// With a graph-owned state the call has a latch of its own, set BEFORE the origin or the queried object is asked anything (both are code outside of this class): a call from inside it returns without
		// asking or recording anything, and the latch is always released. The origin is proven before the queried object is read, after it, and immediately before the memory is written: a queried object that
		// came from another site, or a record that would be written after the site changed, is never recorded. The state answers false for anything foreign, drifted or failed. Not atomic, and what a
		// callback inside the getter did is not undone.
		// A routed operation that is running owns the routed records: emitted() called from inside it asks and records nothing.
		if ( $this->emitting || $this->routing ) {
			return;
		}

		$this->emitting = true;

		try {
			if ( ! $this->composition->in_current_site() || self::virtual_route() ) {
				return;
			}

			$post = get_queried_object();

			if ( ! $this->composition->in_current_site() ) {
				return;
			}

			$node = reset( $nodes );

			// The ID is captured ONCE, before the final origin proof; nothing reads the post after it.
			$id = $post instanceof WP_Post ? (int) $post->ID : 0;

			if ( $post instanceof WP_Post && is_array( $node ) && $this->composition->in_current_site() ) {
				$this->written[ $id ] = array_key_exists( 'review', $node );
				$this->printed[ $id ] = true;

				// The routed records get the same proven fact, under the same captured key: the graph really echoed this node.
				if ( $id > 0 ) {
					$this->routed_written[ $id ] = array_key_exists( 'review', $node );
					$this->routed_printed[ $id ] = true;
				}
			}
		} finally {
			$this->emitting = false;
		}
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
	 * The script of the current page, or an empty string when the page gets none or its node is already in the graph the schema head output printed. A
	 * script that is returned counts as written (for WooCommerce, which replaces its markup at the first request of it), but not yet as printed: asking for it prints nothing,
	 * and only print_schema() makes it printed, after its echo.
	 */
	public function script(): string {
		$this->pending = null;

		$built = $this->built( true );

		if ( null === $built ) {
			return '';
		}

		try {
			$json = JsonLd::encode( array( $built['node'] ) );
		} catch ( InvalidArgumentException | RuntimeException ) {
			return '';
		}

		$this->written[ $built['post']->ID ] = array_key_exists( 'review', $built['node'] );
		$this->pending                       = $built['post']->ID;

		return self::SCRIPT_OPEN . $json . self::SCRIPT_CLOSE . "\n";
	}

	/**
	 * The node of the current page with the post it is for, under the gates the output has always had, cheapest first.
	 *
	 * @param bool $skip_composed Whether a page whose node the schema head output already printed in its graph gives nothing (the script asks with true, a preview or a composer with false).
	 * @return array{post: WP_Post, node: array<string, mixed>}|null
	 */
	private function built( bool $skip_composed ): ?array {
		$prefs = $this->prefs->prefs();

		if ( null === $prefs || ! $prefs->enabled || ! $prefs->product_schema || ! $this->settings->get()->schema_enabled() || ! $this->head->should_run() || self::virtual_route() || ! $this->is_product_view() ) {
			return null;
		}

		$post   = get_queried_object();
		$source = $post instanceof WP_Post ? $this->source_for( $post->post_type ) : null;

		if ( ! $post instanceof WP_Post || null === $source ) {
			return null;
		}

		$resolution = $this->head->resolution();

		if ( null === $resolution || $resolution->noindex || null === $resolution->url ) {
			return null;
		}

		if ( $skip_composed && $this->composed( $resolution->url ) ) {
			return null;
		}

		return $this->node_of( $source, $post, $resolution->url, $prefs->include_reviews );
	}

	/**
	 * The node of one post of a product type with the post itself, once every gate of the caller allowed the work: the facts the shop plugin reports and the node that
	 * ProductSchema makes from them, null when the shop plugin has no facts or the product has nothing to write. The one piece that a page view and an explicit page
	 * share, so they cannot disagree about what a product node is.
	 *
	 * @param ProductSource $source          The shop plugin adapter of the type of the post.
	 * @param WP_Post       $post            The post.
	 * @param string        $url             The canonical URL of the page of the product.
	 * @param bool          $include_reviews Whether the rating and the reviews may be written.
	 * @return array{post: WP_Post, node: array<string, mixed>}|null
	 */
	private function node_of( ProductSource $source, WP_Post $post, string $url, bool $include_reviews ): ?array {
		$facts = $source->facts( $post->ID, $include_reviews );

		if ( null === $facts ) {
			return null;
		}

		$node = ProductSchema::node( $facts, $url, $include_reviews )['node'];

		return null === $node ? null : array(
			'post' => $post,
			'node' => $node,
		);
	}

	/**
	 * The filter of WooCommerce's own Product markup: emptied for a product that our script was written for, unchanged otherwise.
	 *
	 * @param mixed $markup  The markup WooCommerce built.
	 * @param mixed $product The product it was built for.
	 */
	public function core_product( mixed $markup, mixed $product ): mixed {
		$prefs = $this->prefs->prefs();
		$id    = Functions::method( $product, 'get_id' );

		if ( null === $prefs || ! $prefs->enabled || ! $prefs->replace_core_schema || ! is_int( $id ) || ! isset( $this->written[ $id ] ) ) {
			return $markup;
		}

		return array();
	}

	/**
	 * The filter of WooCommerce's own Review markup: emptied for a review of a product whose node of ours carries reviews, unchanged otherwise.
	 *
	 * @param mixed $markup  The markup WooCommerce built.
	 * @param mixed $comment The review comment it was built for.
	 */
	public function core_review( mixed $markup, mixed $comment ): mixed {
		$prefs = $this->prefs->prefs();
		$id    = is_object( $comment ) && isset( $comment->comment_post_ID ) && is_numeric( $comment->comment_post_ID ) ? (int) $comment->comment_post_ID : 0;

		if ( null === $prefs || ! $prefs->enabled || ! $prefs->replace_core_schema || true !== ( $this->written[ $id ] ?? false ) ) {
			return $markup;
		}

		return array();
	}

	/**
	 * The filter of Easy Digital Downloads' own Product markup (edd_generate_download_structured_data, run in wp_footer for the download it is for): emptied (EDD then
	 * prints nothing for it) only for the very download whose node of ours was really printed in this request, and only while the module switch, the Product preference,
	 * the schema switch and "replace_core_schema" are all on. Everything else is handed back as it came: a markup that is no Product, another download, an ID that cannot be
	 * read from the download, a node that failed to build, to validate or to encode, one that was only asked for (script(), nodes(), nodes_for()), preferences that cannot be read.
	 *
	 * @param mixed $data     The markup EDD built: a map with its "@type".
	 * @param mixed $download The download it was built for (EDD_Download); EDD before 3.1.4 passed none, which keeps its markup.
	 */
	public function core_download( mixed $data, mixed $download = null ): mixed {
		if ( ! is_array( $data ) || 'Product' !== ( $data['@type'] ?? null ) ) {
			return $data;
		}

		$id = Functions::method( $download, 'get_ID' );

		if ( ! is_int( $id ) || ! isset( $this->printed[ $id ] ) ) {
			return $data;
		}

		$prefs = $this->prefs->prefs();

		if ( null === $prefs || ! $prefs->enabled || ! $prefs->product_schema || ! $prefs->replace_core_schema || ! $this->settings->get()->schema_enabled() ) {
			return $data;
		}

		return array();
	}

	/**
	 * The filter of WooCommerce's own Product markup through the routed path: emptied for a product that print_routed() (or a graph that really echoed, emitted()) wrote, unchanged otherwise. Only the routed records count; a built-only or legacy record never does. The state's
	 * origin and the allow closure are proven before the first call and after the preferences and after the ID of the product; any refusal, a reentrant call, a missing or non-integer ID, an exception and a null state return the ORIGINAL markup.
	 *
	 * @param mixed   $markup  The markup WooCommerce built.
	 * @param mixed   $product The product it was built for.
	 * @param Closure $allow   Answers the literal true while the work may go on.
	 *
	 * @phpstan-param Closure(): mixed $allow
	 */
	public function core_product_routed( mixed $markup, mixed $product, Closure $allow ): mixed {
		if ( $this->routing || $this->emitting ) {
			return $markup;
		}

		// The latch is set before the allow closure, the state, the preferences or the product are asked anything.
		$this->routing = true;

		try {
			if ( ! $this->guarded( $allow ) ) {
				return $markup;
			}

			$prefs = $this->prefs->prefs();

			if ( ! $this->guarded( $allow ) || null === $prefs || ! $prefs->enabled || ! $prefs->replace_core_schema ) {
				return $markup;
			}

			// Functions::method answers null for an absorbed throw: unknown, so the markup stays.
			$id = Functions::method( $product, 'get_id' );

			if ( ! $this->guarded( $allow ) || ! is_int( $id ) || ! isset( $this->routed_written[ $id ] ) ) {
				return $markup;
			}

			return array();
		} catch ( Throwable ) {
			return $markup;
		} finally {
			$this->routing = false;
		}
	}

	/**
	 * The filter of WooCommerce's own Review markup through the routed path: emptied for a review of a product whose routed record says its node carries reviews, unchanged otherwise. The property of the review is checked with isset and read separately, each
	 * followed by the guard (the object may be magic); any refusal, a reentrant call, a non-numeric ID, an exception and a null state return the ORIGINAL markup.
	 *
	 * @param mixed   $markup  The markup WooCommerce built.
	 * @param mixed   $comment The review comment it was built for.
	 * @param Closure $allow   Answers the literal true while the work may go on.
	 *
	 * @phpstan-param Closure(): mixed $allow
	 */
	public function core_review_routed( mixed $markup, mixed $comment, Closure $allow ): mixed {
		if ( $this->routing || $this->emitting ) {
			return $markup;
		}

		// The latch is set before the allow closure, the state, the preferences or the comment are asked anything.
		$this->routing = true;

		try {
			if ( ! $this->guarded( $allow ) ) {
				return $markup;
			}

			$prefs = $this->prefs->prefs();

			if ( ! $this->guarded( $allow ) || null === $prefs || ! $prefs->enabled || ! $prefs->replace_core_schema || ! is_object( $comment ) ) {
				return $markup;
			}

			$present = isset( $comment->comment_post_ID );

			if ( ! $this->guarded( $allow ) || ! $present ) {
				return $markup;
			}

			$raw = $comment->comment_post_ID;

			if ( ! $this->guarded( $allow ) || ! is_numeric( $raw ) ) {
				return $markup;
			}

			if ( true !== ( $this->routed_written[ (int) $raw ] ?? false ) ) {
				return $markup;
			}

			return array();
		} catch ( Throwable ) {
			return $markup;
		} finally {
			$this->routing = false;
		}
	}

	/**
	 * The filter of Easy Digital Downloads' own Product markup through the routed path: emptied only for the very download whose node was really echoed (a routed print or a graph that really echoed), and only while the module switch, the Product preference, "replace_core_schema" and the schema switch
	 * are all on, each read followed by the guard and the last guard immediately before the empty array is returned. A markup that is no Product, another download, a null or non-integer ID, an exception, a reentrant call and a null state return the ORIGINAL data. A script() that was only asked for never counts.
	 *
	 * @param mixed   $data     The markup EDD built: a map with its "@type".
	 * @param mixed   $download The download it was built for (EDD_Download).
	 * @param Closure $allow    Answers the literal true while the work may go on.
	 *
	 * @phpstan-param Closure(): mixed $allow
	 */
	public function core_download_routed( mixed $data, mixed $download, Closure $allow ): mixed {
		if ( $this->routing || $this->emitting ) {
			return $data;
		}

		// The latch is set before the allow closure, the state, the download, the preferences or the settings are asked anything.
		$this->routing = true;

		try {
			if ( ! is_array( $data ) || 'Product' !== ( $data['@type'] ?? null ) || ! $this->guarded( $allow ) ) {
				return $data;
			}

			// Functions::method answers null for an absorbed throw: unknown, so the markup stays.
			$id = Functions::method( $download, 'get_ID' );

			if ( ! $this->guarded( $allow ) || ! is_int( $id ) || ! isset( $this->routed_printed[ $id ] ) ) {
				return $data;
			}

			$prefs = $this->prefs->prefs();

			if ( ! $this->guarded( $allow ) || null === $prefs || ! $prefs->enabled || ! $prefs->product_schema || ! $prefs->replace_core_schema ) {
				return $data;
			}

			$settings = $this->settings->get();

			if ( ! $this->guarded( $allow ) ) {
				return $data;
			}

			$schema_on = $settings->schema_enabled();

			if ( ! $this->guarded( $allow ) || ! $schema_on ) {
				return $data;
			}

			return array();
		} catch ( Throwable ) {
			return $data;
		} finally {
			$this->routing = false;
		}
	}

	/**
	 * Whether the routed work may go on: an injected state exists, its origin holds, the allow closure answers the literal true, and the origin holds again. False for anything else (also a state that is busy or a closure that throws, which the callers catch).
	 *
	 * @param Closure $allow Answers the literal true while the work may go on.
	 *
	 * @phpstan-param Closure(): mixed $allow
	 * @phpstan-impure
	 */
	private function guarded( Closure $allow ): bool {
		return null !== $this->composition && $this->composition->in_current_site() && true === $allow() && $this->composition->in_current_site();
	}

	/**
	 * The routed preparation: the same gates and the same node as built( true ) and script(), but every explicit external call is followed by guarded() and the first refusal returns null before the next call. It reads and writes no property except through
	 * the shared records of the state (scope(), taken()); the pending slot and the legacy records are never used. The result is a local value: the plain positive ID of the queried post, the encoded script and whether the node carries reviews.
	 *
	 * @param Closure $allow Answers the literal true while the work may go on.
	 * @return array{id: int, markup: string, review: bool}|null
	 *
	 * @phpstan-param Closure(): mixed $allow
	 */
	private function prepare_routed( Closure $allow ): ?array {
		if ( ! $this->guarded( $allow ) || null === $this->composition ) {
			return null;
		}

		$prefs = $this->prefs->prefs();

		if ( ! $this->guarded( $allow ) || null === $prefs || ! $prefs->enabled || ! $prefs->product_schema ) {
			return null;
		}

		$settings = $this->settings->get();

		if ( ! $this->guarded( $allow ) ) {
			return null;
		}

		$schema_on = $settings->schema_enabled();

		if ( ! $this->guarded( $allow ) || ! $schema_on ) {
			return null;
		}

		$owned = $this->head->should_run();

		if ( ! $this->guarded( $allow ) || ! $owned ) {
			return null;
		}

		// A BuddyPress virtual route (claimed, unknown or not told yet) is never a product view of a backing post: asked on its own, followed by the guard, before any conditional tag or the queried object.
		$virtual = self::virtual_route();

		if ( ! $this->guarded( $allow ) || $virtual || ! $this->product_view_routed( $allow ) ) {
			return null;
		}

		$post = get_queried_object();

		if ( ! $this->guarded( $allow ) || ! $post instanceof WP_Post ) {
			return null;
		}

		// Each field read is its own boundary (the object may be unset or magic): the primitive is captured, then the guard, before anything else is asked.
		$id = (int) $post->ID;

		if ( ! $this->guarded( $allow ) || $id < 1 ) {
			return null;
		}

		$type = (string) $post->post_type;

		if ( ! $this->guarded( $allow ) ) {
			return null;
		}

		$source = $this->source_for_routed( $type, $allow );

		if ( null === $source ) {
			return null;
		}

		$resolution = $this->head->resolution();

		if ( ! $this->guarded( $allow ) || null === $resolution ) {
			return null;
		}

		$noindex = $resolution->noindex;
		$url     = $resolution->url;

		if ( $noindex || null === $url ) {
			return null;
		}

		$scope = $this->composition->scope( $url );

		if ( ! $this->guarded( $allow ) || '' === $scope ) {
			return null;
		}

		$taken = $this->composition->taken( self::KEY, $scope );

		if ( ! $this->guarded( $allow ) || $taken ) {
			return null;
		}

		$reviews = $prefs->include_reviews;
		$facts   = $source->facts( $id, $reviews );

		if ( ! $this->guarded( $allow ) || null === $facts ) {
			return null;
		}

		$node = ProductSchema::node( $facts, $url, $reviews )['node'];

		if ( null === $node ) {
			return null;
		}

		try {
			$json = JsonLd::encode( array( $node ) );
		} catch ( InvalidArgumentException | RuntimeException ) {
			return null;
		}

		return array(
			'id'     => $id,
			'markup' => self::SCRIPT_OPEN . $json . self::SCRIPT_CLOSE . "\n",
			'review' => array_key_exists( 'review', $node ),
		);
	}

	/**
	 * The source whose products are of a post type, like source_for(), but each post type and each availability is asked once and followed by guarded(); null when none matches or a guard refused.
	 *
	 * @param string  $post_type The post type.
	 * @param Closure $allow     Answers the literal true while the work may go on.
	 *
	 * @phpstan-param Closure(): mixed $allow
	 */
	private function source_for_routed( string $post_type, Closure $allow ): ?ProductSource {
		foreach ( $this->sources as $source ) {
			$type = $source->post_type();

			if ( ! $this->guarded( $allow ) ) {
				return null;
			}

			if ( $type !== $post_type ) {
				continue;
			}

			$available = $source->is_available();

			if ( ! $this->guarded( $allow ) ) {
				return null;
			}

			if ( $available ) {
				return $source;
			}
		}

		return null;
	}

	/**
	 * Whether the request is the first page of a normal front end view of one post, like is_product_view(), but each conditional is asked on its own and followed by guarded(), the next one only after the guard held.
	 *
	 * @param Closure $allow Answers the literal true while the work may go on.
	 *
	 * @phpstan-param Closure(): mixed $allow
	 */
	private function product_view_routed( Closure $allow ): bool {
		$ajax = wp_doing_ajax();

		if ( ! $this->guarded( $allow ) || $ajax || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}

		$singular = is_singular();

		if ( ! $this->guarded( $allow ) || ! $singular ) {
			return false;
		}

		$feed = is_feed();

		if ( ! $this->guarded( $allow ) || $feed ) {
			return false;
		}

		$embed = is_embed();

		if ( ! $this->guarded( $allow ) || $embed ) {
			return false;
		}

		$robots = is_robots();

		if ( ! $this->guarded( $allow ) || $robots ) {
			return false;
		}

		$trackback = is_trackback();

		if ( ! $this->guarded( $allow ) || $trackback ) {
			return false;
		}

		$preview = is_preview();

		if ( ! $this->guarded( $allow ) || $preview ) {
			return false;
		}

		$search = is_search();

		if ( ! $this->guarded( $allow ) || $search ) {
			return false;
		}

		$not_found = is_404();

		if ( ! $this->guarded( $allow ) || $not_found ) {
			return false;
		}

		$paged = is_paged();

		return $this->guarded( $allow ) && ! $paged;
	}

	/**
	 * The source whose products are of a post type, or null.
	 *
	 * @param string $post_type The post type.
	 */
	private function source_for( string $post_type ): ?ProductSource {
		foreach ( $this->sources as $source ) {
			if ( $source->post_type() === $post_type && $source->is_available() ) {
				return $source;
			}
		}

		return null;
	}

	/**
	 * Whether the request is a BuddyPress virtual route: pending (not told yet), claimed (a community route) or unknown. BuddyPress absent and a native page (idle) are not. It uses the existing read-only
	 * route capture, keeps nothing, and a failure of the capture counts as a virtual route (withheld, never guessed). The shop plugin's own markup and the core filters are not touched by it.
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
	 * Whether the request is the first page of a normal front end view of one post.
	 */
	private function is_product_view(): bool {
		if ( wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}

		return is_singular() && ! ( is_feed() || is_embed() || is_robots() || is_trackback() || is_preview() || is_search() || is_404() || is_paged() );
	}
}
