<?php
/**
 * Who may do what with the link checker, for any person (the current one, or the one a queued candidate belongs to).
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Crawler;

use Closure;
use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Infrastructure\WordPress\Access as ObjectAccess;
use MagneroSEO\Infrastructure\WordPress\Access\Gate;

/**
 * The questions the link checker asks, each for an explicit person (a user ID), so that the same rules answer for the person at the screen or the tool and
 * for the person a queued candidate was queued for when the schedule runs it later (the schedule has no current user and never borrows one's rights:
 * every request it makes is judged for the stored person, now). The permissions are the existing ones of the role policy; nothing is created or changed.
 *
 *  - content: the CONTENT permission (delegable): work on content the person can edit. Per source post the right to edit that very post is asked FIRST
 *    (post()), and the permission second; the object right is never replaced by the permission.
 *  - reports: the REPORTS or the CONTENT permission: look at the results.
 *  - site: the SECURITY permission, which only an administrator holds and no policy delegates. It is the same one that the analysis module asks for work on
 *    the whole site (a scan step of the site, running the queue, clearing, configuring): a person who may edit their own posts must not run or clear a
 *    queue that holds other people's links.
 *  - redirects: the REDIRECTS permission (delegable): create a redirect rule. The redirect management asks it again for the current person.
 *
 * An administrator holds every permission and may edit every existing post; a user who is nobody (0) holds nothing.
 */
final class Rights {

	/**
	 * Creates the rights.
	 *
	 * @param Closure $permitted Takes a user ID and a Permission constant, returns whether that user holds it.
	 * @param Closure $edit_post Takes a user ID and a post ID, returns whether that user may edit that post (the WordPress right on the object).
	 * @param Closure $current   Returns the ID of the person at the screen or the tool, 0 for nobody.
	 * @phpstan-param Closure(int, string): bool $permitted
	 * @phpstan-param Closure(int, int): bool    $edit_post
	 * @phpstan-param Closure(): int             $current
	 */
	public function __construct(
		private readonly Closure $permitted,
		private readonly Closure $edit_post,
		private readonly Closure $current,
	) {
	}

	/**
	 * The rights of a site: the gate answers the permissions, the access service the right on a post.
	 *
	 * @param Gate         $gate   The one gate.
	 * @param ObjectAccess $access The right on one post.
	 */
	public static function for_site( Gate $gate, ObjectAccess $access ): self {
		return new self(
			static fn ( int $user, string $permission ): bool => $gate->allows_user( $user, $permission ),
			static fn ( int $user, int $post_id ): bool => $access->user_can_edit_post( $user, $post_id ),
			static fn (): int => get_current_user_id()
		);
	}

	/**
	 * The person at the screen or the tool, 0 for nobody.
	 */
	public function user(): int {
		return max( 0, (int) ( $this->current )() );
	}

	/**
	 * Whether a person may do content work (the CONTENT permission; the right on each post is asked by post()).
	 *
	 * @param int $user The user ID.
	 */
	public function content( int $user ): bool {
		return $user > 0 && true === ( $this->permitted )( $user, Permission::CONTENT );
	}

	/**
	 * Whether a person may look at the results (the REPORTS or the CONTENT permission).
	 *
	 * @param int $user The user ID.
	 */
	public function reports( int $user ): bool {
		return $user > 0 && ( true === ( $this->permitted )( $user, Permission::REPORTS ) || true === ( $this->permitted )( $user, Permission::CONTENT ) );
	}

	/**
	 * Whether a person may do work on the whole site (the SECURITY permission: administrators).
	 *
	 * @param int $user The user ID.
	 */
	public function site( int $user ): bool {
		return $user > 0 && true === ( $this->permitted )( $user, Permission::SECURITY );
	}

	/**
	 * Whether a person may manage redirect rules (the REDIRECTS permission).
	 *
	 * @param int $user The user ID.
	 */
	public function redirects( int $user ): bool {
		return $user > 0 && true === ( $this->permitted )( $user, Permission::REDIRECTS );
	}

	/**
	 * Whether a person may do content work on one source post: the right to edit that very post first, the CONTENT permission second.
	 *
	 * @param int $user    The user ID.
	 * @param int $post_id The post ID.
	 */
	public function post( int $user, int $post_id ): bool {
		return $user > 0 && $post_id > 0 && $this->object( $user, $post_id ) && $this->content( $user );
	}

	/**
	 * Whether a person may edit one post (the WordPress right on the object alone). A post that does not exist is not editable.
	 *
	 * @param int $user    The user ID.
	 * @param int $post_id The post ID.
	 */
	public function object( int $user, int $post_id ): bool {
		return $user > 0 && $post_id > 0 && true === ( $this->edit_post )( $user, $post_id );
	}
}
