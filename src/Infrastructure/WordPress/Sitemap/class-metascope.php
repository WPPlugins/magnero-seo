<?php
/**
 * A scope in which the single reads of a few exact post meta keys are answered from bounded rows.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Sitemap;

use Closure;
use InvalidArgumentException;
use MagneroSEO\Domain\Sitemap\SourceError;
use Throwable;
use WP_Post;
use wpdb;

/**
 * Lets WordPress code that reads post meta in the normal way (get_post_meta( $id, $key, true ), get_post_thumbnail_id(),
 * wp_get_attachment_url() and the like) run over a batch of posts WITHOUT the meta API loading every key of every post: the
 * rows of the wanted keys are read first by MetaRows (measured on the database server, within a budget), and for the time
 * of one run() call a filter answers from them.
 *
 * The filter is "get_post_metadata" and it answers a single read (get_post_meta( $id, $key, true )) of one of the scoped
 * keys for one of the covered posts. It sits at the very last priority, so everything that ran before it has had its say:
 * a non-null value that an earlier filter returned is returned as it is and nothing is answered here. The answer is a one
 * element list holding the value, because core unwraps a list that a filter returns for a single read (it takes its first
 * element); so an array value (a stored document) comes out as the document, exactly as the cache path of core returns it.
 * The value is the first row of the exact key by meta_id, passed through maybe_unserialize() as core does. A post without
 * a row gets what core gives for a missing one: the default of get_metadata_default() (an empty text, or what a
 * "default_post_metadata" filter or a registered default says). Nothing else is answered: another key, another post, a
 * read of all the values, a read that is not single and a post that is not covered fall through to core unchanged, and
 * what core does for them (it reads the whole meta of the post into the object cache, as it always does) is not bounded by
 * this class. Nothing is written to a cache: no meta cache entry, not even a partial one that could pass for the whole meta
 * of a post, and no cache priming is short-circuited.
 *
 * The default of a missing row may have to know the type of the post (a default registered for one post type does). That
 * lookup goes through get_post(), which would read the whole row of the post from the database when it is not cached, a
 * read the budget has not measured. So, only while a "default_post_metadata" callback exists and only for the post whose
 * default is being asked, the post that the caller already holds is put into the post cache for that one call and removed
 * again afterwards. A post that is cached already is not touched. A cache that refuses the addition
 * (wp_suspend_cache_addition(), a driver that says no) is never answered by letting the lookup read the row: the read
 * fails with the fixed SourceError QUERY_FAILED, with nothing left in the cache.
 *
 * Every run() installs its own closure and removes exactly that one, by its own reference, when it ends, whatever way it
 * ends (a callback that throws included), so other hooks, other scopes (also one that runs inside another, for the same
 * posts or for others) and every cache stay as they were. A default filter that asks for the very value it is computing is
 * not answered a second time: that nested read falls through to core.
 *
 * Site lifetime. A scope that covers at least one post is bound to the frame of its reader (MetaRows::frame(): the global
 * database object, the current blog and the post tables, captured at the first valid acquisition) and holds it. prepare()
 * obtains the frame before it reads anything, proves that it is a frame of the post tables and checks it after every reading;
 * run() refuses a frame that changed (the fixed SourceError ORDER_BROKEN) before the filter is installed or the body is called,
 * checks it again once the filter is installed and after the body returned. A body that throws keeps its own exception: the
 * frame is not checked then, and cleaning up never replaces it. The filter answers only while the frame holds: a read that
 * reaches it on another site (or when the frame cannot be told) gets the value it was given, never a retained value or a
 * default, so a scope of another site, one that runs inside this one included, can answer it. In a frame that holds, the frame
 * is checked again after every call to the outside (maybe_unserialize(), the default filters, the cache) before an owned value
 * is returned. A scope with nothing covered has no frame and just runs the body.
 *
 * Nothing here switches sites, and nothing deletes or restores a cache entry on a site the scope was not made for: when the
 * frame no longer holds, the post that was put into the post cache for a default stays where it is (a limit, not a promise
 * that it is gone). A post that was put there is taken away again only when the cache still holds exactly what was added (the
 * same class and the same properties of the same types, compared with a detached copy that no caller can reach); an entry
 * that a callback replaced or changed, and any entry that was there before, is left alone. The post is put there only when
 * all its properties are texts, numbers or null, as those of a raw row are.
 *
 * Limits, none of them a promise of more: only the values of the exact scoped keys are bounded; what any other callback of
 * WordPress or of another plugin reads or allocates while the scope runs is outside what the budget measures. The scope is
 * about the product's own loading, not about the peak memory of PHP, and no object cache driver is claimed. The scope does not
 * sandbox the body: a body that leaves the site and comes back between two checks, or an outside call that does the same, is
 * not seen, and what a body does before a change of site cannot be rolled back.
 */
