<?php
/**
 * The typed reading of the arguments of a command.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\CLI;

/**
 * The arguments of a command, read through a closed list: a flag that is not in the list is an issue (WP-CLI only warns about it), a value is checked against the words,
 * the identifier shape or the number range it must have before any service is asked, and every fault is kept as a field and a code, so that all of them are reported at once.
 * There is no path, no address and no free command here: the only values are words from a list, identifiers of a fixed shape, bounded numbers, names of the plain
 * characters WordPress allows for a type or a taxonomy, and flags.
 */
final class Input {

	/**
	 * The faults found so far.
	 *
	 * @var list<array{field: string, code: string}>
	 */
	private array $issues = array();

	/**
	 * Creates the reader.
	 *
	 * @param array<int, string>   $positional The positional arguments WP-CLI gave.
	 * @param array<string, mixed> $assoc      The associative arguments and flags WP-CLI gave.
	 *
	 * @phpstan-param list<string> $positional
	 */
	public function __construct( private readonly array $positional, private readonly array $assoc ) {
	}

	/**
	 * Reports every flag that is not in the list, and every positional argument beyond the number the command takes.
	 *
	 * @param array<int, string> $allowed  The names of the flags (without the dashes) the command takes.
	 * @param int                $max_args The most positional arguments.
	 *
	 * @phpstan-param list<string> $allowed
	 */
	public function closed( array $allowed, int $max_args ): void {
		foreach ( array_keys( $this->assoc ) as $name ) {
			if ( ! is_string( $name ) || ! in_array( $name, $allowed, true ) ) {
				$this->issue( is_string( $name ) && 1 === preg_match( '/^[a-z0-9-]{1,32}$/D', $name ) ? $name : 'argument', 'unknown_flag' );
			}
		}

		if ( count( $this->positional ) > $max_args ) {
			$this->issue( 'argument', 'unexpected_argument' );
		}
	}

	/**
	 * A word of a list.
	 *
	 * @param string             $name     The name of the flag.
	 * @param array<int, string> $allowed  The words allowed.
	 * @param string|null        $fallback The word when the flag is absent, null for none.
	 * @param bool               $required Whether the flag must be given (when there is no fallback).
	 *
	 * @phpstan-param list<string> $allowed
	 */
	public function word( string $name, array $allowed, ?string $fallback = null, bool $required = false ): ?string {
		$value = $this->raw( $name );

		if ( null === $value ) {
			if ( null === $fallback && $required && ! $this->has( $name ) ) {
				$this->issue( $name, 'missing' );
			}

			return $fallback;
		}

		if ( ! in_array( $value, $allowed, true ) ) {
			$this->issue( $name, 'invalid' );

			return null;
		}

		return $value;
	}

	/**
	 * A list of words of a list, written with commas (each word once).
	 *
	 * @param string             $name     The name of the flag.
	 * @param array<int, string> $allowed  The words allowed.
	 * @param array<int, string> $fallback The words when the flag is absent.
	 * @return list<string>
	 *
	 * @phpstan-param list<string> $allowed
	 * @phpstan-param list<string> $fallback
	 */
	public function words( string $name, array $allowed, array $fallback ): array {
		$value = $this->raw( $name );

		if ( null === $value ) {
			return $fallback;
		}

		$out = array();

		foreach ( explode( ',', $value ) as $word ) {
			if ( ! in_array( $word, $allowed, true ) ) {
				$this->issue( $name, 'invalid' );

				return $fallback;
			}

			if ( ! in_array( $word, $out, true ) ) {
				$out[] = $word;
			}
		}

		return $out;
	}

	/**
	 * An identifier of the fixed shape: lowercase hexadecimal of an exact length (an operation, an upload or a digest is 32, a job is 16).
	 *
	 * @param string $name     The name of the flag.
	 * @param int    $length   The length.
	 * @param bool   $required Whether the flag must be given.
	 */
	public function hex( string $name, int $length, bool $required = false ): ?string {
		$value = $this->raw( $name );

		if ( null === $value ) {
			if ( $required && ! $this->has( $name ) ) {
				$this->issue( $name, 'missing' );
			}

			return null;
		}

		return $this->hex_value( $name, $value, $length );
	}

