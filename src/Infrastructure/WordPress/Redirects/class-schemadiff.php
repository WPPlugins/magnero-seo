<?php
/**
 * Pure comparison of a real table (SHOW COLUMNS / SHOW INDEX rows) with its declared shape.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Redirects;

/**
 * What differs between the columns and indexes a database reported and what a TableSpec declares, and what an
 * installer may do about each difference. It reads no database: the rows are passed in, so the comparison is
 * exact and testable with the row shapes MariaDB and MySQL print.
 *
 * Columns are compared by type (lower case, no integer display width), nullability, default, auto increment and,
 * for the binary ASCII columns, collation. Indexes are compared by uniqueness, the ordered column list, the prefix
 * length of every key part (none is declared), the index type (BTREE) and visibility; an index counts when the
 * definition matches, whatever its name, so an equivalent index someone already created is never duplicated.
 * The primary key has no other name.
 *
 * What the difference allows:
 *  - a missing column is added; a missing index is added;
 *  - an index with the declared name but another definition is replaced when it is not unique (dropping and
 *    adding in one statement; no constraint is lost) and refused when it is unique or primary (replacing it
 *    could drop a constraint that rows rely on);
 *  - a column whose definition differs is never changed (a narrower type would cut stored values) and is reported;
 *  - columns and indexes the declaration does not know are reported and never dropped.
 *
 * Column order is not compared: a column added by a repair is appended, and the product addresses columns by
 * name.
 */
final class SchemaDiff {

	/**
	 * Builds a diff.
	 *
	 * @param string[] $missing_columns Declared columns the table lacks.
	 * @param string[] $wrong_columns   Declared columns present with another definition (never changed).
	 * @param string[] $missing_indexes Declared indexes with no equivalent index.
	 * @param string[] $replace_indexes Non-unique indexes of the declared name with another definition.
	 * @param string[] $wrong_indexes   Unique or primary indexes of the declared name with another definition.
	 * @param string[] $extra_columns   Columns the declaration does not know.
	 * @param string[] $extra_indexes   Indexes that are neither declared nor equivalent to a declared one.
	 */
	public function __construct(
		public readonly array $missing_columns,
		public readonly array $wrong_columns,
		public readonly array $missing_indexes,
		public readonly array $replace_indexes,
		public readonly array $wrong_indexes,
		public readonly array $extra_columns,
		public readonly array $extra_indexes
	) {
	}

	/**
	 * Whether the table is exactly what is declared. Extra columns and indexes do not make it unclean: they are
	 * reported, not removed.
	 */
	public function is_clean(): bool {
		return array() === $this->missing_columns
			&& array() === $this->wrong_columns
			&& array() === $this->missing_indexes
			&& array() === $this->replace_indexes
			&& array() === $this->wrong_indexes;
	}

	/**
	 * Whether anything is left that a repair may change (add a column or an index, replace a non-unique index).
	 */
	public function has_repairs(): bool {
		return array() !== $this->missing_columns || array() !== $this->missing_indexes || array() !== $this->replace_indexes;
	}

	/**
	 * Compares reported rows with a declaration.
	 *
	 * @param TableSpec                        $spec    Declared shape.
	 * @param list<array<string, string|null>> $columns Rows of SHOW FULL COLUMNS.
	 * @param list<array<string, string|null>> $indexes Rows of SHOW INDEX.
	 */
	public static function compare( TableSpec $spec, array $columns, array $indexes ): self {
		$actual_columns = array();

		foreach ( $columns as $row ) {
			$actual_columns[ strtolower( (string) ( $row['Field'] ?? '' ) ) ] = $row;
		}

		$missing_columns = array();
		$wrong_columns   = array();

		foreach ( $spec->columns() as $name => $declared ) {
			$row = $actual_columns[ strtolower( $name ) ] ?? null;

			if ( null === $row ) {
				$missing_columns[] = $name;
			} elseif ( ! self::column_matches( $declared, $row ) ) {
				$wrong_columns[] = $name;
			}
		}

		$extra_columns = array();
		$declared_keys = array_change_key_case( $spec->columns() );

		foreach ( $actual_columns as $key => $row ) {
			if ( ! isset( $declared_keys[ $key ] ) ) {
				$extra_columns[] = (string) $row['Field'];
			}
		}

		$actual_indexes = self::index_definitions( $indexes );
		$matched        = array();
		$missing        = array();
		$replace        = array();
		$wrong          = array();

		foreach ( $spec->indexes() as $name => $declared ) {
			$found = null;

			foreach ( $actual_indexes as $actual_name => $actual ) {
				// The primary key has no other name, and no other declared index is satisfied by it.
				$allowed = ( TableSpec::PRIMARY === $name ) === ( strtolower( TableSpec::PRIMARY ) === $actual_name );

				if ( $allowed && self::index_matches( $declared, $actual ) ) {
					$found = $actual_name;

					// The index of the declared name wins when two equivalent indexes exist.
					if ( strtolower( $name ) === $actual_name ) {
						break;
					}
				}
			}

			if ( null !== $found ) {
				$matched[ $found ] = true;

				continue;
			}

			$same_name = $actual_indexes[ strtolower( $name ) ] ?? null;

			if ( null === $same_name ) {
				$missing[] = $name;
			} elseif ( $same_name['unique'] ) {
				$matched[ strtolower( $name ) ] = true;
				$wrong[]                        = $name;
			} else {
				$matched[ strtolower( $name ) ] = true;
				$replace[]                      = $name;
			}
		}

		$extra_indexes = array();

		foreach ( $actual_indexes as $actual_name => $actual ) {
			if ( ! isset( $matched[ $actual_name ] ) ) {
				$extra_indexes[] = $actual['name'];
			}
		}

		return new self( $missing_columns, $wrong_columns, $missing, $replace, $wrong, $extra_columns, $extra_indexes );
	}

