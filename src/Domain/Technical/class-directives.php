<?php
/**
 * The typed advanced robots directives of one level (the site, or one object).
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Technical;

use MagneroSEO\Domain\MetaSchema;

/**
 * Eight directives of the robots meta tag that restrict how a search engine shows a page, each one TYPED and each one with the three states a choice needs: "not
 * chosen at this level" (null, the level above decides), "explicitly not asked for" (false, for the four switches) and a value.
 *
 *  - nosnippet, noimageindex, notranslate and noarchive are switches. true restricts. false at an object level says "this page does not ask for it", which lets
 *    the object override a site wide true; it never removes a restriction that WordPress, a theme or another plugin has set (see Robots::merge_directives()).
 *    noarchive is a historical directive that Google no longer uses: it is kept because other engines may read it, and the screens say so; no effect on Google
 *    is claimed for it.
 *  - max_snippet and max_video_preview are whole numbers: -1 is "no limit", 0 is "no text snippet" and "no video preview" respectively and any whole number up
 *    to MetaSchema::NUMBER_MAX is a limit (the number of characters of the text snippet, the number of seconds of the video preview).
 *  - max_image_preview is one word: none, standard or large.
 *  - unavailable_after is a moment (Unix seconds, UTC) after which the page should not be shown any more. It is only ever read from text that carries its
 *    zone, and it is written as UTC.
 *
 * The object level over the site level is over(): a field that the object states (null is not a statement) wins; the others are the site's. Everything here is
 * pure. Nothing unknown is ever invented: there is no directive that this class does not list, no free text and no raw value.
 */
final class Directives {

	/**
	 * The four switches, by the name of the directive.
	 */
	public const FLAGS = array( 'nosnippet', 'noimageindex', 'notranslate', 'noarchive' );

	/**
	 * Every field, in the order they are stored and shown.
	 */
	public const FIELDS = array( 'nosnippet', 'noimageindex', 'notranslate', 'noarchive', 'max_snippet', 'max_video_preview', 'max_image_preview', 'unavailable_after' );

	/**
	 * The image previews from the most restrictive to the least.
	 */
	public const IMAGE_PREVIEWS = MetaSchema::ROBOTS_IMAGE_PREVIEWS;

	/**
	 * The largest number of a number field.
	 */
	public const NUMBER_MAX = MetaSchema::NUMBER_MAX;

	/**
	 * The first and the last year a moment may name (a product bound that keeps the arithmetic far from every limit).
	 */
	private const YEAR_FIRST = 1970;

	private const YEAR_LAST = 2100;

	/**
	 * Creates the directives; none(), from_meta(), from_settings() and over() are the way in.
	 *
	 * @param array<string, bool|null> $flags             The four switches by name, null for not chosen.
	 * @param int|null                 $max_snippet       -1 or a whole number, null for not chosen.
	 * @param int|null                 $max_video_preview -1 or a whole number, null for not chosen.
	 * @param string|null              $max_image_preview One of IMAGE_PREVIEWS, null for not chosen.
	 * @param int|null                 $unavailable_after Unix seconds (UTC), null for not chosen.
	 */
	private function __construct(
		private readonly array $flags,
		public readonly ?int $max_snippet,
		public readonly ?int $max_video_preview,
		public readonly ?string $max_image_preview,
		public readonly ?int $unavailable_after,
	) {
	}

	/**
	 * Directives with nothing chosen.
	 */
	public static function none(): self {
		return new self( array_fill_keys( self::FLAGS, null ), null, null, null, null );
	}

	/**
	 * The directives a stored per object document states: only the robots fields of MetaSchema are read, each one as MetaSchema keeps it (a switch, the decimal text
	 * of a number, a word, a canonical moment). A value that is not exactly that is "not chosen".
	 *
	 * @param array<array-key, mixed> $meta The per object document (MetaSchema::from_stored()).
	 */
	public static function from_meta( array $meta ): self {
		$flags = array();

		foreach ( self::FLAGS as $name ) {
			$value          = $meta[ 'robots_' . $name ] ?? null;
			$flags[ $name ] = is_bool( $value ) ? $value : null;
		}

		return new self(
			$flags,
			self::number( $meta['robots_max_snippet'] ?? null ),
			self::number( $meta['robots_max_video_preview'] ?? null ),
			self::preview( $meta['robots_max_image_preview'] ?? null ),
			self::moment( $meta['robots_unavailable_after'] ?? null )
		);
	}

	/**
	 * The directives the site settings of the technical module state (see TechnicalSettings): the same fields, a number as a whole number, the moment as canonical
	 * UTC text. A value that is not exactly that is "not chosen".
	 *
	 * @param array<array-key, mixed> $robots The "robots" group of the settings document.
	 */
	public static function from_settings( array $robots ): self {
		$flags = array();

		foreach ( self::FLAGS as $name ) {
			$value          = $robots[ $name ] ?? null;
			$flags[ $name ] = is_bool( $value ) ? $value : null;
		}

		return new self(
			$flags,
			self::number( $robots['max_snippet'] ?? null ),
			self::number( $robots['max_video_preview'] ?? null ),
			self::preview( $robots['max_image_preview'] ?? null ),
			self::moment( $robots['unavailable_after'] ?? null )
		);
	}

