<?php
/**
 * Strict readers of the plain fields of a local business location.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Local;

use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\Text;
use MagneroSEO\Domain\Url;

/**
 * Strict readers of the plain fields of a location. Each takes a value of any type and returns the clean value or records one Issue
 * (fixed code and message, nothing of the input). Nothing is repaired: invalid UTF-8, markup-bearing text that a second cleaning would
 * change, signed or padded numbers are refused, never cut or converted. Pure and stateless.
 */
final class Fields {

	/**
	 * A required value is missing or empty.
	 */
	public const REQUIRED = 'required';

	/**
	 * The value has the wrong type or shape.
	 */
	public const INVALID = 'invalid';

	/**
	 * The text is not valid UTF-8.
	 */
	public const INVALID_UTF8 = 'invalid_utf8';

	/**
	 * The text is longer than the field takes.
	 */
	public const TOO_LONG = 'too_long';

	/**
	 * Normalising the text once more would change it (for example a double encoded "&amp;amp;").
	 */
	public const UNSTABLE = 'unstable';

	/**
	 * A number is outside the range of its field.
	 */
	public const OUT_OF_RANGE = 'out_of_range';

	/**
	 * One of two values that belong together is missing.
	 */
	public const INCOMPLETE = 'incomplete';

	/**
	 * The value is not one of the accepted choices.
	 */
	public const UNKNOWN_CHOICE = 'unknown_choice';

	/**
	 * The address is not an absolute http(s) address that this product accepts.
	 */
	public const INVALID_URL = 'invalid_url';

	/**
	 * More entries than the field takes.
	 */
	public const TOO_MANY = 'too_many';

	/**
	 * The fixed English message of every code the readers use.
	 */
	private const MESSAGES = array(
		self::REQUIRED       => 'A value is required.',
		self::INVALID        => 'The value is not in the form this field takes.',
		self::INVALID_UTF8   => 'The text is not valid UTF-8 and was not changed.',
		self::TOO_LONG       => 'The value is longer than this field takes.',
		self::UNSTABLE       => 'The text would change when it is cleaned a second time, for example a doubled character reference such as &amp;amp;.',
		self::OUT_OF_RANGE   => 'The number is outside the range this field takes.',
		self::INCOMPLETE     => 'Latitude and longitude are given together or not at all.',
		self::UNKNOWN_CHOICE => 'The value is not one of the accepted choices.',
		self::INVALID_URL    => 'The address must be an absolute http or https address without a user name or password.',
		self::TOO_MANY       => 'There are more entries than this field takes.',
	);

	/**
	 * The issue of a code for a path.
	 *
	 * @param string $path Path of the field.
	 * @param string $code One of the codes of this class.
	 */
	public static function issue( string $path, string $code ): Issue {
		return new Issue( $path, $code, self::MESSAGES[ $code ] ?? 'The value is not valid.' );
	}

	/**
	 * A plain text: valid UTF-8, no markup, no control characters, single spaces, stable under a second cleaning, at most
	 * $max characters. An empty text is empty (and an issue when it is required); null is read as empty.
	 *
	 * @param mixed   $value    Candidate, any type.
	 * @param string  $path     Path of the field.
	 * @param int     $max      Most characters.
	 * @param bool    $required Whether an empty text is refused.
	 * @param Issue[] $issues   The issues found so far; this call appends to it.
	 */
	public static function text( mixed $value, string $path, int $max, bool $required, array &$issues ): string {
		if ( null === $value ) {
			$value = '';
		}

		if ( ! is_string( $value ) ) {
			$issues[] = self::issue( $path, self::INVALID );

			return '';
		}

		// Bound the work before anything is normalised: four bytes per character is the widest UTF-8 character.
		if ( strlen( $value ) > $max * 4 + 64 ) {
			$issues[] = self::issue( $path, self::TOO_LONG );

			return '';
		}

		if ( ! mb_check_encoding( $value, 'UTF-8' ) ) {
			$issues[] = self::issue( $path, self::INVALID_UTF8 );

			return '';
		}

		$plain = Text::from_html( $value );

		if ( Text::from_html( $plain ) !== $plain ) {
			$issues[] = self::issue( $path, self::UNSTABLE );

			return '';
		}

		if ( '' === $plain ) {
			if ( $required ) {
				$issues[] = self::issue( $path, self::REQUIRED );
			}

			return '';
		}

		if ( Text::length( $plain ) > $max ) {
			$issues[] = self::issue( $path, self::TOO_LONG );

			return '';
		}

		return $plain;
	}

