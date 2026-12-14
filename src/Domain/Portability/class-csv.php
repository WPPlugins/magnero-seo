<?php
/**
 * The CSV file as bytes: reading it into records, writing records into it, and the reversible protection of cells that a spreadsheet could read as a formula.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Portability;

/**
 * A small, strict, pure codec for the one CSV dialect of this module (RFC 4180 with the limits below):
 *
 *  - UTF-8 only. A file may begin with the byte order mark (it is ignored on reading and written on export, so that a spreadsheet opens Turkish text
 *    correctly). A file that is not valid UTF-8, or holds a NUL byte, is refused as a whole (UPLOAD_INVALID), never converted.
 *  - The delimiter is the comma, the quote is the double quote, a quote inside a quoted cell is written twice, a cell may hold commas, quotes and line breaks
 *    when it is quoted, and a line ends with CRLF, LF or CR. Empty lines are skipped. A quote that is not at the start of a cell is a plain character.
 *  - Bounds (Capacity): at most CSV_BYTES in all, at most CSV_ROWS data rows, at most CSV_COLUMNS columns, and a cell of at most CSV_CELL bytes (a longer cell is
 *    the error of its row, found by the reader of the table, never cut). A quote that is never closed refuses the file.
 *
 * FORMULA PROTECTION (documented, reversible, never silent corruption). A spreadsheet reads a cell that starts with "=", "+", "-", "@", a tab or a carriage
 * return as a formula. So on EXPORT every cell whose text matches ^'*[=+\-@\t\r] (any number of apostrophes, then one of those characters) gets ONE apostrophe in
 * front, and on IMPORT every cell that matches ^'+[=+\-@\t\r] loses exactly one apostrophe in front. The two are exact inverses of each other for every
 * text: a text that matches the first pattern is changed by the export into a text that matches the second, and the import gives the first one back; a text that
 * does not match the first pattern is not changed by the export and does not match the second. A text that begins with an apostrophe followed by something else
 * is never touched by either. The header is made of fixed words and is not escaped; every other cell is.
 */
final class Csv {

	/**
	 * The byte order mark of UTF-8.
	 */
	public const BOM = "\xEF\xBB\xBF";

	/**
	 * The text before the first character of a cell that needs the apostrophe, and that needs it undone.
	 */
	private const NEEDS_ESCAPE   = "/^'*[=+\\-@\\t\\r]/D";
	private const NEEDS_UNESCAPE = "/^'+[=+\\-@\\t\\r]/D";

	/**
	 * A cell as it is written: with the apostrophe in front of it when a spreadsheet could read it as a formula.
	 *
	 * @param string $cell The text of the cell.
	 */
	public static function escape( string $cell ): string {
		return 1 === preg_match( self::NEEDS_ESCAPE, $cell ) ? "'" . $cell : $cell;
	}

	/**
	 * The text a cell stands for: the exact inverse of escape().
	 *
	 * @param string $cell The cell as it was read.
	 */
	public static function unescape( string $cell ): string {
		return 1 === preg_match( self::NEEDS_UNESCAPE, $cell ) ? substr( $cell, 1 ) : $cell;
	}

	/**
	 * The records of a file, each with the line it starts on, or the reason the file as a whole is refused.
	 *
	 * @param string $bytes The bytes of the file.
	 * @return array{ok: bool, code: string, records: list<array{line: int, cells: list<string>}>}
	 */
	public static function parse( string $bytes ): array {
		if ( str_starts_with( $bytes, self::BOM ) ) {
			$bytes = substr( $bytes, 3 );
		}

		if ( strlen( $bytes ) > Capacity::CSV_BYTES ) {
			return self::refused( Code::UPLOAD_TOO_LARGE );
		}

		if ( '' === trim( $bytes ) || ! mb_check_encoding( $bytes, 'UTF-8' ) || str_contains( $bytes, "\0" ) ) {
			return self::refused( Code::UPLOAD_INVALID );
		}

		$records = self::records( $bytes );

		if ( null === $records ) {
			return self::refused( Code::UPLOAD_INVALID );
		}

		if ( count( $records ) > Capacity::CSV_ROWS + 1 ) {
			return self::refused( Code::UPLOAD_ROWS );
		}

		foreach ( $records as $record ) {
			if ( count( $record['cells'] ) > Capacity::CSV_COLUMNS ) {
				return self::refused( Code::UPLOAD_INVALID );
			}
		}

		return array(
			'ok'      => true,
			'code'    => '',
			'records' => $records,
		);
	}

