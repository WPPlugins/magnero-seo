<?php
/**
 * The typed revisions of one post (its focus document and its typed schema entries): reading them, and planning the restore of one of them.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\Portability\Canon;
use MagneroSEO\Domain\Portability\Capacity;
use MagneroSEO\Domain\Portability\Code;
use MagneroSEO\Domain\Portability\FieldChange;
use MagneroSEO\Domain\Portability\Item;
use MagneroSEO\Domain\Portability\Operation;
use MagneroSEO\Domain\Portability\TypedRevisionLog;

/**
 * READ. The typed revisions of ONE post, document by document, for a person who may edit THAT post and holds the content permission of the role policy (the right
 * the engine asks before it writes a focus or a schema item: Rights::refusal() on an item of that target). A person without it gets no typed revision, no count and
 * no value of that document ("forbidden"); a document that cannot be read says why (a newer version, a damaged row, two rows, a database that could not be asked) and
 * never shows an empty history instead. The SEO history is NOT read here (RevisionService does that) and a failure of one never hides the other. The answer carries the
 * values that are kept, as typed values (a list stays a list, a switch stays a switch, an entry is a structure), the fixed words of where each change came from, the
 * user ID of who made it, what the document holds now and a hash of every value it holds now (the acknowledgement of a restore, see below). It never carries the stored
 * text of the row.
 *
 * RESTORE (plan_restore()). Restoring revision N of a document means: put the values that revision changed back to what they were BEFORE it, one field at a time:
 *
 *  - focus: the focus keyphrase, the additional keyphrases (the whole list) and the cornerstone mark;
 *  - schema: an entry by its identifier (an entry the revision changed or removed comes back as it was, an entry it added is removed) and the choice of THIS post
 *    about the templates. Never the whole old document, never an entry the revision did not touch, never the site's template library.
 *
 * It is a NEW change, made by the person who asks, through the same journalled operation as every other write of this module (kind "restore": a preview, a
 * confirmation, the engine, a rollback of the restore itself), announced like any change, so it makes its own revision (source "restore"). The rules are the ones of
 * the SEO restore:
 *
 *  - the person needs the right to edit the post and the content permission at the time of the preview AND again right before the write (the engine asks again);
 *  - a value whose value before was too large to keep (or not known) is not restorable (Code::REVISION_OMITTED);
 *  - a field is restored only while it still holds the value that revision WROTE (the value after). A field that holds anything else now was changed since (by an
 *    editor, an import, another restore): it is NOT restored (Code::REVISION_STALE), unless the person acknowledges the value it holds now with the HASH of that
 *    value as the read answered it (an explicit "I know what is there now": the restore is then judged against that very value, still compare-and-swap at the write,
 *    so a change that lands between the preview and the confirmation is a conflict and not an overwrite). When the value that revision wrote was left out (too large)
 *    the acknowledgement is needed in every case. A field that already holds the value before needs nothing and is left out;
 *  - a post that no longer exists is never recreated (the right check refuses it as missing); fields that cannot be restored do not stop the others;
 *  - nothing is cut: a value that cannot be journalled as a whole (Capacity::ITEM_BYTES) refuses the preview.
 */
final class TypedRevisionService {

	/**
	 * Creates the service.
	 *
	 * @param TypedRevisionStore       $store  The store of the typed revisions.
	 * @param FocusTarget              $focus  The target of the focus document (only read and validated here).
	 * @param SchemaRestoreTarget|null $schema The target of the schema entries, null when the advanced schema is not wired.
	 * @param Rights                   $rights Who may write what.
	 * @param int                      $blog   The ID of this site.
	 * @param string                   $site   The short hash of the home address of this site.
	 */
	public function __construct(
		private readonly TypedRevisionStore $store,
		private readonly FocusTarget $focus,
		private readonly ?SchemaRestoreTarget $schema,
		private readonly Rights $rights,
		private readonly int $blog,
		private readonly string $site,
	) {
	}

