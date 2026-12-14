<?php
/**
 * One stored document of the link checker, changed by compare-and-swap.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Crawler;

use Closure;
use MagneroSEO\Domain\Connections\Documents;
use MagneroSEO\Domain\Crawler\Document;
use MagneroSEO\Infrastructure\WordPress\Local\JsonOption;

/**
 * A document of the link checker (Config, QueueState, ResultState, RobotsLibrary, RateState) in its one option, read leniently and written by
 * compare-and-swap on the exact stored bytes (one SQL statement, see Rows). Every change goes through update(): read the row itself, let the caller change
 * the document, write back only if the stored bytes are still the ones that were read, and try again from a fresh read when they are not, at most four
 * times. A document of a newer version or one that is not a document of this build is never written (BLOCKED): nothing is used from it and it stays as it
 * is. The callback may run more than once, so it must have no effect of its own.
 *
 * A write that would make the stored text larger than the document's byte limit is refused (TOO_LARGE) before anything is written: the bound is explicit,
 * never a silent truncation.
 *
 * What this cannot do, and is honest about: the documents are separate rows, and a request to another server is part of none of them, so a run that dies
 * between a request and the writes that settle it leaves the work to be done again by the next run (at-least-once). A writer that lost its lease can never
 * settle the queue (QueueState::owns_item()).
 *
 * @template T of Document
 */
final class Store {

	/**
	 * The outcomes of update().
	 */
	public const APPLIED   = 'applied';
	public const UNCHANGED = 'unchanged';
	public const CONFLICT  = 'conflict';
	public const BLOCKED   = 'blocked';
	public const FAILED    = 'failed';
	public const TOO_LARGE = 'too_large';

	/**
	 * Most attempts of update().
	 */
	private const ATTEMPTS = 4;

	/**
	 * Creates the store.
	 *
	 * @param Documents $docs      The storage of the option.
	 * @param string    $document  The class of the document (it implements Document).
	 * @param int       $max_bytes The largest stored text in bytes, 0 for no limit.
	 * @phpstan-param class-string<T> $document
	 */
	public function __construct(
		private readonly Documents $docs,
		private readonly string $document,
		private readonly int $max_bytes = 0,
	) {
	}

	/**
	 * The stored document, from the row itself or the options cache.
	 *
	 * @param bool $fresh Whether to read the database row (the basis of a write) or the options cache (a display, the module switch).
	 * @return array{state: string, document: Document|null, raw: string|null} The state of what is stored (a Document constant), the document (the defaults when nothing is stored, null when it cannot be read) and the exact stored text.
	 */
	public function read( bool $fresh = true ): array {
		$class = $this->document;
		$read  = $fresh ? $this->docs->fresh() : $this->docs->cached();

		if ( Documents::ABSENT === $read['status'] ) {
			return array(
				'state'    => Document::ABSENT,
				'document' => $class::defaults(),
				'raw'      => null,
			);
		}

		$state = Documents::PRESENT === $read['status'] ? $class::inspect( $read['document'] ) : Document::INVALID;

		return array(
			'state'    => $state,
			'document' => Document::CURRENT === $state ? $class::from_stored( $read['document'] ) : null,
			'raw'      => $read['raw'],
		);
	}

	/**
	 * Changes the document.
	 *
	 * @param Closure $change Takes the stored document and returns the new one, or null for no change.
	 * @phpstan-param Closure(T): (T|null) $change
	 * @return array{status: string, state: string, document: Document|null} The outcome, the state of the stored document and the document as it is now (the new one when applied, the last one read otherwise, null when none could be read).
	 */
	public function update( Closure $change ): array {
		$last  = null;
		$state = Document::ABSENT;

		for ( $try = 0; $try < self::ATTEMPTS; ++$try ) {
			$read  = $this->read();
			$state = $read['state'];

			if ( null === $read['document'] ) {
				return array(
					'status'   => self::BLOCKED,
					'state'    => $state,
					'document' => null,
				);
			}

			$last = $read['document'];
			$next = $change( $last );

			if ( null === $next ) {
				return array(
					'status'   => self::UNCHANGED,
					'state'    => $state,
					'document' => $last,
				);
			}

			$json = JsonOption::encode( $next->to_array() );

			if ( null === $json ) {
				return array(
					'status'   => self::FAILED,
					'state'    => $state,
					'document' => $last,
				);
			}

			if ( $this->max_bytes > 0 && strlen( $json ) > $this->max_bytes ) {
				return array(
					'status'   => self::TOO_LARGE,
					'state'    => $state,
					'document' => $last,
				);
			}

			$written = $this->docs->write( $next->to_array(), $read['raw'] );

			if ( Documents::SAVED === $written ) {
				return array(
					'status'   => self::APPLIED,
					'state'    => $state,
					'document' => $next,
				);
			}

			if ( Documents::STALE !== $written ) {
				return array(
					'status'   => self::FAILED,
					'state'    => $state,
					'document' => $last,
				);
			}
		}

		return array(
			'status'   => self::CONFLICT,
			'state'    => $state,
			'document' => $last,
		);
	}

	/**
	 * Whether an outcome of update() is one that left the stored document as the caller wants it (applied, or nothing to change).
	 *
	 * @param string $status The status of update().
	 */
	public static function settled( string $status ): bool {
		return self::APPLIED === $status || self::UNCHANGED === $status;
	}
}
