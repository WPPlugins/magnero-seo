<?php
/**
 * Creates, verifies and repairs the redirect and 404 tables of one site.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Redirects;

use InvalidArgumentException;
use MagneroSEO\Domain\Migration\Checkpoint;
use wpdb;

/**
 * Creates and repairs the redirect and 404 tables of one site, and records the schema version only after the
 * real tables were read back and match the declaration (Tables::specs()).
 *
 * How a call works:
 *  1. The version marker is read. A marker that is newer than this build or not a version refuses the call
 *     before any table is looked at: nothing is created, altered or written.
 *  2. A missing table is created with CREATE TABLE IF NOT EXISTS, from the declaration.
 *  3. Every table is then read back (SHOW FULL COLUMNS, SHOW INDEX) and compared with the declaration
 *     (SchemaDiff). The read-back, not the creation statement and not the marker, decides: a table that
 *     already exists may lack a column or an index, or carry another definition.
 *  4. A missing column is added and a missing index is added, each by its own ALTER TABLE; a non-unique index of
 *     the declared name with another definition is replaced; nothing else is changed (a column of another type
 *     and a unique or primary key of another definition are reported, see SchemaDiff). dbDelta() is not used: it
 *     adapts columns but proves neither the index set nor equality, which is exactly what is verified here.
 *  5. The tables are read back again. Only when no difference is left, the marker is recorded and read back.
 *
 * Running it again on a verified site reads the tables, finds no difference and writes nothing. Existing rows are
 * never touched: no statement here inserts, updates, deletes or truncates, and no table is dropped.
 *
 * Not covered by this class: it is not hooked into activation, an upgrade check or uninstall (a separate wiring
 * task), takes no lock (two concurrent runs both end in the declared schema: CREATE ... IF NOT EXISTS is
 * idempotent, a column or index another run already added makes the second ALTER fail and the read-back count
 * it as done, and the marker is created by one INSERT IGNORE), and does not run inside a transaction (MySQL and
 * MariaDB commit DDL implicitly). A multisite network is handled by running it once per blog with that blog
 * current, which makes wpdb::$prefix the blog prefix.
 */
final class SchemaInstaller {

	/**
	 * Builds an installer.
	 *
	 * @param wpdb               $db     Database object whose prefix names the tables (the global $wpdb for the current site).
	 * @param SchemaVersionStore $marker Version marker store.
	 */
	public function __construct( private readonly wpdb $db, private readonly SchemaVersionStore $marker ) {
	}

	/**
	 * An installer for the current site with the product's own marker.
	 */
	public static function for_current_site(): self {
		global $wpdb;

		return new self( $wpdb, new SchemaVersionStore() );
	}

	/**
	 * Creates and repairs what is missing, then records the version when everything reads back as declared.
	 */
	public function install(): SchemaResult {
		return $this->run( true );
	}

	/**
	 * Reads the tables and the marker and reports; changes nothing, not even under a newer marker.
	 */
	public function verify(): SchemaResult {
		return $this->run( false );
	}

	/**
	 * One install or verification pass.
	 *
	 * @param bool $repair Whether to create, repair and record.
	 */
	private function run( bool $repair ): SchemaResult {
		$state = $this->marker->state();

		try {
			$names = Tables::names( $this->db );
		} catch ( InvalidArgumentException ) {
			return new SchemaResult( SchemaResult::REFUSED, $state, array(), array( 'names:invalid' ), array() );
		}

		if ( $repair && in_array( $state, array( Checkpoint::STATE_NEWER, Checkpoint::STATE_INVALID ), true ) ) {
			return new SchemaResult( SchemaResult::REFUSED, $state, array(), array( 'marker:' . $state ), array() );
		}

		$changes      = array();
		$problems     = array();
		$observations = array();

		foreach ( Tables::specs() as $key => $spec ) {
			$done         = $this->table( $repair, $key, $spec, $names[ $key ] );
			$changes      = array_merge( $changes, $done['changes'] );
			$problems     = array_merge( $problems, $done['problems'] );
			$observations = array_merge( $observations, $done['observations'] );
		}

		if ( array() !== $problems ) {
			return new SchemaResult( SchemaResult::INCOMPLETE, $state, $changes, $problems, $observations );
		}

		if ( Checkpoint::STATE_CURRENT === $state ) {
			return new SchemaResult( SchemaResult::VERIFIED, $state, $changes, $problems, $observations );
		}

		if ( ! $repair ) {
			return new SchemaResult( SchemaResult::INCOMPLETE, $state, $changes, array( 'marker:' . $state ), $observations );
		}

		if ( ! $this->marker->record() ) {
			return new SchemaResult( SchemaResult::MARKER_FAILED, $state, $changes, array( 'marker:write_failed' ), $observations );
		}

		$changes[] = 'marker:recorded';

		return new SchemaResult( SchemaResult::VERIFIED, $state, $changes, $problems, $observations );
	}

