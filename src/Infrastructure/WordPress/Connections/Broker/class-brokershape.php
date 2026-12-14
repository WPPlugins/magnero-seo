<?php
/**
 * The small strict validators every reader and request of the broker uses.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Pure functions over decoded JSON values and request parts: no WordPress call, no storage, no clock. Each one answers the value in its canonical form or null; nothing is
 * repaired, trimmed, truncated, coerced or defaulted (a number written as text is not a number, a date that does not exist is not a date, a text with a control or format character is not
 * a text). The rules are the ones of the broker (apps/api: GoogleReportQuery, GoogleReportParser, GoogleToolParser, WatchScope) at the source checkpoint 885505e.
 */
final class BrokerShape {

	/**
	 * Largest number a count, a ratio or a position is trusted up to (the broker's own bound).
	 */
	public const MAX_NUMBER = 1.0e15;

	private const UUID     = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';
	private const TIME     = '/^([0-9]{4})-([0-9]{2})-([0-9]{2})T([0-9]{2}):([0-9]{2}):([0-9]{2})(?:\.[0-9]{1,9})?(?:Z|[+-][0-9]{2}:[0-9]{2})$/D';
	private const DATE     = '/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D';
	private const CODE     = '/^[a-z_]{1,48}$/D';
	private const FAILURE  = '/^[a-z][a-z0-9_]{0,63}$/D';
	private const CONTROLS = '/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u';

	/**
	 * A lowercase UUID, or null.
	 *
	 * @param mixed $value The value.
	 */
	public static function uuid( mixed $value ): ?string {
		return is_string( $value ) && 1 === preg_match( self::UUID, $value ) ? $value : null;
	}

	/**
	 * Whether a decoded value is a JSON object (an empty object decodes to an empty array and is one).
	 *
	 * @param mixed $value The value.
	 */
	public static function is_map( mixed $value ): bool {
		return is_array( $value ) && ( array() === $value || ! array_is_list( $value ) );
	}

	/**
	 * Whether a decoded value is a JSON object with exactly these members: none missing and none more, in any order.
	 *
	 * @param mixed              $value The value.
	 * @param array<int, string> $keys  The member names.
	 *
	 * @phpstan-param list<string> $keys
	 */
	public static function has_exactly( mixed $value, array $keys ): bool {
		if ( ! self::is_map( $value ) ) {
			return false;
		}

		$present = array_keys( $value );
		$wanted  = $keys;

		sort( $present );
		sort( $wanted );

		return $present === $wanted;
	}

	/**
	 * A text that may be shown and compared: a string of valid UTF-8, at most $max characters, free of control, format and separator characters. Never cut.
	 *
	 * @param mixed $value       The value.
	 * @param int   $max         The most characters.
	 * @param bool  $allow_empty Whether the empty text is accepted.
	 */
	public static function text( mixed $value, int $max, bool $allow_empty = false ): ?string {
		if ( ! is_string( $value ) || ( '' === $value && ! $allow_empty ) || ! mb_check_encoding( $value, 'UTF-8' ) || mb_strlen( $value, 'UTF-8' ) > $max || 1 === preg_match( self::CONTROLS, $value ) ) {
			return null;
		}

		return $value;
	}

	/**
	 * A text of a tool answer, which the broker has already cleaned: like text(), and without an angle bracket. A text that still has one was not produced by the broker's own reader.
	 *
	 * @param mixed $value       The value.
	 * @param int   $max         The most characters.
	 * @param bool  $allow_empty Whether the empty text is accepted.
	 */
	public static function plain( mixed $value, int $max, bool $allow_empty = false ): ?string {
		$text = self::text( $value, $max, $allow_empty );

		return null !== $text && ! str_contains( $text, '<' ) && ! str_contains( $text, '>' ) ? $text : null;
	}

	/**
	 * A finite, non-negative JSON number up to $max (a count, a ratio, a position); never a numeric text.
	 *
	 * @param mixed $value The value.
	 * @param float $max   The largest accepted value.
	 */
	public static function number( mixed $value, float $max = self::MAX_NUMBER ): int|float|null {
		if ( ( ! is_int( $value ) && ! is_float( $value ) ) || ! is_finite( (float) $value ) || $value < 0 || (float) $value > $max ) {
			return null;
		}

		return $value;
	}

	/**
	 * A non-negative JSON integer up to $max.
	 *
	 * @param mixed $value The value.
	 * @param int   $max   The largest accepted value.
	 */
	public static function whole( mixed $value, int $max = PHP_INT_MAX ): ?int {
		return is_int( $value ) && $value >= 0 && $value <= $max ? $value : null;
	}

