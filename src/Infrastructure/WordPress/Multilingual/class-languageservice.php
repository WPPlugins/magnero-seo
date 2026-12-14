<?php
/**
 * The one door through which the product asks for the language of an object or a request.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Multilingual;

use Closure;
use MagneroSEO\Domain\Multilingual\Identity;
use MagneroSEO\Domain\Multilingual\Language;
use MagneroSEO\Domain\Multilingual\Prefs;
use MagneroSEO\Domain\Multilingual\State;
use Throwable;

/**
 * Decides the state of the layer and asks the one provider that applies. The order is fixed and every step before a provider is a probe, never an API call:
 *
 *  - the preference of the site: OFF when the layer is not switched on, or when the stored preferences cannot be read (nothing is guessed). OFF is the default;
 *  - the detector: BUILTIN, CONFLICT or UNAVAILABLE ask no provider either;
 *  - only POLYLANG or WPML, with a provider that was handed in for it, is asked, and whatever it throws is an UNRESOLVED identity.
 *
 * In every state without a provider the answer is Identity::inactive(): the caller keeps the site locale and the behaviour the product had before this layer, and no provider API is called
 * (Functions::calls() stays empty). An answer of a provider is never permission: callers keep their own visibility checks.
 *
 * The one thing kept between calls is the digest of the list of languages that the sitemap cache facts use (at most one provider call each time it is computed). It is dropped by forget() when
 * the provider reports that languages changed, and whenever the state it was made in is not the state of the moment, so a callback of the provider that changes the languages can never leave an old
 * list behind. Identities of objects are not kept (the providers have their own caches).
 */
final class LanguageService {

	/**
	 * The effective scope when no provider is in use: the scope of a query is not changed.
	 */
	public const NO_SCOPE = 'none';

	/**
	 * The facts of the last computation: the state and scope they were made in, and the facts.
	 *
	 * @var array{state: string, scope: string, facts: array<string, string>}|null
	 */
	private ?array $memo = null;

	/**
	 * Creates the service.
	 *
	 * @param Closure                $prefs     Receives nothing and answers the stored Prefs, or null when they cannot be read.
	 * @param Detector               $detector  Tells which plugin is present.
	 * @param array<string,Provider> $providers The providers by their state (State::POLYLANG, State::WPML).
	 *
	 * @phpstan-param Closure(): (Prefs|null) $prefs
	 */
	public function __construct(
		private readonly Closure $prefs,
		private readonly Detector $detector,
		private readonly array $providers,
	) {
	}

	/**
	 * The state of the layer now: OFF, or what the detector says.
	 */
	public function state(): string {
		$prefs = $this->prefs();

		if ( null === $prefs || ! $prefs->enabled ) {
			return State::OFF;
		}

		$state = $this->detector->detect();

		// A provider state without a provider handed in is not usable.
		return State::is_provider( $state ) && ! isset( $this->providers[ $state ] ) ? State::UNAVAILABLE : $state;
	}

	/**
	 * The language of a post, by its post ID.
	 *
	 * @param int $post_id The post ID.
	 */
	public function post( int $post_id ): Identity {
		return $this->ask( static fn ( Provider $provider ): Identity => $provider->post( $post_id ) );
	}

	/**
	 * The language of a term, with the three identifiers a provider may need (they are never mixed up).
	 *
	 * @param int    $term_id          The term ID.
	 * @param int    $term_taxonomy_id The term taxonomy ID of the same term.
	 * @param string $taxonomy         The taxonomy slug of the same term.
	 */
	public function term( int $term_id, int $term_taxonomy_id, string $taxonomy ): Identity {
		return $this->ask( static fn ( Provider $provider ): Identity => $provider->term( $term_id, $term_taxonomy_id, $taxonomy ) );
	}

	/**
	 * The language of the request being served.
	 */
	public function request(): Identity {
		return $this->ask( static fn ( Provider $provider ): Identity => $provider->request() );
	}

	/**
	 * The scope a sitemap query really gets: the stored choice while a provider is in use, NO_SCOPE otherwise.
	 */
	public function scope(): string {
		$prefs = $this->prefs();

		return null !== $prefs && State::is_provider( $this->state() ) ? $prefs->sitemap_scope : self::NO_SCOPE;
	}

