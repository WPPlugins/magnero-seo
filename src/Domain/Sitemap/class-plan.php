<?php
/**
 * The one sitemap index plan of all sources.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Sitemap;

use Generator;
use InvalidArgumentException;

/**
 * The window metadata of every source merged into ONE sitemap index, as an immutable value, so that the limits of an
 * index are kept once for the whole site and never once per source.
 *
 * Input: a map from a source name to the list of that source's windows, in the order the caller wants the sources to
 * appear in the index. The names are the ones of the route layer and nothing else: "posts:{post type}",
 * "taxonomies:{taxonomy}" and "users" (a name such as "terms:category" is not one of them). A subtype is judged by
 * Route::posts() and Route::taxonomies(), so a name Route would refuse is refused here, and the token by Route::index().
 * Each source is a real list of Window values whose first window starts after id 0 and whose every next window starts
 * after the last id of the one before; an empty list is a valid source. Nothing is converted, sorted or repaired: a
 * name, a list, a value or a chain that is not exactly that raises an InvalidArgumentException with a fixed sentence
 * that holds no value.
 *
 * The page of a child file is its position in its own source, counted from 1: page numbers start again at 1 for every
 * source, while the number of child files of the index is one count for all of them. The same Window is therefore
 * reached by the route of its source and page, and the index names that route's URL with the Window's lastmod.
 *
 * Two kinds of limits are kept apart. The limits of a CHILD file (Limits::$max_entries and Limits::$max_bytes: what a
 * partition was told to fill a file with, for example one URL per file in a test) are only checked against every
 * window as it is, a window over them is a CapacityError (file entries or file bytes), and they never shrink the index.
 * The limits of the INDEX are Limits::$max_windows, the number of child files of ALL the sources together, and
 * Limits::$max_index_bytes, the length of the whole serialized index. More child files than the first is
 * CapacityError::windows() with the total that is needed; an index longer than the second is the CapacityError of
 * XmlWriter::write_index(), which measures the real document (UTF-8, escaping, header and footer) and is the only
 * measure there is. A problem of the address or of the input is judged before any limit, and the child limits before the
 * number of child files; the first problem in the order of the sources wins.
 *
 * count is the number of child files of the index and bytes the exact length of the serialized index, header and
 * footer included, as XmlWriter measured it while the plan was made; neither is estimated. A plan without any window is
 * valid, with count 0 and bytes 0 and no entry: there is no empty sitemap XML, it is never produced here, and what
 * answers a request for it is a decision of the server.
 *
 * A plan holds its own copy of the windows and the address it names them under: it holds no XML, no list of entries, no
 * storage, no clock and no WordPress. The sources are checked exactly as they were given and then copied by value into
 * new arrays, the map and every list, so that no slot of what the plan holds is a PHP reference. That matters because a
 * readonly property does not protect an array whose slot is a reference: a map slot bound with &$list or a list slot
 * bound with &$window stays shared with the caller's variable, and with every copy of the array that is read back from
 * sources(). Such a reference is accepted when its value is valid, and nothing the caller does with its arrays or its
 * variables afterwards, nor with an array it read back, reaches the plan. The Window objects themselves are shared: a
 * Window is final and readonly, so a shared handle cannot change. The plan says nothing about where the windows came
 * from or whether the objects have changed since; that is for whoever builds and keeps plans.
 */
final class Plan {

	/**
	 * The name of the source of the users.
	 */
	private const KEY_USERS = 'users';

	/**
	 * The start of the name of a source of one post type.
	 */
	private const PREFIX_POSTS = 'posts:';

	/**
	 * The start of the name of a source of one taxonomy.
	 */
	private const PREFIX_TAXONOMIES = 'taxonomies:';

	/**
	 * Creates the plan; use create().
	 *
	 * @param array<string, Window[]> $windows  The windows of each source, as they were given and checked.
	 * @param string                  $home_url The absolute home URL the child files are named under.
	 * @param string|null             $token    The generation token of the child routes, null for none.
	 * @param bool                    $pretty   True for the path form of the URLs, false for the flat query form.
	 * @param int                     $count    Child files of the index, all sources together.
	 * @param int                     $bytes    Bytes of the serialized index, 0 for a plan without a window.
	 */
	private function __construct(
		private readonly array $windows,
		private readonly string $home_url,
		private readonly ?string $token,
		private readonly bool $pretty,
		public readonly int $count,
		public readonly int $bytes,
	) {
	}

