<?php
/**
 * Front end head output.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress;

use MagneroSEO\Domain\CacheSignature;
use MagneroSEO\Domain\Context;
use MagneroSEO\Domain\ImageCatalog;
use MagneroSEO\Domain\Multilingual\CachePart;
use MagneroSEO\Domain\Multilingual\Snapshot;
use MagneroSEO\Domain\Resolution;
use MagneroSEO\Domain\Resolver;
use MagneroSEO\Domain\Robots;
use MagneroSEO\Domain\Settings;
use MagneroSEO\Domain\TagBuilder;
use MagneroSEO\Infrastructure\WordPress\Multilingual\QueryFrame;
use WeakReference;
use WP_Query;

/**
 * Front end output, in two independent halves that the two modules register on their own: the metadata half (the
 * document title, the robots directives through core's single wp_robots tag, the meta description and the canonical
 * link; see register_metadata()) and the social half (the Open Graph and Twitter tags; see register_social()).
 *
 * Everything is derived from one Resolution at a time, shared by both halves (the social images are chosen once, inside
 * it). The Resolution is kept (one entry, in memory, for this PHP request only) and handed out again for as long as
 * nothing it was computed from has changed; see resolution().
 * The callbacks are hooked whatever else is active; each output callback asks should_run() first. While another full
 * SEO plugin is active it answers false, so every callback hands its input back unchanged or prints nothing, and
 * the class never removes the other plugin's hooks. resolution() itself does not ask, so it can still be called
 * directly for diagnostics.
 *
 * A community page (BuddyPress) is described like any other page through the same resolver, but never from a stored object and never through the resolution cache: its context is made by
 * ContextFactory (public only after an anonymous proof, else generic and noindex), it is proven once more right after the resolver ran and again at each output boundary that ran code of other
 * plugins (the wp_robots filters of the metadata half, the escaping of a tag list), and a page that no longer stands is the generic restricted one or releases nothing. metadata_markup() records the identity
 * of the community page it served (community_token()) so that the routed output can suppress BuddyPress's own canonical for that same page only.
 */
final class HeadOutput {

	/**
	 * The one cached resolution and what it was computed from, null when there is none: the query object (weakly,
	 * so the cache never keeps a query alive), the settings object (the settings repository hands out a new one
	 * whenever the stored option changes), the signature of the request inputs, the repository and ID of the SEO
	 * row that was read with the row as it was, and the resolution itself (null for a page Magnero SEO does not describe).
	 *
	 * @var array{query: WeakReference<WP_Query>, settings: Settings, signature: string, repository: MetaRepository|null, object_id: int, meta: array<string, string|bool>, resolution: Resolution|null}|null
	 */
	private ?array $memo = null;

	/**
	 * The language frame (the snapshot and the stored object it was asked for) of the last completed resolution() call: the one a second consumer of the same operation (the schema output) takes
	 * over. Never kept across calls: every resolution() starts by clearing it, and it is only set when the call completes.
	 *
	 * @var QueryFrame|null
	 */
	private ?QueryFrame $frame = null;

	/**
	 * The community (BuddyPress) context of the last completed resolution() call, null when that call was not about a community page: the schema output takes the very same context over (so the graph and the
	 * resolution are about the same proven page) and the output boundaries prove it again (see community_proof()). Never kept across calls.
	 *
	 * @var Context|null
	 */
	private ?Context $community = null;

	/**
	 * The frame identity (an internal text, never output) under which the last metadata_markup() call served a community page, null when it served none. Only the routed output reads it, to suppress BuddyPress's own
	 * canonical for that same community page.
	 *
	 * @var string|null
	 */
	private ?string $served = null;

	/**
	 * Creates the head output.
	 *
	 * @param SettingsRepository $settings  Settings repository.
	 * @param MetaRepository     $post_meta Post meta repository.
	 * @param MetaRepository     $term_meta Term meta repository.
	 * @param ContextFactory     $contexts  Builder of the request context.
	 * @param PluginInspector    $inspector Detector of other SEO plugins.
	 * @param ImageCatalog|null  $images    Media library facts for the social images, null while the social module is off: then no image is looked at or chosen.
	 */
	public function __construct(
		private readonly SettingsRepository $settings,
		private readonly MetaRepository $post_meta,
		private readonly MetaRepository $term_meta,
		private readonly ContextFactory $contexts,
		private readonly PluginInspector $inspector,
		private readonly ?ImageCatalog $images = null,
	) {
	}

