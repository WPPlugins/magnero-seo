<?php
/**
 * The robots tag of a projection, as closed data and as the text of the tag.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Presentation;

/**
 * Closes the directive map that this product contributes to the robots tag of a page (the one core prints through its "wp_robots" filter) and spells it the way core spells the tag. A
 * directive name is lowercase letters, digits, hyphens and underscores; a value is true (the bare directive) or a short text of letters, digits and the characters of a number, a word
 * or a moment with its zone (": + . _ -"); anything else is dropped, so the typed data of a projection is closed and the text of the tag can never hold markup, a quote or a
 * separator. A value that is false, empty or not one of those is not a directive, exactly as core treats it. Pure.
 */
final class RobotsTag {

	/**
	 * Closes a directive map: only the well formed directives, in the order they have.
	 *
	 * @param array<array-key, mixed> $map Directive name to true or a text.
	 * @return array<string, string|true>
	 */
	public static function closed( array $map ): array {
		$closed = array();

		foreach ( $map as $name => $value ) {
			if ( ! is_string( $name ) || 1 !== preg_match( '/\A[a-z][a-z0-9_-]{0,31}\z/D', $name ) ) {
				continue;
			}

			if ( true === $value ) {
				$closed[ $name ] = true;
			} elseif ( is_string( $value ) && 1 === preg_match( '/\A[A-Za-z0-9:+._-]{1,40}\z/D', $value ) ) {
				$closed[ $name ] = $value;
			}
		}

		return $closed;
	}

	/**
	 * The text of the content attribute of the robots tag for a closed directive map: a text value is written after the name and a bare directive alone, joined by a comma and a
	 * space, as core writes it; empty when there is no directive (core prints no tag then).
	 *
	 * @param array<string, string|true> $directives A closed directive map.
	 */
	public static function content( array $directives ): string {
		$parts = array();

		foreach ( $directives as $name => $value ) {
			$parts[] = true === $value ? $name : $name . ':' . $value;
		}

		return implode( ', ', $parts );
	}
}
