<?php
/**
 * The public shortcodes that show the stored locations on a page.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Local;

use MagneroSEO\Domain\Local\Location;
use MagneroSEO\Domain\Local\Parts;

/**
 * Three shortcodes that print stored facts of the locations as plain, escaped HTML (no script, no style file, no request elsewhere):
 *  - [magneroseo_local_info id="3" show="name,address,phone,url,hours,payments,map"]: one location (the primary one without "id"); "show"
 *    names the parts (name, address, phone, hours and map when left out; an unknown word is ignored);
 *  - [magneroseo_local_hours id="3"]: the stated days and the exceptions dated today or later;
 *  - [magneroseo_local_locations]: every location with address, telephone and a link to its page.
 *
 * Attributes are read strictly (Parts: "id" is a plain positive whole number or nothing); anything unreadable, unknown or missing gives an
 * empty string, never a message. The map link is MapLink's outward link (new tab, rel="noopener noreferrer") and only exists while
 * a provider is chosen. The shortcodes answer only while the module is on (LocalPrefs::$enabled), the shortcode preference is on and
 * the stored documents are readable. What is printed is made by LocalProjection (the facts, worded) and LocalMarkup (the HTML), which the
 * blocks of the module (LocalBlocks) use too, so a shortcode and a block of the same location print the same thing.
 */
final class LocalShortcodes {

	/**
	 * The prefix of the three tags.
	 */
	public const PREFIX = 'magneroseo_local';

	/**
	 * The tag of the shortcode of one location.
	 */
	public const INFO = self::PREFIX . '_info';

	/**
	 * The tag of the shortcode of the opening hours.
	 */
	public const HOURS = self::PREFIX . '_hours';

	/**
	 * The tag of the shortcode of the list of locations.
	 */
	public const LOCATIONS = self::PREFIX . '_locations';

	/**
	 * The facts of a location, worded.
	 *
	 * @var LocalProjection
	 */
	private LocalProjection $projection;

	/**
	 * The HTML of the facts.
	 *
	 * @var LocalMarkup
	 */
	private LocalMarkup $markup;

	/**
	 * Creates the shortcodes.
	 *
	 * @param LocationRepository $locations The stored locations.
	 * @param LocalPrefsStore    $prefs     The stored preferences, which hold the module switch.
	 */
	public function __construct(
		private readonly LocationRepository $locations,
		private readonly LocalPrefsStore $prefs,
	) {
		$this->projection = new LocalProjection();
		$this->markup     = new LocalMarkup();
	}

	/**
	 * Registers the three shortcodes.
	 */
	public function register(): void {
		add_shortcode( self::INFO, array( $this, 'info' ) );
		add_shortcode( self::HOURS, array( $this, 'hours' ) );
		add_shortcode( self::LOCATIONS, array( $this, 'locations' ) );
	}

	/**
	 * The shortcode of one location.
	 *
	 * @param mixed $atts The attributes as WordPress parsed them.
	 */
	public function info( mixed $atts = array() ): string {
		$read     = $this->read( $atts );
		$location = $this->location_of( $read );

		if ( null === $location ) {
			return '';
		}

		$prefs = $this->prefs->prefs();

		return $this->markup->info( $this->projection->facts( $location, $prefs ), Parts::from_text( $read['show'] ) );
	}

	/**
	 * The shortcode of the opening hours of one location.
	 *
	 * @param mixed $atts The attributes as WordPress parsed them.
	 */
	public function hours( mixed $atts = array() ): string {
		$location = $this->location_of( $this->read( $atts ) );

		return null === $location ? '' : $this->markup->hours( $this->projection->facts( $location, null ) );
	}

	/**
	 * The shortcode of the list of locations.
	 *
	 * @param mixed $atts The attributes as WordPress parsed them (none are read).
	 */
	public function locations( mixed $atts = array() ): string {
		unset( $atts );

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
	 * Whether the shortcodes answer now: the module is on, the preferences allow them and the stored locations can be read.
	 */
	private function active(): bool {
		$prefs = $this->prefs->prefs();

		return null !== $prefs && $prefs->enabled && $prefs->shortcodes && $this->locations->readable();
	}

	/**
	 * The attributes of "info", "hours": a plain positive whole number "id" or none, and the "show" text.
	 *
	 * @param mixed $atts The attributes as WordPress parsed them.
	 * @return array{id: int|null, show: string}
	 */
	private function read( mixed $atts ): array {
		$atts = shortcode_atts(
			array(
				'id'   => '',
				'show' => '',
			),
			is_array( $atts ) ? $atts : array()
		);

		return array(
			'id'   => Parts::id( $atts['id'] ),
			'show' => is_string( $atts['show'] ) ? $atts['show'] : '',
		);
	}

	/**
	 * The location an attribute list names: the one with that ID, the primary one when no ID is named, nothing when the shortcodes do not answer now or no such location exists.
	 *
	 * @param array{id: int|null, show: string} $read The attributes.
	 */
	private function location_of( array $read ): ?Location {
		if ( ! $this->active() || null === $read['id'] ) {
			return null;
		}

		$book = $this->locations->book();

		return 0 === $read['id'] ? $book->primary() : $book->get( $read['id'] );
	}
}