final class MetaScope {

	/**
	 * The fixed text of the refusal of a list of posts that is not a list of posts in strictly ascending positive order.
	 */
	private const INVALID_POSTS = 'The posts of a meta scope must be a list of posts with strictly ascending positive IDs.';

	/**
	 * The fixed text of the refusal of keys that are not a non-empty list of distinct non-empty texts.
	 */
	private const INVALID_KEYS = 'The keys of a meta scope must be a non-empty list of distinct non-empty texts.';

	/**
	 * Creates the scope; use prepare().
	 *
	 * @param string[]                          $keys    The scoped keys.
	 * @param array<string, array<int, string>> $values  The stored text of the first row of each key, by key and post ID.
	 * @param array<int, WP_Post>               $posts   The covered posts by ID.
	 * @param int                               $covered How many of the posts that were asked about are covered.
	 * @param MetaSiteFrame|null                $frame   The frame the scope is bound to; null only for a scope that covers no post.
	 */
	private function __construct(
		private readonly array $keys,
		private readonly array $values,
		private readonly array $posts,
		private readonly int $covered,
		private readonly ?MetaSiteFrame $frame = null,
	) {
	}

	/**
	 * Reads the rows of the keys for the longest prefix of the posts that fits the budget and makes the scope of them.
	 *
	 * Each key gets its own reading with the whole budget (see MetaRows::read(): two statements, none for no posts), and the
	 * scope covers the longest prefix that every key covers. A first post that does not fit is a failure of MetaRows, so the
	 * scope covers at least one post when it was given any.
	 *
	 * @param MetaRows  $rows   The reader.
	 * @param WP_Post[] $posts  The posts, a list with strictly ascending positive IDs; they are posts as WordPress queries return them (their filter is "raw").
	 * @param string[]  $keys   The exact meta keys: a non-empty list of distinct non-empty texts.
	 * @param int       $budget The most bytes the values of each key may take for the prefix, at least 1.
	 * @return self The scope.
	 * @throws InvalidArgumentException When the posts or the keys are not valid, or MetaRows refuses the budget.
	 * @phpstan-throws InvalidArgumentException|SourceError
	 */
	public static function prepare( MetaRows $rows, array $posts, array $keys, int $budget ): self {
		$refusal = self::refusal( $posts, $keys );

		if ( null !== $refusal ) {
			$error = new InvalidArgumentException( $refusal );

			throw $error;
		}

		$ids = array();

		foreach ( $posts as $post ) {
			$ids[] = $post->ID;
		}

		$frame = null;

		if ( array() !== $ids ) {
			// The reader judges a key and the budget before it asks for anything of the site: for no posts it does that and returns, so a bad key or budget is still refused as it always was, before any frame is made.
			foreach ( $keys as $key ) {
				$rows->read( $key, array(), $budget );
			}

			$frame = self::bind( $rows );
		}

		$covered = count( $ids );
		$values  = array();

		foreach ( $keys as $key ) {
			$read = $rows->read( $key, $ids, $budget );

			$frame?->check();

			$values[ $key ] = $read['values'];
			$covered        = min( $covered, $read['covered'] );
		}

		$answered = array();

		foreach ( array_slice( $posts, 0, $covered ) as $post ) {
			$answered[ $post->ID ] = $post;
		}

		$frame?->check();

		return new self( $keys, $values, $answered, $covered, $frame );
	}

	/**
	 * How many of the posts that were given to prepare() are covered, counted from the first: the scope answers for those and
	 * for no other. Equal to the number of posts when everything fits.
	 */
	public function covered(): int {
		return $this->covered;
	}

