<?php
/**
 * Who may do what with the advanced schema.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Schema\Advanced;

use Closure;
use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Infrastructure\WordPress\Access;
use MagneroSEO\Infrastructure\WordPress\Access\Gate;
use Throwable;

/**
 * The two questions the advanced schema asks, each answered by a closure so that the permission model is the one the rest of the product uses and
 * nothing in this family can disagree with it:
 *
 *  - post(): may the current person change the schema entries of one post? The WordPress right on that very post (edit_post) is asked first and a
 *    permission of the role policy (CONTENT) second; the second never replaces the first (Access::user_can_edit_post_with()). Reading what is stored
 *    for a post needs the same right.
 *  - settings(): may the current person manage the template library of the site (and read it)? It is the SETTINGS permission of the role policy, which
 *    is not delegable today: only a person with manage_options holds it.
 *
 * Without closures nobody but an administrator passes: post() then asks edit_post on that post and manage_options, and settings() asks manage_options.
 * A closure that throws answers no. Nothing is written, granted or cached here; every call asks again.
 */
final class Rights {

	/**
	 * Creates the rights.
	 *
	 * @param Closure|null $settings Receives nothing, answers whether the current person may manage the templates.
	 * @param Closure|null $post     Receives the user ID and the post ID, answers whether that person may change the schema of that post.
	 */
	public function __construct(
		private readonly ?Closure $settings = null,
		private readonly ?Closure $post = null,
	) {
	}

	/**
	 * The rights of the role policy: the SETTINGS permission for the templates, and the WordPress right on the post with the CONTENT permission for a post.
	 *
	 * @param Gate   $gate   The gate of the role policy.
	 * @param Access $access The object rights.
	 */
	public static function for_site( Gate $gate, Access $access ): self {
		return new self(
			$gate->closure( Permission::SETTINGS ),
			static fn ( int $user_id, int $post_id ): bool => $access->user_can_edit_post_with( $user_id, $post_id, Permission::CONTENT )
		);
	}

	/**
	 * Whether the current person may manage the template library.
	 */
	public function settings(): bool {
		try {
			return null === $this->settings ? current_user_can( 'manage_options' ) : true === ( $this->settings )();
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Whether the current person may read and change the schema entries of one post.
	 *
	 * @param int $post_id The post ID.
	 */
	public function post( int $post_id ): bool {
		$user_id = get_current_user_id();

		if ( $user_id < 1 || $post_id < 1 ) {
			return false;
		}

		try {
			if ( null === $this->post ) {
				return user_can( $user_id, 'edit_post', $post_id ) && user_can( $user_id, 'manage_options' );
			}

			return true === ( $this->post )( $user_id, $post_id );
		} catch ( Throwable ) {
			return false;
		}
	}
}