	/**
	 * The typed revisions of one post, newest first, with what each document holds now.
	 *
	 * @param int    $user     The user who asks.
	 * @param int    $id       The post ID.
	 * @param string $document One of TypedRevisionLog::DOCUMENTS, or an empty text for both.
	 * @return array{entries: list<array<string, mixed>>, documents: array<string, array<string, mixed>>}
	 */
	public function revisions( int $user, int $id, string $document ): array {
		$names     = '' === $document ? TypedRevisionLog::DOCUMENTS : array( $document );
		$documents = array();
		$allowed   = array();

		foreach ( $names as $name ) {
			$state = $this->access( $user, $id, $name );

			if ( '' !== $state['code'] ) {
				$documents[ $name ] = $this->state( $state['status'], $state['code'] );

				continue;
			}

			$allowed[] = $name;
		}

		if ( array() === $allowed ) {
			return array(
				'entries'   => array(),
				'documents' => $documents,
			);
		}

		$read = $this->store->read( $id );

		if ( TypedRevisionStore::OK !== $read['status'] || null === $read['log'] ) {
			foreach ( $allowed as $name ) {
				$documents[ $name ] = $this->state( 'unavailable', '' !== $read['code'] ? $read['code'] : Code::READ_FAILED );
			}

			return array(
				'entries'   => array(),
				'documents' => $documents,
			);
		}

		$entries = array();

		foreach ( $read['log']->entries() as $entry ) {
			if ( in_array( $entry['d'], $allowed, true ) ) {
				$entries[] = self::projected( $entry );
			}
		}

		foreach ( $allowed as $name ) {
			$documents[ $name ] = $this->current_of( $name, $id, $read['log'] );
		}

		// The right is asked AGAIN after every read above (they run hooks of other plugins, and what a person may do can change meanwhile): a document that the person
		// may not read any more is not published at all: no entry, no count, no value of what it holds now and no hash of it.
		foreach ( $allowed as $name ) {
			$again = $this->access( $user, $id, $name );

			if ( '' === $again['code'] ) {
				continue;
			}

			$entries            = array_values( array_filter( $entries, static fn ( array $entry ): bool => ( $entry['document'] ?? '' ) !== $name ) );
			$documents[ $name ] = $this->state( $again['status'], $again['code'] );
		}

		return array(
			'entries'   => $entries,
			'documents' => $documents,
		);
	}

