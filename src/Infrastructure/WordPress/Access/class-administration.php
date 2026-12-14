<?php
/**
 * The service that reads and changes the role policy, for the Roles screen and for any REST or MCP route.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Access;

use Closure;
use InvalidArgumentException;
use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\Access\Policy;
use MagneroSEO\Domain\Issue;

/**
 * Reads and changes the role policy. It is transport-free: it takes a capability closure and answers with plain arrays, so the Roles screen and a
 * future REST or MCP route share one set of rules. Only a person who may administer the policy (the closure; the Roles screen hands in
 * manage_options through the gate, and nothing that is not an administrator is ever let in) can read it or change it.
 *
 * The method save() is strict and all-or-nothing:
 *  - only the roles the form showed are changed; a grant of a role that was not shown (for example a role another plugin registered and removed
 *    since) is carried over untouched, and so is a grant of a permission that no screen follows yet;
 *  - every posted permission must be in the catalogue, delegable and available, every posted role must exist, not be an administrator and be one
 *    a policy can name, and a permission that is newly given needs the WordPress floor on that role (a role that lacks edit_posts cannot be given
 *    the permission to read the reports): a role is never made able to do more than WordPress already lets it do;
 *  - the form names the revision it was printed from, and a write against another revision is refused as stale; a newer or damaged stored
 *    document is never written (blocked);
 *  - an unchanged result writes nothing.
 * The refusals are fixed words that never carry what was posted.
 *
 * @phpstan-type View array{slug: string, name: string, admin: bool, floors: array<string, bool>}
 * @phpstan-type RoleView array{slug: string, name: string, admin: bool, floors: array<string, bool>, granted: list<string>}
 * @phpstan-type Snapshot array{status: string, state: string, blocked: string|null, revision: int, updated_at: int, updated_by: int, roles: list<RoleView>, orphans: list<array{slug: string, granted: list<string>}>}
 * @phpstan-type Saved array{status: string, issues: list<Issue>, changed: bool, revision: int}
 */
final class Administration {

	public const OK        = 'ok';
	public const FORBIDDEN = 'forbidden';
	public const INVALID   = 'invalid_input';
	public const STALE     = 'stale';
	public const BLOCKED   = 'blocked';
	public const FAILED    = 'failed';

	/**
	 * Creates the service.
	 *
	 * @param PolicyStore  $store The store of the policy.
	 * @param Closure      $can   Gives true while the current person may administer the policy.
	 * @param Closure|null $roles Gives the roles of the site as a list of arrays with the keys slug, name and capabilities; the WordPress ones when null.
	 */
	public function __construct( private readonly PolicyStore $store, private readonly Closure $can, private readonly ?Closure $roles = null ) {
	}

	/**
	 * The policy in force and the roles of the site, for the screen. Nothing is written.
	 *
	 * @return array<string, mixed>
	 * @phpstan-return Snapshot
	 */
	public function snapshot(): array {
		$empty = array(
			'status'     => self::FORBIDDEN,
			'state'      => Policy::STATE_ABSENT,
			'blocked'    => null,
			'revision'   => 0,
			'updated_at' => 0,
			'updated_by' => 0,
			'roles'      => array(),
			'orphans'    => array(),
		);

		if ( true !== ( $this->can )() ) {
			return $empty;
		}

		$read   = $this->store->inspect();
		$policy = $read['policy'];
		$views  = $this->views();
		$known  = array();

		foreach ( $views as $view ) {
			$known[ $view['slug'] ] = true;
		}

		$orphans = array();

		foreach ( $policy->grants() as $slug => $granted ) {
			if ( ! isset( $known[ $slug ] ) ) {
				$orphans[] = array(
					'slug'    => $slug,
					'granted' => $granted,
				);
			}
		}

		return array(
			'status'     => self::OK,
			'state'      => $read['state'],
			'blocked'    => $this->store->blocker(),
			'revision'   => $policy->revision(),
			'updated_at' => $policy->updated_at(),
			'updated_by' => $policy->updated_by(),
			'roles'      => array_map(
				static fn ( array $view ): array => array_merge( $view, array( 'granted' => $policy->of_role( $view['slug'] ) ) ),
				$views
			),
			'orphans'    => $orphans,
		);
	}

