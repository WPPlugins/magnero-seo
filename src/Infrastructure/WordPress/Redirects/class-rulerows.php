<?php
/**
 * The redirect rule as one row of a CSV file: the columns, the cells of a rule, and the rule input a row makes.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Redirects;

use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\Portability\Csv;
use MagneroSEO\Infrastructure\WordPress\Localization\RedirectIssueMessages;

/**
 * What the CSV import and export of the redirect rules need and the file layer (the portability facade) does not know: which columns a rule has, how a rule
 * becomes the cells of a row, and how the cells of a row become the input that the management service judges. It reads and writes no file and no stream
 * (the facade owns the upload, the size caps, the preview, the journal and the encoding of a file), keeps nothing and calls no WordPress function.
 *
 * Columns: the fields of a rule input, in the order Management::FIELDS has them (source, target, status, match_type, query, query_mode, ignore_case,
 * enabled, starts_at, ends_at). The flags are written as 1 and 0, a schedule bound as the UTC text "Y-m-d H:i:s" (empty for none), the status as its number.
 * A column that a file does not have is the default of a new rule (enabled, case sensitive); a column that is not one of these is refused, never ignored.
 *
 * Spreadsheet safety: a cell that a spreadsheet would read as a formula (any number of apostrophes, then =, +, -, @, a tab or a carriage return) is written
 * with one more leading apostrophe, and exactly one apostrophe is taken off again when a row is read. Both steps are the exact inverse pair of the CSV codec
 * (Csv::escape() and Csv::unescape()), so a rule whose text begins with an apostrophe and a formula character (a regex source such as '=x) comes back as it
 * was written, and a cell is guarded once on the way out and unguarded once on the way in. The rule itself is judged by the same parser as every other
 * transport (Management::parse() through the service), so a row can never make a rule the form would refuse.
 */
final class RuleRows {

	/**
	 * The columns of a row, in order.
	 */
	public const COLUMNS = Management::FIELDS;

	/**
	 * The names of the columns.
	 *
	 * @return list<string>
	 */
	public static function header(): array {
		return self::COLUMNS;
	}

	/**
	 * The cells of a rule, in the order of the columns, guarded against formulas.
	 *
	 * @param array<string, mixed> $view A valid rule view of the management service.
	 * @return list<string>
	 */
	public static function cells( array $view ): array {
		$values = array(
			'source'      => (string) ( $view['source'] ?? '' ),
			'target'      => (string) ( $view['target'] ?? '' ),
			'status'      => (string) ( $view['status'] ?? '' ),
			'match_type'  => (string) ( $view['match_type'] ?? '' ),
			'query'       => (string) ( $view['query'] ?? '' ),
			'query_mode'  => (string) ( $view['query_mode'] ?? '' ),
			'ignore_case' => true === ( $view['ignore_case'] ?? false ) ? '1' : '0',
			'enabled'     => true === ( $view['enabled'] ?? false ) ? '1' : '0',
			'starts_at'   => (string) ( $view['starts_at'] ?? '' ),
			'ends_at'     => (string) ( $view['ends_at'] ?? '' ),
		);
		$cells  = array();

		foreach ( self::COLUMNS as $column ) {
			$cells[] = self::guard( $values[ $column ] );
		}

		return $cells;
	}

	/**
	 * The rule input a row makes, in the types the management service expects, and the issues of the row itself (an unknown column, a cell that is not a
	 * text). The row is an array of column name to cell. Nothing is judged about the rule here: that is the parser of the service.
	 *
	 * @param array<array-key, mixed> $row One row of a file, by column name.
	 * @return array{fields: array<array-key, mixed>, issues: list<Issue>}
	 */
	public static function fields( array $row ): array {
		$issues = array();
		$fields = array(
			'enabled'     => '1',
			'ignore_case' => '0',
		);

		foreach ( $row as $column => $cell ) {
			if ( ! is_string( $column ) || ! in_array( $column, self::COLUMNS, true ) ) {
				$issues[] = new Issue( (string) $column, 'unknown_column', __( 'Unknown redirect rule column.', 'magnero-seo' ) );
				continue;
			}

			if ( ! is_string( $cell ) ) {
				$issues[] = new Issue( $column, 'invalid_type', RedirectIssueMessages::text_cell( $column ) );
				continue;
			}

			$fields[ $column ] = self::unguard( $cell );
		}

		return array(
			'fields' => Management::coerce_form( $fields ),
			'issues' => $issues,
		);
	}

	/**
	 * A cell written so that a spreadsheet does not read it as a formula: one apostrophe in front of a cell that starts with any number of apostrophes and
	 * then =, +, -, @, a tab or a carriage return (Csv::escape()).
	 *
	 * @param string $cell The text.
	 */
	public static function guard( string $cell ): string {
		return Csv::escape( $cell );
	}

	/**
	 * A cell as it was before guard(): the exact inverse, one apostrophe off a cell that starts with one or more apostrophes and then one of the formula
	 * characters (Csv::unescape()). Call it once per cell, and never on a cell that Csv::unescape() already handled.
	 *
	 * @param string $cell The text.
	 */
	public static function unguard( string $cell ): string {
		return Csv::unescape( $cell );
	}
}
