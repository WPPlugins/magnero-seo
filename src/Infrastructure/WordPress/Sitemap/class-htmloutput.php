<?php
/**
 * The HTML sitemap of a visitor: the "magneroseo_sitemap" shortcode over the shared sitemap sources.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Sitemap;

use Closure;
use Exception;
use Generator;
use InvalidArgumentException;
use Iterator;
use IteratorAggregate;
use MagneroSEO\Domain\Settings;
use MagneroSEO\Domain\Sitemap\HtmlCursor;
use MagneroSEO\Domain\Sitemap\HtmlPage;
use MagneroSEO\Domain\Sitemap\Source;
use MagneroSEO\Domain\Url;
use MagneroSEO\Infrastructure\WordPress\Multilingual\LanguageService;
use MagneroSEO\Infrastructure\WordPress\Multilingual\OperationFrame;
use MagneroSEO\Infrastructure\WordPress\ObjectFacts;
use MagneroSEO\Infrastructure\WordPress\PluginInspector;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use RuntimeException;
use Throwable;
use Traversable;
use WP_Post;
use WP_Post_Type;
use WP_Taxonomy;

/**
 * Turns the shortcode [magneroseo_sitemap] into a list of public links for a visitor, read from the very sources and the very policy
 * the XML sitemap uses (post types, then taxonomies, then the opt-in authors; the factory is Bootstrap's), so that a page can
 * only list what the XML would. It is the WordPress side of the pure HtmlPage and HtmlCursor: it collects the WordPress facts
 * (the request, the settings, the current page, the registered headings, the translations), decides nothing about
 * eligibility and writes nothing.
 *
 * The shortcode. Attributes (all optional, exact text, never repaired): source="all" (every source) or one exact source key
 * ("posts:post", "posts:page", "taxonomies:category", "users", any registered "posts:{type}" or "taxonomies:{taxonomy}"),
 * per_page="100" (a canonical decimal, 1 to 200) and instance="main" (a lower case ASCII letter, then lower case letters,
 * digits, underscores or hyphens, 1 to 32 characters). An attribute that is not valid gives the fixed unavailable message and no
 * work. A normal core Shortcode block hosts it; a dedicated block or inserter, a stylesheet and a script are not part of this
 * class. The callback returns the markup and prints nothing.
 *
 * Several maps on one page. Each map needs its own explicit instance name: the name builds the id of its markup and the name of
 * its cursor variable ("magneroseo_map_{instance}"), so two maps with different names page independently and the links of one keep
 * the cursor of the other (only well formed cursors of other maps are kept, at most eight, and nothing else of the request is
 * copied into a link). Nothing makes names unique: two maps with the same name share one cursor and one id, which is a mistake of
 * the page and is not detected.
 *
 * Where it renders. Only on the singular page the visitor is on: a front end request (not admin, ajax, cron, REST, XML-RPC, a
 * feed, an embed, a preview or a customizer preview) of a published, password free post of a viewable type that is the queried
 * object of the main query; every other place gets an empty text before the settings are read. The links of the pager point at
 * the permalink of that post (never at the host header, the request URI or an address taken from the request) and carry the
 * query variable of the map, so they leave the page, its canonical address, the main query and the global post as they are; the
 * WordPress "page" and "paged" variables are not used.
 *
 * Ownership. The tag is registered only when nothing else has it (a handler of another plugin is never replaced), and register()
 * can be called again without changing anything. The registration is made at boot even while the sitemap is off, as a plain entry
 * of the shortcode table, so that the literal shortcode is never shown to a visitor; the callback then answers an empty text before
 * it makes a source, a query or a label. It answers the same empty text on a private site and while another full SEO plugin owns
 * the front end: the same three conditions as the XML sitemap's ownership (the sitemap switch, the privacy of the site, the
 * inspector), read at every call (nothing of the settings is kept).
 *
 * What it reads. The factory gives the sources of the settings of the request with the images switched off in a local copy (the
 * stored settings are never changed), each one holding the observer of the labels of the page; a selected source is chosen before
 * any of them is read, and a source that is not selected is never asked for a row. A batch is at most 100 rows, a page at most 1,000
 * rows and 32 source calls, the labels are the ones the sources hand over for the entries they return (no second read), and the
 * markup is bounded (see HtmlPage). With a language service (the optional last argument) one OperationFrame is captured for each render, after
 * every gate, the attributes and the cursor and immediately before the sources are made, and the same frame is the third argument of the factory
 * (an inactive frame too); a frame whose reads disagreed is the unavailable message and no source is made, and a language that changes while the
 * page is read is a failure of a source, so never a partial list. Nothing is kept between renders (there is no cache here), and the next render
 * captures its own frame. A failure of a source, of a callback of WordPress or of the page makes the fixed unavailable
 * message, never a partial list, a message, a query or any input.
 *
 * What it does not do: it writes no option, meta, transient, file, cron event or rewrite rule, makes no HTTP request, sets no header,
 * and changes no hook, global or cache beyond what the sources restore themselves. It does not cache: every view of the page reads
 * the sources again, within the bounds above. A cursor is untrusted navigation: it carries no right and no snapshot of the store.
 *
 * The routed render (the optional last constructor argument, an OperationGuard, and render_routed()). With a guard every explicit boundary of a render is a proof of the guard, before and after it: each question of
 * WordPress about the request and the host post, the settings, the privacy of the site, the inspector, the permalink, the texts, the attributes, the query, the language frame, the headings, the factory and every advance
 * of what it returned, and the key and every batch of each source (GuardedSource). A proof that fails stops the NEXT explicit call with the fixed RuntimeException of the guard (a source or a callback that catches Exception, as the page walk does, may turn it into the unavailable message, and
 * render_routed() turns it into the empty text); nothing is rolled back and what happens inside one
 * call is not seen. The markup is the very one of render(): render_routed() runs the same render through a fresh scoped instance that carries the guard, and without a guard (the constructors of today) nothing of this
 * exists and every path is what it was. No output of anyone else is buffered or erased.
 */
