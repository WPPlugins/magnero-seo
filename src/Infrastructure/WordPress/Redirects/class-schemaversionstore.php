<?php
/**
 * The non-autoloaded schema version marker of the redirect and 404 tables.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Redirects;

use MagneroSEO\Domain\Migration\Checkpoint;
use MagneroSEO\Infrastructure\WordPress\Rows;

/**
 * One option row that says which schema version of the redirect and 404 tables was last verified on this site.
 * The row is never autoloaded and is read straight from the database, so no object cache or "notoptions" entry
 * can show an old value.
 *
 * The marker is only a note; the tables are what counts, and the installer verifies them before it asks this
 * store to record anything. The store itself never writes over something this build cannot read: a version that
 * is newer than Tables::SCHEMA_VERSION, or a value that is not a plain whole number (text, a decimal, a sign, an
 * array, an empty string), blocks every write. Creating the row is one INSERT IGNORE and moving an older
 * version up is a compare-and-swap on the exact stored bytes (see Rows), so two requests cannot both write, and
 * a request that lost the race changes nothing. A write is only reported as done when the value is read back.
 */
final class SchemaVersionStore {

	/**
	 * Builds a store.
	 *
	 * @param string|null $option Option name; the product's own marker when omitted. Only a fixture passes another one.
	 */
	public function __construct( private readonly ?string $option = null ) {
	}

	/**
	 * The option name this store reads and writes.
	 */
	public function option_name(): string {
		return $this->option ?? Tables::marker_option();
	}

	/**
	 * The raw stored text, or null when the row does not exist. An empty stored value is returned as an empty
	 * string: wpdb::get_var() answers null for "" exactly as it does for a missing row, so Rows::option() cannot
	 * tell them apart and the row's existence is asked separately. An empty marker is therefore unreadable
	 * (Checkpoint::STATE_INVALID), never absent, and nothing creates over it or repairs under it.
	 */
	public function raw(): ?string {
		$name  = $this->option_name();
		$value = Rows::option( $name );

		if ( null === $value && Rows::option_exists( $name ) ) {
			return '';
		}

		return $value;
	}

	/**
	 * What the stored marker is: Checkpoint::STATE_ABSENT, STATE_CURRENT, STATE_OLDER, STATE_NEWER or STATE_INVALID.
	 */
	public function state(): string {
		return Checkpoint::inspect_data_version( $this->raw(), Tables::SCHEMA_VERSION );
	}

	/**
	 * Records the current schema version after the caller verified the tables. Nothing is written when the stored
	 * marker is newer or unreadable; an already current marker is left as it is.
	 *
	 * @return bool Whether the marker reads as the current version afterwards.
	 */
	public function record(): bool {
		$raw   = $this->raw();
		$state = Checkpoint::inspect_data_version( $raw, Tables::SCHEMA_VERSION );

		if ( Checkpoint::STATE_NEWER === $state || Checkpoint::STATE_INVALID === $state ) {
			return false;
		}

		if ( Checkpoint::STATE_CURRENT !== $state ) {
			$value = (string) Tables::SCHEMA_VERSION;

			// Absent: the unique option_name decides who creates the row. Older: replace only that exact value.
			if ( null === $raw ) {
				Rows::insert_option( $this->option_name(), $value );
			} else {
				Rows::replace_option( $this->option_name(), $raw, $value );
			}
		}

		return Checkpoint::STATE_CURRENT === $this->state();
	}
}