	/**
	 * The query arguments of the scope, an empty list when the scope changes nothing, null when a scope is wanted and the provider cannot give it.
	 *
	 * @return array<string, string>|null
	 */
	public function query_args(): ?array {
		$provider = $this->provider();
		$scope    = $this->scope();

		if ( null === $provider || self::NO_SCOPE === $scope ) {
			return array();
		}

		try {
			return $provider->query_args( $scope );
		} catch ( Throwable ) {
			return null;
		}
	}

	/**
	 * Runs the callback that runs a sitemap query with the scope open while it runs. Without a provider it just runs.
	 *
	 * @param Closure $query The callback.
	 *
	 * @throws \RuntimeException When the scope cannot be opened safely: the callback is then not run.
	 */
	public function scoped( Closure $query ): mixed {
		$provider = $this->provider();
		$scope    = $this->scope();

		return null === $provider || self::NO_SCOPE === $scope ? $query() : $provider->scoped( $scope, $query );
	}

	/**
	 * Whether the provider in use manages languages for a post type or a taxonomy: true or false as its own documented API said (see TypeTranslation), null for unknown. Unknown is the answer when no
	 * provider is in use (the layer is off, absent, in conflict or unavailable: nothing is asked), when the provider in use cannot say it (it does not implement the optional interface), and when it
	 * fails or gives an answer that is not a boolean. At most one provider call.
	 *
	 * @param string $kind One of TypeTranslation::POST_TYPE and TypeTranslation::TAXONOMY.
	 * @param string $name The name of the post type or the taxonomy.
	 */
	public function translated( string $kind, string $name ): ?bool {
		$provider = $this->provider();

		if ( ! $provider instanceof TypeTranslation ) {
			return null;
		}

		try {
			return $provider->translated( $kind, $name );
		} catch ( Throwable ) {
			return null;
		}
	}

	/**
	 * The facts the cache of the sitemap plans needs about languages, as short texts: the state, the provider, the effective scope and a digest of the languages. At most one provider call, and
	 * only while a provider is in use and no digest of this state is kept.
	 *
	 * @return array<string, string>
	 */
	public function facts(): array {
		$state = $this->state();
		$scope = $this->scope();

		if ( null !== $this->memo && $this->memo['state'] === $state && $this->memo['scope'] === $scope ) {
			return $this->memo['facts'];
		}

		$facts = array(
			'ml_state'     => $state,
			'ml_scope'     => $scope,
			'ml_languages' => 'none',
		);

		$provider = $this->provider();

		if ( null !== $provider ) {
			$facts['ml_languages'] = $this->digest( $provider );
		}

		$this->memo = array(
			'state' => $state,
			'scope' => $scope,
			'facts' => $facts,
		);

		return $facts;
	}

	/**
	 * Drops what is kept (the languages changed).
	 */
	public function forget(): void {
		$this->memo = null;
	}

	/**
	 * The provider in use now, null when none is.
	 */
	private function provider(): ?Provider {
		$state = $this->state();

		return State::is_provider( $state ) ? ( $this->providers[ $state ] ?? null ) : null;
	}

	/**
	 * Asks the provider in use, or says that none was asked.
	 *
	 * @param Closure $ask Receives the provider and answers an Identity.
	 *
	 * @phpstan-param Closure(Provider): Identity $ask
	 */
	private function ask( Closure $ask ): Identity {
		$state = $this->state();

		if ( ! State::is_provider( $state ) ) {
			return Identity::inactive( $state );
		}

		try {
			return $ask( $this->providers[ $state ] );
		} catch ( Throwable ) {
			return Identity::unresolved( $state );
		}
	}

	/**
	 * A short digest of the languages a provider lists: "unlisted" when it does not list them or the listing is unusable.
	 *
	 * @param Provider $provider The provider in use.
	 */
	private function digest( Provider $provider ): string {
		try {
			$languages = $provider->languages();
		} catch ( Throwable ) {
			return 'unlisted';
		}

		if ( null === $languages ) {
			return 'unlisted';
		}

		$tokens = array_map( static fn ( Language $language ): string => $language->token(), $languages );

		sort( $tokens, SORT_STRING );

		return count( $tokens ) . ':' . md5( implode( ',', $tokens ) );
	}

	/**
	 * The stored preferences, null when they cannot be read (or the reader throws).
	 */
	private function prefs(): ?Prefs {
		try {
			$prefs = ( $this->prefs )();
		} catch ( Throwable ) {
			return null;
		}

		return $prefs instanceof Prefs ? $prefs : null;
	}
}
