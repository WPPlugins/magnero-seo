<?php
/**
 * The real answers to the questions of the Guard.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\MCP;

use MagneroSEO\Infrastructure\WordPress\Access;
use WP_Error;
use WP_Post;

/**
 * Rights over the Access class of the plugin: the object rights of WordPress (edit_post, edit_term) first and the permission of the role policy through the
 * gate, exactly as the REST routes and the screens ask them. It adds nothing and widens nothing. The one addition is the narrow question of AttachmentRights, asked only for the preview of an image suggestion: it needs a real
 * attachment, the core right to edit that very attachment and, when the tool has one, the permission of the role policy; the reader of the suggestions enforces the parent, the public state and the image type on top.
 */
final class AccessRights implements Rights, AttachmentRights {

	/**
	 * Creates the answers.
	 *
	 * @param Access $access The object rights and the role policy.
	 */
	public function __construct( private readonly Access $access ) {
	}

	/**
	 * Whether the current user holds a permission of the role policy.
	 *
	 * @param string $permission A Permission constant.
	 */
	public function permission( string $permission ): true|WP_Error {
		return $this->access->permission( $permission );
	}

	/**
	 * Whether the current user may edit one post, and holds the permission when one is given.
	 *
	 * @param int         $post_id    The post ID.
	 * @param string|null $permission A Permission constant, null for the object right alone.
	 */
	public function edit_post( int $post_id, ?string $permission ): true|WP_Error {
		return null === $permission ? $this->access->edit_post( $post_id ) : $this->access->edit_post_with( $post_id, $permission );
	}

	/**
	 * Whether the current user may edit one attachment, and holds the permission when one is given. The answers follow the order of the post right: signed in (401), a real attachment (404), the core right to edit that
	 * attachment (403), and only then the permission of the role policy, which never stands in for the right on the attachment.
	 *
	 * @param int         $id         The attachment ID.
	 * @param string|null $permission A Permission constant, null for the object right alone.
	 */
	public function edit_attachment( int $id, ?string $permission ): true|WP_Error {
		if ( ! is_user_logged_in() ) {
			return Fail::error( 'mcp_unauthenticated', 'Authentication is required.', 401 );
		}

		$post = $id > 0 ? get_post( $id ) : null;

		if ( ! $post instanceof WP_Post || 'attachment' !== $post->post_type ) {
			return Fail::error( 'mcp_not_found', 'The object does not exist.', 404 );
		}

		if ( ! current_user_can( 'edit_post', $id ) ) {
			return Fail::error( 'mcp_forbidden', 'You are not allowed to do that.', 403 );
		}

		return null === $permission ? true : $this->access->permission( $permission );
	}

	/**
	 * Whether the current user may edit one term, and holds the permission when one is given.
	 *
	 * @param string      $taxonomy   The taxonomy.
	 * @param int         $term_id    The term ID.
	 * @param string|null $permission A Permission constant, null for the object right alone.
	 */
	public function edit_term( string $taxonomy, int $term_id, ?string $permission ): true|WP_Error {
		return null === $permission ? $this->access->edit_term( $taxonomy, $term_id ) : $this->access->edit_term_with( $taxonomy, $term_id, $permission );
	}
}