final class HtmlOutput {

	/**
	 * The tag of the shortcode.
	 */
	public const TAG = 'magneroseo_sitemap';

	/**
	 * Whether a render is running, so that a source or label callback that renders content again cannot start a second one.
	 *
	 * @var bool
	 */
	private bool $busy = false;

	/**
	 * Whether render_routed() is running, so that a callback it reaches that routes a render again cannot start a second operation.
	 *
	 * @var bool
	 */
	private bool $routing = false;

	/**
	 * Creates the output. Nothing is read, hooked or called here, and the source factory is not called.
	 *
	 * @param SettingsRepository   $settings  Settings repository.
	 * @param PluginInspector      $inspector Detector of other SEO plugins.
	 * @param Closure              $factory   Called with the Settings of the request and the observer of the labels, only when a map is rendered: gives the sources (iterable of Source) in the order of the XML sitemap. With a language service it is called with a third argument, the OperationFrame of the render (a closure that takes fewer arguments ignores it); without one, with the two arguments, as always.
	 * @param LanguageService|null $language  The multilingual layer, null for none: then nothing is asked of it and the page is exactly what it always was. With it, one OperationFrame is captured for each render that reaches the sources (after the request gates, the ownership, the permalink, the attributes and the cursor, immediately before the sources are made), and the same frame is given to the factory, so every source of the page reads in the language the render started with.
	 * @param OperationGuard|null  $guard     The proof of a routed render, null for none: then nothing is proved and every path is what it always was. With it, every explicit boundary of a render is proved before and after (see the class) and the sources are read through GuardedSource objects.
	 */
	public function __construct(
		private readonly SettingsRepository $settings,
		private readonly PluginInspector $inspector,
		private readonly Closure $factory,
		private readonly ?LanguageService $language = null,
		private readonly ?OperationGuard $guard = null,
	) {
	}

	/**
	 * Reserves the tag of the shortcode, unless something else already holds it (a handler of another plugin is left as it is, and
	 * so is a registration that was already made). It touches no hook and makes no query.
	 */
	public function register(): void {
		if ( shortcode_exists( self::TAG ) ) {
			return;
		}

		add_shortcode( self::TAG, array( $this, 'render' ) );
	}

	/**
	 * The callback of the shortcode: the markup of one page of the map, or an empty text where the map is not shown.
	 *
	 * @param mixed $atts    The attributes the shortcode parser gave (strings), or anything else when called by hand.
	 * @param mixed $content The enclosed content, never used.
	 * @param mixed $tag     The tag, never used.
	 */
	public function render( mixed $atts = array(), mixed $content = null, mixed $tag = '' ): string {
		unset( $content, $tag );

		if ( $this->busy ) {
			return '';
		}

		$this->busy = true;

		try {
			return $this->build( $atts );
		} finally {
			$this->busy = false;
		}
	}