	/**
	 * Runs the body with the filter installed, and removes it again whatever way the body ends.
	 *
	 * @param callable $body The code that reads the meta; what it returns is not used (it keeps its results itself).
	 * @throws SourceError ORDER_BROKEN before the body runs when the frame of the scope changed, and after the filter was installed, after the body returned or after the cleanup of a normal run when it changed meanwhile; what the body throws is not replaced by it.
	 * @throws Throwable What the removal of the filter throws, only when nothing else is failing.
	 */
	public function run( callable $body ): void {
		if ( array() === $this->posts ) {
			$body();

			return;
		}

		$frame = $this->frame;

		if ( null === $frame ) {
			throw SourceError::order_broken();
		}

		$frame->check();

		$busy   = array();
		$answer = $this->answering( $busy, $frame );
		$failed = true;

		try {
			add_filter( 'get_post_metadata', $answer, PHP_INT_MAX, 4 );

			$frame->check();

			$body();

			$frame->check();

			$failed = false;
		} finally {
			try {
				remove_filter( 'get_post_metadata', $answer, PHP_INT_MAX );
			} catch ( Throwable $error ) {
				if ( ! $failed ) {
					throw $error;
				}
			}
		}

		// Reached only when nothing is failing: the cleanup is an outside call too, so a normal return is owned only if the frame still holds after it.
		$frame->check();
	}

	/**
	 * The frame of the reader, proved to be one of the post tables of the global database and to hold.
	 *
	 * @param MetaRows $rows The reader.
	 * @throws SourceError ORDER_BROKEN when the frame is not a frame of the post tables or does not hold; what the reader raises when it cannot make a frame.
	 */
	private static function bind( MetaRows $rows ): MetaSiteFrame {
		global $wpdb;

		$frame = $rows->frame();

		if ( ! $wpdb instanceof wpdb || ! $frame->uses( $wpdb, MetaSiteFrame::POSTS ) ) {
			throw SourceError::order_broken();
		}

		$frame->check();

		return $frame;
	}

	/**
	 * The fixed text of the refusal of the arguments, null when they are fine.
	 *
	 * @param mixed[] $posts The posts.
	 * @param mixed[] $keys  The keys.
	 */
	private static function refusal( array $posts, array $keys ): ?string {
		$previous = 0;

		foreach ( $posts as $post ) {
			if ( ! $post instanceof WP_Post || $post->ID <= $previous ) {
				return self::INVALID_POSTS;
			}

			$previous = $post->ID;
		}

		if ( ! array_is_list( $posts ) ) {
			return self::INVALID_POSTS;
		}

		if ( array() === $keys || ! array_is_list( $keys ) || count( array_unique( $keys ) ) !== count( $keys ) ) {
			return self::INVALID_KEYS;
		}

		foreach ( $keys as $key ) {
			if ( ! is_string( $key ) || '' === $key ) {
				return self::INVALID_KEYS;
			}
		}

		return null;
	}

	/**
	 * The callback of "get_post_metadata": the answer for a single read of a scoped key of a covered post that no earlier
	 * filter answered.
	 *
	 * A read that reaches it while the frame of the scope does not hold (another site, or a frame that cannot be told) is not
	 * answered: the value it was given is returned, with no retained value, no default and no cache touched.
	 *
	 * @param array<string, true> &$busy The reads whose default is being computed right now, by post ID and key.
	 * @param MetaSiteFrame       $frame The frame of the scope.
	 * @return Closure The callback; it (not this method) throws the SourceError ORDER_BROKEN when the frame stops holding while an owned answer is being made.
	 */
	private function answering( array &$busy, MetaSiteFrame $frame ): Closure {
		return function ( mixed $check, mixed $object_id = 0, mixed $meta_key = '', mixed $single = false ) use ( &$busy, $frame ): mixed {
			if ( null !== $check || ! $single || ! is_int( $object_id ) || ! is_string( $meta_key ) || ! isset( $this->posts[ $object_id ] ) || ! in_array( $meta_key, $this->keys, true ) ) {
				return $check;
			}

			$guard = $object_id . ':' . $meta_key;

			if ( isset( $busy[ $guard ] ) ) {
				return $check;
			}

			if ( ! $frame->holds() ) {
				return $check;
			}

			$stored = $this->values[ $meta_key ][ $object_id ] ?? null;

			if ( is_string( $stored ) ) {
				$value = maybe_unserialize( $stored );

				$frame->check();

				return array( $value );
			}

			$busy[ $guard ] = true;

			try {
				$value = $this->default_of( $this->posts[ $object_id ], $meta_key, $frame );
			} finally {
				unset( $busy[ $guard ] );
			}

			// The default and its cleanup have both returned: the answer is owned only if the frame still holds after them.
			$frame->check();

			return array( $value );
		};
	}

