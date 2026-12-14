<?php
/**
 * Runs a piece of work for a user, so that every right is asked of that user.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing;

use Closure;

/**
 * A queued batch has no signed-in user: the cron request is the system. The writes of an operation are nevertheless made for the person who confirmed
 * it, and every right is asked again for that person before each post (the content permission and the right to edit that very post, through the same
 * gates the screens use). This helper makes that person the current user for the duration of one piece of work and puts the previous user back, an
 * error included, so that the permission checks, the author of a new revision and every hook that reads the current user see the person the work is for.
 * It grants nothing: a user who no longer exists, or who lost a right, is simply refused by the same checks.
 */
final class Actor {

	/**
	 * Whether a user exists.
	 *
	 * @param int $user_id User ID.
	 */
	public static function exists( int $user_id ): bool {
		return $user_id > 0 && false !== get_userdata( $user_id );
	}

	/**
	 * Runs the work as a user.
	 *
	 * @param int     $user_id User ID; the work runs as the current user when it is the user already.
	 * @param Closure $work    The work.
	 * @return mixed What the work returned.
	 */
	public static function run_as( int $user_id, Closure $work ): mixed {
		$before = get_current_user_id();

		if ( $before === $user_id ) {
			return $work();
		}

		wp_set_current_user( $user_id );

		try {
			return $work();
		} finally {
			wp_set_current_user( $before );
		}
	}
}
