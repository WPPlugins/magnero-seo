<?php
/**
 * The versioned role policy document: which role may do what.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Access;

use InvalidArgumentException;

/**
 * The role policy (the option "magneroseo_access_policy"): for each WordPress role, the delegable permissions the site owner granted to it.
 * A pure value, no WordPress call; decoding the stored text and writing it are the store's job.
 *
 * The stored document is canonical and strict: exactly the keys version, revision, grants and updated; a grant is a role slug (a letter, then
 * letters, digits, underscores or hyphens, at most 64 bytes) with a non-empty list of delegable permissions, without repeats, in the order of the
 * catalogue; at most 64 roles; roles in the order of their slugs. An administrator (manage_options) is never listed: that person holds every
 * permission whatever the policy says. Nothing here can give a role a WordPress capability.
 *
 * inspect() tells what a stored value is. Only a current document is honoured and only a current (or absent) one may be replaced: a newer
 * document, or one that is not a document of this format (damaged, edited by hand, an unknown permission), is read as "no grants" so that access
 * fails closed, and it is never overwritten, so nothing is lost by looking at it. The revision counts the writes: a form carries the revision
 * it was printed from, and a write against another revision is refused as stale instead of overwriting a change of another administrator.
 */
final class Policy {

	/**
	 * The format of the document.
	 */
	public const VERSION = 1;

	public const STATE_ABSENT  = 'absent';
	public const STATE_CURRENT = 'current';
	public const STATE_NEWER   = 'newer';
	public const STATE_INVALID = 'invalid';

	/**
	 * The most roles a policy holds.
	 */
	public const MAX_ROLES = 64;

	/**
	 * The shape of a role slug a policy can name.
	 */
	public const ROLE_PATTERN = '/\A[A-Za-z][A-Za-z0-9_\-]{0,63}\z/D';

	/**
	 * The keys of the stored document.
	 */
	private const KEYS = array( 'version', 'revision', 'grants', 'updated' );

	/**
	 * Creates a policy from values that are already canonical.
	 *
	 * @param int                         $revision   How many times the policy was written; 0 for the policy of nothing stored.
	 * @param array<string, list<string>> $grants     The grants by role slug.
	 * @param int                         $updated_at Unix time of the last write, 0 when there was none.
	 * @param int                         $updated_by User ID of the last write, 0 when there was none.
	 */
	private function __construct(
		private readonly int $revision,
		private readonly array $grants,
		private readonly int $updated_at,
		private readonly int $updated_by,
	) {
	}

	/**
	 * The policy of a site that never saved one: nobody but administrators holds anything.
	 */
	public static function empty(): self {
		return new self( 0, array(), 0, 0 );
	}

	/**
	 * What a stored document is, and the policy it gives: the absent one and the one of a current document are honoured as they are; a newer
	 * document and one that is no document of this format give the empty policy (nothing is granted) and are reported as such.
	 *
	 * @param mixed $document The decoded stored document; null when nothing is stored.
	 * @return array{state: string, policy: self}
	 */
	public static function inspect( mixed $document ): array {
		if ( null === $document ) {
			return array(
				'state'  => self::STATE_ABSENT,
				'policy' => self::empty(),
			);
		}

		$version = is_array( $document ) ? ( $document['version'] ?? null ) : null;

		if ( ! is_array( $document ) || ! is_int( $version ) || $version < 1 ) {
			return self::refused( self::STATE_INVALID );
		}

		if ( $version > self::VERSION ) {
			return self::refused( self::STATE_NEWER );
		}

		$keys = array_keys( $document );

		sort( $keys );

		$expected = self::KEYS;

		sort( $expected );

		$revision = $document['revision'] ?? null;
		$updated  = $document['updated'] ?? null;

		if ( $keys !== $expected || ! is_int( $revision ) || $revision < 1 || ! is_array( $updated ) || array( 'at', 'by' ) !== array_keys( $updated ) ) {
			return self::refused( self::STATE_INVALID );
		}

		$at = $updated['at'];
		$by = $updated['by'];

		if ( ! is_int( $at ) || ! is_int( $by ) || $at < 0 || $by < 0 || ! is_array( $document['grants'] ) || ! self::canonical( $document['grants'] ) ) {
			return self::refused( self::STATE_INVALID );
		}

		$grants = array();

		foreach ( $document['grants'] as $role => $permissions ) {
			$grants[ (string) $role ] = array_values( array_map( 'strval', (array) $permissions ) );
		}

		return array(
			'state'  => self::STATE_CURRENT,
			'policy' => new self( $revision, $grants, $at, $by ),
		);
	}

	/**
	 * The result of a stored value that is not honoured.
	 *
	 * @param string $state STATE_NEWER or STATE_INVALID.
	 * @return array{state: string, policy: self}
	 */
	private static function refused( string $state ): array {
		return array(
			'state'  => $state,
			'policy' => self::empty(),
		);
	}

