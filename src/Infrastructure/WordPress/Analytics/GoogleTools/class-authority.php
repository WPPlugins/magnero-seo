<?php
/**
 * Who may do what with the Google tools, asked about a named person.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analytics\GoogleTools;

use Closure;
use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Infrastructure\WordPress\Connections\Context;

/**
 * Every question of rights of the family has the person in it, so that the same question can be asked for the person who is clicking now and for the person a queued job
 * was made by (the actor), whose rights are looked at again before every outward step; nobody is ever replaced by an administrator. The answers come from two closures of the code that
 * composes the plugin: the role policy (the permission of a person, Gate::allows_user) and the right on one object (edit_post, edit_term). Without the first only an administrator
 * (manage_options) holds a permission, as it is in Access without a gate; without the second the WordPress edit right of the object is asked (user_can).
 *
 * The permissions follow the product's policy: reading and running the tools needs the REPORTS permission (delegable, with its floor of edit_posts), on top of the right on the
 * object itself when the work is about a post or a term; the settings, the key, the schedules and the configured addresses need the CONNECTIONS permission (administrators only).
 * A configured address is no WordPress object: working on one needs the CONNECTIONS permission.
 *
 * Every answer is the rights of the moment of the question (the role policy and WordPress are asked live), so each question is marked impure for the static analysis: the question that is asked again after a stored
 * row was read (the re-checks of Management, Boundary and Runner) is a new question with a new answer, never the first answer remembered.
 */
final class Authority {

	/**
	 * Creates the authority.
	 *
	 * @param Closure|null $allows   Takes a user ID and a Permission constant and returns whether the person holds it; manage_options only when none is given.
	 * @param Closure|null $can_edit Takes a user ID, "post" or "term" and an ID and returns whether the person may edit it (true), may not or it is not there; the WordPress right when none is given.
	 * @param Context      $context  The request facts (the current person).
	 */
	public function __construct(
		private readonly ?Closure $allows,
		private readonly ?Closure $can_edit,
		private readonly Context $context,
	) {
	}

	/**
	 * The person of the running request, 0 for nobody.
	 */
	public function user(): int {
		return max( 0, $this->context->user() );
	}

	/**
	 * Whether a person holds a permission of the role policy.
	 *
	 * @param int    $user       The user ID.
	 * @param string $permission A Permission constant.
	 *
	 * @phpstan-impure
	 */
	public function permits( int $user, string $permission ): bool {
		if ( $user < 1 || ! Permission::is_known( $permission ) ) {
			return false;
		}

		return null === $this->allows ? user_can( $user, 'manage_options' ) : true === ( $this->allows )( $user, $permission );
	}

	/**
	 * Whether a person may read the reports and run the tools.
	 *
	 * @param int $user The user ID.
	 *
	 * @phpstan-impure
	 */
	public function may_read( int $user ): bool {
		return $this->permits( $user, Permission::REPORTS );
	}

	/**
	 * Whether a person may change the settings, the key, the schedules and the configured addresses.
	 *
	 * @param int $user The user ID.
	 *
	 * @phpstan-impure
	 */
	public function may_manage( int $user ): bool {
		return $this->permits( $user, Permission::CONNECTIONS );
	}

	/**
	 * Whether a person may work on an object: the right on a post or a term (WordPress's own), or, for a configured address, the permission to manage.
	 *
	 * @param int    $user The user ID.
	 * @param string $kind "post", "term" or "url".
	 * @param int    $id   The ID of the post or term, or of the configured address.
	 *
	 * @phpstan-impure
	 */
	public function may_use_object( int $user, string $kind, int $id ): bool {
		if ( 'url' === $kind ) {
			return $this->may_manage( $user );
		}

		if ( $user < 1 || $id < 1 || ! in_array( $kind, array( 'post', 'term' ), true ) ) {
			return false;
		}

		if ( null !== $this->can_edit ) {
			return true === ( $this->can_edit )( $user, $kind, $id );
		}

		return 'post' === $kind ? user_can( $user, 'edit_post', $id ) : user_can( $user, 'edit_term', $id );
	}

	/**
	 * Whether a person may read the reports AND work on the object: what every read of a stored result and every run asks.
	 *
	 * @param int    $user The user ID.
	 * @param string $kind "post", "term" or "url".
	 * @param int    $id   The ID.
	 *
	 * @phpstan-impure
	 */
	public function may_read_object( int $user, string $kind, int $id ): bool {
		return $this->may_read( $user ) && $this->may_use_object( $user, $kind, $id );
	}
}
