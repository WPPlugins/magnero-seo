<?php
/**
 * The hooks of the posts: tells the automatic redirects that a public post changed its address, and that a post is gone.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Redirects;

use MagneroSEO\Domain\Redirects\Auto\Permalinks;
use Throwable;
use WP_Post;

/**
 * Two callbacks, hooked by register() only while the redirect module is on (the module calls it): wp_after_insert_post (the post is saved with its terms
 * and its meta, and WordPress hands over the post as it was before) and before_delete_post. The decision of what the change means is AutoRedirects; this
 * class only knows what a public address of a post is and how to read it before and after:
 *  - a post is public when it is published, its content type is viewable (is_post_type_viewable) and it is not an attachment (revisions, autosaves,
 *    drafts, private and trashed posts never are);
 *  - a change is looked at only when the post was public before and is public now, and one of the fields that make up the address changed (the name, the
 *    parent, the date, the type): a routine edit costs nothing but those comparisons. A draft that is published reads as "no old address" (its ledger,
 *    when it has one, is still brought up to date);
 *  - the old address is only trusted when it can be rebuilt from the fields of the old post: the address of a page or of a hierarchical type is its path,
 *    the address of the type "post" and of other types follows their permalink structure, and a structure with a tag that is not a field of the post (the
 *    category, the tag, the author) is not followed (Permalinks), because the category could have changed in the same save and the old address would be
 *    a guess. Nothing is redirected from such an address.
 * Nothing here throws into a save: a failure of the automatic redirects must never be the reason a post cannot be saved.
 */
final class PostChanges {

	/**
	 * The priority of the callback of the save: after the other callbacks of the same hook have run.
	 */
	public const PRIORITY = 20;

	/**
	 * Creates the hooks.
	 *
	 * @param AutoRedirects $auto The automatic redirects.
	 */
	public function __construct( private readonly AutoRedirects $auto ) {
	}

	/**
	 * Hooks the two callbacks.
	 */
	public function register(): void {
		add_action( 'wp_after_insert_post', array( $this, 'on_saved' ), self::PRIORITY, 4 );
		add_action( 'before_delete_post', array( $this, 'on_deleting' ), 10, 1 );
	}

	/**
	 * A post was saved (inserted or updated), with its terms and its meta.
	 *
	 * @param mixed $post_id     The id of the post.
	 * @param mixed $post        The post as it is now (a WP_Post).
	 * @param mixed $update      Whether the post was updated (true) or inserted (false).
	 * @param mixed $post_before The post as it was before the update (a WP_Post), null for an insert.
	 */
	public function on_saved( mixed $post_id, mixed $post, mixed $update, mixed $post_before ): void {
		if ( ! is_int( $post_id ) || ! $post instanceof WP_Post || ! self::is_public( $post ) ) {
			return;
		}

		$before = true === $update && $post_before instanceof WP_Post && self::is_public( $post_before ) ? $post_before : null;

		// Nothing that makes up the address changed: nothing to look at (and no option or meta to read).
		if ( null !== $before && ! self::may_differ( $before, $post ) ) {
			return;
		}

		try {
			if ( ! $this->auto->follows( LedgerStore::KIND_POST ) || ! self::is_exact( $post ) ) {
				return;
			}

			$new = get_permalink( $post );
			$old = null === $before ? null : get_permalink( $before );

			if ( is_string( $new ) ) {
				$this->auto->handle( LedgerStore::KIND_POST, $post_id, is_string( $old ) ? $old : null, $new );
			}
		} catch ( Throwable ) {
			// A save is never failed by the automatic redirects; the report of the next change shows what is left.
			return;
		}
	}

	/**
	 * A post is about to be deleted for good: the rules that were made for it go with it.
	 *
	 * @param mixed $post_id The id of the post.
	 */
	public function on_deleting( mixed $post_id ): void {
		if ( ! is_int( $post_id ) ) {
			return;
		}

		try {
			$this->auto->forget( LedgerStore::KIND_POST, $post_id );
		} catch ( Throwable ) {
			return;
		}
	}

	/**
	 * Whether a post has a public address: published, a viewable content type, not an attachment.
	 *
	 * @param WP_Post $post The post.
	 */
	private static function is_public( WP_Post $post ): bool {
		return 'publish' === $post->post_status && 'attachment' !== $post->post_type && is_post_type_viewable( $post->post_type );
	}

	/**
	 * Whether a field that makes up the address of a post differs between the two versions.
	 *
	 * @param WP_Post $before The post as it was.
	 * @param WP_Post $after  The post as it is.
	 */
	private static function may_differ( WP_Post $before, WP_Post $after ): bool {
		return $before->post_name !== $after->post_name || (int) $before->post_parent !== (int) $after->post_parent || $before->post_date !== $after->post_date || $before->post_type !== $after->post_type;
	}

	/**
	 * Whether the old address of the post can be rebuilt exactly: the address of a hierarchical type is its path; the address of another type follows
	 * the permalink structure of the type, which has to be made of fields of the post only (Permalinks).
	 *
	 * @param WP_Post $post The post.
	 */
	private static function is_exact( WP_Post $post ): bool {
		if ( is_post_type_hierarchical( $post->post_type ) ) {
			return true;
		}

		if ( 'post' === $post->post_type ) {
			return Permalinks::is_exact( (string) get_option( 'permalink_structure', '' ) );
		}

		global $wp_rewrite;

		$structure = is_object( $wp_rewrite ) ? $wp_rewrite->get_extra_permastruct( $post->post_type ) : false;

		return Permalinks::is_exact( is_string( $structure ) ? $structure : '', $post->post_type );
	}
}
