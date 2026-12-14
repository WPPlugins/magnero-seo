<?php
/**
 * Declared shape of one custom table: columns, indexes and the SQL that creates or extends it.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Redirects;

use InvalidArgumentException;

/**
 * The declared shape of one custom table, as data. It carries what the table has to look like (every column
 * with its type, nullability, default, auto increment flag and, where it matters, a binary character set; every
 * index with its uniqueness, column order and prefix length) and builds the SQL from that same data, so the
 * statement that creates a table and the expectation it is verified against cannot drift apart.
 *
 * Column and index names are fixed identifiers of the product catalog (Tables); a name or a type that is not a
 * plain identifier is refused when the spec is built, which is what makes the SQL below safe to assemble from
 * strings. Nothing here reads or writes a database.
 *
 * Column types are written in SQL (for instance "BIGINT UNSIGNED"); the expectation compares their lower case
 * form without integer display widths, because MariaDB prints "bigint(20) unsigned" where MySQL 8 prints
 * "bigint unsigned".
 *
 * @phpstan-type Column array{type: string, null: bool, default: string|null, auto_increment: bool, ascii_bin: bool}
 * @phpstan-type Index array{unique: bool, columns: list<string>, prefixes: list<int|null>}
 */
final class TableSpec {

	/**
	 * The one index name of a primary key.
	 */
	public const PRIMARY = 'PRIMARY';

	/**
	 * The collation a binary-safe ASCII column (a hex hash, a fixed vocabulary) is declared with.
	 */
	public const ASCII_COLLATION = 'ascii_bin';

	/**
	 * Column definitions by name, in declaration order.
	 *
	 * @var array<string, Column>
	 */
	private array $columns = array();

	/**
	 * Index definitions by name, in declaration order.
	 *
	 * @var array<string, Index>
	 */
	private array $indexes = array();

	/**
	 * Builds a spec; use column(), primary(), unique() and key() to fill it.
	 *
	 * @param string $suffix The table name without the site prefix.
	 * @throws InvalidArgumentException When the suffix is not a plain identifier.
	 */
	public function __construct( private readonly string $suffix ) {
		self::identifier( $suffix );
	}

	/**
	 * The table name without the site prefix.
	 */
	public function suffix(): string {
		return $this->suffix;
	}

	/**
	 * Declares a column.
	 *
	 * @param string      $name           Column name.
	 * @param string      $type           SQL type, for instance "VARCHAR(255)" or "BIGINT UNSIGNED".
	 * @param bool        $nullable       Whether the column accepts NULL.
	 * @param string|null $default_text        Default value as plain text (a number or a word), or null for "no default"
	 *                                    (for a nullable column that means DEFAULT NULL).
	 * @param bool        $auto_increment Whether the column is an AUTO_INCREMENT counter.
	 * @param bool        $ascii_bin      Whether the column is declared CHARACTER SET ascii COLLATE ascii_bin.
	 * @throws InvalidArgumentException When a name, the type or the default is not what the SQL builder accepts.
	 */
	public function column( string $name, string $type, bool $nullable = false, ?string $default_text = null, bool $auto_increment = false, bool $ascii_bin = false ): self {
		self::identifier( $name );

		if ( isset( $this->columns[ $name ] ) || preg_match( '/^[A-Z]+(?:\([0-9]{1,4}\))?(?: UNSIGNED)?$/D', $type ) !== 1 ) {
			throw new InvalidArgumentException( 'Column is declared twice or has a type this builder does not accept.' );
		}

		if ( null !== $default_text && preg_match( '/^[A-Za-z0-9_]*$/D', $default_text ) !== 1 ) {
			throw new InvalidArgumentException( 'A column default is a plain word or number.' );
		}

		$this->columns[ $name ] = array(
			'type'           => $type,
			'null'           => $nullable,
			'default'        => $default_text,
			'auto_increment' => $auto_increment,
			'ascii_bin'      => $ascii_bin,
		);

		return $this;
	}

	/**
	 * Declares the primary key.
	 *
	 * @param string ...$columns Key columns in order.
	 */
	public function primary( string ...$columns ): self {
		return $this->index( self::PRIMARY, true, $columns, array_fill( 0, count( $columns ), null ) );
	}

	/**
	 * Declares a unique index over whole columns.
	 *
	 * @param string $name       Index name.
	 * @param string ...$columns Key columns in order.
	 */
	public function unique( string $name, string ...$columns ): self {
		return $this->index( $name, true, $columns, array_fill( 0, count( $columns ), null ) );
	}

	/**
	 * Declares a non-unique index over whole columns.
	 *
	 * @param string $name       Index name.
	 * @param string ...$columns Key columns in order.
	 */
	public function key( string $name, string ...$columns ): self {
		return $this->index( $name, false, $columns, array_fill( 0, count( $columns ), null ) );
	}

