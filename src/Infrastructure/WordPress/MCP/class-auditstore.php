<?php
/**
 * The option that stores the short log of the changes made through MCP.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\MCP;

use MagneroSEO\Domain\MCP\AuditLog;
use MagneroSEO\Domain\MCP\Prefs;
use MagneroSEO\Infrastructure\WordPress\Local\JsonOption;

/**
 * The AuditLog in one option that is not autoloaded (it is only read by the screen and by an append), stored as canonical JSON by JsonOption. An
 * entry is appended from a fresh read and written by compare-and-swap, at most three times when another writer got in between; a newer or unreadable
 * stored log is never written. The append is separate from the operation it describes, so it can fail on its own: append() says whether it worked
 * and the caller reports it, it never undoes the operation and never loops.
 */
final class AuditStore implements AuditSink {

	/**
	 * How many times one append is tried.
	 */
	private const TRIES = 3;

	/**
	 * The storage.
	 *
	 * @var JsonOption
	 */
	private JsonOption $storage;

	/**
	 * Creates the store.
	 *
	 * @param string $option The name of the option that holds the document.
	 */
	public function __construct( string $option ) {
		$this->storage = new JsonOption( $option, false );
	}

	/**
	 * The log from the database, an empty log when nothing is stored, null when the stored value cannot be read.
	 */
	public function log(): ?AuditLog {
		$read = $this->storage->fresh();

		if ( JsonOption::ABSENT === $read['status'] ) {
			return new AuditLog();
		}

		return AuditLog::from_document( $read['document'] );
	}

	/**
	 * Appends one entry.
	 *
	 * @param string $at     UTC time, "Y-m-d\TH:i:s\Z".
	 * @param string $tool   The tool name.
	 * @param int    $user   The user ID.
	 * @param int    $blog   The site (blog) ID.
	 * @param string $status AuditLog::OK or AuditLog::FAILED.
	 * @param int    $count  Records touched.
	 * @return bool Whether the entry is stored.
	 */
	public function append( string $at, string $tool, int $user, int $blog, string $status, int $count ): bool {
		for ( $try = 0; $try < self::TRIES; ++$try ) {
			$read = $this->storage->fresh();

			if ( JsonOption::INVALID === $read['status'] || Prefs::NEWER === AuditLog::inspect( $read['document'] ) ) {
				return false;
			}

			$log = JsonOption::ABSENT === $read['status'] ? new AuditLog() : AuditLog::from_document( $read['document'] );

			if ( null === $log ) {
				return false;
			}

			$written = $this->storage->write( $log->with_entry( $at, $tool, $user, $blog, $status, $count )->to_array(), $read['raw'] );

			if ( JsonOption::SAVED === $written ) {
				return true;
			}

			if ( JsonOption::STALE !== $written ) {
				return false;
			}
		}

		return false;
	}
}