	/**
	 * The bytes of a file: the byte order mark, then every record, each cell quoted when it needs to be, each line ended with CRLF. The cells are written as
	 * they are given: the caller escapes() the cells that are not fixed words.
	 *
	 * @param array<int, array<int, string>> $rows The records, the header first.
	 *
	 * @phpstan-param list<list<string>> $rows
	 */
	public static function encode( array $rows ): string {
		$out = self::BOM;

		foreach ( $rows as $cells ) {
			$line = array();

			foreach ( $cells as $cell ) {
				$line[] = 1 === preg_match( '/[",\r\n]/', $cell ) ? '"' . str_replace( '"', '""', $cell ) . '"' : $cell;
			}

			$out .= implode( ',', $line ) . "\r\n";
		}

		return $out;
	}

	/**
	 * The records of a text, null when a quote is never closed.
	 *
	 * @param string $bytes The text without its byte order mark.
	 * @return list<array{line: int, cells: list<string>}>|null
	 */
	private static function records( string $bytes ): ?array {
		$length   = strlen( $bytes );
		$records  = array();
		$cells    = array();
		$cell     = '';
		$quoted   = false;
		$started  = false;
		$any      = false;
		$line     = 1;
		$start    = 1;
		$position = 0;

		while ( $position < $length ) {
			$char = $bytes[ $position ];

			if ( $quoted ) {
				if ( '"' === $char ) {
					if ( $position + 1 < $length && '"' === $bytes[ $position + 1 ] ) {
						$cell     .= '"';
						$position += 2;

						continue;
					}

					$quoted = false;
					++$position;

					continue;
				}

				if ( "\n" === $char || ( "\r" === $char && ( $position + 1 >= $length || "\n" !== $bytes[ $position + 1 ] ) ) ) {
					++$line;
				}

				$cell .= $char;
				++$position;

				continue;
			}

			if ( '"' === $char && ! $started ) {
				$quoted  = true;
				$started = true;
				$any     = true;
				++$position;

				continue;
			}

			if ( ',' === $char ) {
				$cells[] = $cell;
				$cell    = '';
				$started = false;
				$any     = true;
				++$position;

				continue;
			}

			if ( "\r" === $char || "\n" === $char ) {
				if ( "\r" === $char && $position + 1 < $length && "\n" === $bytes[ $position + 1 ] ) {
					++$position;
				}

				++$position;

				if ( $any || '' !== $cell ) {
					$cells[]   = $cell;
					$records[] = array(
						'line'  => $start,
						'cells' => $cells,
					);
				}

				$cells   = array();
				$cell    = '';
				$started = false;
				$any     = false;
				++$line;
				$start = $line;

				continue;
			}

			$cell   .= $char;
			$started = true;
			$any     = true;
			++$position;
		}

		if ( $quoted ) {
			return null;
		}

		if ( $any || '' !== $cell ) {
			$cells[]   = $cell;
			$records[] = array(
				'line'  => $start,
				'cells' => $cells,
			);
		}

		return $records;
	}

	/**
	 * A refusal of the file as a whole.
	 *
	 * @param string $code A Code word.
	 * @return array{ok: bool, code: string, records: list<array{line: int, cells: list<string>}>}
	 */
	private static function refused( string $code ): array {
		return array(
			'ok'      => false,
			'code'    => $code,
			'records' => array(),
		);
	}
}
