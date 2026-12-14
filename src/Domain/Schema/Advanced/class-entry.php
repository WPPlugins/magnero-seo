<?php
/**
 * One typed schema entry of a post or of a template.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Schema\Advanced;

use MagneroSEO\Domain\Issue;

/**
 * One typed entry: a stable identifier (a lower case letter and up to fifteen lower case letters or digits, unique inside its document), one of the
 * fourteen types of Types, an on/off switch, the way it proves that its content is on the page (Types::VISIBILITY_*) and the accepted values of its
 * fields. Immutable; created only by read() (whatever came in, judged field by field), by blank() or by the with_*() methods, which keep the same rules.
 *
 * An entry never holds JSON, markup, a callback or a name that is not in the field table. An entry that does not meet the local minimum of its type can
 * still be stored (it is a draft: it is written to no page and its diagnostics say what it misses), but a group or a list item that was started has to be
 * complete when the entry is stored (read() with $strict).
 */
final class Entry {

	/**
	 * The keys an entry has.
	 */
	private const KEYS = array( 'id', 'type', 'enabled', 'visibility', 'fields' );

	/**
	 * Creates an entry from parts that were already accepted.
	 *
	 * @param string               $id         The identifier.
	 * @param string               $type       The type.
	 * @param bool                 $enabled    Whether the entry is switched on.
	 * @param string               $visibility One of the Types::VISIBILITY_* words.
	 * @param array<string, mixed> $values     The accepted values of the fields.
	 */
	private function __construct(
		public readonly string $id,
		public readonly string $type,
		public readonly bool $enabled,
		public readonly string $visibility,
		public readonly array $values,
	) {
	}

	/**
	 * An entry of a type that has no value yet.
	 *
	 * @param string $id     The identifier.
	 * @param string $type   The type.
	 * @param bool   $tokens Whether the entry belongs to a template.
	 * @return self|null Null when the identifier or the type is not accepted.
	 */
	public static function blank( string $id, string $type, bool $tokens ): ?self {
		if ( 1 !== preg_match( Limits::ID_PATTERN, $id ) || ! Types::has( $type ) ) {
			return null;
		}

		return new self( $id, $type, true, Types::default_visibility( $type, $tokens ), array() );
	}

	/**
	 * Reads an entry from whatever came in.
	 *
	 * The entry comes back whenever its identifier and its type are right, together with the issues of everything else; a caller that writes treats any
	 * issue as a refusal, a caller that renders uses what was accepted. With $strict a group or an item that was started but is not complete is an issue
	 * too ("required"), while a field of the top level that is still missing is not: that is a draft.
	 *
	 * @param mixed                   $raw    The candidate: an array with "id", "type", "enabled", "visibility" and "fields".
	 * @param bool                    $tokens Whether placeholders are allowed (the entries of a template).
	 * @param string                  $path   The path of the entry for the issues, empty at the top.
	 * @param bool                    $strict Whether an incomplete group or item is an issue.
	 * @param array<int, string>|null $custom The variable names of the registered ACF mappings that the placeholders of a template may also use (see Tokens::allowed()). A writer passes the registry of the site, so that a name that is not registered is refused; the default is none. Null is only for reading a stored template: every well formed variable name is kept (see Tokens), and no writer may pass it.
	 * @return array{entry: self|null, issues: list<Issue>}
	 */
	public static function read( mixed $raw, bool $tokens, string $path = '', bool $strict = false, ?array $custom = array() ): array {
		$issues = array();

		if ( ! is_array( $raw ) || array_is_list( $raw ) ) {
			$issues[] = Values::issue( $path, Values::INVALID_TYPE );

			return array(
				'entry'  => null,
				'issues' => $issues,
			);
		}

		foreach ( array_keys( $raw ) as $key ) {
			if ( ! is_string( $key ) || ! in_array( $key, self::KEYS, true ) ) {
				$issues[] = Values::issue( self::join( $path, '?' ), FieldSet::UNKNOWN_FIELD );
			}
		}

		$id   = $raw['id'] ?? null;
		$type = $raw['type'] ?? null;

		if ( ! is_string( $id ) || 1 !== preg_match( Limits::ID_PATTERN, $id ) ) {
			$issues[] = Values::issue( self::join( $path, 'id' ), Values::INVALID_VALUE );
		}

		if ( ! Types::has( $type ) ) {
			$issues[] = Values::issue( self::join( $path, 'type' ), Values::INVALID_CHOICE );
		}

		if ( ! is_string( $id ) || ! is_string( $type ) || 1 !== preg_match( Limits::ID_PATTERN, $id ) || ! Types::has( $type ) ) {
			return array(
				'entry'  => null,
				'issues' => $issues,
			);
		}

		$enabled = $raw['enabled'] ?? true;

		if ( ! is_bool( $enabled ) ) {
			$issues[] = Values::issue( self::join( $path, 'enabled' ), Values::INVALID_TYPE );
			$enabled  = true;
		}

		$visibility = self::visibility( $raw['visibility'] ?? null, $type, $tokens, self::join( $path, 'visibility' ), $issues );
		$values     = FieldSet::read( Types::fields( $type ), $raw['fields'] ?? null, self::join( $path, 'fields' ), $tokens, $issues, $custom );

		// An offer is shown to visitors only by the shortcode of the entry (see Types::proof()): an entry of a post that has one and names no way to prove
		// it takes the shortcode, one that names another way is refused, and the entries of a template, which have no shortcode, cannot hold one at all.
		foreach ( Types::proof( $type ) as $name ) {
			if ( ! isset( $values[ $name ] ) ) {
				continue;
			}

			if ( $tokens ) {
				$issues[] = Values::issue( self::join( self::join( $path, 'fields' ), $name ), Values::INVALID_VALUE );
			} elseif ( Types::VISIBILITY_SHORTCODE !== $visibility ) {
				if ( null === ( $raw['visibility'] ?? null ) || '' === $raw['visibility'] ) {
					$visibility = Types::VISIBILITY_SHORTCODE;
				} else {
					$issues[] = Values::issue( self::join( $path, 'visibility' ), Values::INVALID_CHOICE );
				}
			}
		}

		if ( $strict ) {
			foreach ( Types::missing( $type, $values ) as $missing ) {
				if ( str_contains( $missing, '.' ) ) {
					$issues[] = Values::issue( self::join( self::join( $path, 'fields' ), $missing ), FieldSet::REQUIRED );
				}
			}
		}

		return array(
			'entry'  => new self( $id, $type, $enabled, $visibility, $values ),
			'issues' => $issues,
		);
	}

