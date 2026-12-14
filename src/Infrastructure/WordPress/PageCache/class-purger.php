<?php
/**
 * Purges the page caches of a site after the product changed SEO data without a post save.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\PageCache;

use MagneroSEO\Domain\OwnedData;
use Throwable;

/**
 * A page cache (SiteGround Speed Optimizer, WP Rocket, LiteSpeed Cache, W3 Total Cache, WP Super Cache) keeps the finished HTML of a page, so the old title, description or schema is served after the
 * product changed it through the admin screens, the bulk editor, an MCP tool, REST or an import: those writes do not run "save_post", the one event a cache plugin listens to. This class is the
 * one place that learns about such a write and purges what it changed.
 *
 * What it listens to (and nothing else): the writes of the product's own rows. The rows written by compare-and-swap announce themselves through the action "magneroseo_row_changed" (Rows fires it
 * after a statement that changed a row; the plain option and meta APIs are seen through the core actions "added_option", "updated_option", "deleted_option", "added_post_meta", "updated_post_meta",
 * "deleted_post_meta" and the three term ones). Only the rows that a visitor can see in a page are counted: the SEO document and the schema document of a post, the SEO document of a term, and the
 * options that shape the head, the schema, the sitemaps, the robots.txt, the tracking script and the rest of the output (see SITE_OPTIONS). Everything else (the queues, the locks, the caches, the
 * history) never purges anything, and a page view of a visitor therefore never does.
 *
 * What it does: it only collects during the request (post IDs, term IDs, and a flag for a site-wide setting; each kept once) and flushes ONCE on "shutdown", so one request that writes a hundred rows
 * purges each object once. More than BOUND objects in one request (a bulk edit, an import) become one purge of everything. The purge goes through whatever is present, each call guarded by
 * function_exists() or has_action() and never allowed to throw: the posts by SiteGround (the permalink), WP Rocket, LiteSpeed Cache, W3 Total Cache and WP Super Cache; the terms by the same plugins
 * (the term link where the plugin has no term call); everything for a site-wide setting. The core object caches need no call: the direct statements of Rows already clear the option and meta caches
 * of the row they changed.
 *
 * It does not skip the writes made while "save_post" runs: the purge runs on "shutdown", after the save and after whatever the cache plugin did for it, so it is the same page once more, never a wrong
 * one, and a meta row that is written after the save (the block editor does it) is covered.
 *
 * Public hook (documented for other plugins): do_action( 'magneroseo_after_save', string $type, int[] $ids ), once per kind that changed in a flush, after the purge: ( 'post', [ ids ] ),
 * ( 'term', [ ids ] ) and ( 'settings', [] ). It fires even when no cache plugin is present, so a CDN or a custom cache can listen to it.
 */
final class Purger {

	/**
	 * The public action fired after a flush, once per kind.
	 */
	public const ACTION = 'magneroseo_after_save';

	/**
	 * The action the compare-and-swap writers (Rows) fire after a statement that changed a row: kind ("option", "post_meta" or "term_meta"), the option name or meta key, the object ID (0 for an option).
	 */
	public const ROW_ACTION = 'magneroseo_row_changed';

	/**
	 * More objects than this in one request are purged as one purge of everything.
	 */
	public const BOUND = 50;

	/**
	 * The one instance registered for this request.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Posts that changed in this request, by ID.
	 *
	 * @var array<int, true>
	 */
	private array $posts = array();

	/**
	 * Terms that changed in this request, by ID.
	 *
	 * @var array<int, true>
	 */
	private array $terms = array();

	/**
	 * Whether a site-wide setting changed.
	 *
	 * @var bool
	 */
	private bool $site = false;

	/**
	 * Whether the flush is already hooked on shutdown.
	 *
	 * @var bool
	 */
	private bool $armed = false;

	/**
	 * Registers the listeners once per request, whatever the number of graphs that ask.
	 */
	public static function register(): void {
		if ( null !== self::$instance ) {
			return;
		}

		self::$instance = new self();
		self::$instance->hook();
	}

	/**
	 * The options whose change can alter what a page prints.
	 *
	 * @return list<string>
	 */
	public static function site_options(): array {
		return array(
			OwnedData::OPTION_SETTINGS,
			OwnedData::OPTION_TECHNICAL_SETTINGS,
			OwnedData::OPTION_PRESENTATION_SETTINGS,
			OwnedData::OPTION_SCHEMA_TEMPLATES,
			OwnedData::OPTION_SPECIAL_SITEMAPS_CONFIG,
			OwnedData::OPTION_LOCAL_LOCATIONS,
			OwnedData::OPTION_LOCAL_PREFS,
			OwnedData::OPTION_COMMERCE_PREFS,
			OwnedData::OPTION_MULTILINGUAL_PREFS,
			OwnedData::OPTION_LINK_EDIT_RULES,
			OwnedData::OPTION_DIAGNOSTICS_CONFIG,
			OwnedData::OPTION_DIAGNOSTICS_RULES,
			OwnedData::OPTION_TRACKING_SETTINGS,
			OwnedData::OPTION_ADS_TXT_SETTINGS,
			OwnedData::OPTION_AI_VISIBILITY_SETTINGS,
			OwnedData::OPTION_SITEMAP_GOOGLE,
		);
	}