	/**
	 * A positional argument that is an identifier of the fixed shape.
	 *
	 * @param int    $index    The position, from 0.
	 * @param string $name     The name it is reported under.
	 * @param int    $length   The length.
	 * @param bool   $required Whether the argument must be given.
	 */
	public function positional_hex( int $index, string $name, int $length, bool $required = true ): ?string {
		$value = $this->positional[ $index ] ?? null;

		if ( ! is_string( $value ) ) {
			if ( $required ) {
				$this->issue( $name, 'missing' );
			}

			return null;
		}

		return $this->hex_value( $name, $value, $length );
	}

	/**
	 * A whole number in a range.
	 *
	 * @param string $name    The name of the flag.
	 * @param int    $min     The least.
	 * @param int    $max     The most.
	 * @param int    $fallback The number when the flag is absent.
	 */
	public function int( string $name, int $min, int $max, int $fallback ): int {
		$value = $this->raw( $name );

		if ( null === $value ) {
			return $fallback;
		}

		if ( 1 !== preg_match( '/^[0-9]{1,10}$/D', $value ) || (int) $value < $min || (int) $value > $max ) {
			$this->issue( $name, 'out_of_range' );

			return $fallback;
		}

		return (int) $value;
	}

	/**
	 * A plain name, as WordPress names a post type or a taxonomy: lowercase letters, digits, hyphens and underscores, up to 32.
	 *
	 * @param string $name     The name of the flag.
	 * @param bool   $required Whether the flag must be given.
	 */
	public function slug( string $name, bool $required = false ): ?string {
		$value = $this->raw( $name );

		if ( null === $value ) {
			if ( $required && ! $this->has( $name ) ) {
				$this->issue( $name, 'missing' );
			}

			return null;
		}

		if ( 1 !== preg_match( '/^[a-z0-9_\-]{1,32}$/D', $value ) ) {
			$this->issue( $name, 'invalid' );

			return null;
		}

		return $value;
	}

	/**
	 * A text of a fixed shape (for example the plain name of a file).
	 *
	 * @param string      $name    The name of the flag.
	 * @param string      $pattern The pattern the whole text must match (it ends with the D modifier).
	 * @param string|null $fallback The text when the flag is absent.
	 */
	public function text( string $name, string $pattern, ?string $fallback = null ): ?string {
		$value = $this->raw( $name );

		if ( null === $value ) {
			return $fallback;
		}

		if ( 1 !== preg_match( $pattern, $value ) ) {
			$this->issue( $name, 'invalid' );

			return $fallback;
		}

		return $value;
	}

	/**
	 * A flag: true only when it is given without a value.
	 *
	 * @param string $name The name of the flag.
	 */
	public function flag( string $name ): bool {
		return true === ( $this->assoc[ $name ] ?? false );
	}

	/**
	 * Whether a flag was given, with or without a value.
	 *
	 * @param string $name The name of the flag.
	 */
	public function has( string $name ): bool {
		return array_key_exists( $name, $this->assoc );
	}

	/**
	 * The text of a flag that is given with a value, or null (and an issue when the flag is given without one).
	 *
	 * @param string $name The name of the flag.
	 */
	public function value( string $name ): ?string {
		return $this->raw( $name );
	}

	/**
	 * Records a fault.
	 *
	 * @param string $field The name of the argument.
	 * @param string $code  The code word.
	 */
	public function issue( string $field, string $code ): void {
		$this->issues[] = array(
			'field' => $field,
			'code'  => $code,
		);
	}

	/**
	 * The faults found so far.
	 *
	 * @return list<array{field: string, code: string}>
	 */
	public function issues(): array {
		return $this->issues;
	}

	/**
	 * Whether no fault was found.
	 */
	public function ok(): bool {
		return array() === $this->issues;
	}

	/**
	 * The text of a flag, null when it is absent. A flag that is given without a value, or with a value that is not a text, is a fault (and reads as absent).
	 *
	 * @param string $name The name of the flag.
	 */
	private function raw( string $name ): ?string {
		if ( ! array_key_exists( $name, $this->assoc ) ) {
			return null;
		}

		$value = $this->assoc[ $name ];

		if ( ! is_string( $value ) || '' === $value || strlen( $value ) > 200 ) {
			$this->issue( $name, 'invalid' );

			return null;
		}

		return $value;
	}

	/**
	 * An identifier of the fixed shape.
	 *
	 * @param string $name   The name it is reported under.
	 * @param string $value  The text.
	 * @param int    $length The length.
	 */
	private function hex_value( string $name, string $value, int $length ): ?string {
		if ( 1 !== preg_match( '/^[0-9a-f]{' . $length . '}$/D', $value ) ) {
			$this->issue( $name, 'invalid' );

			return null;
		}

		return $value;
	}
}
