<?php
/**
 * The registered member or group type of a BuddyPress directory.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Compatibility\BuddyPress;

use DomainException;

/**
 * The one reader of the registered type a members or groups directory is about, so that the route capture, the address builder and the title read it the same way. A type directory is a browsing ROUTE (a structural
 * view classification, never a public one) only when BuddyPress's current type is the name of a REGISTERED type that has a directory; this class proves exactly that, strictly, and says it as a bounded snapshot.
 * Registration and route shape authorize nothing else: whether an anonymous visitor may see the page is VisibilityReader's proof alone, and no label, address or other output may be made before it (the label()
 * caller must have proven the route public first). The snapshot is: the internal registered name, the directory
 * slug, the type base and a digest of them. Nothing else of the type is kept (no label, no object), the snapshot is never output, and no member, group or collection is read or built.
 *
 * What it reads (a closed list; a missing function is "helper", never an empty type): bp_get_current_member_type() with bp_get_member_type_object() and bp_get_members_member_type_base() for the members directory,
 * bp_get_current_group_directory_type() with bp_groups_get_group_type_object() and bp_get_groups_group_type_base() for the groups directory. The helper names come from the coordinator's contract
 * (upstream master as read on 25 October 2026; no installed or released BuddyPress was checked and nothing was run); the base helpers' names are the template helpers the contract names, and a different
 * release that lacks them makes a typed directory "helper" (generic), never a guessed form.
 *
 * Strict proof, every step a DomainException with a code Frame knows ("helper", "shape", "limit", "route", "component", "changed", "text"):
 *  - the current type is a text; the empty text is "no type" (an ordinary directory, null); anything else is a registered name of at most NAME_BYTES lowercase letters, digits, "_" or "-";
 *  - the registered type object must exist (an unregistered current type is "route"), carry the very same name, a real boolean "true" has_directory (a disabled type is "route", a non boolean "shape") and a text
 *    directory slug that is a safe segment; the type base must be a text that is a safe segment once its surrounding slashes are trimmed;
 *  - a safe segment is plain ASCII letters, digits and "_", ".", "~", "-", "%" (at most Frame::PART_BYTES bytes), is not "." or "..", and every percent escape is exactly "%" and two hex digits whose single
 *    decoded form is valid UTF-8 and holds no "%" (nested escapes), control, "/", "\", "?" or "#" and is not a dot segment (see escapes_safe()): encoded separators, encoded dots (%2e%2e, .%2E), %00 and
 *    malformed escapes are refused. Decoding is done once; nothing is decoded again, repaired or re-encoded. A slug outside this alphabet (a raw Unicode one, a slash) is refused, never normalized.
 *
 * The digest is SHA-256 over a versioned, NUL separated form of the component, name, slug and base: an internal identity for equality tests (the Frame's cache token), not anonymization, and it must never be
 * shown, logged or sent out. Nothing is memoized: every call reads again, because the registration is mutable until the request ends.
 */
final class DirectoryType {

	/**
	 * Longest registered type name, in bytes.
	 */
	public const NAME_BYTES = 32;

	/**
	 * The version word of the digest.
	 */
	private const VERSION = 'bp-type-v1';

	/**
	 * The registered type of a directory right now, or null for an ordinary directory (no current type). Fresh, no memo.
	 *
	 * @param string $component The directory component: members or groups.
	 *
	 * @return array{name: string, slug: string, base: string, digest: string}|null
	 */
	public static function read( string $component ): ?array {
		$loaded = self::load( $component );

		return null === $loaded ? null : $loaded['type'];
	}

	/**
	 * The registered type of a directory when the captured route has exactly the form of a type directory, null for an ordinary directory. Members: the rewrite route sets the current type and leaves the action
	 * empty and has no variable. Groups: the action is the type base and there is exactly one variable, the directory slug. Any other route of a typed directory is "route" (not guessed, not loosened).
	 *
	 * @param string            $component The directory component.
	 * @param string            $action    The current action.
	 * @param array<int, mixed> $variables The action variables.
	 *
	 * @return array{name: string, slug: string, base: string, digest: string}|null
	 * @throws DomainException With the code "route" when a typed directory has any other route than its exact form, and with the code of read() when the type cannot be read.
	 */
	public static function capture( string $component, string $action, array $variables ): ?array {
		$type = self::read( $component );

		if ( null === $type ) {
			return null;
		}

		$exact = 'members' === $component ? ( '' === $action && array() === $variables ) : ( $action === $type['base'] && array( $type['slug'] ) === $variables );

		if ( ! $exact ) {
			throw new DomainException( 'route' );
		}

		return $type;
	}

	/**
	 * The public label of the type, read fresh and only for the type whose digest is given (a different or vanished registration is "changed"). The caller must have proven the route public first: this reads
	 * registered text. The label is the plural name, else the singular one; a type without a text label is "text". The raw text is returned for the caller to make plain and bound.
	 *
	 * @param string $component The directory component.
	 * @param string $digest    The digest of the captured type.
	 * @throws DomainException With the code "changed" when there is no type or another one is registered now, with "text" when the type has no text label, and with the code of the read of the type otherwise.
	 */
	public static function label( string $component, string $digest ): string {
		$loaded = self::load( $component );

		if ( null === $loaded || $loaded['type']['digest'] !== $digest ) {
			throw new DomainException( 'changed' );
		}

		$labels = $loaded['object']->labels ?? null;

		if ( is_array( $labels ) ) {
			foreach ( array( 'name', 'singular_name' ) as $key ) {
				if ( isset( $labels[ $key ] ) && is_string( $labels[ $key ] ) && '' !== trim( $labels[ $key ] ) ) {
					return $labels[ $key ];
				}
			}
		}

		throw new DomainException( 'text' );
	}

