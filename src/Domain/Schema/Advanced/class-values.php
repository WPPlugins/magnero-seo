<?php
/**
 * The strict value rules of the advanced schema fields.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Schema\Advanced;

use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\Local\Phone;
use MagneroSEO\Domain\Schema\Timestamp;
use MagneroSEO\Domain\Text;
use MagneroSEO\Domain\Url;

/**
 * One checker for every kind of value an advanced schema field can hold. A value is accepted exactly or refused with one fixed code; nothing is
 * repaired, guessed, converted to another form or cut to fit. Pure and stateless: no clock, no setting, no global, no WordPress call.
 *
 * Kinds: text and longtext (a plain string without markup, at most "max" characters); url (Url::sanitize: absolute http or https, no credentials,
 * no control characters, no other scheme); date (a real calendar day, YYYY-MM-DD); datetime (Timestamp: date, time and zone); when (either of those
 * two); duration (ISO 8601, for example PT30M or P1DT2H); price (a plain decimal from zero, at most 12 digits and 4 decimals, never a float);
 * currency (an ISO 4217 code: an active one, or a withdrawn one that stored data may still hold; see CURRENCIES); enum (exactly one of "of"); int (a whole number between "min" and "max", as an integer or as plain
 * digits); bool (a real boolean); decimal (a plain decimal between "min" and "max", for a coordinate); isbn (ISBN-10 or ISBN-13 with a correct check
 * digit); vin (17 characters, no I, O or Q); lang (a language tag such as en or pt-BR); mime (a lower case media type); phone (the number rule of the
 * Local SEO module); country (two capital letters); time (HH:MM on a 24 hour clock).
 *
 * The answer is a pair: the accepted value (or null) and the fixed code of the refusal (an empty string when the value is accepted). A code holds
 * nothing of the value.
 */
final class Values {

	public const INVALID_TYPE     = 'invalid_type';
	public const INVALID_TEXT     = 'invalid_text';
	public const TOO_LONG         = 'too_long';
	public const INVALID_URL      = 'invalid_url';
	public const INVALID_DATE     = 'invalid_date';
	public const INVALID_DATETIME = 'invalid_datetime';
	public const INVALID_DURATION = 'invalid_duration';
	public const INVALID_PRICE    = 'invalid_price';
	public const INVALID_CURRENCY = 'invalid_currency';
	public const INVALID_CHOICE   = 'invalid_choice';
	public const OUT_OF_RANGE     = 'out_of_range';
	public const INVALID_PHONE    = 'invalid_phone';
	public const INVALID_VALUE    = 'invalid_value';

	/**
	 * The default most characters of a text and of a longtext.
	 */
	public const TEXT_CHARS = 200;

	/**
	 * The default most characters of a longtext.
	 */
	public const LONGTEXT_CHARS = 4000;

	/**
	 * The availabilities an offer may state, as the words of schema.org ItemAvailability.
	 */
	public const AVAILABILITY = array( 'InStock', 'OutOfStock', 'BackOrder', 'PreOrder', 'Discontinued', 'LimitedAvailability', 'SoldOut' );

