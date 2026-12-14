<?php
/**
 * The placeholders of the short templates of the technical module.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Technical;

/**
 * The one reader of "{name}" placeholders for the templates of the technical module (the text of an image, the text that goes before and after a post in a
 * feed). Nothing in a template is an expression: a placeholder is a name from a fixed list the caller names, replaced by a value the caller computed, and the value is
 * never scanned for placeholders again, so nothing a post, a title or a name contains can become one.
 *
 * The policy for braces is strict, so that nothing that looks like a placeholder is silently kept as text (the same rule the advanced schema templates follow):
 *  - every "{" and every "}" of a template is part of a placeholder or of an escape; the template is refused otherwise;
 *  - a placeholder is "{", a name of lower case letters, digits and underscores that starts with a letter, and "}"; {Title}, {} and {a b} are refused;
 *  - "{{" is one literal "{" and "}}" is one literal "}";
 *  - an unclosed "{" and a lone "}" are refused.
 * Pure.
 */
final class Placeholders {

	/**
	 * The name that stands for a text whose braces are not well formed.
	 */
	public const MALFORMED = '?';

	/**
	 * What a template holds: the names of its placeholders in the order they stand, and whether every brace was part of a placeholder or an escape.
	 *
	 * @param string $template The template.
	 * @return array{names: list<string>, valid: bool}
	 */
	public static function scan( string $template ): array {
		$names  = array();
		$valid  = true;
		$length = strlen( $template );
		$at     = 0;

		while ( $at < $length ) {
			$char = $template[ $at ];

			if ( '{' === $char ) {
				if ( $at + 1 < $length && '{' === $template[ $at + 1 ] ) {
					$at += 2;

					continue;
				}

				$end = strpos( $template, '}', $at + 1 );

				if ( false === $end ) {
					$valid = false;

					break;
				}

				$name = substr( $template, $at + 1, $end - $at - 1 );

				if ( 1 === preg_match( '/\A[a-z][a-z0-9_]*\z/D', $name ) ) {
					$names[] = $name;
				} else {
					$valid = false;
				}

				$at = $end + 1;

				continue;
			}

			if ( '}' === $char ) {
				if ( $at + 1 < $length && '}' === $template[ $at + 1 ] ) {
					$at += 2;

					continue;
				}

				$valid = false;
			}

			++$at;
		}

		return array(
			'names' => $names,
			'valid' => $valid,
		);
	}

	/**
	 * The names of a template that are not in the list, and MALFORMED once when its braces are not well formed.
	 *
	 * @param string             $template The template.
	 * @param array<int, string> $allowed  The names that may stand.
	 * @phpstan-param list<string> $allowed
	 * @return list<string>
	 */
	public static function unknown( string $template, array $allowed ): array {
		$scan    = self::scan( $template );
		$unknown = array();

		foreach ( $scan['names'] as $name ) {
			if ( ! in_array( $name, $allowed, true ) && ! in_array( $name, $unknown, true ) ) {
				$unknown[] = $name;
			}
		}

		if ( ! $scan['valid'] ) {
			$unknown[] = self::MALFORMED;
		}

		return $unknown;
	}

	/**
	 * The template with every placeholder replaced by the text the caller gives for its name, and the escapes made literal. A template that is not well formed, or a name
	 * the caller has no text for, gives an empty text for that placeholder (a template is only rendered after it was refused or accepted by unknown(); this is defence in
	 * depth, never a way to print a brace).
	 *
	 * @param string                $template The template.
	 * @param array<string, string> $values   The text of each name.
	 */
	public static function fill( string $template, array $values ): string {
		$out    = '';
		$length = strlen( $template );
		$at     = 0;

		while ( $at < $length ) {
			$char = $template[ $at ];

			if ( '{' === $char ) {
				if ( $at + 1 < $length && '{' === $template[ $at + 1 ] ) {
					$out .= '{';
					$at  += 2;

					continue;
				}

				$end = strpos( $template, '}', $at + 1 );

				if ( false === $end ) {
					break;
				}

				$name = substr( $template, $at + 1, $end - $at - 1 );
				$out .= $values[ $name ] ?? '';
				$at   = $end + 1;

				continue;
			}

			if ( '}' === $char && $at + 1 < $length && '}' === $template[ $at + 1 ] ) {
				$out .= '}';
				$at  += 2;

				continue;
			}

			if ( '}' !== $char ) {
				$out .= $char;
			}

			++$at;
		}

		return $out;
	}
}
