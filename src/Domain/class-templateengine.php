<?php
/**
 * Title and description template rendering.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain;

use MagneroSEO\Domain\CustomFields\Variables;

/**
 * Title and description templates: "{title} {separator} {site_title}".
 *
 * A token is a brace-wrapped identifier. Only the names in TOKENS are known, plus the variable names of the registered ACF mappings that a caller passes
 * explicitly ($additional: names with the prefix and the grammar of Variables, anything else in it is ignored); unknown tokens are
 * rejected when a template is saved and render as nothing if one still reaches the renderer.
 * Substituted values are never scanned for tokens again, so content cannot inject tokens. A key of $values that is not a known name is never a token.
 */
final class TemplateEngine {

	public const TOKENS = array( 'title', 'site_title', 'separator', 'page', 'excerpt', 'term', 'author' );

	private const TOKEN_PATTERN = '/\{([A-Za-z_][A-Za-z0-9_]*)\}/';

	/**
	 * Stands in for the separator while empty neighbours are collapsed (a control character never survives Text::squash).
	 */
	private const SEPARATOR_MARK = "\x1F";

	/**
	 * Lists the unknown tokens of a template.
	 *
	 * @param string                  $template   Template text.
	 * @param array<array-key, mixed> $additional Variable names of the registered mappings that are also known (see Variables); none by default.
	 * @return string[] Unique unknown token names without braces, in order of appearance.
	 */
	public static function unknown_tokens( string $template, array $additional = array() ): array {
		preg_match_all( self::TOKEN_PATTERN, $template, $matches );

		$known   = Variables::only_names( $additional );
		$unknown = array();

		foreach ( $matches[1] as $name ) {
			if ( ! in_array( $name, self::TOKENS, true ) && ! in_array( $name, $known, true ) && ! in_array( $name, $unknown, true ) ) {
				$unknown[] = $name;
			}
		}

		return $unknown;
	}

	/**
	 * Whether the template contains the given token.
	 *
	 * @param string $template Template text.
	 * @param string $token    Token name without braces.
	 */
	public static function uses_token( string $template, string $token ): bool {
		return str_contains( $template, '{' . $token . '}' );
	}

	/**
	 * Renders a template with the given token values.
	 *
	 * @param string                  $template   Template text.
	 * @param array<string, string>   $values     Token values keyed by token name (the separator comes from $separator).
	 * @param string                  $separator  Text that replaces the separator token.
	 * @param array<array-key, mixed> $additional Variable names of the registered mappings that are also known (see Variables); none by default, so a call without it knows the seven names only.
	 */
	public static function render( string $template, array $values, string $separator, array $additional = array() ): string {
		$template = Text::squash( Text::utf8( $template ) );
		$known    = Variables::only_names( $additional );

		$rendered = preg_replace_callback(
			self::TOKEN_PATTERN,
			static function ( array $matches ) use ( $values, $known ): string {
				$name = $matches[1];

				if ( 'separator' === $name ) {
					return self::SEPARATOR_MARK;
				}

				if ( ! in_array( $name, self::TOKENS, true ) && ! in_array( $name, $known, true ) ) {
					return '';
				}

				return Text::squash( Text::utf8( (string) ( $values[ $name ] ?? '' ) ) );
			},
			$template,
		) ?? '';

		$text = trim( preg_replace( '/\s+/u', ' ', $rendered ) ?? '' );

		// A separator that sits next to an empty value must not be doubled or left dangling.
		$text = preg_replace( '/\x1F(?:\s*\x1F)+/u', "\x1F", $text ) ?? '';
		$text = preg_replace( '/^(?:\s*\x1F)+\s*/u', '', $text ) ?? '';
		$text = preg_replace( '/\s*(?:\x1F\s*)+$/u', '', $text ) ?? '';
		$text = str_replace( self::SEPARATOR_MARK, Text::squash( $separator ), $text );

		return trim( preg_replace( '/\s+/u', ' ', $text ) ?? '' );
	}
}
