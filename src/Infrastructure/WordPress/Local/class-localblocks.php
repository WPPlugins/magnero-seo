<?php
/**
 * The dynamic blocks that show the stored locations on a page.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Local;

use Closure;
use MagneroSEO\Domain\Local\Location;
use MagneroSEO\Domain\Local\Parts;
use MagneroSEO\Infrastructure\WordPress\Hooks;

/**
 * Three dynamic blocks, the blocks of the shortcodes, for the block editor:
 *  - magnero-seo/local-info: one location (the primary one when none is chosen) with the parts that are chosen (name, address, phone, hours and map when none is);
 *  - magnero-seo/local-hours: the stated days and the exceptions dated today or later of one location;
 *  - magnero-seo/local-locations: every location with address, telephone and a link to its page.
 *
 * Dynamic means that nothing of a location is ever saved in a post. A block saves only what a person chose (the ID of a location, the names of the parts: its attributes, in the
 * comment that delimits it) and prints, every time the page is made, the stored facts of the moment: the same repository, the same projection (LocalProjection), the same escaping
 * (LocalMarkup) as the shortcodes, so a change of a location is on every page at once and a block and a shortcode of one location print the same HTML. The block's own save function
 * is empty. There is no copy of a business fact in a post, so there is nothing that can drift, and removing the module removes the output, not the posts.
 *
 * What is printed: only while the module is on (nothing here is registered or hooked while it is off, see LocalModule), the shortcode and block preference (LocalPrefs::$shortcodes)
 * is on and the stored locations can be read (absent, current: a newer or damaged document prints nothing). Attributes are read strictly (Parts): an ID that is not a plain whole
 * number, a location that does not exist, an unknown word of "show" and a failure of any kind give the default or an empty string, never a message to the visitor. The map is only
 * MapLink's outward link while a provider is chosen; no map script, no iframe and no request is ever loaded by a page or by the block's editor.
 *
 * The editor: the metadata of each block is its block.json (assets/local-blocks/<block>/block.json: a block whose file cannot be read is not registered), the editor script and style are
 * LocalBlockAssets' (registered by handle; absent files leave the block without an editor, never without its output), and the person's choices and preview are the two routes of
 * LocalBlockRoutes, read-only and bounded by the local business permission. register() hooks the registration of the blocks and of the routes; it is called once, only when the module is on.
 */
final class LocalBlocks {

	/**
	 * The name of the block of one location.
	 */
	public const INFO = 'magnero-seo/local-info';

	/**
	 * The name of the block of the opening hours.
	 */
	public const HOURS = 'magnero-seo/local-hours';

	/**
	 * The name of the block of the list of locations.
	 */
	public const LOCATIONS = 'magnero-seo/local-locations';

	/**
	 * The folder of each block (below the folder of the blocks), which holds its block.json.
	 */
	private const FOLDERS = array(
		self::INFO      => 'info',
		self::HOURS     => 'hours',
		self::LOCATIONS => 'locations',
	);

	/**
	 * Creates the blocks. Nothing is read or hooked here.
	 *
	 * @param LocationRepository $locations  The stored locations.
	 * @param LocalPrefsStore    $prefs      The stored preferences, which hold the module switch.
	 * @param LocalProjection    $projection The facts of a location, worded.
	 * @param LocalMarkup        $markup     The HTML of the facts.
	 * @param LocalBlockAssets   $assets     The editor script and style.
	 * @param LocalBlockRoutes   $routes     The routes of the editor.
	 * @param string             $directory  The folder that holds the folder of each block (the plugin's assets/local-blocks).
	 */
	public function __construct(
		private readonly LocationRepository $locations,
		private readonly LocalPrefsStore $prefs,
		private readonly LocalProjection $projection,
		private readonly LocalMarkup $markup,
		private readonly LocalBlockAssets $assets,
		private readonly LocalBlockRoutes $routes,
		private readonly string $directory,
	) {
	}