	/**
	 * This level over the level above: every field this level states wins, every other field is the one of the level above. Used for the object over the site.
	 *
	 * @param self $above The level above (the site).
	 */
	public function over( self $above ): self {
		$flags = array();

		foreach ( self::FLAGS as $name ) {
			$flags[ $name ] = $this->flags[ $name ] ?? $above->flag( $name );
		}

		return new self(
			$flags,
			$this->max_snippet ?? $above->max_snippet,
			$this->max_video_preview ?? $above->max_video_preview,
			$this->max_image_preview ?? $above->max_image_preview,
			$this->unavailable_after ?? $above->unavailable_after
		);
	}

	/**
	 * One switch: true restricts, false is "not asked for here", null is not chosen.
	 *
	 * @param string $name One of FLAGS.
	 */
	public function flag( string $name ): ?bool {
		return $this->flags[ $name ] ?? null;
	}

	/**
	 * Whether nothing is chosen at all.
	 */
	public function is_empty(): bool {
		foreach ( self::FLAGS as $name ) {
			if ( null !== $this->flag( $name ) ) {
				return false;
			}
		}

		return null === $this->max_snippet && null === $this->max_video_preview && null === $this->max_image_preview && null === $this->unavailable_after;
	}

	/**
	 * The fields as the settings document and the tools show them: a switch as a boolean, a number as a whole number, the word, the moment as canonical UTC text,
	 * null for every field that is not chosen. The keys are FIELDS, in that order.
	 *
	 * @return array<string, bool|int|string|null>
	 */
	public function to_array(): array {
		$array = array();

		foreach ( self::FLAGS as $name ) {
			$array[ $name ] = $this->flag( $name );
		}

		$array['max_snippet']       = $this->max_snippet;
		$array['max_video_preview'] = $this->max_video_preview;
		$array['max_image_preview'] = $this->max_image_preview;
		$array['unavailable_after'] = null === $this->unavailable_after ? null : self::format_moment( $this->unavailable_after );

		return $array;
	}

	/**
	 * A number of a robots directive: -1 (no limit) or a whole number up to NUMBER_MAX, given as a whole number or as exactly its decimal text (no sign but the one
	 * of -1, no leading zero, no space, no fraction, no exponent). Anything else is null; nothing is rounded or guessed.
	 *
	 * @param mixed $value Candidate.
	 */
	public static function number( mixed $value ): ?int {
		if ( is_int( $value ) ) {
			return $value >= -1 && $value <= self::NUMBER_MAX ? $value : null;
		}

		if ( is_string( $value ) && 1 === preg_match( '/\A(?:-1|0|[1-9][0-9]{0,6})\z/D', $value ) ) {
			$number = (int) $value;

			return $number <= self::NUMBER_MAX ? $number : null;
		}

		return null;
	}

	/**
	 * A moment: a calendar date and a time of day WITH their zone ("2026-12-31T23:59:59Z" or "2026-12-31T23:59:59+02:00"), as Unix seconds. A date alone, a time without
	 * a zone, a missing second, a name of a zone, a day that does not exist, a leap second, an offset outside -12:00 to +14:00 and a year outside 1970 to 2100 are all null.
	 * The arithmetic is plain integer arithmetic: nothing depends on the time zone of the server.
	 *
	 * @param mixed $value Candidate.
	 */
	public static function moment( mixed $value ): ?int {
		$parts = array();

		if ( ! is_string( $value ) || 1 !== preg_match( '/\A([0-9]{4})-([0-9]{2})-([0-9]{2})T([0-9]{2}):([0-9]{2}):([0-9]{2})(Z|[+-][0-9]{2}:[0-9]{2})\z/D', $value, $parts ) ) {
			return null;
		}

		$year   = (int) $parts[1];
		$month  = (int) $parts[2];
		$day    = (int) $parts[3];
		$hour   = (int) $parts[4];
		$minute = (int) $parts[5];
		$second = (int) $parts[6];

		if ( $year < self::YEAR_FIRST || $year > self::YEAR_LAST || ! checkdate( $month, $day, $year ) || $hour > 23 || $minute > 59 || $second > 59 ) {
			return null;
		}

		$offset = 0;

		if ( 'Z' !== $parts[7] ) {
			$sign    = '-' === $parts[7][0] ? -1 : 1;
			$minutes = ( (int) substr( $parts[7], 1, 2 ) * 60 ) + (int) substr( $parts[7], 4, 2 );
			$offset  = $sign * $minutes * 60;

			if ( (int) substr( $parts[7], 4, 2 ) > 59 || $offset < -43200 || $offset > 50400 ) {
				return null;
			}
		}

		return gmmktime( $hour, $minute, $second, $month, $day, $year ) - $offset;
	}

	/**
	 * A moment as the canonical text, in UTC.
	 *
	 * @param int $time Unix seconds.
	 */
	public static function format_moment( int $time ): string {
		return gmdate( 'Y-m-d\TH:i:s\Z', $time );
	}

	/**
	 * An image preview word, null for anything that is not exactly one of them.
	 *
	 * @param mixed $value Candidate.
	 */
	public static function preview( mixed $value ): ?string {
		return is_string( $value ) && in_array( $value, self::IMAGE_PREVIEWS, true ) ? $value : null;
	}
}
