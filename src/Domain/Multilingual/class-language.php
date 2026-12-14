<?php
/**
 * One language of a multilingual site: its identity (slug) and its locale, kept apart.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Multilingual;

/**
 * An immutable language. The slug is the identity a provider gives a language ("en", "pt-br"); the locale is the WordPress locale of its content ("en_US"). They are two facts: two languages may
 * share a locale, a slug is never a locale and a locale is never made from a slug. The locale may be absent only for a language that was learned from a request and not from an object (see
 * slug_only()); an object's language always has both.
 *
 * Both values are checked strictly and are never repaired (no trimming, no case change): anything else is not a language. Pure.
 */
final class Language {

	private const SLUG_PATTERN   = '/\A[a-z0-9][a-z0-9_-]{0,19}\z/D';
	private const LOCALE_PATTERN = '/\A[A-Za-z]{2,3}(?:[_-][A-Za-z0-9]{2,8}){0,2}\z/D';

	/**
	 * Holds the checked values.
	 *
	 * @param string      $slug   The language identity.
	 * @param string|null $locale The locale of its content, null when only the identity is known.
	 */
	private function __construct( public readonly string $slug, public readonly ?string $locale ) {
	}

	/**
	 * A language with both facts, or null when either is not exactly valid.
	 *
	 * @param mixed $slug   The slug a provider answered.
	 * @param mixed $locale The locale a provider answered.
	 */
	public static function from( mixed $slug, mixed $locale ): ?self {
		if ( ! self::is_slug( $slug ) || ! is_string( $locale ) || 1 !== preg_match( self::LOCALE_PATTERN, $locale ) ) {
			return null;
		}

		return new self( $slug, $locale );
	}

	/**
	 * A language known by its identity only (the language of a request), or null when the slug is not exactly valid. Its locale is not invented.
	 *
	 * @param mixed $slug The slug a provider answered.
	 */
	public static function slug_only( mixed $slug ): ?self {
		return self::is_slug( $slug ) ? new self( $slug, null ) : null;
	}

	/**
	 * Whether a value is exactly a language slug.
	 *
	 * @param mixed $value Candidate.
	 * @phpstan-assert-if-true string $value
	 */
	public static function is_slug( mixed $value ): bool {
		return is_string( $value ) && 1 === preg_match( self::SLUG_PATTERN, $value );
	}

	/**
	 * The locale of the language, or the given fallback (the site locale) when it has none.
	 *
	 * @param string $fallback The locale to use when the language carries none.
	 */
	public function locale_or( string $fallback ): string {
		return $this->locale ?? $fallback;
	}

	/**
	 * A short deterministic text of both facts: the same locale under two slugs gives two texts.
	 */
	public function token(): string {
		return $this->slug . ':' . ( $this->locale ?? '' );
	}
}
