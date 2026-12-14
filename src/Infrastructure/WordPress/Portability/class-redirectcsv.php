<?php
/**
 * The redirect rules as a CSV file that is read: the bytes become canonical rule definitions and described row problems.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\Portability\Capacity;
use MagneroSEO\Domain\Portability\Code;
use MagneroSEO\Domain\Portability\Csv;
use MagneroSEO\Domain\Portability\RuleDefinition;
use MagneroSEO\Infrastructure\WordPress\Redirects\Management;
use MagneroSEO\Infrastructure\WordPress\Redirects\RuleRows;

/**
 * The adapter between the bytes of a redirect rule file and the rule definitions an operation journals. It adds nothing of its own to the rule: the bytes
 * are read by the one CSV codec (Csv::parse(): the byte order mark, UTF-8, the quotes, and the caps of Capacity on bytes, rows and columns), the cells of a row
 * become the rule input by RuleRows::fields() (the one place where the spreadsheet guard is taken off, once), the input is judged by Management::parse()
 * (the parser of every other transport), and the accepted rule becomes the canonical definition of RuleDefinition::of(). It reads no file, stream, option
 * or table and writes nothing; whether a rule already exists, repeats an earlier row, loops or chains is the business of RedirectPlanner, not of this class.
 *
 * The file as a whole. The first record is the header. It is refused as a whole (ok false, the code of the refusal, no rows) when the file is refused by Csv::parse()
 * (not UTF-8, a NUL byte, an unclosed quote, too many bytes, rows or columns), when it has no data row, or when the header has a column that is not one of
 * RuleRows::COLUMNS (compared byte for byte, an empty name included), names a column twice, or lacks "source" or "status". No column is guessed, renamed or ignored.
 * Columns other than those two are optional; a missing one is the default of a new rule, as in RuleRows::fields().
 *
 * A row. A row is left out and described, never repaired, when it has a different number of cells than the header, a cell longer than Capacity::CSV_CELL, or
 * input that Management::parse() refuses. The description is {line, column, code}: the line the record starts on, the column name of the rule field the refusal is
 * about (a fixed word of RuleRows::COLUMNS, or "" when it is about the row or the rule as a whole) and a fixed code word (Code::INVALID_VALUE for the width, Code::TOO_LONG
 * for a cell, the code of the Issue of the parser otherwise). No cell text, message or exception text is ever in it. At most MAX_ERRORS rows are described, the
 * first problem of each; error_count counts every row that was left out.
 *
 * ok is true for a file that was read, even when every row of it was left out: the caller decides what rows without a valid row mean.
 */
final class RedirectCsv {

	/**
	 * The most rows that are described; the rest is only counted.
	 */
	public const MAX_ERRORS = 200;

	/**
	 * The columns without which a rule file is not read.
	 */
	private const REQUIRED = array( 'source', 'status' );

	/**
	 * Reads the bytes of a rule file.
	 *
	 * @param string $bytes The bytes of the file.
	 * @return array{ok: bool, code: string, columns: list<string>, rows: list<array{line: int, definition: array<string, string|bool|int|null>}>, errors: list<array{line: int, column: string, code: string}>, error_count: int, total: int}
	 */
	public static function read( string $bytes ): array {
		$parsed = Csv::parse( $bytes );

		if ( true !== $parsed['ok'] ) {
			return self::refused( $parsed['code'], array() );
		}

		$records = $parsed['records'];
		$head    = array_shift( $records );

		if ( null === $head ) {
			return self::refused( Code::UPLOAD_INVALID, array() );
		}

		$header = self::header( $head['cells'] );

		if ( true !== $header['ok'] ) {
			return self::refused(
				Code::UPLOAD_INVALID,
				array(
					array(
						'line'   => $head['line'],
						'column' => $header['column'],
						'code'   => $header['code'],
					),
				)
			);
		}

		if ( array() === $records ) {
			return self::refused( Code::UPLOAD_INVALID, array() );
		}

		$columns = $head['cells'];
		$rows    = array();
		$errors  = array();
		$count   = 0;

		foreach ( $records as $record ) {
			$read = self::row( $columns, $record['cells'] );

			if ( null !== $read['definition'] ) {
				$rows[] = array(
					'line'       => $record['line'],
					'definition' => $read['definition'],
				);
				continue;
			}

			++$count;

			if ( count( $errors ) < self::MAX_ERRORS ) {
				$errors[] = array(
					'line'   => $record['line'],
					'column' => $read['column'],
					'code'   => $read['code'],
				);
			}
		}

		return array(
			'ok'          => true,
			'code'        => '',
			'columns'     => $columns,
			'rows'        => $rows,
			'errors'      => $errors,
			'error_count' => $count,
			'total'       => count( $records ),
		);
	}

