<?php
/**
 * Facts about one stored WordPress object that the indexing decision rests on.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress;

use MagneroSEO\Domain\Text;
use MagneroSEO\Infrastructure\WordPress\Compatibility\BbPressPublication;
use MagneroSEO\Infrastructure\WordPress\Compatibility\BbPressVisibility;
use WP_Post;
use WP_Term;
use WP_User;

/**
 * What the indexing decision needs to know about a stored post, term or user, read from the objects themselves and, except for the one
 * explicit helper named below (closed_canonical_url()), never from the main query: the effective status and password of a post, the public display name of a user and the address
 * of each object as WordPress itself builds it. The head output (ContextFactory, for the page of the main query) and the
 * outputs that describe other objects (ObjectContexts) read the same facts through here, so they cannot disagree.
 *
 * Nothing in here changes a global query object, a query variable, the queried object or the global post, makes a query of its
 * own, or writes anything. Everything here reads the given object only, with ONE deliberate exception: closed_canonical_url(), which exists to
 * follow the main query on purpose. It reads (never changes) the ID of the queried object and the "page" and "cpage" query variables, and builds
 * the comments link with core's own function, which reads the global post, exactly as core's wp_get_canonical_url() does for a published post;
 * it is called only by a head builder that wants the page of the main query (ObjectContexts::singular() with $follow_main_query), never by the
 * outputs that describe another object. Another exception to "reads nothing more": visibility() of a published bbPress forum, topic or reply asks
 * BbPressVisibility, which reads other posts, post meta and BuddyPress groups through WordPress's and the plugins' own functions (the object cache
 * answers them, a miss is a normal WordPress read); it still writes nothing and still touches no query object. Any other post costs no such read.
 */
final class ObjectFacts {

	/**
	 * The effective status of a post and whether a password protects it. Content that is not published, or is password
	 * protected, is restricted: nothing taken from it is exposed.
	 *
	 * The status and the password are reported as they are. A bbPress forum, topic or reply that is published but cannot be proven readable by
	 * an anonymous visitor (a private or hidden forum or ancestor, a group forum, a broken link) is reported by "access_restricted", which
	 * is only ever an addition to "restricted" and never changes the status or the password. A post that is already restricted is not asked.
	 *
	 * @param WP_Post $post A post.
	 * @return array{status: string, protected: bool, access_restricted: bool, restricted: bool}
	 */
	public static function visibility( WP_Post $post ): array {
		$facts = self::facts( $post );

		return array(
			'status'            => $facts['status'],
			'protected'         => $facts['protected'],
			'access_restricted' => $facts['access_restricted'],
			'restricted'        => $facts['restricted'],
		);
	}

	/**
	 * The facts of visibility() and one more: "publication", whether a status that is not "publish" is confirmed as a public publication
	 * (BbPressPublication: the closed status of a bbPress topic, registered public). It is false for every published post and for every other
	 * status. When it is true the status alone no longer restricts the post, and the status is still reported as stored. Password protection and
	 * the community restriction decide exactly as for a published post. The builders of a Context use this to carry the confirmation.
	 *
	 * @param WP_Post $post A post.
	 * @return array{status: string, protected: bool, access_restricted: bool, restricted: bool, publication: bool}
	 */
	public static function facts( WP_Post $post ): array {
		$status      = get_post_status( $post );
		$status      = is_string( $status ) ? $status : (string) $post->post_status;
		$protected   = '' !== (string) $post->post_password;
		$publication = 'publish' !== $status && BbPressPublication::confirms( $post, $status );
		$plain       = ( 'publish' !== $status && ! $publication ) || $protected;
		$access      = ! $plain && BbPressVisibility::restricts( $post );

		return array(
			'status'            => $status,
			'protected'         => $protected,
			'access_restricted' => $access,
			'restricted'        => $plain || $access,
			'publication'       => $publication,
		);
	}

	/**
	 * The public display name of a user. Never the e-mail address: if the display name is (or equals)
	 * the account's e-mail the author is left out.
	 *
	 * @param int $user_id User ID.
	 */
	public static function public_author_name( int $user_id ): string {
		$name = Text::from_html( (string) get_the_author_meta( 'display_name', $user_id ) );

		if ( '' === $name ) {
			return '';
		}

		$user = get_userdata( $user_id );

		if ( $user instanceof WP_User && strcasecmp( $name, (string) $user->user_email ) === 0 ) {
			return '';
		}

		return is_email( $name ) !== false ? '' : $name;
	}

