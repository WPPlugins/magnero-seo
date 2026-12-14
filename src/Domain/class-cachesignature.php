<?php
/**
 * Bounded signature of the inputs a cached result was computed from.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain;

/**
 * Turns a flat list of named scalar inputs into one short, exact text. Two lists give the same text only when
 * every name and every value (type included) is the same, so a cached result can be reused exactly while its
 * signature is unchanged.
 *
 * Nothing that cannot be described exactly and cheaply gets a signature: an object (its string, JSON or
 * serialisation methods are arbitrary code), a list, a decimal number, an over long text or an over long whole.
 * In that case of() returns null and the caller must not cache, which only costs a recomputation and can never
 * serve a stale result. Strings are taken as bytes, so text that is not valid UTF-8 is fine.
 */
final class CacheSignature {

	/**
	 * Most inputs one signature may describe.
	 */
	public const MAX_PARTS = 64;

	/**
	 * Longest single text, in bytes.
	 */
	public const MAX_VALUE_BYTES = 1024;

	/**
	 * Longest whole signature, in bytes.
	 */
	public const MAX_BYTES = 4096;

	private const NAME_PATTERN = '/^[a-z][a-z0-9_]{0,31}\z/';

	/**
	 * Describes the inputs, or returns null when they cannot be described safely and within the limits.
	 *
	 * @param array<array-key, mixed> $parts Inputs keyed by a lowercase name; values are null, bool, int or string.
	 */
	public static function of( array $parts ): ?string {
		$count = count( $parts );

		if ( 0 === $count || $count > self::MAX_PARTS ) {
			return null;
		}

		$encoded = array();

		foreach ( $parts as $name => $value ) {
			$text = is_string( $name ) && 1 === preg_match( self::NAME_PATTERN, $name ) ? self::encode( $value ) : null;

			if ( null === $text ) {
				return null;
			}

			$encoded[ $name ] = $text;
		}

		// The order the caller lists the inputs in never matters.
		ksort( $encoded );

		$signature = '';

		foreach ( $encoded as $name => $text ) {
			$signature .= $name . '=' . $text . ';';
		}

		return strlen( $signature ) > self::MAX_BYTES ? null : $signature;
	}

	/**
	 * One value as exact text, or null for a value that is not null, bool, int or a short enough string.
	 *
	 * @param mixed $value Any value.
	 */
	private static function encode( mixed $value ): ?string {
		if ( null === $value ) {
			return 'n';
		}

		if ( is_bool( $value ) ) {
			return $value ? 'b1' : 'b0';
		}

		if ( is_int( $value ) ) {
			return 'i' . $value;
		}

		if ( is_string( $value ) && strlen( $value ) <= self::MAX_VALUE_BYTES ) {
			// The length comes first, so a text can never imitate the text that follows it.
			return 's' . strlen( $value ) . ':' . $value;
		}

		return null;
	}
}
