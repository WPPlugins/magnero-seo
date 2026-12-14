<?php
/**
 * Data deletion on plugin uninstall.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress;

use Closure;
use InvalidArgumentException;
use MagneroSEO\Domain\Migration\Lock;
use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Domain\Retention;
use MagneroSEO\Infrastructure\WordPress\Redirects\TableSpec;
use Throwable;

/**
 * Deletes the product's data when the plugin is deleted, but only if the site owner asked for it.
 *
 * - Retention is the default. Only a current settings document with an exact true "delete_data_on_uninstall"
 *   opts in; a missing, damaged, unversioned or newer document never does.
 * - Deletion is driven by OwnedData::registry() and nothing else: full option names, the full meta key
 *   (matched on bytes, so a key that differs only in case is not ours), and the notice transients of the
 *   registered prefix followed by a user id of digits only. There is no generic "magneroseo_%" match, so similarly
 *   named data of other plugins is never touched.
 * - Single site only. On multisite nothing is deleted, no other blog and no network option is touched. The same
 *   holds for the custom tables: the one statement that removes them on uninstall runs only in this flow. On a
 *   network the tables of a site created after network activation can exist (Multisite\SiteLifecycle creates them), and
 *   this uninstall still refuses and leaves them in place; the only other place their names are dropped is core's own
 *   deletion of a site (the wpmu_drop_tables list, which SiteLifecycle only extends), not this class.
 * - It takes the migration lock and keeps it for the whole run: the lease is verified against the store
 *   before every single deletion (each meta row, each transient, each option) and again before the opt-in is
 *   deleted, so a run that lost its lease stops instead of deleting on. The lock is released after the opt-in
 *   is gone, and the register is checked once more.
 * - Nothing here is a wildcard delete. Meta rows are found by the exact key on bytes (a key that differs by
 *   a capital letter or a trailing space is not ours), double-checked in PHP, and deleted one by one by
 *   meta_id with the core API, which also clears that object's meta cache.
 * - The registered cron hooks (the cleanup of the 404 log, the queue tick and the analysis of one post) are unscheduled first, by exact hook
 *   name, WHETHER OR NOT the data is kept: a scheduled event is no data, and nothing may call back into a deleted plugin. CronHooks removes every
 *   event of a hook whatever its arguments (wp_unschedule_hook()) and reads the stored schedule back, because wp_next_scheduled() without
 *   arguments cannot show an event that has arguments. A hook that still has an event afterwards is reported as "cron:<hook>", the status is
 *   "failed" with the reason "cron_remains", and nothing else is touched (no row is deleted, retained data stays as it was). Only the events
 *   go: no job, option or meta row is deleted by this step. Deactivation clears the same hooks (Bootstrap::deactivate()).
 * - The registered tables (the redirect and 404 tables) are dropped next, by exact name: the current site's table
 *   prefix plus the registered entry, one "DROP TABLE IF EXISTS" per table, each after a lease check. There is no
 *   LIKE or prefix match anywhere: a table of a neighbour whose name merely starts the same way is never touched.
 *   Whether a drop worked is read from the database afterwards, not from the statement: a table that is still
 *   there (a refused statement, a database that cannot answer) stops the run before any other row is deleted, is
 *   reported as "table:<entry>" and keeps the opt-in and every other row, so running it again finishes the job.
 *   The schema version marker is an option of the register and is deleted with the options, after the tables.
 * - The settings option, which holds the opt-in, is deleted last and only when every other registered row
 *   (the lock aside, which this run still holds) is verified gone, notice transients of deleted users
 *   included. If anything fails the opt-in and the remaining rows stay, a report lists what is left, and
 *   running it again finishes the job; running it on a clean site changes nothing.
 *
 * Deactivation never reaches this class; it deletes nothing.
 */
final class Uninstaller {

	public const REJECTED = 'rejected';

	public const RETAINED = 'retained';

	public const CLEAN = 'clean';

	public const LOCKED = 'locked';

	public const DELETED = 'deleted';

	public const FAILED = 'failed';

	private const USERS_PER_PAGE = 100;

	private const ROWS_PER_PAGE = 100;

	/**
	 * The remover of scheduled events.
	 *
	 * @var CronHooks
	 */
	private readonly CronHooks $cron;

