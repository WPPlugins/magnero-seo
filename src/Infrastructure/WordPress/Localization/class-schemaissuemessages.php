<?php
/**
 * The words of the validation issues of the advanced schema fields, in the language of the person who sees them.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Localization;

use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\Schema\Advanced\FieldSet;
use MagneroSEO\Domain\Schema\Advanced\Values;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The presentation of the validation issues of the advanced schema fields (Values, FieldSet and the removal of an unknown entry), one issue at a time. This is a closed dictionary for the trusted boundary where those issues are
 * shown; it is not a check of where an Issue came from, and it does not parse anything again: nothing of the Domain input is read, no private rule of the Domain is reflected, and no option, filter, cache, clock or locale
 * switch is used.
 *
 * An issue is known only when its code AND its English sentence are, byte for byte, one of the 26 pairs of PAIRS. The 20 codes are the 13 of Values (twelve with a sentence of their own and invalid_value, which has the general
 * one), the six of FieldSet and unknown_entry. The general sentence is allowed only for the codes that really fall back to it (invalid_value, unknown_entry and the six of FieldSet, which Values::message() answers
 * with it); an arbitrary code with that same sentence is not known. The six sentences of FieldSet are further pairs with their own codes. Never the code alone or the sentence alone decides; a pair that is not in the table
 * comes back as it was, without gettext.
 *
 * The 19 different sentences each have ONE literal text of the plugin domain in translated(), so the extractor and the catalog see them, and nothing is ever handed to gettext as a variable, translated back or formatted. The
 * path is the path of the input value and is never translated. The Issue, its code and path, the Domain and the MCP rows are not changed by any of this.
 *
 * A notice must show the language of the person at the moment it is shown, and it is kept for up to two minutes, so a known issue is recorded as a compact descriptor (see describe()), with its canonical English sentence and no
 * gettext, and render() makes the sentence when the notice is shown. A descriptor is a closed array of exactly five keys that holds no value of the input but the path that the classic notice already showed.
 */
final class SchemaIssueMessages {

	/**
	 * The marker of a descriptor.
	 */
	public const KIND = 'magneroseo.schema_issue';

	/**
	 * The version of the descriptor shape.
	 */
	public const VERSION = 1;

	/**
	 * The most bytes of the path of a descriptor.
	 */
	public const MAX_PATH_BYTES = 16384;

	/**
	 * The code of the removal of an entry that does not exist (PostManagement), which the Domain gives the general sentence.
	 */
	private const UNKNOWN_ENTRY = 'unknown_entry';

	/**
	 * The sentence that Values::message() gives every code it has no sentence for.
	 */
	private const GENERAL = 'The value is not in the accepted form.';

	/**
	 * The 26 pairs: every code with the English sentences it may carry.
	 */
	private const PAIRS = array(
		Values::INVALID_TYPE     => array( 'The value has the wrong type.' ),
		Values::INVALID_TEXT     => array( 'The text must be valid plain text without markup.' ),
		Values::TOO_LONG         => array( 'The value is longer than the field takes.' ),
		Values::INVALID_URL      => array( 'The address must be an absolute http or https address without credentials or control characters.' ),
		Values::INVALID_DATE     => array( 'The date must be a real day written YYYY-MM-DD.' ),
		Values::INVALID_DATETIME => array( 'The date and time must be written YYYY-MM-DDTHH:MM:SS with a time zone, such as Z or +03:00.' ),
		Values::INVALID_DURATION => array( 'The duration must be written in ISO 8601, for example PT30M or P1DT2H.' ),
		Values::INVALID_PRICE    => array( 'The price must be a plain decimal from 0, with at most 4 decimals, such as 19.90.' ),
		Values::INVALID_CURRENCY => array( 'The currency must be an ISO 4217 code of three capital letters (an active code; withdrawn codes are only kept for stored data).' ),
		Values::INVALID_CHOICE   => array( 'The value is not one of the accepted choices.' ),
		Values::OUT_OF_RANGE     => array( 'The number is outside the accepted range.' ),
		Values::INVALID_PHONE    => array( 'The telephone number is not in the accepted form.' ),
		Values::INVALID_VALUE    => array( self::GENERAL ),
		self::UNKNOWN_ENTRY      => array( self::GENERAL ),
		FieldSet::UNKNOWN_FIELD  => array( 'This field is not accepted.', self::GENERAL ),
		FieldSet::TOO_MANY       => array( 'There are more items than the field takes.', self::GENERAL ),
		FieldSet::DUPLICATE      => array( 'An item is repeated.', self::GENERAL ),
		FieldSet::CONFLICTING    => array( 'These fields cannot be given together.', self::GENERAL ),
		FieldSet::REQUIRED       => array( 'This field is required.', self::GENERAL ),
		FieldSet::UNKNOWN_TOKEN  => array( 'The text uses a placeholder that is not allowed here.', self::GENERAL ),
	);

	/**
	 * The sentence of an issue in the language of the moment, or the message it already has when its code and sentence are not one of the 26 pairs (then gettext is not asked).
	 *
	 * @param Issue $issue An issue of the advanced schema fields.
	 */
	public static function message( Issue $issue ): string {
		if ( ! self::known( $issue->code, $issue->message ) ) {
			return $issue->message;
		}

		return self::translated( $issue->message ) ?? $issue->message;
	}

