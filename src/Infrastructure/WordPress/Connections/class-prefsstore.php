<?php
/**
 * The switch of the connections module.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections;

use MagneroSEO\Domain\Connections\Documents;
use MagneroSEO\Domain\Connections\Result;

/**
 * The one choice of the connections module (on or off, off until somebody turns it on) as a tiny versioned document {version, enabled} in one
 * autoloaded option, so that boot can read it without a second query. Nothing stored means off. A stored value that is not exactly that document
 * (a newer version, damaged) reads as off and is never replaced: set() answers BLOCKED. A write is based on a fresh read and replaces the row only
 * while it still holds the bytes that were read.
 */
final class PrefsStore {

	/**
	 * The version of the document.
	 */
	public const VERSION = 1;

	/**
	 * Creates the store.
	 *
	 * @param Documents $docs The storage of the option.
	 */
	public function __construct( private readonly Documents $docs ) {
	}

	/**
	 * Whether the module is on: the stored switch, false when nothing is stored or the stored value cannot be read.
	 */
	public function enabled(): bool {
		return true === self::read( $this->docs->cached() );
	}

	/**
	 * Whether the module is on right now: the switch read from the database row itself, not from the options cache, for a decision that is made
	 * after the request waited for something (the answer of another server) and must not go on while another request switched the module off meanwhile.
	 */
	public function enabled_now(): bool {
		return true === self::read( $this->docs->fresh() );
	}

	/**
	 * Whether the stored value can be read: nothing stored yet, or a current document.
	 */
	public function readable(): bool {
		return null !== self::read( $this->docs->cached() );
	}

	/**
	 * Turns the module on or off.
	 *
	 * @param bool $enabled The switch.
	 * @return string The code of a Result: OK, BLOCKED, STALE or FAILED.
	 */
	public function set( bool $enabled ): string {
		$basis = $this->docs->fresh();

		if ( null === self::read( $basis ) ) {
			return Result::BLOCKED;
		}

		return match ( $this->docs->write(
			array(
				'version' => self::VERSION,
				'enabled' => $enabled,
			),
			$basis['raw']
		) ) {
			Documents::SAVED => Result::OK,
			Documents::STALE => Result::STALE,
			default => Result::FAILED,
		};
	}

	/**
	 * The switch of a read: null when the value cannot be read.
	 *
	 * @param array{status: string, document: array<array-key, mixed>|null, raw: string|null} $read What the storage said.
	 */
	private static function read( array $read ): ?bool {
		if ( Documents::ABSENT === $read['status'] ) {
			return false;
		}

		$document = $read['document'];

		if ( Documents::PRESENT !== $read['status'] || null === $document || array_keys( $document ) !== array( 'version', 'enabled' ) || self::VERSION !== $document['version'] || ! is_bool( $document['enabled'] ) ) {
			return null;
		}

		return $document['enabled'];
	}
}
