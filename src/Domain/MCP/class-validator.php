<?php
/**
 * Strict validation of a tool call against the schema the tool publishes.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\MCP;

use MagneroSEO\Domain\Issue;

/**
 * Enforces the subset of JSON Schema that Schema builds, and nothing is converted on the way: a whole number is an integer (not 5.0, not "5"), a flag is a
 * real boolean (not 0, 1, "true"), a text is a string, an object has only the fields it lists, a list is a list. WordPress validates the same schema
 * more loosely before an ability runs (it reads "5" as a whole number and "true" as a flag), so the server checks again, itself, on the value as it arrived.
 *
 * The issues carry a path, a fixed code and a fixed sentence, never the value that was refused; a key the caller invented is shortened and reduced to
 * plain characters before it is named. At most MAX_ISSUES are collected and the nesting is bounded, so a hostile input cannot make the answer large.
 */
final class Validator {

	/**
	 * The most issues one check reports.
	 */
	public const MAX_ISSUES = 12;

	/**
	 * The deepest nesting of an input that is looked at.
	 */
	private const MAX_DEPTH = 6;

	/**
	 * The fixed sentence of each code.
	 */
	private const MESSAGES = array(
		'invalid_type'   => 'The value has the wrong type.',
		'unknown_key'    => 'This field is not accepted.',
		'required'       => 'This field is required.',
		'too_long'       => 'The text is too long.',
		'too_short'      => 'The text is too short.',
		'out_of_range'   => 'The number is outside the accepted range.',
		'invalid_choice' => 'The value is not one of the accepted choices.',
		'invalid_format' => 'The text does not have the accepted format.',
		'too_many'       => 'There are more entries than the field takes.',
		'too_few'        => 'There are fewer entries than the field needs.',
		'duplicate'      => 'An entry is repeated.',
		'too_deep'       => 'The input is nested too deeply.',
	);

	/**
	 * Checks a call.
	 *
	 * @param array<string, mixed> $schema The input schema of the tool.
	 * @param mixed                $value  The arguments as they arrived; null counts as no arguments.
	 * @param array<string, true>  $places Where the JSON of the call wrote an OBJECT that has the keys of a list (0, 1, 2 … or none) and that PHP therefore holds as a list: a place is the keys on the way
	 *                                     down, each as text, joined with the unit separator (the empty text is the arguments themselves). A value on such a place is never a list, whatever PHP holds. Empty for a
	 *                                     caller that knows nothing of the JSON it came from (a PHP caller): the typed meaning of the PHP value stands.
	 * @return list<Issue> No issue means the input is exactly what the schema allows.
	 */
	public static function check( array $schema, mixed $value, array $places = array() ): array {
		$issues = array();

		self::node( $schema, null === $value ? array() : $value, '', 0, $issues, array(), $places );

		return $issues;
	}

	/**
	 * The words of a list of issues for an error message: paths and codes only, in order, without a value.
	 *
	 * @param Issue[] $issues The issues.
	 */
	public static function summary( array $issues ): string {
		$parts = array();

		foreach ( $issues as $issue ) {
			$parts[] = ( '' === $issue->path ? 'input' : $issue->path ) . ' (' . $issue->code . ')';
		}

		return implode( ', ', $parts );
	}

