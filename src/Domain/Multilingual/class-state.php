<?php
/**
 * The states of the multilingual layer and the two providers it knows.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Multilingual;

/**
 * The closed list of what the multilingual layer can be on a site. A state that names a provider (POLYLANG, WPML) means that provider's answers are used; every other state means no
 * provider is asked at all and the site locale is the content locale, exactly as before the layer existed. The strings are part of the cache token of an identity, so they are fixed.
 *
 *  - OFF: the preference of the site is off (the default), whatever is installed;
 *  - BUILTIN: no multilingual provider is present;
 *  - POLYLANG, WPML: exactly one provider is present with its own evidence (never a compatibility hook or constant of another plugin);
 *  - CONFLICT: the evidence of both providers is present, so neither is believed;
 *  - UNAVAILABLE: a provider announces itself but its documented API is not usable (yet).
 *
 * Pure: it reads nothing.
 */
final class State {

	public const OFF         = 'off';
	public const BUILTIN     = 'builtin';
	public const POLYLANG    = 'polylang';
	public const WPML        = 'wpml';
	public const CONFLICT    = 'conflict';
	public const UNAVAILABLE = 'unavailable';

	/**
	 * Whether a state is one that uses a provider.
	 *
	 * @param string $state Candidate state.
	 */
	public static function is_provider( string $state ): bool {
		return self::POLYLANG === $state || self::WPML === $state;
	}

	/**
	 * Whether a state is one in which no provider is asked.
	 *
	 * @param string $state Candidate state.
	 */
	public static function is_inactive( string $state ): bool {
		return in_array( $state, array( self::OFF, self::BUILTIN, self::CONFLICT, self::UNAVAILABLE ), true );
	}
}