	/**
	 * Builds the service. WordPress' uninstall flow passes nothing; only a test hands in the two answers it
	 * cannot get from a WordPress that is not there.
	 *
	 * @param Closure|null $multisite Answers whether this is a multisite install, is_multisite() when null.
	 * @param Closure|null $settings  Answers the raw stored settings value, get_option() of the settings option when null.
	 */
	public function __construct( private readonly ?Closure $multisite = null, private readonly ?Closure $settings = null ) {
		$this->cron = new CronHooks();
	}

	/**
	 * Runs the uninstall: deletes the registered data when the site owner opted in.
	 *
	 * @return array{status: string, reason: string, remaining: string[]}
	 */
	public function run(): array {
		if ( null === $this->multisite ? is_multisite() : (bool) ( $this->multisite )() ) {
			return $this->result( self::REJECTED, 'multisite_unsupported', array() );
		}

		if ( OwnedData::unsupported_categories() !== array() ) {
			// The register lists something this class cannot delete: stop instead of leaving it behind unnoticed.
			return $this->result( self::FAILED, 'unsupported_category', $this->remaining() );
		}

		// Scheduled events are no data: they go whether or not the data stays, before anything else is decided or touched.
		if ( array() !== $this->clear_cron_events() ) {
			return $this->result( self::FAILED, 'cron_remains', $this->remaining() );
		}

		if ( ! Retention::delete_on_uninstall( null === $this->settings ? get_option( OwnedData::OPTION_SETTINGS, null ) : ( $this->settings )() ) ) {
			$remaining = $this->remaining();

			return $this->result( array() === $remaining ? self::CLEAN : self::RETAINED, '', $remaining );
		}

		try {
			$owner = bin2hex( random_bytes( 16 ) );
		} catch ( Throwable ) {
			return $this->result( self::FAILED, 'no_owner', $this->remaining() );
		}

		$lock = new Lock( new OptionLockStore(), $owner );

		if ( ! $lock->acquire( time() ) ) {
			return $this->result( self::LOCKED, 'migration_running', $this->remaining() );
		}

		$failure = null;

		try {
			$failure = $this->delete_data( $lock );

			// Everything but the opt-in and the lock this run holds must be gone before the opt-in is touched.
			if ( null === $failure && $this->remaining( array( OwnedData::OPTION_SETTINGS, OwnedData::OPTION_MIGRATION_LOCK ) ) !== array() ) {
				$failure = 'rows_remain';
			}

			if ( null === $failure ) {
				if ( $lock->owns( time() ) ) {
					delete_option( OwnedData::OPTION_SETTINGS );
				} else {
					$failure = 'lock_lost';
				}
			}
		} catch ( Throwable ) {
			$failure = 'exception';
		}

		// The lock row is registered data too: it goes last, and only if it is still this run's own value.
		$lock->release();

		$remaining = $this->remaining();

		if ( null !== $failure ) {
			return $this->result( self::FAILED, $failure, $remaining );
		}

		return array() === $remaining ? $this->result( self::DELETED, '', array() ) : $this->result( self::FAILED, 'rows_remain', $remaining );
	}

	/**
	 * Everything of the register except the two options this run still needs: the lock it holds and the
	 * settings option that holds the opt-in. The tables go first and the run goes on only when none is left, so a
	 * refused drop changes nothing else; the schema marker is an option and goes with the options, after its
	 * tables. Returns a failure reason when the lease is lost on the way.
	 *
	 * @param Lock $lock The migration lock this run holds.
	 */
	private function delete_data( Lock $lock ): ?string {
		$failure = $this->delete_tables( $lock );

		if ( null !== $failure ) {
			return $failure;
		}

		if ( $this->remaining_tables() !== array() ) {
			return 'rows_remain';
		}

		$registry = OwnedData::registry();

		foreach ( array(
			'post' => $registry['post_meta'],
			'term' => $registry['term_meta'],
		) as $type => $keys ) {
			foreach ( $keys as $key ) {
				$failure = $this->delete_meta_rows( $lock, $type, $key );

				if ( null !== $failure ) {
					return $failure;
				}
			}
		}

		foreach ( $registry['user_transients'] as $prefix ) {
			$failure = $this->delete_user_transients( $lock, $prefix );

			if ( null !== $failure ) {
				return $failure;
			}
		}

		foreach ( $registry['site_transients'] as $base ) {
			$failure = $this->delete_site_transients( $lock, $base );

			if ( null !== $failure ) {
				return $failure;
			}
		}

		foreach ( $registry['options'] as $name ) {
			if ( OwnedData::OPTION_SETTINGS === $name || OwnedData::OPTION_MIGRATION_LOCK === $name ) {
				continue;
			}

			if ( ! $lock->owns( time() ) ) {
				return 'lock_lost';
			}

			delete_option( $name );
		}

		return null;
	}