	/**
	 * Checks one value against one schema node.
	 *
	 * @param array<string, mixed> $schema The node.
	 * @param mixed                $value  The value.
	 * @param string               $path   Where the value is.
	 * @param int                  $depth  How deep the node is.
	 * @param Issue[]              $issues The issues so far; this call appends to it.
	 * @param array<int, string>   $trail  The keys on the way down to the value, as the caller wrote them.
	 * @param array<string, true>  $places The places of the objects that look like lists (see check()).
	 */
	private static function node( array $schema, mixed $value, string $path, int $depth, array &$issues, array $trail, array $places ): void {
		if ( count( $issues ) >= self::MAX_ISSUES ) {
			return;
		}

		if ( $depth > self::MAX_DEPTH ) {
			self::add( $issues, $path, 'too_deep' );

			return;
		}

		$types = isset( $schema['type'] ) ? (array) $schema['type'] : array();

		// The JSON of the call wrote an object here: it is not a list, however much its keys look like the positions of one.
		if ( array() !== $places && is_array( $value ) && isset( $places[ implode( "\x1f", $trail ) ] ) && in_array( 'array', $types, true ) && ! in_array( 'object', $types, true ) ) {
			self::add( $issues, $path, 'invalid_type' );

			return;
		}

		if ( array() !== $types && ! self::has_type( $types, $value ) ) {
			self::add( $issues, $path, 'invalid_type' );

			return;
		}

		if ( isset( $schema['enum'] ) && is_array( $schema['enum'] ) && ! in_array( $value, $schema['enum'], true ) ) {
			self::add( $issues, $path, 'invalid_choice' );

			return;
		}

		if ( is_string( $value ) ) {
			self::text( $schema, $value, $path, $issues );
		} elseif ( is_int( $value ) ) {
			self::whole( $schema, $value, $path, $issues );
		} elseif ( is_array( $value ) && array_is_list( $value ) && in_array( 'array', $types, true ) ) {
			self::entries( $schema, $value, $path, $depth, $issues, $trail, $places );
		} elseif ( is_array( $value ) && in_array( 'object', $types, true ) ) {
			self::fields( $schema, $value, $path, $depth, $issues, $trail, $places );
		}
	}