	/**
	 * The currencies an offer may name: the active alphabetic codes of ISO 4217 as of 2026 (the Caribbean guilder XCG of 2025 and the Zimbabwe Gold ZWG of
	 * 2024 included; funds and precious metals are left out on purpose).
	 */
	public const ACTIVE_CURRENCIES = array(
		'AED',
		'AFN',
		'ALL',
		'AMD',
		'AOA',
		'ARS',
		'AUD',
		'AWG',
		'AZN',
		'BAM',
		'BBD',
		'BDT',
		'BHD',
		'BIF',
		'BMD',
		'BND',
		'BOB',
		'BRL',
		'BSD',
		'BTN',
		'BWP',
		'BYN',
		'BZD',
		'CAD',
		'CDF',
		'CHF',
		'CLP',
		'CNY',
		'COP',
		'CRC',
		'CUP',
		'CVE',
		'CZK',
		'DJF',
		'DKK',
		'DOP',
		'DZD',
		'EGP',
		'ERN',
		'ETB',
		'EUR',
		'FJD',
		'FKP',
		'GBP',
		'GEL',
		'GHS',
		'GIP',
		'GMD',
		'GNF',
		'GTQ',
		'GYD',
		'HKD',
		'HNL',
		'HTG',
		'HUF',
		'IDR',
		'ILS',
		'INR',
		'IQD',
		'IRR',
		'ISK',
		'JMD',
		'JOD',
		'JPY',
		'KES',
		'KGS',
		'KHR',
		'KMF',
		'KPW',
		'KRW',
		'KWD',
		'KYD',
		'KZT',
		'LAK',
		'LBP',
		'LKR',
		'LRD',
		'LSL',
		'LYD',
		'MAD',
		'MDL',
		'MGA',
		'MKD',
		'MMK',
		'MNT',
		'MOP',
		'MRU',
		'MUR',
		'MVR',
		'MWK',
		'MXN',
		'MYR',
		'MZN',
		'NAD',
		'NGN',
		'NIO',
		'NOK',
		'NPR',
		'NZD',
		'OMR',
		'PAB',
		'PEN',
		'PGK',
		'PHP',
		'PKR',
		'PLN',
		'PYG',
		'QAR',
		'RON',
		'RSD',
		'RUB',
		'RWF',
		'SAR',
		'SBD',
		'SCR',
		'SDG',
		'SEK',
		'SGD',
		'SHP',
		'SLE',
		'SOS',
		'SRD',
		'SSP',
		'STN',
		'SVC',
		'SYP',
		'SZL',
		'THB',
		'TJS',
		'TMT',
		'TND',
		'TOP',
		'TRY',
		'TTD',
		'TWD',
		'TZS',
		'UAH',
		'UGX',
		'USD',
		'UYU',
		'UZS',
		'VES',
		'VND',
		'VUV',
		'WST',
		'XAF',
		'XCD',
		'XCG',
		'XOF',
		'XPF',
		'YER',
		'ZAR',
		'ZMW',
		'ZWG',
	);

	/**
	 * Codes that ISO 4217 has withdrawn and a stored document may still hold: ANG (replaced by XCG), BGN (withdrawn when Bulgaria joined the euro) and ZWL
	 * (replaced by ZWG). They are accepted as they are, so that no stored entry becomes unreadable and nothing is silently deleted, and they are never
	 * converted into another currency. A new offer should use an active code; the editor and the tools say so.
	 */
	public const LEGACY_CURRENCIES = array(
		'ANG',
		'BGN',
		'ZWL',
	);

	/**
	 * Every currency code a value may have: the active ones and the withdrawn ones kept for stored data.
	 */
	public const CURRENCIES = array( ...self::ACTIVE_CURRENCIES, ...self::LEGACY_CURRENCIES );

	/**
	 * The shape of a price: zero or a number without a leading zero of at most 12 digits, and up to four decimals.
	 */
	private const PRICE = '/\A(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,4})?\z/';

	/**
	 * The shape of a duration: P, then years, months, weeks and days, then T and hours, minutes and seconds; at least one part.
	 */
	private const DURATION = '/\AP(?!\z)(?:[0-9]{1,4}Y)?(?:[0-9]{1,4}M)?(?:[0-9]{1,4}W)?(?:[0-9]{1,5}D)?(?:T(?=[0-9])(?:[0-9]{1,5}H)?(?:[0-9]{1,5}M)?(?:[0-9]{1,5}(?:\.[0-9]{1,3})?S)?)?\z/';

