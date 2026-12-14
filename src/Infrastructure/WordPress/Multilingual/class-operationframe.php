<?php
/**
 * The language of one sitemap operation, read once and carried by every query of it.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Multilingual;

use MagneroSEO\Domain\Multilingual\Identity;
use MagneroSEO\Domain\Multilingual\Prefs;
use MagneroSEO\Domain\Multilingual\State;
use Throwable;

/**
 * What the language layer said at the start of ONE operation (one sitemap request): the state, the effective scope, the digest of the languages and, for the scope of the request, the identity of
 * the request (its slug and its authoritative locale). It is made once by capture() and handed to every query of the operation, so that the plans, the walks and the stored answers of the operation
 * all belong to the same language and nothing is read again from the service to decide what language an operation was.
 *
 * It holds a state and a few texts: no WordPress object, no permission, no global. It is immutable, and nothing is kept between operations.
 *
 * There are three kinds, and a caller that gives NO frame at all (null) is a fourth, different thing (the automatic way of the queries: each reads the scope itself):
 *
 *  - INACTIVE: the layer was not in use when the operation started (off, no provider, a conflict, an unavailable provider). A query that carries it is unscoped, whatever the service says later: a layer
 *    that is switched on in the middle of the same operation is not followed (the operation is the one it started as), and the provider is never asked. Its token is the empty text, so a key that
 *    contains it is the key the product had before this layer existed;
 *  - ACTIVE: a provider was in use. It carries the state, the scope, the digest and, for the scope of the request, the request identity. cacheable() says whether a result made for it may be kept;
 *  - UNSTABLE: what was read at the start disagreed with itself (the state, the scope, the digest or the request changed while they were read). It is never cacheable and verify() is never true: a query
 *    that carries it fails closed and no token of it can be mistaken for a resolved one.
 *
 * The consistency check is a re-read and a comparison (facts, the request, facts again); it is NOT a transaction. Nothing prevents the stored choice or the provider from changing the moment after the
 * last read: what is promised is that a change that the service shows between two reads is seen and refused, never that none can happen. The costs are counted by what they ask of the provider: a
 * capture or a verify reads the facts twice (the service keeps the digest, so a list of languages is asked at most once for a state) and, for the scope of the request, the request once (Polylang: at
 * most two functions, the slug and the locale; WPML: one). They are not the budget of the identity of an object.
 */
final class OperationFrame {

	public const INACTIVE = 'inactive';
	public const ACTIVE   = 'active';
	public const UNSTABLE = 'unstable';

	/**
	 * Holds the parts.
	 *
	 * @param string      $kind      One of the three kinds.
	 * @param string      $state     The state of the layer when it was captured (State::OFF for an inactive frame).
	 * @param string      $scope     The effective scope (LanguageService::NO_SCOPE for an inactive frame).
	 * @param string      $digest    The digest of the languages, a fixed text (empty for an inactive frame).
	 * @param string|null $request   The token of the request identity for the scope of the request, null otherwise.
	 * @param string|null $slug      The slug of the resolved request language, null when there is none.
	 * @param bool        $cacheable Whether a result made for this frame may be kept.
	 */
	private function __construct(
		public readonly string $kind,
		public readonly string $state,
		public readonly string $scope,
		public readonly string $digest,
		public readonly ?string $request,
		public readonly ?string $slug,
		private readonly bool $cacheable,
	) {
	}

	/**
	 * The frame of an operation that started without a layer in use.
	 */
	public static function inactive(): self {
		return new self( self::INACTIVE, State::OFF, LanguageService::NO_SCOPE, '', null, null, true );
	}