	/**
	 * Builds the blocks over the objects of the running site: the repository and the preferences store that the shortcodes and the structured data use, the closure that answers the
	 * local business permission, and the main plugin file (from which the folder and the addresses of the assets are made). Nothing is read, hooked or registered.
	 *
	 * @param LocationRepository $locations   The stored locations.
	 * @param LocalPrefsStore    $prefs       The stored preferences.
	 * @param Closure            $authorize   Returns whether the person may manage the local data (Gate::closure(Permission::LOCAL)).
	 * @param string             $plugin_file Path of the main plugin file.
	 * @param string             $version     The plugin version, added to the address of every asset.
	 */
	public static function for_site( LocationRepository $locations, LocalPrefsStore $prefs, Closure $authorize, string $plugin_file, string $version ): self {
		$projection = new LocalProjection();

		return new self(
			$locations,
			$prefs,
			$projection,
			new LocalMarkup(),
			new LocalBlockAssets( $plugin_file, $version ),
			new LocalBlockRoutes( $locations, $prefs, $projection, $authorize ),
			dirname( $plugin_file ) . '/assets/local-blocks'
		);
	}

	/**
	 * Hooks the registration of the blocks (on "init", or at once when it has run) and of the routes of the editor. Nothing is registered before that.
	 */
	public function register(): void {
		Hooks::on_action( 'init', array( $this, 'register_blocks' ) );

		$this->routes->register();
	}

	/**
	 * Registers the three block types, with the editor assets that exist.
	 */
	public function register_blocks(): void {
		$editor = $this->assets->register();

		foreach ( self::FOLDERS as $name => $folder ) {
			$path = $this->directory . '/' . $folder;

			if ( ! is_file( $path . '/block.json' ) || ! is_readable( $path . '/block.json' ) ) {
				continue;
			}

			register_block_type(
				$path,
				$editor + array(
					'render_callback' => match ( $name ) {
						self::INFO => array( $this, 'render_info' ),
						self::HOURS => array( $this, 'render_hours' ),
						default => array( $this, 'render_locations' ),
					},
				)
			);
		}
	}

	/**
	 * The block of one location.
	 *
	 * @param mixed $attributes The attributes of the block as WordPress read them from its comment, completed with the defaults of its block.json.
	 */
	public function render_info( mixed $attributes = array() ): string {
		$location = $this->location_of( $attributes );

		if ( null === $location ) {
			return '';
		}

		$parts = Parts::from_list( is_array( $attributes ) ? ( $attributes['show'] ?? null ) : null );

		return $this->markup->info( $this->projection->facts( $location, $this->prefs->prefs() ), $parts );
	}

	/**
	 * The block of the opening hours of one location.
	 *
	 * @param mixed $attributes The attributes of the block as WordPress read them from its comment, completed with the defaults of its block.json.
	 */
	public function render_hours( mixed $attributes = array() ): string {
		$location = $this->location_of( $attributes );

		return null === $location ? '' : $this->markup->hours( $this->projection->facts( $location, null ) );
	}

	/**
	 * The block of the list of locations.
	 *
	 * @param mixed $attributes The attributes of the block (none are read).
	 */
	public function render_locations( mixed $attributes = array() ): string {
		unset( $attributes );

		if ( ! $this->active() ) {
			return '';
		}

		$all   = $this->locations->book()->all();
		$items = array();

		$this->projection->prime_pages( $all );

		foreach ( $all as $location ) {
			$items[] = $this->projection->facts( $location, null, true );
		}

		return $this->markup->listing( $items );
	}

	/**
	 * Whether the blocks print now: the module is on, the preference of the shortcodes and blocks is on and the stored locations can be read.
	 */
	private function active(): bool {
		$prefs = $this->prefs->prefs();

		return null !== $prefs && $prefs->enabled && $prefs->shortcodes && $this->locations->readable();
	}

	/**
	 * The location the attributes of a block name: the one with that ID, the primary one when no ID is chosen (0), nothing when the blocks do not print now, the ID is not a plain
	 * whole number or no such location exists.
	 *
	 * @param mixed $attributes The attributes of the block, any type.
	 */
	private function location_of( mixed $attributes ): ?Location {
		if ( ! $this->active() ) {
			return null;
		}

		$id = Parts::id( is_array( $attributes ) ? ( $attributes['locationId'] ?? 0 ) : 0 );

		if ( null === $id ) {
			return null;
		}

		$book = $this->locations->book();

		return 0 === $id ? $book->primary() : $book->get( $id );
	}
}
