<?php
/**
 * Whether the closed status of a bbPress topic is a confirmed public publication.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Compatibility;

use stdClass;
use Throwable;
use WP_Post;

/**
 * bbPress keeps a closed topic readable: its register_post_statuses() registers the closed status with "public" set, so an anonymous
 * visitor may read a closed topic of a public forum exactly as an open one. The ordinary rules of this plugin ask for the literal status
 * "publish" and so refuse it. This class answers the one narrow question that lets the closed topic through without faking anything: is the
 * stored status of this post the closed status of bbPress, as bbPress itself names it right now, and is that status registered with WordPress as a
 * public post status? The status of the post is never changed or reported as something else; the answer is a separate fact (see Context::$public_status).
 *
 * The exception holds only when every one of these is proven in the very call, from nothing but the functions of bbPress and WordPress:
 *  - the post type of the post is exactly the topic post type (bbp_get_topic_post_type(), text, not empty): no other bbPress type, no other
 *    post type that merely shares the status slug, and no type when bbPress is not installed;
 *  - the closed status (bbp_get_closed_status_id()) is plain lower case text of 1 to 20 characters (letters, digits, "_", "-"), is not "publish", and is
 *    the stored status of the post;
 *  - get_post_status_object() answers with the registered status object of WordPress (a stdClass: register_post_status() casts its arguments to an object, and
 *    no WP_Post_Status class exists) whose "name" is that very text, whose "public" flag is exactly true and whose "private", "protected" and "internal"
 *    flags are exactly false. A missing property or a value of another type is a refusal. A status that is public by someone else's registration but is none of bbPress's closed status, or the closed status that
 *    a site registered without the public flag, is no exception.
 *
 * Everything else is a refusal: a missing function, a function that throws or answers something that is not text, a status that is not registered, an
 * object of another class. A throwable is caught here and never passed on. Nothing is cached between two calls, so a registration changed in this
 * very request is seen by the next call, and nothing is written or queried; whether the forum, its ancestors and its groups are public is NOT answered
 * here (see BbPressVisibility, which still decides for the topic and for its replies).
 */
final class BbPressPublication {

	/**
	 * The text a post status slug must be (WordPress limits it to 20 characters).
	 */
	private const SLUG = '/\A[a-z0-9_-]{1,20}\z/';

	/**
	 * Whether a post status of a post is the confirmed public closed status of its topic type.
	 *
	 * @param WP_Post $post   A stored post.
	 * @param string  $status Its stored (effective) status.
	 */
	public static function confirms( WP_Post $post, string $status ): bool {
		if ( 'publish' === $status || '' === $status ) {
			return false;
		}

		return self::closed_status( (string) $post->post_type ) === $status;
	}

	/**
	 * The confirmed closed status for a post type: its slug when the type is exactly the bbPress topic type and the status is registered public, else null.
	 *
	 * @param string $post_type A post type.
	 */
	public static function closed_status( string $post_type ): ?string {
		if ( '' === $post_type || ! function_exists( 'bbp_get_topic_post_type' ) || ! function_exists( 'bbp_get_closed_status_id' ) || ! function_exists( 'get_post_status_object' ) ) {
			return null;
		}

		try {
			$topic = bbp_get_topic_post_type();

			if ( ! is_string( $topic ) || $topic !== $post_type ) {
				return null;
			}

			$closed = bbp_get_closed_status_id();

			if ( ! is_string( $closed ) || 'publish' === $closed || 1 !== preg_match( self::SLUG, $closed ) ) {
				return null;
			}

			$registered = get_post_status_object( $closed );

			// The object WordPress keeps for a registered status is a plain stdClass whose flags register_post_status() made real booleans; exactly five
			// values are read, once each, by name, and anything missing or not exactly what is needed (a null, a text, a number) is a refusal. The reads stay
			// inside this boundary: a subclass of stdClass may answer a missing property through a throwing __isset() or __get(), and that is a refusal too.
			if ( ! $registered instanceof stdClass ) {
				return null;
			}

			$name      = $registered->name ?? null;
			$public    = $registered->public ?? null;
			$private   = $registered->private ?? null;
			$protected = $registered->protected ?? null;
			$internal  = $registered->internal ?? null;

			return $closed === $name && true === $public && false === $private && false === $protected && false === $internal ? $closed : null;
		} catch ( Throwable ) {
			return null;
		}
	}

	/**
	 * The post status value of the sitemap query of a post type: "publish" for every type, and for the bbPress topic type the list of "publish" and the
	 * confirmed closed status, already distinct and sorted the way WP_Query::parse_query() normalizes a list of statuses (array_unique, then sort()), so that the
	 * value the query holds is exactly this one and the checks that compare it stay strict. Nothing else is ever added.
	 *
	 * @param string $post_type A post type.
	 * @return string|array<int, string>
	 */
	public static function query_status( string $post_type ): string|array {
		$closed = self::closed_status( $post_type );

		if ( null === $closed ) {
			return 'publish';
		}

		$statuses = array( 'publish', $closed );

		sort( $statuses );

		return $statuses;
	}

	/**
	 * A short text of the live answer for cache keys: empty for every post that is published or is not a bbPress topic, otherwise "confirmed" or
	 * "refused" for a topic whose status is not "publish". Computed on every call; a registration that changed in this request changes it. Never throws.
	 *
	 * @param WP_Post $post   A stored post.
	 * @param string  $status Its stored (effective) status.
	 */
	public static function signature( WP_Post $post, string $status ): string {
		if ( 'publish' === $status || ! self::is_topic_type( (string) $post->post_type ) ) {
			return '';
		}

		return self::confirms( $post, $status ) ? 'confirmed' : 'refused';
	}

	/**
	 * The same answer as signature() for a post whose status is still to be read: the status is asked for only once the post is proven to be of the
	 * topic type of an installed bbPress, so an ordinary post, and every post of a site without bbPress, costs no status read at all.
	 *
	 * @param WP_Post  $post   A stored post.
	 * @param callable $status Reads the stored (effective) status of the post.
	 * @phpstan-param callable(WP_Post): string $status
	 */
	public static function topic_signature( WP_Post $post, callable $status ): string {
		if ( ! self::is_topic_type( (string) $post->post_type ) ) {
			return '';
		}

		return self::signature( $post, $status( $post ) );
	}

	/**
	 * Whether a post type is exactly the topic post type of an installed bbPress.
	 *
	 * @param string $post_type A post type.
	 */
	private static function is_topic_type( string $post_type ): bool {
		if ( '' === $post_type || ! function_exists( 'bbp_get_topic_post_type' ) ) {
			return false;
		}

		try {
			return bbp_get_topic_post_type() === $post_type;
		} catch ( Throwable ) {
			return false;
		}
	}
}
