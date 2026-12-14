<?php
/**
 * The visible breadcrumb of a page: one service behind a shortcode, a dynamic block and a PHP filter (TEC-04).
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Schema;

use Closure;
use MagneroSEO\Domain\Context;
use MagneroSEO\Domain\Diagnostics\Config;
use MagneroSEO\Domain\Diagnostics\Limits;
use MagneroSEO\Domain\Diagnostics\TrailGate;
use MagneroSEO\Domain\Multilingual\Snapshot;
use MagneroSEO\Domain\Text;
use MagneroSEO\Infrastructure\WordPress\ContextFactory;
use MagneroSEO\Infrastructure\WordPress\ObjectFacts;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use WP_Block;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The ONE service of the visible breadcrumb: the shortcode [magnero_breadcrumbs], the dynamic block "magnero-seo/breadcrumbs" and the PHP filter "magnero_seo_breadcrumbs_html" (a
 * theme prints apply_filters( 'magnero_seo_breadcrumbs_html', '', array( 'post' => 12 ) ): the filter answers the HTML, escaped and ready to print, an empty text when this plugin or
 * the module is off, and needs no function of this plugin to exist) all call render(), so they cannot disagree, and render() builds the trail from the same pieces as the
 * breadcrumb of the structured data (SCH-05):
 *
 *  - the ancestors come from PageOptions::ancestors() (the real hierarchy of the content: the parents of a page, the one category of a post and its parents, the archive of a
 *    post type, the parents of a term), the per page choice from PageOptions::choice() (the switch that turns the trail off for BOTH outputs), the items from
 *    Breadcrumb::items(), and the context gate from TrailGate (the trail contexts, page one, the content is public, the site is public, an eligible author). Nothing here
 *    chooses another hierarchy, reads a category the structured data would not, or invents an ancestor.
 *  - where the context is the page being shown it is the main query (ContextFactory, the same description the head makes); where a post is named (the "post" attribute, the
 *    post of a query loop block, an argument) it is that post, described by the same builder, and no global, query or "current post" is switched or restored because none is
 *    touched. A re-entrant call (a label that somehow renders the breadcrumb again) answers nothing.
 *
 * The output: one nav element with an aria-label, an ordered list, every name and the separator escaped as plain text (a bracket is written as a character reference, so no
 * shortcode inside a label can run when the text is filtered later), every address escaped, the last item the page itself as text with aria-current="page" and no link. It prints
 * no style, no script and no JSON-LD (the structured data has its own output, whose graph IDs and final-item address are untouched), makes no request and queries nothing the
 * schema output does not query. It is off by default (the switch of the module's configuration), is never inserted into a theme by the product, and answers an empty text for
 * a context that has no trail: the home page, a search, a 404, a date archive, an author that is not eligible, content that is not public, a page that chose no breadcrumb, a
 * trail the builder refuses, and everything the adapter could not describe.
 */
final class VisibleBreadcrumbs {

	public const SHORTCODE = 'magnero_breadcrumbs';
	public const BLOCK     = 'magnero-seo/breadcrumbs';
	public const FILTER    = 'magnero_seo_breadcrumbs_html';

	/**
	 * How many renders are in progress: a re-entrant one answers nothing.
	 *
	 * @var int
	 */
	private static int $depth = 0;

	/**
	 * Creates the service.
	 *
	 * @param SettingsRepository $settings Site settings.
	 * @param ContextFactory     $contexts The describer of the main query.
	 * @param PageOptions        $options  The reader of the per page choice and of the ancestors of the trail.
	 * @param ObjectSupport      $support  The post types the product manages.
	 * @param Closure            $config   Returns the stored configuration of the diagnostics (a Config), null when it cannot be read.
	 *
	 * @phpstan-param Closure(): (Config|null) $config
	 */
	public function __construct(
		private readonly SettingsRepository $settings,
		private readonly ContextFactory $contexts,
		private readonly PageOptions $options,
		private readonly ObjectSupport $support,
		private readonly Closure $config,
	) {
	}

	/**
	 * Hooks the shortcode, the PHP filter and, on init, the block. Hooking again changes nothing.
	 */
	public function register(): void {
		add_shortcode( self::SHORTCODE, array( $this, 'shortcode' ) );
		add_filter( self::FILTER, array( $this, 'filtered' ), 10, 2 );
		add_action( 'init', array( $this, 'register_block' ) );
	}

	/**
	 * The PHP filter: the HTML of the breadcrumb for the arguments a theme gave (post, home, separator), whatever the first value is.
	 *
	 * @param mixed $html The value the filter started with (unused: the answer is built here).
	 * @param mixed $args The arguments of render().
	 */
	public function filtered( mixed $html = '', mixed $args = array() ): string {
		unset( $html );

		return $this->render( is_array( $args ) ? $args : array() );
	}