	/**
	 * Whether a text is a safe route segment: see the class comment. An empty text is never one.
	 *
	 * @param string $part The text.
	 */
	public static function safe_segment( string $part ): bool {
		return 1 === preg_match( '/\A[A-Za-z0-9_.~%-]{1,' . Frame::PART_BYTES . '}\z/', $part ) && self::escapes_safe( $part );
	}

	/**
	 * Whether a path segment has no ambiguous or dangerous percent escape: every "%" is followed by two hex digits, the once decoded text is valid UTF-8 without a "%" (no nested escape), an ASCII or C1 control
	 * character, a line or paragraph separator, "/", "\", "?" or "#", and is not "." or "..". Decoded once, never again: this is the whole limit (no further normalization, case folding or Unicode analysis is done,
	 * so look-alike characters and bidirectional marks are NOT judged here). A segment without a "%" only has to be neither "." nor "..".
	 *
	 * @param string $segment The segment as it appears in an address.
	 */
	public static function escapes_safe( string $segment ): bool {
		if ( '.' === $segment || '..' === $segment ) {
			return false;
		}

		if ( ! str_contains( $segment, '%' ) ) {
			return true;
		}

		if ( 1 === preg_match( '/%(?![0-9A-Fa-f]{2})/', $segment ) ) {
			return false;
		}

		$decoded = rawurldecode( $segment );

		// The decoded form must be valid UTF-8 and hold no "%" (a nested escape such as %25 or %252f is ambiguous and refused, never decoded a second time), no ASCII or C1 control character, no line or paragraph
		// separator, no "/", "\", "?" or "#" (an encoded path, query or fragment separator) and must not be a dot segment.
		return 1 === preg_match( '//u', $decoded ) && 1 !== preg_match( '/[%\x00-\x1f\x7f\/\\\\?#]|[\x{0080}-\x{009F}\x{2028}\x{2029}]/u', $decoded ) && '.' !== $decoded && '..' !== $decoded;
	}

	/**
	 * The snapshot and the registered object of the current type of a directory, or null when there is no type.
	 *
	 * @param string $component The directory component.
	 *
	 * @return array{type: array{name: string, slug: string, base: string, digest: string}, object: object}|null
	 * @throws DomainException With the code "component", "shape", "limit", "route" or "helper" (a function of BuddyPress that is missing) when the current type cannot be read exactly.
	 */
	private static function load( string $component ): ?array {
		$current = match ( $component ) {
			'members' => self::helper( 'bp_get_current_member_type' ),
			'groups' => self::helper( 'bp_get_current_group_directory_type' ),
			default => throw new DomainException( 'component' ),
		};

		if ( ! is_string( $current ) ) {
			throw new DomainException( 'shape' );
		}

		if ( '' === $current ) {
			return null;
		}

		if ( 1 !== preg_match( '/\A[a-z0-9_-]{1,' . self::NAME_BYTES . '}\z/', $current ) ) {
			throw new DomainException( strlen( $current ) > self::NAME_BYTES ? 'limit' : 'shape' );
		}

		$object = self::helper( 'members' === $component ? 'bp_get_member_type_object' : 'bp_groups_get_group_type_object', $current );

		if ( ! is_object( $object ) ) {
			throw new DomainException( 'route' );
		}

		$name    = $object->name ?? null;
		$listed  = $object->has_directory ?? null;
		$slug    = $object->directory_slug ?? null;
		$default = self::helper( 'members' === $component ? 'bp_get_members_member_type_base' : 'bp_get_groups_group_type_base' );

		if ( ! is_string( $name ) || ! is_bool( $listed ) || ! is_string( $slug ) || ! is_string( $default ) ) {
			throw new DomainException( 'shape' );
		}

		if ( $name !== $current || ! $listed ) {
			throw new DomainException( 'route' );
		}

		$base = trim( $default, '/' );

		foreach ( array( $slug, $base ) as $part ) {
			if ( strlen( $part ) > Frame::PART_BYTES ) {
				throw new DomainException( 'limit' );
			}

			if ( ! self::safe_segment( $part ) ) {
				throw new DomainException( 'shape' );
			}
		}

		return array(
			'type'   => array(
				'name'   => $name,
				'slug'   => $slug,
				'base'   => $base,
				'digest' => hash( 'sha256', implode( "\0", array( self::VERSION, $component, $name, $slug, $base ) ) ),
			),
			'object' => $object,
		);
	}

	/**
	 * The answer of a BuddyPress function that must exist.
	 *
	 * @param string $function The function name.
	 * @param mixed  ...$args  Its arguments.
	 * @throws DomainException With the code "helper" when the function does not exist.
	 */
	private static function helper( string $function, mixed ...$args ): mixed {
		if ( ! function_exists( $function ) ) {
			throw new DomainException( 'helper' );
		}

		return $function( ...$args );
	}
}
