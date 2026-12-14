<?php
/**
 * Decoding of the stored values of another plugin without ever creating an object.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\Portability\Capacity;

/**
 * A value of another plugin is untrusted data. It is decoded here and only here: a serialized text is unserialized WITHOUT classes (so nothing can be
 * instantiated and no magic method of any class can run) and with a depth limit of the decoder itself (max_depth), a text that decodes to anything that is not a
 * scalar, a list or an array of those is refused, and a JSON text is decoded to arrays only, to a bounded depth. A value that is too large, damaged or of another
 * kind is reported as unreadable, never repaired.
 *
 * The same reader is used for the values of THIS product that sit in a database row (its own documents: the settings option, the SEO document of an object): a
 * stored text is data from the point of view of the code that reads it, whoever wrote it, and the checks of the version and of the schema must run on plain data,
 * never on whatever an unserialize of the raw text built. The contract is the same for every caller: an array with "ok" and "value"; "ok" false is "this text cannot be
 * read as plain data", which no caller may turn into an absent or an empty value.
 */
final class SafeData {

	/**
	 * The most nesting a stored value may have.
	 */
	private const DEPTH = 8;

	/**
	 * Decodes a stored text: a serialized value, or a plain text as it is.
	 *
	 * @param string $raw The stored text.
	 * @return array{ok: bool, value: mixed} ok false when the text is a serialized value that cannot be read safely.
	 */
	public static function stored( string $raw ): array {
		if ( strlen( $raw ) > Capacity::SOURCE_OPTION_BYTES ) {
			return array(
				'ok'    => false,
				'value' => null,
			);
		}

		if ( ! is_serialized( $raw ) ) {
			return array(
				'ok'    => true,
				'value' => $raw,
			);
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Not debug logging: it swallows the E_NOTICE or E_WARNING that unserialize() raises for the malformed serialized text of another plugin, for the length of this one call, and the handler is restored in the finally block.
		set_error_handler( static fn (): bool => true );

		try {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- The stored value of another plugin must be read as it is; it is unserialized with no class allowed, so no object can be created, and the result is checked again for anything that is not plain data.
			$value = unserialize(
				trim( $raw ),
				array(
					'allowed_classes' => false,
					// The nesting is limited BY THE DECODER, before the data exists (a value nested deeper than the walk below accepts is refused at once, not built first).
					'max_depth'       => self::DEPTH + 1,
				)
			);
		} finally {
			restore_error_handler();
		}

		if ( false === $value && 'b:0;' !== trim( $raw ) ) {
			return array(
				'ok'    => false,
				'value' => null,
			);
		}

		if ( self::has_object( $value, 0 ) ) {
			return array(
				'ok'    => false,
				'value' => null,
			);
		}

		return array(
			'ok'    => true,
			'value' => $value,
		);
	}

	/**
	 * Decodes a JSON text to arrays.
	 *
	 * @param string $raw The stored text.
	 * @return array{ok: bool, value: mixed}
	 */
	public static function json( string $raw ): array {
		if ( '' === $raw || strlen( $raw ) > Capacity::SOURCE_OPTION_BYTES ) {
			return array(
				'ok'    => false,
				'value' => null,
			);
		}

		$value = json_decode( $raw, true, self::DEPTH );

		return array(
			'ok'    => null !== $value || 'null' === trim( $raw ),
			'value' => $value,
		);
	}

	/**
	 * Whether a decoded value holds anything that is not plain data (an object, a resource, a closure), at any depth.
	 *
	 * @param mixed $value The value.
	 * @param int   $depth The depth so far.
	 */
	private static function has_object( mixed $value, int $depth ): bool {
		if ( $depth > self::DEPTH ) {
			return true;
		}

		if ( is_object( $value ) || is_resource( $value ) ) {
			return true;
		}

		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				if ( self::has_object( $item, $depth + 1 ) ) {
					return true;
				}
			}
		}

		return false;
	}
}