	/**
	 * Registers the dynamic block: a server-side render only, shown in the editor through the automatic registration of PHP-only blocks.
	 */
	public function register_block(): void {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}

		register_block_type( self::BLOCK, $this->block_arguments() );
	}

	/**
	 * The arguments of the block type. The API version is the number WordPress reads (3), where the documentation that the static analysis reads names a text, so the arguments are given as plain keys and values.
	 *
	 * @return array<string, mixed>
	 */
	private function block_arguments(): array {
		return array(
			'api_version'     => 3,
			'title'           => __( 'Breadcrumb', 'magnero-seo' ),
			'description'     => __( 'The breadcrumb trail of the page, from the same hierarchy as the structured data. It prints nothing for a page that has no trail.', 'magnero-seo' ),
			'category'        => 'theme',
			'attributes'      => array(
				'homeLabel' => array(
					'type'    => 'string',
					'default' => '',
				),
				'separator' => array(
					'type'    => 'string',
					'default' => '',
				),
				'postId'    => array(
					'type'    => 'integer',
					'default' => 0,
				),
			),
			'uses_context'    => array( 'postId' ),
			'supports'        => array(
				'autoRegister' => true,
				'html'         => false,
			),
			'render_callback' => array( $this, 'block' ),
		);
	}

	/**
	 * The shortcode: [magnero_breadcrumbs post="12" home="Start" separator="/"]; every attribute is optional.
	 *
	 * @param mixed $atts The attributes the author wrote.
	 */
	public function shortcode( mixed $atts = array() ): string {
		$values = shortcode_atts(
			array(
				'post'      => '0',
				'home'      => '',
				'separator' => '',
			),
			is_array( $atts ) ? $atts : array(),
			self::SHORTCODE
		);

		return $this->render(
			array(
				'post'      => (int) $values['post'],
				'home'      => (string) $values['home'],
				'separator' => (string) $values['separator'],
			)
		);
	}

	/**
	 * The render callback of the block.
	 *
	 * @param mixed $attributes The attributes of the block.
	 * @param mixed $content    The saved content (unused: the block is dynamic).
	 * @param mixed $block      The block instance, which carries the post of a query loop.
	 */
	public function block( mixed $attributes = array(), mixed $content = '', mixed $block = null ): string {
		unset( $content );

		$attributes = is_array( $attributes ) ? $attributes : array();
		$post_id    = isset( $attributes['postId'] ) && is_int( $attributes['postId'] ) ? $attributes['postId'] : 0;

		if ( $post_id < 1 && $block instanceof WP_Block && isset( $block->context['postId'] ) ) {
			$post_id = (int) $block->context['postId'];
		}

		return $this->render(
			array(
				'post'      => $post_id,
				'home'      => isset( $attributes['homeLabel'] ) && is_string( $attributes['homeLabel'] ) ? $attributes['homeLabel'] : '',
				'separator' => isset( $attributes['separator'] ) && is_string( $attributes['separator'] ) ? $attributes['separator'] : '',
			)
		);
	}

	/**
	 * The one render: the HTML of the breadcrumb, or an empty text.
	 *
	 * @param array<string, mixed> $args post (a post ID, 0 for the page being shown), home (a label) and separator; a label that is not plain text is not used.
	 */
	public function render( array $args = array() ): string {
		$config = ( $this->config )();

		if ( 0 !== self::$depth || ! $config instanceof Config || ! $config->crumbs ) {
			return '';
		}

		$home      = isset( $args['home'] ) && is_string( $args['home'] ) ? trim( $args['home'] ) : '';
		$separator = isset( $args['separator'] ) && is_string( $args['separator'] ) ? trim( $args['separator'] ) : '';
		$home      = '' !== $home && Config::label_ok( $home, Limits::LABEL_CHARS, false ) ? $home : $config->home;
		$separator = '' !== $separator && Config::label_ok( $separator, Limits::SEPARATOR_CHARS, false ) ? $separator : $config->separator;
		$home      = '' === $home ? __( 'Home', 'magnero-seo' ) : $home;
		$post_id   = isset( $args['post'] ) && is_int( $args['post'] ) ? $args['post'] : 0;

		++self::$depth;

		try {
			$items = $post_id > 0 ? $this->items_of_post( $post_id, $home ) : $this->items_of_page( $home );
		} finally {
			--self::$depth;
		}

		return null === $items ? '' : self::html( $items, $separator );
	}

	/**
	 * The trail of a post as data (the first item uses the label of the site, the last has no address), or null when it has none. It does not look at the switch of the module:
	 * it is how the screen and the tools show what the breadcrumb would be.
	 *
	 * @param int $post_id The post ID.
	 * @return array<int, array{name: string, url: string|null}>|null
	 */
	public function trail_of( int $post_id ): ?array {
		return $this->items_of_post( $post_id, '' );
	}

	/**
	 * The items of the page being shown (the main query).
	 *
	 * @param string $home The label of the first item, empty for the name of the site.
	 * @return array<int, array{name: string, url: string|null}>|null
	 */
	private function items_of_page( string $home ): ?array {
		$settings = $this->settings->get();
		// A trail reads no locale: the unlocalized snapshot is given, so the language is not asked for it.
		$context = $this->contexts->from_main_query( $settings->with_patch( array( 'social_enabled' => false ) ), Snapshot::unlocalized(), true );

		return $this->items( $context, $home, Context::HOME === $context->type && '' === $context->title ? $context->site_title : $context->title );
	}

	/**
	 * The items of a named post: described by the same builder as the head describes a page, without touching the query or the global post.
	 *
	 * @param int    $post_id The post ID.
	 * @param string $home    The label of the first item, empty for the name of the site.
	 * @return array<int, array{name: string, url: string|null}>|null
	 */
	private function items_of_post( int $post_id, string $home ): ?array {
		$post = get_post( $post_id );

		if ( ! $post instanceof WP_Post ) {
			return null;
		}

		// The shared facts, read once: a restricted post (status, password, a community restriction of bbPress) has no trail, and nothing of it (title, address) is read before that.
		$visibility = ObjectFacts::facts( $post );

		if ( $visibility['restricted'] || ! $this->support->supports_post_type( (string) $post->post_type ) ) {
			return null;
		}

		// Only what the trail rests on: the type, the public state, the address of page one and the name. The excerpt, the author and the images of the full builder are not read.
		// The address is the shared one (ObjectFacts::post_url()): it is null for a post that is not published, and a confirmed public closed topic has one.
		$context = new Context(
			type: Context::SINGULAR,
			subtype: (string) $post->post_type,
			object_id: (int) $post->ID,
			title: Text::from_html( (string) $post->post_title ),
			page: 1,
			url: ObjectFacts::post_url( $post ),
			site_title: Text::from_html( (string) get_bloginfo( 'name' ) ),
			locale: get_locale(),
			status: $visibility['status'],
			password_protected: $visibility['protected'],
			site_public: (bool) get_option( 'blog_public' ),
			access_restricted: $visibility['access_restricted'],
			public_status: $visibility['publication'],
		);

		return $this->items( $context, $home, $context->title );
	}

	/**
	 * The items of a context.
	 *
	 * @param Context $context The context.
	 * @param string  $home    The label of the first item.
	 * @param string  $name    The plain name of the page.
	 * @return array<int, array{name: string, url: string|null}>|null
	 */
	private function items( Context $context, string $home, string $name ): ?array {
		$choice = $this->options->choice( $context );

		if ( ! TrailGate::allows( $context, $choice ) ) {
			return null;
		}

		return TrailGate::items( $context, $choice, home_url( '/' ), $this->options->ancestors( $context ), $name, $home );
	}

	/**
	 * The HTML of a trail: every text escaped, the last item as text.
	 *
	 * @param array<int, array{name: string, url: string|null}> $items     The items.
	 * @param string                                            $separator The separator, plain text.
	 */
	private static function html( array $items, string $separator ): string {
		$last = count( $items ) - 1;
		$html = '<nav class="magnero-seo-breadcrumbs" aria-label="' . esc_attr__( 'Breadcrumb', 'magnero-seo' ) . '"><ol>';

		foreach ( $items as $index => $item ) {
			$name = self::text( $item['name'] );

			if ( $index === $last || null === $item['url'] ) {
				$html .= '<li aria-current="page">' . $name . '</li>';

				continue;
			}

			$html .= '<li><a href="' . esc_url( str_replace( array( '[', ']' ), array( '%5B', '%5D' ), $item['url'] ) ) . '">' . $name . '</a><span class="magnero-seo-breadcrumbs__separator" aria-hidden="true"> ' . self::text( $separator ) . ' </span></li>';
		}

		return $html . '</ol></nav>';
	}

	/**
	 * A plain text as HTML: escaped, and a bracket written as a character reference so that no shortcode in it can run when the text is filtered later.
	 *
	 * @param string $value The text.
	 */
	private static function text( string $value ): string {
		return str_replace( array( '[', ']' ), array( '&#91;', '&#93;' ), esc_html( $value ) );
	}
}
