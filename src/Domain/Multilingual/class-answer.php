<?php
/**
 * Turns the raw answer of a provider into an identity, without trusting its shape.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Multilingual;

/**
 * The one place that decides what a provider's answer means. A provider is a third party: whatever it returns (an array, an object, a boolean, an error, nothing) is data to be checked,
 * never a value to be used as it is.
 *
 *  - pair(): an answer made of a slug and a locale asked for separately (Polylang's two calls). Both false means "no language" (NEUTRAL); both valid means RESOLVED; anything else, including a
 *    valid slug with a missing locale, is UNRESOLVED. A locale is never made from a slug;
 *  - details(): an answer made of one record that carries the language code and the locale (WPML's details). It must be an array with both as valid strings, else UNRESOLVED; the record's other
 *    members are ignored. A record without an authoritative locale is UNRESOLVED, however clear its language code is;
 *  - request(): the language of a request by its identity alone (a slug, or false/null for none).
 *
 * Pure: it calls nothing.
 */
final class Answer {

	/**
	 * An answer made of a slug and a locale.
	 *
	 * @param string $provider A provider state.
	 * @param mixed  $slug     What the provider answered for the slug.
	 * @param mixed  $locale   What the provider answered for the locale.
	 */
	public static function pair( string $provider, mixed $slug, mixed $locale ): Identity {
		if ( false === $slug && false === $locale ) {
			return Identity::neutral( $provider );
		}

		$language = Language::from( $slug, $locale );

		return null === $language ? Identity::unresolved( $provider ) : Identity::resolved( $provider, $language );
	}

	/**
	 * An answer made of one record with the language code and the locale.
	 *
	 * @param string $provider A provider state.
	 * @param mixed  $record   What the provider answered.
	 */
	public static function details( string $provider, mixed $record ): Identity {
		if ( ! is_array( $record ) ) {
			return Identity::unresolved( $provider );
		}

		$language = Language::from( $record['language_code'] ?? null, $record['locale'] ?? null );

		return null === $language ? Identity::unresolved( $provider ) : Identity::resolved( $provider, $language );
	}

	/**
	 * The language of a request by its slug only. False, null or "all" (no single language) is NEUTRAL; a valid slug is RESOLVED without a locale; anything else is UNRESOLVED.
	 *
	 * @param string $provider A provider state.
	 * @param mixed  $slug     What the provider answered.
	 */
	public static function request( string $provider, mixed $slug ): Identity {
		// "all" is how a provider says a request is outside any single language (WPML's current language in the all-languages view).
		if ( false === $slug || null === $slug || 'all' === $slug ) {
			return Identity::neutral( $provider );
		}

		$language = Language::slug_only( $slug );

		return null === $language ? Identity::unresolved( $provider ) : Identity::resolved( $provider, $language );
	}
}
