<?php
/**
 * The anonymous public visibility of a bbPress forum, topic or reply.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Compatibility;

use Throwable;
use WP_Post;

/**
 * An extra restriction for the three bbPress post types, read-only and bounded. A topic or reply can be "publish" while its forum (or
 * an ancestor of it) is private or hidden, or while the forum belongs to a BuddyPress group that is not public; the status and the
 * password of the post alone (ObjectFacts::visibility()) cannot tell. This answers the one question the SEO decisions need: is there proof
 * that an anonymous visitor may read this object? Without proof the object is restricted. It can only add a restriction: a post that
 * WordPress itself already restricts stays restricted whatever this says, and the permissions of the current user, of a moderator or of an
 * administrator never count as proof. A published status is required as WordPress reports it: a bbPress "closed" state of a forum lives in
 * its meta and does not matter here. The closed status of a TOPIC is the one exception to the ordinary "publish" rule, and it is confirmed by
 * BbPressPublication (exact topic type, bbPress's own closed status, registered as a public status), never by faking a status: ObjectFacts
 * lets such a topic through the status rule and this class then proves its forum chain and groups like any topic; a reply under such a confirmed
 * closed topic is proven the same way (its own status must still be "publish"). Every other non-"publish" status is already restricted by the ordinary rules.
 *
 * What is proven, per call and from nothing but the objects themselves and the helper functions of bbPress (called with explicit
 * positive IDs, never with the current loop or query):
 *  - a forum: it and every ancestor is a forum post type that is published, has no post password of its own (a conservative anonymous policy: a
 *    password on any forum of the chain refuses, even for a password free child topic or reply) and that bbPress calls public (bbp_get_forum_visibility() is
 *    the public status), the chain has at most CHAIN_LIMIT forums and no forum twice;
 *  - a topic: its forum link (bbp_get_topic_forum_id()) is a positive ID of a forum post type, and that forum is proven as above;
 *  - a reply: its topic link (bbp_get_reply_topic_id()) is a positive ID of a published topic that has no password, its forum link
 *    (bbp_get_reply_forum_id()) is a positive ID of a forum post type that agrees with the forum of the topic, and that forum is proven as above;
 *  - the groups: the raw "_bbp_group_ids" record of EVERY forum of the chain. Only the ordinary absence of a record (an empty text, or an empty
 *    list) means "no group". A record that is anything else but a list of at most GROUP_LIMIT distinct positive whole IDs (also false, null,
 *    a text that is not an ID, a duplicate, more than the limit) is unknown and restricts. Every group of a list must be answered by
 *    BuddyPress's groups_get_group() with a real BP_Groups_Group object whose ID is an integer equal to the asked one and whose status is exactly
 *    "public"; a private, hidden, missing or unknown group, an answer of another type, or a BuddyPress without the function, restricts. The
 *    function is called without any check of the class beforehand (BuddyPress may load the class during the call; the answer is judged by what
 *    it is, never by the order of calls). The vendor function builds the whole group object (name and description included) and WordPress
 *    may load the whole meta cache of a forum; this class only consumes the ID and the status of a group and the one record above, and puts
 *    nothing else of either into any value, output or journal. The limits (CHAIN_LIMIT forums, GROUP_LIMIT groups) bound the number of
 *    operations, not the bytes or the memory that the vendor functions use.
 *
 * Everything else is a refusal: a deleted or missing link, a link of the wrong object type, a cycle, a chain that is longer than the limit,
 * a value that is not a plain positive integer or string, a bbPress that is active (one of its type functions exists) while any type function
 * or helper function this class needs is missing, and any throwable that a bbPress, BuddyPress or WordPress function raises in the middle of a
 * question: it is caught here and becomes a restriction, and nothing of its message is passed on. Nothing is cached between two calls, so a forum
 * or group that became private in this very request is seen by the next call; the WordPress object cache answers the reads. Nothing is written,
 * no hook is added by this class itself (the getters of the plugins apply their own filters), and when bbPress is not installed, or the post is
 * of another type, nothing is called but function_exists().
 */
final class BbPressVisibility {

	/**
	 * Most forums in one chain (the forum of the object and its ancestors).
	 */
	public const CHAIN_LIMIT = 32;

	/**
	 * Most groups one forum may be related to and still be proven.
	 */
	public const GROUP_LIMIT = 16;

	/**
	 * The record of the BuddyPress groups of a forum (a bbPress and BuddyPress post meta key).
	 */
	private const GROUP_META = '_bbp_group_ids';

	/**
	 * The function that names the post type of each of the three kinds.
	 */
	private const TYPES = array(
		'forum' => 'bbp_get_forum_post_type',
		'topic' => 'bbp_get_topic_post_type',
		'reply' => 'bbp_get_reply_post_type',
	);

	/**
	 * The other bbPress functions the proof needs.
	 */
	private const HELPERS = array(
		'bbp_get_public_status_id',
		'bbp_get_forum_visibility',
		'bbp_get_forum_parent_id',
		'bbp_get_topic_forum_id',
		'bbp_get_reply_topic_id',
		'bbp_get_reply_forum_id',
	);

