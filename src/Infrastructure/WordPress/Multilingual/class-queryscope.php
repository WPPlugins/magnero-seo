<?php
/**
 * The language scope of one sitemap query.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Multilingual;

use Closure;
use MagneroSEO\Domain\Multilingual\Language;
use MagneroSEO\Domain\Multilingual\Prefs;
use MagneroSEO\Domain\Multilingual\State;
use MagneroSEO\Domain\Sitemap\SourceError;
use RuntimeException;

/**
 * What one sitemap query (the posts of a type, the terms of a taxonomy, the one post of an author) asks of the language layer: the scope that the stored choice gives the query (every language, or
 * the language of the request) as query arguments and as a bracket that stays open for the length of the query and no longer. It is made for ONE query, reads the scope once, and keeps nothing after
 * the query: no identity is remembered between two queries and no global query is changed.
 *
 * Without a layer in use (no service, the switch off, no provider, a conflict, an unavailable provider) the scope is none: no argument is added, the bracket is not opened, the provider is not asked,
 * and the query is exactly the one it always was.
 *
 * A scope that is wanted and cannot be applied is never answered with the rows of another scope: a provider that cannot give the arguments (it failed, it gave something that is not a language
 * argument, or Polylang has no language for the request), a scope or a provider that is not the one that was read when the arguments, the bracket, a type fact or the end of the query are reached (the
 * service reads them again at every step), and a bracket that cannot be opened safely all fail the query closed (SourceError QUERY_FAILED); the first and the last of these before any row is read.
 * What the query itself throws is not touched: it reaches the caller as it is, and the bracket of the provider is closed first (that is the provider's own finally).
 *
 * The argument is checked narrowly afterwards (holds(), allows()): it has to be there as it was given. The one normal transformation that is allowed is Polylang's own for a query of POSTS: it
 * takes "lang" out when it is "all". A request language that is gone is accepted for a query of posts only when the provider says, authoritatively and for EVERY post type that the query lists, that
 * the type is not translated (TypeTranslation through LanguageService::translated(): a type that is translated, unknown or not asked about, or a mixed list, is a refusal, because "not translated"
 * cannot be told from "something took the filter away" any other way). A term query is not transformed by Polylang that way at all and gets no such allowance.
 *
 * A query may carry the OperationFrame of its operation (the language the operation started with, read once, see there). Then the scope is the frame's, an inactive frame is an unscoped query that never
 * asks the layer, and an active one is verified against the service before anything is done and again after each run once the bracket is closed (the request identity with its authoritative locale, the
 * state, the scope and the digest); a frame that no longer holds fails the query closed. The slug in the arguments is compared with the frame's only as a first check, and is no proof of the locale.
 */
final class QueryScope {

	/**
	 * The scope of this query: Prefs::SCOPE_REQUEST, Prefs::SCOPE_ALL or LanguageService::NO_SCOPE.
	 *
	 * @var string
	 */
	private readonly string $scope;

	/**
	 * The state of the layer when the scope was read: a provider state, or another one.
	 *
	 * @var string
	 */
	private readonly string $state;

	/**
	 * The arguments, once they were made (they are made once for the query).
	 *
	 * @var array<string, string>|null
	 */
	private ?array $args = null;

	/**
	 * What the provider said about the post types of this query, by name: true when the type is translated, false when it is not. A type the provider could not answer for is not here.
	 *
	 * @var array<string, bool>
	 */
	private array $facts = array();

