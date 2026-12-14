<?php
/**
 * The placeholders of the entries of a template.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Schema\Advanced;

use MagneroSEO\Domain\CustomFields\Variables;

/**
 * The seven placeholders a template entry may use instead of a fixed value, so that a template can describe many posts without ever storing the content
 * of one: {title}, {excerpt}, {site_title}, {url}, {image}, {date_published} and {date_modified}. They are filled from the public facts of the page that
 * is being written (PageFacts) when the page is rendered, and from nothing else: no callback, no hook name, no shortcode, no expression and no other
 * variable exists.
 *
 * The policy for braces in the entries of a template is strict, so that nothing that looks like a placeholder is silently kept as text:
 *  - every "{" and every "}" of a text of a template is part of a placeholder or of an escape; the text is refused otherwise ("unknown_token");
 *  - a placeholder is "{", a name of letters, digits and underscores, and "}"; the name has to be one of the seven, in lower case, and allowed in that kind
 *    of field ({TITLE}, {custom1}, {} and a placeholder of another kind are all refused);
 *  - "{{" is one literal "{" and "}}" is one literal "}" (so "{{{title}}}" is a brace, the title and a brace);
 *  - an unclosed "{" and a lone "}" are refused.
 * The entries of a post are not read this way: braces in a post are plain characters.
 *
 * Besides the seven, a caller that knows the registered ACF mappings can allow their variable names ("acf_" and the alias, see Variables) where a placeholder
 * stands: the list of names is an explicit argument, an empty list (the default) allows none, and a name is only ever allowed when it has the exact shape of a variable
 * name. The value of such a placeholder is a plain text of the facts of the page (PageFacts::$custom_values), used only when the page declares the name
 * (PageFacts::$custom_tokens), so a value that nobody declared is never a placeholder. A template that is only READ from storage may pass null instead of
 * a list: every well formed variable name is then kept as it is, so that a mapping that was taken away leaves the stored text intact and the placeholder simply has no
 * value on the page (the field is left out with its fixed note). Writing never passes null.
 *
 * Where placeholders may stand: inside a text or longtext ({title}, {excerpt}, {site_title} and {url}); as the whole value of an address ({url} or
 * {image}); as the whole value of a date, a date and time or a "when" ({date_published} or {date_modified}). A placeholder with no value on the page (no
 * featured image, no excerpt, no stored date) leaves its field out with a fixed note, never a made-up value. Pure.
 */
final class Tokens {

	/**
	 * Every placeholder.
	 */
	public const NAMES = array( 'title', 'excerpt', 'site_title', 'url', 'image', 'date_published', 'date_modified' );

	/**
	 * The name that stands for a text that is not a well formed run of placeholders and escapes.
	 */
	public const MALFORMED = '?';

	/**
	 * The placeholders each kind of value takes.
	 */
	private const BY_KIND = array(
		'text'     => array( 'title', 'excerpt', 'site_title', 'url' ),
		'longtext' => array( 'title', 'excerpt', 'site_title', 'url' ),
		'url'      => array( 'url', 'image' ),
		'date'     => array( 'date_published', 'date_modified' ),
		'datetime' => array( 'date_published', 'date_modified' ),
		'when'     => array( 'date_published', 'date_modified' ),
	);

	/**
	 * Whether a placeholder may stand in a kind of value.
	 *
	 * @param string                       $kind   The kind of the value.
	 * @param string                       $name   The name of the placeholder.
	 * @param array<array-key, mixed>|null $custom The variable names of the registered ACF mappings that are also allowed, none by default; null allows every well formed variable name (a template that is only read).
	 */
	public static function allowed( string $kind, string $name, ?array $custom = array() ): bool {
		if ( in_array( $name, self::BY_KIND[ $kind ] ?? array(), true ) ) {
			return true;
		}

		if ( ! self::takes( $kind ) || ! Variables::is_name( $name ) ) {
			return false;
		}

		return null === $custom || in_array( $name, Variables::only_names( $custom ), true );
	}

	/**
	 * Whether a kind of value takes placeholders at all.
	 *
	 * @param string $kind The kind of the value.
	 */
	public static function takes( string $kind ): bool {
		return isset( self::BY_KIND[ $kind ] );
	}

	/**
	 * Whether a text holds a brace at all, which in a template means it has to be read as placeholders and escapes.
	 *
	 * @param string $value The text.
	 */
	public static function looks_like( string $value ): bool {
		return str_contains( $value, '{' ) || str_contains( $value, '}' );
	}

	/**
	 * The names in a text that are not allowed in the kind of value, and MALFORMED once when the braces are not well formed (an unclosed brace, a lone
	 * closing brace or a name with other characters than letters, digits and underscores).
	 *
	 * @param string                       $value  The text.
	 * @param string                       $kind   The kind of the value.
	 * @param array<array-key, mixed>|null $custom The variable names of the registered ACF mappings that are also allowed (see allowed()).
	 * @return list<string>
	 */
	public static function unknown( string $value, string $kind = 'text', ?array $custom = array() ): array {
		$scan    = self::scan( $value );
		$unknown = array();

		foreach ( $scan['names'] as $name ) {
			if ( ! self::allowed( $kind, $name, $custom ) ) {
				$unknown[] = $name;
			}
		}

		if ( ! $scan['valid'] ) {
			$unknown[] = self::MALFORMED;
		}

		return $unknown;
	}