	/**
	 * Whether the post must be treated as not readable by an anonymous visitor because of bbPress or the group of its forum. False for every
	 * post that is not a bbPress forum, topic or reply, and for every post when bbPress is not installed. Never throws.
	 *
	 * @param WP_Post $post A stored post.
	 */
	public static function restricts( WP_Post $post ): bool {
		try {
			$kind = self::kind( $post );

			return null === $kind ? false : ! self::proven_public( $kind, $post );
		} catch ( Throwable ) {
			return true;
		}
	}

	/**
	 * A short text of the current answer for cache keys: empty when bbPress does not decide anything for the post, otherwise "open" or
	 * "restricted". It is computed live, so a visibility change made by the forum, an ancestor or a group record in this very request
	 * changes it. Never throws; a failure is "restricted".
	 *
	 * @param WP_Post $post A stored post.
	 */
	public static function signature( WP_Post $post ): string {
		try {
			if ( null === self::kind( $post ) ) {
				return '';
			}

			return self::restricts( $post ) ? 'restricted' : 'open';
		} catch ( Throwable ) {
			return 'restricted';
		}
	}

	/**
	 * Which bbPress kind a post is: "forum", "topic", "reply", or null when it is none of them or bbPress is not installed. When bbPress is
	 * active but the function that names one type is missing, throws or answers something that is not text, the default name of that type is
	 * used, so the object is still recognised (and then refused, because the proof needs every type function). The same holds when every type
	 * function is missing but bbPress's marker (the bbpress() function or the BBP_VERSION constant) exists.
	 *
	 * @param WP_Post $post A post.
	 */
	private static function kind( WP_Post $post ): ?string {
		$present = 0;
		$guess   = null;

		foreach ( self::TYPES as $kind => $getter ) {
			if ( ! function_exists( $getter ) ) {
				if ( $kind === $post->post_type ) {
					$guess = $kind;
				}

				continue;
			}

			++$present;

			try {
				$slug = $getter();
			} catch ( Throwable ) {
				$slug = null;
			}

			if ( ! is_string( $slug ) ) {
				if ( $kind === $post->post_type ) {
					$guess = $kind;
				}

				continue;
			}

			if ( $slug === $post->post_type ) {
				return $kind;
			}
		}

		// bbPress is installed when one of its type functions exists or when its own marker (the bbpress() function, the BBP_VERSION constant) does:
		// then the default names are recognised even when every type function is missing, and the proof refuses them. A site without any of these
		// keeps every post type, a "forum" of its own included, exactly as it was.
		$installed = $present > 0 || function_exists( 'bbpress' ) || defined( 'BBP_VERSION' );

		return $installed ? $guess : null;
	}

