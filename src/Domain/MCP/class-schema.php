<?php
/**
 * Builders of the JSON Schema fragments of the MCP tools.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\MCP;

/**
 * Small, pure builders for the one subset of JSON Schema that the tools use and the Validator enforces: objects that close their fields, texts with
 * a length, whole numbers with a range, real booleans, closed word lists and bounded lists. The same arrays are handed to the Abilities API
 * (what a client reads in tools/list) and to the Validator (what the server enforces), so the catalog and the enforcement cannot drift apart.
 *
 * An object without fields leaves "properties" out on purpose: PHP would encode an empty list as [], which is not a schema.
 */
final class Schema {

	/**
	 * The largest identifier a tool takes: the largest whole number JSON clients can hold exactly.
	 */
	public const MAX_ID = 9007199254740991;

	/**
	 * An object that takes exactly its listed fields.
	 *
	 * @param array<string, array<string, mixed>> $properties  The fields by name.
	 * @param string[]                            $required    The names of the fields that must be there.
	 * @param string                              $description What the object is.
	 * @return array<string, mixed>
	 */
	public static function object( array $properties = array(), array $required = array(), string $description = '' ): array {
		$schema = array( 'type' => 'object' );

		if ( '' !== $description ) {
			$schema['description'] = $description;
		}

		if ( array() !== $properties ) {
			$schema['properties'] = $properties;
		}

		if ( array() !== $required ) {
			$schema['required'] = $required;
		}

		$schema['additionalProperties'] = false;

		return $schema;
	}

	/**
	 * An object keyed by names the caller chooses (a post type, a taxonomy), every value of one shape.
	 *
	 * @param array<string, mixed> $values      The schema of every value.
	 * @param string               $description What the object is.
	 * @return array<string, mixed>
	 */
	public static function keyed( array $values, string $description = '' ): array {
		return array(
			'type'                 => 'object',
			'description'          => $description,
			'additionalProperties' => $values,
		);
	}

	/**
	 * A text of at most $max characters.
	 *
	 * @param int    $max         The most characters.
	 * @param string $description What the text is.
	 * @param int    $min         The fewest characters.
	 * @return array<string, mixed>
	 */
	public static function text( int $max, string $description = '', int $min = 0 ): array {
		$schema = array(
			'type'      => 'string',
			'maxLength' => $max,
		);

		if ( $min > 0 ) {
			$schema['minLength'] = $min;
		}

		return '' === $description ? $schema : array_merge( $schema, array( 'description' => $description ) );
	}

	/**
	 * A text of exactly one of the given words.
	 *
	 * @param string[] $words       The accepted words.
	 * @param string   $description What the choice is.
	 * @return array<string, mixed>
	 */
	public static function choice( array $words, string $description = '' ): array {
		$schema = array(
			'type' => 'string',
			'enum' => $words,
		);

		return '' === $description ? $schema : array_merge( $schema, array( 'description' => $description ) );
	}

	/**
	 * A whole number of exactly one of the given values.
	 *
	 * @param int[]  $values      The accepted numbers.
	 * @param string $description What the choice is.
	 * @return array<string, mixed>
	 */
	public static function numbers( array $values, string $description = '' ): array {
		$schema = array(
			'type' => 'integer',
			'enum' => $values,
		);

		return '' === $description ? $schema : array_merge( $schema, array( 'description' => $description ) );
	}

	/**
	 * A whole number from $min to $max.
	 *
	 * @param int    $min         The smallest value.
	 * @param int    $max         The largest value.
	 * @param string $description What the number is.
	 * @return array<string, mixed>
	 */
	public static function whole( int $min, int $max, string $description = '' ): array {
		$schema = array(
			'type'    => 'integer',
			'minimum' => $min,
			'maximum' => $max,
		);

		return '' === $description ? $schema : array_merge( $schema, array( 'description' => $description ) );
	}

	/**
	 * A positive identifier (a post, a term, a rule, a log row).
	 *
	 * @param string $description What it identifies.
	 * @return array<string, mixed>
	 */
	public static function id( string $description = '' ): array {
		return self::whole( 1, self::MAX_ID, $description );
	}