	/**
	 * Every row of this exact meta key, whatever its owner, by meta_id: the rows are matched on bytes by the
	 * query, checked again here, and each is deleted with the core API (by its meta_id, which also clears the
	 * owner's meta cache) only after the lease was verified for that very deletion. A row whose key is not
	 * byte for byte the registered one is never deleted, whatever the database said.
	 *
	 * @param Lock   $lock The migration lock this run holds.
	 * @param string $type Object type: post or term.
	 * @param string $key  Registered meta key.
	 */
	private function delete_meta_rows( Lock $lock, string $type, string $key ): ?string {
		$after = 0;

		do {
			$rows      = Rows::meta_rows( $type, $key, $after, self::ROWS_PER_PAGE );
			$row_count = count( $rows );

			foreach ( $rows as $row ) {
				$after = $row['meta_id'];

				if ( $row['meta_key'] !== $key ) {
					continue;
				}

				if ( ! $lock->owns( time() ) ) {
					return 'lock_lost';
				}

				delete_metadata_by_mid( $type, $row['meta_id'] );
			}
		} while ( self::ROWS_PER_PAGE === $row_count );

		return null;
	}

	/**
	 * The notice transients: of every user that exists (this also clears an external object cache) and, from the
	 * options table, of every user id that still has a row, deleted users included. Exact names only, each
	 * deletion after a lease check.
	 *
	 * @param Lock   $lock   The migration lock this run holds.
	 * @param string $prefix Registered notice transient prefix.
	 */
	private function delete_user_transients( Lock $lock, string $prefix ): ?string {
		$page = 1;

		do {
			$ids = get_users(
				array(
					'fields'  => 'ID',
					'number'  => self::USERS_PER_PAGE,
					'paged'   => $page,
					'orderby' => 'ID',
					'order'   => 'ASC',
				)
			);

			$id_count = count( $ids );

			foreach ( $ids as $id ) {
				if ( ! $lock->owns( time() ) ) {
					return 'lock_lost';
				}

				delete_transient( $prefix . (int) $id );
			}

			++$page;
		} while ( self::USERS_PER_PAGE === $id_count );

		foreach ( Rows::user_transient_names( $prefix ) as $name ) {
			if ( ! $lock->owns( time() ) ) {
				return 'lock_lost';
			}

			delete_option( $name );
		}

		return null;
	}

	/**
	 * The site transients of one registered base name (the caches of the update release and of the plan catalog): the exact base, and every stored row of the base and 12 lowercase hexadecimal characters (Rows::site_transient_names()).
	 * Exact names only, through the transient API, each deletion after a lease check.
	 *
	 * @param Lock   $lock The migration lock this run holds.
	 * @param string $base Registered base name.
	 */
	private function delete_site_transients( Lock $lock, string $base ): ?string {
		foreach ( array_unique( array_merge( array( $base ), Rows::site_transient_names( $base ) ) ) as $name ) {
			if ( ! $lock->owns( time() ) ) {
				return 'lock_lost';
			}

			delete_site_transient( $name );
		}

		return null;
	}

	/**
	 * Unschedules every event of every registered cron hook, with any arguments, and reads the stored schedule back (CronHooks). Nothing
	 * but the events is touched.
	 *
	 * @return array<string, string> The hooks that still have an event, with the reason; empty when every one is gone.
	 */
	private function clear_cron_events(): array {
		return $this->cron->clear( OwnedData::registry()['cron_events'] );
	}

	/**
	 * The registered cron hooks that still have a stored event, whatever its arguments.
	 *
	 * @return string[]
	 */
	private function remaining_cron_events(): array {
		return $this->cron->scheduled( OwnedData::registry()['cron_events'] );
	}