	/**
	 * Reads the language of the operation once: the facts, then (for the scope of the request) the request, then the facts again; a difference between the reads makes the frame UNSTABLE. Always a frame.
	 * Without a provider in use the frame is INACTIVE and nothing but the state and the scope was read.
	 *
	 * @param LanguageService $language The service.
	 */
	public static function capture( LanguageService $language ): self {
		$read = self::read( $language );

		if ( null === $read ) {
			return self::unstable();
		}

		if ( ! State::is_provider( $read['state'] ) || LanguageService::NO_SCOPE === $read['scope'] ) {
			return self::inactive();
		}

		// The cache bypass of a state whose own invalidation is not proven (WPML), a list of languages that was not given, and a request that no language was resolved for: the frame still describes the
		// query, but nothing made for it may be kept.
		$cacheable = State::WPML !== $read['state'] && 'unlisted' !== $read['digest'];
		$slug      = null;

		if ( null !== $read['request'] ) {
			$cacheable = $cacheable && $read['identity']?->is_resolved();
			$slug      = $read['identity']?->language?->slug;
		}

		return new self( self::ACTIVE, $read['state'], $read['scope'], $read['digest'], $read['request'], $slug, true === $cacheable );
	}

	/**
	 * Whether a result made for this frame may be kept (a plan, a walk): false for an unstable frame, a state without proven invalidation (WPML), an unlisted digest, and a request for which no
	 * language was resolved. An inactive frame is cacheable: it is the operation the product always made.
	 */
	public function cacheable(): bool {
		return self::UNSTABLE !== $this->kind && $this->cacheable;
	}

	/**
	 * Whether the frame says that a layer is in use (it is ACTIVE).
	 */
	public function is_active(): bool {
		return self::ACTIVE === $this->kind;
	}

	/**
	 * The text of the language of this operation for a cache key: the empty text for an inactive frame (the old key, byte for byte); for the others the state, the scope, the digest and the request
	 * identity (its kind, provider, slug and locale), so the same locale under two slugs, the two scopes and a language that is not resolved are all different texts. An unstable frame gives a text no
	 * other frame can give.
	 */
	public function token(): string {
		if ( self::INACTIVE === $this->kind ) {
			return '';
		}

		if ( self::UNSTABLE === $this->kind ) {
			return 'ml|unstable';
		}

		return 'ml|' . $this->state . '|' . $this->scope . '|' . $this->digest . ( null === $this->request ? '' : '|' . $this->request );
	}

	/**
	 * Whether the service still says what this frame says: the facts (the state, the scope, the digest), for the scope of the request the request identity, and the facts again after the request was
	 * asked (a change that the request callback made to the state, the scope or the digest is seen). An inactive frame holds without asking anything (a query that carries it is unscoped by decision);
	 * an unstable frame never holds. A provider that throws, or a change that is shown, is false: never an error and never a guessed language.
	 *
	 * @param LanguageService $language The service.
	 */
	public function verify( LanguageService $language ): bool {
		if ( self::INACTIVE === $this->kind ) {
			return true;
		}

		if ( self::UNSTABLE === $this->kind ) {
			return false;
		}

		$read = self::read( $language );

		return null !== $read
			&& $read['state'] === $this->state
			&& $read['scope'] === $this->scope
			&& $read['digest'] === $this->digest
			&& $read['request'] === $this->request;
	}

	/**
	 * The frame of an operation whose reads disagreed.
	 */
	private static function unstable(): self {
		return new self( self::UNSTABLE, State::OFF, LanguageService::NO_SCOPE, '', null, null, false );
	}

	/**
	 * Reads the facts, the request (only for the scope of the request while a provider is in use) and the facts again, and answers null when the two readings of the facts differ or the service
	 * fails.
	 *
	 * @param LanguageService $language The service.
	 * @return array{state: string, scope: string, digest: string, request: string|null, identity: Identity|null}|null
	 */
	private static function read( LanguageService $language ): ?array {
		try {
			$before = $language->facts();
			$state  = $before['ml_state'] ?? '';
			$scope  = $before['ml_scope'] ?? '';
			$digest = $before['ml_languages'] ?? '';

			$identity = null;

			if ( State::is_provider( $state ) && Prefs::SCOPE_REQUEST === $scope ) {
				$identity = $language->request();
			}

			$after = $language->facts();
		} catch ( Throwable ) {
			return null;
		}

		if ( $after !== $before || '' === $state || '' === $scope ) {
			return null;
		}

		return array(
			'state'    => $state,
			'scope'    => $scope,
			'digest'   => $digest,
			'request'  => null === $identity ? null : $identity->token(),
			'identity' => $identity,
		);
	}
}