	/**
	 * Plans the restore of one revision of one document of one post.
	 *
	 * @param int                   $user     The user who asks.
	 * @param int                   $id       The post ID.
	 * @param string                $document One of TypedRevisionLog::DOCUMENTS.
	 * @param int                   $number   The number of the revision.
	 * @param array<int, string>    $fields   The fields to restore; empty for every field that revision changed.
	 * @param array<string, string> $acks     For a field changed since: the hash of the value it holds now, as the read answered it.
	 *
	 * @phpstan-param list<string> $fields
	 */
	public function plan_restore( int $user, int $id, string $document, int $number, array $fields, array $acks ): Plan {
		$request = array(
			'op'       => 'restore',
			'document' => $document,
			'scope'    => Item::OBJECT_POST,
			'object'   => $id,
			'taxonomy' => '',
			'revision' => $number,
		);

		if ( ! in_array( $document, TypedRevisionLog::DOCUMENTS, true ) ) {
			return Plan::refused( Code::INVALID_REQUEST, $request );
		}

		if ( ! $this->rights->may_run( Operation::KIND_RESTORE, $user ) ) {
			return Plan::refused( Code::NOT_PERMITTED, $request );
		}

		$access = $this->access( $user, $id, $document );

		if ( '' !== $access['code'] ) {
			return Plan::refused( $access['code'], $request );
		}

		$read = $this->store->read( $id );

		if ( TypedRevisionStore::OK !== $read['status'] || null === $read['log'] ) {
			return Plan::refused( '' !== $read['code'] ? $read['code'] : Code::READ_FAILED, $request );
		}

		$entry = $read['log']->find( $document, $number );

		if ( null === $entry ) {
			return Plan::refused( Code::REVISION_NOT_FOUND, $request );
		}

		foreach ( $fields as $name ) {
			if ( null === self::change_of( $entry, $name ) ) {
				return Plan::refused( Code::INVALID_REQUEST, $request );
			}
		}

		$now = $this->now( $document, $id );

		if ( '' !== $now['code'] ) {
			return Plan::refused( $now['code'], $request );
		}

		$changes = array();
		$refused = array();
		$keys    = array();

		foreach ( $entry['c'] as $change ) {
			$field = $change['f'];

			if ( array() !== $fields && ! in_array( $field, $fields, true ) ) {
				continue;
			}

			if ( ( $change['m'] & 1 ) > 0 ) {
				$refused[ $field ] = Code::REVISION_OMITTED;

				continue;
			}

			$holds  = $now['text'][ $field ] ?? null;
			$wanted = $change['b'];

			// What the person wants back is already there: nothing to restore for this field.
			if ( Canon::same( $holds, $wanted ) ) {
				continue;
			}

			// What the field has to hold now for the restore to be judged fresh: the value that revision wrote, or the value the person acknowledged by its hash.
			if ( isset( $acks[ $field ] ) && hash_equals( Canon::hash( $now['value'][ $field ] ?? null ), $acks[ $field ] ) ) {
				$expected = $holds;
			} elseif ( ( $change['m'] & 2 ) > 0 ) {
				$refused[ $field ] = Code::REVISION_STALE;

				continue;
			} else {
				$expected = $change['a'];
			}

			if ( ! Canon::same( $holds, $expected ) ) {
				$refused[ $field ] = Code::REVISION_STALE;

				continue;
			}

			$changes[] = new FieldChange( $field, $holds, $wanted, 'revision:' . $document . ':' . $field, FieldChange::state_of( true, $wanted ) );
			$keys[]    = 'revision:' . $document . ':' . $field;
		}

		$names = array();

		foreach ( $refused as $field => $code ) {
			$names[] = array(
				'f' => (string) $field,
				'c' => $code,
			);
		}

		$request['refused'] = $names;

		if ( array() === $changes ) {
			return Plan::refused( array() !== $refused ? (string) reset( $refused ) : Code::NOTHING_TO_DO, $request );
		}

		// An item holds at most Item::FIELDS_MAX fields: an operation whose item has more could not be read back from the journal, so it is never stored. The person names fewer fields.
		if ( count( $changes ) > Item::FIELDS_MAX ) {
			return Plan::refused( Code::ITEM_TOO_LARGE, $request );
		}

		$item    = Item::make( 1, TypedRevisionLog::FOCUS === $document ? Item::TARGET_FOCUS : Item::TARGET_SCHEMA, Item::OBJECT_POST, $id, '', $changes, '', $this->blog, $number, $keys, $this->site, array() );
		$invalid = TypedRevisionLog::FOCUS === $document ? $this->focus->validate( $item ) : ( null === $this->schema ? Code::UNAVAILABLE : $this->schema->validate( $item ) );

		if ( '' !== $invalid ) {
			return Plan::refused( $invalid, $request );
		}

		if ( $item->size() > Capacity::ITEM_BYTES ) {
			return Plan::refused( Code::ITEM_TOO_LARGE, $request );
		}

		return Plan::ok( array( $item ), $request, null );
	}

	/**
	 * Whether the person may read and restore a document of a post, and why not: the right on the post itself AND the content permission (Rights::refusal on an
	 * item of the target of that document), and the document being wired.
	 *
	 * @param int    $user     The user.
	 * @param int    $id       The post ID.
	 * @param string $document One of TypedRevisionLog::DOCUMENTS.
	 * @return array{status: string, code: string} The code is empty when the person may.
	 */
	private function access( int $user, int $id, string $document ): array {
		if ( TypedRevisionLog::SCHEMA === $document && null === $this->schema ) {
			return array(
				'status' => 'unavailable',
				'code'   => Code::UNAVAILABLE,
			);
		}

		if ( ! in_array( $document, TypedRevisionLog::DOCUMENTS, true ) ) {
			return array(
				'status' => 'unavailable',
				'code'   => Code::INVALID_REQUEST,
			);
		}

		$problem = $this->rights->refusal( $this->shell( $document, $id, array() ), $user );

		return array(
			'status' => Code::FORBIDDEN === $problem ? 'forbidden' : 'unavailable',
			'code'   => $problem,
		);
	}

