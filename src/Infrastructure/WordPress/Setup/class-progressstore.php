<?php
/**
 * The option that holds the progress of the setup guide: reads it leniently, writes it by compare-and-swap.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Setup;

use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Domain\Setup\Progress;
use MagneroSEO\Infrastructure\WordPress\Access\DocumentStore;
use MagneroSEO\Infrastructure\WordPress\Access\JsonDocument;

/**
 * The option "magneroseo_setup_state" (OwnedData::OPTION_SETUP_STATE): the progress of the setup guide as one canonical JSON text, not autoloaded (it is read
 * only on the screen of the guide and by the guide's own forms; nothing reads it on the front end or at boot). get() never writes and never throws; a
 * missing, newer or damaged document reads as a guide that was never started, and save() never writes over a newer or damaged document, so what is stored
 * is preserved as it is. A write names the revision it was based on and replaces the row only while that is still what is stored, so a second tab that
 * worked from older progress is refused (stale) instead of overwriting the first.
 */
final class ProgressStore {

	public const OPTION = OwnedData::OPTION_SETUP_STATE;

	/**
	 * Outcomes of save().
	 */
	public const SAVED   = 'saved';
	public const STALE   = 'stale';
	public const BLOCKED = 'blocked';
	public const FAILED  = 'failed';

	/**
	 * The storage of the option.
	 *
	 * @var DocumentStore
	 */
	private DocumentStore $storage;

	/**
	 * The read the cached progress was built from.
	 *
	 * @var array{status: string, document: array<array-key, mixed>|null, raw: string|null}|null
	 */
	private ?array $last_read = null;

	/**
	 * The progress built from that read, with the state of the document.
	 *
	 * @var array{state: string, progress: Progress}|null
	 */
	private ?array $last = null;

	/**
	 * Creates the store.
	 *
	 * @param DocumentStore|null $document The storage of the option; the real one when null.
	 */
	public function __construct( ?DocumentStore $document = null ) {
		$this->storage = $document ?? new JsonDocument( self::OPTION );
	}

	/**
	 * The progress that is stored, or the one of a guide that was never started when nothing readable is stored.
	 */
	public function get(): Progress {
		return $this->inspect()['progress'];
	}

	/**
	 * What is stored and the progress it gives, from the option cache.
	 *
	 * @return array{state: string, progress: Progress}
	 */
	public function inspect(): array {
		$read = $this->storage->cached();

		// The same read is the same progress.
		if ( null !== $this->last && $read === $this->last_read ) {
			return $this->last;
		}

		$this->last_read = $read;
		$this->last      = self::interpret( $read );

		return $this->last;
	}

	/**
	 * The state word when a write is refused because the stored value is of a newer version or is no document of this format; null when writes are
	 * allowed (nothing stored, or a current document).
	 */
	public function blocker(): ?string {
		$state = $this->inspect()['state'];

		return Progress::DOC_NEWER === $state || Progress::DOC_INVALID === $state ? $state : null;
	}

	/**
	 * Replaces the progress, but only while the stored one is the revision the caller based the change on.
	 *
	 * @param Progress $next              The progress to store (made by one of the with_ methods of the progress that was read).
	 * @param int      $expected_revision The revision of the progress the change is based on, 0 when nothing was stored.
	 * @return string One of SAVED, STALE, BLOCKED, FAILED.
	 */
	public function save( Progress $next, int $expected_revision ): string {
		$read  = $this->storage->fresh();
		$basis = self::interpret( $read );

		if ( Progress::DOC_NEWER === $basis['state'] || Progress::DOC_INVALID === $basis['state'] ) {
			return self::BLOCKED;
		}

		if ( $basis['progress']->revision() !== $expected_revision || $next->revision() !== $expected_revision + 1 ) {
			return self::STALE;
		}

		return match ( $this->storage->write( $next->to_array(), $read['raw'] ) ) {
			JsonDocument::SAVED => self::SAVED,
			JsonDocument::STALE => self::STALE,
			default => self::FAILED,
		};
	}

	/**
	 * The progress a read gives.
	 *
	 * @param array{status: string, document: array<array-key, mixed>|null, raw: string|null} $read A read of the storage.
	 * @return array{state: string, progress: Progress}
	 */
	private static function interpret( array $read ): array {
		if ( JsonDocument::ABSENT === $read['status'] ) {
			return Progress::inspect( null );
		}

		// A value that is not a canonical document is damaged: it reads as a guide never started and a write refuses it.
		return JsonDocument::PRESENT === $read['status'] ? Progress::inspect( $read['document'] ) : Progress::inspect( false );
	}
}