	/**
	 * Checks the sources against the limits and makes the plan. The index is measured by XmlWriter::write_index() before
	 * the plan is returned, so a plan that exists fits its limits. The sources are checked as they were given and kept as
	 * independent copies of their values, with no PHP reference in any slot.
	 *
	 * @param array<string, Window[]> $sources  The windows of each source by name, in the order of the index, each a list from the first window on.
	 * @param string                  $home_url The absolute home URL, with its port and path as they are.
	 * @param Limits                  $limits   The child file limits and the index limits.
	 * @param string|null             $token    The generation token of the child routes, null for none.
	 * @param bool                    $pretty   True for the path form of the URLs, false for the flat query form.
	 * @return self The plan.
	 * @throws InvalidArgumentException When the home URL, the token, a source name, a list, a value or a chain is not valid, or a child URL is not an acceptable loc.
	 * @throws CapacityError            When a window is over the child file limits, the child files are more than an index may name, or the index is over its byte limit.
	 */
	public static function create( array $sources, string $home_url, Limits $limits, ?string $token = null, bool $pretty = true ): self {
		self::check_address( $home_url, $token, $pretty );

		$total = self::check_sources( $sources, $limits );

		if ( $total > $limits->max_windows ) {
			$error = CapacityError::windows( $total, $limits->max_windows );

			throw $error;
		}

		$owned = self::owned( $sources );

		if ( 0 === $total ) {
			return new self( $owned, $home_url, $token, $pretty, 0, 0 );
		}

		$discard = static function ( string $piece ): void {
			unset( $piece );
		};

		$written = XmlWriter::write_index( $discard, self::entries( $owned, $home_url, $pretty, $token ), $limits );

		return new self( $owned, $home_url, $token, $pretty, $written['count'], $written['bytes'] );
	}

	/**
	 * The windows of every source, the same lists that were given, in the same order. The arrays are the plan's own
	 * copies, with no reference in any slot, so changing what is returned changes nothing in the plan.
	 *
	 * @return array<string, Window[]>
	 */
	public function sources(): array {
		return $this->windows;
	}

	/**
	 * The entries of the index: one per window, source after source in the order of the plan and each source from its
	 * page 1, the loc being the URL of that child route under the home URL of the plan (with its token, in its path or
	 * flat form) and the lastmod the one of the window. No entry has an id or images. Nothing is held: the entries are
	 * made one at a time, and the "&" of a flat URL is escaped once, by the writer.
	 *
	 * @return Generator<int, Entry, mixed, void>
	 */
	public function index_entries(): Generator {
		return self::entries( $this->windows, $this->home_url, $this->pretty, $this->token );
	}

	/**
	 * The window of a child route, the very object the plan holds, or null. Only a route of a post type, a taxonomy or
	 * the users that carries exactly the token of the plan (none for none) and names a page that exists in a source of
	 * the plan has one: the index and its alias, another token, an unknown source and a page after the last are null.
	 *
	 * @param Route $route The route of a request.
	 */
	public function child( Route $route ): ?Window {
		$key = self::key_of( $route );

		if ( null === $key || $route->token !== $this->token ) {
			return null;
		}

		$windows = $this->windows[ $key ] ?? array();

		return $windows[ $route->page - 1 ] ?? null;
	}

	/**
	 * Checks the home URL and the token the way the index route builds them, so a plan without any window is judged
	 * as well.
	 *
	 * @param string      $home_url The absolute home URL.
	 * @param string|null $token    The generation token, null for none.
	 * @param bool        $pretty   True for the path form, false for the flat query form.
	 * @throws InvalidArgumentException When the home URL or the token is not valid.
	 */
	private static function check_address( string $home_url, ?string $token, bool $pretty ): void {
		Route::index( $token )->url( $home_url, $pretty );
	}