	/**
	 * What a document holds now, in the two forms the restore needs: the VALUE of every field (typed: what a person reads and what the hash is made of) and the TEXT it is
	 * compared in (the same for a focus; the canonical JSON text of an entry, or the choice about the templates, for a schema), or why it cannot be read.
	 *
	 * @param string $document One of TypedRevisionLog::DOCUMENTS.
	 * @param int    $id       The post ID.
	 * @return array{code: string, value: array<string, mixed>, text: array<string, mixed>}
	 */
	private function now( string $document, int $id ): array {
		$none = array(
			'code'  => '',
			'value' => array(),
			'text'  => array(),
		);

		if ( TypedRevisionLog::FOCUS === $document ) {
			$probe = array();

			foreach ( TypedRevisionLog::FOCUS_FIELDS as $field ) {
				$probe[] = new FieldChange( $field, null, null );
			}

			$snapshot = $this->focus->snapshot( $this->shell( $document, $id, $probe ) );

			if ( 'ok' !== $snapshot['status'] ) {
				return array_replace( $none, array( 'code' => $snapshot['code'] ) );
			}

			return array(
				'code'  => '',
				'value' => $snapshot['values'],
				'text'  => $snapshot['values'],
			);
		}

		if ( null === $this->schema ) {
			return array_replace( $none, array( 'code' => Code::UNAVAILABLE ) );
		}

		$read = $this->schema->current( $this->shell( $document, $id, array() ) );

		if ( '' !== $read['blocked'] ) {
			return array_replace( $none, array( 'code' => $read['blocked'] ) );
		}

		$value = array( TypedRevisionLog::TEMPLATES => $read['templates'] );
		$text  = array( TypedRevisionLog::TEMPLATES => $read['templates'] );

		foreach ( $read['entries'] as $entry_id => $entry ) {
			$value[ TypedRevisionLog::field_of( (string) $entry_id ) ] = $entry;
			$text[ TypedRevisionLog::field_of( (string) $entry_id ) ]  = Canon::encode( $entry );
		}

		return array(
			'code'  => '',
			'value' => $value,
			'text'  => $text,
		);
	}

	/**
	 * What a document holds now, as the read answers it: the state, the values of the fields that matter (the three focus fields; the choice about the templates and
	 * every entry that exists or that a revision names) and the hash of each, which is what a restore acknowledges.
	 *
	 * @param string           $document One of TypedRevisionLog::DOCUMENTS.
	 * @param int              $id       The post ID.
	 * @param TypedRevisionLog $log      The typed revisions of the post.
	 * @return array<string, mixed>
	 */
	private function current_of( string $document, int $id, TypedRevisionLog $log ): array {
		$now = $this->now( $document, $id );

		if ( '' !== $now['code'] ) {
			return $this->state( 'unavailable', $now['code'] );
		}

		$current = $now['value'];

		// An entry that a revision names and the post does not hold now is "no such entry": a value (null) with its own hash, so that it can be acknowledged.
		if ( TypedRevisionLog::SCHEMA === $document ) {
			foreach ( $log->entries() as $entry ) {
				if ( $entry['d'] !== $document ) {
					continue;
				}

				foreach ( $entry['c'] as $change ) {
					if ( ! array_key_exists( $change['f'], $current ) ) {
						$current[ $change['f'] ] = null;
					}
				}
			}
		}

		$hashes = array();

		foreach ( $current as $field => $value ) {
			$hashes[ (string) $field ] = Canon::hash( $value );
		}

		return array(
			'state'   => 'ok',
			'code'    => '',
			'current' => $current,
			'hashes'  => $hashes,
		);
	}

	/**
	 * A document whose history is not shown: its state word and the reason, with no value.
	 *
	 * @param string $status "forbidden" or "unavailable".
	 * @param string $code   A Code word.
	 * @return array<string, mixed>
	 */
	private function state( string $status, string $code ): array {
		return array(
			'state'   => $status,
			'code'    => $code,
			'current' => array(),
			'hashes'  => array(),
		);
	}

