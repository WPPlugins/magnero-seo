<?php
/**
 * Keeps the lazy-loader of WordPress from loading the term meta of everything it has queued while a scope answers reads.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Sitemap;

use Closure;
use MagneroSEO\Domain\Sitemap\SourceError;
use Throwable;
use WP_Hook;
use wpdb;

/**
 * WordPress queues the terms of the posts of a query (wp_queue_posts_for_term_meta_lazyload(), the term queries) in its
 * metadata lazy-loader, and hooks the loader on "get_term_metadata" at priority 10. The callback of the loader
 * (WP_Metadata_Lazyloader::lazyload_meta_callback()) ignores the value it is given: on the first read of ANY term meta it loads
 * the whole meta of ALL the queued terms into the cache with one statement and resets the queue. That runs before the filter
 * of a scope (which sits at the very last priority and cannot stop it, because a hook runs every callback), so a scope that
 * answers a single read of a measured key from bounded rows would still make that read load whatever the queue holds. This
 * class closes that gap and nothing else.
 *
 * While at least one protection is open, the loader callback is replaced in its own slot of the hook by a wrapper. The slot is
 * not moved: the unique ID, the priority, the number of accepted arguments and the position among the other callbacks of
 * the same priority stay what they were (the callbacks are edited in place, never removed and added again), so the order of
 * every other callback is untouched. The wrapper does one thing: for a single read of a protected key of a protected term it
 * returns the value it was given, as the callback does when nothing is queued, and for every other read it calls the original
 * callback with the very arguments it was called with, so an unscoped read, a read of all the meta, a read of another key
 * or of another term loads and resets exactly what core would. The queue itself is never read, reset, emptied or written here.
 *
 * Core re-hooks its callback with add_filter() every time something is queued (and removes it when the queue is reset), which
 * would put the plain callback back over a wrapper. The action "metadata_lazyloader_queued_objects" runs right after that, so
 * a callback of this class on it wraps the callback again before anything can read; a queue that is created while a scope runs
 * is therefore covered for the next read. Core's own removal of the callback (a reset by an unscoped read) is core's business and
 * is respected: nothing here puts a removed callback back.
 *
 * Protections nest and overlap: they are kept by token, a read is protected while any open protection covers it, and the
 * hook is only restored when the last protection closes. When it is restored, each slot gets its original callback back only if it
 * still holds the wrapper of this class (by identity); a slot that core removed, or that another plugin replaced, is left alone.
 * Everything this class adds (the action callback) is removed by its own reference, whatever way the scope ends.
 *
 * The hook is inspected before anything changes. A shape that this class does not understand (the hook is not a WP_Hook, a
 * callback entry has no function or no integer count of arguments) fails with the fixed SourceError QUERY_FAILED, so no read
 * runs unprotected on a guess. No reflection and no private state of core is used: the callbacks of a WP_Hook are its public
 * property.
 *
 * Site lifetime. A protection may carry the frame of the term tables it was opened for (a MetaSiteFrame; the term meta scope always
 * passes the one it holds). The frame is proved to be a frame of the term tables of the global database and to hold before anything
 * is changed (the fixed SourceError ORDER_BROKEN otherwise), and it is kept with the token: a read is protected only by tokens whose
 * frame holds right now, so an old protection of another site never suppresses the loader for a term and a key that happen to carry
 * the same numbers on this one. A protection opened without a frame (the argument is optional) behaves as before and is outside this
 * guarantee. Restoring is not affected: the slots get their original callback back by the identity of the wrapper, and the queue is
 * never touched, whichever site is current when a protection closes. When open() itself fails after the token was made, the token is
 * closed again; that close is attempted whatever the registry does, the slots are restored and the observer is forgotten, and the
 * failure that open() raises is the original one, never one that the close threw. A registry that throws while the action callback is
 * taken away may have taken it away or not: the close attempts the removal and does not claim the outcome of an external registry.
 *
 * Limits: a plugin that hooks the loader callback itself, outside of the queue (add_filter() with the callback of core while a
 * scope runs), is not seen until the next queueing; and what any other callback of the hook allocates is not bounded here. This
 * does not make the lazy-loader of core, or what other code queues in it, isolated by site.
 */
final class TermLazyloadScope {

	/**
	 * The hook the loader is attached to.
	 */
	private const HOOK = 'get_term_metadata';