	/**
	 * Whether a reported column row is the declared column.
	 *
	 * @param array{type: string, null: bool, default: string|null, auto_increment: bool, ascii_bin: bool} $declared Declared column.
	 * @param array<string, string|null>                                                                   $row      One row of SHOW FULL COLUMNS.
	 */
	private static function column_matches( array $declared, array $row ): bool {
		if ( TableSpec::normalize_type( $declared['type'] ) !== TableSpec::normalize_type( (string) ( $row['Type'] ?? '' ) ) ) {
			return false;
		}

		if ( ( 'YES' === strtoupper( (string) ( $row['Null'] ?? '' ) ) ) !== $declared['null'] ) {
			return false;
		}

		if ( ( $row['Default'] ?? null ) !== $declared['default'] ) {
			return false;
		}

		// MariaDB prints "auto_increment"; no other extra (generated, on update) is part of a declared column.
		if ( strtolower( trim( (string) ( $row['Extra'] ?? '' ) ) ) !== ( $declared['auto_increment'] ? 'auto_increment' : '' ) ) {
			return false;
		}

		return ! $declared['ascii_bin'] || strtolower( (string) ( $row['Collation'] ?? '' ) ) === TableSpec::ASCII_COLLATION;
	}

	/**
	 * Groups SHOW INDEX rows into index definitions by lower case name, key parts in sequence order.
	 *
	 * @param list<array<string, string|null>> $rows Rows of SHOW INDEX.
	 * @return array<string, array{name: string, unique: bool, columns: list<string|null>, prefixes: list<int|null>, type: string, visible: bool}>
	 */
	private static function index_definitions( array $rows ): array {
		$parts = array();

		foreach ( $rows as $row ) {
			$name = (string) ( $row['Key_name'] ?? '' );
			$key  = strtolower( $name );

			if ( ! isset( $parts[ $key ] ) ) {
				$parts[ $key ] = array(
					'name'    => $name,
					'unique'  => '0' === (string) ( $row['Non_unique'] ?? '1' ),
					'type'    => strtoupper( (string) ( $row['Index_type'] ?? '' ) ),
					// MySQL 8 prints Visible (YES/NO); MariaDB 10.6 and later print Ignored (NO/YES).
					'visible' => 'NO' !== strtoupper( (string) ( $row['Visible'] ?? 'YES' ) ) && 'YES' !== strtoupper( (string) ( $row['Ignored'] ?? 'NO' ) ),
					'parts'   => array(),
				);
			}

			$parts[ $key ]['parts'][ (int) ( $row['Seq_in_index'] ?? 0 ) ] = array(
				isset( $row['Column_name'] ) ? (string) $row['Column_name'] : null,
				isset( $row['Sub_part'] ) ? (int) $row['Sub_part'] : null,
			);
		}

		$definitions = array();

		foreach ( $parts as $key => $index ) {
			ksort( $index['parts'] );

			$definitions[ $key ] = array(
				'name'     => $index['name'],
				'unique'   => $index['unique'],
				'columns'  => array_map( static fn ( array $part ): ?string => $part[0], array_values( $index['parts'] ) ),
				'prefixes' => array_map( static fn ( array $part ): ?int => $part[1], array_values( $index['parts'] ) ),
				'type'     => $index['type'],
				'visible'  => $index['visible'],
			);
		}

		return $definitions;
	}

	/**
	 * Whether a reported index has the declared definition.
	 *
	 * @param array{unique: bool, columns: list<string>, prefixes: list<int|null>}                                                 $declared Declared index.
	 * @param array{name: string, unique: bool, columns: list<string|null>, prefixes: list<int|null>, type: string, visible: bool} $actual   Reported index.
	 */
	private static function index_matches( array $declared, array $actual ): bool {
		if ( $declared['unique'] !== $actual['unique'] || 'BTREE' !== $actual['type'] || ! $actual['visible'] ) {
			return false;
		}

		if ( $declared['prefixes'] !== $actual['prefixes'] || count( $declared['columns'] ) !== count( $actual['columns'] ) ) {
			return false;
		}

		foreach ( $declared['columns'] as $position => $column ) {
			if ( null === $actual['columns'][ $position ] || strtolower( $column ) !== strtolower( $actual['columns'][ $position ] ) ) {
				return false;
			}
		}

		return true;
	}
}