	/**
	 * Declares an index.
	 *
	 * @param string         $name     Index name.
	 * @param bool           $unique   Whether the index enforces uniqueness.
	 * @param string[]       $columns  Key columns in order.
	 * @param list<int|null> $prefixes Prefix length per column, null for the whole column.
	 * @throws InvalidArgumentException When the index names an undeclared column or is declared twice.
	 */
	private function index( string $name, bool $unique, array $columns, array $prefixes ): self {
		self::identifier( $name );

		if ( array() === $columns || isset( $this->indexes[ $name ] ) ) {
			throw new InvalidArgumentException( 'Index has no columns or is declared twice.' );
		}

		foreach ( $columns as $column ) {
			if ( ! isset( $this->columns[ $column ] ) ) {
				throw new InvalidArgumentException( 'Index names a column that is not declared.' );
			}
		}

		$this->indexes[ $name ] = array(
			'unique'   => $unique,
			'columns'  => $columns,
			'prefixes' => $prefixes,
		);

		return $this;
	}

	/**
	 * Declared columns by name.
	 *
	 * @return array<string, Column>
	 */
	public function columns(): array {
		return $this->columns;
	}

	/**
	 * Declared indexes by name.
	 *
	 * @return array<string, Index>
	 */
	public function indexes(): array {
		return $this->indexes;
	}

	/**
	 * The SQL type as the database reports it back: lower case, no integer display width.
	 *
	 * @param string $type A declared or reported column type.
	 */
	public static function normalize_type( string $type ): string {
		$type = strtolower( trim( (string) preg_replace( '/\s+/', ' ', $type ) ) );

		return (string) preg_replace( '/^(tinyint|smallint|mediumint|int|integer|bigint)\(\d+\)/', '$1', $type );
	}

	/**
	 * The column part of a statement: "`name` TYPE ... NULL/NOT NULL DEFAULT ... AUTO_INCREMENT".
	 *
	 * @param string $name Declared column name.
	 */
	public function column_sql( string $name ): string {
		$column = $this->columns[ $name ];
		$parts  = array( '`' . $name . '`', $column['type'] );

		if ( $column['ascii_bin'] ) {
			$parts[] = 'CHARACTER SET ascii COLLATE ' . self::ASCII_COLLATION;
		}

		$parts[] = $column['null'] ? 'NULL' : 'NOT NULL';

		if ( null !== $column['default'] ) {
			$parts[] = "DEFAULT '" . $column['default'] . "'";
		} elseif ( $column['null'] ) {
			$parts[] = 'DEFAULT NULL';
		}

		if ( $column['auto_increment'] ) {
			$parts[] = 'AUTO_INCREMENT';
		}

		return implode( ' ', $parts );
	}

	/**
	 * The index part of a statement: "PRIMARY KEY (`id`)", "UNIQUE KEY `n` (`a`, `b`)" or "KEY `n` (`a`)".
	 *
	 * @param string $name Declared index name.
	 */
	public function index_sql( string $name ): string {
		$index = $this->indexes[ $name ];
		$parts = array();

		foreach ( $index['columns'] as $position => $column ) {
			$prefix  = $index['prefixes'][ $position ];
			$parts[] = '`' . $column . '`' . ( null === $prefix ? '' : '(' . $prefix . ')' );
		}

		$list = '(' . implode( ', ', $parts ) . ')';

		if ( self::PRIMARY === $name ) {
			return 'PRIMARY KEY ' . $list;
		}

		return ( $index['unique'] ? 'UNIQUE KEY' : 'KEY' ) . ' `' . $name . '` ' . $list;
	}

	/**
	 * The statement that creates the table when it does not exist yet. The table name comes from Tables, which
	 * only builds names out of a validated prefix; the character set clause is the one WordPress reports for the
	 * site.
	 *
	 * @param string $table           Full table name.
	 * @param string $charset_collate The clause of wpdb::get_charset_collate(), possibly empty.
	 * @throws InvalidArgumentException When the table name or the clause is not one this builder accepts.
	 */
	public function create_sql( string $table, string $charset_collate ): string {
		self::identifier( $table, 64 );

		if ( preg_match( '/^(?:DEFAULT CHARACTER SET [a-z0-9_]+)?(?: COLLATE [a-z0-9_]+)?$/Di', $charset_collate ) !== 1 ) {
			throw new InvalidArgumentException( 'The character set clause is not one this builder accepts.' );
		}

		$lines = array();

		foreach ( array_keys( $this->columns ) as $name ) {
			$lines[] = $this->column_sql( $name );
		}

		foreach ( array_keys( $this->indexes ) as $name ) {
			$lines[] = $this->index_sql( $name );
		}

		return 'CREATE TABLE IF NOT EXISTS `' . $table . "` (\n" . implode( ",\n", $lines ) . "\n) " . $charset_collate;
	}

	/**
	 * Refuses anything that is not a plain SQL identifier (letters, digits, underscore).
	 *
	 * @param string $name Identifier.
	 * @param int    $max  Longest accepted length; MySQL limits table and column names to 64 characters.
	 * @throws InvalidArgumentException When the name is empty, too long or has another character.
	 */
	public static function identifier( string $name, int $max = 64 ): void {
		if ( preg_match( '/^[A-Za-z0-9_]+$/D', $name ) !== 1 || strlen( $name ) > $max ) {
			throw new InvalidArgumentException( 'Not a plain SQL identifier.' );
		}
	}
}
