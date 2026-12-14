<?php
/**
 * What the multilingual layer needs from one provider.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Multilingual;

use Closure;
use MagneroSEO\Domain\Multilingual\Identity;
use MagneroSEO\Domain\Multilingual\Language;

/**
 * One multilingual plugin behind the narrow documented API (Functions). A provider never reads a plugin's inner model, never derives a locale from a slug, never turns a failure into a language
 * (every error and every unusable answer is an UNRESOLVED identity), and never decides who may see content: a language answer says nothing about visibility, and nothing here is permission.
 */
interface Provider {

	/**
	 * The provider state that names it (State::POLYLANG, State::WPML).
	 */
	public function id(): string;

	/**
	 * The language of a post, by its post ID.
	 *
	 * @param int $post_id The post ID (never a term ID or a term taxonomy ID).
	 */
	public function post( int $post_id ): Identity;

	/**
	 * The language of a term. A provider asks with the identifier its documented API wants: the term ID, or the term taxonomy ID with the taxonomy slug. The three are never mixed up.
	 *
	 * @param int    $term_id          The term ID.
	 * @param int    $term_taxonomy_id The term taxonomy ID of the same term.
	 * @param string $taxonomy         The taxonomy slug of the same term.
	 */
	public function term( int $term_id, int $term_taxonomy_id, string $taxonomy ): Identity;

	/**
	 * The language of the request being served.
	 */
	public function request(): Identity;

	/**
	 * Every language the provider lists, or null when it cannot be listed (an unusable answer, or a provider whose listing is not asked for).
	 *
	 * @return list<Language>|null
	 */
	public function languages(): ?array;

	/**
	 * The query arguments that give a sitemap query the scope. Empty when the provider scopes by running the query inside a scope instead (see scoped()).
	 *
	 * @param string $scope Prefs::SCOPE_REQUEST or Prefs::SCOPE_ALL.
	 * @return array<string, string>
	 */
	public function query_args( string $scope ): array;

	/**
	 * Runs a query callback with the scope open while it runs, and leaves no global state behind, whatever the callback does.
	 *
	 * @param string  $scope Prefs::SCOPE_REQUEST or Prefs::SCOPE_ALL.
	 * @param Closure $query The callback that runs the query; its answer is handed back.
	 *
	 * @throws \RuntimeException When the scope cannot be opened safely: the callback is then not run.
	 */
	public function scoped( string $scope, Closure $query ): mixed;
}
