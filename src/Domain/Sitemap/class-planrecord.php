<?php
/**
 * The bounded, strictly checked stored form of the windows of one sitemap source.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Sitemap;

use InvalidArgumentException;

/**
 * Turns the windows of one source into a small array of scalars that any keeper can store, and back into Window values, with
 * every check made again on the way back: what a keeper returns is never trusted, so a record that was damaged, written by
 * another version of the format, cut, edited by hand or filled by something else is a miss (null) and never a partial list.
 *
 * What it is: a pure, stateless pair of functions. It reads no setting, request, clock or global, calls no hook and keeps
 * nothing between calls; it makes no claim about where or for how long a record is kept.
 *
 * The record: {"v": 1, "w": [[after_id, last_id, count, bytes, lastmod|null], ...]}, exactly those two keys, the list in order.
 * It holds whole numbers, one canonical lastmod or null per window, and nothing else: no entry, URL, title, name or setting. A
 * list of more than MAX_WINDOWS windows is not stored (encode() gives null): it is bounded on purpose, and a source that big
 * is simply walked every time. An empty list is a valid record (a source without an accepted entry).
 *
 * On the way back every window is made with Window::create() (so its ids, counts, bytes and lastmod keep the rules of a window)
 * and the chain is checked (the first window starts after id 0, every next one after the last id of the one before), so a record
 * that decodes is one a plan could have been built from. The limits of a particular index are applied later, by the plan.
 */
final class PlanRecord {

	/**
	 * The version of the format; a record of another version is a miss.
	 */
	public const VERSION = 1;

	/**
	 * The most windows a record holds: 2,000 child files (a hundred times the size of an ordinary large site's list).
	 */
	public const MAX_WINDOWS = 2000;

	/**
	 * The record of a list of windows, or null when the list is too long to be kept.
	 *
	 * @param Window[] $windows The windows of a source in order.
	 * @return array{v: int, w: list<array{int, int, int, int, string|null}>}|null
	 */
	public static function encode( array $windows ): ?array {
		if ( count( $windows ) > self::MAX_WINDOWS ) {
			return null;
		}

		$list = array();

		foreach ( $windows as $window ) {
			$list[] = array( $window->after_id, $window->last_id, $window->count, $window->bytes, $window->lastmod );
		}

		return array(
			'v' => self::VERSION,
			'w' => $list,
		);
	}

	/**
	 * The windows of a record, or null when it is not exactly a valid record of this version.
	 *
	 * @param mixed $record What a keeper returned, any type.
	 * @return Window[]|null The windows in order, or null.
	 */
	public static function decode( mixed $record ): ?array {
		if ( ! is_array( $record ) || array( 'v', 'w' ) !== array_keys( $record ) || self::VERSION !== $record['v'] ) {
			return null;
		}

		$list = $record['w'];

		if ( ! is_array( $list ) || ! array_is_list( $list ) || count( $list ) > self::MAX_WINDOWS ) {
			return null;
		}

		$windows  = array();
		$previous = 0;

		foreach ( $list as $row ) {
			$window = self::window( $row, $previous );

			if ( null === $window ) {
				return null;
			}

			$windows[] = $window;
			$previous  = $window->last_id;
		}

		return $windows;
	}

	/**
	 * One window of a row, or null when the row is not five values that make a window that follows the previous one.
	 *
	 * @param mixed $row      The candidate row.
	 * @param int   $previous The last id of the window before, 0 for the first.
	 */
	private static function window( mixed $row, int $previous ): ?Window {
		if ( ! is_array( $row ) || ! array_is_list( $row ) || 5 !== count( $row ) ) {
			return null;
		}

		[$after_id, $last_id, $count, $bytes, $lastmod] = $row;

		if ( ! is_int( $after_id ) || ! is_int( $last_id ) || ! is_int( $count ) || ! is_int( $bytes ) || ( null !== $lastmod && ! is_string( $lastmod ) ) || $after_id !== $previous ) {
			return null;
		}

		try {
			return Window::create( $after_id, $last_id, $count, $bytes, $lastmod );
		} catch ( InvalidArgumentException ) {
			return null;
		}
	}
}
