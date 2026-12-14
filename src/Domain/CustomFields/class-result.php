<?php
/**
 * The outcome of reading the mapped fields of one post.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\CustomFields;

/**
 * The values and one fixed code per mapped alias. The codes never carry a value.
 */
final class Result {

	/**
	 * Validated values.
	 *
	 * @var Values
	 */
	private Values $values;

	/**
	 * Fixed code by alias.
	 *
	 * @var array<string, string>
	 */
	private array $codes;

	/**
	 * Holds the outcome.
	 *
	 * @param Values                $values Values of the aliases that were read.
	 * @param array<string, string> $codes  Code by alias.
	 */
	private function __construct( Values $values, array $codes ) {
		$this->values = $values;
		$this->codes  = $codes;
	}

	/**
	 * Builds the outcome. Unknown codes and a value without an OK code are refused.
	 *
	 * @param Values                $values Values of the aliases that were read.
	 * @param array<string, string> $codes  Code by alias.
	 *
	 * @throws MappingException With the VALUES_INVALID code when values and codes disagree.
	 */
	public static function of( Values $values, array $codes ): self {
		foreach ( $codes as $alias => $code ) {
			if ( ! in_array( $code, Code::READ, true ) || ( Code::OK === $code ) !== $values->has( (string) $alias ) ) {
				throw new MappingException( esc_html( Code::VALUES_INVALID ) );
			}
		}

		foreach ( array_keys( $values->all() ) as $alias ) {
			if ( ! isset( $codes[ $alias ] ) ) {
				throw new MappingException( esc_html( Code::VALUES_INVALID ) );
			}
		}

		return new self( $values, $codes );
	}

	/**
	 * Every alias refused with one code, and no value.
	 *
	 * @param array<int, string> $aliases Aliases.
	 * @param string             $code    Refusal code.
	 *
	 * @phpstan-param list<string> $aliases
	 */
	public static function refused( array $aliases, string $code ): self {
		return self::of( Values::none(), array_fill_keys( $aliases, $code ) );
	}

	/**
	 * The values that were read.
	 */
	public function values(): Values {
		return $this->values;
	}

	/**
	 * The code of every alias.
	 *
	 * @return array<string, string>
	 */
	public function codes(): array {
		return $this->codes;
	}

	/**
	 * The code of one alias, or null when the alias is not mapped.
	 *
	 * @param string $alias Alias.
	 */
	public function code_for( string $alias ): ?string {
		return $this->codes[ $alias ] ?? null;
	}
}