	/**
	 * Checks one value.
	 *
	 * @param string               $kind The kind of the value.
	 * @param mixed                $raw  The candidate, any type; an absent value is judged by the caller before this is asked.
	 * @param array<string, mixed> $rule The rule: "max" and "min" (numbers) and "of" (the words of an enum).
	 * @return array{0: mixed, 1: string} The accepted value and an empty code, or null and the fixed code of the refusal.
	 */
	public static function check( string $kind, mixed $raw, array $rule = array() ): array {
		return match ( $kind ) {
			'text' => self::plain( $raw, self::limit( $rule, 'max', self::TEXT_CHARS ) ),
			'longtext' => self::plain( $raw, self::limit( $rule, 'max', self::LONGTEXT_CHARS ) ),
			'url' => self::url( $raw ),
			'date' => self::date( $raw ),
			'datetime' => self::datetime( $raw ),
			'when' => self::when( $raw ),
			'duration' => self::duration( $raw ),
			'price' => self::price( $raw ),
			'currency' => self::currency( $raw ),
			'enum' => self::enum( $raw, $rule ),
			'int' => self::whole( $raw, $rule ),
			'bool' => is_bool( $raw ) ? array( $raw, '' ) : self::refused( self::INVALID_TYPE ),
			'decimal' => self::decimal( $raw, $rule ),
			'isbn' => self::isbn( $raw ),
			'vin' => self::vin( $raw ),
			'lang' => self::pattern( $raw, '/\A[a-z]{2,3}(?:-[A-Za-z0-9]{2,8}){0,3}\z/' ),
			'mime' => self::pattern( $raw, '/\A[a-z]{3,20}\/[a-z0-9][a-z0-9.+\-]{0,100}\z/' ),
			'phone' => self::phone( $raw ),
			'country' => self::pattern( $raw, '/\A[A-Z]{2}\z/' ),
			'time' => self::pattern( $raw, '/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/' ),
			default => self::refused( self::INVALID_TYPE ),
		};
	}

	/**
	 * Whether a candidate counts as not given: null, or a text with nothing but white space.
	 *
	 * @param mixed $raw The candidate.
	 */
	public static function is_absent( mixed $raw ): bool {
		return null === $raw || ( is_string( $raw ) && '' === trim( $raw ) );
	}