	/**
	 * Reads the scope once. Without a service nothing is asked.
	 *
	 * With a frame of the operation (see OperationFrame) the scope is the frame's, not a new reading: an inactive frame makes the query unscoped whatever the service says now (no state, scope or
	 * provider is read: a layer that is switched on in the middle of the operation is not followed), and an active frame is verified against the service before anything else is done, and again when each
	 * run is over. A frame that is unstable, one that is active without a service to verify it, and one that no longer holds fail the query closed, before any query is made. Without a frame (null)
	 * nothing of this applies: the scope is read from the service as it always was.
	 *
	 * @param LanguageService|null $language The service, null for none.
	 * @param OperationFrame|null  $frame    The language of the operation, null for none (the scope is read from the service).
	 *
	 * @throws SourceError QUERY_FAILED when the frame is unstable, active without a service, or no longer what the service says.
	 */
	public function __construct( private readonly ?LanguageService $language, private readonly ?OperationFrame $frame = null ) {
		if ( null !== $frame ) {
			if ( OperationFrame::UNSTABLE === $frame->kind ) {
				throw SourceError::query_failed();
			}

			if ( $frame->is_active() && ( null === $language || ! $frame->verify( $language ) ) ) {
				throw SourceError::query_failed();
			}

			$this->scope = $frame->scope;
			$this->state = $frame->state;

			return;
		}

		$this->scope = null === $language ? LanguageService::NO_SCOPE : $language->scope();
		$this->state = null === $language ? State::OFF : $language->state();
	}

	/**
	 * Whether a scope applies to the query.
	 */
	public function active(): bool {
		return LanguageService::NO_SCOPE !== $this->scope;
	}

	/**
	 * The query arguments of the scope: empty when no scope applies or when the scope is a bracket (WPML). The provider is asked once; the answer is kept for the length of this one query.
	 *
	 * @return array<string, string>
	 *
	 * @throws SourceError QUERY_FAILED when a scope applies and the provider cannot give its arguments safely, or the scope or the provider changed since it was read.
	 */
	public function args(): array {
		if ( null !== $this->args ) {
			return $this->args;
		}

		if ( null === $this->language || ! $this->active() ) {
			return array();
		}

		$args = $this->language->query_args();

		if ( null === $args || ! $this->unchanged() || ! $this->usable( $args ) || ! $this->slug_agrees( $args ) ) {
			throw SourceError::query_failed();
		}

		$this->args = $args;

		return $args;
	}

	/**
	 * Runs the query with the scope open for as long as it runs.
	 *
	 * @param Closure $query The query.
	 * @return mixed What the query returned.
	 *
	 * @throws SourceError QUERY_FAILED when the scope (or the provider) is not the one that was read, before the query (it is not run), when the bracket opens, or when the query is over (the answer is
	 *                     not given: it was made while the scope was not the one that the arguments were made for), or when the bracket cannot be opened safely (the query is not run).
	 * @throws RuntimeException What the query itself threw, as it is, once the bracket of the provider is closed.
	 */
	public function run( Closure $query ): mixed {
		if ( null === $this->language || ! $this->active() ) {
			return $query();
		}

		if ( ! $this->unchanged() ) {
			throw SourceError::query_failed();
		}

		$started = false;

		try {
			$result = $this->language->scoped(
				function () use ( $query, &$started ): mixed {
					$started = true;

					// The bracket read the scope itself: it has to be the one this query was made for, now that it is open and again when the query is over.
					if ( ! $this->unchanged() ) {
						throw SourceError::query_failed();
					}

					$result = $query();

					if ( ! $this->unchanged() ) {
						throw SourceError::query_failed();
					}

					return $result;
				}
			);
		} catch ( RuntimeException $error ) {
			// What the query threw is the caller's; only a bracket that could not be opened (the query never started) is a failed scope.
			if ( $started ) {
				throw $error;
			}

			throw SourceError::query_failed();
		}

		// With a frame the language of the operation is read again now that the bracket is closed (inside it the provider may answer with the language it switched to): an answer made while the language
		// was not the one the operation started with is never given.
		if ( null !== $this->frame && ! $this->frame->verify( $this->language ) ) {
			throw SourceError::query_failed();
		}

		return $result;
	}

