<?php
/**
 * Strict explicit timestamps for schema dates.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Schema;

/**
 * Accepts one explicit date and time with its timezone, or nothing.
 *
 * What it is: a pure, stateless function of the value it is given. It reads no clock, setting, request, environment or PHP
 * default timezone, calls no method of what it receives (a Stringable, JsonSerializable, Countable or Iterator is only a
 * non-string here) and repairs nothing: no trimming, no case folding, no conversion to UTC, no guessing of a missing
 * timezone. A value it accepts comes back as the very same string, so the offset and the fraction the caller supplied stay
 * as they were.
 *
 * The product format is YYYY-MM-DDTHH:MM:SS[.f](Z|+HH:MM|-HH:MM) in ASCII, with an uppercase "T" and "Z", and at most
 * 32 bytes (checked before the pattern runs). Year 0001 to 9999 and a real day of the Gregorian calendar (1900 has no
 * February 29, 2000 has); hour 00 to 23, minute and second 00 to 59 (no 24:00 and no leap second); a fraction of 1 to 6
 * digits when present; an offset from 00:00 to 14:00 in either direction, with minutes 00 to 59 and only 00 at 14. "-00:00"
 * is the same spelling rule as "+00:00" and passes. Everything else is refused: a missing timezone, a plain date, week,
 * ordinal or expanded year forms, the space separated database datetime, a number or a numeric string, lower case
 * letters, whitespace, a NUL byte and malformed UTF-8.
 *
 * What it is not: it is the product's own strict subset, not complete ISO 8601 or RFC 3339 support, and it is not what
 * Google requires. It judges one value alone: whether it is in the future, whether a modification is not before a
 * publication, and whether either date describes the real history of the content belong to the caller that supplies it.
 */
final class Timestamp {

	/**
	 * The longest accepted value in bytes: a six digit fraction and an offset such as "+14:00" make 32.
	 */
	public const MAX_BYTES = 32;

	/**
	 * The shape of a value: the date and time groups, an optional fraction, then "Z" or the two offset groups.
	 */
	private const PATTERN = '/\A([0-9]{4})-([0-9]{2})-([0-9]{2})T([0-9]{2}):([0-9]{2}):([0-9]{2})(?:\.[0-9]{1,6})?(?:Z|[+-]([0-9]{2}):([0-9]{2}))\z/';

	/**
	 * The latest hour of an offset; at this hour the minutes must be 00.
	 */
	private const MAX_OFFSET_HOUR = 14;

	/**
	 * The accepted timestamp, spelled exactly as it was given.
	 *
	 * @param mixed $value The candidate, any type.
	 * @return string|null The same string when it meets the format, null for anything else.
	 */
	public static function accept( mixed $value ): ?string {
		if ( ! is_string( $value ) || strlen( $value ) > self::MAX_BYTES ) {
			return null;
		}

		$parts = array();

		if ( 1 !== preg_match( self::PATTERN, $value, $parts ) ) {
			return null;
		}

		if ( ! checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) || (int) $parts[4] > 23 || (int) $parts[5] > 59 || (int) $parts[6] > 59 ) {
			return null;
		}

		if ( isset( $parts[7] ) ) {
			$offset_hour   = (int) $parts[7];
			$offset_minute = (int) $parts[8];

			if ( $offset_hour > self::MAX_OFFSET_HOUR || $offset_minute > 59 || ( self::MAX_OFFSET_HOUR === $offset_hour && 0 !== $offset_minute ) ) {
				return null;
			}
		}

		return $value;
	}
}
