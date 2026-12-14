<?php
/**
 * Who may do what with the technical module.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Technical;

use Closure;
use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Infrastructure\WordPress\Access;
use MagneroSEO\Infrastructure\WordPress\Access\Gate;
use Throwable;

/**
 * The three questions the technical module asks, each answered by a closure so that the permission model is the one the rest of the product uses:
 *
 *  - settings(): may the current person change and read the site wide settings of the module? It is the SETTINGS permission of the role policy, which is not delegable
 *    today: only a person with manage_options holds it. The verification codes ask for manage_options on top of it (see Management), whatever the policy says;
 *  - post(): may the current person change the advanced robots directives of one post? The WordPress right on that very post comes first and the CONTENT permission of the
 *    role policy second; the second never replaces the first (Access::user_can_edit_post_with());
 *  - term(): the same for one term (Access::user_can_edit_term_with()).
 *
 * Without closures nobody but an administrator passes. A closure that throws answers no. Nothing is written, granted or cached here; every call asks again.
 */
final class Rights {

	/**
	 * Creates the rights.
	 *
	 * @param Closure|null $settings Receives nothing, answers whether the current person may manage the settings.
	 * @param Closure|null $post     Receives the user ID and the post ID, answers whether that person may change the directives of that post.
	 * @param Closure|null $term     Receives the user ID and the term ID, answers whether that person may change the directives of that term.
	 */
	public function __construct(
		private readonly ?Closure $settings = null,
		private readonly ?Closure $post = null,
		private readonly ?Closure $term = null,
	) {
	}

	/**
	 * The rights of the role policy.
	 *
	 * @param Gate   $gate   The gate of the role policy.
	 * @param Access $access The object rights.
	 */
	public static function for_site( Gate $gate, Access $access ): self {
		return new self(
			$gate->closure( Permission::SETTINGS ),
			static fn ( int $user_id, int $post_id ): bool => $access->user_can_edit_post_with( $user_id, $post_id, Permission::CONTENT ),
			static fn ( int $user_id, int $term_id ): bool => $access->user_can_edit_term_with( $user_id, $term_id, Permission::CONTENT )
		);
	}

	/**
	 * Whether the current person may manage the settings of the module.
	 */
	public function settings(): bool {
		try {
			return null === $this->settings ? current_user_can( 'manage_options' ) : true === ( $this->settings )();
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Whether the current person is an administrator of the site (the right the verification codes need besides the settings permission).
	 */
	public function administrator(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Whether the current person may read and change the directives of one post.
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

	/**
	 * Whether the current person may read and change the directives of one term.
	 *
	 * @param int $term_id The term ID.
	 */
	public function term( int $term_id ): bool {
		$user_id = get_current_user_id();

		if ( $user_id < 1 || $term_id < 1 ) {
			return false;
		}

		try {
			if ( null === $this->term ) {
				return user_can( $user_id, 'edit_term', $term_id ) && user_can( $user_id, 'manage_options' );
			}

			return true === ( $this->term )( $user_id, $term_id );
		} catch ( Throwable ) {
			return false;
		}
	}
}
