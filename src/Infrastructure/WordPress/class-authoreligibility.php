<?php
/**
 * Whether the author archive of a user may be offered to search engines.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress;

use MagneroSEO\Domain\Settings;
use WP_Post;
use WP_Query;
use WP_User;

/**
 * The author archive policy (CTX-04, issue #52) as one piece of code that every output asks: the head output for the
 * archive of the main query and any other output for the archive of a user it describes on its own.
 *
 * What it reads is what it is given: the user, the public display name, the settings, whether the site is public and the
 * post types the archive lists (as the "post_type" query variable of the query that shows it holds them: the head gives
 * the one of the main query, an output with no query gives an empty value, which is the default type "post"). It does
 * not read a global query object, a query variable or the queried object, and it writes nothing.
 */
final class AuthorEligibility {

	/**
	 * Whether the author archive of a user may be offered to search engines: the public display name is safe to show (see
	 * ObjectFacts::public_author_name(); an empty name stands for an unsafe one) and the author has at least one published,
	 * password free post of a publicly viewable type that the archive lists (see types()).
	 *
	 * Nothing is looked up unless the answer can matter. Archives an administrator has not opened, a site that asks not to be
	 * indexed and a name that is not safe already make the archive noindex, and a list of types that is empty or cannot be read
	 * leaves nothing to look for: all of those answer false without a query. Otherwise one bounded query asks for the ID of at
	 * most one post of the author (published, no password, one of those types; no count, no sticky posts, no meta or term
	 * cache, no sorting) and that ID is checked once more on the stored post. The check is needed because the query still runs
	 * through WordPress's normal query filters ("pre_get_posts", "posts_where" and so on), so another plugin could make it find
	 * a draft, a private or a password protected post or a post of somebody else. A candidate that does not pass is no proof,
	 * and nothing else is searched for. What the current visitor may see plays no part: the status asked for is always
	 * "publish". WordPress caches the query for the "posts" generation and the caller keeps the answer for its request.
	 *
	 * A caller that has to measure the row of the candidate before it is loaded (the sitemap, for one) gives its own reader of the
	 * candidate. It is called only when everything above allowed the work, with the ID of the user and the types (the normalised
	 * list, as types() gives it), and answers with the complete candidate post or null; the policy does not ask WordPress for the
	 * candidate itself then, and it does not call get_post() for what the reader gave. The check of the stored candidate is the
	 * same piece of code on both paths: a candidate that is not a WP_Post (or null) makes the answer false, and so does one without
	 * a positive stored ID, a post of another author, one that is not published, one with a password and one of another type,
	 * whichever way it was found. What the reader throws reaches the caller as it is.
	 *
	 * @param WP_User       $user             The author.
	 * @param string        $name             The public display name of the author, empty when it cannot be shown.
	 * @param Settings      $settings         Site wide settings.
	 * @param bool          $site_public      Whether the site is public.
	 * @param mixed         $requested_types  The "post_type" query variable of the query that shows the archive (see types()).
	 * @param callable|null $candidate_reader Reader of the candidate post, called with the user ID (int) and the types (string[]); null for the default query of WordPress.
	 */
	public static function eligible( WP_User $user, string $name, Settings $settings, bool $site_public, mixed $requested_types, ?callable $candidate_reader = null ): bool {
		if ( '' === $name || $settings->noindex_author_archives() || ! $site_public ) {
			return false;
		}

		$types = self::types( $requested_types );

		if ( array() === $types ) {
			return false;
		}

		$user_id = (int) $user->ID;

		if ( null !== $candidate_reader ) {
			return self::stored_candidate_qualifies( $candidate_reader( $user_id, $types ), $user_id, $types );
		}

		$query = new WP_Query(
			array(
				'author'                 => $user_id,
				'post_type'              => $types,
				'post_status'            => 'publish',
				'has_password'           => false,
				'fields'                 => 'ids',
				'posts_per_page'         => 1,
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				'ignore_sticky_posts'    => true,
				'orderby'                => 'none',
			)
		);

		$candidate = $query->posts[0] ?? null;
		$post_id   = $candidate instanceof WP_Post ? (int) $candidate->ID : ( is_int( $candidate ) ? $candidate : 0 );

		return self::stored_candidate_qualifies( $post_id > 0 ? get_post( $post_id ) : null, $user_id, $types );
	}

	/**
	 * Whether a candidate post proves that the author has a post the archive lists: the stored post is a WP_Post of that author,
	 * published, without a password and of one of the types. It is the one check of both ways of finding the candidate (the
	 * default query and the reader of the caller), because the query that found it runs through filters of other code.
	 *
	 * @param mixed    $post    The candidate: anything but a WP_Post with a positive stored ID (a whole number, as an integer or as its canonical digits) is no proof.
	 * @param int      $user_id The author.
	 * @param string[] $types   The types the archive lists.
	 */
	private static function stored_candidate_qualifies( mixed $post, int $user_id, array $types ): bool {
		return $post instanceof WP_Post
			&& ( is_int( $post->ID ) ? $post->ID > 0 : ( is_string( $post->ID ) && 1 === preg_match( '/^[1-9][0-9]*$/D', $post->ID ) ) )
			&& $user_id === (int) $post->post_author
			&& 'publish' === $post->post_status
			&& '' === (string) $post->post_password
			&& in_array( (string) $post->post_type, $types, true );
	}

	/**
	 * The post types the author archive of a query lists and that are publicly viewable, from the "post_type" query
	 * variable of that query: an empty value is the default type "post", "any" is the set WordPress searches (the types
	 * that are not excluded from search), a text is one type and a list is a list of types. Only registered types for which
	 * is_post_type_viewable() holds are kept, so a page or a custom type that the archive does not list never makes an author
	 * eligible, and neither does a type that is not viewable.
	 *
	 * @param mixed $requested The "post_type" query variable of the query that shows the archive.
	 * @return string[] The types, sorted and without duplicates; empty for a value that cannot be read (anything that is not
	 *                  empty, a text or a list of texts) and when none of the types qualifies.
	 */
	public static function types( mixed $requested ): array {
		if ( null === $requested || '' === $requested || array() === $requested ) {
			$types = array( 'post' );
		} elseif ( 'any' === $requested ) {
			$types = array_values( get_post_types( array( 'exclude_from_search' => false ) ) );
		} elseif ( is_string( $requested ) ) {
			$types = array( $requested );
		} elseif ( is_array( $requested ) ) {
			$types = array_values( $requested );
		} else {
			return array();
		}

		$viewable = array();

		foreach ( $types as $type ) {
			if ( ! is_string( $type ) ) {
				return array();
			}

			$type = sanitize_key( $type );

			if ( post_type_exists( $type ) && is_post_type_viewable( $type ) ) {
				$viewable[ $type ] = $type;
			}
		}

		$viewable = array_values( $viewable );

		sort( $viewable );

		return $viewable;
	}
}
