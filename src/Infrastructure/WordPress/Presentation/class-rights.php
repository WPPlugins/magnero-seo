<?php
/**
 * Who may do what with the public SEO projection.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Presentation;

use Closure;
use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Infrastructure\WordPress\Access;
use MagneroSEO\Infrastructure\WordPress\Access\Gate;
use Throwable;

/**
 * The questions the projection asks, each answered by a closure so that the permission model is the one the rest of the product uses:
 *
 *  - settings(): may the current person change and read the switches of the projection and look at the projection of any address with its diagnostics? It is the SETTINGS permission of the
 *    role policy, which is not delegable today: only a person with manage_options holds it. The diagnostics of an address tell why a page was refused (a draft exists there), which is
 *    why they are not offered to anybody who may only read reports;
 *  - reports(): may the current person read what the projection is (its switches, its fields, its limits, the modules it depends on)? The REPORTS permission; nothing about any page;
 *  - post(): may the current person preview one post? The WordPress right on that very post comes first and the CONTENT permission of the role policy second; the second never replaces the
 *    first (Access::user_can_edit_post_with());
 *  - term(): the same for one term (Access::user_can_edit_term_with()).
 *
 * Without closures nobody but an administrator passes. A closure that throws answers no. Nothing is written, granted or cached here; every call asks again.
 */
final class Rights {

	/**
	 * Creates the rights.
	 *
	 * @param Closure|null $settings Receives nothing, answers whether the current person may manage the settings.
	 * @param Closure|null $reports  Receives nothing, answers whether the current person may read the reports.
	 * @param Closure|null $post     Receives the user ID and the post ID, answers whether that person may preview that post.
	 * @param Closure|null $term     Receives the user ID and the term ID, answers whether that person may preview that term.
	 */
	public function __construct(
		private readonly ?Closure $settings = null,
		private readonly ?Closure $reports = null,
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
			$gate->closure( Permission::REPORTS ),
			static fn ( int $user_id, int $post_id ): bool => $access->user_can_edit_post_with( $user_id, $post_id, Permission::CONTENT ),
			static fn ( int $user_id, int $term_id ): bool => $access->user_can_edit_term_with( $user_id, $term_id, Permission::CONTENT )
		);
	}

	/**
	 * Whether the current person may manage the settings and read the diagnostics of an address.
	 */
	public function settings(): bool {
		try {
			return null === $this->settings ? current_user_can( 'manage_options' ) : true === ( $this->settings )();
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Whether the current person may read what the projection is.
	 */
	public function reports(): bool {
		try {
			return null === $this->reports ? current_user_can( 'manage_options' ) : true === ( $this->reports )();
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Whether the current person may preview one post.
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
	 * Whether the current person may preview one term.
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