	/**
	 * The entry with other values (which are not judged again: they came from a reader or from the filling of the placeholders).
	 *
	 * @param array<string, mixed> $values The accepted values.
	 */
	public function with_values( array $values ): self {
		return new self( $this->id, $this->type, $this->enabled, $this->visibility, $values );
	}

	/**
	 * The entry with another switch.
	 *
	 * @param bool $enabled Whether the entry is on.
	 */
	public function with_enabled( bool $enabled ): self {
		return new self( $this->id, $this->type, $enabled, $this->visibility, $this->values );
	}

	/**
	 * The entry as plain data, in the order the keys are stored.
	 *
	 * @return array{id: string, type: string, enabled: bool, visibility: string, fields: array<string, mixed>}
	 */
	public function to_array(): array {
		return array(
			'id'         => $this->id,
			'type'       => $this->type,
			'enabled'    => $this->enabled,
			'visibility' => $this->visibility,
			'fields'     => $this->values,
		);
	}

	/**
	 * What the entry misses of the local minimum of its type (empty when it is complete).
	 *
	 * @return list<string>
	 */
	public function missing(): array {
		return Types::missing( $this->type, $this->values );
	}

	/**
	 * The key of the identity of the node of this entry on a page: "adv-", the origin and the identifier of the entry (see Identity).
	 *
	 * @param string $origin "p" for the post, or "t" and the identifier of the template.
	 */
	public function key( string $origin ): string {
		return 'adv-' . $origin . '-' . $this->id;
	}

	/**
	 * The way the entry proves its content: its own word when it is allowed, else the default of its type.
	 *
	 * @param mixed             $raw        The candidate.
	 * @param string            $type       The type.
	 * @param bool              $tokens     Whether the entry belongs to a template.
	 * @param string            $path       The path for an issue.
	 * @param array<int, Issue> $issues     The issues so far; this call appends to it.
	 */
	private static function visibility( mixed $raw, string $type, bool $tokens, string $path, array &$issues ): string {
		$default = Types::default_visibility( $type, $tokens );

		if ( null === $raw || '' === $raw ) {
			return $default;
		}

		if ( ! is_string( $raw ) || ! in_array( $raw, Types::visibility_choices( $type, $tokens ), true ) ) {
			$issues[] = Values::issue( $path, Values::INVALID_CHOICE );

			return $default;
		}

		return $raw;
	}

	/**
	 * Joins a path and a name.
	 *
	 * @param string $path The path of the parent.
	 * @param string $name The name of the child.
	 */
	private static function join( string $path, string $name ): string {
		return '' === $path ? $name : $path . '.' . $name;
	}
}
