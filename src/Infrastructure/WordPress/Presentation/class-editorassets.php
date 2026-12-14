<?php
/**
 * The block editor script of the block bindings source.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Presentation;

use MagneroSEO\Domain\Presentation\BindingRules;
use MagneroSEO\Domain\Presentation\Fields;
use MagneroSEO\Domain\Presentation\PresentationSettings;
use MagneroSEO\Infrastructure\WordPress\RestController;

/**
 * Enqueues the one script of the editor side of the source (assets/admin/presentation-bindings.js, from the plugin's own folder: no external address, no package and no build) and hands it its
 * data. It does so only while the module and the source are on, only in the block editor (the hook exists only there) and only for a person who may edit posts; nothing is requested on the front
 * end or on another admin page.
 *
 * The data is closed and holds no secret and no stored value: the one source name and its label, the nine fields with their translated labels and the kind of value of each, the closed matrix of
 * blocks and attributes (BindingRules), the two route paths of this site (relative, as the REST client of the editor takes them), whether the public route and the preview route are on, and the translated
 * words of the script. The editor shows a value only through the preview route, with the login cookie and the REST nonce of the editor, so nothing about a page that is not public is ever put in the page. Tag,
 * ampersand and quote characters are escaped in the JSON, so that no text inside the data can end the script element.
 *
 * The address of the file carries the plugin version and the start of the SHA-256 of the file's own content, as the address of every admin asset does, so a browser that holds an earlier copy fetches the
 * new file as soon as its content changes; without a readable file the plugin version alone is used.
 */
final class EditorAssets {

	/**
	 * Handle of the script.
	 */
	public const SCRIPT = 'magnero-seo-presentation-bindings';

	/**
	 * The file below the plugin folder.
	 */
	private const FILE = 'assets/admin/presentation-bindings.js';

	/**
	 * How many characters of the SHA-256 digest of the file are added to its version.
	 */
	private const DIGEST_LENGTH = 12;

	/**
	 * The scripts of the editor the script needs.
	 */
	private const DEPENDENCIES = array( 'wp-api-fetch', 'wp-block-editor', 'wp-blocks', 'wp-components', 'wp-compose', 'wp-data', 'wp-element', 'wp-hooks' );

	/**
	 * Creates the loader. Nothing is read or hooked here.
	 *
	 * @param string        $plugin_file Path of the main plugin file, from which the address of the script is made.
	 * @param string        $version     Version that is added to the address, so that a new release is fetched again.
	 * @param SettingsStore $store       The settings of the projection.
	 */
	public function __construct(
		private readonly string $plugin_file,
		private readonly string $version,
		private readonly SettingsStore $store,
	) {
	}

	/**
	 * Hooks the enqueue to the block editor.
	 */
	public function register(): void {
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue' ) );
	}

	/**
	 * Enqueues the script and hands it its data, when the source is on and the person may edit posts.
	 */
	public function enqueue(): void {
		$settings = $this->store->settings();

		if ( null === $settings || ! $settings->blocks_on() || ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		wp_enqueue_script( self::SCRIPT, plugins_url( self::FILE, $this->plugin_file ), self::DEPENDENCIES, $this->version_of(), array( 'in_footer' => true ) );

		// Tag, ampersand and quote characters are escaped, so that no text inside the data can end the script element.
		$json = wp_json_encode( $this->data( $settings ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );

		wp_add_inline_script( self::SCRIPT, 'window.magneroSeoBindings = ' . ( false === $json ? '{}' : $json ) . ';', 'before' );
	}

	/**
	 * The data of the script.
	 *
	 * @param PresentationSettings $settings The settings of the projection.
	 * @return array<string, mixed>
	 */
	public function data( PresentationSettings $settings ): array {
		$labels = self::labels();
		$fields = array();

		foreach ( Fields::KINDS as $name => $kind ) {
			$fields[] = array(
				'name'  => $name,
				'kind'  => $kind,
				'label' => $labels[ $name ] ?? $name,
			);
		}

		return array(
			'source'  => BindingRules::SOURCE,
			'label'   => __( 'Magnero SEO', 'magnero-seo' ),
			'fields'  => $fields,
			'blocks'  => BindingRules::BLOCKS,
			'routes'  => array(
				'head'    => '/' . RestController::ROUTE_NAMESPACE . RestRoutes::HEAD,
				'preview' => '/' . RestController::ROUTE_NAMESPACE . RestRoutes::PREVIEW,
			),
			'rest'    => $settings->rest_on(),
			'preview' => $settings->preview_on(),
			'text'    => array(
				'panel'      => __( 'Magnero SEO field', 'magnero-seo' ),
				'help'       => __( 'Shows what the head of this page says. The value is read only: it is never copied into the block and never written to an SEO field.', 'magnero-seo' ),
				'none'       => __( '(none)', 'magnero-seo' ),
				'other'      => __( 'is bound to another source and is left as it is.', 'magnero-seo' ),
				'attributes' => array(
					'content' => __( 'Content', 'magnero-seo' ),
					'text'    => __( 'Text', 'magnero-seo' ),
					'alt'     => __( 'Alt text', 'magnero-seo' ),
					'title'   => __( 'Title attribute', 'magnero-seo' ),
					'caption' => __( 'Caption', 'magnero-seo' ),
					'url'     => __( 'Address', 'magnero-seo' ),
				),
			),
		);
	}

	/**
	 * The translated label of each field.
	 *
	 * @return array<string, string>
	 */
	private static function labels(): array {
		return array(
			'title'               => __( 'Title', 'magnero-seo' ),
			'description'         => __( 'Description', 'magnero-seo' ),
			'canonical'           => __( 'Canonical address', 'magnero-seo' ),
			'og_title'            => __( 'Open Graph title', 'magnero-seo' ),
			'og_description'      => __( 'Open Graph description', 'magnero-seo' ),
			'og_image_url'        => __( 'Open Graph image address', 'magnero-seo' ),
			'twitter_title'       => __( 'Twitter title', 'magnero-seo' ),
			'twitter_description' => __( 'Twitter description', 'magnero-seo' ),
			'twitter_image_url'   => __( 'Twitter image address', 'magnero-seo' ),
		);
	}

	/**
	 * The version of the script: the plugin version and the start of the SHA-256 of the file's content. When the file cannot be read the plugin version alone is used, so that the script is never
	 * left without a version.
	 */
	private function version_of(): string {
		$path   = dirname( $this->plugin_file ) . '/' . self::FILE;
		$digest = is_file( $path ) && is_readable( $path ) ? hash_file( 'sha256', $path ) : false;

		return is_string( $digest ) ? $this->version . '-' . substr( $digest, 0, self::DIGEST_LENGTH ) : $this->version;
	}
}
