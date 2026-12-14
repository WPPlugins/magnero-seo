<?php
/**
 * Strict JSON documents for the product's own stored values.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis;

/**
 * Encoding and decoding of the small versioned JSON documents the analysis, link, audit and queue modules store (in
 * post meta and in non-autoloaded options). Everything is a plain JSON object with an integer "v" (the format
 * version of the document); there is never a PHP serialization, so nothing stored can instantiate an object.
 *
 * Decoding is fail-closed and tells four states apart, so a caller never overwrites what it does not understand:
 *
 *  - ABSENT: nothing stored (null or an empty string);
 *  - CURRENT: a JSON object of a version this build reads (1 up to the version asked for);
 *  - NEWER: a JSON object with a higher version, written by a later build: it is not this build's to read or replace;
 *  - INVALID: anything else (too big, not JSON, not an object, no usable version, deeper than 8 levels).
 */
final class Document {

	public const ABSENT  = 'absent';
	public const CURRENT = 'current';
	public const NEWER   = 'newer';
	public const INVALID = 'invalid';

	/**
	 * Largest document that is read or written, in bytes.
	 */
	public const MAX_BYTES = 262144;

	/**
	 * Deepest nesting that is read.
	 */
	private const MAX_DEPTH = 8;

	/**
	 * The JSON text of a document, or null when it cannot be encoded or is too big. Unicode and slashes are written as they
	 * are, so a stored text can be searched with LIKE and read in the database.
	 *
	 * @param array<array-key, mixed> $data Document data, including its "v".
	 */
	public static function encode( array $data ): ?string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure PHP writer of the domain (no WordPress call there); wp_json_encode() depends on WordPress and retries a failed encoding on a sanitised copy, which would store something other than what was given, while this writer must fail closed.
		$json = json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

		if ( false === $json || strlen( $json ) > self::MAX_BYTES ) {
			return null;
		}

		// A document nested deeper than the reader accepts would be stored and then never be readable.
		return null === json_decode( $json, true, self::MAX_DEPTH ) ? null : $json;
	}

	/**
	 * What a stored value is, and its data when it is a current document.
	 *
	 * @param mixed $raw     Stored value, null when absent.
	 * @param int   $version Highest format version this build reads.
	 * @return array{state: string, data: array<string, mixed>}
	 */
	public static function decode( mixed $raw, int $version = 1 ): array {
		if ( null === $raw || '' === $raw ) {
			return array(
				'state' => self::ABSENT,
				'data'  => array(),
			);
		}

		$invalid = array(
			'state' => self::INVALID,
			'data'  => array(),
		);

		if ( ! is_string( $raw ) || strlen( $raw ) > self::MAX_BYTES || '{' !== $raw[0] ) {
			return $invalid;
		}

		$data = json_decode( $raw, true, self::MAX_DEPTH );

		if ( ! is_array( $data ) || array() === $data || array_is_list( $data ) ) {
			return $invalid;
		}

		$stored = $data['v'] ?? null;

		if ( ! is_int( $stored ) || $stored < 1 ) {
			return $invalid;
		}

		if ( $stored > $version ) {
			return array(
				'state' => self::NEWER,
				'data'  => array(),
			);
		}

		return array(
			'state' => self::CURRENT,
			'data'  => $data,
		);
	}

	/**
	 * A whole number out of a decoded value: an int, never a float, a numeric string or a bool.
	 *
	 * @param mixed $value Decoded value.
	 * @param int   $min   Smallest accepted value.
	 * @param int   $max   Largest accepted value.
	 */
	public static function int( mixed $value, int $min = 0, int $max = PHP_INT_MAX ): ?int {
		return is_int( $value ) && $value >= $min && $value <= $max ? $value : null;
	}

	/**
	 * A text out of a decoded value, valid UTF-8 and at most $max characters.
	 *
	 * @param mixed $value Decoded value.
	 * @param int   $max   Longest accepted text, in characters.
	 */
	public static function text( mixed $value, int $max = 200 ): ?string {
		return is_string( $value ) && mb_check_encoding( $value, 'UTF-8' ) && mb_strlen( $value, 'UTF-8' ) <= $max ? $value : null;
	}
}
