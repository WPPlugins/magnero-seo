<?php
/**
 * The storage of the working document of the propagation of schema changes, and of the copy of the library it needs.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Schema\Advanced;

use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Domain\Schema\Advanced\Limits;
use MagneroSEO\Domain\Schema\Advanced\PropagationState;
use MagneroSEO\Domain\Schema\Advanced\TemplateDocument;
use MagneroSEO\Infrastructure\WordPress\Local\JsonOption;
use MagneroSEO\Infrastructure\WordPress\Rows;

/**
 * Two options, both working state and never autoloaded (a boot never reads them):
 *
 *  - OwnedData::OPTION_SCHEMA_PROPAGATION, the document of the tasks (PropagationState, at most Limits::PROPAGATION_BYTES bytes of canonical JSON), changed only by compare-and-swap on the exact text read
 *    (change()), so two requests that announce or work at the same moment cost one a retry and never an overwrite. A stored value that is newer than this build or damaged is never replaced (BLOCKED).
 *  - OwnedData::OPTION_SCHEMA_PROPAGATION_BASE, a copy of the template library as it was BEFORE the first commit that a task still waits for: what the old digest of a page is made from. It exists only
 *    while a task of the library waits, is written once for it (the later commits of the same task keep it, so the proof compares the live library with the state before all of them) and is removed when
 *    the task ends. It is derived data: when it is lost the task says nothing can be proved and the pages are settled by comparing their record with the live state.
 *    The copy names the task it is for ("task": the identifier the task has in the working document, the number of the announcement that made it) and is the copy of that task alone: a task reads
 *    only a copy that names it, and a task that ends removes only a copy that names it (by compare-and-swap on the row it read). A commit that announces the next task while the previous one is
 *    still cleaning up therefore keeps the copy it made, and a stale copy of an older task is never taken for the copy of a newer one.
 *
 * Nothing is read when the object is built.
 */
final class PropagationStore {

	public const SAVED         = 'saved';
	public const UNCHANGED     = 'unchanged';
	public const STALE         = 'stale';
	public const BLOCKED       = 'blocked';
	public const OVER_CAPACITY = 'over_capacity';
	public const FAILED        = 'failed';

	/**
	 * The most times a change is tried again on a row that another request changed in between.
	 */
	private const TRIES = 3;

	/**
	 * The option of the tasks.
	 *
	 * @var JsonOption
	 */
	private JsonOption $state;

	/**
	 * The option of the copy of the library.
	 *
	 * @var JsonOption
	 */
	private JsonOption $base;

	/**
	 * Creates the store.
	 */
	public function __construct() {
		$this->state = new JsonOption( OwnedData::OPTION_SCHEMA_PROPAGATION, false );
		$this->base  = new JsonOption( OwnedData::OPTION_SCHEMA_PROPAGATION_BASE, false );
	}

	/**
	 * The document of the tasks from the database row itself, with the exact stored text (null when there is none). A document that cannot be used is read as an empty one with its state.
	 *
	 * @return array{state: string, document: PropagationState, raw: string|null}
	 */
	public function read(): array {
		$read = $this->state->fresh();

		if ( JsonOption::ABSENT === $read['status'] ) {
			return PropagationState::from_array( null ) + array( 'raw' => null );
		}

		if ( JsonOption::PRESENT !== $read['status'] || null === $read['document'] ) {
			return array(
				'state'    => PropagationState::CORRUPT,
				'document' => PropagationState::empty(),
				'raw'      => $read['raw'],
			);
		}

		return PropagationState::from_array( $read['document'] ) + array( 'raw' => $read['raw'] );
	}

