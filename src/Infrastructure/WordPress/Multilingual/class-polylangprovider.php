<?php
/**
 * Polylang behind its documented functions.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Multilingual;

use Closure;
use MagneroSEO\Domain\Multilingual\Answer;
use MagneroSEO\Domain\Multilingual\Identity;
use MagneroSEO\Domain\Multilingual\Language;
use MagneroSEO\Domain\Multilingual\Prefs;
use MagneroSEO\Domain\Multilingual\State;
use Throwable;

/**
 * Polylang through pll_get_post_language(), pll_get_term_language(), pll_current_language() and pll_languages_list() only, each asked for one field at a time ("slug", "locale"), so the identity
 * and the locale are two answers and the locale is never made from the slug. Nothing reaches the inner model of the plugin.
 *
 * The budget is fixed and counted by Functions: at most 2 calls for an object (the slug, and only when it is a language, the locale), at most 2 for the request, 1 for the list of languages and
 * none for an invalid ID. A slug answer of false is "no language" (NEUTRAL) and ends the asking; a slug that is not false and not a valid slug is unusable and also ends it (UNRESOLVED). Any
 * Throwable (a missing function, an Error) is UNRESOLVED. The query scope of Polylang is the "lang" query argument: "all" lifts its language filter, a slug filters to that language.
 *
 * As an optional ability (TypeTranslation) it also says whether Polylang manages languages for a post type or a taxonomy, through the two documented functions pll_is_translated_post_type() and
 * pll_is_translated_taxonomy(): one call, true or false only from a boolean answer, unknown (null) for anything else.
 */
final class PolylangProvider implements Provider, TypeTranslation {

	/**
	 * Creates the provider.
	 *
	 * @param Functions $functions The counted door.
	 */
	public function __construct( private readonly Functions $functions ) {
	}

	/**
	 * The provider state.
	 */
	public function id(): string {
		return State::POLYLANG;
	}

	/**
	 * The language of a post.
	 *
	 * @param int $post_id The post ID.
	 */
	public function post( int $post_id ): Identity {
		return $post_id < 1 ? Identity::unresolved( State::POLYLANG ) : $this->of( 'pll_get_post_language', $post_id );
	}

	/**
	 * The language of a term (Polylang asks for the term ID).
	 *
	 * @param int    $term_id          The term ID.
	 * @param int    $term_taxonomy_id Not used by Polylang.
	 * @param string $taxonomy         Not used by Polylang.
	 */
	public function term( int $term_id, int $term_taxonomy_id, string $taxonomy ): Identity {
		unset( $term_taxonomy_id, $taxonomy );

		return $term_id < 1 ? Identity::unresolved( State::POLYLANG ) : $this->of( 'pll_get_term_language', $term_id );
	}

	/**
	 * The language of the request: false means none (an admin screen of all languages, a REST or cron request).
	 */
	public function request(): Identity {
		return $this->of( 'pll_current_language', null );
	}

	/**
	 * Whether Polylang manages languages for a post type or a taxonomy, as its documented pll_is_translated_post_type() and pll_is_translated_taxonomy() say: one call. True and false only when the
	 * function answered a boolean; an error, a missing function, an answer that is not a boolean, an empty name or a kind that is not known is unknown (null), never "not translated".
	 *
	 * @param string $kind One of TypeTranslation::POST_TYPE and TypeTranslation::TAXONOMY.
	 * @param string $name The name of the post type or the taxonomy.
	 */
	public function translated( string $kind, string $name ): ?bool {
		$function_name = match ( $kind ) {
			TypeTranslation::POST_TYPE => 'pll_is_translated_post_type',
			TypeTranslation::TAXONOMY => 'pll_is_translated_taxonomy',
			default => null,
		};

		if ( null === $function_name || '' === $name ) {
			return null;
		}

		try {
			$answer = $this->functions->call( $function_name, array( $name ) );
		} catch ( Throwable ) {
			return null;
		}

		return is_bool( $answer ) ? $answer : null;
	}

	/**
	 * The languages by their identity: one call, no locale.
	 *
	 * @return list<Language>|null
	 */
	public function languages(): ?array {
		try {
			$list = $this->functions->call( 'pll_languages_list', array( array( 'fields' => 'slug' ) ) );
		} catch ( Throwable ) {
			return null;
		}

		if ( ! is_array( $list ) || ! array_is_list( $list ) ) {
			return null;
		}

		$languages = array();

		foreach ( $list as $slug ) {
			$language = Language::slug_only( $slug );

			if ( null === $language ) {
				return null;
			}

			$languages[] = $language;
		}

		return $languages;
	}

	/**
	 * The "lang" query argument of the scope: "all" for every language, the slug of the request's language for the request scope (nothing when the request has none).
	 *
	 * @param string $scope Prefs::SCOPE_REQUEST or Prefs::SCOPE_ALL.
	 * @return array<string, string>
	 */
	public function query_args( string $scope ): array {
		if ( Prefs::SCOPE_ALL === $scope ) {
			return array( 'lang' => 'all' );
		}

		try {
			$slug = $this->functions->call( 'pll_current_language', array( 'slug' ) );
		} catch ( Throwable ) {
			return array();
		}

		return Language::is_slug( $slug ) ? array( 'lang' => $slug ) : array();
	}

	/**
	 * Polylang's scope is the query argument, so the callback just runs.
	 *
	 * @param string  $scope Prefs::SCOPE_REQUEST or Prefs::SCOPE_ALL.
	 * @param Closure $query The callback.
	 */
	public function scoped( string $scope, Closure $query ): mixed {
		unset( $scope );

		return $query();
	}

	/**
	 * Asks one documented function for the slug and then, when there is a language, for the locale.
	 *
	 * @param string   $function_name pll_get_post_language, pll_get_term_language or pll_current_language.
	 * @param int|null $id            The object ID, null for the request.
	 */
	private function of( string $function_name, ?int $id ): Identity {
		try {
			$slug = $this->functions->call( $function_name, null === $id ? array( 'slug' ) : array( $id, 'slug' ) );

			if ( false === $slug ) {
				return Answer::pair( State::POLYLANG, false, false );
			}

			if ( ! Language::is_slug( $slug ) ) {
				return Identity::unresolved( State::POLYLANG );
			}

			$locale = $this->functions->call( $function_name, null === $id ? array( 'locale' ) : array( $id, 'locale' ) );

			return Answer::pair( State::POLYLANG, $slug, $locale );
		} catch ( Throwable ) {
			return Identity::unresolved( State::POLYLANG );
		}
	}
}
