<?php
/**
 * One validated suggestion.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AI;

use MagneroSEO\Domain\Portability\Canon;

/**
 * What a model suggested for one object, after the validator accepted it: the kind, the values (plain text, and for the two schema kinds exactly the values of a typed entry of the advanced schema, as its own reader
 * accepted them) and the flags a person has to see before approving it (for example "same_as_current", or "review_required" and "answer_2_not_in_page" for a FAQ: the validator cannot judge whether an answer is true
 * or is supported by the page, it can only say that it is not word for word in the text that was sent). A suggestion is DATA: it holds no markup, no link, no code, and nothing in it is ever executed, fetched or published
 * by itself.
 *
 * It can only be made by Validator::parse() (from the text of an answer) or by from_stored() (from a stored draft, judged by the same rules again), and what it says is fixed: to_array() gives the kind, the values and the
 * flags in this order, and digest() names exactly that.
 */
final class Suggestion {

	/**
	 * Creates the value; Validator::parse() and from_stored() are the way in.
	 *
	 * @param string               $kind   The kind.
	 * @param array<string, mixed> $values The accepted values.
	 * @param array                $flags  The flags, each a plain lower case word.
	 *
	 * @phpstan-param list<string> $flags
	 */
	public function __construct(
		public readonly string $kind,
		public readonly array $values,
		public readonly array $flags,
	) {
	}

	/**
	 * Reads a stored suggestion; null when it is not exactly what to_array() writes or the rules of the validator do not accept its values.
	 *
	 * @param mixed $stored The decoded suggestion.
	 */
	public static function from_stored( mixed $stored ): ?self {
		if ( ! Shape::exact( $stored, array( 'kind', 'values', 'flags' ) ) || ! Kind::is( $stored['kind'] ) || ! is_array( $stored['values'] ) || ! Shape::list_of( $stored['flags'], 20 ) ) {
			return null;
		}

		$values = Validator::check( $stored['kind'], $stored['values'] );

		if ( null === $values ) {
			return null;
		}

		foreach ( $stored['flags'] as $flag ) {
			if ( ! Shape::token( $flag, 40 ) ) {
				return null;
			}
		}

		return new self( $stored['kind'], $values, $stored['flags'] );
	}

	/**
	 * The suggestion as it is stored.
	 *
	 * @return array{kind: string, values: array<string, mixed>, flags: list<string>}
	 */
	public function to_array(): array {
		return array(
			'kind'   => $this->kind,
			'values' => $this->values,
			'flags'  => $this->flags,
		);
	}

	/**
	 * The digest that names this suggestion (SHA-256 of its canonical JSON, 64 hexadecimal characters): what an approval is bound to.
	 */
	public function digest(): string {
		return hash( 'sha256', (string) Canon::encode( $this->to_array() ) );
	}

	/**
	 * Whether the suggestion carries a flag.
	 *
	 * @param string $flag The flag.
	 */
	public function has( string $flag ): bool {
		return in_array( $flag, $this->flags, true );
	}
}
