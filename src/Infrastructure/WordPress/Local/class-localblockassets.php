<?php
/**
 * The script and the stylesheet of the editor of the local business blocks.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Local;

use MagneroSEO\Domain\Local\LocationBook;
use MagneroSEO\Domain\Local\Parts;
use MagneroSEO\Infrastructure\WordPress\RestController;

/**
 * Registers (it does not enqueue: the block editor enqueues the handles of a block that is on its page or in its inserter) the one script and the one stylesheet that the three
 * blocks of the module use in the block editor: assets/local-blocks/editor.js and editor.css, from the plugin's own folder (no external address, no package, no build step,
 * no font service, no map). The script is given what it cannot know, and nothing it could read for itself: the two routes of the editor (LocalBlockRoutes), the names of the
 * blocks and of the parts, and the bounds. It holds no business fact and no secret; what a location is, is read through the route, after its permission check.
 *
 * The address of each file carries the plugin version and the start of the SHA-256 of the file's own content, as the address of every asset of the product does. A file that is not
 * a readable file is not registered, and its handle is not returned: the blocks are still registered by LocalBlocks and still print on a page (they are dynamic and need no
 * script for that), they only have no editor, and a person who edits such a block can still not break the page. (What a page needs is the block.json of each block, which LocalBlocks
 * reads: a block whose file cannot be read is not registered and prints nothing, like any block that is not registered.)
 *
 * The strings of the script go through wp.i18n with the text domain "magnero-seo"; the translations are loaded by wp_set_script_translations() from the JSON files of the site
 * (the plugin folder languages/ and WP_LANG_DIR/plugins/) the usual way. Script dependencies, traced from the wp.* globals the script uses: wp-api-fetch (apiFetch),
 * wp-block-editor (InspectorControls, useBlockProps), wp-blocks (registerBlockType), wp-components (PanelBody, SelectControl, CheckboxControl, Notice, Spinner), wp-element
 * (createElement and the hooks), wp-i18n (__, sprintf), wp-url (addQueryArgs).
 */
final class LocalBlockAssets {

	/**
	 * Handle of the script.
	 */
	public const SCRIPT = 'magnero-seo-local-blocks';

	/**
	 * Handle of the stylesheet.
	 */
	public const STYLE = 'magnero-seo-local-blocks';

	/**
	 * The script below the plugin folder.
	 */
	private const SCRIPT_FILE = 'assets/local-blocks/editor.js';

	/**
	 * The stylesheet below the plugin folder.
	 */
	private const STYLE_FILE = 'assets/local-blocks/editor.css';

	/**
	 * How many characters of the SHA-256 digest of a file are added to its version.
	 */
	private const DIGEST_LENGTH = 12;

	/**
	 * The scripts of WordPress the script needs (see the class comment).
	 */
	private const DEPENDENCIES = array( 'wp-api-fetch', 'wp-block-editor', 'wp-blocks', 'wp-components', 'wp-element', 'wp-i18n', 'wp-url' );

	/**
	 * Creates the loader. Nothing is read or hooked here.
	 *
	 * @param string $plugin_file Path of the main plugin file, from which the addresses are made.
	 * @param string $version     Version that is added to every address, so that a new release is fetched again.
	 */
	public function __construct(
		private readonly string $plugin_file,
		private readonly string $version,
	) {
	}

	/**
	 * Registers the script and the stylesheet that can be registered and says which handles the blocks may name as their editor assets.
	 *
	 * @return array{editor_script_handles: string[], editor_style_handles: string[]}
	 */
	public function register(): array {
		$handles = array(
			'editor_script_handles' => array(),
			'editor_style_handles'  => array(),
		);

		if ( $this->readable( self::SCRIPT_FILE ) ) {
			wp_register_script( self::SCRIPT, plugins_url( self::SCRIPT_FILE, $this->plugin_file ), self::DEPENDENCIES, $this->version_of( self::SCRIPT_FILE ), array( 'in_footer' => true ) );
			wp_set_script_translations( self::SCRIPT, 'magnero-seo', dirname( $this->plugin_file ) . '/languages' );

			// Tag, ampersand and quote characters are escaped, so that no text inside the data can end the script element.
			$json = wp_json_encode( $this->data(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );

			wp_add_inline_script( self::SCRIPT, 'window.magneroSeoLocalBlocks = ' . ( false === $json ? '{}' : $json ) . ';', 'before' );

			$handles['editor_script_handles'][] = self::SCRIPT;
		}

		if ( $this->readable( self::STYLE_FILE ) ) {
			wp_register_style( self::STYLE, plugins_url( self::STYLE_FILE, $this->plugin_file ), array(), $this->version_of( self::STYLE_FILE ) );

			$handles['editor_style_handles'][] = self::STYLE;
		}

		return $handles;
	}

	/**
	 * The data of the script: static knowledge of this build, no stored value and no secret.
	 *
	 * @return array<string, mixed>
	 */
	public function data(): array {
		$base = '/' . RestController::ROUTE_NAMESPACE . LocalBlockRoutes::BASE;

		return array(
			'version'   => LocalBlockRoutes::VERSION,
			'routes'    => array(
				'locations' => $base . LocalBlockRoutes::LOCATIONS,
				'preview'   => $base . LocalBlockRoutes::PREVIEW,
			),
			'blocks'    => array(
				'info'      => LocalBlocks::INFO,
				'hours'     => LocalBlocks::HOURS,
				'locations' => LocalBlocks::LOCATIONS,
			),
			'parts'     => Parts::KNOWN,
			'defaults'  => Parts::DEFAULTS,
			'locations' => LocationBook::MAX_LOCATIONS,
		);
	}

	/**
	 * Whether a file of the assets is a regular, readable file.
	 *
	 * @param string $file The file below the plugin folder.
	 */
	private function readable( string $file ): bool {
		$path = dirname( $this->plugin_file ) . '/' . $file;

		return is_file( $path ) && is_readable( $path );
	}

	/**
	 * The version of a file: the plugin version and the start of the SHA-256 of the file's content. When the file cannot be read the plugin version alone is used.
	 *
	 * @param string $file The file below the plugin folder (one of the two this class names).
	 */
	private function version_of( string $file ): string {
		$path   = dirname( $this->plugin_file ) . '/' . $file;
		$digest = is_file( $path ) && is_readable( $path ) ? hash_file( 'sha256', $path ) : false;

		return is_string( $digest ) ? $this->version . '-' . substr( $digest, 0, self::DIGEST_LENGTH ) : $this->version;
	}
}