	/**
	 * The action that fires after something was queued (and the loader hooked again).
	 */
	private const QUEUED = 'metadata_lazyloader_queued_objects';

	/**
	 * The method of the loader that is the callback.
	 */
	private const CALLBACK = 'lazyload_meta_callback';

	/**
	 * The open protections by token: the terms and the keys of each, and the frame it was opened for (null for none).
	 *
	 * @var array<int, array{ids: array<int, true>, keys: array<string, true>, frame: MetaSiteFrame|null}>
	 */
	private static array $open = array();

	/**
	 * The last token handed out.
	 *
	 * @var int
	 */
	private static int $last = 0;

	/**
	 * The callback this class has on the queued action while a protection is open, null otherwise.
	 *
	 * @var Closure|null
	 */
	private static ?Closure $observer = null;

	/**
	 * The wrappers this class put into slots of the hook, by priority and unique ID, with the callback each replaced.
	 *
	 * @var array<int|string, array<string, array{wrapper: Closure, original: callable}>>
	 */
	private static array $owned = array();

	/**
	 * Creates the handle of one protection; use open().
	 *
	 * @param int $token The token of the protection.
	 */
	private function __construct( private readonly int $token ) {
	}

	/**
	 * Opens a protection for single reads of the keys of the terms, and wraps the loader callback if it is hooked.
	 *
	 * @param int[]              $ids   The protected terms: positive whole numbers.
	 * @param string[]           $keys  The protected exact meta keys.
	 * @param MetaSiteFrame|null $frame The frame of the term tables the protection is for; null for a protection that is not bound to a site.
	 * @throws SourceError ORDER_BROKEN when a frame is given that is not a frame of the term tables or does not hold; QUERY_FAILED when the hook is not in a shape that can be protected; nothing was changed then.
	 */
	public static function open( array $ids, array $keys, ?MetaSiteFrame $frame = null ): self {
		if ( null !== $frame ) {
			global $wpdb;

			if ( ! $wpdb instanceof wpdb || ! $frame->uses( $wpdb, MetaSiteFrame::TERMS ) ) {
				throw SourceError::order_broken();
			}

			$frame->check();
		}

		self::sites();

		++self::$last;

		$token = self::$last;
		$scope = new self( $token );

		self::$open[ $token ] = array(
			'ids'   => array_fill_keys( $ids, true ),
			'keys'  => array_fill_keys( $keys, true ),
			'frame' => $frame,
		);

		$opened = false;

		try {
			if ( null === self::$observer ) {
				$observer = static function ( mixed $object_ids = null, mixed $object_type = '' ): void {
					if ( 'term' === $object_type ) {
						self::wrap();
					}
				};

				self::$observer = $observer;

				add_action( self::QUEUED, $observer, PHP_INT_MIN, 2 );
			}

			self::wrap();

			$opened = true;
		} finally {
			if ( ! $opened ) {
				// A failure is on its way here. The close is attempted (it restores the slots and drops the token whatever its own removal does), and what it throws never replaces that failure.
				try {
					$scope->close();
				} catch ( Throwable $secondary ) {
					unset( $secondary );
				}
			}
		}

		return $scope;
	}

	/**
	 * Closes the protection. The last one to close removes the action callback and restores the slots that still hold a wrapper.
	 * Closing twice does nothing.
	 */
	public function close(): void {
		if ( ! isset( self::$open[ $this->token ] ) ) {
			return;
		}

		unset( self::$open[ $this->token ] );

		if ( array() !== self::$open ) {
			return;
		}

		try {
			if ( null !== self::$observer ) {
				remove_action( self::QUEUED, self::$observer, PHP_INT_MIN );
			}
		} finally {
			// A registry that throws while the action callback is taken away does not keep the wrappers in their slots.
			self::$observer = null;

			self::restore();
		}
	}

	/**
	 * Wraps every slot of the hook that holds the plain loader callback and is not wrapped yet.
	 *
	 * @throws SourceError QUERY_FAILED when the hook has a shape that is not understood.
	 */
	private static function wrap(): void {
		$sites = self::sites();

		if ( array() === $sites ) {
			return;
		}

		global $wp_filter;

		$hook = $wp_filter[ self::HOOK ] ?? null;

		if ( ! $hook instanceof WP_Hook ) {
			throw SourceError::query_failed();
		}

		foreach ( $sites as $site ) {
			$wrapper = self::wrapper( $site['function'] );

			$hook->callbacks[ $site['priority'] ][ $site['id'] ]['function'] = $wrapper;

			self::$owned[ $site['priority'] ][ $site['id'] ] = array(
				'wrapper'  => $wrapper,
				'original' => $site['function'],
			);
		}
	}

