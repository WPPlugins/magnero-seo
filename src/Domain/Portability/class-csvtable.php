<?php
/**
 * The CSV file as a table of SEO edits: the columns it may have, the reading of its rows one by one, and the rows of an export.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Portability;

use MagneroSEO\Domain\MetaSchema;

/**
 * The format of the file (MIG09), version "1" of the columns, all of it in the header row, in any order:
 *
 *  - object_type ("post" or "term"), object_id (a positive whole number) and, for a term, taxonomy: the stable identity of the object. They are required (object_type
 *    and object_id; taxonomy when the file has a term row). An object is named by its ID, never by a title, an address, a path or a name that could be
 *    ambiguous, and no file path and no remote address is ever a value.
 *  - object_title and url: information for the person who edits the file (an export fills them in). They are IGNORED on import and are never written anywhere.
 *  - any of the fields of the SEO document (MetaSchema::FIELDS: title, description, canonical, noindex, nofollow, the social fields, the schema choices and the
 *    robots fields). A column that is none of these is not accepted: the file is refused, naming the column, and nothing is guessed.
 *
 * A cell of a field: EMPTY leaves the field as it is; the word {unset} (exactly) unsets it; anything else is the value (FieldValues). Spaces around a cell are not
 * part of it. A cell that a spreadsheet could read as a formula is protected by one apostrophe on export and unprotected on import (Csv): the exact inverse.
 *
 * Reading is row by row: a row that is wrong (the wrong number of cells, an object that is not named exactly, a value the schema refuses, a cell over the
 * limit, an object named twice) is reported with its line number and a fixed word, and is NOT in the result. The other rows are. Nothing in a bad row is
 * coerced and nothing of it is kept. At most MAX_ERRORS rows are described (the count of the rest is returned). Whether an object exists, whether the person may
 * edit it and what it holds now is asked LATER, at the time of the preview, for each object.
 */
final class CsvTable {

	public const COL_TYPE     = 'object_type';
	public const COL_ID       = 'object_id';
	public const COL_TAXONOMY = 'taxonomy';
	public const COL_TITLE    = 'object_title';
	public const COL_URL      = 'url';

	/**
	 * The columns that name the object, and the ones that are only information.
	 */
	public const IDENTITY = array( self::COL_TYPE, self::COL_ID, self::COL_TAXONOMY );
	public const INFO     = array( self::COL_TITLE, self::COL_URL );

	/**
	 * The most rows (and file issues) that are described one by one.
	 */
	public const MAX_ERRORS = 200;

	/**
	 * The header of an export.
	 *
	 * @return list<string>
	 */
	public static function header(): array {
		return array_merge( self::IDENTITY, self::INFO, MetaSchema::FIELDS );
	}

	/**
	 * One row of an export: the identity, the information, and the value of every field of the document (a switch as "true" or "false", a text as it is, a field
	 * that is not set as an empty cell). Every cell that is not a fixed word is protected against being read as a formula.
	 *
	 * @param string                     $type     "post" or "term".
	 * @param int                        $id       The object ID.
	 * @param string                     $taxonomy The taxonomy of a term, empty for a post.
	 * @param string                     $title    The title of the object (information).
	 * @param string                     $url      The address of the object (information), empty for none.
	 * @param array<string, string|bool> $doc      The stored document, only the fields that are set.
	 * @return list<string>
	 */
	public static function export_row( string $type, int $id, string $taxonomy, string $title, string $url, array $doc ): array {
		$row = array(
			Csv::escape( $type ),
			(string) $id,
			Csv::escape( $taxonomy ),
			Csv::escape( $title ),
			Csv::escape( $url ),
		);

		foreach ( MetaSchema::FIELDS as $field ) {
			$row[] = Csv::escape( FieldValues::to_text( $doc[ $field ] ?? null ) );
		}

		return $row;
	}