	/**
	 * Hooks the listeners.
	 */
	public function hook(): void {
		add_action( 'added_option', array( $this, 'option_changed' ), 10, 1 );
		add_action( 'updated_option', array( $this, 'option_changed' ), 10, 1 );
		add_action( 'deleted_option', array( $this, 'option_changed' ), 10, 1 );

		foreach ( array( 'added', 'updated', 'deleted' ) as $verb ) {
			add_action( $verb . '_post_meta', array( $this, 'post_meta_changed' ), 10, 3 );
			add_action( $verb . '_term_meta', array( $this, 'term_meta_changed' ), 10, 3 );
		}

		add_action( self::ROW_ACTION, array( $this, 'row_changed' ), 10, 3 );
	}

	/**
	 * An option was added, updated or deleted through the options API.
	 *
	 * @param mixed $name Option name.
	 */
	public function option_changed( mixed $name ): void {
		if ( is_string( $name ) && in_array( $name, self::site_options(), true ) ) {
			$this->note_site();
		}
	}

	/**
	 * A post meta row was added, updated or deleted through the meta API.
	 *
	 * @param mixed $meta_id   Meta ID or IDs (unused).
	 * @param mixed $object_id Post ID.
	 * @param mixed $key       Meta key.
	 */
	public function post_meta_changed( mixed $meta_id, mixed $object_id, mixed $key ): void {
		unset( $meta_id );
		$this->row_changed( 'post_meta', $key, $object_id );
	}

	/**
	 * A term meta row was added, updated or deleted through the meta API.
	 *
	 * @param mixed $meta_id   Meta ID or IDs (unused).
	 * @param mixed $object_id Term ID.
	 * @param mixed $key       Meta key.
	 */
	public function term_meta_changed( mixed $meta_id, mixed $object_id, mixed $key ): void {
		unset( $meta_id );
		$this->row_changed( 'term_meta', $key, $object_id );
	}

	/**
	 * A row of the product changed.
	 *
	 * @param mixed $kind      "option", "post_meta" or "term_meta".
	 * @param mixed $name      Option name or meta key.
	 * @param mixed $object_id Post or term ID (0 for an option).
	 */
	public function row_changed( mixed $kind, mixed $name, mixed $object_id = 0 ): void {
		if ( ! is_string( $kind ) || ! is_string( $name ) ) {
			return;
		}

		$id = is_numeric( $object_id ) ? (int) $object_id : 0;

		if ( 'option' === $kind ) {
			$this->option_changed( $name );
		} elseif ( 'post_meta' === $kind && $id > 0 && in_array( $name, array( OwnedData::META_KEY, OwnedData::META_SCHEMA ), true ) ) {
			$this->posts[ $id ] = true;
			$this->arm();
		} elseif ( 'term_meta' === $kind && $id > 0 && OwnedData::META_KEY === $name ) {
			$this->terms[ $id ] = true;
			$this->arm();
		}
	}

	/**
	 * Purges what the request changed, once; the callback of "shutdown".
	 */
	public function flush(): void {
		$posts = array_keys( $this->posts );
		$terms = array_keys( $this->terms );
		$site  = $this->site;

		$this->posts = array();
		$this->terms = array();
		$this->site  = false;
		$this->armed = false;

		if ( array() === $posts && array() === $terms && ! $site ) {
			return;
		}

		if ( $site || count( $posts ) + count( $terms ) > self::BOUND ) {
			$this->purge_all();
		} else {
			foreach ( $posts as $id ) {
				$this->purge_post( $id );
			}

			foreach ( $terms as $id ) {
				$this->purge_term( $id );
			}
		}

		// phpcs:disable WordPress.Security.NonceVerification -- No request data is read here.
		if ( array() !== $posts ) {
			do_action( 'magneroseo_after_save', 'post', $posts );
		}

		if ( array() !== $terms ) {
			do_action( 'magneroseo_after_save', 'term', $terms );
		}

		if ( $site ) {
			do_action( 'magneroseo_after_save', 'settings', array() );
		}
		// phpcs:enable WordPress.Security.NonceVerification
	}

