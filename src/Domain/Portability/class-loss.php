<?php
/**
 * One loss or note of a conversion: what did not come across exactly, and where.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Portability;

/**
 * A fixed word (Code), the field it is about (a field of Magnero SEO, or the key of the source when the source field has no equivalent) and a short
 * detail made of plain characters only (the name of a variable, a type, a key), never a stored text. Immutable.
 */
final class Loss {

	/**
	 * The longest field name and the longest detail, in bytes.
	 */
	public const FIELD_MAX  = 64;
	public const DETAIL_MAX = 80;

	/**
	 * Creates a loss.
	 *
	 * @param string $code   A Code word.
	 * @param string $field  The field or key it is about.
	 * @param string $detail A short detail of plain characters, empty for none.
	 */
	public function __construct(
		public readonly string $code,
		public readonly string $field = '',
		public readonly string $detail = '',
	) {
	}

	/**
	 * Whether the loss stops its field or rule from being written.
	 */
	public function is_blocking(): bool {
		return Code::is_blocking( $this->code );
	}

	/**
	 * The stored form.
	 *
	 * @return array{c: string, f: string, d: string}
	 */
	public function to_array(): array {
		return array(
			'c' => $this->code,
			'f' => $this->field,
			'd' => $this->detail,
		);
	}

	/**
	 * A loss read from its stored form, or null when it is not exactly that form.
	 *
	 * @param mixed $raw The decoded value.
	 */
	public static function from_array( mixed $raw ): ?self {
		if ( ! is_array( $raw ) || array_is_list( $raw ) ) {
			return null;
		}

		$code   = $raw['c'] ?? null;
		$field  = $raw['f'] ?? null;
		$detail = $raw['d'] ?? null;

		if ( ! is_string( $code ) || ! Code::is_loss( $code ) || ! is_string( $field ) || strlen( $field ) > self::FIELD_MAX || ! is_string( $detail ) || strlen( $detail ) > self::DETAIL_MAX ) {
			return null;
		}

		return new self( $code, $field, $detail );
	}

	/**
	 * A detail made safe for a loss: plain characters only (letters, digits and "_-.:%/ "), cut to the longest detail. Used for the name of a variable
	 * or a key that came from a source, so no stored text and no markup can get into a journal through it.
	 *
	 * @param string $text Any short text.
	 */
	public static function safe( string $text ): string {
		$clean = preg_replace( '/[^A-Za-z0-9_\-.:%\/# ]+/', '', $text );

		return substr( null === $clean ? '' : $clean, 0, self::DETAIL_MAX );
	}
}