	/**
	 * The markup of render(), inside the routed operation of the closure: the same render runs through a fresh instance of this class (the same settings, inspector, factory and language) that carries an
	 * OperationGuard, so every explicit boundary of it (see the class) is proved by $allow, before and after, and the result is proved once more before it is handed on.
	 *
	 * The first thing done is the latch of this instance: a callback that reaches render_routed() of the same instance again gets the empty text. $allow gives the literal true while the render may go on; any other
	 * answer, a throw, and every answer after the first one that was not true (the render stays refused once it was) stop it, and the answer is the empty text, never markup that was built after the loss and never a
	 * message. Any Throwable of the operation (the control refusal, a failure of a source, an Error) is caught here at the outer boundary and is the empty text; the unguarded render() and the wrappers keep the errors of
	 * what they call unchanged. The latch is released when the call returns, so the next render is judged on its own. Nothing of anyone else's output is buffered or erased, and a guard
	 * this instance was constructed with is not the guard of the operation: the operation has its own.
	 *
	 * @param mixed   $atts  The attributes the shortcode parser gave (strings), or anything else when called by hand.
	 * @param Closure $allow Called without arguments at every boundary of the render; it must give the literal true for the render to go on.
	 */
	public function render_routed( mixed $atts, Closure $allow ): string {
		if ( $this->routing ) {
			return '';
		}

		$this->routing = true;

		try {
			$guard  = new OperationGuard( self::sealed( $allow ) );
			$scoped = new self( $this->settings, $this->inspector, $this->factory, $this->language, $guard );
			$html   = $scoped->render( $atts );

			$guard->check();

			return $html;
		} catch ( Throwable ) {
			return '';
		} finally {
			$this->routing = false;
		}
	}

	/**
	 * The question of an operation that stays refused: once the closure of the caller gave anything but the literal true, or threw, every later question is refused without asking it again.
	 *
	 * @param Closure $allow The closure of the caller.
	 */
	private static function sealed( Closure $allow ): Closure {
		$lost = false;

		return static function () use ( $allow, &$lost ): bool {
			if ( $lost ) {
				return false;
			}

			try {
				$lost = true !== $allow();
			} catch ( Throwable ) {
				$lost = true;
			}

			return ! $lost;
		};
	}

	/**
	 * Makes one explicit call: directly without a guard, between its two proofs with one.
	 *
	 * @template T
	 * @param Closure $call The call.
	 * @return T What the call gave.
	 * @throws RuntimeException With the fixed text of the guard when a proof fails.
	 *
	 * @phpstan-param Closure(): T $call
	 */
	private function read( Closure $call ): mixed {
		return null === $this->guard ? $call() : $this->guard->run( $call );
	}

	/**
	 * The values of what a factory gave, for a guarded render: a list is read as it is (no code runs), an iterator or an aggregate is advanced through the guard, every step of it (the rewind, the validity, the
	 * current value and the advance), because that is the factory's own code resuming.
	 *
	 * @param iterable       $found The result of the factory.
	 * @param OperationGuard $guard The proof of the operation.
	 * @return Generator<int, mixed, mixed, void>
	 * @throws InvalidArgumentException When the result cannot be iterated.
	 *
	 * @phpstan-param iterable<mixed> $found
	 */
	private static function advance( iterable $found, OperationGuard $guard ): Generator {
		$iterator = $found;
		$depth    = 0;

		while ( $iterator instanceof IteratorAggregate ) {
			++$depth;

			if ( $depth > 8 ) {
				$error = new InvalidArgumentException( 'The sitemap sources must be iterable.' );

				throw $error;
			}

			$aggregate = $iterator;
			$iterator  = $guard->run( static fn(): Traversable => $aggregate->getIterator() );
		}

		if ( is_array( $iterator ) ) {
			foreach ( $iterator as $value ) {
				yield $value;
			}

			return;
		}

		if ( ! $iterator instanceof Iterator ) {
			$error = new InvalidArgumentException( 'The sitemap sources must be iterable.' );

			throw $error;
		}

		$guard->run(
			static function () use ( $iterator ): void {
				$iterator->rewind();
			}
		);

		while ( true === $guard->run( static fn(): bool => $iterator->valid() ) ) {
			yield $guard->run( static fn(): mixed => $iterator->current() );

			$guard->run(
				static function () use ( $iterator ): void {
					$iterator->next();
				}
			);
		}
	}