	/**
	 * A positive JSON integer (a revision, a page, a row limit) up to $max.
	 *
	 * @param mixed $value The value.
	 * @param int   $max   The largest accepted value.
	 */
	public static function positive( mixed $value, int $max = PHP_INT_MAX ): ?int {
		return is_int( $value ) && $value >= 1 && $value <= $max ? $value : null;
	}

	/**
	 * A stable error or state code of the broker: lowercase letters and underscores, 1 to 48 characters.
	 *
	 * @param mixed $value The value.
	 */
	public static function code( mixed $value ): ?string {
		return is_string( $value ) && 1 === preg_match( self::CODE, $value ) ? $value : null;
	}

	/**
	 * A stored failure code of the broker: a lowercase word of letters, digits and underscores, at most 64 characters.
	 *
	 * @param mixed $value The value.
	 */
	public static function failure_code( mixed $value ): ?string {
		return is_string( $value ) && 1 === preg_match( self::FAILURE, $value ) ? $value : null;
	}

	/**
	 * A real calendar day in the form "YYYY-MM-DD".
	 *
	 * @param mixed $value The value.
	 */
	public static function date( mixed $value ): ?string {
		if ( ! is_string( $value ) || 1 !== preg_match( self::DATE, $value, $part ) || ! checkdate( (int) $part[2], (int) $part[3], (int) $part[1] ) ) {
			return null;
		}

		return $value;
	}

	/**
	 * The number of calendar days from $start to $end, both counted; null when a day is not a date or $end is before $start.
	 *
	 * @param string $start The first day.
	 * @param string $end   The last day.
	 */
	public static function span( string $start, string $end ): ?int {
		if ( null === self::date( $start ) || null === self::date( $end ) ) {
			return null;
		}

		$zone  = new DateTimeZone( 'UTC' );
		$first = DateTimeImmutable::createFromFormat( '!Y-m-d', $start, $zone );
		$last  = DateTimeImmutable::createFromFormat( '!Y-m-d', $end, $zone );

		if ( false === $first || false === $last || $first > $last ) {
			return null;
		}

		return (int) $first->diff( $last )->days + 1;
	}

	/**
	 * An RFC 3339 time of the spelling the broker emits, as Unix seconds; null for anything else and for a year outside 2000 to 2100.
	 *
	 * @param mixed $value The value.
	 */
	public static function time( mixed $value ): ?int {
		if ( ! is_string( $value ) || 1 !== preg_match( self::TIME, $value, $part ) || ! checkdate( (int) $part[2], (int) $part[3], (int) $part[1] ) || (int) $part[4] > 23 || (int) $part[5] > 59 || (int) $part[6] > 59 ) {
			return null;
		}

		$time = strtotime( $value );

		return false === $time || $time < 946684800 || $time > 4102444800 ? null : $time;
	}

	/**
	 * Whether a text is a plain value a filter or a keyword may carry: valid UTF-8, one to $max characters, nothing around it, no control, format or separator character.
	 *
	 * @param mixed $value The value.
	 * @param int   $max   The most characters.
	 */
	public static function filter_value( mixed $value, int $max = 200 ): ?string {
		return is_string( $value ) && trim( $value ) === $value ? self::text( $value, $max ) : null;
	}

	/**
	 * The keyword the way the broker keeps it: whitespace collapsed, lower case, 1 to 200 characters, no control, format, separator or angle bracket character. Null when it is none.
	 *
	 * @param mixed $value The value.
	 */
	public static function keyword( mixed $value ): ?string {
		if ( ! is_string( $value ) || ! mb_check_encoding( $value, 'UTF-8' ) ) {
			return null;
		}

		$text = trim( (string) preg_replace( '/\s+/u', ' ', $value ) );

		if ( '' === $text || 1 === preg_match( '/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}<>]/u', $text ) ) {
			return null;
		}

		$text = mb_strtolower( $text, 'UTF-8' );

		return mb_strlen( $text, 'UTF-8' ) <= 200 ? $text : null;
	}

	/**
	 * Deep equality of two decoded JSON values that does not care about the order of the members of an object (a stored document does not keep it) but does care about the order
	 * of a list, and about every type: 1, 1.0, "1" and true are four different values.
	 *
	 * @param mixed $left  One value.
	 * @param mixed $right The other.
	 */
	public static function same( mixed $left, mixed $right ): bool {
		if ( is_array( $left ) && is_array( $right ) ) {
			if ( count( $left ) !== count( $right ) || array_is_list( $left ) !== array_is_list( $right ) ) {
				return false;
			}

			foreach ( $left as $key => $value ) {
				if ( ! array_key_exists( $key, $right ) || ! self::same( $value, $right[ $key ] ) ) {
					return false;
				}
			}

			return true;
		}

		return $left === $right;
	}
}