	/**
	 * An optional absolute http(s) address, kept as Url::sanitize() accepts it; an empty text is no address.
	 *
	 * @param mixed   $value  Candidate, any type.
	 * @param string  $path   Path of the field.
	 * @param Issue[] $issues The issues found so far; this call appends to it.
	 */
	public static function url( mixed $value, string $path, array &$issues ): string {
		if ( null === $value || '' === $value ) {
			return '';
		}

		$url = Url::sanitize( $value );

		if ( null === $url ) {
			$issues[] = self::issue( $path, is_string( $value ) ? self::INVALID_URL : self::INVALID );

			return '';
		}

		return $url;
	}

	/**
	 * A whole number from zero up: an integer, or a text of plain digits without sign, padding or leading zero. An empty
	 * text and null are zero (no choice).
	 *
	 * @param mixed   $value  Candidate, any type.
	 * @param string  $path   Path of the field.
	 * @param Issue[] $issues The issues found so far; this call appends to it.
	 */
	public static function id( mixed $value, string $path, array &$issues ): int {
		if ( null === $value || '' === $value ) {
			return 0;
		}

		if ( is_int( $value ) && $value >= 0 ) {
			return $value;
		}

		if ( is_string( $value ) && preg_match( '/\A(?:0|[1-9][0-9]{0,15})\z/', $value ) === 1 ) {
			return (int) $value;
		}

		$issues[] = self::issue( $path, self::INVALID );

		return 0;
	}

	/**
	 * A flag: a real boolean, or the form texts "1" and "0"; null and an empty text are the default.
	 *
	 * @param mixed   $value    Candidate, any type.
	 * @param string  $path     Path of the field.
	 * @param bool    $fallback The value of null and of an empty text.
	 * @param Issue[] $issues   The issues found so far; this call appends to it.
	 */
	public static function flag( mixed $value, string $path, bool $fallback, array &$issues ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}

		if ( null === $value || '' === $value ) {
			return $fallback;
		}

		if ( '1' === $value ) {
			return true;
		}

		if ( '0' === $value ) {
			return false;
		}

		$issues[] = self::issue( $path, self::INVALID );

		return $fallback;
	}

	/**
	 * One of a closed list of choices; null and an empty text are the fallback.
	 *
	 * @param mixed    $value    Candidate, any type.
	 * @param string   $path     Path of the field.
	 * @param string[] $allowed  The accepted values.
	 * @param string   $fallback The value of null and of an empty text.
	 * @param Issue[]  $issues   The issues found so far; this call appends to it.
	 */
	public static function choice( mixed $value, string $path, array $allowed, string $fallback, array &$issues ): string {
		if ( null === $value || '' === $value ) {
			return $fallback;
		}

		if ( ! is_string( $value ) ) {
			$issues[] = self::issue( $path, self::INVALID );

			return $fallback;
		}

		if ( ! in_array( $value, $allowed, true ) ) {
			$issues[] = self::issue( $path, self::UNKNOWN_CHOICE );

			return $fallback;
		}

		return $value;
	}

	/**
	 * A coordinate as a plain decimal text, canonical as written: an optional minus sign, whole digits without a leading
	 * zero, at most eight decimals. "-0" and "0.0" are refused as unusual spellings; the range is checked as a number.
	 *
	 * @param mixed   $value  Candidate, any type.
	 * @param string  $path   Path of the field.
	 * @param int     $limit  The largest absolute value, 90 or 180.
	 * @param Issue[] $issues The issues found so far; this call appends to it.
	 */
	public static function coordinate( mixed $value, string $path, int $limit, array &$issues ): string {
		if ( null === $value || '' === $value ) {
			return '';
		}

		if ( ! is_string( $value ) || preg_match( '/\A-?(?:0|[1-9][0-9]{0,2})(?:\.[0-9]{1,8})?\z/', $value ) !== 1 || preg_match( '/\A-0(?:\.0+)?\z/', $value ) === 1 ) {
			$issues[] = self::issue( $path, self::INVALID );

			return '';
		}

		if ( abs( (float) $value ) > (float) $limit ) {
			$issues[] = self::issue( $path, self::OUT_OF_RANGE );

			return '';
		}

		return $value;
	}
}