	/**
	 * Reads a file.
	 *
	 * The text of a template field may use the variables of the registered ACF mappings that the caller names (the registry of the site): a name that is not
	 * registered is the same refusal as any unknown variable. Which of the registered variables a row's own object may really use is judged again when the row is
	 * planned, against the type of that object; a variable of the registry is the widest this reading can know, because the type of an object is not in the file.
	 *
	 * @param string                  $bytes      The bytes of the file.
	 * @param array<array-key, mixed> $additional The variable names of the registered ACF mappings (see MetaSchema::validate()); none by default.
	 * @return array{ok: bool, code: string, columns: list<string>, ignored: list<string>, issues: list<array{column: string, code: string}>, rows: list<array{l: int, t: string, i: int, x: string, f: array<string, string|bool|null>}>, errors: list<array{l: int, c: string, f: string}>, error_count: int, total: int}
	 */
	public static function read( string $bytes, array $additional = array() ): array {
		$parsed = Csv::parse( $bytes );

		if ( ! $parsed['ok'] ) {
			return self::refused( $parsed['code'] );
		}

		$records = $parsed['records'];
		$header  = array_shift( $records );

		if ( null === $header ) {
			return self::refused( Code::UPLOAD_INVALID );
		}

		$columns = array();
		$issues  = array();

		foreach ( $header['cells'] as $name ) {
			$name = trim( $name, ' ' );

			if ( '' === $name || in_array( $name, $columns, true ) ) {
				$issues[] = array(
					'column' => substr( preg_replace( '/[^A-Za-z0-9_]+/', '', $name ) ?? '', 0, 40 ),
					'code'   => '' === $name ? 'empty_column' : 'duplicate_column',
				);

				continue;
			}

			if ( ! in_array( $name, self::IDENTITY, true ) && ! in_array( $name, self::INFO, true ) && ! in_array( $name, MetaSchema::FIELDS, true ) ) {
				$issues[] = array(
					'column' => substr( preg_replace( '/[^A-Za-z0-9_]+/', '', $name ) ?? '', 0, 40 ),
					'code'   => 'unknown_column',
				);

				continue;
			}

			$columns[] = $name;
		}

		if ( ! in_array( self::COL_TYPE, $columns, true ) || ! in_array( self::COL_ID, $columns, true ) ) {
			$issues[] = array(
				'column' => in_array( self::COL_TYPE, $columns, true ) ? self::COL_ID : self::COL_TYPE,
				'code'   => 'missing_column',
			);
		}

		if ( array() !== $issues ) {
			return array_replace(
				self::refused( Code::UPLOAD_INVALID ),
				array(
					'columns' => $columns,
					'issues'  => array_slice( $issues, 0, self::MAX_ERRORS ),
				)
			);
		}

		$fields  = array_values( array_intersect( $columns, MetaSchema::FIELDS ) );
		$ignored = array_values( array_intersect( $columns, self::INFO ) );
		$rows    = array();
		$errors  = array();
		$count   = 0;
		$seen    = array();

		foreach ( $records as $record ) {
			$result = self::row( $record['line'], $record['cells'], $header['cells'], $fields, $additional );

			if ( null === $result['row'] ) {
				++$count;

				if ( count( $errors ) < self::MAX_ERRORS ) {
					$errors[] = array(
						'l' => $record['line'],
						'c' => $result['code'],
						'f' => $result['field'],
					);
				}

				continue;
			}

			$key = $result['row']['t'] . ':' . $result['row']['x'] . ':' . $result['row']['i'];

			if ( isset( $seen[ $key ] ) ) {
				++$count;

				if ( count( $errors ) < self::MAX_ERRORS ) {
					$errors[] = array(
						'l' => $record['line'],
						'c' => Code::ROW_DUPLICATE,
						'f' => '',
					);
				}

				continue;
			}

			$seen[ $key ] = true;
			$rows[]       = $result['row'];
		}

		return array(
			'ok'          => true,
			'code'        => '',
			'columns'     => $columns,
			'ignored'     => $ignored,
			'issues'      => array(),
			'rows'        => $rows,
			'errors'      => $errors,
			'error_count' => $count,
			'total'       => count( $records ),
		);
	}