	/**
	 * Judges the header: every name is a column of a rule, none repeats, and the required ones are there.
	 *
	 * @param array<int, string> $cells The cells of the first record.
	 * @return array{ok: bool, column: string, code: string}
	 *
	 * @phpstan-param list<string> $cells
	 */
	private static function header( array $cells ): array {
		$seen = array();

		foreach ( $cells as $name ) {
			if ( ! in_array( $name, RuleRows::COLUMNS, true ) ) {
				return array(
					'ok'     => false,
					'column' => '',
					'code'   => 'unknown_column',
				);
			}

			if ( isset( $seen[ $name ] ) ) {
				return array(
					'ok'     => false,
					'column' => $name,
					'code'   => 'duplicate_column',
				);
			}

			$seen[ $name ] = true;
		}

		foreach ( self::REQUIRED as $required ) {
			if ( ! isset( $seen[ $required ] ) ) {
				return array(
					'ok'     => false,
					'column' => $required,
					'code'   => 'required',
				);
			}
		}

		return array(
			'ok'     => true,
			'column' => '',
			'code'   => '',
		);
	}

	/**
	 * Reads one data record: the canonical definition of its rule, or the first reason it is left out.
	 *
	 * @param array<int, string> $columns The names of the header.
	 * @param array<int, string> $cells   The cells of the record.
	 * @return array{definition: array<string, string|bool|int|null>|null, column: string, code: string}
	 *
	 * @phpstan-param list<string> $columns
	 * @phpstan-param list<string> $cells
	 */
	private static function row( array $columns, array $cells ): array {
		if ( count( $cells ) !== count( $columns ) ) {
			return self::left_out( '', Code::INVALID_VALUE );
		}

		$input = array();

		foreach ( $columns as $index => $name ) {
			if ( strlen( $cells[ $index ] ) > Capacity::CSV_CELL ) {
				return self::left_out( $name, Code::TOO_LONG );
			}

			$input[ $name ] = $cells[ $index ];
		}

		$read = RuleRows::fields( $input );

		if ( array() !== $read['issues'] ) {
			return self::left_out( self::column( $read['issues'][0]->path ), $read['issues'][0]->code );
		}

		$parsed = Management::parse( $read['fields'] );

		if ( null === $parsed['rule'] || null === $parsed['schedule'] || array() !== $parsed['issues'] ) {
			$issue = $parsed['issues'][0] ?? null;

			return null === $issue ? self::left_out( '', Code::INVALID_VALUE ) : self::left_out( self::column( $issue->path ), $issue->code );
		}

		return array(
			'definition' => RuleDefinition::of( $parsed['rule'], $parsed['schedule'] ),
			'column'     => '',
			'code'       => '',
		);
	}

	/**
	 * The name of a rule column, or "" for a path that is none (the rule or its schedule as a whole).
	 *
	 * @param string $path The path of an issue.
	 */
	private static function column( string $path ): string {
		return in_array( $path, RuleRows::COLUMNS, true ) ? $path : '';
	}

	/**
	 * A record that is not used.
	 *
	 * @param string $column The column it is about, or "".
	 * @param string $code   The fixed code word.
	 * @return array{definition: null, column: string, code: string}
	 */
	private static function left_out( string $column, string $code ): array {
		return array(
			'definition' => null,
			'column'     => $column,
			'code'       => $code,
		);
	}

	/**
	 * A file that is refused as a whole.
	 *
	 * @param string                                               $code   The code word of the refusal.
	 * @param list<array{line: int, column: string, code: string}> $errors The description of the cause, when there is a line to point at.
	 * @return array{ok: bool, code: string, columns: list<string>, rows: list<array{line: int, definition: array<string, string|bool|int|null>}>, errors: list<array{line: int, column: string, code: string}>, error_count: int, total: int}
	 */
	private static function refused( string $code, array $errors ): array {
		return array(
			'ok'          => false,
			'code'        => $code,
			'columns'     => array(),
			'rows'        => array(),
			'errors'      => $errors,
			'error_count' => count( $errors ),
			'total'       => 0,
		);
	}
}
