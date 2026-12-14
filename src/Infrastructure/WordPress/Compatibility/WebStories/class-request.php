<?php
/**
 * The Web Stories state of the current request.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Compatibility\WebStories;

use Throwable;
use WP_Post;
use WP_Query;

/**
 * What Magnero SEO knows about the Web Stories plugin in this request, read-only: whether the plugin is present, whether the request is the single page of one of its stories, in which mode
 * the story is shown, and a short token of all that for the resolution cache.
 *
 * "Present" is the constant WEBSTORIES_VERSION and nothing more; that is only a cheap sign, never the proof that the plugin works or that a version is supported. A request is a story request only when the
 * main query is ready ("wp" has started), the story post type is registered, the request is a normal single view of that type and the queried object is a post of it; the identity is checked twice (the queried
 * object and the post of the loop must be the same story, because the plugin's templates load the story from the loop, its metadata from the queried object).
 *
 * Nothing here queries the database for anything but the one revision a request names, writes, schedules or fetches. No text of the request (the query string, a nonce) is kept: the revision is
 * proved by the same nonce the plugin's template checks and reduced to a number.
 *
 * The modes: "public" (the story itself; whether an anonymous visitor may really see it is the projection's decision, never this class's), "preview" (WordPress says it is a preview) and "revision" (the
 * plugin's template shows a revision of this story to a user who holds the revision nonce; the body then comes from the revision, not from the queried object).
 */
final class Request {

	/**
	 * The post type of a story.
	 */
	public const POST_TYPE = 'web-story';

	/**
	 * The plain mode of a story.
	 */
	public const MODE_PUBLIC = 'public';

	/**
	 * The mode of a preview.
	 */
	public const MODE_PREVIEW = 'preview';

	/**
	 * The mode of a revision.
	 */
	public const MODE_REVISION = 'revision';

	/**
	 * Longest piece of a version kept in the token.
	 */
	private const VERSION_BYTES = 32;

	/**
	 * The nonce action the plugin's template uses for a revision, before the ID of the story.
	 */
	private const REVISION_NONCE = 'web_stories_revision_for_';

	/**
	 * Describes this request for the resolution cache, without changing anything: "absent" without the plugin, "pending" while the main query is not ready, "idle" for a request that is not the page
	 * of a story (every other page, an admin, REST, ajax, feed or embed request, a missing post type), and for a story one short text with the version, the blog, the story, the mode, the status, the
	 * protection and the AMP plugin's version. When the story cannot be told (the queried object and the post of the loop differ, a value is odd, or anything throws) the result is an array, which no
	 * cache signature accepts, so nothing is cached for such a request.
	 *
	 * @return string|array<int, string>
	 */
	public static function token(): string|array {
		if ( ! defined( 'WEBSTORIES_VERSION' ) ) {
			return 'absent';
		}

		if ( ! self::query_ready() ) {
			return 'pending';
		}

		try {
			if ( self::excluded() || ! post_type_exists( self::POST_TYPE ) || ! is_singular( self::POST_TYPE ) ) {
				return 'idle';
			}

			$story = self::story();

			if ( null === $story ) {
				return array( 'unknown' );
			}

			$status = get_post_status( $story );
			$status = is_string( $status ) && 1 === preg_match( '/\A[a-z0-9_-]{1,20}\z/', $status ) ? $status : 'unknown';
			$mode   = self::mode( $story );

			return 'ws=1;v=' . self::version( 'WEBSTORIES_VERSION' ) . ';blog=' . (int) get_current_blog_id() . ';obj=' . (int) $story->ID . ';mode=' . $mode . ';rev=' . ( self::MODE_REVISION === $mode ? self::revision_id( $story ) : 0 ) . ';status=' . $status . ';pw=' . ( '' !== (string) $story->post_password ? '1' : '0' ) . ';amp=' . self::version( 'AMP__VERSION' );
		} catch ( Throwable ) {
			return array( 'unknown' );
		}
	}

	/**
	 * The story of this request, or null when this is not the single page of a story, or when the identity of the story cannot be told.
	 *
	 * The plugin must be present, the main query ready, the request a normal front end view, the post type registered and the queried object a post of that type; the post of the loop, when there is
	 * one, must be that same post.
	 */
	public static function story(): ?WP_Post {
		global $wp_query;

		if ( ! defined( 'WEBSTORIES_VERSION' ) || ! self::query_ready() || ! $wp_query instanceof WP_Query ) {
			return null;
		}

		try {
			if ( self::excluded() || ! post_type_exists( self::POST_TYPE ) || ! is_singular( self::POST_TYPE ) ) {
				return null;
			}

			$object = get_queried_object();

			if ( ! $object instanceof WP_Post || self::POST_TYPE !== $object->post_type || (int) $object->ID < 1 ) {
				return null;
			}

			$current = get_post();

			if ( $current instanceof WP_Post && (int) $current->ID !== (int) $object->ID ) {
				return null;
			}

			return $object;
		} catch ( Throwable ) {
			return null;
		}
	}

	/**
	 * The mode of a story of this request.
	 *
	 * @param WP_Post $story The story (see story()).
	 */
	public static function mode( WP_Post $story ): string {
		if ( is_preview() ) {
			return self::MODE_PREVIEW;
		}

		return self::revision_id( $story ) > 0 ? self::MODE_REVISION : self::MODE_PUBLIC;
	}

	/**
	 * The ID of the revision that the plugin's template shows for this request, or zero. It is the same test the template makes: both query arguments are texts, the nonce is valid for this story and
	 * the revision is a post whose parent is this story. Anything else (an invalid nonce, another parent) is not a revision request, exactly as the template treats it.
	 *
	 * @param WP_Post $story The story.
	 */
	public static function revision_id( WP_Post $story ): int {
		$id    = isset( $_GET['rev_id'] ) && is_string( $_GET['rev_id'] ) ? sanitize_text_field( wp_unslash( $_GET['rev_id'] ) ) : null;
		$nonce = isset( $_GET['_wpnonce'] ) && is_string( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : null;

		if ( null === $id || null === $nonce || false === wp_verify_nonce( $nonce, self::REVISION_NONCE . (int) $story->ID ) ) {
			return 0;
		}

		$revision_id = absint( $id );
		$revision    = $revision_id > 0 ? get_post( $revision_id ) : null;

		return $revision instanceof WP_Post && (int) $revision->post_parent === (int) $story->ID ? $revision_id : 0;
	}

	/**
	 * Whether the main query exists and WordPress has parsed the request ("wp" has started).
	 */
	private static function query_ready(): bool {
		global $wp_query;

		return $wp_query instanceof WP_Query && did_action( 'wp' ) > 0;
	}

	/**
	 * Whether the request is one that is never the page of a story: admin, ajax, REST, feed, embed, robots and trackback.
	 */
	private static function excluded(): bool {
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return true;
		}

		return is_feed() || is_embed() || is_robots() || is_trackback();
	}

	/**
	 * The version a constant holds, as a short plain text; "none" when the constant is not defined, "unknown" when it is not a plain version.
	 *
	 * @param string $constant The name of the constant.
	 */
	private static function version( string $constant ): string {
		if ( ! defined( $constant ) ) {
			return 'none';
		}

		$version = constant( $constant );

		if ( ! is_string( $version ) || 1 !== preg_match( '/\A[A-Za-z0-9._+-]{1,' . self::VERSION_BYTES . '}\z/', $version ) ) {
			return 'unknown';
		}

		return $version;
	}
}