	/**
	 * Hooks both halves, metadata first. The modules call the two methods below on their own; this is for a caller
	 * that wants the whole output at once. A callback that is already hooked is not hooked a second time.
	 */
	public function register(): void {
		$this->register_metadata();
		$this->register_social();
	}

	/**
	 * The metadata half: the title (pre_get_document_title, 20), the robots directives (wp_robots, 100) and the
	 * description and canonical tags (wp_head, 2: after core printed the title and robots tag at priority 1, before
	 * core's own canonical at priority 10). Registered before the social half, so at the same priority its tags come
	 * first, as they always did.
	 */
	public function register_metadata(): void {
		add_filter( 'pre_get_document_title', array( $this, 'document_title' ), 20 );
		add_filter( 'wp_robots', array( $this, 'robots' ), 100 );
		add_action( 'wp_head', array( $this, 'print_metadata' ), 2 );
	}

	/**
	 * The social half: the Open Graph and Twitter tags (wp_head, 2). It adds no title, description, robots or
	 * canonical and takes nothing of core's away.
	 */
	public function register_social(): void {
		add_action( 'wp_head', array( $this, 'print_social' ), 2 );
	}

	/**
	 * Whether Magnero SEO owns the head output of this request.
	 */
	public function should_run(): bool {
		global $wp_query;

		if ( is_admin() || ! $wp_query instanceof WP_Query ) {
			return false;
		}

		return $this->inspector->owns_frontend();
	}

	/**
	 * Supplies the document title when nothing earlier did.
	 *
	 * @param mixed $title Title computed so far.
	 */
	public function document_title( mixed $title ): mixed {
		if ( ! is_string( $title ) || '' !== $title || ! $this->should_run() ) {
			return $title;
		}

		$resolution = $this->resolution();
		$context    = $this->community;

		if ( null === $resolution || '' === $resolution->title ) {
			return $title;
		}

		// pre_get_document_title is returned as is by core, so the escaping happens here. The escaping filters are code of other plugins: a community title is released only when the very context of THIS operation
		// (taken at once, never read again from the mutable slot) still stands.
		$escaped = esc_html( $resolution->title );

		return null === $this->community_stands( $context ) ? $title : $escaped;
	}

	/**
	 * Merges Magnero SEO's directives into the wp_robots array.
	 *
	 * @param mixed $robots Directive map passed through the wp_robots filter.
	 */
	public function robots( mixed $robots ): mixed {
		if ( ! is_array( $robots ) || ! $this->should_run() ) {
			return $robots;
		}

		$resolution = $this->resolution();

		return null === $resolution ? $robots : Robots::merge( $robots, $resolution->noindex, $resolution->nofollow );
	}

	/**
	 * Prints the description and canonical tags, then the Open Graph and Twitter tags: both halves in the order they
	 * have when both modules are on. For a direct caller; the modules hook the two halves separately.
	 */
	public function print_tags(): void {
		$this->print_metadata();
		$this->print_social();
	}

	/**
	 * Prints the description and the canonical link of a page Magnero SEO describes. This half owns the canonical link
	 * of such a page: it takes core's rel_canonical off and asks the final wp_robots decision again, so a noindex
	 * page never gets one.
	 */
	public function print_metadata(): void {
		if ( ! $this->should_run() ) {
			return;
		}

		$resolution = $this->resolution();
		$context    = $this->community;

		if ( null === $resolution ) {
			return;
		}

		// Magnero SEO is the only writer of the canonical link on pages it handles (core's is the one hook it owns).
		remove_action( 'wp_head', 'rel_canonical' );

		// Core prints the robots tag from apply_filters('wp_robots'); asking the same filter again returns the
		// directives of every callback that is registered now, whatever its priority, so a restrictive
		// theme/plugin callback that runs after ours still keeps the canonical link away.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- wp_robots is a WordPress core filter; applying it again is intended and the name must not be prefixed.
		$final   = apply_filters( 'wp_robots', array() );
		$noindex = $resolution->noindex || ( is_array( $final ) && Robots::is_noindex( $final ) );
		$markup  = $this->render_list( TagBuilder::metadata( $resolution, $noindex ) );

		// A community page is proven again after the filters of other plugins ran (the wp_robots callbacks, the escaping of the render), against the context of THIS operation; one that no longer stands prints nothing.
		if ( null === $this->community_stands( $context ) ) {
			return;
		}

		echo wp_kses( $markup, \MagneroSEO\Admin\Kses::head() );
	}