	/**
	 * Creates, repairs (when asked) and reads back one table.
	 *
	 * @param bool      $repair Whether to create and repair.
	 * @param string    $key  Table key.
	 * @param TableSpec $spec   Declared shape.
	 * @param string    $table  Full table name.
	 * @return array{changes: list<string>, problems: list<string>, observations: list<string>}
	 */
	private function table( bool $repair, string $key, TableSpec $spec, string $table ): array {
		$changes      = array();
		$problems     = array();
		$observations = array();

		if ( ! $this->exists( $table ) ) {
			if ( ! $repair ) {
				return $this->outcome( $changes, array( $key . ':table_missing' ), array() );
			}

			try {
				$created = $this->execute( $spec->create_sql( $table, $this->db->get_charset_collate() ) );
			} catch ( InvalidArgumentException ) {
				$created = false;
			}

			if ( ! $created ) {
				return $this->outcome( $changes, array( $key . ':ddl_failed:table_created' ), array() );
			}

			$changes[] = $key . ':table_created';
		}

		$diff = $this->diff( $spec, $table );

		if ( null === $diff ) {
			return $this->outcome( $changes, array( $key . ':inspect_failed' ), array() );
		}

		if ( $repair && $diff->has_repairs() ) {
			// Columns first: a new key may be built over a column that was missing. The primary key of a counter
			// column goes into the same statement, because MySQL only accepts an AUTO_INCREMENT column as a key.
			foreach ( $diff->missing_columns as $name ) {
				$sql = 'ALTER TABLE `' . $table . '` ADD COLUMN ' . $spec->column_sql( $name );

				if ( $spec->columns()[ $name ]['auto_increment'] && in_array( TableSpec::PRIMARY, $diff->missing_indexes, true ) ) {
					$sql .= ', ADD ' . $spec->index_sql( TableSpec::PRIMARY );
				}

				$this->change( $this->execute( $sql ), $key . ':column_added:' . $name, $changes, $observations );
			}

			$diff = $this->diff( $spec, $table );

			if ( null === $diff ) {
				return $this->outcome( $changes, array( $key . ':inspect_failed' ), $observations );
			}

			foreach ( $diff->replace_indexes as $name ) {
				$sql = 'ALTER TABLE `' . $table . '` DROP INDEX `' . $name . '`, ADD ' . $spec->index_sql( $name );

				$this->change( $this->execute( $sql ), $key . ':index_replaced:' . $name, $changes, $observations );
			}

			foreach ( $diff->missing_indexes as $name ) {
				$sql = 'ALTER TABLE `' . $table . '` ADD ' . $spec->index_sql( $name );

				$this->change( $this->execute( $sql ), $key . ':index_added:' . $name, $changes, $observations );
			}

			$diff = $this->diff( $spec, $table );

			if ( null === $diff ) {
				return $this->outcome( $changes, array( $key . ':inspect_failed' ), $observations );
			}
		}

		foreach ( $diff->extra_columns as $name ) {
			$observations[] = $key . ':extra_column:' . $name;
		}

		foreach ( $diff->extra_indexes as $name ) {
			$observations[] = $key . ':extra_index:' . $name;
		}

		$leftover = array(
			'column_missing'  => $diff->missing_columns,
			'column_mismatch' => $diff->wrong_columns,
			'index_missing'   => $diff->missing_indexes,
			'index_mismatch'  => array_merge( $diff->replace_indexes, $diff->wrong_indexes ),
		);

		foreach ( $leftover as $what => $names ) {
			foreach ( $names as $name ) {
				$problems[] = $key . ':' . $what . ':' . $name;
			}
		}

		return $this->outcome( $changes, $problems, $observations );
	}

