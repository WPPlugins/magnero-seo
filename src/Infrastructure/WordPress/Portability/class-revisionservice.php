<?php
/**
 * The field revisions of one object: reading them, and planning the restore of one of them.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\MetaSchema;
use MagneroSEO\Domain\Portability\Code;
use MagneroSEO\Domain\Portability\FieldChange;
use MagneroSEO\Domain\Portability\Item;
use MagneroSEO\Domain\Portability\Operation;
use MagneroSEO\Domain\Portability\Provider;

/**
 * READ. The revisions of ONE object, for a person who may edit THAT object right now (the right asked as the engine asks it before a write: the object exists, is
 * of a supported type, and the person may edit it). There is no list across objects and no global history: a person who may not edit an object gets a refusal and
 * not one word of what it held. The values of a field that were too large to keep are named as left out; the answer carries the values that are kept, the fixed
 * words of where each change came from, and the user ID of who made it.
 *
 * RESTORE (plan_restore()). Restoring revision N of an object means: put the fields that revision changed back to the value they had BEFORE it. It is a NEW change,
 * made by the person who asks, through the same journalled operation as every other write of this module (kind "restore": a preview, a confirmation, the engine,
 * a rollback of the restore itself), and it is announced like any change, so it makes its own revision (source "restore"). This class is the history of the SEO
 * fields (document "seo", the row of Names::META_REVISIONS, version 1, untouched by the typed history); the focus keyphrases and the typed schema entries have a
 * history of their own with typed values (TypedRevisionService), which the facade joins to this one. The rules:
 *
 *  - the person needs the right to edit that object at the time of the preview AND again right before the write (the engine asks again);
 *  - a field whose value before was too large to keep is not restorable (Code::REVISION_OMITTED) and is left out with its word;
 *  - a field is restored only while it still holds the value that revision WROTE (the value after). A field that holds anything else now was changed since (by
 *    an editor, an import, another restore): it is NOT restored (Code::REVISION_STALE), unless the person names the value it holds now as "latest" for that field
 *    (an explicit "I know what is there now"): then the restore is judged against THAT value, still compare-and-swap at the write, so a change that lands between
 *    the preview and the confirmation is a conflict and not an overwrite. When the value that revision wrote was left out (too large) the latest value has to be
 *    named for the field in every case;
 *  - an object that no longer exists is never recreated (the right check refuses it as missing);
 *  - fields that cannot be restored do not stop the others: they are named in the preview, the rest is restored.
 */
final class RevisionService {

	/**
	 * Creates the service.
	 *
	 * @param RevisionStore $store  The store of the revisions.
	 * @param EditPlanner   $edits  The shared planner of one edit.
	 * @param SeoTarget     $seo    The target of the SEO document (only read here).
	 * @param Rights        $rights Who may write what.
	 * @param int           $blog   The ID of this site.
	 * @param string        $site   The short hash of the home address of this site.
	 */
	public function __construct(
		private readonly RevisionStore $store,
		private readonly EditPlanner $edits,
		private readonly SeoTarget $seo,
		private readonly Rights $rights,
		private readonly int $blog,
		private readonly string $site,
	) {
	}