	/**
	 * What core gives for a post that has no row of the key: the default of get_metadata_default(). Without any
	 * "default_post_metadata" callback that is the empty text of core and nothing is asked of WordPress. With one, the post
	 * that the caller holds stands in the post cache for that one call (when it is not cached already), so that a default
	 * that depends on the post type does not read the whole row of the post again; when the cache will not hold it the
	 * answer is not attempted.
	 *
	 * The frame is checked before and after every call to the outside (the filter lookup, the cache, the default) and before the
	 * default is returned. The addition to the cache is owned from the moment the cache says it was made, so the cleanup knows
	 * about it whatever fails next; the cleanup never replaces an exception that is already on its way.
	 *
	 * @param WP_Post       $post  The post.
	 * @param string        $key   The scoped key.
	 * @param MetaSiteFrame $frame The frame of the scope.
	 * @throws SourceError QUERY_FAILED when the post is not cached and the cache refuses to hold it; ORDER_BROKEN when the frame stops holding or the post has a property that is not a text, a number or null and could not be told apart from a replacement.
	 */
	private function default_of( WP_Post $post, string $key, MetaSiteFrame $frame ): mixed {
		$frame->check();

		$filtered = has_filter( 'default_post_metadata' );

		$frame->check();

		if ( false === $filtered ) {
			return '';
		}

		$primed = false;
		$added  = null;
		$failed = true;

		try {
			$present = $this->cached( $post->ID );

			$frame->check();

			if ( ! $present ) {
				$added = self::detached( $post );

				if ( null === $added ) {
					throw SourceError::order_broken();
				}

				$primed = wp_cache_add( $post->ID, $post, 'posts' );

				$frame->check();

				$present = $this->cached( $post->ID );

				$frame->check();

				if ( ! $present ) {
					throw SourceError::query_failed();
				}
			}

			$value = get_metadata_default( 'post', $post->ID, $key, true );

			$frame->check();

			$failed = false;

			return $value;
		} finally {
			if ( $primed && null !== $added ) {
				$this->release( $post->ID, $added, $frame, $failed );
			}
		}
	}

	/**
	 * The detached copy of a raw post that stands for what was added to the cache: its class and its properties, which are all
	 * texts, numbers, booleans or null. Null when a property is anything else (an object, a resource, a list), because a copy
	 * that shares or can share state with the caller could not tell a replacement from the original.
	 *
	 * @param WP_Post $post The post.
	 * @return array{class: class-string, properties: array<string, bool|float|int|string|null>}|null
	 */
	private static function detached( WP_Post $post ): ?array {
		$properties = get_object_vars( $post );

		foreach ( $properties as $value ) {
			if ( null !== $value && ! is_scalar( $value ) ) {
				return null;
			}
		}

		return array(
			'class'      => $post::class,
			'properties' => $properties,
		);
	}

	/**
	 * Takes the post this call added out of the post cache, only when the frame still holds before the entry is read and again
	 * before it is deleted, and only when the entry is still exactly what was added. A frame that does not hold (the site changed)
	 * leaves the entry where it is: the cache now belongs to another site, and nothing is deleted there. A cache driver that
	 * throws is not allowed to replace the exception of a failing read; when nothing is failing, it surfaces.
	 *
	 * @param int           $id     Post ID.
	 * @param array         $added  The detached copy of what was added.
	 * @param MetaSiteFrame $frame  The frame of the scope.
	 * @param bool          $failed Whether a failure is already on its way.
	 * @phpstan-param array{class: class-string, properties: array<string, bool|float|int|string|null>} $added
	 * @throws Throwable What the cache driver throws, when no failure is on its way.
	 */
	private function release( int $id, array $added, MetaSiteFrame $frame, bool $failed ): void {
		try {
			if ( ! $frame->holds() ) {
				return;
			}

			$entry = wp_cache_get( $id, 'posts' );

			if ( ! $frame->holds() ) {
				return;
			}

			if ( is_object( $entry ) && $entry::class === $added['class'] && get_object_vars( $entry ) === $added['properties'] ) {
				wp_cache_delete( $id, 'posts' );
			}
		} catch ( Throwable $error ) {
			if ( ! $failed ) {
				throw $error;
			}
		}
	}

	/**
	 * Whether the post cache holds the post right now. The cache is state that this class changes between two reads, so the
	 * answer is not a pure function of the argument.
	 *
	 * @phpstan-impure
	 *
	 * @param int $id Post ID.
	 */
	private function cached( int $id ): bool {
		return false !== wp_cache_get( $id, 'posts' );
	}
}