	/**
	 * Whether a text is a real calendar day written YYYY-MM-DD.
	 *
	 * @param mixed $value The candidate.
	 */
	public static function is_date( mixed $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $value, $found ) && (int) $found[1] > 0 && checkdate( (int) $found[2], (int) $found[3], (int) $found[1] );
	}

	/**
	 * The words of a kind of refusal, as a sentence a person can read. The sentence holds nothing of the value.
	 *
	 * @param string $code One of the codes above, or another fixed code of the family.
	 */
	public static function message( string $code ): string {
		return match ( $code ) {
			self::INVALID_TYPE => 'The value has the wrong type.',
			self::INVALID_TEXT => 'The text must be valid plain text without markup.',
			self::TOO_LONG => 'The value is longer than the field takes.',
			self::INVALID_URL => 'The address must be an absolute http or https address without credentials or control characters.',
			self::INVALID_DATE => 'The date must be a real day written YYYY-MM-DD.',
			self::INVALID_DATETIME => 'The date and time must be written YYYY-MM-DDTHH:MM:SS with a time zone, such as Z or +03:00.',
			self::INVALID_DURATION => 'The duration must be written in ISO 8601, for example PT30M or P1DT2H.',
			self::INVALID_PRICE => 'The price must be a plain decimal from 0, with at most 4 decimals, such as 19.90.',
			self::INVALID_CURRENCY => 'The currency must be an ISO 4217 code of three capital letters (an active code; withdrawn codes are only kept for stored data).',
			self::INVALID_CHOICE => 'The value is not one of the accepted choices.',
			self::OUT_OF_RANGE => 'The number is outside the accepted range.',
			self::INVALID_PHONE => 'The telephone number is not in the accepted form.',
			default => 'The value is not in the accepted form.',
		};
	}

	/**
	 * The issue of a refusal at a path, with the fixed sentence of its code.
	 *
	 * @param string $path The path of the field.
	 * @param string $code The fixed code.
	 */
	public static function issue( string $path, string $code ): Issue {
		return new Issue( $path, $code, self::message( $code ) );
	}

	/**
	 * A refusal.
	 *
	 * @param string $code The fixed code.
	 * @return array{0: null, 1: string}
	 */
	private static function refused( string $code ): array {
		return array( null, $code );
	}

	/**
	 * A whole number of a rule, or the default.
	 *
	 * @param array<string, mixed> $rule    The rule.
	 * @param string               $key     "max" or "min".
	 * @param int                  $fallback The default.
	 */
	private static function limit( array $rule, string $key, int $fallback ): int {
		return isset( $rule[ $key ] ) && is_int( $rule[ $key ] ) ? $rule[ $key ] : $fallback;
	}

	/**
	 * A plain text: valid UTF-8, no markup, no control character, at most $max characters, not empty.
	 *
	 * @param mixed $raw The candidate.
	 * @param int   $max The most characters.
	 * @return array{0: mixed, 1: string}
	 */
	private static function plain( mixed $raw, int $max ): array {
		if ( ! is_string( $raw ) ) {
			return self::refused( self::INVALID_TYPE );
		}

		if ( ! mb_check_encoding( $raw, 'UTF-8' ) || 1 === preg_match( '/<[A-Za-z!\/?]/', $raw ) ) {
			return self::refused( self::INVALID_TEXT );
		}

		$text = Text::plain( $raw );

		if ( '' === $text ) {
			return self::refused( self::INVALID_TEXT );
		}

		if ( Text::length( $text ) > $max ) {
			return self::refused( self::TOO_LONG );
		}

		return array( $text, '' );
	}

	/**
	 * An address.
	 *
	 * @param mixed $raw The candidate.
	 * @return array{0: mixed, 1: string}
	 */
	private static function url( mixed $raw ): array {
		$url = Url::sanitize( $raw );

		return null === $url ? self::refused( self::INVALID_URL ) : array( $url, '' );
	}

	/**
	 * A calendar day.
	 *
	 * @param mixed $raw The candidate.
	 * @return array{0: mixed, 1: string}
	 */
	private static function date( mixed $raw ): array {
		return self::is_date( $raw ) ? array( $raw, '' ) : self::refused( self::INVALID_DATE );
	}

	/**
	 * A date and time with its zone.
	 *
	 * @param mixed $raw The candidate.
	 * @return array{0: mixed, 1: string}
	 */
	private static function datetime( mixed $raw ): array {
		$stamp = Timestamp::accept( $raw );

		return null === $stamp ? self::refused( self::INVALID_DATETIME ) : array( $stamp, '' );
	}

	/**
	 * A calendar day or a date and time with its zone.
	 *
	 * @param mixed $raw The candidate.
	 * @return array{0: mixed, 1: string}
	 */
	private static function when( mixed $raw ): array {
		if ( self::is_date( $raw ) ) {
			return array( $raw, '' );
		}

		$stamp = Timestamp::accept( $raw );

		return null === $stamp ? self::refused( self::INVALID_DATETIME ) : array( $stamp, '' );
	}

	/**
	 * A duration in ISO 8601.
	 *
	 * @param mixed $raw The candidate.
	 * @return array{0: mixed, 1: string}
	 */
	private static function duration( mixed $raw ): array {
		return is_string( $raw ) && strlen( $raw ) <= 40 && 1 === preg_match( self::DURATION, $raw ) ? array( $raw, '' ) : self::refused( self::INVALID_DURATION );
	}

	/**
	 * A price as a plain decimal text; a whole number is read as its digits. A float is never a price.
	 *
	 * @param mixed $raw The candidate.
	 * @return array{0: mixed, 1: string}
	 */
	private static function price( mixed $raw ): array {
		if ( is_int( $raw ) && $raw >= 0 && $raw < 1000000000000 ) {
			return array( (string) $raw, '' );
		}

		return is_string( $raw ) && 1 === preg_match( self::PRICE, $raw ) ? array( $raw, '' ) : self::refused( self::INVALID_PRICE );
	}

	/**
	 * A currency of the ISO 4217 list.
	 *
	 * @param mixed $raw The candidate.
	 * @return array{0: mixed, 1: string}
	 */
	private static function currency( mixed $raw ): array {
		return is_string( $raw ) && in_array( $raw, self::CURRENCIES, true ) ? array( $raw, '' ) : self::refused( self::INVALID_CURRENCY );
	}

	/**
	 * Exactly one word of a list.
	 *
	 * @param mixed                $raw  The candidate.
	 * @param array<string, mixed> $rule The rule, with "of".
	 * @return array{0: mixed, 1: string}
	 */
	private static function enum( mixed $raw, array $rule ): array {
		$words = isset( $rule['of'] ) && is_array( $rule['of'] ) ? $rule['of'] : array();

		return is_string( $raw ) && in_array( $raw, $words, true ) ? array( $raw, '' ) : self::refused( self::INVALID_CHOICE );
	}

	/**
	 * A whole number in a range, as an integer or as plain digits.
	 *
	 * @param mixed                $raw  The candidate.
	 * @param array<string, mixed> $rule The rule, with "min" and "max".
	 * @return array{0: mixed, 1: string}
	 */
	private static function whole( mixed $raw, array $rule ): array {
		if ( is_string( $raw ) && 1 === preg_match( '/\A(?:0|[1-9][0-9]{0,8})\z/', $raw ) ) {
			$raw = (int) $raw;
		}

		if ( ! is_int( $raw ) ) {
			return self::refused( self::INVALID_TYPE );
		}

		if ( $raw < self::limit( $rule, 'min', 0 ) || $raw > self::limit( $rule, 'max', 2147483647 ) ) {
			return self::refused( self::OUT_OF_RANGE );
		}

		return array( $raw, '' );
	}

	/**
	 * A plain decimal between two limits, kept as a float (a coordinate).
	 *
	 * @param mixed                $raw  The candidate.
	 * @param array<string, mixed> $rule The rule, with "min" and "max".
	 * @return array{0: mixed, 1: string}
	 */
	private static function decimal( mixed $raw, array $rule ): array {
		if ( is_int( $raw ) ) {
			$number = (float) $raw;
		} elseif ( is_float( $raw ) && is_finite( $raw ) ) {
			$number = $raw;
		} elseif ( is_string( $raw ) && 1 === preg_match( '/\A-?(?:0|[1-9][0-9]{0,2})(?:\.[0-9]{1,8})?\z/', $raw ) ) {
			$number = (float) $raw;
		} else {
			return self::refused( self::INVALID_VALUE );
		}

		if ( $number < (float) self::limit( $rule, 'min', -180 ) || $number > (float) self::limit( $rule, 'max', 180 ) ) {
			return self::refused( self::OUT_OF_RANGE );
		}

		return array( $number, '' );
	}

	/**
	 * An ISBN-10 or ISBN-13 with a correct check digit, kept as its digits (and a final X for an ISBN-10).
	 *
	 * @param mixed $raw The candidate.
	 * @return array{0: mixed, 1: string}
	 */
	private static function isbn( mixed $raw ): array {
		if ( ! is_string( $raw ) ) {
			return self::refused( self::INVALID_TYPE );
		}

		$digits = (string) preg_replace( '/[ \-]/', '', $raw );

		if ( 1 === preg_match( '/\A[0-9]{9}[0-9X]\z/', $digits ) ) {
			$sum = 0;

			for ( $position = 0; $position < 10; ++$position ) {
				$value = 'X' === $digits[ $position ] ? 10 : (int) $digits[ $position ];
				$sum  += $value * ( 10 - $position );
			}

			return 0 === $sum % 11 ? array( $digits, '' ) : self::refused( self::INVALID_VALUE );
		}

		if ( 1 === preg_match( '/\A[0-9]{13}\z/', $digits ) ) {
			$sum = 0;

			for ( $position = 0; $position < 13; ++$position ) {
				$sum += (int) $digits[ $position ] * ( 0 === $position % 2 ? 1 : 3 );
			}

			return 0 === $sum % 10 ? array( $digits, '' ) : self::refused( self::INVALID_VALUE );
		}

		return self::refused( self::INVALID_VALUE );
	}

	/**
	 * A vehicle identification number: 17 capital letters and digits, none of I, O and Q. It is never made up.
	 *
	 * @param mixed $raw The candidate.
	 * @return array{0: mixed, 1: string}
	 */
	private static function vin( mixed $raw ): array {
		return is_string( $raw ) && 1 === preg_match( '/\A[A-HJ-NPR-Z0-9]{17}\z/', $raw ) ? array( $raw, '' ) : self::refused( self::INVALID_VALUE );
	}

	/**
	 * A text of an exact shape.
	 *
	 * @param mixed  $raw     The candidate.
	 * @param string $pattern The pattern.
	 * @return array{0: mixed, 1: string}
	 */
	private static function pattern( mixed $raw, string $pattern ): array {
		return is_string( $raw ) && 1 === preg_match( $pattern, $raw ) ? array( $raw, '' ) : self::refused( self::INVALID_VALUE );
	}

	/**
	 * A telephone number, by the rule of the Local SEO module.
	 *
	 * @param mixed $raw The candidate.
	 * @return array{0: mixed, 1: string}
	 */
	private static function phone( mixed $raw ): array {
		$issues = array();
		$number = Phone::read( $raw, 'phone', $issues );

		return array() !== $issues || '' === $number ? self::refused( self::INVALID_PHONE ) : array( $number, '' );
	}
}