	/**
	 * The slots of the hook that hold the plain loader callback of core, after the shape of the whole hook was checked. A slot that
	 * holds a wrapper of this class is not among them. No hook (nothing is hooked on the name) is a hook without slots.
	 *
	 * @return list<array{priority: int|string, id: string, function: callable}>
	 * @throws SourceError QUERY_FAILED when the hook is not a WP_Hook with a list of priorities whose entries have a function and an integer count of arguments.
	 */
	private static function sites(): array {
		global $wp_filter;

		if ( ! is_array( $wp_filter ) || ! isset( $wp_filter[ self::HOOK ] ) ) {
			return array();
		}

		$hook = $wp_filter[ self::HOOK ];

		if ( ! $hook instanceof WP_Hook || ! is_array( $hook->callbacks ) ) {
			throw SourceError::query_failed();
		}

		$loader = wp_metadata_lazyloader();
		$sites  = array();

		foreach ( $hook->callbacks as $priority => $entries ) {
			if ( ! is_array( $entries ) ) {
				throw SourceError::query_failed();
			}

			foreach ( $entries as $id => $entry ) {
				if ( ! is_array( $entry ) || ! array_key_exists( 'function', $entry ) || ! isset( $entry['accepted_args'] ) || ! is_int( $entry['accepted_args'] ) ) {
					throw SourceError::query_failed();
				}

				$function = $entry['function'];

				if ( is_array( $function ) && array( 0, 1 ) === array_keys( $function ) && $function[0] === $loader && self::CALLBACK === $function[1] && is_callable( $function ) ) {
					$sites[] = array(
						'priority' => $priority,
						'id'       => (string) $id,
						'function' => $function,
					);
				}
			}
		}

		return $sites;
	}

	/**
	 * Puts back the original callback into every slot that still holds the wrapper this class put there.
	 */
	private static function restore(): void {
		global $wp_filter;

		$hook = is_array( $wp_filter ) ? ( $wp_filter[ self::HOOK ] ?? null ) : null;

		if ( $hook instanceof WP_Hook && is_array( $hook->callbacks ) ) {
			foreach ( self::$owned as $priority => $slots ) {
				foreach ( $slots as $id => $slot ) {
					$entry = $hook->callbacks[ $priority ][ $id ] ?? null;

					if ( is_array( $entry ) && array_key_exists( 'function', $entry ) && $entry['function'] === $slot['wrapper'] ) {
						$hook->callbacks[ $priority ][ $id ]['function'] = $slot['original'];
					}
				}
			}
		}

		self::$owned = array();
	}

	/**
	 * The wrapper of the loader callback: the value that it was given for a protected read, the answer of the original otherwise.
	 *
	 * @param callable $original The loader callback of core.
	 */
	private static function wrapper( callable $original ): Closure {
		return static function ( mixed ...$arguments ) use ( $original ): mixed {
			if ( self::protects( $arguments ) ) {
				return $arguments[0] ?? null;
			}

			return $original( ...$arguments );
		};
	}

	/**
	 * Whether the read with these arguments of the hook ($check, $object_id, $meta_key, $single, $meta_type) is a single read of a
	 * protected key of a protected term of an open protection whose frame (when it has one) holds right now. The same test the scope
	 * applies to what it answers.
	 *
	 * @param array<int|string, mixed> $arguments The arguments the hook gave.
	 */
	private static function protects( array $arguments ): bool {
		$object_id = $arguments[1] ?? null;
		$meta_key  = $arguments[2] ?? null;
		$single    = $arguments[3] ?? false;

		if ( ! $single || ! is_int( $object_id ) || ! is_string( $meta_key ) ) {
			return false;
		}

		foreach ( self::$open as $scope ) {
			if ( ! isset( $scope['ids'][ $object_id ] ) || ! isset( $scope['keys'][ $meta_key ] ) ) {
				continue;
			}

			if ( null === $scope['frame'] || $scope['frame']->holds() ) {
				return true;
			}
		}

		return false;
	}
}