	/**
	 * The registered tables of the current site, dropped one by one by exact name. The statement is issued only
	 * after the lease was verified for that very table; whether it worked is not read from its result but from
	 * the database afterwards (remaining_tables()), so a refused statement shows up as a remaining table.
	 *
	 * @param Lock $lock The migration lock this run holds.
	 */
	private function delete_tables( Lock $lock ): ?string {
		global $wpdb;

		foreach ( OwnedData::registry()['tables'] as $entry ) {
			$table = $this->table_name( (string) $wpdb->prefix, $entry );

			if ( null === $table ) {
				return 'table_name_invalid';
			}

			if ( ! $lock->owns( time() ) ) {
				return 'lock_lost';
			}

			$previous = $wpdb->suppress_errors( true );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Uninstall of the product's own registered table: the name is the current site prefix plus a register entry (checked as a plain identifier) and goes through the identifier placeholder; no pattern is ever matched.
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );

			$wpdb->suppress_errors( $previous );
		}

		return null;
	}

	/**
	 * The full name of a registered table of the current site: the site's table prefix and the register entry,
	 * null when that is not a plain identifier (nothing is dropped or reported gone under such a name).
	 *
	 * @param string $prefix Table prefix of the current site.
	 * @param string $entry  Registered table entry.
	 */
	private function table_name( string $prefix, string $entry ): ?string {
		$name = $prefix . $entry;

		try {
			TableSpec::identifier( $name, 64 );
		} catch ( InvalidArgumentException ) {
			return null;
		}

		return $name;
	}

	/**
	 * The register entries of the tables that still exist on the current site. A name that cannot be checked (not a
	 * plain identifier, a database that cannot answer) is not reported gone.
	 *
	 * @return string[]
	 */
	private function remaining_tables(): array {
		global $wpdb;

		$entries = array();

		foreach ( OwnedData::registry()['tables'] as $entry ) {
			$table = $this->table_name( (string) $wpdb->prefix, $entry );

			if ( null === $table || $this->table_exists( $table ) ) {
				$entries[] = $entry;
			}
		}

		return $entries;
	}

	/**
	 * Whether a base table of exactly this name exists. Names compare without case, as the server does on a
	 * case-insensitive file system, and an answer that cannot be had counts as "still there": a table is only
	 * reported gone when the database said so without an error.
	 *
	 * @param string $table Full table name.
	 */
	private function table_exists( string $table ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Whether the table exists is a question for the database, not for a cache.
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );

		if ( is_string( $found ) ) {
			return 0 === strcasecmp( $found, $table );
		}

		return '' !== (string) $wpdb->last_error;
	}

	/**
	 * Registered rows that still exist, named by register entry (never by stored content).
	 *
	 * @param string[] $except_options Registered option names left out of the check.
	 * @return string[]
	 */
	private function remaining( array $except_options = array() ): array {
		global $wpdb;

		$registry  = OwnedData::registry();
		$remaining = array();

		foreach ( $registry['options'] as $name ) {
			if ( ! in_array( $name, $except_options, true ) && Rows::option_exists( $name ) ) {
				$remaining[] = 'option:' . $name;
			}
		}

		foreach ( $registry['post_meta'] as $key ) {
			if ( Rows::meta_exists( 'post', $key ) ) {
				$remaining[] = 'post_meta:' . $key;
			}
		}

		foreach ( $registry['term_meta'] as $key ) {
			if ( Rows::meta_exists( 'term', $key ) ) {
				$remaining[] = 'term_meta:' . $key;
			}
		}

		foreach ( $registry['user_transients'] as $prefix ) {
			if ( Rows::user_transient_names( $prefix ) !== array() ) {
				$remaining[] = 'user_transients:' . $prefix;
			}
		}

		foreach ( $registry['site_transients'] as $base ) {
			if ( Rows::site_transient_names( $base ) !== array() ) {
				$remaining[] = 'site_transients:' . $base;
			}
		}

		foreach ( $this->remaining_tables() as $entry ) {
			$remaining[] = 'table:' . $entry;
		}

		foreach ( $this->remaining_cron_events() as $hook ) {
			$remaining[] = 'cron:' . $hook;
		}

		return $remaining;
	}

	/**
	 * Builds the result array of a run.
	 *
	 * @param string   $status    One of the status constants.
	 * @param string   $reason    Machine readable reason, empty when there is none.
	 * @param string[] $remaining Registered rows that still exist.
	 * @return array{status: string, reason: string, remaining: string[]}
	 */
	private function result( string $status, string $reason, array $remaining ): array {
		return array(
			'status'    => $status,
			'reason'    => $reason,
			'remaining' => $remaining,
		);
	}
}
