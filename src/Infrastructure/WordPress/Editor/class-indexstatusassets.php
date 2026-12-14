<?php
/**
 * The script of the "Google index" box of the block editor.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Editor;

use Closure;
use MagneroSEO\Infrastructure\WordPress\Access;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use MagneroSEO\Infrastructure\WordPress\RestController;
use WP_Post;
use WP_Screen;

/**
 * Enqueues the one script of the box (assets/admin/editor-index-status.js, from the plugin's own folder: no external address, no package, no build step) and hands it the two facts it needs, the route of
 * the post and the post's ID, and nothing else: no stored value and no secret. It does so only in the POST editor of the block editor, only for a post of a type that carries the product's data, only for a
 * person who may edit THAT post and holds the reports permission, and only when the file is really on disk; nothing is requested on the front end, in the site editor, in the classic editor or on
 * another admin page. The address of the file carries the plugin version and the start of the SHA-256 of its content, as the address of every asset of the product does. The strings of the script are
 * translatable (wp.i18n, text domain "magnero-seo", translations loaded by wp_set_script_translations() from the languages folder of the plugin).
 */
final class IndexStatusAssets {

	/**
	 * Handle of the script.
	 */
	public const SCRIPT = 'magnero-seo-editor-index-status';

	/**
	 * The script below the plugin folder.
	 */
	private const SCRIPT_FILE = 'assets/admin/editor-index-status.js';

	/**
	 * How many characters of the SHA-256 digest of the file are added to its version.
	 */
	private const DIGEST_LENGTH = 12;

	/**
	 * The scripts of WordPress the script needs: wp.apiFetch, wp.components (Button, Spinner), wp.data (useSelect), wp.editor and wp.editPost (the document panel; the first one holds it since WordPress 6.6, the second before),
	 * wp.element, wp.i18n and wp.plugins (registerPlugin).
	 */
	private const DEPENDENCIES = array( 'wp-api-fetch', 'wp-components', 'wp-data', 'wp-edit-post', 'wp-editor', 'wp-element', 'wp-i18n', 'wp-plugins' );

	/**
	 * Creates the loader. Nothing is read or hooked here.
	 *
	 * @param string        $plugin_file Path of the main plugin file, from which the address is made.
	 * @param string        $version     Version that is added to the address, so that a new release is fetched again.
	 * @param ObjectSupport $support     The post types that carry the data.
	 * @param Access        $access      The object rights.
	 * @param Closure       $allowed     Answers whether the current person holds the reports permission.
	 *
	 * @phpstan-param Closure(): bool $allowed
	 */
	public function __construct(
		private readonly string $plugin_file,
		private readonly string $version,
		private readonly ObjectSupport $support,
		private readonly Access $access,
		private readonly Closure $allowed,
	) {
	}

	/**
	 * Hooks the enqueue to the block editor.
	 */
	public function register(): void {
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue' ) );
	}

	/**
	 * Enqueues the script and hands it its data, when this is the block editor of a post that the person may edit and the person may read the reports.
	 */
	public function enqueue(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen instanceof WP_Screen || 'post' !== $screen->base || ! $screen->is_block_editor() ) {
			return;
		}

		$post = get_post();

		if ( ! $post instanceof WP_Post || ! $this->support->supports_post_type( (string) $post->post_type ) || true !== $this->access->edit_post( (int) $post->ID ) || true !== ( $this->allowed )() || ! $this->readable() ) {
			return;
		}

		wp_enqueue_script( self::SCRIPT, plugins_url( self::SCRIPT_FILE, $this->plugin_file ), self::DEPENDENCIES, $this->version_of(), array( 'in_footer' => true ) );
		wp_set_script_translations( self::SCRIPT, 'magnero-seo', dirname( $this->plugin_file ) . '/languages' );

		// Tag, ampersand and quote characters are escaped, so that no text inside the data can end the script element.
		$json = wp_json_encode( $this->data( $post ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );

		wp_add_inline_script( self::SCRIPT, 'window.magneroSeoIndexStatus = ' . ( false === $json ? '{}' : $json ) . ';', 'before' );
	}

	/**
	 * The data of the script: the route of the post (relative, as core's REST client takes it) and the post's ID.
	 *
	 * @param WP_Post $post The post being edited.
	 * @return array<string, mixed>
	 */
	public function data( WP_Post $post ): array {
		return array(
			'postId' => (int) $post->ID,
			'route'  => '/' . RestController::ROUTE_NAMESPACE . IndexStatusRoutes::ROUTE . '/' . (int) $post->ID,
		);
	}

	/**
	 * Whether the script is a regular, readable file.
	 */
	private function readable(): bool {
		$path = dirname( $this->plugin_file ) . '/' . self::SCRIPT_FILE;

		return is_file( $path ) && is_readable( $path );
	}

	/**
	 * The version of the file: the plugin version and the start of the SHA-256 of its content (the plugin version alone when it cannot be read).
	 */
	private function version_of(): string {
		$path   = dirname( $this->plugin_file ) . '/' . self::SCRIPT_FILE;
		$digest = is_file( $path ) && is_readable( $path ) ? hash_file( 'sha256', $path ) : false;

		return is_string( $digest ) ? $this->version . '-' . substr( $digest, 0, self::DIGEST_LENGTH ) : $this->version;
	}
}