	/**
	 * The revisions of one object, newest first.
	 *
	 * @param int    $user     The user who asks.
	 * @param string $type     Item::OBJECT_POST or Item::OBJECT_TERM.
	 * @param int    $id       The post or term ID.
	 * @param string $taxonomy The taxonomy of a term, empty for a post.
	 * @return array{status: string, code: string, entries: list<array<string, mixed>>, current: array<string, string|bool|null>, current_state: string, current_code: string}
	 */
	public function revisions( int $user, string $type, int $id, string $taxonomy ): array {
		$none = array(
			'status'        => 'refused',
			'code'          => '',
			'entries'       => array(),
			'current'       => array(),
			'current_state' => 'unavailable',
			'current_code'  => '',
		);

		$shell   = $this->shell( $type, $id, $taxonomy, array() );
		$problem = $this->rights->refusal( $shell, $user );

		if ( '' !== $problem ) {
			return array_replace( $none, array( 'code' => $problem ) );
		}

		$read = $this->store->read( $type, $id );

		if ( RevisionStore::ERROR === $read['status'] ) {
			return array_replace(
				$none,
				array(
					'status' => 'failed',
					'code'   => Code::READ_FAILED,
				)
			);
		}

		if ( RevisionStore::OK !== $read['status'] || null === $read['log'] ) {
			return array_replace( $none, array( 'code' => Code::BLOCKED_DOCUMENT ) );
		}

		$entries = array();

		foreach ( $read['log']->entries() as $entry ) {
			$changes = array();

			foreach ( $entry['c'] as $change ) {
				$changes[] = array(
					'field'          => $change['f'],
					'before'         => $change['b'],
					'after'          => $change['a'],
					'before_omitted' => ( $change['m'] & 1 ) > 0,
					'after_omitted'  => ( $change['m'] & 2 ) > 0,
					'restorable'     => 0 === ( $change['m'] & 1 ),
				);
			}

			$entries[] = array(
				'document' => 'seo',
				'id'       => $entry['i'],
				'time'     => $entry['t'],
				'user'     => $entry['a'],
				'source'   => $entry['s'],
				'changes'  => $changes,
			);
		}

		$probe = array();

		foreach ( MetaSchema::FIELDS as $field ) {
			$probe[] = new FieldChange( $field, null, null );
		}

		$state = $this->seo->snapshot( $this->shell( $type, $id, $taxonomy, $probe ) );

		// The right is asked again after the reads above (they run hooks of other plugins, and what a person may do can change meanwhile): a person who lost it while
		// the history was being read gets nothing of it, not an entry and not a value of what the object holds now.
		$after = $this->rights->refusal( $shell, $user );

		if ( '' !== $after ) {
			return array_replace( $none, array( 'code' => $after ) );
		}

		// What the object holds now is told apart from "nothing is set": "current_state" is "ok" when it was read (an empty list is a document with no field set), and
		// the word of why when it was not (a document of a newer version, a damaged one, a database that could not be asked), with no values.
		return array(
			'status'        => 'ok',
			'code'          => '',
			'entries'       => $entries,
			'current'       => 'ok' === $state['status'] ? $state['values'] : array(),
			'current_state' => 'ok' === $state['status'] ? 'ok' : 'unavailable',
			'current_code'  => 'ok' === $state['status'] ? '' : $state['code'],
		);
	}

