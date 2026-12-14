<?php
/**
 * The questions about who may do what that the Guard asks.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\MCP;

use WP_Error;

/**
 * The three questions of the Guard, as one seam: a permission of the role policy, and the right to edit one post or one term (asked FIRST, together with
 * the permission when the tool has one). AccessRights answers them with the real WordPress rights and the gate; a test answers them with a recording stand-in.
 * An answer other than exactly true is a refusal (a WP_Error with its HTTP status).
 */
interface Rights {

	/**
	 * Whether the current user holds a permission of the role policy.
	 *
	 * @param string $permission A Permission constant.
	 */
	public function permission( string $permission ): true|WP_Error;

	/**
	 * Whether the current user may edit one post, and holds the permission when one is given. The object right comes first.
	 *
	 * @param int         $post_id    The post ID.
	 * @param string|null $permission A Permission constant, null for the object right alone.
	 */
	public function edit_post( int $post_id, ?string $permission ): true|WP_Error;

	/**
	 * Whether the current user may edit one term, and holds the permission when one is given. The object right comes first.
	 *
	 * @param string      $taxonomy   The taxonomy.
	 * @param int         $term_id    The term ID.
	 * @param string|null $permission A Permission constant, null for the object right alone.
	 */
	public function edit_term( string $taxonomy, int $term_id, ?string $permission ): true|WP_Error;
}
