<?php
/**
 * The decision whether a person holds a permission.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Access;

/**
 * The one rule that answers "does this person hold this permission?", with the facts handed in so that it stands on its own (no WordPress call).
 * Every screen, form, service and REST or MCP route of the product asks it through the Gate; there is no second copy of the rule.
 *
 * In this order, the first line that applies decides:
 *
 *   1. a name that is not in the catalogue: denied ("unknown"), so a mistyped or invented action is never allowed;
 *   2. an administrator (manage_options): allowed, for every permission of the catalogue, whatever the policy says ("admin"), so nobody can lock
 *      the owner out;
 *   3. a permission that only administrators hold (policy, secrets, connections, security): denied ("admin_only");
 *   4. a delegable permission that nothing in this build follows yet: denied ("unavailable");
 *   5. a person who lacks the WordPress floor of the permission: denied ("floor");
 *   6. a role of the person that the policy grants the permission to: allowed ("granted", with that role);
 *   7. otherwise denied ("not_granted").
 *
 * The facts are about the person, never about an object: the right to edit one post or term is a separate WordPress check that this rule never
 * stands in for.
 */
final class Authorizer {

	/**
	 * Decides and says why.
	 *
	 * @param Policy   $policy     The policy that is in force (the empty one when the stored one is not honoured).
	 * @param string   $permission The permission asked for.
	 * @param bool     $is_admin   Whether the person holds manage_options.
	 * @param string[] $roles      The WordPress roles of the person.
	 * @param bool     $has_floor  Whether the person holds the WordPress floor of the permission (only read for a delegable permission).
	 * @return array{allowed: bool, reason: string, role: string}
	 */
	public static function decide( Policy $policy, string $permission, bool $is_admin, array $roles, bool $has_floor ): array {
		if ( ! Permission::is_known( $permission ) ) {
			return self::answer( false, 'unknown' );
		}

		if ( $is_admin ) {
			return self::answer( true, 'admin' );
		}

		if ( Permission::is_admin_only( $permission ) ) {
			return self::answer( false, 'admin_only' );
		}

		if ( ! Permission::is_available( $permission ) ) {
			return self::answer( false, 'unavailable' );
		}

		if ( ! $has_floor ) {
			return self::answer( false, 'floor' );
		}

		foreach ( $roles as $role ) {
			if ( $policy->granted( $role, $permission ) ) {
				return self::answer( true, 'granted', $role );
			}
		}

		return self::answer( false, 'not_granted' );
	}

	/**
	 * Whether the person holds the permission.
	 *
	 * @param Policy   $policy     The policy that is in force.
	 * @param string   $permission The permission asked for.
	 * @param bool     $is_admin   Whether the person holds manage_options.
	 * @param string[] $roles      The WordPress roles of the person.
	 * @param bool     $has_floor  Whether the person holds the WordPress floor of the permission.
	 */
	public static function allows( Policy $policy, string $permission, bool $is_admin, array $roles, bool $has_floor ): bool {
		return self::decide( $policy, $permission, $is_admin, $roles, $has_floor )['allowed'];
	}

	/**
	 * Builds an answer.
	 *
	 * @param bool   $allowed Whether the permission is held.
	 * @param string $reason  Why.
	 * @param string $role    The role the grant came from, for "granted".
	 * @return array{allowed: bool, reason: string, role: string}
	 */
	private static function answer( bool $allowed, string $reason, string $role = '' ): array {
		return array(
			'allowed' => $allowed,
			'reason'  => $reason,
			'role'    => $role,
		);
	}
}
