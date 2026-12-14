<?php
/**
 * Reads the fields of an entry against the field table, and fills the placeholders of a template.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Schema\Advanced;

use MagneroSEO\Domain\Issue;

/**
 * The one reader of the values of an entry. It takes whatever was posted, sent by a tool or stored (any type) and a list of field specs (see Types) and
 * gives back the values that are exactly right, in the order of the specs, together with an issue (path, fixed code, fixed sentence) for everything
 * else. Nothing is repaired, converted to another form or cut to fit.
 *
 * The same reader serves two kinds of caller. A write is strict: it refuses the whole input when there is any issue. A render is lenient: it uses the
 * values that were accepted and turns the issues into fixed diagnostics, so one bad optional field cannot erase an entry that is otherwise fine.
 *
 * What it does, field by field: a field that is null or an empty text is absent; a field that the spec does not list is an issue ("unknown_field");
 * a flag is stored only when it is true (false is the same as absent); a list is a real list of at most "max_items" items and an item that is not valid
 * is an issue and is left out (a list over its capacity is refused whole, never cut); an object holds only its listed members; an organization object
 * that names the site identity may name nothing else ("conflicting_fields"). With $tokens on (the entries of a template) a text may hold the
 * placeholders of Tokens and an address or a date may be one placeholder as a whole.
 */
final class FieldSet {

	public const UNKNOWN_FIELD = 'unknown_field';
	public const TOO_MANY      = 'too_many';
	public const DUPLICATE     = 'duplicate';
	public const CONFLICTING   = 'conflicting_fields';
	public const REQUIRED      = 'required';
	public const UNKNOWN_TOKEN = 'unknown_token';

	/**
	 * The fixed sentence of the codes this class adds to those of Values.
	 */
	private const MESSAGES = array(
		self::UNKNOWN_FIELD => 'This field is not accepted.',
		self::TOO_MANY      => 'There are more items than the field takes.',
		self::DUPLICATE     => 'An item is repeated.',
		self::CONFLICTING   => 'These fields cannot be given together.',
		self::REQUIRED      => 'This field is required.',
		self::UNKNOWN_TOKEN => 'The text uses a placeholder that is not allowed here.',
	);

	/**
	 * Reads the values of one level.
	 *
	 * @param list<array<string, mixed>> $specs  The field specs of the level.
	 * @param mixed                      $raw    The candidate: an associative array, or null for none.
	 * @param string                     $path   The dotted path of the level, empty at the top.
	 * @param bool                       $tokens Whether placeholders are allowed (the entries of a template).
	 * @param array<int, Issue>          $issues The issues found so far; this call appends to it.
	 * @param array<int, string>|null    $custom The variable names of the registered ACF mappings a template text may also use (see Tokens::allowed()): an empty list for none, which is what every caller that does not know of them gets, or null for a stored template that is only read (any well formed variable name is kept, never judged against a registry, so that a mapping that was taken away does not erase the text of a template).
	 * @return array<string, mixed> The accepted values by field name, in the order of the specs.
	 */
	public static function read( array $specs, mixed $raw, string $path, bool $tokens, array &$issues, ?array $custom = array() ): array {
		if ( null === $raw ) {
			return array();
		}

		if ( ! is_array( $raw ) || ( array() !== $raw && array_is_list( $raw ) ) ) {
			$issues[] = self::issue( $path, Values::INVALID_TYPE );

			return array();
		}

		$known = array();

		foreach ( $specs as $spec ) {
			$known[ (string) $spec['name'] ] = true;
		}

		foreach ( array_keys( $raw ) as $key ) {
			if ( ! is_string( $key ) || ! isset( $known[ $key ] ) ) {
				$issues[] = self::issue( self::join( $path, self::safe( $key ) ), self::UNKNOWN_FIELD );
			}
		}

		$values = array();

		foreach ( $specs as $spec ) {
			$name = (string) $spec['name'];

			if ( ! array_key_exists( $name, $raw ) ) {
				continue;
			}

			$value = self::field( $spec, $raw[ $name ], self::join( $path, $name ), $tokens, $issues, $custom );

			if ( null !== $value ) {
				$values[ $name ] = $value;
			}
		}

		return $values;
	}

	/**
	 * Fills the placeholders of the values of one level from the facts of a page, and checks every filled value again with its own rule.
	 *
	 * A value whose placeholder has no value on the page, or that is not valid once filled, is left out and its path is added to $unresolved; nothing is
	 * invented in its place.
	 *
	 * @param list<array<string, mixed>> $specs      The field specs of the level.
	 * @param array<string, mixed>       $values     The stored values of the level.
	 * @param PageFacts                  $facts      The facts of the page.
	 * @param string                     $path       The dotted path of the level.
	 * @param array<int, string>         $unresolved The paths of what was left out so far; this call appends to it.
	 * @return array<string, mixed>
	 */
	public static function fill( array $specs, array $values, PageFacts $facts, string $path, array &$unresolved ): array {
		$out = array();

		foreach ( $specs as $spec ) {
			$name = (string) $spec['name'];

			if ( ! array_key_exists( $name, $values ) ) {
				continue;
			}

			$where = self::join( $path, $name );
			$kind  = (string) $spec['kind'];
			$value = $values[ $name ];

			if ( 'list' === $kind && is_array( $value ) ) {
				$items = self::fill_items( $spec, $value, $facts, $where, $unresolved );

				if ( array() !== $items ) {
					$out[ $name ] = $items;
				}

				continue;
			}

			if ( 'object' === $kind && is_array( $value ) ) {
				$sub = self::fill( $spec['fields'], $value, $facts, $where, $unresolved );

				if ( array() !== $sub ) {
					$out[ $name ] = $sub;
				}

				continue;
			}

			$filled = self::fill_scalar( $spec, $kind, $value, $facts, $where, $unresolved );

			if ( null !== $filled ) {
				$out[ $name ] = $filled;
			}
		}

		return $out;
	}

