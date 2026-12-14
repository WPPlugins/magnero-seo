<?php
/**
 * Bridge between Magnero SEO's head output and the official AMP plugin.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Compatibility;

use MagneroSEO\Domain\Robots;
use MagneroSEO\Domain\Settings;
use MagneroSEO\Domain\TagBuilder;
use MagneroSEO\Infrastructure\WordPress\HeadOutput;
use MagneroSEO\Infrastructure\WordPress\SchemaHeadOutput;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use Throwable;
use WP_Post;
use WP_Query;

/**
 * Lets the three head modules (metadata, social, schema) work on the pages of the official AMP plugin, and nothing else.
 *
 * Without the plugin (no amp_is_request()) the class does almost nothing: register() leaves one harmless preparation callback: on "plugins_loaded" when that
 * action has not started yet, or on "wp" at priority 19 when it has started (did_action() counts a started action, not an ended one, so the API may
 * still be defined later inside it) and "wp" has not. The plugin may load after Magnero SEO, as a site-active plugin does under a network-active
 * one. The callback only asks function_exists(); when the API is still absent after it, no further hook is added and nothing is probed, read or loaded. With the API (at register() or at that preparation),
 * one callback is hooked to "wp" (priority 20, after the main query exists; or runs now when "wp" is already done) that asks
 * amp_is_request() once, and only a request that is an AMP page of a normal front end view gets the three callbacks below. The plugin's API is never
 * asked before the main query is ready, and never in an admin, REST, ajax, feed, embed, robots, trackback, preview, search or not found request.
 *
 * Modern (transitional and standard) AMP pages are rendered by the theme's own wp_head, which the modules already print into, so the bridge adds
 * no second writer there. The Reader templates do not call wp_head; they call amp_post_template_head and filter their data with
 * amp_post_template_data, and the bridge uses exactly those two:
 *
 *  - the data filter gives the plugin's own title tag the resolution's plain title (the plugin escapes it once) and its own canonical link the
 *    canonical URL of the resolution, only for the post of the main query and only when the resolution has an indexable canonical; otherwise the
 *    plugin's own values stay. The bridge prints no canonical, no title and no robots tag and takes no callback of the plugin away;
 *  - the head action prints the description (metadata module), the social tags (social module) and the schema script (schema module), each
 *    only while its own switch is on, so one module works while another is off.
 *
 * The plugin's default structured data (amp_schemaorg_metadata) is replaced by an empty array while the schema module is on and Magnero SEO owns the
 * head, so a private or noindex page never gets the plugin's fallback; in every other case the value passes through untouched.
 *
 * Every callback decides again from the live state (the AMP request, the head ownership of HeadOutput::should_run() and the module's switch of the
 * current settings); nothing decided at boot is kept. The constructor reads and hooks nothing.
 *
 * Limit: the AMP plugin captures the result of amp_schemaorg_metadata once, at template_redirect, before its output buffering. The callbacks are live
 * only for the moment they are asked; a switch that changes after that capture in the same response does not take back what the plugin captured. The
 * real vendor buffering and DOM stage and the whole switch transition are not proved by the unit stand-ins and are open for acceptance.
 */
final class AmpBridge {

	private const PRIORITY = 20;

	/**
	 * Priority of the one "plugins_loaded" preparation: after every other callback, so a plugin that defines its API there is seen too.
	 */
	private const LATE_PRIORITY = PHP_INT_MAX;

	/**
	 * Longest piece of the AMP plugin's version kept in the request token.
	 */
	private const VERSION_BYTES = 32;

	/**
	 * Whether register() already did its work, so that calling it again changes nothing.
	 *
	 * @var bool
	 */
	private bool $registered = false;

	/**
	 * Whether the detection was hooked to "wp" (or run), so that no path hooks it twice.
	 *
	 * @var bool
	 */
	private bool $armed = false;

	/**
	 * Whether the AMP callbacks were hooked for this request.
	 *
	 * @var bool
	 */
	private bool $attached = false;

	/**
	 * Creates the bridge.
	 *
	 * @param SettingsRepository $settings Settings repository, read again by every callback.
	 * @param HeadOutput         $head     The shared head output: the resolution, the ownership decision and the social tags.
	 * @param SchemaHeadOutput   $schema   The schema output, which prints the script and decides its own graph.
	 */
	public function __construct(
		private readonly SettingsRepository $settings,
		private readonly HeadOutput $head,
		private readonly SchemaHeadOutput $schema,
	) {
	}