	/**
	 * Changes the document of the tasks: the callback gets the document as the row holds it and answers the document to store, or null for nothing to write. The write is a compare-and-swap on the exact
	 * text that was read, tried again on a fresh read at most TRIES times.
	 *
	 * @param callable $make Receives a PropagationState and answers the next one or null.
	 * @return array{status: string, document: PropagationState} SAVED, UNCHANGED, BLOCKED, OVER_CAPACITY, STALE (the row kept changing) or FAILED; the document that is stored after, or the one that was read when nothing was written.
	 */
	public function change( callable $make ): array {
		$document = PropagationState::empty();

		for ( $try = 0; $try < self::TRIES; ++$try ) {
			$read     = $this->read();
			$document = $read['document'];

			if ( PropagationState::CURRENT !== $read['state'] && PropagationState::ABSENT !== $read['state'] ) {
				return self::answer( self::BLOCKED, $document );
			}

			$next = $make( $document );

			if ( ! $next instanceof PropagationState ) {
				return self::answer( self::UNCHANGED, $document );
			}

			$json = JsonOption::encode( $next->to_array() );

			if ( null === $json ) {
				return self::answer( self::FAILED, $document );
			}

			if ( strlen( $json ) > Limits::PROPAGATION_BYTES ) {
				return self::answer( self::OVER_CAPACITY, $document );
			}

			$status = $this->state->write( $next->to_array(), $read['raw'] );

			if ( JsonOption::SAVED === $status ) {
				return self::answer( self::SAVED, $next );
			}

			if ( JsonOption::STALE !== $status ) {
				return self::answer( self::FAILED, $document );
			}
		}

		return self::answer( self::STALE, $document );
	}

	/**
	 * The copy of the library before the first commit the task waits for, null when the stored copy is not that task's (it belongs to another task, to an older build that kept no owner, or it is
	 * damaged) or there is none. A copy of another task is never used: a proof made from the wrong library would date pages that did not change, or leave out pages that did.
	 *
	 * @param string $task The identifier of the task the copy is for.
	 */
	public function base( string $task ): ?TemplateDocument {
		$read = $this->base->fresh();

		if ( JsonOption::PRESENT !== $read['status'] || self::owner( $read['document'] ) !== $task ) {
			return null;
		}

		$document = TemplateDocument::from_array( $read['document']['library'] );

		return TemplateDocument::CURRENT === $document['state'] ? $document['document'] : null;
	}

	/**
	 * Stores the copy of the library for a task, replacing what is there (the copy of a task that ended without cleaning up, or a damaged one) while it is what was read. The identifier is the one
	 * the task has, or will have: the copy is written before the task, and is that task's from the moment it is stored.
	 *
	 * @param TemplateDocument $library The library as it was before the commit.
	 * @param string           $task    The identifier of the task the copy is for.
	 */
	public function put_base( TemplateDocument $library, string $task ): bool {
		$read = $this->base->fresh();

		if ( JsonOption::PRESENT === $read['status'] && self::owner( $read['document'] ) === $task ) {
			return false;
		}

		return JsonOption::SAVED === $this->base->write(
			array(
				'task'    => $task,
				'library' => $library->to_array(),
			),
			$read['raw']
		);
	}

	/**
	 * Removes the copy of the library of a task, and only that task's: the row is read, and deleted only while it is still exactly the row that was read and belongs to the task. A copy that another
	 * task made meanwhile (the next commit announces its task before the first has cleaned up), or that is nobody's, stays.
	 *
	 * @param string $task The identifier of the task that ended.
	 */
	public function drop_base( string $task ): void {
		$read = $this->base->fresh();

		if ( JsonOption::PRESENT === $read['status'] && is_string( $read['raw'] ) && self::owner( $read['document'] ) === $task ) {
			Rows::delete_option( OwnedData::OPTION_SCHEMA_PROPAGATION_BASE, $read['raw'] );
		}
	}

	/**
	 * The task a stored copy belongs to: the document has exactly the keys "task" and "library", the task is an identifier and the library is a document; null for anything else.
	 *
	 * @param array<array-key, mixed>|null $document The decoded stored value.
	 */
	private static function owner( ?array $document ): ?string {
		if ( null === $document || array( 'task', 'library' ) !== array_keys( $document ) || ! is_string( $document['task'] ) || ! is_array( $document['library'] ) ) {
			return null;
		}

		return $document['task'];
	}

	/**
	 * The answer of change().
	 *
	 * @param string           $status   The status.
	 * @param PropagationState $document The document.
	 * @return array{status: string, document: PropagationState}
	 */
	private static function answer( string $status, PropagationState $document ): array {
		return array(
			'status'   => $status,
			'document' => $document,
		);
	}
}