	/**
	 * Notes a site-wide change.
	 */
	private function note_site(): void {
		$this->site = true;
		$this->arm();
	}

	/**
	 * Hooks the flush on shutdown, once.
	 */
	private function arm(): void {
		if ( $this->armed ) {
			return;
		}

		$this->armed = true;
		add_action( 'shutdown', array( $this, 'flush' ), 1 );
	}

	/**
	 * Purges one post through every cache plugin that is present.
	 *
	 * @param int $id Post ID.
	 */
	private function purge_post( int $id ): void {
		if ( function_exists( 'wp_is_post_revision' ) && false !== wp_is_post_revision( $id ) ) {
			return;
		}

		$urls = array();

		if ( function_exists( 'get_post_status' ) && 'publish' === get_post_status( $id ) && function_exists( 'get_permalink' ) ) {
			$link = get_permalink( $id );

			if ( is_string( $link ) && '' !== $link ) {
				$urls[] = $link;
			}
		}

		if ( function_exists( 'get_option' ) && function_exists( 'home_url' ) && ( (int) get_option( 'page_on_front' ) === $id || (int) get_option( 'page_for_posts' ) === $id ) ) {
			$home = home_url( '/' );

			if ( is_string( $home ) && '' !== $home ) {
				$urls[] = $home;
			}
		}

		$this->each_url( array_values( array_unique( $urls ) ) );
		$this->call( 'rocket_clean_post', $id );

		if ( has_action( 'litespeed_purge_post' ) ) {
			$this->quietly(
				static function () use ( $id ): void {
					// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's documented purge action, fired only when LiteSpeed listens to it.
					do_action( 'litespeed_purge_post', $id );
				}
			);
		}

		$this->call( 'w3tc_flush_post', $id );
		$this->call( 'wp_cache_post_change', $id );
	}

	/**
	 * Purges one term through every cache plugin that is present.
	 *
	 * @param int $id Term ID.
	 */
	private function purge_term( int $id ): void {
		if ( ! function_exists( 'get_term' ) ) {
			return;
		}

		$term = get_term( $id );

		if ( ! is_object( $term ) || ! isset( $term->taxonomy ) || ! is_string( $term->taxonomy ) ) {
			return;
		}

		$urls = array();

		if ( function_exists( 'get_term_link' ) ) {
			$link = get_term_link( $term );

			if ( is_string( $link ) && '' !== $link ) {
				$urls[] = $link;
			}
		}

		$this->each_url( $urls );
		$this->call( 'rocket_clean_term', $id, $term->taxonomy );

		foreach ( $urls as $url ) {
			if ( has_action( 'litespeed_purge_url' ) ) {
				$this->quietly(
					static function () use ( $url ): void {
						// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's documented purge action, fired only when LiteSpeed listens to it.
						do_action( 'litespeed_purge_url', $url );
					}
				);
			}

			$this->call( 'w3tc_flush_url', $url );
			$this->call( 'wpsc_delete_url_cache', $url );
		}
	}

	/**
	 * Purges every page through every cache plugin that is present.
	 */
	private function purge_all(): void {
		$this->call( 'sg_cachepress_purge_everything' );
		$this->call( 'rocket_clean_domain' );

		if ( has_action( 'litespeed_purge_all' ) ) {
			$this->quietly(
				static function (): void {
					// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's documented purge action, fired only when LiteSpeed listens to it.
					do_action( 'litespeed_purge_all' );
				}
			);
		}

		$this->call( 'w3tc_flush_all' );
		$this->call( 'wp_cache_clear_cache' );
	}

	/**
	 * Purges single URLs where the cache plugin has a call for them (SiteGround).
	 *
	 * @param list<string> $urls Absolute URLs.
	 */
	private function each_url( array $urls ): void {
		foreach ( $urls as $url ) {
			$this->call( 'sg_cachepress_purge_cache', $url );
		}
	}

	/**
	 * Calls a function of a cache plugin when it exists; a failure is swallowed (a customer's site must never break on a purge).
	 *
	 * @param string $function_name Global function name.
	 * @param mixed  ...$args       Arguments.
	 */
	private function call( string $function_name, mixed ...$args ): void {
		if ( ! function_exists( $function_name ) ) {
			return;
		}

		$this->quietly(
			static function () use ( $function_name, $args ): void {
				$function_name( ...$args );
			}
		);
	}

	/**
	 * Runs a purge step of a cache plugin; a failure is swallowed (a customer's site must never break on a purge).
	 *
	 * @param callable $step The purge call.
	 */
	private function quietly( callable $step ): void {
		try {
			$step();
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}
}