	/**
	 * Applies the grants of the roles the form showed.
	 *
	 * @param array<array-key, mixed> $grants   What was posted: role slug to the list of permissions that were ticked.
	 * @param string[]                $shown    The roles the form showed (a shown role with nothing ticked has nothing granted).
	 * @param int                     $revision The revision of the policy the form was printed from.
	 * @param int                     $at       Unix time of the write.
	 * @param int                     $by       User ID of the writer.
	 * @return array<string, mixed>
	 * @phpstan-return Saved
	 */
	public function save( array $grants, array $shown, int $revision, int $at, int $by ): array {
		if ( true !== ( $this->can )() ) {
			return self::saved( self::FORBIDDEN, array(), false, 0 );
		}

		$read    = $this->store->inspect();
		$current = $read['policy'];

		if ( null !== $this->store->blocker() ) {
			return self::saved( self::BLOCKED, array(), false, $current->revision() );
		}

		if ( $current->revision() !== $revision ) {
			return self::saved( self::STALE, array(), false, $current->revision() );
		}

		$planned = $this->plan( $current, $grants, $shown );

		if ( array() !== $planned['issues'] ) {
			return self::saved( self::INVALID, $planned['issues'], false, $current->revision() );
		}

		try {
			$next = Policy::normalize( $planned['grants'] );
		} catch ( InvalidArgumentException ) {
			return self::saved( self::INVALID, array( new Issue( 'grants', 'too_many', __( 'A policy holds more roles than it takes.', 'magnero-seo' ) ) ), false, $current->revision() );
		}

		if ( $next === $current->grants() ) {
			return self::saved( self::OK, array(), false, $current->revision() );
		}

		$outcome = $this->store->save( $current->with_grants( $next, $at, $by ), $revision );

		return match ( $outcome ) {
			PolicyStore::SAVED => self::saved( self::OK, array(), true, $revision + 1 ),
			PolicyStore::STALE => self::saved( self::STALE, array(), false, $current->revision() ),
			PolicyStore::BLOCKED => self::saved( self::BLOCKED, array(), false, $current->revision() ),
			default => self::saved( self::FAILED, array(), false, $current->revision() ),
		};
	}

	/**
	 * Works out the grants a form asks for, and every problem with it.
	 *
	 * @param Policy                  $current The policy in force.
	 * @param array<array-key, mixed> $grants  What was posted.
	 * @param string[]                $shown   The roles the form showed.
	 * @return array{grants: array<string, list<string>>, issues: list<Issue>}
	 */
	private function plan( Policy $current, array $grants, array $shown ): array {
		$views  = array();
		$issues = array();
		$result = $current->grants();

		foreach ( $this->views() as $view ) {
			$views[ $view['slug'] ] = $view;
		}

		foreach ( array_keys( $grants ) as $role ) {
			if ( ! in_array( (string) $role, $shown, true ) ) {
				$issues['not_shown'] = new Issue( 'grants', 'not_shown', __( 'The form named a role it did not show. Nothing was changed.', 'magnero-seo' ) );
			}
		}

		foreach ( array_values( array_unique( $shown ) ) as $role ) {
			$view = $views[ $role ] ?? null;

			if ( null === $view ) {
				$issues['unknown_role'] = new Issue( 'grants', 'unknown_role', __( 'A role in the form does not exist on this site.', 'magnero-seo' ) );

				continue;
			}

			if ( 1 !== preg_match( Policy::ROLE_PATTERN, $role ) ) {
				$issues['role_unsupported'] = new Issue( 'grants', 'role_unsupported', __( 'A role in the form has a name a policy cannot hold.', 'magnero-seo' ) );

				continue;
			}

			$posted = $grants[ $role ] ?? array();

			if ( $view['admin'] ) {
				if ( array() !== $posted ) {
					$issues['admin_role'] = new Issue( 'grants', 'admin_role', __( 'Administrators already hold every permission; nothing can be granted to them.', 'magnero-seo' ) );
				}

				continue;
			}

			if ( ! is_array( $posted ) || ! array_is_list( $posted ) ) {
				$issues['unknown_permission'] = new Issue( 'grants', 'unknown_permission', __( 'A permission in the form is not known.', 'magnero-seo' ) );

				continue;
			}

			$held = $current->of_role( $role );
			$next = array_values( array_diff( $held, Permission::available() ) );

			foreach ( $posted as $permission ) {
				$problem = $this->problem( $permission, $held, $view );

				if ( null !== $problem ) {
					$issues[ $problem->code ] = $problem;

					continue;
				}

				$next[] = (string) $permission;
			}

			$result[ $role ] = $next;
		}

		return array(
			'grants' => $result,
			'issues' => array_values( $issues ),
		);
	}