	/**
	 * Hooks the detection. When the AMP plugin's API exists already, "wp" is hooked at once (or the detection runs now when "wp" is done). When it does
	 * not exist yet (a network-active Magnero SEO boots before a site-active AMP plugin, or any later loaded API), one preparation callback is hooked
	 * to "plugins_loaded" when that action has not started. When it has started (did_action() is above zero: started, not necessarily ended), the
	 * preparation runs now and, while the API is still absent and "wp" has not started, the same callback is hooked once to "wp" at priority 19, so an
	 * API defined later inside "plugins_loaded" is still seen. Calling it again changes nothing.
	 */
	public function register(): void {
		if ( $this->registered ) {
			return;
		}

		$this->registered = true;

		if ( function_exists( 'amp_is_request' ) ) {
			$this->arm();

			return;
		}

		if ( did_action( 'plugins_loaded' ) > 0 ) {
			$this->prepare();

			// "plugins_loaded" may still be running and define the API later in it; one more look just before the detection of "wp" costs nothing and never asks the API.
			if ( ! $this->armed && 0 === did_action( 'wp' ) ) {
				add_action( 'wp', array( $this, 'prepare' ), self::PRIORITY - 1 );
			}

			return;
		}

		add_action( 'plugins_loaded', array( $this, 'prepare' ), self::LATE_PRIORITY );
	}

	/**
	 * Late preparation: asks only whether the plugin's API exists now and, when it does, hooks the detection once. It never asks the API itself. Without
	 * the API it adds nothing, so the one deferred callback register() left (on "plugins_loaded" or on "wp" at priority 19, depending on the path) is the only trace of an absent plugin.
	 */
	public function prepare(): void {
		if ( function_exists( 'amp_is_request' ) ) {
			$this->arm();
		}
	}

	/**
	 * Hooks the detection to "wp" once, or runs it now when "wp" is done. Only called when the API exists.
	 */
	private function arm(): void {
		if ( $this->armed ) {
			return;
		}

		$this->armed = true;

		if ( did_action( 'wp' ) > 0 ) {
			$this->attach();

			return;
		}

		add_action( 'wp', array( $this, 'attach' ), self::PRIORITY );
	}

	/**
	 * Asks the AMP plugin once whether this request is an AMP page and hooks the three callbacks when it is. Any failure of the question is "not AMP".
	 */
	public function attach(): void {
		if ( $this->attached || ! self::is_amp_request() ) {
			return;
		}

		$this->attached = true;

		add_filter( 'amp_post_template_data', array( $this, 'template_data' ), self::PRIORITY, 2 );
		add_action( 'amp_post_template_head', array( $this, 'print_head' ), self::PRIORITY );
		add_filter( 'amp_schemaorg_metadata', array( $this, 'schemaorg_metadata' ), self::PRIORITY );
	}

	/**
	 * Gives the Reader template the title and the canonical URL of the resolution.
	 *
	 * @param mixed $data The template data of the plugin.
	 * @param mixed $post The post the template is for.
	 */
	public function template_data( mixed $data, mixed $post = null ): mixed {
		if ( ! is_array( $data ) || ! $post instanceof WP_Post || $post->ID < 1 ) {
			return $data;
		}

		$settings = $this->owned_settings();

		if ( null === $settings || ! $settings->metadata_enabled() || ! $this->is_main_post( $post ) ) {
			return $data;
		}

		try {
			$resolution = $this->head->resolution();
		} catch ( Throwable ) {
			return $data;
		}

		if ( null === $resolution ) {
			return $data;
		}

		// The plugin escapes the title itself, so it gets the plain text.
		if ( '' !== $resolution->title ) {
			$data['document_title'] = $resolution->title;
		}

		$canonical = $resolution->canonical_url();

		// Like the canonical of the head output, a custom canonical is never given to a page whose final robots directives (every callback, whatever its priority) say noindex.
		if ( null !== $canonical && '' !== $canonical && ! self::final_noindex() ) {
			$data['canonical_url'] = $canonical;
		}

		return $data;
	}

	/**
	 * Prints the description, the social tags and the schema script into the head of a Reader template, each while its module is on.
	 */
	public function print_head(): void {
		$settings = $this->owned_settings();

		if ( null === $settings ) {
			return;
		}

		try {
			if ( $settings->metadata_enabled() ) {
				$this->print_description();
			}

			if ( $settings->social_enabled() ) {
				$this->head->print_social();
			}

			if ( $settings->schema_enabled() ) {
				$this->schema->print_schema();
			}
		} catch ( Throwable ) {
			return;
		}
	}

	/**
	 * Empties the plugin's default structured data while the schema module owns it.
	 *
	 * @param mixed $metadata The plugin's metadata array.
	 */
	public function schemaorg_metadata( mixed $metadata ): mixed {
		$settings = $this->owned_settings();

		return null !== $settings && $settings->schema_enabled() ? array() : $metadata;
	}

