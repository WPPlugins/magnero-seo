<?php
/**
 * Which contributors already printed their nodes in the graph of this page.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Schema\Advanced;

/**
 * The one small piece of shared state of the composition of the page graph: after the schema head output has really printed a graph that holds the
 * nodes of a contributor (NodeContributor), it takes that contributor here, and the contributor's own script, which runs later in wp_head, then prints
 * nothing for this page. Until a contributor is taken, its own script prints exactly as it always did, so a graph that could not be validated, encoded
 * or printed loses nothing.
 *
 * The state is scoped to the blog, the queried object and the address of the page (scope()), so a taken contributor can never silence another page, another
 * object of the same request (a second loop, a feed item) or another site of a network. It is only ever written by take(), which only the head output
 * calls and only after it echoed the script; a preview in the admin or in a tool never calls it. It lives for one request, holds at most eight scopes and
 * is never stored.
 */
final class Composition {

	/**
	 * Most scopes kept in one request.
	 */
	private const MAX_SCOPES = 8;

	/**
	 * The contributors taken, by scope and key.
	 *
	 * @var array<string, array<string, true>>
	 */
	private static array $taken = array();

	/**
	 * The scope of a page: the blog, the queried object and the address of the page.
	 *
	 * @param string|null $url The address of the page, as the shared resolution gives it.
	 */
	public static function scope( ?string $url ): string {
		return get_current_blog_id() . '|' . get_queried_object_id() . '|' . ( $url ?? '' );
	}

	/**
	 * Marks a contributor as printed in the graph of a page.
	 *
	 * @param string $key   The key of the contributor.
	 * @param string $scope The scope of the page.
	 */
	public static function take( string $key, string $scope ): void {
		if ( ! isset( self::$taken[ $scope ] ) && count( self::$taken ) >= self::MAX_SCOPES ) {
			array_shift( self::$taken );
		}

		self::$taken[ $scope ][ $key ] = true;
	}

	/**
	 * Whether a contributor was printed in the graph of a page.
	 *
	 * @param string $key   The key of the contributor.
	 * @param string $scope The scope of the page.
	 */
	public static function taken( string $key, string $scope ): bool {
		return true === ( self::$taken[ $scope ][ $key ] ?? false );
	}

	/**
	 * Forgets everything (the state of one request; for a caller that runs several in one process).
	 */
	public static function reset(): void {
		self::$taken = array();
	}
}