	/**
	 * The problem with one posted permission of one role, or null when it may be granted.
	 *
	 * @param mixed                $permission The posted permission.
	 * @param string[]             $held       What the role already holds in the policy.
	 * @param array<string, mixed> $view The role.
	 * @phpstan-param View $view
	 */
	private function problem( mixed $permission, array $held, array $view ): ?Issue {
		if ( ! is_string( $permission ) || ! Permission::is_known( $permission ) ) {
			return new Issue( 'grants', 'unknown_permission', __( 'A permission in the form is not known.', 'magnero-seo' ) );
		}

		if ( ! Permission::is_delegable( $permission ) ) {
			return new Issue( 'grants', 'not_delegable', __( 'A permission in the form can only be held by administrators.', 'magnero-seo' ) );
		}

		if ( ! Permission::is_available( $permission ) ) {
			return new Issue( 'grants', 'unavailable', __( 'A permission in the form cannot be granted yet: nothing in this version follows it.', 'magnero-seo' ) );
		}

		$floor = Permission::floor( $permission );

		if ( ! in_array( $permission, $held, true ) && ( null === $floor || true !== ( $view['floors'][ $floor ] ?? false ) ) ) {
			return new Issue( 'grants', 'floor', __( 'A role cannot be given a permission without the WordPress capability that permission builds on.', 'magnero-seo' ) );
		}

		return null;
	}

	/**
	 * The roles of the site, with what each holds of the floors.
	 *
	 * @return list<array{slug: string, name: string, admin: bool, floors: array<string, bool>}>
	 */
	private function views(): array {
		$roles = null === $this->roles ? self::wordpress_roles() : ( $this->roles )();
		$views = array();

		foreach ( $roles as $role ) {
			$slug = $role['slug'];
			$caps = $role['capabilities'];

			$floors = array();

			foreach ( Permission::floors() as $floor ) {
				$floors[ $floor ] = true === ( $caps[ $floor ] ?? false );
			}

			$views[] = array(
				'slug'   => $slug,
				'name'   => $role['name'],
				'admin'  => true === ( $caps['manage_options'] ?? false ),
				'floors' => $floors,
			);
		}

		return $views;
	}

	/**
	 * The roles WordPress knows on this site, in the order they were registered.
	 *
	 * @return list<array{slug: string, name: string, capabilities: array<string, mixed>}>
	 */
	private static function wordpress_roles(): array {
		$roles = array();

		foreach ( wp_roles()->roles as $slug => $role ) {
			$roles[] = array(
				'slug'         => (string) $slug,
				'name'         => translate_user_role( (string) ( $role['name'] ?? $slug ) ),
				'capabilities' => is_array( $role['capabilities'] ?? null ) ? $role['capabilities'] : array(),
			);
		}

		return $roles;
	}

	/**
	 * Builds an answer of save().
	 *
	 * @param string  $status   The status word.
	 * @param Issue[] $issues   The issues of a refused form.
	 * @param bool    $changed  Whether the policy was written.
	 * @param int     $revision The revision of the policy after the call.
	 * @return array<string, mixed>
	 * @phpstan-return Saved
	 */
	private static function saved( string $status, array $issues, bool $changed, int $revision ): array {
		return array(
			'status'   => $status,
			'issues'   => $issues,
			'changed'  => $changed,
			'revision' => $revision,
		);
	}
}