	/**
	 * Whether the value is of one of the types.
	 *
	 * @param array<array-key, mixed> $types The accepted JSON types.
	 * @param mixed                   $value The value.
	 */
	private static function has_type( array $types, mixed $value ): bool {
		foreach ( $types as $type ) {
			$fits = match ( $type ) {
				'null' => null === $value,
				'boolean' => is_bool( $value ),
				'integer' => is_int( $value ),
				'string' => is_string( $value ),
				'array' => is_array( $value ) && array_is_list( $value ),
				'object' => is_array( $value ) && ( array() === $value || ! array_is_list( $value ) ),
				default => false,
			};

			if ( $fits ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The length and the format of a text.
	 *
	 * @param array<string, mixed> $schema The node.
	 * @param string               $value  The text.
	 * @param string               $path   Where it is.
	 * @param Issue[]              $issues The issues so far; this call appends to it.
	 */
	private static function text( array $schema, string $value, string $path, array &$issues ): void {
		if ( ! mb_check_encoding( $value, 'UTF-8' ) ) {
			self::add( $issues, $path, 'invalid_format' );

			return;
		}

		$length = mb_strlen( $value, 'UTF-8' );

		if ( isset( $schema['maxLength'] ) && is_int( $schema['maxLength'] ) && $length > $schema['maxLength'] ) {
			self::add( $issues, $path, 'too_long' );
		}

		if ( isset( $schema['minLength'] ) && is_int( $schema['minLength'] ) && $length < $schema['minLength'] ) {
			self::add( $issues, $path, 'too_short' );
		}

		if ( isset( $schema['pattern'] ) && is_string( $schema['pattern'] ) && 1 !== preg_match( '/' . $schema['pattern'] . '/Du', $value ) ) {
			self::add( $issues, $path, 'invalid_format' );
		}
	}

	/**
	 * The range of a whole number.
	 *
	 * @param array<string, mixed> $schema The node.
	 * @param int                  $value  The number.
	 * @param string               $path   Where it is.
	 * @param Issue[]              $issues The issues so far; this call appends to it.
	 */
	private static function whole( array $schema, int $value, string $path, array &$issues ): void {
		$below = isset( $schema['minimum'] ) && is_int( $schema['minimum'] ) && $value < $schema['minimum'];
		$above = isset( $schema['maximum'] ) && is_int( $schema['maximum'] ) && $value > $schema['maximum'];

		if ( $below || $above ) {
			self::add( $issues, $path, 'out_of_range' );
		}
	}

	/**
	 * The size, the uniqueness and the entries of a list.
	 *
	 * @param array<string, mixed> $schema The node.
	 * @param array<int, mixed>    $value  The list.
	 * @param string               $path   Where it is.
	 * @param int                  $depth  How deep the node is.
	 * @param Issue[]              $issues The issues so far; this call appends to it.
	 * @param array<int, string>   $trail  The keys on the way down to the list.
	 * @param array<string, true>  $places The places of the objects that look like lists (see check()).
	 */
	private static function entries( array $schema, array $value, string $path, int $depth, array &$issues, array $trail, array $places ): void {
		if ( isset( $schema['maxItems'] ) && is_int( $schema['maxItems'] ) && count( $value ) > $schema['maxItems'] ) {
			self::add( $issues, $path, 'too_many' );

			return;
		}

		if ( isset( $schema['minItems'] ) && is_int( $schema['minItems'] ) && count( $value ) < $schema['minItems'] ) {
			self::add( $issues, $path, 'too_few' );
		}

		if ( true === ( $schema['uniqueItems'] ?? false ) && count( array_unique( array_map( 'serialize', $value ) ) ) !== count( $value ) ) {
			self::add( $issues, $path, 'duplicate' );
		}

		$items = isset( $schema['items'] ) && is_array( $schema['items'] ) ? $schema['items'] : null;

		if ( null === $items ) {
			return;
		}

		foreach ( $value as $index => $entry ) {
			self::node( $items, $entry, self::join( $path, (string) $index ), $depth + 1, $issues, array( ...$trail, (string) $index ), $places );
		}
	}

	/**
	 * The fields of an object: the required ones are there, an unlisted one is refused (or judged by the schema of the keyed values), the rest is checked.
	 *
	 * @param array<string, mixed>    $schema The node.
	 * @param array<array-key, mixed> $value  The object.
	 * @param string                  $path   Where it is.
	 * @param int                     $depth  How deep the node is.
	 * @param Issue[]                 $issues The issues so far; this call appends to it.
	 * @param array<int, string>      $trail  The keys on the way down to the object.
	 * @param array<string, true>     $places The places of the objects that look like lists (see check()).
	 */
	private static function fields( array $schema, array $value, string $path, int $depth, array &$issues, array $trail, array $places ): void {
		$properties = isset( $schema['properties'] ) && is_array( $schema['properties'] ) ? $schema['properties'] : array();
		$required   = isset( $schema['required'] ) && is_array( $schema['required'] ) ? $schema['required'] : array();

		foreach ( $required as $name ) {
			if ( is_string( $name ) && ! array_key_exists( $name, $value ) ) {
				self::add( $issues, self::join( $path, $name ), 'required' );
			}
		}

		$open = $schema['additionalProperties'] ?? true;

		foreach ( $value as $key => $entry ) {
			$name  = (string) $key;
			$where = self::join( $path, self::safe_key( $name ) );

			if ( isset( $properties[ $name ] ) && is_array( $properties[ $name ] ) ) {
				self::node( $properties[ $name ], $entry, $where, $depth + 1, $issues, array( ...$trail, $name ), $places );
			} elseif ( is_array( $open ) ) {
				self::node( $open, $entry, $where, $depth + 1, $issues, array( ...$trail, $name ), $places );
			} elseif ( true !== $open ) {
				self::add( $issues, $where, 'unknown_key' );
			}
		}
	}

	/**
	 * Appends one issue with the fixed sentence of its code.
	 *
	 * @param Issue[] $issues The issues so far; this call appends to it.
	 * @param string  $path   Where the value is.
	 * @param string  $code   One of the codes of MESSAGES.
	 */
	private static function add( array &$issues, string $path, string $code ): void {
		if ( count( $issues ) < self::MAX_ISSUES ) {
			$issues[] = new Issue( $path, $code, self::MESSAGES[ $code ] );
		}
	}

	/**
	 * The path of a child.
	 *
	 * @param string $path The path of the parent, empty for the root.
	 * @param string $name The name or the position of the child.
	 */
	private static function join( string $path, string $name ): string {
		return '' === $path ? $name : $path . '.' . $name;
	}

	/**
	 * A key as it may be named in an issue: at most 40 plain characters.
	 *
	 * @param string $key The key as the caller wrote it.
	 */
	private static function safe_key( string $key ): string {
		return 1 === preg_match( '/^[A-Za-z0-9_.\-]{1,40}$/D', $key ) ? $key : '?';
	}
}