	/**
	 * Reads one field.
	 *
	 * @param array<string, mixed>    $spec   The spec.
	 * @param mixed                   $raw    The candidate.
	 * @param string                  $path   The dotted path.
	 * @param bool                    $tokens Whether placeholders are allowed.
	 * @param array<int, Issue>       $issues The issues so far.
	 * @param array<int, string>|null $custom The variable names a template text may also use (see read()).
	 */
	private static function field( array $spec, mixed $raw, string $path, bool $tokens, array &$issues, ?array $custom ): mixed {
		$kind = (string) $spec['kind'];

		if ( 'list' === $kind ) {
			return self::items( $spec, $raw, $path, $tokens, $issues, $custom );
		}

		if ( 'object' === $kind ) {
			return self::group( $spec, $raw, $path, $tokens, $issues, $custom );
		}

		if ( 'bool' === $kind ) {
			if ( null === $raw ) {
				return null;
			}

			if ( ! is_bool( $raw ) ) {
				$issues[] = self::issue( $path, Values::INVALID_TYPE );

				return null;
			}

			return $raw ? true : null;
		}

		return Values::is_absent( $raw ) ? null : self::scalar( $spec, $kind, $raw, $path, $tokens, $issues, $custom );
	}

	/**
	 * Reads one scalar value.
	 *
	 * @param array<string, mixed>    $spec   The spec (or the spec of an item), for the rules of the kind.
	 * @param string                  $kind   The kind.
	 * @param mixed                   $raw    The candidate, not absent.
	 * @param string                  $path   The dotted path.
	 * @param bool                    $tokens Whether placeholders are allowed.
	 * @param array<int, Issue>       $issues The issues so far.
	 * @param array<int, string>|null $custom The variable names a template text may also use (see read()).
	 */
	private static function scalar( array $spec, string $kind, mixed $raw, string $path, bool $tokens, array &$issues, ?array $custom ): mixed {
		if ( $tokens && is_string( $raw ) && Tokens::takes( $kind ) && Tokens::looks_like( $raw ) ) {
			if ( 'text' === $kind || 'longtext' === $kind ) {
				if ( array() !== Tokens::unknown( $raw, $kind, $custom ) ) {
					$issues[] = self::issue( $path, self::UNKNOWN_TOKEN );

					return null;
				}
			} else {
				$name = Tokens::whole( $raw );

				if ( null !== $name && Tokens::allowed( $kind, $name, $custom ) ) {
					return $raw;
				}

				$issues[] = self::issue( $path, self::UNKNOWN_TOKEN );

				return null;
			}
		}

		$checked = Values::check( $kind, $raw, $spec );

		if ( '' !== $checked[1] ) {
			$issues[] = self::issue( $path, $checked[1] );

			return null;
		}

		return $checked[0];
	}

	/**
	 * Reads a list field.
	 *
	 * @param array<string, mixed>    $spec   The spec of the list.
	 * @param mixed                   $raw    The candidate.
	 * @param string                  $path   The dotted path.
	 * @param bool                    $tokens Whether placeholders are allowed.
	 * @param array<int, Issue>       $issues The issues so far.
	 * @param array<int, string>|null $custom The variable names a template text may also use (see read()).
	 * @return list<mixed>|null
	 */
	private static function items( array $spec, mixed $raw, string $path, bool $tokens, array &$issues, ?array $custom ): ?array {
		if ( null === $raw || array() === $raw ) {
			return null;
		}

		if ( ! is_array( $raw ) || ! array_is_list( $raw ) ) {
			$issues[] = self::issue( $path, Values::INVALID_TYPE );

			return null;
		}

		if ( count( $raw ) > (int) ( $spec['max_items'] ?? 100 ) ) {
			$issues[] = self::issue( $path, self::TOO_MANY );

			return null;
		}

		$item   = $spec['item'];
		$unique = true === ( $spec['unique'] ?? false );
		$seen   = array();
		$out    = array();

		foreach ( $raw as $index => $entry ) {
			$where = $path . '.' . $index;

			if ( 'object' === $item['kind'] ) {
				if ( ! is_array( $entry ) || array() === $entry ) {
					$issues[] = self::issue( $where, Values::INVALID_TYPE );

					continue;
				}

				$value = self::read( $item['fields'], $entry, $where, $tokens, $issues, $custom );

				if ( array() === $value ) {
					$issues[] = self::issue( $where, Values::INVALID_VALUE );

					continue;
				}
			} else {
				if ( Values::is_absent( $entry ) ) {
					$issues[] = self::issue( $where, Values::INVALID_VALUE );

					continue;
				}

				$value = self::scalar( $item, (string) $item['kind'], $entry, $where, $tokens, $issues, $custom );

				if ( null === $value ) {
					continue;
				}
			}

			if ( $unique ) {
				$mark = Canonical::of( $value );

				if ( isset( $seen[ $mark ] ) ) {
					$issues[] = self::issue( $where, self::DUPLICATE );

					continue;
				}

				$seen[ $mark ] = true;
			}

			$out[] = $value;
		}

		return array() === $out ? null : $out;
	}