	/**
	 * The page: the cheap request checks first, then the ownership, the attributes and the cursor (all before a source is made),
	 * then the sources and the walk.
	 *
	 * @param mixed $atts The attributes of the shortcode.
	 */
	private function build( mixed $atts ): string {
		$post = $this->host();

		if ( ! $post instanceof WP_Post ) {
			return '';
		}

		$settings = $this->read( fn(): Settings => $this->settings->get() );

		if ( ! $settings->sitemap_enabled() || ! (bool) $this->read( static fn(): mixed => get_option( 'blog_public' ) ) || ! $this->read( fn(): bool => $this->inspector->owns_frontend() ) ) {
			return '';
		}

		$base = $this->read( static fn(): mixed => get_permalink( $post ) );

		if ( ! is_string( $base ) || Url::sanitize( $base ) !== $base ) {
			return '';
		}

		$texts  = $this->texts();
		$page   = new HtmlPage();
		$given  = $this->read(
			static fn(): array => shortcode_atts(
				array(
					'source'   => HtmlCursor::ALL,
					'per_page' => (string) HtmlCursor::DEFAULT_PER_PAGE,
					'instance' => HtmlCursor::DEFAULT_INSTANCE,
				),
				is_array( $atts ) ? $atts : array()
			)
		);
		$wanted = HtmlCursor::attributes( $given );

		if ( null === $wanted ) {
			$page->reject( HtmlPage::STATE_UNAVAILABLE );

			return $page->html( '', '', array(), array(), $texts );
		}

		$instance = $wanted['instance'];
		$query    = $this->read( static fn(): array => self::query() );
		$others   = HtmlCursor::others( $query, $instance );
		$key      = HtmlCursor::query_key( $instance );
		$cursor   = null;

		if ( array_key_exists( $key, $query ) ) {
			$cursor = HtmlCursor::shaped( $query[ $key ] );

			if ( null === $cursor || ( HtmlCursor::ALL !== $wanted['source'] && $cursor->source !== $wanted['source'] ) ) {
				$page->reject( HtmlPage::STATE_INVALID, true );

				return $page->html( $instance, $base, $others, array(), $texts );
			}
		}

		// The language of the render is read once, only now that every gate, the attributes and the cursor are judged (none of them asks the layer), and the same frame goes to every source of the page. A
		// frame whose reads disagreed, or a capture that failed, is the unavailable message and no source is made.
		$frame    = null;
		$language = $this->language;

		if ( null !== $language ) {
			try {
				$frame = $this->read( static fn(): OperationFrame => OperationFrame::capture( $language ) );
			} catch ( Exception ) {
				$frame = null;
			}

			if ( null === $frame || OperationFrame::UNSTABLE === $frame->kind ) {
				$page->reject( HtmlPage::STATE_UNAVAILABLE );

				return $page->html( $instance, $base, $others, array(), $texts );
			}
		}

		$sources = $this->sources( $wanted['source'], $page, $settings, $frame );

		if ( null === $sources ) {
			$page->reject( HtmlPage::STATE_UNAVAILABLE );

			return $page->html( $instance, $base, $others, array(), $texts );
		}

		$page->collect( $sources, $wanted['per_page'], $cursor );

		$headings = array();

		foreach ( $page->groups() as $group ) {
			$headings[ $group['source'] ] = $this->heading( $group['source'] );
		}

		return $page->html( $instance, $base, $others, $headings, $texts );
	}

