<?php
/**
 * The text of one SEO field as a person writes it in a cell, and as it is stored.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Portability;

use MagneroSEO\Domain\MetaSchema;

/**
 * One pure reader shared by every place where a field of the SEO document comes in as text (a CSV cell, a value of a bulk edit): it turns the text into the
 * value the document stores, with the words of the document itself and nothing guessed.
 *
 *  - The switches (noindex, nofollow, the schema breadcrumb and the four robots switches) are exactly "true" or "false". A switch that is "false" is an explicit
 *    "no", which is not the same as a field that is not set.
 *  - Every other field is judged by the strict schema of the document (MetaSchema::validate): its length, its words, its numbers ("-1" or digits), its zoned
 *    moment, its address. The value that comes out is the NORMALISED one the document stores (an address in its canonical form, a number as its decimal text, a
 *    moment as UTC). A TEXT field (a title, a description) must already be exactly what the schema would store: a text that cleaning would change (markup, runs of
 *    spaces) is refused with Code::INVALID_VALUE, never changed behind the person's back.
 *  - "Not set" is a different thing from every value. It is written as the word UNSET_WORD in a cell; an empty cell means "leave the field as it is".
 *
 * The answer is always an array: "ok", the value (a string or a boolean, null only for "not set"), and a Code word when it is not ok. Nothing is stored or read here.
 */
final class FieldValues {

	/**
	 * The word of a cell that unsets the field.
	 */
	public const UNSET_WORD = '{unset}';

	/**
	 * The value of a field written as text.
	 *
	 * @param string                  $field      A field of the SEO document (MetaSchema::FIELDS).
	 * @param string                  $text       The text of the cell, without the spaces around it and without the formula protection.
	 * @param array<array-key, mixed> $additional The variable names of the registered ACF mappings that a template text may also use (see MetaSchema::validate()); none by default.
	 * @return array{ok: bool, value: string|bool|null, code: string}
	 */
	public static function parse( string $field, string $text, array $additional = array() ): array {
		if ( ! in_array( $field, MetaSchema::FIELDS, true ) ) {
			return self::refused( Code::UNSUPPORTED_FIELD );
		}

		if ( self::UNSET_WORD === $text ) {
			return array(
				'ok'    => true,
				'value' => null,
				'code'  => '',
			);
		}

		if ( in_array( $field, MetaSchema::BOOL_FIELDS, true ) ) {
			if ( 'true' !== $text && 'false' !== $text ) {
				return self::refused( Code::INVALID_VALUE );
			}

			return array(
				'ok'    => true,
				'value' => 'true' === $text,
				'code'  => '',
			);
		}

		$issues = MetaSchema::validate( array( $field => $text ), $additional );

		if ( array() !== $issues ) {
			return self::refused( 'too_long' === $issues[0]->code ? Code::TOO_LONG : Code::INVALID_VALUE );
		}

		$normalised = MetaSchema::normalize_patch( array( $field => $text ) )[ $field ] ?? null;

		if ( null === $normalised ) {
			return self::refused( Code::INVALID_VALUE );
		}

		$is_text = isset( MetaSchema::TEXT_LIMITS[ $field ] ) && ! in_array( $field, MetaSchema::NUMBER_FIELDS, true ) && ! in_array( $field, MetaSchema::DATETIME_FIELDS, true );

		if ( $is_text && $normalised !== $text ) {
			return self::refused( Code::INVALID_VALUE );
		}

		return array(
			'ok'    => true,
			'value' => $normalised,
			'code'  => '',
		);
	}

	/**
	 * The value of a field given as a typed value (a tool call, a bulk edit): null is "not set", a switch is a real boolean, every other field is a text; anything
	 * else is refused. The word UNSET_WORD is not a way to unset here (a text that is that word is refused as an invalid value), so a typed caller has one way only.
	 *
	 * @param string                  $field      A field of the SEO document (MetaSchema::FIELDS).
	 * @param mixed                   $value      The value.
	 * @param array<array-key, mixed> $additional The variable names of the registered ACF mappings that a template text may also use (see MetaSchema::validate()); none by default.
	 * @return array{ok: bool, value: string|bool|null, code: string}
	 */
	public static function from_typed( string $field, mixed $value, array $additional = array() ): array {
		if ( null === $value ) {
			return in_array( $field, MetaSchema::FIELDS, true ) ? array(
				'ok'    => true,
				'value' => null,
				'code'  => '',
			) : self::refused( Code::UNSUPPORTED_FIELD );
		}

		if ( in_array( $field, MetaSchema::BOOL_FIELDS, true ) ) {
			return is_bool( $value ) ? self::parse( $field, $value ? 'true' : 'false' ) : self::refused( Code::INVALID_VALUE );
		}

		if ( ! is_string( $value ) || self::UNSET_WORD === $value ) {
			return self::refused( Code::INVALID_VALUE );
		}

		return self::parse( $field, $value, $additional );
	}

	/**
	 * The text of a stored value for a cell: a switch as "true" or "false", a text as it is, a field that is not set as the empty text.
	 *
	 * @param mixed $value A stored value.
	 */
	public static function to_text( mixed $value ): string {
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}

		return is_string( $value ) ? $value : '';
	}

	/**
	 * A refusal.
	 *
	 * @param string $code A Code word.
	 * @return array{ok: bool, value: string|bool|null, code: string}
	 */
	private static function refused( string $code ): array {
		return array(
			'ok'    => false,
			'value' => null,
			'code'  => $code,
		);
	}
}