	/**
	 * A real boolean: not 0, 1, "true" or "false".
	 *
	 * @param string $description What the flag says.
	 * @return array<string, mixed>
	 */
	public static function flag( string $description = '' ): array {
		$schema = array( 'type' => 'boolean' );

		return '' === $description ? $schema : array_merge( $schema, array( 'description' => $description ) );
	}

	/**
	 * The explicit confirmation of a destructive call: the one value true.
	 *
	 * @param string $description What is being confirmed.
	 * @return array<string, mixed>
	 */
	public static function confirm( string $description ): array {
		return array(
			'type'        => 'boolean',
			'enum'        => array( true ),
			'description' => $description,
		);
	}

	/**
	 * A list of at most $max entries of one shape.
	 *
	 * @param array<string, mixed> $items       The schema of an entry.
	 * @param int                  $max         The most entries.
	 * @param string               $description What the list is.
	 * @param int                  $min         The fewest entries.
	 * @param bool                 $unique      Whether an entry may not repeat.
	 * @return array<string, mixed>
	 */
	public static function array_of( array $items, int $max, string $description = '', int $min = 0, bool $unique = false ): array {
		$schema = array(
			'type'     => 'array',
			'items'    => $items,
			'maxItems' => $max,
		);

		if ( $min > 0 ) {
			$schema['minItems'] = $min;
		}

		if ( $unique ) {
			$schema['uniqueItems'] = true;
		}

		return '' === $description ? $schema : array_merge( $schema, array( 'description' => $description ) );
	}

	/**
	 * The same schema that also accepts null (null means "reset" or "not set" in the fields that take it).
	 *
	 * @param array<string, mixed> $schema A schema with one "type".
	 * @return array<string, mixed>
	 */
	public static function nullable( array $schema ): array {
		$type = $schema['type'] ?? 'string';

		if ( isset( $schema['enum'] ) && is_array( $schema['enum'] ) ) {
			$schema['enum'][] = null;
		}

		$schema['type'] = array( is_string( $type ) ? $type : 'string', 'null' );

		return $schema;
	}

	/**
	 * The "dry_run" field of a write that has a pure validator: true only checks the input and shows the effect, and changes nothing.
	 *
	 * @return array<string, mixed>
	 */
	public static function dry_run(): array {
		return self::flag( 'When true nothing is changed: the call only checks the input and previews the effect. A dry run needs the read switch only.' );
	}

	/**
	 * The "expected_fingerprint" field of a write over data that has no stored revision.
	 *
	 * @return array<string, mixed>
	 */
	public static function fingerprint(): array {
		return array(
			'type'        => 'string',
			'pattern'     => '^[0-9a-f]{32}$',
			'description' => 'The fingerprint the read or the dry run returned. When it is given and the stored data changed since, the call is refused as stale. It detects a change before the write; it is not an atomic lock.',
		);
	}

	/**
	 * The "expected_revision" field of a write over data that has a stored revision (the service compares it atomically).
	 *
	 * @return array<string, mixed>
	 */
	public static function revision(): array {
		return array(
			'type'        => 'string',
			'pattern'     => '^[0-9a-f]{20}$',
			'description' => 'The revision the read returned. A write over another revision is refused as stale.',
		);
	}

	/**
	 * The "expected_revision" field of a write over a document whose revision is a whole number (the role policy, the setup progress, the
	 * connections configuration); the service compares it atomically with the stored one.
	 *
	 * @param string $description What the revision belongs to.
	 * @return array<string, mixed>
	 */
	public static function counter( string $description ): array {
		return self::whole( 0, 2147483647, $description );
	}

	/**
	 * A page number of a bounded listing.
	 *
	 * @param int $max The last page that can be asked for.
	 * @return array<string, mixed>
	 */
	public static function page( int $max ): array {
		return self::whole( 1, $max, 'The page, from 1.' );
	}
}
