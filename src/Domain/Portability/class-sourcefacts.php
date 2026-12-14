<?php
/**
 * The plain stored values of one source object, with "missing", "null", "false" and "empty" kept apart.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Portability;

/**
 * What a reader found for one post, one term or one settings document of a source: a map from the exact key of the stored value (a meta key, a column
 * name, an option field) to the value as it is stored (a text, a number, a boolean, null, or a list/array of those that the reader decoded without
 * creating any object). A key that is not in the map is MISSING: the source never stored it, which is not the same as a stored null (the column is NULL),
 * a stored false, or a stored empty text, and each of the four is reported as such (FieldChange::state_of()). Nothing is trimmed, cast or defaulted here.
 *
 * A reader may add derived keys that start with "~" (the address an attachment ID of the source resolves to, the number of rows a key had): they are
 * named in the mapping of each source and never read from the source.
 */
final class SourceFacts {

	/**
	 * Creates the facts.
	 *
	 * @param array<string, mixed> $values The values by exact key.
	 */
	public function __construct( private readonly array $values ) {
	}

	/**
	 * Whether the source stored the key at all (a stored null counts).
	 *
	 * @param string $key The exact key.
	 */
	public function has( string $key ): bool {
		return array_key_exists( $key, $this->values );
	}

	/**
	 * The stored value, null for a key that is missing (use has() to tell it from a stored null).
	 *
	 * @param string $key The exact key.
	 */
	public function get( string $key ): mixed {
		return $this->values[ $key ] ?? null;
	}

	/**
	 * The one-letter state of a key (see FieldChange::state_of()).
	 *
	 * @param string $key The exact key.
	 */
	public function state( string $key ): string {
		return FieldChange::state_of( $this->has( $key ), $this->get( $key ) );
	}

	/**
	 * A text value, null for anything that is not a text (missing, null, a boolean, a number, a list).
	 *
	 * @param string $key The exact key.
	 */
	public function text( string $key ): ?string {
		$value = $this->get( $key );

		return is_string( $value ) ? $value : null;
	}

	/**
	 * Whether the source holds nothing at all for this object.
	 */
	public function is_empty(): bool {
		return array() === $this->values;
	}

	/**
	 * The keys the source stored, in the order they were read.
	 *
	 * @return list<string>
	 */
	public function keys(): array {
		return array_map( 'strval', array_keys( $this->values ) );
	}
}
