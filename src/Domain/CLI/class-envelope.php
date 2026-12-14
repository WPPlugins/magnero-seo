<?php
/**
 * The closed shapes an answer is shown in.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\CLI;

use MagneroSEO\Domain\Portability\Csv;

/**
 * The three shapes of one answer. All of them are built from the Answer alone (the site facts are given by the caller), so a format never adds a value another one lacks:
 *
 *  - document(): the one JSON document, with the same keys for every command (schema, version, command, status, code, message, exit, site, ids, progress, next, warnings,
 *    issues, data). No banner and no log line goes with it.
 *  - table(): the closed columns of the command and its rows, or, for a command with no rows, the four columns of the status.
 *  - csv(): the same rows as CSV by the shared codec of the product (Csv::escape for every cell that is not a fixed word, Csv::encode for the file), never a second algorithm.
 *  - line(): one sanitised line of diagnostics for the error stream.
 */
final class Envelope {

	public const SCHEMA  = 'magnero-seo-cli';
	public const VERSION = 1;

	/**
	 * The columns of the answer of a command that has no rows of its own.
	 */
	public const STATUS_COLUMNS = array( 'status', 'code', 'exit', 'message' );

	/**
	 * The one JSON document of an answer.
	 *
	 * @param Answer               $answer The answer.
	 * @param array<string, mixed> $site   The facts of the site the command ran on (the blog and whether the install is a network); only facts, never a claim of support.
	 * @return array<string, mixed>
	 */
	public static function document( Answer $answer, array $site ): array {
		$data = $answer->data;

		if ( null !== $answer->payload ) {
			$data['content'] = $answer->payload;
			$data['bytes']   = strlen( $answer->payload );
		}

		return array(
			'schema'   => self::SCHEMA,
			'version'  => self::VERSION,
			'command'  => $answer->command,
			'status'   => $answer->status,
			'code'     => $answer->code,
			'message'  => $answer->message,
			'exit'     => $answer->exit_code(),
			'site'     => $site,
			'ids'      => (object) $answer->ids,
			'progress' => (object) $answer->progress,
			'next'     => null === $answer->next ? null : (object) $answer->next,
			'warnings' => $answer->warnings,
			'issues'   => $answer->issues,
			'data'     => (object) $data,
		);
	}

	/**
	 * The columns and the rows of the table of an answer, every cell a text.
	 *
	 * @param Answer $answer The answer.
	 * @return array{columns: list<string>, rows: list<array<string, string>>}
	 */
	public static function table( Answer $answer ): array {
		if ( array() === $answer->columns || array() === $answer->rows ) {
			return array(
				'columns' => self::STATUS_COLUMNS,
				'rows'    => array(
					array(
						'status'  => $answer->status,
						'code'    => $answer->code,
						'exit'    => (string) $answer->exit_code(),
						'message' => $answer->message,
					),
				),
			);
		}

		$rows = array();

		foreach ( $answer->rows as $row ) {
			$cells = array();

			foreach ( $answer->columns as $column ) {
				$cells[ $column ] = self::cell( $row[ $column ] ?? null );
			}

			$rows[] = $cells;
		}

		return array(
			'columns' => $answer->columns,
			'rows'    => $rows,
		);
	}

	/**
	 * The CSV of the table of an answer (without the byte order mark, which is a mark of a file that is saved, not of a stream that is read).
	 *
	 * @param Answer $answer The answer.
	 */
	public static function csv( Answer $answer ): string {
		$table   = self::table( $answer );
		$records = array( $table['columns'] );

		foreach ( $table['rows'] as $row ) {
			$cells = array();

			foreach ( $table['columns'] as $column ) {
				$cells[] = Csv::escape( $row[ $column ] );
			}

			$records[] = $cells;
		}

		$bytes = Csv::encode( $records );

		return str_starts_with( $bytes, Csv::BOM ) ? substr( $bytes, strlen( Csv::BOM ) ) : $bytes;
	}

	/**
	 * One line for the error stream: the status, the code, the exit code and, when there is one, the cursor. Nothing but closed words and numbers and the fixed sentence.
	 *
	 * @param Answer $answer The answer.
	 */
	public static function line( Answer $answer ): string {
		$line = 'status=' . $answer->status . ' code=' . $answer->code . ' exit=' . $answer->exit_code();

		if ( null !== $answer->next ) {
			$parts = array();

			foreach ( $answer->next as $name => $value ) {
				if ( is_string( $name ) && ( is_int( $value ) || is_string( $value ) ) ) {
					$parts[] = $name . '=' . $value;
				}
			}

			if ( array() !== $parts ) {
				$line .= ' next=' . implode( ',', $parts );
			}
		}

		return Redactor::line( $line . ': ' . $answer->message, 500 );
	}

	/**
	 * A value as the text of a cell: a number or a text as it is, a flag as true or false, nothing as an empty text, a list of plain values joined with commas, anything else empty.
	 *
	 * @param mixed $value The value.
	 */
	private static function cell( mixed $value ): string {
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}

		if ( is_int( $value ) || is_float( $value ) ) {
			return (string) $value;
		}

		if ( is_string( $value ) ) {
			return Redactor::line( $value, 400 );
		}

		if ( is_array( $value ) && array_is_list( $value ) ) {
			$parts = array();

			foreach ( $value as $item ) {
				if ( is_scalar( $item ) ) {
					$parts[] = is_bool( $item ) ? ( $item ? 'true' : 'false' ) : Redactor::line( (string) $item, 100 );
				}
			}

			return implode( ',', $parts );
		}

		return '';
	}
}