	/**
	 * Prints the Open Graph and Twitter tags of a page Magnero SEO describes. It touches neither core's canonical hook nor
	 * the robots filter and prints no description, canonical or robots tag.
	 */
	public function print_social(): void {
		if ( ! $this->should_run() ) {
			return;
		}

		$resolution = $this->resolution();
		$context    = $this->community;

		if ( null === $resolution ) {
			return;
		}

		$markup = $this->render_list( TagBuilder::social( $resolution ) );

		// A community page is proven again after the escaping filters ran, against the context of THIS operation; one that no longer stands prints nothing.
		if ( null === $this->community_stands( $context ) ) {
			return;
		}

		echo wp_kses( $markup, \MagneroSEO\Admin\Kses::head() );
	}

	/**
	 * The description and canonical tags of a page Magnero SEO describes, prepared as HTML and not printed: the routed output (Integration\HeadHooks) prints them itself, after it proved the site it is on. It
	 * follows print_metadata() rule for rule (should_run(), one resolution, the same tag builder and escaping, the same final wp_robots decision) but never takes core's rel_canonical off: the routed output owns the
	 * canonical link of such a page for its own head pass only. Null when no page is handled (not run, or no resolution); otherwise the markup, which may be empty and still means the page is handled. It echoes nothing
	 * and removes no hook. The wp_robots filter is applied again as print_metadata() does, so a callback of any plugin on it may run again and may have effects of its own; no rollback of them is claimed.
	 */
	public function metadata_markup(): ?string {
		// What this call served is written down only when it returns markup.
		$this->served = null;

		if ( ! $this->should_run() ) {
			return null;
		}

		$resolution = $this->resolution();
		// The context of THIS operation, taken at once: the filters below may run another resolution of the same page or of another one, which replaces the shared slot, and a proof must never be made for (or
		// served under) a context that is not the one this resolution was made from.
		$context = $this->community;

		if ( null === $resolution ) {
			return null;
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- wp_robots is a WordPress core filter; applying it again is intended and the name must not be prefixed.
		$final   = apply_filters( 'wp_robots', array() );
		$noindex = $resolution->noindex || ( is_array( $final ) && Robots::is_noindex( $final ) );
		$markup  = $this->render_list( TagBuilder::metadata( $resolution, $noindex ) );

		// A community page is proven again after the filters of other plugins ran (the wp_robots callbacks, the escaping filters of the render), against the context of this operation: a page that no longer stands, or
		// that cannot be proven (an unknown route has no identity), is not handled and releases no markup, so a caller leaves BuddyPress's own canonical alone. A proven one records the identity it was served under.
		$proof = $this->community_stands( $context );

		if ( null === $proof ) {
			$this->served = null;

			return null;
		}

		$this->served = '' === $proof ? null : $proof;

		return $markup;
	}

	/**
	 * The frame identity (an internal text of BuddyPress's route, never to be output, logged or sent out) under which the LAST metadata_markup() call served a community page, or null when that call served none or
	 * returned no markup. It lets the routed output suppress BuddyPress's own canonical for that same community page only; it asks nothing and computes nothing.
	 */
	public function community_token(): ?string {
		return $this->served;
	}

	/**
	 * The community context of the last completed resolution() call, null when it was not about a community page: the very context the resolution was made from, for a second consumer of the same operation (the schema
	 * output) so that its graph and the resolution are about the same proven page. It asks nothing.
	 */
	public function community_context(): ?Context {
		return $this->community;
	}

	/**
	 * Whether a community context still stands at this boundary: the empty text when the operation was not about a community page (no context, nothing to prove), the frame identity when it still stands, null when it
	 * does not (see ContextFactory::community_proof()). The context is the one the caller took from ITS OWN operation right after its resolution: this method never reads the mutable slot of the last resolution, which
	 * code that ran in between (a filter calling resolution() for another page) may have replaced.
	 *
	 * @param Context|null $context The community context of the caller's operation, null when that operation was not about a community page.
	 */
	private function community_stands( ?Context $context ): ?string {
		return null === $context ? '' : $this->contexts->community_proof( $context );
	}

	/**
	 * The Open Graph and Twitter tags of a page Magnero SEO describes, prepared as HTML and not printed (the same tags print_social() prints). Empty when the output does not run or no page is handled. It echoes nothing,
	 * does not apply wp_robots and removes no hook; the resolution and the escaping may still run WordPress filters of other plugins, whose effects are not rolled back.
	 */
	public function social_markup(): string {
		if ( ! $this->should_run() ) {
			return '';
		}

		$resolution = $this->resolution();
		$context    = $this->community;

		if ( null === $resolution ) {
			return '';
		}

		$markup = $this->render_list( TagBuilder::social( $resolution ) );

		// A community page is proven again after the escaping filters ran, against the context of THIS operation (taken at once); one that no longer stands releases nothing.
		return null === $this->community_stands( $context ) ? '' : $markup;
	}

	/**
	 * The resolution of the main query. It is computed once and handed out again until something it depends on
	 * changes: another query object, another state of the same one (flags, queried object, page, search), a
	 * changed settings document, a changed SEO row of the object, a changed locale, site option or permalink
	 * structure, or a post, term, user or meta write (WordPress moves a native generation for each of those, which
	 * ContextFactory::cache_inputs() reads). A read that finds nothing changed costs no database query. Inputs that
	 * cannot be described safely and within bounds (see CacheSignature) are never cached: they are recomputed.
	 */
	public function resolution(): ?Resolution {
		global $wp_query;

		// Every call is a new operation with a new language frame: the one of the last call never outlives it (see language_snapshot()).
		$this->frame     = null;
		$this->community = null;

		if ( ! $wp_query instanceof WP_Query ) {
			return null;
		}

		// The language of the page and the stored object it was asked for are read once here, and this one frame keys the memo, builds the context and is what the schema output takes over.
		$frame       = $this->contexts->language_frame( $wp_query );
		$resolution  = $this->resolve( $wp_query, $frame );
		$this->frame = $frame;

		return $resolution;
	}

	/**
	 * The snapshot of the language of the last completed resolution() call, null when that call had no language layer (not active) or no call has completed (or the last one had no query). It only
	 * hands it back: it asks no provider and computes no resolution, so a second consumer of the same operation (the schema output) sees exactly the language the head was made with.
	 */
	public function language_snapshot(): ?Snapshot {
		return $this->frame?->snapshot;
	}

	/**
	 * The whole frame of the last completed resolution() call (see language_snapshot()): the snapshot and the stored object the language was asked for, so a second context of the same operation is
	 * made from that very object. Null under the same conditions; it asks nothing either.
	 */
	public function language_frame(): ?QueryFrame {
		return $this->frame;
	}

	/**
	 * The cache signature of the request inputs, or null when no result may be kept: while the ACF mapping is on, or when the language of the page could not be settled (an unresolved
	 * answer). Without a language part the signature is exactly the one of the inputs; with one, the token of the part is one more input, so a result made for one language (or one identity of
	 * it) is never handed out for another. Pure.
	 *
	 * @param array<string, mixed> $inputs     The request inputs (see ContextFactory::cache_inputs()).
	 * @param CachePart|null       $part       The language part of the snapshot, null for none (no language layer).
	 * @param bool                 $acf_active Whether the ACF mapping is on.
	 */
	public static function signature_of( array $inputs, ?CachePart $part, bool $acf_active ): ?string {
		if ( $acf_active || ( null !== $part && ! $part->cacheable ) ) {
			return null;
		}

		return CacheSignature::of( null === $part ? $inputs : $inputs + array( 'language' => $part->token ) );
	}

	/**
	 * The resolution of the main query under one language frame.
	 *
	 * @param WP_Query        $wp_query The main query.
	 * @param QueryFrame|null $frame    The frame of this operation, null when no language layer is active.
	 */
	private function resolve( WP_Query $wp_query, ?QueryFrame $frame ): ?Resolution {
		$settings = $this->settings->get();

		// While the ACF mapping is on, a resolution may hold the text of a field of the page. Nothing in the signature sees such a value change (ACF keeps it in its own
		// rows and caches), so the memo is neither used nor filled: every call asks the reader again, which is the only way the page can never be served a value
		// of its own old cache. The cost is the reads of the reader for a mapped, public page; a page without a mapping for its type reads nothing.
		$signature = self::signature_of( $this->contexts->cache_inputs( $wp_query ), $frame?->snapshot->part(), $settings->acf_active() );

		$memo = null === $signature ? null : $this->valid_memo( $wp_query, $settings, $signature );

		if ( null !== $memo ) {
			return $memo['resolution'];
		}

		$context    = $this->contexts->from_main_query( $settings, null, true, $frame );
		$repository = match ( $context->type ) {
			Context::SINGULAR => $this->post_meta,
			Context::TERM => $this->term_meta,
			default => null,
		};

		// Content that is not public has none of its Magnero SEO data used, so its document is not even read: the memo keeps
		// no row to compare either, and a change of the status or the password moves the native post generation anyway.
		if ( $context->is_restricted() ) {
			$repository = null;
		}

		$meta       = null === $repository ? array() : $repository->get( $context->object_id );
		$resolution = Context::OTHER === $context->type ? null : ( new Resolver() )->resolve( $context, $settings, $meta, $this->images );

		if ( Context::COMMUNITY === $context->type ) {
			// The resolver ran code that is not ours (the media library of the social image): a public page is proven once more before its text is handed out, and a page that is no longer proven is the generic
			// restricted one (no title, summary or address, noindex and nofollow). The generic context of a page never stands for a proof, so its output never claims BuddyPress's canonical.
			if ( ! $context->is_restricted() && null === $this->contexts->community_proof( $context ) ) {
				$context    = new Context(
					type: Context::COMMUNITY,
					subtype: Context::COMMUNITY_RESTRICTED,
					site_title: $context->site_title,
					locale: $context->locale,
					status: 'private',
					site_public: $context->site_public,
					access_restricted: true,
				);
				$resolution = ( new Resolver() )->resolve( $context, $settings, array(), $this->images );
			}

			$this->community = $context;
		}

		// A community page is never kept: the identity of its privacy, text and address is not a scalar of the signature (belt and braces: its signature is already null).
		$this->memo = null === $signature || null !== $this->community ? null : array(
			'query'      => WeakReference::create( $wp_query ),
			'settings'   => $settings,
			'signature'  => $signature,
			'repository' => $repository,
			'object_id'  => $context->object_id,
			'meta'       => $meta,
			'resolution' => $resolution,
		);

		return $resolution;
	}

	/**
	 * The cache entry, when it was computed for this very query object, settings document and request inputs and
	 * the SEO row it read is still what is stored.
	 *
	 * The row is compared on top of the signature because the product's own raw SQL writers (the migration's
	 * compare-and-swap) refresh only the meta object cache and move no native generation. Reading it is an object
	 * cache read, so it adds no database query while the row is unchanged.
	 *
	 * @param WP_Query $query     The main query.
	 * @param Settings $settings  The current settings.
	 * @param string   $signature Signature of the current request inputs.
	 * @return array{query: WeakReference<WP_Query>, settings: Settings, signature: string, repository: MetaRepository|null, object_id: int, meta: array<string, string|bool>, resolution: Resolution|null}|null
	 */
	private function valid_memo( WP_Query $query, Settings $settings, string $signature ): ?array {
		$memo = $this->memo;

		if ( null === $memo || $memo['query']->get() !== $query || $memo['settings'] !== $settings || $memo['signature'] !== $signature ) {
			return null;
		}

		if ( null !== $memo['repository'] && $memo['repository']->get( $memo['object_id'] ) !== $memo['meta'] ) {
			return null;
		}

		return $memo;
	}

	/**
	 * Renders a tag list to one HTML string, one rendered tag after the other (the legacy printers echo it only after the proof of a community page).
	 *
	 * @param array<int, array{tag: string, attrs: array<string, string>, url: string|null}> $tags Tag entries from the tag builder.
	 */
	private function render_list( array $tags ): string {
		$html = '';

		foreach ( $tags as $tag ) {
			$html .= $this->render( $tag );
		}

		return $html;
	}

	/**
	 * Renders one tag entry as HTML, escaping every value.
	 *
	 * @param array{tag: string, attrs: array<string, string>, url: string|null} $tag Tag entry from the tag builder.
	 */
	private function render( array $tag ): string {
		if ( ! in_array( $tag['tag'], array( 'meta', 'link' ), true ) ) {
			return '';
		}

		$html = '<' . $tag['tag'];

		foreach ( $tag['attrs'] as $name => $value ) {
			if ( ! in_array( $name, array( 'name', 'property', 'content', 'rel', 'href' ), true ) ) {
				return '';
			}

			$escaped = $tag['url'] === $name ? esc_url( $value ) : esc_attr( $value );

			if ( '' === $escaped ) {
				return '';
			}

			$html .= ' ' . $name . '="' . $escaped . '"';
		}

		return $html . " />\n";
	}
}
