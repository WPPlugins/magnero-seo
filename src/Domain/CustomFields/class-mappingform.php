<?php
/**
 * Reads the rows a browser form posts for the field mappings.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\CustomFields;

/**
 * The one translation between the rows of the mapping form (alias, field key, type and the checked post types of each row) and the list that MappingSet::from_list()
 * takes. A row that names no alias, no field and no content type is an empty row of the form (and the way a row is deleted): it is not a mapping and is left out, whatever
 * its type select says (an empty row of a form still shows a type: it is a default, not a choice). Nothing else is guessed:
 * only the blanks around a text are removed, a row that is not an array, a field that is not a text and every key the shape does not know are handed back as they were
 * posted, so that the validation refuses them as a whole and no row is half read. Pure.
 */
final class MappingForm {

	private const TEXT_FIELDS = array( 'alias', 'key', 'type' );

	/**
	 * The most rows (blank ones included) a form may post: one more than the list takes, which is room for the list and one empty row to fill, so that a form that posts more is refused as a whole and the work stays
	 * bounded by what was SUBMITTED, not by what is kept.
	 */
	public const MAX_ROWS = Limits::MAX_MAPPINGS + 1;

	/**
	 * Turns the posted rows into the list of mappings the validation takes. More submitted rows than MAX_ROWS (counted before any is looked at, blank rows included) hand the whole value back as it was posted,
	 * which the validation refuses as a whole.
	 *
	 * @param mixed $posted The posted value of the mappings.
	 */
	public static function coerce( mixed $posted ): mixed {
		if ( ! is_array( $posted ) || count( $posted ) > self::MAX_ROWS ) {
			return $posted;
		}

		$list = array();

		foreach ( $posted as $row ) {
			if ( ! is_array( $row ) ) {
				return $posted;
			}

			$row = self::row( $row );

			if ( null !== $row ) {
				$list[] = $row;
			}
		}

		return $list;
	}

	/**
	 * One row, or null for a blank row.
	 *
	 * @param array<array-key, mixed> $row Posted row.
	 * @return array<array-key, mixed>|null
	 */
	private static function row( array $row ): ?array {
		// A row has four fields; one with more is handed back untouched (it is not blank and the shape of a mapping refuses it) and is not walked.
		if ( count( $row ) > count( self::TEXT_FIELDS ) + 1 ) {
			return $row;
		}

		$blank = true;

		foreach ( $row as $name => $value ) {
			if ( in_array( $name, self::TEXT_FIELDS, true ) && is_string( $value ) ) {
				$value        = trim( $value );
				$row[ $name ] = $value;

				// The type of a row that names nothing else is the default of its select, not a choice.
				if ( '' !== $value && 'type' !== $name ) {
					$blank = false;
				}

				continue;
			}

			if ( 'post_types' === $name && is_array( $value ) && count( $value ) <= Limits::MAX_POST_TYPES ) {
				$kept = array_values( array_filter( $value, static fn ( mixed $item ): bool => ! is_string( $item ) || '' !== trim( $item ) ) );

				$row[ $name ] = array_map( static fn ( mixed $item ): mixed => is_string( $item ) ? trim( $item ) : $item, $kept );

				if ( array() !== $kept ) {
					$blank = false;
				}

				continue;
			}

			if ( null !== $value && '' !== $value && array() !== $value ) {
				$blank = false;
			}
		}

		return $blank ? null : $row;
	}
}
