<?php
/**
 * Which schema.org property a variation attribute of a product is.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Commerce;

/**
 * One way the variants of a product differ (an attribute that a shop plugin lets a variation choose a value of: colour, size, ...), as a typed axis: its key (the shop plugin's
 * own name of the attribute, plain), its label for people, and the schema.org property it stands for when it is one that schema.org and Google define for variants and whose
 * values are free text: color, size, material and pattern. The match is by the plain words of the attribute (its key without the "pa_" of a shop plugin's taxonomy attributes, or its
 * label, compared case-insensitively) in English and Turkish. An attribute that is none of these is a plain axis without a property: it is written as an additional property of each
 * variant, never as a made-up property of the product. suggestedGender and suggestedAge are not mapped: their values are a closed list that a shop's free text does not match. The list is a
 * deliberate, short reading of schema.org, not a promise about how any search engine reads it. Pure and stateless.
 */
final class VariantAxis {

	/**
	 * The words (lower case) of an attribute for each schema.org property, in English and Turkish.
	 */
	private const WORDS = array(
		'color'    => array( 'color', 'colour', 'renk' ),
		'size'     => array( 'size', 'beden' ),
		'material' => array( 'material', 'malzeme' ),
		'pattern'  => array( 'pattern', 'desen' ),
	);

	/**
	 * Longest key and label, in characters.
	 */
	public const MAX_CHARS = 100;

	/**
	 * Creates the axis from parts the factory already checked.
	 *
	 * @param string $key      The attribute's own name in the shop plugin.
	 * @param string $label    The attribute's label.
	 * @param string $property The schema.org property name (color, size, material or pattern), or an empty string for a plain axis.
	 */
	private function __construct(
		public readonly string $key,
		public readonly string $label,
		public readonly string $property,
	) {
	}

	/**
	 * The axis of an attribute, or null when the key or the label is not a plain text.
	 *
	 * @param mixed $key   The attribute's own name (letters, digits, underscore, hyphen and colon; at most MAX_CHARS).
	 * @param mixed $label The attribute's label, any plain text; when empty the key is the label.
	 */
	public static function create( mixed $key, mixed $label ): ?self {
		if ( ! is_string( $key ) || '' === $key || strlen( $key ) > self::MAX_CHARS || preg_match( '/\A(?:[A-Za-z0-9_:\-]|%[0-9A-Fa-f]{2})+\z/', $key ) !== 1 ) {
			return null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Domain stays WordPress-free; wp_strip_all_tags() also drops the content of a script or style element, which would change the stored label.
		$text = is_string( $label ) && mb_check_encoding( $label, 'UTF-8' ) ? trim( preg_replace( '/\s+/u', ' ', strip_tags( $label ) ) ?? '' ) : '';

		if ( '' === $text ) {
			$text = $key;
		}

		if ( mb_strlen( $text, 'UTF-8' ) > self::MAX_CHARS || preg_match( '/[\x00-\x1F\x7F<>]/', $text ) === 1 ) {
			return null;
		}

		return new self( $key, $text, self::property_of( $key, $text ) );
	}

	/**
	 * The schema.org address of the property of the axis, or an empty string for a plain axis.
	 */
	public function schema_property(): string {
		return '' === $this->property ? '' : 'https://schema.org/' . $this->property;
	}

	/**
	 * The schema.org property an attribute stands for, or an empty string.
	 *
	 * @param string $key   The attribute's own name.
	 * @param string $label The attribute's label.
	 */
	private static function property_of( string $key, string $label ): string {
		$words = array(
			strtolower( preg_replace( '/\Apa_/', '', $key ) ?? $key ),
			mb_strtolower( $label, 'UTF-8' ),
		);

		foreach ( self::WORDS as $property => $names ) {
			if ( array() !== array_intersect( $words, $names ) ) {
				return $property;
			}
		}

		return '';
	}
}