	/**
	 * Reads an object field.
	 *
	 * @param array<string, mixed>    $spec   The spec of the object.
	 * @param mixed                   $raw    The candidate.
	 * @param string                  $path   The dotted path.
	 * @param bool                    $tokens Whether placeholders are allowed.
	 * @param array<int, Issue>       $issues The issues so far.
	 * @param array<int, string>|null $custom The variable names a template text may also use (see read()).
	 * @return array<string, mixed>|null
	 */
	private static function group( array $spec, mixed $raw, string $path, bool $tokens, array &$issues, ?array $custom ): ?array {
		if ( null === $raw || array() === $raw ) {
			return null;
		}

		$value = self::read( $spec['fields'], $raw, $path, $tokens, $issues, $custom );

		if ( true === ( $spec['organization'] ?? false ) && true === ( $value['siteIdentity'] ?? false ) && count( $value ) > 1 ) {
			$issues[] = self::issue( $path, self::CONFLICTING );
		}

		return array() === $value ? null : $value;
	}

	/**
	 * Fills the placeholders of the items of a list.
	 *
	 * @param array<string, mixed>    $spec       The spec of the list.
	 * @param array<array-key, mixed> $items   The stored items.
	 * @param PageFacts               $facts      The facts of the page.
	 * @param string                  $path       The dotted path.
	 * @param array<int, string>      $unresolved The paths of what was left out so far.
	 * @return list<mixed>
	 */
	private static function fill_items( array $spec, array $items, PageFacts $facts, string $path, array &$unresolved ): array {
		$item = $spec['item'];
		$out  = array();

		foreach ( $items as $index => $entry ) {
			$where = $path . '.' . $index;

			if ( 'object' === $item['kind'] ) {
				$sub = is_array( $entry ) ? self::fill( $item['fields'], $entry, $facts, $where, $unresolved ) : array();

				if ( array() !== $sub ) {
					$out[] = $sub;
				}

				continue;
			}

			$value = self::fill_scalar( $item, (string) $item['kind'], $entry, $facts, $where, $unresolved );

			if ( null !== $value ) {
				$out[] = $value;
			}
		}

		return $out;
	}

	/**
	 * Fills the placeholders of one scalar value and checks the result with the rule of its kind.
	 *
	 * @param array<string, mixed> $spec       The spec (or the spec of an item).
	 * @param string               $kind       The kind.
	 * @param mixed                $value      The stored value.
	 * @param PageFacts            $facts      The facts of the page.
	 * @param string               $path       The dotted path.
	 * @param array<int, string>   $unresolved The paths of what was left out so far.
	 */
	private static function fill_scalar( array $spec, string $kind, mixed $value, PageFacts $facts, string $path, array &$unresolved ): mixed {
		if ( ! is_string( $value ) || ! Tokens::takes( $kind ) || ! Tokens::looks_like( $value ) ) {
			return $value;
		}

		if ( 'text' === $kind || 'longtext' === $kind ) {
			$text = Tokens::resolve( $value, $facts );
		} else {
			$name = Tokens::whole( $value );
			$text = null === $name ? null : Tokens::value( $name, $facts, $kind );
		}

		if ( null === $text || '' === $text ) {
			$unresolved[] = $path;

			return null;
		}

		$checked = Values::check( $kind, $text, $spec );

		if ( '' !== $checked[1] ) {
			$unresolved[] = $path;

			return null;
		}

		return $checked[0];
	}

	/**
	 * One issue with the fixed sentence of its code.
	 *
	 * @param string $path The dotted path.
	 * @param string $code The fixed code.
	 */
	private static function issue( string $path, string $code ): Issue {
		return new Issue( $path, $code, self::MESSAGES[ $code ] ?? Values::message( $code ) );
	}

	/**
	 * Joins a path and a name.
	 *
	 * @param string $path The path of the parent, empty at the top.
	 * @param string $name The name of the child.
	 */
	private static function join( string $path, string $name ): string {
		return '' === $path ? $name : $path . '.' . $name;
	}

	/**
	 * A key as it may be named in an issue: at most 40 plain characters, else a question mark.
	 *
	 * @param int|string $key The key as it arrived.
	 */
	private static function safe( int|string $key ): string {
		return is_string( $key ) && 1 === preg_match( '/\A[A-Za-z0-9_]{1,40}\z/', $key ) ? $key : '?';
	}
}