	/**
	 * One data row.
	 *
	 * @param int                     $line       The line the row starts on.
	 * @param array<int, string>      $cells      The cells of the row.
	 * @param array<int, string>      $header     The cells of the header row (their order is the order of the cells).
	 * @param array<int, string>      $fields     The field columns of the file.
	 * @param array<array-key, mixed> $additional The variable names of the registered ACF mappings (see MetaSchema::validate()).
	 * @return array{row: array{l: int, t: string, i: int, x: string, f: array<string, string|bool|null>}|null, code: string, field: string}
	 *
	 * @phpstan-param list<string> $cells
	 * @phpstan-param list<string> $header
	 * @phpstan-param list<string> $fields
	 */
	private static function row( int $line, array $cells, array $header, array $fields, array $additional ): array {
		if ( count( $cells ) !== count( $header ) ) {
			return self::bad( Code::INVALID_VALUE, '' );
		}

		$by = array();

		foreach ( $header as $position => $name ) {
			$cell = $cells[ $position ];

			if ( strlen( $cell ) > Capacity::CSV_CELL ) {
				return self::bad( Code::TOO_LONG, trim( $name, ' ' ) );
			}

			$by[ trim( $name, ' ' ) ] = trim( $cell, ' ' );
		}

		$type = $by[ self::COL_TYPE ] ?? '';

		if ( ! in_array( $type, array( Item::OBJECT_POST, Item::OBJECT_TERM ), true ) ) {
			return self::bad( Code::INVALID_VALUE, self::COL_TYPE );
		}

		$id = $by[ self::COL_ID ] ?? '';

		if ( 1 !== preg_match( '/^[1-9][0-9]{0,9}$/D', $id ) ) {
			return self::bad( Code::INVALID_VALUE, self::COL_ID );
		}

		$taxonomy = $by[ self::COL_TAXONOMY ] ?? '';

		if ( Item::OBJECT_TERM === $type ? 1 !== preg_match( '/^[a-z0-9_\-]{1,32}$/D', $taxonomy ) : '' !== $taxonomy ) {
			return self::bad( Code::INVALID_VALUE, self::COL_TAXONOMY );
		}

		$values = array();

		foreach ( $fields as $field ) {
			$cell = $by[ $field ] ?? '';

			if ( '' === $cell ) {
				continue;
			}

			$read = FieldValues::parse( $field, FieldValues::UNSET_WORD === $cell ? $cell : Csv::unescape( $cell ), $additional );

			if ( ! $read['ok'] ) {
				return self::bad( $read['code'], $field );
			}

			$values[ $field ] = $read['value'];
		}

		if ( array() === $values ) {
			return self::bad( Code::NO_CHANGE, '' );
		}

		return array(
			'row'   => array(
				'l' => $line,
				't' => $type,
				'i' => (int) $id,
				'x' => $taxonomy,
				'f' => $values,
			),
			'code'  => '',
			'field' => '',
		);
	}

	/**
	 * A row that is not used.
	 *
	 * @param string $code  A Code word.
	 * @param string $field The column the problem is in, empty for the row.
	 * @return array{row: null, code: string, field: string}
	 */
	private static function bad( string $code, string $field ): array {
		return array(
			'row'   => null,
			'code'  => $code,
			'field' => $field,
		);
	}

	/**
	 * A refusal of the file as a whole.
	 *
	 * @param string $code A Code word.
	 * @return array{ok: bool, code: string, columns: list<string>, ignored: list<string>, issues: list<array{column: string, code: string}>, rows: list<array{l: int, t: string, i: int, x: string, f: array<string, string|bool|null>}>, errors: list<array{l: int, c: string, f: string}>, error_count: int, total: int}
	 */
	private static function refused( string $code ): array {
		return array(
			'ok'          => false,
			'code'        => $code,
			'columns'     => array(),
			'ignored'     => array(),
			'issues'      => array(),
			'rows'        => array(),
			'errors'      => array(),
			'error_count' => 0,
			'total'       => 0,
		);
	}
}