	/**
	 * Whether every function the proof calls exists.
	 */
	private static function api_complete(): bool {
		foreach ( array_merge( array_values( self::TYPES ), self::HELPERS ) as $name ) {
			if ( ! function_exists( $name ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether the object is proven readable by an anonymous visitor.
	 *
	 * @param string  $kind "forum", "topic" or "reply".
	 * @param WP_Post $post The object.
	 */
	private static function proven_public( string $kind, WP_Post $post ): bool {
		if ( ! self::api_complete() ) {
			return false;
		}

		// A type function that fails or answers anything but text is a bbPress that cannot be trusted to name its own types: no proof.
		foreach ( self::TYPES as $getter ) {
			if ( ! is_string( $getter() ) ) {
				return false;
			}
		}

		$id = self::positive( $post->ID );

		if ( null === $id ) {
			return false;
		}

		$public = bbp_get_public_status_id();

		if ( ! is_string( $public ) || '' === $public ) {
			return false;
		}

		if ( 'forum' === $kind ) {
			return self::public_chain( $id, $public );
		}

		if ( 'topic' === $kind ) {
			$forum_id = self::positive( bbp_get_topic_forum_id( $id ) );

			return null !== $forum_id && null !== self::typed( $forum_id, 'forum' ) && self::public_chain( $forum_id, $public );
		}

		$topic_id = self::positive( bbp_get_reply_topic_id( $id ) );
		$topic    = null === $topic_id ? null : self::typed( $topic_id, 'topic' );

		if ( null === $topic_id || null === $topic || '' !== (string) $topic->post_password || ! self::topic_published( $topic, $public ) ) {
			return false;
		}

		$forum_id = self::positive( bbp_get_reply_forum_id( $id ) );

		return null !== $forum_id
			&& null !== self::typed( $forum_id, 'forum' )
			&& self::positive( bbp_get_topic_forum_id( $topic_id ) ) === $forum_id
			&& self::public_chain( $forum_id, $public );
	}

	/**
	 * Whether the parent topic of a reply is published as bbPress calls it: its status is the public status, or it is the closed status that
	 * BbPressPublication confirms as a registered public status of the topic type. Any other status, an unconfirmed closed status included, is no proof.
	 *
	 * @param WP_Post $topic  The parent topic, a stored post of the topic type.
	 * @param string  $public The public status.
	 */
	private static function topic_published( WP_Post $topic, string $public ): bool {
		$status = get_post_status( $topic );

		return $status === $public || ( is_string( $status ) && BbPressPublication::confirms( $topic, $status ) );
	}

	/**
	 * Whether a forum and every ancestor of it is a published public forum whose groups (if any) are all proven public, along a bounded and
	 * acyclic chain.
	 *
	 * @param int    $forum_id The first forum of the chain.
	 * @param string $public   The public status.
	 */
	private static function public_chain( int $forum_id, string $public ): bool {
		$seen    = array();
		$proven  = array();
		$current = $forum_id;

		for ( $step = 0; $step < self::CHAIN_LIMIT; $step++ ) {
			if ( isset( $seen[ $current ] ) ) {
				return false;
			}

			$seen[ $current ] = true;
			$forum            = self::typed( $current, 'forum' );

			// A forum with a password of its own is not readable by an anonymous visitor either, whatever its status and visibility say: the whole chain must be password free.
			if ( null === $forum || '' !== (string) $forum->post_password || get_post_status( $forum ) !== $public || bbp_get_forum_visibility( $current ) !== $public || ! self::groups_public( $current, $proven ) ) {
				return false;
			}

			$parent = bbp_get_forum_parent_id( $current );

			if ( ! is_int( $parent ) || $parent < 0 ) {
				return false;
			}

			if ( 0 === $parent ) {
				return true;
			}

			$current = $parent;
		}

		return false;
	}

	/**
	 * Whether the groups of a forum are proven public: true for the ordinary absence of a record, true when the record is a strict list of at
	 * most GROUP_LIMIT distinct IDs and every group answers as a public group, false for everything else (see the class comment).
	 *
	 * @param int              $forum_id Forum ID.
	 * @param array<int, true> $proven   Groups already proven public in this question; filled here.
	 */
	private static function groups_public( int $forum_id, array &$proven ): bool {
		$raw = get_post_meta( $forum_id, self::GROUP_META, true );

		if ( '' === $raw || array() === $raw ) {
			return true;
		}

		if ( ! is_array( $raw ) || ! array_is_list( $raw ) || count( $raw ) > self::GROUP_LIMIT ) {
			return false;
		}

		$ids = array();

		foreach ( $raw as $value ) {
			$group_id = self::group_id( $value );

			if ( null === $group_id || isset( $ids[ $group_id ] ) ) {
				return false;
			}

			$ids[ $group_id ] = true;
		}

		foreach ( array_keys( $ids ) as $group_id ) {
			if ( isset( $proven[ $group_id ] ) ) {
				continue;
			}

			if ( ! self::group_is_public( $group_id ) ) {
				return false;
			}

			$proven[ $group_id ] = true;
		}

		return true;
	}

	/**
	 * A group ID as stored: a positive integer, or the canonical digits of one as text (no sign, no space or newline, no leading zero, and the
	 * integer written back is the same text, so a number beyond PHP_INT_MAX never passes). Null for anything else.
	 *
	 * @param mixed $value One member of the record.
	 */
	private static function group_id( mixed $value ): ?int {
		if ( is_string( $value ) ) {
			// No text longer than the largest integer is looked at by the pattern or the cast.
			if ( strlen( $value ) > strlen( (string) PHP_INT_MAX ) || 1 !== preg_match( '/\A[1-9][0-9]*\z/', $value ) ) {
				return null;
			}

			$id = (int) $value;

			return (string) $id === $value ? $id : null;
		}

		return self::positive( $value );
	}

	/**
	 * Whether BuddyPress answers for the group with a real group object whose ID is the very integer asked and whose status is "public". The
	 * function is called first and its answer is judged afterwards: BuddyPress may load its group class during the call, so the class cannot
	 * be asked about beforehand, and a missing class or any throwable of the call is a restriction through the caller.
	 *
	 * @param int $group_id Group ID.
	 */
	private static function group_is_public( int $group_id ): bool {
		if ( ! function_exists( 'groups_get_group' ) ) {
			return false;
		}

		$group = groups_get_group( $group_id );

		return $group instanceof \BP_Groups_Group && is_int( $group->id ) && $group->id === $group_id && 'public' === $group->status;
	}

	/**
	 * The stored post of an ID when it is one of the given bbPress kind.
	 *
	 * @param int    $id   Post ID.
	 * @param string $kind "forum", "topic" or "reply".
	 */
	private static function typed( int $id, string $kind ): ?WP_Post {
		$post = get_post( $id );

		return $post instanceof WP_Post && (int) $post->ID === $id && self::kind( $post ) === $kind ? $post : null;
	}

	/**
	 * A plain positive integer, null for anything else.
	 *
	 * @param mixed $value A value.
	 */
	private static function positive( mixed $value ): ?int {
		return is_int( $value ) && $value > 0 ? $value : null;
	}
}
