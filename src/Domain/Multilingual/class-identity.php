<?php
/**
 * What the multilingual layer knows about the language of one thing (an object or a request).
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Multilingual;

use InvalidArgumentException;

/**
 * One immutable answer, in one of four kinds:
 *
 *  - RESOLVED: a provider named the language (a Language: the identity and, for an object, the locale);
 *  - NEUTRAL: a provider answered, in a valid way, that there is no language (a post type it does not translate, an object with none assigned, a request outside any language);
 *  - UNRESOLVED: a provider was asked and its answer is unusable (an error, a wrong shape, a value that is not a language). The caller falls back to the site locale and must not keep what it made;
 *  - INACTIVE: no provider was asked (the layer is off, absent, in conflict or unavailable; see State).
 *
 * token() is always a string and never null: the cache signature of the product treats null as a valid value ("n"), so "do not cache" cannot be said with a null. It is said by cacheable(),
 * which is false only for UNRESOLVED; the three caches (head memo, projection memo, sitemap plans) read it and skip both the read and the write. Two identities that differ in kind, provider, slug
 * or locale have different tokens, so the same locale under two language slugs never shares a cache entry. Pure.
 */
final class Identity {

	public const RESOLVED   = 'resolved';
	public const NEUTRAL    = 'neutral';
	public const UNRESOLVED = 'unresolved';
	public const INACTIVE   = 'inactive';

	/**
	 * Holds the checked parts.
	 *
	 * @param string        $kind     One of the four kinds.
	 * @param string        $provider The provider that answered (a provider state), or the inactive state.
	 * @param Language|null $language The language of a RESOLVED identity, null otherwise.
	 */
	private function __construct(
		public readonly string $kind,
		public readonly string $provider,
		public readonly ?Language $language,
	) {
	}

	/**
	 * A provider named the language.
	 *
	 * @param string   $provider A provider state (State::POLYLANG, State::WPML).
	 * @param Language $language The language.
	 *
	 * @throws InvalidArgumentException When the name is not a provider.
	 */
	public static function resolved( string $provider, Language $language ): self {
		return new self( self::RESOLVED, self::provider_of( $provider ), $language );
	}

	/**
	 * A provider answered that there is no language.
	 *
	 * @param string $provider A provider state.
	 *
	 * @throws InvalidArgumentException When the name is not a provider.
	 */
	public static function neutral( string $provider ): self {
		return new self( self::NEUTRAL, self::provider_of( $provider ), null );
	}

	/**
	 * A provider was asked and its answer is unusable.
	 *
	 * @param string $provider A provider state.
	 *
	 * @throws InvalidArgumentException When the name is not a provider.
	 */
	public static function unresolved( string $provider ): self {
		return new self( self::UNRESOLVED, self::provider_of( $provider ), null );
	}

	/**
	 * No provider was asked.
	 *
	 * @param string $state An inactive state (State::OFF, BUILTIN, CONFLICT, UNAVAILABLE).
	 *
	 * @throws InvalidArgumentException When the state is one that uses a provider.
	 */
	public static function inactive( string $state ): self {
		if ( ! State::is_inactive( $state ) ) {
			throw new InvalidArgumentException( 'The state is not an inactive one.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A fixed message of a programming error, never printed as markup.
		}

		return new self( self::INACTIVE, $state, null );
	}

	/**
	 * Whether a made result may be kept: false for an unusable answer only.
	 */
	public function cacheable(): bool {
		return self::UNRESOLVED !== $this->kind;
	}

	/**
	 * Whether a provider named a language.
	 */
	public function is_resolved(): bool {
		return self::RESOLVED === $this->kind;
	}

	/**
	 * The locale to use: the language's own when a provider gave one, else the site locale. An unusable or missing answer never changes what the site did before.
	 *
	 * @param string $site_locale The locale of the site.
	 */
	public function locale_or( string $site_locale ): string {
		return null === $this->language ? $site_locale : $this->language->locale_or( $site_locale );
	}

	/**
	 * The deterministic text of the identity, the part of a cache key that tells languages apart. Always a string.
	 */
	public function token(): string {
		return $this->kind . ':' . $this->provider . ':' . ( null === $this->language ? '' : $this->language->token() );
	}

	/**
	 * Checks a provider name.
	 *
	 * @param string $provider Candidate.
	 *
	 * @throws InvalidArgumentException When it is not a provider state.
	 */
	private static function provider_of( string $provider ): string {
		if ( ! State::is_provider( $provider ) ) {
			throw new InvalidArgumentException( 'The name is not a provider.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A fixed message of a programming error, never printed as markup.
		}

		return $provider;
	}
}