	/**
	 * Plans the restore of one revision of one object.
	 *
	 * @param int                  $user     The user who asks.
	 * @param string               $type     Item::OBJECT_POST or Item::OBJECT_TERM.
	 * @param int                  $id       The post or term ID.
	 * @param string               $taxonomy The taxonomy of a term, empty for a post.
	 * @param int                  $number   The number of the revision.
	 * @param array<int, string>   $fields   The fields to restore; empty for every field that revision changed.
	 * @param array<string, mixed> $latest   For a field that was changed since: the value it holds now, named by the person (typed; null for "not set").
	 *
	 * @phpstan-param list<string> $fields
	 */
	public function plan_restore( int $user, string $type, int $id, string $taxonomy, int $number, array $fields, array $latest ): Plan {
		$request = array(
			'op'       => 'restore',
			'scope'    => $type,
			'object'   => $id,
			'taxonomy' => $taxonomy,
			'revision' => $number,
		);

		if ( ! $this->rights->may_run( Operation::KIND_RESTORE, $user ) ) {
			return Plan::refused( Code::NOT_PERMITTED, $request );
		}

		$problem = $this->rights->refusal( $this->shell( $type, $id, $taxonomy, array() ), $user );

		if ( '' !== $problem ) {
			return Plan::refused( $problem, $request );
		}

		$read = $this->store->read( $type, $id );

		if ( RevisionStore::OK !== $read['status'] || null === $read['log'] ) {
			return Plan::refused( RevisionStore::ERROR === $read['status'] ? Code::READ_FAILED : Code::BLOCKED_DOCUMENT, $request );
		}

		$entry = $read['log']->find( $number );

		if ( null === $entry ) {
			return Plan::refused( Code::REVISION_NOT_FOUND, $request );
		}

		$wanted   = array();
		$expected = array();
		$refused  = array();

		foreach ( $entry['c'] as $change ) {
			if ( array() !== $fields && ! in_array( $change['f'], $fields, true ) ) {
				continue;
			}

			$field = $change['f'];

			if ( ( $change['m'] & 1 ) > 0 ) {
				$refused[ $field ] = Code::REVISION_OMITTED;

				continue;
			}

			// What the field has to hold now for the restore to be judged fresh: the value that revision wrote, or the value the person named.
			if ( array_key_exists( $field, $latest ) ) {
				$expected[ $field ] = $latest[ $field ];
			} elseif ( ( $change['m'] & 2 ) > 0 ) {
				$refused[ $field ] = Code::REVISION_STALE;

				continue;
			} else {
				$expected[ $field ] = $change['a'];
			}

			$wanted[ $field ] = $change['b'];
		}

		foreach ( $fields as $name ) {
			if ( null === $this->change_of( $entry, $name ) ) {
				return Plan::refused( Code::INVALID_REQUEST, $request );
			}
		}

		$made = array(
			'item'      => null,
			'code'      => '',
			'field'     => '',
			'notes'     => array(),
			'unchanged' => false,
		);

		// A field that was changed since is left out with its word, and the others are tried again, until the object is judged or nothing is left to restore. The
		// budget is fixed BEFORE the loop (one try for every field and one more), and every try that goes on has taken one field out, so the loop ends, never
		// before every stale field has been separated from the ones that can still be restored. A field is found by its NAME (array_key_exists), never by its value:
		// a field whose value to restore is "not set" (null) is a field like any other.
		$budget = count( $wanted ) + 1;

		while ( array() !== $wanted && $budget > 0 ) {
			--$budget;

			$made = $this->edits->plan( 1, $type, $id, $taxonomy, $wanted, Provider::OVERWRITE, $expected, 'revision', $number, $user );

			if ( Code::STALE_FIELD === $made['code'] && array_key_exists( $made['field'], $wanted ) ) {
				$refused[ $made['field'] ] = Code::REVISION_STALE;
				unset( $wanted[ $made['field'] ], $expected[ $made['field'] ] );

				continue;
			}

			break;
		}

		$names = array();

		foreach ( $refused as $field => $code ) {
			$names[] = array(
				'f' => (string) $field,
				'c' => $code,
			);
		}

		$request['refused'] = $names;

		if ( null !== $made['item'] ) {
			return Plan::ok( array( $made['item'] ), $request, null );
		}

		if ( '' !== $made['code'] ) {
			return Plan::refused( $made['code'], $request );
		}

		// Nothing is left to restore: the word of the first field that could not be restored, or "nothing to do" when every field already holds its value before.
		return Plan::refused( array() !== $refused ? (string) reset( $refused ) : Code::NOTHING_TO_DO, $request );
	}

	/**
	 * The change of a field in an entry, null when the entry did not change it.
	 *
	 * @param array{i: int, t: int, a: int, s: string, o: string, c: list<array{f: string, b: string|bool|null, a: string|bool|null, m: int}>} $entry The entry.
	 * @param string                                                                                                                           $field The field.
	 * @return array{f: string, b: string|bool|null, a: string|bool|null, m: int}|null
	 */
	private function change_of( array $entry, string $field ): ?array {
		foreach ( $entry['c'] as $change ) {
			if ( $change['f'] === $field ) {
				return $change;
			}
		}

		return null;
	}

	/**
	 * An item that only names the object (for the right check and the read of the document).
	 *
	 * @param string                  $type     Item::OBJECT_POST or Item::OBJECT_TERM.
	 * @param int                     $id       The post or term ID.
	 * @param string                  $taxonomy The taxonomy of a term.
	 * @param array<int, FieldChange> $fields   The fields the read is about.
	 *
	 * @phpstan-param list<FieldChange> $fields
	 */
	private function shell( string $type, int $id, string $taxonomy, array $fields ): Item {
		return Item::make( 1, Item::TARGET_SEO, $type, $id, $taxonomy, $fields, '', $this->blog, 0, array(), $this->site, array() );
	}
}
