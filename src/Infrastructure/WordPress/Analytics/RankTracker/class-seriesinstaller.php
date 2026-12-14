<?php
/**
 * Creates, verifies and repairs the rank series table of one site.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analytics\RankTracker;

use Closure;
use InvalidArgumentException;
use MagneroSEO\Domain\Migration\Checkpoint;
use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Infrastructure\WordPress\Redirects\SchemaDiff;
use MagneroSEO\Infrastructure\WordPress\Rows;
use MagneroSEO\Infrastructure\WordPress\Redirects\SchemaResult;
use MagneroSEO\Infrastructure\WordPress\Redirects\TableSpec;
use wpdb;

/**
 * The schema mechanism of the product (TableSpec declares, SchemaDiff compares what the database reports with the declaration, the marker is recorded only after a read-back that matches), applied to the one table of
 * the rank tracker with a marker of its own. It is the same discipline as SchemaInstaller of the redirect and 404 tables, and it shares nothing with it but the two value classes: the redirect schema version, marker
 * and tables are never touched, so a site can have either one without the other.
 *
 * How a call works: a marker that is newer than this build or not a version refuses the call before any table is looked at (nothing is created or altered); a missing table is created with CREATE TABLE IF NOT EXISTS;
 * the table is read back (SHOW FULL COLUMNS, SHOW INDEX) and compared; a missing column or index is added by its own ALTER TABLE; the table is read back again and only when no difference is left the marker is recorded.
 * No statement here inserts, updates, deletes or truncates, and no table is dropped. ensure() is the cheap form: a current marker is trusted and nothing is read from the database; anything else runs install().
 * It never throws.
 */
final class SeriesInstaller {

	/**
	 * Creates the installer.
	 *
	 * @param wpdb         $db           The database of the site (its prefix names the table).
	 * @param Closure|null $read_marker  function (): mixed, the raw stored marker (null for none); the option row (Rows::option()) when none is given.
	 * @param Closure|null $write_marker function ( string $value, string|null $expected ): mixed, stores the marker over what was read (null: nothing was stored); the compare and swap of Rows when none is given.
	 */
	public function __construct( private readonly wpdb $db, private readonly ?Closure $read_marker = null, private readonly ?Closure $write_marker = null ) {
	}

	/**
	 * An installer of the current site.
	 */
	public static function for_current_site(): self {
		global $wpdb;

		return new self( $wpdb );
	}

	/**
	 * Whether the table is there for use: a current marker is trusted (nothing is read), anything else runs install().
	 */
	public function ensure(): bool {
		if ( Checkpoint::STATE_CURRENT === $this->state() ) {
			return true;
		}

		return $this->install()->ok();
	}

	/**
	 * Creates and repairs what is missing, then records the version when everything reads back as declared.
	 */
	public function install(): SchemaResult {
		return $this->run( true );
	}

	/**
	 * Reads the table and the marker and reports; changes nothing.
	 */
	public function verify(): SchemaResult {
		return $this->run( false );
	}

	/**
	 * One pass.
	 *
	 * @param bool $repair Whether to create, repair and record.
	 */
	private function run( bool $repair ): SchemaResult {
		$state = $this->state();

		try {
			$table = SeriesTable::name( $this->db );
			$spec  = SeriesTable::spec();
		} catch ( InvalidArgumentException ) {
			return new SchemaResult( SchemaResult::REFUSED, $state, array(), array( 'names:invalid' ), array() );
		}

		if ( $repair && in_array( $state, array( Checkpoint::STATE_NEWER, Checkpoint::STATE_INVALID ), true ) ) {
			return new SchemaResult( SchemaResult::REFUSED, $state, array(), array( 'marker:' . $state ), array() );
		}

		$done = $this->table( $repair, $spec, $table );

		if ( array() !== $done['problems'] ) {
			return new SchemaResult( SchemaResult::INCOMPLETE, $state, $done['changes'], $done['problems'], $done['observations'] );
		}

		if ( Checkpoint::STATE_CURRENT === $state ) {
			return new SchemaResult( SchemaResult::VERIFIED, $state, $done['changes'], array(), $done['observations'] );
		}

		if ( ! $repair ) {
			return new SchemaResult( SchemaResult::INCOMPLETE, $state, $done['changes'], array( 'marker:' . $state ), $done['observations'] );
		}

		if ( ! $this->record( $state ) ) {
			return new SchemaResult( SchemaResult::MARKER_FAILED, $state, $done['changes'], array( 'marker:write_failed' ), $done['observations'] );
		}

		$done['changes'][] = 'marker:recorded';

		return new SchemaResult( SchemaResult::VERIFIED, $state, $done['changes'], array(), $done['observations'] );
	}

