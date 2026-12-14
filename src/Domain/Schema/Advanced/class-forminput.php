<?php
/**
 * Turns the posted fields of an HTML form into the input of an entry.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Schema\Advanced;

/**
 * The one translation between what a browser posts and what Entry::read() takes. A form cannot say "not given" or send a list: an empty field is an
 * empty text, an unchecked box is missing, a list of plain values is one text with a value on each line and the rows of a list of objects come with the
 * blank spare rows of the form. So this class, and only this class, does the following, and nothing else:
 *
 *  - an empty text, or one with white space only, is left out (the field is absent);
 *  - a checkbox is true when it was posted as "1", and left out otherwise;
 *  - a list of plain values posted as one text is split at the line ends, each line trimmed, the empty lines left out;
 *  - a row of a list of objects whose every field is empty is a spare row and is left out; the other rows are read the same way, and the list keeps the
 *    order of the rows;
 *  - an object whose every member is empty is left out.
 *
 * It never judges a value, repairs one, adds a default or drops a field it does not know: a name that the field table does not list stays in the input,
 * so the strict reader (FieldSet) refuses it with its own issue. Pure.
 */
final class FormInput {

	/**
	 * The input of one entry from its posted fields.
	 *
	 * @param array<array-key, mixed> $posted The posted fields of one entry: "type", "enabled" (a checkbox), "visibility", "id" and "fields".
	 * @return array<string, mixed> The input for Entry::read(): "type", "enabled", "visibility" when one was chosen, "id" when one was posted and "fields".
	 */
	public static function entry( array $posted ): array {
		$type  = is_string( $posted['type'] ?? null ) ? $posted['type'] : '';
		$input = array();

		if ( isset( $posted['id'] ) && is_string( $posted['id'] ) ) {
			$input['id'] = $posted['id'];
		}

		$input['type']    = $type;
		$input['enabled'] = isset( $posted['enabled'] ) && ( true === $posted['enabled'] || ( is_scalar( $posted['enabled'] ) && '1' === (string) $posted['enabled'] ) );

		if ( isset( $posted['visibility'] ) && is_string( $posted['visibility'] ) && '' !== $posted['visibility'] ) {
			$input['visibility'] = $posted['visibility'];
		}

		$input['fields'] = self::fields( Types::fields( $type ), $posted['fields'] ?? null );

		return $input;
	}

	/**
	 * The input of the fields of one level.
	 *
	 * @param list<array<string, mixed>> $specs  The field specs of the level.
	 * @param mixed                      $posted The posted fields of the level.
	 * @return array<array-key, mixed>
	 */
	public static function fields( array $specs, mixed $posted ): array {
		if ( ! is_array( $posted ) ) {
			return array();
		}

		$by_name = array();

		foreach ( $specs as $spec ) {
			$by_name[ (string) $spec['name'] ] = $spec;
		}

		$out = array();

		foreach ( $posted as $key => $value ) {
			$converted = is_string( $key ) && isset( $by_name[ $key ] ) ? self::convert( $by_name[ $key ], $value ) : $value;

			if ( null !== $converted ) {
				$out[ $key ] = $converted;
			}
		}

		return $out;
	}

	/**
	 * One posted value of a field, in the form the reader takes; null when the field is empty.
	 *
	 * @param array<string, mixed> $spec  The field spec.
	 * @param mixed                $value The posted value.
	 */
	private static function convert( array $spec, mixed $value ): mixed {
		$kind = (string) $spec['kind'];

		if ( 'list' === $kind ) {
			return self::items( (array) $spec['item'], $value );
		}

		if ( 'object' === $kind ) {
			$sub = self::fields( (array) $spec['fields'], $value );

			return array() === $sub ? null : $sub;
		}

		if ( 'bool' === $kind ) {
			return true === $value || ( is_string( $value ) && '1' === trim( $value ) ) ? true : null;
		}

		if ( is_string( $value ) ) {
			$text = trim( $value );

			return '' === $text ? null : $text;
		}

		return $value;
	}

	/**
	 * The input of a list.
	 *
	 * @param array<string, mixed> $item  The spec of one item.
	 * @param mixed                $value The posted value: one text of lines, or an array of rows.
	 * @return list<mixed>|null
	 */
	private static function items( array $item, mixed $value ): ?array {
		if ( 'object' !== $item['kind'] ) {
			$lines = is_string( $value ) ? preg_split( '/\R/u', $value ) : $value;

			if ( ! is_array( $lines ) ) {
				return is_string( $value ) && '' === $value ? null : array( $value );
			}

			$out = array();

			foreach ( $lines as $line ) {
				if ( is_string( $line ) ) {
					$line = trim( $line );

					if ( '' === $line ) {
						continue;
					}
				}

				$out[] = $line;
			}

			return array() === $out ? null : $out;
		}

		if ( ! is_array( $value ) ) {
			return null;
		}

		$rows = array();

		foreach ( $value as $row ) {
			$converted = self::fields( (array) $item['fields'], $row );

			if ( array() !== $converted ) {
				$rows[] = $converted;
			}
		}

		return array() === $rows ? null : $rows;
	}
}