	/**
	 * Records the outcome of one repair statement: a change when it ran, an observation when it did not. A failed
	 * statement is not a problem by itself: another run may have added the column or index in the meantime, and the
	 * read-back that follows decides what is still missing.
	 *
	 * @param bool     $ran          Whether the statement succeeded.
	 * @param string   $what         "<table>:<change>:<name>".
	 * @param string[] $changes      Collected changes.
	 * @param string[] $observations Collected observations.
	 */
	private function change( bool $ran, string $what, array &$changes, array &$observations ): void {
		if ( $ran ) {
			$changes[] = $what;

			return;
		}

		$observations[] = preg_replace( '/^([^:]+):([a-z_]+):/', '$1:ddl_failed:$2:', $what ) ?? $what;
	}

	/**
	 * Shapes the outcome of one table.
	 *
	 * @param string[] $changes      Changes.
	 * @param string[] $problems     Problems.
	 * @param string[] $observations Observations.
	 * @return array{changes: list<string>, problems: list<string>, observations: list<string>}
	 */
	private function outcome( array $changes, array $problems, array $observations ): array {
		return array(
			'changes'      => $changes,
			'problems'     => $problems,
			'observations' => $observations,
		);
	}

	/**
	 * Reads one table and compares it with its declaration; null when the database would not answer.
	 *
	 * @param TableSpec $spec  Declared shape.
	 * @param string    $table Full table name.
	 */
	private function diff( TableSpec $spec, string $table ): ?SchemaDiff {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The live column list of the table is what is verified; a cached copy would hide a missing column.
		$columns = $this->text_rows( $this->db->get_results( $this->db->prepare( 'SHOW FULL COLUMNS FROM %i', $table ), ARRAY_A ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The live index list of the table is what is verified; a cached copy would hide a missing index.
		$indexes = $this->text_rows( $this->db->get_results( $this->db->prepare( 'SHOW INDEX FROM %i', $table ), ARRAY_A ) );

		if ( null === $columns || null === $indexes ) {
			return null;
		}

		return SchemaDiff::compare( $spec, $columns, $indexes );
	}

	/**
	 * Whether a base table of exactly this name exists (names compare without case, as the server does on a
	 * case-insensitive file system).
	 *
	 * @param string $table Full table name.
	 */
	private function exists( string $table ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Whether the table exists is a question for the database, not for a cache.
		$found = $this->db->get_var( $this->db->prepare( 'SHOW TABLES LIKE %s', $this->db->esc_like( $table ) ) );

		return is_string( $found ) && 0 === strcasecmp( $found, $table );
	}

	/**
	 * Runs one statement that this class built from a declaration; false when the database refused it.
	 *
	 * @param string $sql CREATE TABLE or ALTER TABLE statement.
	 */
	private function execute( string $sql ): bool {
		$previous = $this->db->suppress_errors( true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.NotPrepared -- Schema DDL cannot be prepared: the statement is assembled by TableSpec from validated identifiers and fixed type and default words only (no request or stored data reaches it).
		$result = $this->db->query( $sql );
		$failed = false === $result || '' !== $this->db->last_error;

		$this->db->suppress_errors( $previous );

		return ! $failed;
	}

	/**
	 * Turns a result set into rows of text (or null); null when the query failed or returned nothing.
	 *
	 * @param mixed $rows Result of wpdb::get_results() with ARRAY_A.
	 * @return list<array<string, string|null>>|null
	 */
	private function text_rows( mixed $rows ): ?array {
		if ( ! is_array( $rows ) || array() === $rows ) {
			return null;
		}

		$text = array();

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				return null;
			}

			$converted = array();

			foreach ( $row as $key => $value ) {
				$converted[ (string) $key ] = null === $value ? null : (string) $value;
			}

			$text[] = $converted;
		}

		return $text;
	}
}