	/**
	 * The address of page one of a published post, as WordPress builds its canonical URL, or null for a post that is not
	 * published or that an anonymous visitor may not read for a community reason (see visibility(): a bbPress object of a private
	 * or hidden forum).
	 *
	 * Core's wp_get_canonical_url() adds the page of the content ("page") and of the comments ("cpage") of the MAIN query to
	 * the address when the post is the object that query is about, so what it returns can depend on the request that is
	 * running. This is what it returns without that one step: the permalink, then the very filter core applies to it
	 * ("get_canonical_url"), so a plugin that changes canonical URLs is heard here too. The head output keeps asking core
	 * for the page it describes (it wants that pagination); an output that describes a post on its own asks here.
	 *
	 * A bbPress topic whose closed status is confirmed public (BbPressPublication) is published for this purpose too; every other status is not.
	 *
	 * @param WP_Post $post A post.
	 */
	public static function post_url( WP_Post $post ): ?string {
		if ( ! self::published( $post ) || BbPressVisibility::restricts( $post ) ) {
			return null;
		}

		return self::filtered_url( get_permalink( $post ), $post );
	}

	/**
	 * The address of a bbPress topic whose stored status is the confirmed public closed status, as the head wants it for the page of the main query.
	 *
	 * Core's wp_get_canonical_url() answers false for every status but "publish", so it cannot be asked for a closed topic. This builds what it
	 * builds for a published post, step by step, with the same functions and in the same order: the permalink, for the post that the main query is about
	 * the page of the content ("page", from 2) as a query argument or as a path, the page of the comments ("cpage") as the comments link of core,
	 * and then the filter "get_canonical_url". It reads the query variables and the queried object ID only, and changes no global query object,
	 * query variable or hook. Like core, the comments link is the one core builds for the global post, which is the topic on its own page.
	 * Null for every post that is not such a topic, for one that bbPress cannot prove readable (see visibility()) and when no address results.
	 *
	 * @param WP_Post $post A post.
	 */
	public static function closed_canonical_url( WP_Post $post ): ?string {
		$status = get_post_status( $post );

		if ( ! is_string( $status ) || ! BbPressPublication::confirms( $post, $status ) || BbPressVisibility::restricts( $post ) ) {
			return null;
		}

		$canonical = get_permalink( $post );

		if ( ! is_string( $canonical ) || '' === $canonical ) {
			return null;
		}

		if ( get_queried_object_id() === (int) $post->ID ) {
			$page = get_query_var( 'page', 0 );

			if ( $page >= 2 ) {
				$canonical = get_option( 'permalink_structure' ) ? trailingslashit( $canonical ) . user_trailingslashit( $page, 'single_paged' ) : add_query_arg( 'page', $page, $canonical );
			}

			$cpage = get_query_var( 'cpage', 0 );

			if ( $cpage ) {
				$canonical = get_comments_pagenum_link( $cpage );
			}
		}

		return self::filtered_url( $canonical, $post );
	}

	/**
	 * Whether a post is published for the purposes of an address: its status is "publish", or it is a bbPress topic whose closed status is confirmed public.
	 *
	 * @param WP_Post $post A post.
	 */
	private static function published( WP_Post $post ): bool {
		$status = get_post_status( $post );

		return 'publish' === $status || ( is_string( $status ) && BbPressPublication::confirms( $post, $status ) );
	}

	/**
	 * The address after the core filter of canonical URLs, null when no text results.
	 *
	 * @param mixed   $url  The address before the filter.
	 * @param WP_Post $post The post.
	 */
	private static function filtered_url( mixed $url, WP_Post $post ): ?string {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- get_canonical_url is the WordPress core filter of a post's canonical URL; it is applied exactly as wp_get_canonical_url() applies it, so its name must not be prefixed.
		$url = apply_filters( 'get_canonical_url', $url, $post );

		return is_string( $url ) && '' !== $url ? $url : null;
	}

	/**
	 * The address of page one of a term archive, null when WordPress has none.
	 *
	 * @param WP_Term $term A term.
	 */
	public static function term_url( WP_Term $term ): ?string {
		$link = get_term_link( $term );

		return is_string( $link ) && '' !== $link ? $link : null;
	}

	/**
	 * The address of page one of the archive of an author, null when WordPress has none.
	 *
	 * @param WP_User $user A user.
	 */
	public static function author_url( WP_User $user ): ?string {
		$link = get_author_posts_url( (int) $user->ID, (string) $user->user_nicename );

		return '' !== $link ? $link : null;
	}
}