	/**
	 * Whether the variables of a query still carry the arguments of the scope, exactly: each argument is there with the value that was given. The one exception is Polylang's own normal query of POSTS
	 * (the caller says so with $all_may_be_missing): it takes "lang" out when it is "all" (its documented way to mean no filter), so a missing "all" is the normal transformation. A language slug that is
	 * gone is never accepted here (see allows() for the one case in which it is), and a term query keeps "lang" as it is, so nothing may be missing there.
	 *
	 * @param array<mixed>          $variables          The query variables.
	 * @param array<string, string> $args               The arguments that were given.
	 * @param bool                  $all_may_be_missing Whether a missing "all" is Polylang's normal transformation of a post query.
	 */
	public static function holds( array $variables, array $args, bool $all_may_be_missing = false ): bool {
		foreach ( $args as $name => $value ) {
			if ( array_key_exists( $name, $variables ) ) {
				if ( $variables[ $name ] !== $value ) {
					return false;
				}

				continue;
			}

			if ( ! $all_may_be_missing || 'all' !== $value ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether the variables of a query of POSTS still carry the arguments of this scope: as holds() says them, and in addition a request language that is gone when the provider says, for every post
	 * type that the query lists, that the type is not translated (then Polylang's own query left the filter out because it has nothing to filter). A type that is translated, unknown, or a list in which
	 * one is, is a refusal; nothing is asked of the provider when the language is there, when it is the normal "all", or when the arguments are not the ones of the scope.
	 *
	 * @param array<mixed>       $variables The query variables.
	 * @param array<int, string> $types     The post types that the query lists.
	 *
	 * @phpstan-param list<string> $types
	 */
	public function allows( array $variables, array $types ): bool {
		$args = $this->args();

		if ( self::holds( $variables, $args, true ) ) {
			return true;
		}

		foreach ( $args as $name => $value ) {
			if ( array_key_exists( $name, $variables ) ) {
				if ( $variables[ $name ] !== $value ) {
					return false;
				}

				continue;
			}

			if ( 'all' !== $value && ! $this->untranslated( $types ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether the provider says, for every one of the post types, that it is not translated. Asked once for each type in the life of this query (the answer is kept), with the scope and the provider
	 * checked before and after: a change while the facts are asked is a refusal and nothing is kept.
	 *
	 * @param array<int, string> $types The post types.
	 *
	 * @phpstan-param list<string> $types
	 */
	private function untranslated( array $types ): bool {
		if ( null === $this->language || array() === $types || ! $this->unchanged() ) {
			return false;
		}

		foreach ( $types as $type ) {
			if ( ! array_key_exists( $type, $this->facts ) ) {
				$answer = $this->language->translated( TypeTranslation::POST_TYPE, $type );

				if ( null === $answer || ! $this->unchanged() ) {
					return false;
				}

				$this->facts[ $type ] = $answer;
			}

			if ( $this->facts[ $type ] ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether the scope and the provider are still the ones that were read when this object was made: the service reads them again at every step (the scope, the arguments, the bracket, a type fact),
	 * and what the stored choice or the detected provider says may change between two reads. A change is never followed: the query is not given an answer it was not made for.
	 *
	 * @phpstan-impure
	 */
	private function unchanged(): bool {
		return null !== $this->language && $this->language->scope() === $this->scope && $this->language->state() === $this->state;
	}

	/**
	 * Whether the arguments agree with the request language that the frame was captured with: only a first, cheap check (Polylang's argument is a slug, and a slug that is not the one of the frame is a
	 * refusal at once); it is NOT proof that the language is the same (that is the verification of the frame, which compares the request identity with its authoritative locale). Without a frame, or
	 * for any scope but the request of Polylang, there is nothing to compare.
	 *
	 * @param array<string, string> $args What the provider gave.
	 */
	private function slug_agrees( array $args ): bool {
		if ( null === $this->frame || Prefs::SCOPE_REQUEST !== $this->scope || State::POLYLANG !== $this->state ) {
			return true;
		}

		return null !== $this->frame->slug && ( $args['lang'] ?? null ) === $this->frame->slug;
	}

	/**
	 * Whether the arguments are the ones the scope can have: none (a bracket scope, WPML), or exactly "lang" with a language slug; for Polylang the scope "all" is "lang" = "all", and the scope of
	 * the request needs a language of the request (empty arguments would be the rows of every language).
	 *
	 * @param array<mixed> $args What the provider gave.
	 */
	private function usable( array $args ): bool {
		if ( array() === $args ) {
			return State::POLYLANG !== $this->state;
		}

		if ( array( 'lang' ) !== array_keys( $args ) || ! Language::is_slug( $args['lang'] ) ) {
			return false;
		}

		return Prefs::SCOPE_ALL !== $this->scope || 'all' === $args['lang'];
	}
}