	/**
	 * Whether the stored grants are exactly what normalize() would write: nothing else is a document of this product.
	 *
	 * @param array<array-key, mixed> $grants The decoded grants.
	 */
	private static function canonical( array $grants ): bool {
		if ( count( $grants ) > self::MAX_ROLES || ( array() !== $grants && array_is_list( $grants ) ) ) {
			return false;
		}

		$roles = array();

		foreach ( $grants as $role => $permissions ) {
			if ( ! is_string( $role ) || 1 !== preg_match( self::ROLE_PATTERN, $role ) || ! is_array( $permissions ) || array() === $permissions || ! array_is_list( $permissions ) ) {
				return false;
			}

			foreach ( $permissions as $permission ) {
				if ( ! is_string( $permission ) || ! Permission::is_delegable( $permission ) ) {
					return false;
				}
			}

			if ( self::order( $permissions ) !== $permissions ) {
				return false;
			}

			$roles[] = $role;
		}

		$sorted = $roles;

		sort( $sorted, SORT_STRING );

		return $sorted === $roles;
	}

	/**
	 * The permissions without repeats, in the order of the catalogue.
	 *
	 * @param array<array-key, mixed> $permissions The permissions, all of them names of the catalogue.
	 * @return list<string>
	 */
	private static function order( array $permissions ): array {
		return array_values( array_intersect( Permission::delegable(), $permissions ) );
	}

	/**
	 * The canonical form of grants: roles in the order of their slugs, permissions in the order of the catalogue, a role without a permission
	 * left out. A role slug that cannot be named, a permission that is not delegable and more roles than a policy holds are refused.
	 *
	 * @param array<array-key, mixed> $grants Grants by role slug.
	 * @return array<string, list<string>>
	 * @throws InvalidArgumentException When a role or a permission cannot be part of a policy.
	 */
	public static function normalize( array $grants ): array {
		$clean = array();

		foreach ( $grants as $role => $permissions ) {
			$role = (string) $role;

			if ( 1 !== preg_match( self::ROLE_PATTERN, $role ) || ! is_array( $permissions ) ) {
				throw new InvalidArgumentException( 'A policy cannot name this role.' );
			}

			foreach ( $permissions as $permission ) {
				if ( ! is_string( $permission ) || ! Permission::is_delegable( $permission ) ) {
					throw new InvalidArgumentException( 'A policy cannot grant this permission.' );
				}
			}

			$ordered = self::order( $permissions );

			if ( array() !== $ordered ) {
				$clean[ $role ] = $ordered;
			}
		}

		if ( count( $clean ) > self::MAX_ROLES ) {
			throw new InvalidArgumentException( 'A policy holds more roles than it takes.' );
		}

		ksort( $clean, SORT_STRING );

		return $clean;
	}

	/**
	 * The policy after a write: these grants, the next revision, who wrote it and when.
	 *
	 * @param array<array-key, mixed> $grants Grants by role slug (normalised here).
	 * @param int                     $at     Unix time of the write.
	 * @param int                     $by     User ID of the writer.
	 * @throws InvalidArgumentException When the grants cannot be part of a policy.
	 */
	public function with_grants( array $grants, int $at, int $by ): self {
		return new self( $this->revision + 1, self::normalize( $grants ), max( 0, $at ), max( 0, $by ) );
	}

	/**
	 * How many times the policy was written; 0 when nothing was ever stored.
	 */
	public function revision(): int {
		return $this->revision;
	}

	/**
	 * The grants by role slug.
	 *
	 * @return array<string, list<string>>
	 */
	public function grants(): array {
		return $this->grants;
	}

	/**
	 * The permissions granted to one role.
	 *
	 * @param string $role The role slug.
	 * @return list<string>
	 */
	public function of_role( string $role ): array {
		return $this->grants[ $role ] ?? array();
	}

	/**
	 * Whether the policy grants the permission to the role. A name that is not delegable is never granted.
	 *
	 * @param string $role       The role slug.
	 * @param string $permission The permission.
	 */
	public function granted( string $role, string $permission ): bool {
		return in_array( $permission, $this->of_role( $role ), true );
	}

	/**
	 * Unix time of the last write, 0 when there was none.
	 */
	public function updated_at(): int {
		return $this->updated_at;
	}

	/**
	 * User ID of the last writer, 0 when there was none.
	 */
	public function updated_by(): int {
		return $this->updated_by;
	}

	/**
	 * The document to store.
	 *
	 * @return array{version: int, revision: int, grants: array<string, list<string>>, updated: array{at: int, by: int}}
	 */
	public function to_array(): array {
		return array(
			'version'  => self::VERSION,
			'revision' => $this->revision,
			'grants'   => $this->grants,
			'updated'  => array(
				'at' => $this->updated_at,
				'by' => $this->updated_by,
			),
		);
	}
}