	/**
	 * Describes the AMP state of this request for the resolution cache, without changing anything: "absent" without the plugin, "pending" while the
	 * main query is not ready, "idle" for a request the bridge never works on, and otherwise one short text with the AMP answer, the mode and the
	 * plugin version. When the plugin cannot be asked or does not answer with a boolean the result is an array, which no cache signature accepts, so
	 * nothing is cached for such a request.
	 *
	 * @return string|array<int, string>
	 */
	public static function request_token(): string|array {
		if ( ! function_exists( 'amp_is_request' ) ) {
			return 'absent';
		}

		if ( ! self::query_ready() ) {
			return 'pending';
		}

		try {
			if ( self::is_excluded_request() ) {
				return 'idle';
			}

			$amp = amp_is_request();

			if ( ! is_bool( $amp ) ) {
				return array( 'unknown' );
			}

			return 'amp=' . ( $amp ? '1' : '0' ) . ';mode=' . self::mode() . ';v=' . self::version();
		} catch ( Throwable ) {
			return array( 'unknown' );
		}
	}

	/**
	 * The current settings while this is an AMP page and Magnero SEO owns the head, null otherwise or when the settings cannot be read.
	 */
	private function owned_settings(): ?Settings {
		try {
			if ( ! self::is_amp_request() || ! $this->head->should_run() ) {
				return null;
			}

			return $this->settings->get();
		} catch ( Throwable ) {
			return null;
		}
	}

	/**
	 * Prints the meta description of the resolution, the one tag of the metadata list that is not the canonical link.
	 */
	private function print_description(): void {
		$resolution = $this->head->resolution();

		if ( null === $resolution ) {
			return;
		}

		foreach ( TagBuilder::metadata( $resolution, true ) as $tag ) {
			$content = $tag['attrs']['content'] ?? '';

			if ( 'meta' !== $tag['tag'] || 'description' !== ( $tag['attrs']['name'] ?? '' ) || '' === $content ) {
				continue;
			}

			echo '<meta name="description" content="' . esc_attr( $content ) . '" />' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The only value is escaped by esc_attr().
		}
	}

	/**
	 * Whether the final wp_robots directives, asked again like the head output does, say noindex.
	 */
	private static function final_noindex(): bool {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- wp_robots is a WordPress core filter; applying it again is intended and the name must not be prefixed.
		$final = apply_filters( 'wp_robots', array() );

		return is_array( $final ) && Robots::is_noindex( $final );
	}

	/**
	 * Whether a post is the queried object of the main query: the same ID and the same post type.
	 *
	 * @param WP_Post $post The post of the template.
	 */
	private function is_main_post( WP_Post $post ): bool {
		global $wp_query;

		if ( ! $wp_query instanceof WP_Query ) {
			return false;
		}

		$object = $wp_query->get_queried_object();

		return $object instanceof WP_Post
			&& (int) $object->ID === (int) $post->ID
			&& is_string( $object->post_type )
			&& '' !== $object->post_type
			&& $object->post_type === $post->post_type;
	}

	/**
	 * Whether this request is an AMP page of a normal front end view, asked live. The plugin is only asked once the main query is ready and never for
	 * a request the modules do not print into; a failure or an answer that is not exactly true is "not AMP".
	 */
	private static function is_amp_request(): bool {
		if ( ! function_exists( 'amp_is_request' ) || ! self::query_ready() ) {
			return false;
		}

		try {
			return ! self::is_excluded_request() && true === amp_is_request();
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Whether the main query exists and WordPress has parsed the request ("wp" has started).
	 */
	private static function query_ready(): bool {
		global $wp_query;

		return $wp_query instanceof WP_Query && did_action( 'wp' ) > 0;
	}

	/**
	 * Whether the request is one the head modules never print into: admin, ajax, REST, feed, embed, robots, trackback, preview, search and not found.
	 */
	private static function is_excluded_request(): bool {
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return true;
		}

		return is_feed() || is_embed() || is_robots() || is_trackback() || is_preview() || is_search() || is_404();
	}

	/**
	 * The AMP mode of the site: reader without theme support, standard when the site is canonical AMP, paired otherwise.
	 */
	private static function mode(): string {
		if ( ! current_theme_supports( 'amp' ) ) {
			return 'reader';
		}

		if ( ! function_exists( 'amp_is_canonical' ) ) {
			return 'unknown';
		}

		return true === amp_is_canonical() ? 'standard' : 'paired';
	}

	/**
	 * The version of the AMP plugin as a short, plain text.
	 */
	private static function version(): string {
		$version = defined( 'AMP__VERSION' ) ? constant( 'AMP__VERSION' ) : null;

		if ( ! is_string( $version ) || 1 !== preg_match( '/^[A-Za-z0-9._+-]{1,' . self::VERSION_BYTES . '}\z/', $version ) ) {
			return 'unknown';
		}

		return $version;
	}
}