	/**
	 * Checks every source, name, list, window and chain, and the child file limits of every window, and counts the
	 * windows of all the sources together. The count is never started again for a source.
	 *
	 * @param array<array-key, mixed> $sources The sources as they were given.
	 * @param Limits                  $limits  The child file limits.
	 * @return int Windows of all the sources.
	 * @throws InvalidArgumentException When a name, a list, a value or a chain is not valid.
	 * @throws CapacityError            When a window is over the entries or the bytes a child file may hold.
	 */
	private static function check_sources( array $sources, Limits $limits ): int {
		$total = 0;

		foreach ( $sources as $key => $windows ) {
			// A key that is not a string (PHP makes an integer of "12") is no source name: it is judged as an empty one.
			self::route_of( is_string( $key ) ? $key : '', 1, null );

			if ( ! is_array( $windows ) || ! array_is_list( $windows ) ) {
				$error = new InvalidArgumentException( 'Every source of a sitemap plan must be a list of windows.' );

				throw $error;
			}

			$previous = 0;

			foreach ( $windows as $window ) {
				if ( ! $window instanceof Window ) {
					$error = new InvalidArgumentException( 'A sitemap plan holds Window values only.' );

					throw $error;
				}

				if ( $window->after_id !== $previous ) {
					$error = new InvalidArgumentException( 'The windows of a source must follow each other: the first after id 0, every other after the last id of the one before.' );

					throw $error;
				}

				if ( $window->count > $limits->max_entries ) {
					$error = CapacityError::file_entries( $window->count, $limits->max_entries );

					throw $error;
				}

				if ( $window->bytes > $limits->max_bytes ) {
					$error = CapacityError::file_bytes( $window->bytes, $limits->max_bytes );

					throw $error;
				}

				$previous = $window->last_id;

				++$total;
			}
		}

		return $total;
	}

	/**
	 * The checked sources as independent arrays: the map and every list are rebuilt by value, in the same order and under
	 * the same keys, so no slot of the result is a PHP reference and none is shared with the caller's variables.
	 *
	 * @param array<string, Window[]> $sources The checked sources.
	 * @return array<string, Window[]>
	 */
	private static function owned( array $sources ): array {
		$owned = array();

		foreach ( $sources as $key => $windows ) {
			$list = array();

			foreach ( $windows as $window ) {
				$list[] = $window;
			}

			$owned[ $key ] = $list;
		}

		return $owned;
	}

	/**
	 * The index entries of the sources, lazily, each source counted from its page 1.
	 *
	 * @param array<string, Window[]> $sources  The checked sources.
	 * @param string                  $home_url The absolute home URL.
	 * @param bool                    $pretty   True for the path form of the URLs, false for the flat query form.
	 * @param string|null             $token    The generation token of the child routes, null for none.
	 * @return Generator<int, Entry, mixed, void>
	 * @throws InvalidArgumentException When a child URL is not an acceptable loc (a home URL that is too long, for one).
	 */
	private static function entries( array $sources, string $home_url, bool $pretty, ?string $token ): Generator {
		foreach ( $sources as $key => $windows ) {
			$page = 0;

			foreach ( $windows as $window ) {
				++$page;

				yield Entry::create( null, self::route_of( $key, $page, $token )->url( $home_url, $pretty ), $window->lastmod );
			}
		}
	}

	/**
	 * The route of a page of a source.
	 *
	 * @param string      $key   The name of the source.
	 * @param int         $page  The page, from 1.
	 * @param string|null $token The generation token, null for none.
	 * @throws InvalidArgumentException When the name is none of the three forms, or its subtype, the page or the token is not valid.
	 */
	private static function route_of( string $key, int $page, ?string $token ): Route {
		if ( self::KEY_USERS === $key ) {
			return Route::users( $page, $token );
		}

		if ( str_starts_with( $key, self::PREFIX_POSTS ) ) {
			return Route::posts( substr( $key, strlen( self::PREFIX_POSTS ) ), $page, $token );
		}

		if ( str_starts_with( $key, self::PREFIX_TAXONOMIES ) ) {
			return Route::taxonomies( substr( $key, strlen( self::PREFIX_TAXONOMIES ) ), $page, $token );
		}

		throw new InvalidArgumentException( 'A source of a sitemap plan is named posts:{type}, taxonomies:{taxonomy} or users.' );
	}

	/**
	 * The name of the source a child route belongs to, null for the index.
	 *
	 * @param Route $route The route.
	 */
	private static function key_of( Route $route ): ?string {
		if ( Route::KIND_USERS === $route->kind ) {
			return self::KEY_USERS;
		}

		if ( Route::KIND_POSTS === $route->kind ) {
			return self::PREFIX_POSTS . $route->subtype;
		}

		if ( Route::KIND_TAXONOMIES === $route->kind ) {
			return self::PREFIX_TAXONOMIES . $route->subtype;
		}

		return null;
	}
}
