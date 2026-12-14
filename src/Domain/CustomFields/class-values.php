<?php
/**
 * The validated alias to plain text value map.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\CustomFields;

/**
 * Immutable plain text values by alias. A value is data: it is never interpreted as a token again and escaped only when printed.
 */
final class Values {

	/**
	 * Plain text by alias.
	 *
	 * @var array<string, string>
	 */
	private array $values;

	/**
	 * Holds validated values.
	 *
	 * @param array<string, string> $values Values by alias.
	 */
	private function __construct( array $values ) {
		$this->values = $values;
	}

	/**
	 * The map without any value.
	 */
	public static function none(): self {
		return new self( array() );
	}

	/**
	 * Validates a map of aliases to plain text.
	 *
	 * @param mixed $raw Candidate map.
	 *
	 * @throws MappingException With the VALUES_INVALID code when an alias or a value is not valid.
	 */
	public static function from_map( mixed $raw ): self {
		if ( ! is_array( $raw ) || count( $raw ) > Limits::MAX_MAPPINGS ) {
			throw new MappingException( esc_html( Code::VALUES_INVALID ) );
		}

		$values = array();

		foreach ( $raw as $alias => $value ) {
			if ( ! is_string( $alias ) || strlen( $alias ) > Limits::MAX_ALIAS || 1 !== preg_match( '/^[a-z][a-z0-9_]*$/D', $alias ) ) {
				throw new MappingException( esc_html( Code::VALUES_INVALID ) );
			}

			if ( ! is_string( $value ) || ! mb_check_encoding( $value, 'UTF-8' ) || mb_strlen( $value, 'UTF-8' ) > Limits::MAX_CHARS ) {
				throw new MappingException( esc_html( Code::VALUES_INVALID ) );
			}

			$values[ $alias ] = $value;
		}

		return new self( $values );
	}

	/**
	 * Whether the alias holds a value, an empty one included.
	 *
	 * @param string $alias Alias.
	 */
	public function has( string $alias ): bool {
		return array_key_exists( $alias, $this->values );
	}

	/**
	 * The value of the alias, or null when there is none: no other source takes its place.
	 *
	 * @param string $alias Alias.
	 */
	public function get( string $alias ): ?string {
		return $this->values[ $alias ] ?? null;
	}

	/**
	 * Every value by alias.
	 *
	 * @return array<string, string>
	 */
	public function all(): array {
		return $this->values;
	}
}