	/**
	 * One entry as the answer shows it: its number, time, user and source, the document, and for every changed field the typed values before and after, what was left
	 * out and whether the field can be restored.
	 *
	 * @param array<string, mixed> $entry The entry of the log.
	 * @return array<string, mixed>
	 *
	 * @phpstan-param array{i: int, t: int, a: int, s: string, o: string, d: string, c: list<array{f: string, b: mixed, a: mixed, m: int}>} $entry
	 */
	private static function projected( array $entry ): array {
		$changes = array();

		foreach ( $entry['c'] as $change ) {
			$changes[] = array(
				'field'          => $change['f'],
				'before'         => self::shown( $entry['d'], $change['f'], $change['b'] ),
				'after'          => self::shown( $entry['d'], $change['f'], $change['a'] ),
				'before_omitted' => ( $change['m'] & 1 ) > 0,
				'after_omitted'  => ( $change['m'] & 2 ) > 0,
				'restorable'     => 0 === ( $change['m'] & 1 ),
				'kind'           => self::kind_of( $entry['d'], $change['f'], $change['m'], $change['b'], $change['a'] ),
			);
		}

		return array(
			'document' => $entry['d'],
			'id'       => $entry['i'],
			'time'     => $entry['t'],
			'user'     => $entry['a'],
			'source'   => $entry['s'],
			'changes'  => $changes,
		);
	}

	/**
	 * A stored value as a person reads it: a schema entry is the structure that its text holds, every other value is as it was kept.
	 *
	 * @param string $document One of TypedRevisionLog::DOCUMENTS.
	 * @param string $field    The field.
	 * @param mixed  $value    The value of the log.
	 */
	private static function shown( string $document, string $field, mixed $value ): mixed {
		if ( TypedRevisionLog::SCHEMA === $document && null !== TypedRevisionLog::entry_of( $field ) && is_string( $value ) ) {
			$entry = json_decode( $value, true, 12 );

			return is_array( $entry ) ? $entry : null;
		}

		return $value;
	}

	/**
	 * What a change did to an entry of the schema ("added", "removed", "changed"; "unknown" when one side was left out), empty for every other field.
	 *
	 * @param string $document One of TypedRevisionLog::DOCUMENTS.
	 * @param string $field    The field.
	 * @param int    $mask     What was left out (1: before, 2: after).
	 * @param mixed  $before   The value before.
	 * @param mixed  $after    The value after.
	 */
	private static function kind_of( string $document, string $field, int $mask, mixed $before, mixed $after ): string {
		if ( TypedRevisionLog::SCHEMA !== $document || null === TypedRevisionLog::entry_of( $field ) ) {
			return '';
		}

		if ( 0 !== $mask ) {
			return 'unknown';
		}

		if ( null === $before ) {
			return 'added';
		}

		return null === $after ? 'removed' : 'changed';
	}

	/**
	 * The change of a field in an entry, null when the entry did not change it.
	 *
	 * @param array<string, mixed> $entry The entry.
	 * @param string               $field The field.
	 * @return array<string, mixed>|null
	 *
	 * @phpstan-param array{i: int, t: int, a: int, s: string, o: string, d: string, c: list<array{f: string, b: mixed, a: mixed, m: int}>} $entry
	 * @phpstan-return array{f: string, b: mixed, a: mixed, m: int}|null
	 */
	private static function change_of( array $entry, string $field ): ?array {
		foreach ( $entry['c'] as $change ) {
			if ( $change['f'] === $field ) {
				return $change;
			}
		}

		return null;
	}

	/**
	 * An item that only names the post (for the right check and the read of the document).
	 *
	 * @param string                  $document One of TypedRevisionLog::DOCUMENTS.
	 * @param int                     $id       The post ID.
	 * @param array<int, FieldChange> $fields   The fields the read is about.
	 *
	 * @phpstan-param list<FieldChange> $fields
	 */
	private function shell( string $document, int $id, array $fields ): Item {
		return Item::make( 1, TypedRevisionLog::FOCUS === $document ? Item::TARGET_FOCUS : Item::TARGET_SCHEMA, Item::OBJECT_POST, $id, '', $fields, '', $this->blog, 0, array(), $this->site, array() );
	}
}