	/**
	 * The name of the placeholder when it is the whole text (in any case, so that {TITLE} is found and refused by the caller), or null.
	 *
	 * @param string $value The text.
	 */
	public static function whole( string $value ): ?string {
		return 1 === preg_match( '/\A\{([A-Za-z0-9_]+)\}\z/', $value, $found ) ? $found[1] : null;
	}

	/**
	 * The value of a placeholder on a page, an empty string when the page has none.
	 *
	 * @param string    $name  The name of the placeholder.
	 * @param PageFacts $facts The facts of the page.
	 * @param string    $kind  The kind of the field, which decides the form of a date ("date" takes the day of a time).
	 */
	public static function value( string $name, PageFacts $facts, string $kind = 'text' ): string {
		return match ( $name ) {
			'title' => $facts->title,
			'excerpt' => $facts->excerpt,
			'site_title' => $facts->site_title,
			'url' => $facts->url,
			'image' => $facts->image,
			'date_published' => self::date( $facts->published_at, $kind ),
			'date_modified' => self::date( $facts->modified_at, $kind ),
			default => self::custom( $name, $facts ),
		};
	}

	/**
	 * The plain text value of a registered ACF variable on a page: only for a name the page declares and has a value for, else an empty string. Nothing else of the
	 * facts is a variable, and the value is never read as a placeholder again.
	 *
	 * @param string    $name  The name of the placeholder.
	 * @param PageFacts $facts The facts of the page.
	 */
	private static function custom( string $name, PageFacts $facts ): string {
		if ( ! Variables::is_name( $name ) || ! in_array( $name, $facts->custom_tokens, true ) ) {
			return '';
		}

		$value = $facts->custom_values[ $name ] ?? '';

		return is_string( $value ) ? $value : '';
	}

	/**
	 * The text with every placeholder filled and every escape turned into its brace, or null when a placeholder has no value on the page or the text is
	 * not well formed.
	 *
	 * @param string    $value The text of a template.
	 * @param PageFacts $facts The facts of the page.
	 */
	public static function resolve( string $value, PageFacts $facts ): ?string {
		$length = strlen( $value );
		$out    = '';
		$index  = 0;

		while ( $index < $length ) {
			$char = $value[ $index ];

			if ( '{' === $char ) {
				if ( $index + 1 < $length && '{' === $value[ $index + 1 ] ) {
					$out   .= '{';
					$index += 2;

					continue;
				}

				$close = strpos( $value, '}', $index + 1 );

				if ( false === $close ) {
					return null;
				}

				$text = self::value( substr( $value, $index + 1, $close - $index - 1 ), $facts );

				if ( '' === $text ) {
					return null;
				}

				$out  .= $text;
				$index = $close + 1;

				continue;
			}

			if ( '}' === $char ) {
				if ( $index + 1 < $length && '}' === $value[ $index + 1 ] ) {
					$out   .= '}';
					$index += 2;

					continue;
				}

				return null;
			}

			$out .= $char;
			++$index;
		}

		return $out;
	}

	/**
	 * Reads the braces of a text: the names of its placeholders in order, and whether every brace is part of a placeholder or an escape.
	 *
	 * @param string $value The text.
	 * @return array{valid: bool, names: list<string>}
	 */
	private static function scan( string $value ): array {
		$length = strlen( $value );
		$names  = array();
		$index  = 0;

		while ( $index < $length ) {
			$char = $value[ $index ];

			if ( '{' === $char ) {
				if ( $index + 1 < $length && '{' === $value[ $index + 1 ] ) {
					$index += 2;

					continue;
				}

				$close = strpos( $value, '}', $index + 1 );

				if ( false === $close ) {
					return array(
						'valid' => false,
						'names' => $names,
					);
				}

				$name = substr( $value, $index + 1, $close - $index - 1 );

				if ( 1 !== preg_match( '/\A[A-Za-z0-9_]*\z/', $name ) ) {
					return array(
						'valid' => false,
						'names' => $names,
					);
				}

				$names[] = $name;
				$index   = $close + 1;

				continue;
			}

			if ( '}' === $char ) {
				if ( $index + 1 < $length && '}' === $value[ $index + 1 ] ) {
					$index += 2;

					continue;
				}

				return array(
					'valid' => false,
					'names' => $names,
				);
			}

			++$index;
		}

		return array(
			'valid' => true,
			'names' => $names,
		);
	}

	/**
	 * A stored time in the form of a kind of field.
	 *
	 * @param string|null $time The stored time, YYYY-MM-DDTHH:MM:SSZ, or null.
	 * @param string      $kind The kind of the field.
	 */
	private static function date( ?string $time, string $kind ): string {
		if ( null === $time || '' === $time ) {
			return '';
		}

		return 'date' === $kind ? substr( $time, 0, 10 ) : $time;
	}
}