	/**
	 * The descriptor of a known issue for a notice, or null for any other issue or a path over the limit (which is then recorded as its message, as always). The message is the English sentence; gettext is not asked.
	 *
	 * @param Issue $issue An issue of the advanced schema fields.
	 * @return array{kind: string, v: int, path: string, code: string, message: string}|null
	 */
	public static function describe( Issue $issue ): ?array {
		if ( strlen( $issue->path ) > self::MAX_PATH_BYTES || ! self::known( $issue->code, $issue->message ) ) {
			return null;
		}

		return array(
			'kind'    => self::KIND,
			'v'       => self::VERSION,
			'path'    => $issue->path,
			'code'    => $issue->code,
			'message' => $issue->message,
		);
	}

	/**
	 * The text of a recorded descriptor in the language of the moment, as the classic notice wrote it (the sentence alone for an empty path, else the path, a colon, a space and the sentence), or null when the record is not a descriptor of
	 * this version that agrees with itself (nothing is then shown for it and gettext is not asked). The text is raw: the caller escapes it.
	 *
	 * @param array<array-key, mixed> $record A recorded descriptor.
	 */
	public static function render( array $record ): ?string {
		if ( 5 !== count( $record ) ) {
			return null;
		}

		foreach ( array( 'kind', 'v', 'path', 'code', 'message' ) as $key ) {
			if ( ! array_key_exists( $key, $record ) ) {
				return null;
			}
		}

		$path    = $record['path'];
		$code    = $record['code'];
		$message = $record['message'];

		if ( self::KIND !== $record['kind'] || self::VERSION !== $record['v'] || ! is_string( $path ) || ! is_string( $code ) || ! is_string( $message ) ) {
			return null;
		}

		if ( strlen( $path ) > self::MAX_PATH_BYTES || ! self::known( $code, $message ) ) {
			return null;
		}

		$body = self::translated( $message );

		if ( null === $body ) {
			return null;
		}

		return '' === $path ? $body : $path . ': ' . $body;
	}

	/**
	 * Whether a code and a sentence are, together, one of the 26 pairs.
	 *
	 * @param string $code    The code.
	 * @param string $message The sentence.
	 */
	private static function known( string $code, string $message ): bool {
		return in_array( $message, self::PAIRS[ $code ] ?? array(), true );
	}

	/**
	 * The sentence through gettext: one literal text for each of the 19 sentences, no placeholder and no sprintf, so whatever the catalog gives is shown. Null for a sentence that is not one of them.
	 *
	 * @param string $english The English sentence of a known pair.
	 */
	private static function translated( string $english ): ?string {
		return match ( $english ) {
			'The value has the wrong type.' => __( 'The value has the wrong type.', 'magnero-seo' ),
			'The text must be valid plain text without markup.' => __( 'The text must be valid plain text without markup.', 'magnero-seo' ),
			'The value is longer than the field takes.' => __( 'The value is longer than the field takes.', 'magnero-seo' ),
			'The address must be an absolute http or https address without credentials or control characters.' => __( 'The address must be an absolute http or https address without credentials or control characters.', 'magnero-seo' ),
			'The date must be a real day written YYYY-MM-DD.' => __( 'The date must be a real day written YYYY-MM-DD.', 'magnero-seo' ),
			'The date and time must be written YYYY-MM-DDTHH:MM:SS with a time zone, such as Z or +03:00.' => __( 'The date and time must be written YYYY-MM-DDTHH:MM:SS with a time zone, such as Z or +03:00.', 'magnero-seo' ),
			'The duration must be written in ISO 8601, for example PT30M or P1DT2H.' => __( 'The duration must be written in ISO 8601, for example PT30M or P1DT2H.', 'magnero-seo' ),
			'The price must be a plain decimal from 0, with at most 4 decimals, such as 19.90.' => __( 'The price must be a plain decimal from 0, with at most 4 decimals, such as 19.90.', 'magnero-seo' ),
			'The currency must be an ISO 4217 code of three capital letters (an active code; withdrawn codes are only kept for stored data).' => __( 'The currency must be an ISO 4217 code of three capital letters (an active code; withdrawn codes are only kept for stored data).', 'magnero-seo' ),
			'The value is not one of the accepted choices.' => __( 'The value is not one of the accepted choices.', 'magnero-seo' ),
			'The number is outside the accepted range.' => __( 'The number is outside the accepted range.', 'magnero-seo' ),
			'The telephone number is not in the accepted form.' => __( 'The telephone number is not in the accepted form.', 'magnero-seo' ),
			'The value is not in the accepted form.' => __( 'The value is not in the accepted form.', 'magnero-seo' ),
			'This field is not accepted.' => __( 'This field is not accepted.', 'magnero-seo' ),
			'There are more items than the field takes.' => __( 'There are more items than the field takes.', 'magnero-seo' ),
			'An item is repeated.' => __( 'An item is repeated.', 'magnero-seo' ),
			'These fields cannot be given together.' => __( 'These fields cannot be given together.', 'magnero-seo' ),
			'This field is required.' => __( 'This field is required.', 'magnero-seo' ),
			'The text uses a placeholder that is not allowed here.' => __( 'The text uses a placeholder that is not allowed here.', 'magnero-seo' ),
			default => null,
		};
	}
}