	/**
	 * Creates, repairs (when asked) and reads back the table.
	 *
	 * @param bool      $repair Whether to create and repair.
	 * @param TableSpec $spec   The declared shape.
	 * @param string    $table  The full table name.
	 * @return array{changes: list<string>, problems: list<string>, observations: list<string>}
	 */
	private function table( bool $repair, TableSpec $spec, string $table ): array {
		$changes      = array();
		$observations = array();

		if ( ! $this->exists( $table ) ) {
			if ( ! $repair ) {
				return $this->outcome( $changes, array( 'rank_series:table_missing' ), $observations );
			}

			try {
				$created = $this->execute( $spec->create_sql( $table, $this->db->get_charset_collate() ) );
			} catch ( InvalidArgumentException ) {
				$created = false;
			}

			if ( ! $created ) {
				return $this->outcome( $changes, array( 'rank_series:ddl_failed:table_created' ), $observations );
			}

			$changes[] = 'rank_series:table_created';
		}

		$diff = $this->diff( $spec, $table );

		if ( null === $diff ) {
			return $this->outcome( $changes, array( 'rank_series:inspect_failed' ), $observations );
		}

		if ( $repair && $diff->has_repairs() ) {
			foreach ( $diff->missing_columns as $name ) {
				$this->change( $this->execute( 'ALTER TABLE `' . $table . '` ADD COLUMN ' . $spec->column_sql( $name ) ), 'column_added:' . $name, $changes, $observations );
			}

			$diff = $this->diff( $spec, $table );

			if ( null === $diff ) {
				return $this->outcome( $changes, array( 'rank_series:inspect_failed' ), $observations );
			}

			foreach ( $diff->replace_indexes as $name ) {
				$this->change( $this->execute( 'ALTER TABLE `' . $table . '` DROP INDEX `' . $name . '`, ADD ' . $spec->index_sql( $name ) ), 'index_replaced:' . $name, $changes, $observations );
			}

			foreach ( $diff->missing_indexes as $name ) {
				$this->change( $this->execute( 'ALTER TABLE `' . $table . '` ADD ' . $spec->index_sql( $name ) ), 'index_added:' . $name, $changes, $observations );
			}

			$diff = $this->diff( $spec, $table );

			if ( null === $diff ) {
				return $this->outcome( $changes, array( 'rank_series:inspect_failed' ), $observations );
			}
		}

		foreach ( $diff->extra_columns as $name ) {
			$observations[] = 'rank_series:extra_column:' . $name;
		}

		foreach ( $diff->extra_indexes as $name ) {
			$observations[] = 'rank_series:extra_index:' . $name;
		}

		$problems = array();

		foreach ( array(
			'column_missing'  => $diff->missing_columns,
			'column_mismatch' => $diff->wrong_columns,
			'index_missing'   => $diff->missing_indexes,
			'index_mismatch'  => array_merge( $diff->replace_indexes, $diff->wrong_indexes ),
		) as $what => $names ) {
			foreach ( $names as $name ) {
				$problems[] = 'rank_series:' . $what . ':' . $name;
			}
		}

		return $this->outcome( $changes, $problems, $observations );
	}

	/**
	 * Records the outcome of one repair statement: a change when it ran, an observation when it did not (another run may have done it; the read-back decides).
	 *
	 * @param bool     $ran          Whether the statement succeeded.
	 * @param string   $what         "<change>:<name>".
	 * @param string[] $changes      Collected changes.
	 * @param string[] $observations Collected observations.
	 */
	private function change( bool $ran, string $what, array &$changes, array &$observations ): void {
		if ( $ran ) {
			$changes[] = 'rank_series:' . $what;

			return;
		}

		$observations[] = 'rank_series:ddl_failed:' . $what;
	}

	/**
	 * Shapes the outcome of the table.
	 *
	 * @param string[] $changes      Changes.
	 * @param string[] $problems     Problems.
	 * @param string[] $observations Observations.
	 * @return array{changes: list<string>, problems: list<string>, observations: list<string>}
	 */
	private function outcome( array $changes, array $problems, array $observations ): array {
		return array(
			'changes'      => array_values( $changes ),
			'problems'     => array_values( $problems ),
			'observations' => array_values( $observations ),
		);
	}

	/**
	 * Reads the table and compares it with its declaration; null when the database would not answer.
	 *
	 * @param TableSpec $spec  The declared shape.
	 * @param string    $table The full table name.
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
	 * Whether a base table of exactly this name exists (names compare without case, as the server does on a case-insensitive file system).
	 *
	 * @param string $table The full table name.
	 */
	private function exists( string $table ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Whether the table exists is a question for the database, not for a cache.
		$found = $this->db->get_var( $this->db->prepare( 'SHOW TABLES LIKE %s', $this->db->esc_like( $table ) ) );

		return is_string( $found ) && 0 === strcasecmp( $found, $table );
	}

	/**
	 * Runs one statement that this class built from the declaration; false when the database refused it.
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

	/**
	 * The raw stored marker, read from the row itself (null when there is none).
	 */
	private function raw(): ?string {
		$raw = null === $this->read_marker ? Rows::option( OwnedData::OPTION_RANK_SERIES_SCHEMA_VERSION ) : ( $this->read_marker )();

		return is_string( $raw ) ? $raw : null;
	}

	/**
	 * What the stored marker is (a Checkpoint state word).
	 */
	private function state(): string {
		return Checkpoint::inspect_data_version( $this->raw(), SeriesTable::SCHEMA_VERSION );
	}

	/**
	 * Records the marker the way the redirect schema marker is recorded: the unique option name decides who creates the row, and an older value is replaced only while it is still exactly what was read. A newer or
	 * unreadable marker is never written over. The marker is read back.
	 *
	 * @param string $state The state read at the start.
	 */
	private function record( string $state ): bool {
		if ( in_array( $state, array( Checkpoint::STATE_NEWER, Checkpoint::STATE_INVALID ), true ) ) {
			return false;
		}

		if ( Checkpoint::STATE_CURRENT !== $state ) {
			$raw   = $this->raw();
			$value = (string) SeriesTable::SCHEMA_VERSION;

			if ( null !== $this->write_marker ) {
				( $this->write_marker )( $value, $raw );
			} elseif ( null === $raw ) {
				Rows::insert_option( OwnedData::OPTION_RANK_SERIES_SCHEMA_VERSION, $value );
			} else {
				Rows::replace_option( OwnedData::OPTION_RANK_SERIES_SCHEMA_VERSION, $raw, $value );
			}
		}

		return Checkpoint::STATE_CURRENT === $this->state();
	}
}
