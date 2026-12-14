<?php
/**
 * WPML behind its documented hooks.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Multilingual;

use Closure;
use MagneroSEO\Domain\Multilingual\Answer;
use MagneroSEO\Domain\Multilingual\Identity;
use MagneroSEO\Domain\Multilingual\Language;
use MagneroSEO\Domain\Multilingual\State;
use stdClass;
use Throwable;

/**
 * WPML through the filters "wpml_post_language_details", "wpml_element_language_details" and "wpml_current_language" and the action "wpml_switch_language" only. This is an ADAPTER CONTRACT
 * written from the official documentation of those hooks; no WPML package was run (the real WPML acceptance is open).
 *
 *  - a post: one call, "wpml_post_language_details" with the post ID; the record has to carry the language code AND the locale as valid strings (Answer::details). An error object, a missing
 *    member or any other shape is UNRESOLVED;
 *  - a term: one call, "wpml_element_language_details" with the TERM TAXONOMY ID as element_id and the taxonomy slug as element_type (never the term ID, never a post ID). The documented answer is
 *    not known to carry a locale, and no way from a language code to a locale is documented, so a record without an authoritative locale is UNRESOLVED. This is not finished WPML term support;
 *  - the request: one call, "wpml_current_language" (the code only; "all" is no single language). The locale of a request is not invented, the identity carries the slug alone;
 *  - the list of languages is NOT asked for (null): "wpml_active_languages" is only valid after the main query, and the layer does not call it early;
 *  - the scope of a query is ScopeGuard's switch around the run of the query (no query argument).
 *
 * No answer is a permission, and no failure becomes a language.
 */
final class WpmlProvider implements Provider {

	private const TAXONOMY_PATTERN = '/\A[a-z0-9_-]{1,32}\z/D';

	/**
	 * Creates the provider.
	 *
	 * @param Functions  $functions The counted door.
	 * @param ScopeGuard $guard     The guard of the all-languages scope, made for the version of WPML.
	 */
	public function __construct( private readonly Functions $functions, private readonly ScopeGuard $guard ) {
	}

	/**
	 * The provider state.
	 */
	public function id(): string {
		return State::WPML;
	}

	/**
	 * The language of a post.
	 *
	 * @param int $post_id The post ID.
	 */
	public function post( int $post_id ): Identity {
		if ( $post_id < 1 ) {
			return Identity::unresolved( State::WPML );
		}

		try {
			return Answer::details( State::WPML, $this->functions->filter( 'wpml_post_language_details', null, array( $post_id ) ) );
		} catch ( Throwable ) {
			return Identity::unresolved( State::WPML );
		}
	}

	/**
	 * The language of a term: asked by the term taxonomy ID and the taxonomy slug.
	 *
	 * @param int    $term_id          Not used by WPML.
	 * @param int    $term_taxonomy_id The term taxonomy ID.
	 * @param string $taxonomy         The taxonomy slug.
	 */
	public function term( int $term_id, int $term_taxonomy_id, string $taxonomy ): Identity {
		unset( $term_id );

		if ( $term_taxonomy_id < 1 || 1 !== preg_match( self::TAXONOMY_PATTERN, $taxonomy ) ) {
			return Identity::unresolved( State::WPML );
		}

		try {
			$record = $this->functions->filter(
				'wpml_element_language_details',
				null,
				array(
					array(
						'element_id'   => $term_taxonomy_id,
						'element_type' => $taxonomy,
					),
				)
			);

			// The documented answer is an object; only its two members count and nothing is derived from a language code.
			return Answer::details( State::WPML, $record instanceof stdClass ? get_object_vars( $record ) : $record );
		} catch ( Throwable ) {
			return Identity::unresolved( State::WPML );
		}
	}

	/**
	 * The language of the request, by its code alone.
	 */
	public function request(): Identity {
		try {
			return Answer::request( State::WPML, $this->functions->filter( 'wpml_current_language', null ) );
		} catch ( Throwable ) {
			return Identity::unresolved( State::WPML );
		}
	}

	/**
	 * Not asked for: the list of active languages is only valid after the main query.
	 *
	 * @return list<Language>|null
	 */
	public function languages(): ?array {
		return null;
	}

	/**
	 * WPML scopes by switching, not by a query argument.
	 *
	 * @param string $scope Prefs::SCOPE_REQUEST or Prefs::SCOPE_ALL.
	 * @return array<string, string>
	 */
	public function query_args( string $scope ): array {
		unset( $scope );

		return array();
	}

	/**
	 * Runs the callback with the all-languages scope open while it runs.
	 *
	 * @param string  $scope Prefs::SCOPE_REQUEST or Prefs::SCOPE_ALL.
	 * @param Closure $query The callback.
	 */
	public function scoped( string $scope, Closure $query ): mixed {
		return $this->guard->run( $scope, $query );
	}
}