	/**
	 * The post the map is shown on: the queried object of the main query of a front end request, when it is a published,
	 * password free post of a viewable type (a bbPress closed topic of a public forum counts as published, and a bbPress
	 * object that an anonymous visitor may not read does not: see ObjectFacts::visibility()); null for every other place (nothing is read for it, no setting included).
	 */
	private function host(): ?WP_Post {
		// With a guard each WordPress question is its own proved call (the short circuit of the questions is the one it always was).
		if ( $this->read( static fn(): bool => is_admin() ) || $this->read( static fn(): bool => wp_doing_ajax() ) || $this->read( static fn(): bool => wp_doing_cron() ) || $this->read( static fn(): bool => wp_is_rest_endpoint() ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
			return null;
		}

		if ( $this->read( static fn(): bool => is_feed() ) || $this->read( static fn(): bool => is_embed() ) || $this->read( static fn(): bool => is_preview() ) || $this->read( static fn(): bool => is_customize_preview() ) || ! $this->read( static fn(): bool => is_singular() ) ) {
			return null;
		}

		$post = $this->read( static fn(): mixed => get_queried_object() );

		if ( ! $post instanceof WP_Post ) {
			return null;
		}

		// Published (or a bbPress closed topic whose status is confirmed public, see ObjectFacts::facts()), password free and of a viewable type, then the shared
		// eligibility on top: a bbPress object that an anonymous visitor may not read is no host either.
		if ( 'publish' !== $this->read( static fn(): mixed => get_post_status( $post ) ) && ! $this->read( static fn(): bool => ObjectFacts::facts( $post )['publication'] ) ) {
			return null;
		}

		if ( '' !== (string) $post->post_password || ! $this->read( static fn(): bool => is_post_type_viewable( $post->post_type ) ) || $this->read( static fn(): bool => ObjectFacts::visibility( $post )['restricted'] ) ) {
			return null;
		}

		return $post;
	}

	/**
	 * The query variables of the request as given, for the cursors only: every value is judged by HtmlCursor on its exact shape and
	 * nothing is stored, printed or put into a link except the tokens that pass.
	 *
	 * @return array<array-key, mixed>
	 */
	private static function query(): array {
		$query = map_deep( wp_unslash( $_GET ), 'sanitize_text_field' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation: nothing is changed; every value is then read as a cursor on its exact shape (HtmlCursor).

		return is_array( $query ) ? $query : array();
	}

	/**
	 * The sources of the map: the factory's, with the images switched off in a local copy of the settings, in the order of the XML
	 * sitemap, chosen BEFORE any of them is read. Null when the factory fails or gives something that is not a list of sources, or
	 * there are more than 50.
	 *
	 * @param string              $selected The source attribute: "all" or one key.
	 * @param HtmlPage            $page     The page whose observer of the labels the sources get.
	 * @param Settings            $settings The settings of the request.
	 * @param OperationFrame|null $frame    The language of the render: given to the factory as its third argument when there is one (an inactive frame too), and nothing is added to the call without it.
	 * @return Source[]|null
	 */
	private function sources( string $selected, HtmlPage $page, Settings $settings, ?OperationFrame $frame ): ?array {
		$arguments = array( $settings->with_patch( array( 'sitemap_images' => false ) ), $page->collector() );

		if ( null !== $frame ) {
			$arguments[] = $frame;
		}

		try {
			$found = $this->read( fn(): mixed => ( $this->factory )( ...$arguments ) );
		} catch ( Exception ) {
			return null;
		}

		if ( ! is_iterable( $found ) ) {
			return null;
		}

		$sources = array();
		$seen    = 0;
		$guard   = $this->guard;

		try {
			// With a guard the advance of what the factory gave is guarded too (its own code resumes there) and every source is seen through a GuardedSource, so its key and its batches are proved from here on.
			foreach ( null === $guard ? $found : self::advance( $found, $guard ) as $source ) {
				++$seen;

				if ( ! $source instanceof Source || $seen > HtmlPage::MAX_SOURCES ) {
					return null;
				}

				if ( null !== $guard ) {
					$source = new GuardedSource( $source, $guard );
				}

				if ( HtmlCursor::ALL === $selected ) {
					$sources[] = $source;
				} elseif ( $source->key() === $selected ) {
					return array( $source );
				}
			}
		} catch ( Exception ) {
			return null;
		}

		return $sources;
	}

	/**
	 * The heading of a source on the page: the plural name of the post type or taxonomy as registered (translated by its own
	 * registration), "Authors" for the users; empty when the registration is gone (the page then shows the key).
	 *
	 * @param string $key The source key.
	 */
	private function heading( string $key ): string {
		if ( 'users' === $key ) {
			return $this->read( static fn(): string => __( 'Authors', 'magnero-seo' ) );
		}

		if ( str_starts_with( $key, 'posts:' ) ) {
			$type = $this->read( static fn(): mixed => get_post_type_object( substr( $key, 6 ) ) );

			return $type instanceof WP_Post_Type ? (string) ( $type->labels->name ?? '' ) : '';
		}

		$taxonomy = $this->read( static fn(): mixed => get_taxonomy( substr( $key, 11 ) ) );

		return $taxonomy instanceof WP_Taxonomy ? (string) ( $taxonomy->labels->name ?? '' ) : '';
	}

	/**
	 * The messages of the page, translated. With a guard each translation is its own proved call (a translation filter can move the context at the first one, and the later ones must not run then); the texts
	 * and their order are the same.
	 *
	 * @return array<string, string>
	 */
	private function texts(): array {
		return array(
			'label'       => $this->read( static fn(): string => __( 'Site map', 'magnero-seo' ) ),
			'pager'       => $this->read( static fn(): string => __( 'Site map pages', 'magnero-seo' ) ),
			'first'       => $this->read( static fn(): string => __( 'Back to the first links', 'magnero-seo' ) ),
			'next'        => $this->read( static fn(): string => __( 'Next links', 'magnero-seo' ) ),
			'more'        => $this->read( static fn(): string => __( 'More links are available.', 'magnero-seo' ) ),
			'empty'       => $this->read( static fn(): string => __( 'There are no pages to list here.', 'magnero-seo' ) ),
			'invalid'     => $this->read( static fn(): string => __( 'This part of the site map could not be found.', 'magnero-seo' ) ),
			'unavailable' => $this->read( static fn(): string => __( 'The site map is temporarily unavailable.', 'magnero-seo' ) ),
		);
	}
}
