<?php
/**
 * The typed schema entries of a post as the target of the RESTORE of a revision: entries and the choice about the templates are put back one by one, through the service that owns the document.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use Closure;
use MagneroSEO\Domain\Portability\Canon;
use MagneroSEO\Domain\Portability\Code;
use MagneroSEO\Domain\Portability\FieldChange;
use MagneroSEO\Domain\Portability\Item;
use MagneroSEO\Domain\Portability\TypedRevisionLog;
use MagneroSEO\Domain\Schema\Advanced\Entry;
use MagneroSEO\Domain\Schema\Advanced\Limits;
use MagneroSEO\Domain\Schema\Advanced\PostDocument;
use MagneroSEO\Infrastructure\Queue\Clock;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\PostManagement;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\Result;
use WP_Post;

/**
 * SchemaTarget adds entries and takes exactly those entries back; it is not a restore. This is the other target of the same document, and it is chosen only for
 * the items of an operation of the kind "restore" (see Targets). It changes ONLY what the item names and nothing else of the document.
 *
 * An item has one field for every value the revision touched: "templates" (the choice of THIS post about the templates, "inherit" or "off": the assignment of the
 * post; the library of templates of the site is never read, written or restored here) and "entry_<id>" for an entry (the canonical JSON TEXT of the whole entry,
 * or null: the entry does not exist). For every field "before" is the value the person saw as the value NOW when the preview was made (the revision's value after,
 * or the latest value they named), and "after" is the value to put there (the value the revision had BEFORE). So a restore is, per field and by identity:
 *
 *  - an entry that the revision changed or removed comes back as the entry it was (an entry that does not exist any more is created again with its own identifier,
 *    at the end of the list: the place in the list is not part of the history), an entry that the revision ADDED is removed again, and the choice about the
 *    templates goes back;
 *  - only while the field still holds the value the preview saw (compare-and-swap on the canonical text, again right before the write, on a document read fresh and
 *    written with the revision of the document that was read): a field that holds anything else now is a conflict and NOTHING of the item is written; an entry
 *    that was added since, a field that was edited since and the entries and values the revision never touched are neither read as part of the restore nor changed,
 *    because the write names only the identifiers it changes (remove, upsert and the choice about the templates), never the whole old document;
 *  - an object that no longer exists is never created again (the service answers "not found" and the item is blocked); a document of a newer version, a damaged one
 *    or two rows are BLOCKED by the service and stay as they are.
 *
 * Every value is read strictly by the typed model of the advanced schema (Entry::read with $strict) before it is journalled and again by the service when it is
 * written, so an entry the current model would refuse is never written (a restore never "repairs" an entry); the post may not end up with more entries than a post
 * may hold (Code::SCHEMA_OVER).
 *
 * What it shares with SchemaTarget, and what it cannot do: the service does not own a statement this class could put the fence of the run into, so the fence is
 * checked ONCE, right before the call (the lease and the slot as the database sees them), and a run that is cancelled in the few milliseconds between that check and the
 * write still writes (which a rollback then takes back); the read of the document comes from the service (not a verified read of this module). It announces nothing
 * of its own: the service fires its revision announcement once, after the write was read back, inside the WriteContext this class opens (the source "restore" for the
 * apply, "rollback" for the take-back, and the operation), so a restore makes exactly one revision of its own and never a second.
 */
final class SchemaRestoreTarget implements Target {

	/**
	 * The most times a write is repeated from a fresh read when the document changed in between.
	 */
	private const TRIES = 3;

	/**
	 * Creates the target.
	 *
	 * @param PostManagement $posts  The one service of the schema entries of a post.
	 * @param Clock          $clock  The clock.
	 * @param string         $source The WriteContext source of the apply of this target ("restore").
	 */
	public function __construct(
		private readonly PostManagement $posts,
		private readonly Clock $clock,
		private readonly string $source = WriteContext::RESTORE,
	) {
	}

	/**
	 * What the post holds now: the entries by identifier (as the service answers them), the choice about the templates and the revision of the document, or why they
	 * cannot be read.
	 *
	 * @param Item $item An item that names the post (its fields are not read).
	 * @return array{blocked: string, entries: array<string, array<string, mixed>>, templates: string, revision: string}
	 */
	public function current( Item $item ): array {
		return $this->read( $item );
	}

	/**
	 * The text of every field of the item as it is stored now: the choice about the templates, or the canonical JSON text of an entry (null: there is none).
	 *
	 * @param Item $item The item.
	 * @return array{status: string, code: string, values: array<string, mixed>}
	 */
	public function snapshot( Item $item ): array {
		$problem = $this->shape( $item );
		$read    = $this->read( $item );

		if ( '' !== $problem || '' !== $read['blocked'] ) {
			return array(
				'status' => 'blocked',
				'code'   => '' !== $problem ? $problem : $read['blocked'],
				'values' => array(),
			);
		}

		$values = array();

		foreach ( $item->fields as $field ) {
			$values[ $field->field ] = self::value_of( $read, $field->field );
		}

		return array(
			'status' => 'ok',
			'code'   => '',
			'values' => $values,
		);
	}

	/**
	 * Whether the item can be written: every value is one the typed model reads strictly, the post exists and its document can be written, and the document would
	 * not hold more entries than a post may.
	 *
	 * @param Item $item The item.
	 * @return string The Code word of the problem, empty when the item can be written.
	 */
	public function validate( Item $item ): string {
		$problem = $this->shape( $item );

		if ( '' !== $problem ) {
			return $problem;
		}

		$read = $this->read( $item );

		if ( '' !== $read['blocked'] ) {
			return $read['blocked'];
		}

		$ids = array_fill_keys( array_keys( $read['entries'] ), true );

		foreach ( $item->changed_fields() as $field ) {
			$id = TypedRevisionLog::entry_of( $field->field );

			if ( null === $id ) {
				continue;
			}

			if ( null === $field->after ) {
				unset( $ids[ $id ] );
			} else {
				$ids[ $id ] = true;
			}
		}

		return count( $ids ) > Limits::ENTRIES_PER_POST ? Code::SCHEMA_OVER : '';
	}

	/**
	 * Puts the values after of the item back, only while its fields hold the values before.
	 *
	 * @param Item                 $item  The item, claimed by the batch.
	 * @param array<string, mixed> $fence The fence of the batch.
	 */
	public function apply( Item $item, array $fence ): WriteResult {
		if ( '' !== $this->shape( $item ) ) {
			return WriteResult::of( WriteResult::BLOCKED, Code::INVALID_VALUE );
		}

		for ( $try = 0; $try < self::TRIES; ++$try ) {
			$read = $this->read( $item );

			if ( '' !== $read['blocked'] ) {
				return WriteResult::of( WriteResult::BLOCKED, $read['blocked'] );
			}

			$patch = array();

			foreach ( $item->changed_fields() as $field ) {
				$current = self::value_of( $read, $field->field );

				if ( Canon::same( $current, $field->after ) ) {
					continue;
				}

				if ( ! Canon::same( $current, $field->before ) ) {
					return WriteResult::of( WriteResult::CONFLICT, Code::STALE_FIELD );
				}

				$patch[ $field->field ] = $field->after;
			}

			if ( array() === $patch ) {
				return WriteResult::of( WriteResult::UNCHANGED, Code::ALREADY_CURRENT );
			}

			$closed = $this->closed( $fence );

			if ( null !== $closed ) {
				return $closed;
			}

			$changes = self::changes_of( $patch );
			$result  = $this->through( $this->source, $fence, fn (): Result => $this->posts->apply( $item->object_id, $changes, $read['revision'] ) );

			if ( Result::STALE === $result->code ) {
				continue;
			}

			return match ( $result->code ) {
				Result::OK => WriteResult::written( 0, Canon::hash( $patch ), true ),
				Result::UNCHANGED => WriteResult::of( WriteResult::UNCHANGED, Code::ALREADY_CURRENT ),
				Result::FORBIDDEN => WriteResult::of( WriteResult::BLOCKED, Code::FORBIDDEN ),
				Result::NOT_FOUND => WriteResult::of( WriteResult::BLOCKED, Code::OBJECT_MISSING ),
				Result::BLOCKED => WriteResult::of( WriteResult::BLOCKED, Code::BLOCKED_DOCUMENT ),
				Result::INVALID => WriteResult::of( WriteResult::BLOCKED, Code::INVALID_VALUE ),
				Result::OVER_CAPACITY => WriteResult::of( WriteResult::BLOCKED, Code::SCHEMA_OVER ),
				default => WriteResult::of( WriteResult::FAILED, Code::WRITE_FAILED ),
			};
		}

		return WriteResult::of( WriteResult::CONFLICT, Code::OBJECT_CONFLICT );
	}

	/**
	 * Takes back what the restore wrote: the fields that still hold the value after go back to the value before; the others are left.
	 *
	 * @param Item                 $item  The item, claimed by the batch.
	 * @param array<string, mixed> $fence The fence of the batch.
	 */
	public function rollback( Item $item, array $fence ): WriteResult {
		if ( '' !== $this->shape( $item ) ) {
			return WriteResult::of( WriteResult::BLOCKED, Code::INVALID_VALUE );
		}

		for ( $try = 0; $try < self::TRIES; ++$try ) {
			$read = $this->read( $item );

			if ( '' !== $read['blocked'] ) {
				return WriteResult::unreadable( $read['blocked'], true );
			}

			$patch     = array();
			$fields    = array();
			$conflicts = 0;
			$restored  = 0;

			foreach ( $item->fields as $field ) {
				if ( ! $field->changes() || FieldChange::UNDO_RESTORED === $field->undo ) {
					$fields[] = $field;

					continue;
				}

				$current = self::value_of( $read, $field->field );

				if ( Canon::same( $current, $field->after ) ) {
					$patch[ $field->field ] = $field->before;
					$fields[]               = $field->with_undo( FieldChange::UNDO_RESTORED );
					++$restored;
				} elseif ( Canon::same( $current, $field->before ) ) {
					$fields[] = $field->with_undo( FieldChange::UNDO_RESTORED );
					++$restored;
				} else {
					$fields[] = $field->with_undo( FieldChange::UNDO_CONFLICT );
					++$conflicts;
				}
			}

			if ( array() === $patch ) {
				if ( 0 === $conflicts ) {
					return WriteResult::rolled_back( WriteResult::UNCHANGED, Code::NO_CHANGE, $fields, '', true );
				}

				return WriteResult::rolled_back( $restored > 0 ? WriteResult::PARTIAL : WriteResult::CONFLICT, Code::FIELD_CONFLICT, $fields, '', true );
			}

			$closed = $this->closed( $fence );

			if ( null !== $closed ) {
				return $closed;
			}

			$changes = self::changes_of( $patch );
			$result  = $this->through( WriteContext::ROLLBACK, $fence, fn (): Result => $this->posts->apply( $item->object_id, $changes, $read['revision'] ) );

			if ( Result::STALE === $result->code ) {
				continue;
			}

			if ( ! $result->ok() ) {
				return match ( $result->code ) {
					Result::FORBIDDEN => WriteResult::of( WriteResult::BLOCKED, Code::FORBIDDEN ),
					Result::NOT_FOUND => WriteResult::of( WriteResult::BLOCKED, Code::OBJECT_MISSING ),
					Result::BLOCKED => WriteResult::of( WriteResult::BLOCKED, Code::BLOCKED_DOCUMENT ),
					Result::INVALID => WriteResult::of( WriteResult::BLOCKED, Code::INVALID_VALUE ),
					Result::OVER_CAPACITY => WriteResult::of( WriteResult::BLOCKED, Code::SCHEMA_OVER ),
					default => WriteResult::of( WriteResult::FAILED, Code::WRITE_FAILED ),
				};
			}

			return WriteResult::rolled_back( $conflicts > 0 ? WriteResult::PARTIAL : WriteResult::RESTORED, $conflicts > 0 ? Code::FIELD_CONFLICT : '', $fields, Canon::hash( $patch ), true );
		}

		return WriteResult::of( WriteResult::CONFLICT, Code::OBJECT_CONFLICT );
	}

	/**
	 * Judges an item that a run claimed and never settled: every field holds the value after (written), every field holds the value before (not written), anything
	 * else is ambiguous.
	 *
	 * @param Item $item The item.
	 */
	public function recover( Item $item ): WriteResult {
		if ( '' !== $this->shape( $item ) ) {
			return WriteResult::of( WriteResult::BLOCKED, Code::INVALID_VALUE );
		}

		$read = $this->read( $item );

		if ( '' !== $read['blocked'] ) {
			return WriteResult::unreadable( $read['blocked'], false );
		}

		$all_after  = true;
		$all_before = true;
		$changed    = 0;

		foreach ( $item->changed_fields() as $field ) {
			++$changed;

			$current = self::value_of( $read, $field->field );

			$all_after  = $all_after && Canon::same( $current, $field->after );
			$all_before = $all_before && Canon::same( $current, $field->before );
		}

		if ( 0 === $changed || $all_before ) {
			return WriteResult::of( WriteResult::NOT_WRITTEN, Code::RECOVERED_UNDONE );
		}

		if ( $all_after ) {
			return WriteResult::written( 0, Canon::hash( self::afters( $item ) ), false );
		}

		return WriteResult::of( WriteResult::AMBIGUOUS, Code::AMBIGUOUS );
	}

	/**
	 * Runs a call of the service of the schema entries inside the context that names where the change comes from and which operation makes it, so that the
	 * revision of the change (recorded by the announcement of the service) says so.
	 *
	 * @param string               $source One of WriteContext::SOURCES.
	 * @param array<string, mixed> $fence  The fence of the batch (it names the operation).
	 * @param Closure              $call   The call; it answers the Result of the service.
	 *
	 * @phpstan-param Closure(): Result $call
	 */
	private function through( string $source, array $fence, Closure $call ): Result {
		$result = WriteContext::run( $source, (string) ( $fence['operation'] ?? '' ), $call );

		return $result instanceof Result ? $result : new Result( Result::FAILED );
	}

	/**
	 * The fence of the run, checked once: the lease is not over and the slot still holds this run and this claim.
	 *
	 * @param array<string, mixed> $fence The fence of the batch.
	 * @return WriteResult|null The result to answer when the fence is closed, null when it is open.
	 */
	private function closed( array $fence ): ?WriteResult {
		if ( ! FencedSql::is_valid( $fence ) || ! FencedSql::is_open( $fence ) ) {
			return WriteResult::of( WriteResult::FENCED, Code::FENCED );
		}

		if ( $this->clock->now() >= (int) $fence['deadline'] ) {
			return WriteResult::of( WriteResult::EXPIRED, Code::LEASE_EXPIRED );
		}

		return null;
	}

	/**
	 * The change a set of values to put back is, in the words of the service: the identifiers to remove, the entries to put (whole, read strictly by the service) and
	 * the choice about the templates. Nothing else of the document is named.
	 *
	 * @param array<string, mixed> $patch The values to put, by field (null removes an entry).
	 * @return array<string, mixed>
	 */
	private static function changes_of( array $patch ): array {
		$remove = array();
		$upsert = array();
		$change = array();

		foreach ( $patch as $field => $value ) {
			$id = TypedRevisionLog::entry_of( (string) $field );

			if ( null === $id ) {
				$change['templates'] = $value;

				continue;
			}

			if ( ! is_string( $value ) ) {
				$remove[] = $id;

				continue;
			}

			$entry = json_decode( $value, true, 12 );

			if ( is_array( $entry ) ) {
				$upsert[] = $entry;
			}
		}

		if ( array() !== $remove ) {
			$change['remove'] = $remove;
		}

		if ( array() !== $upsert ) {
			$change['upsert'] = $upsert;
		}

		return $change;
	}

	/**
	 * The values after of the changed fields of an item, by field.
	 *
	 * @param Item $item The item.
	 * @return array<string, mixed>
	 */
	private static function afters( Item $item ): array {
		$values = array();

		foreach ( $item->changed_fields() as $field ) {
			$values[ $field->field ] = $field->after;
		}

		return $values;
	}

	/**
	 * The value a field holds now, in the form the item keeps it: the choice about the templates, or the canonical JSON text of an entry (null: no such entry).
	 *
	 * @param array<string, mixed> $read  What read() answered.
	 * @param string               $field The field.
	 *
	 * @phpstan-param array{blocked: string, entries: array<string, array<string, mixed>>, templates: string, revision: string} $read
	 */
	private static function value_of( array $read, string $field ): ?string {
		if ( TypedRevisionLog::TEMPLATES === $field ) {
			return $read['templates'];
		}

		$id = TypedRevisionLog::entry_of( $field );

		return null === $id || ! isset( $read['entries'][ $id ] ) ? null : Canon::encode( $read['entries'][ $id ] );
	}

	/**
	 * Whether the item is exactly what this target writes: only the fields "templates" (a choice of the post) and "entry_<id>", every value of an entry null or the
	 * canonical text of one entry that the typed model reads strictly and that names the identifier of its field.
	 *
	 * @param Item $item The item.
	 * @return string The Code word of the problem, empty when the item is of this shape.
	 */
	private function shape( Item $item ): string {
		if ( array() === $item->fields || Item::OBJECT_POST !== $item->object_type ) {
			return Code::INVALID_VALUE;
		}

		foreach ( $item->fields as $field ) {
			if ( TypedRevisionLog::TEMPLATES === $field->field ) {
				foreach ( array( $field->before, $field->after ) as $value ) {
					if ( ! is_string( $value ) || ! in_array( $value, array( PostDocument::TEMPLATES_INHERIT, PostDocument::TEMPLATES_OFF ), true ) ) {
						return Code::INVALID_VALUE;
					}
				}

				continue;
			}

			$id = TypedRevisionLog::entry_of( $field->field );

			if ( null === $id ) {
				return Code::INVALID_VALUE;
			}

			foreach ( array( $field->before, $field->after ) as $value ) {
				if ( null !== $value && null === self::entry_from( $value, $id ) ) {
					return Code::INVALID_VALUE;
				}
			}
		}

		return '';
	}

	/**
	 * The entry a text holds, read strictly by the typed model, null when it is not exactly the canonical text of one valid entry that has this identifier.
	 *
	 * @param mixed  $text The candidate.
	 * @param string $id   The identifier the field names.
	 * @return array<string, mixed>|null
	 */
	private static function entry_from( mixed $text, string $id ): ?array {
		if ( ! is_string( $text ) || strlen( $text ) > Limits::POST_DOCUMENT_BYTES ) {
			return null;
		}

		$decoded = json_decode( $text, true, 12 );

		if ( ! is_array( $decoded ) || array_is_list( $decoded ) || ( $decoded['id'] ?? null ) !== $id ) {
			return null;
		}

		$read = Entry::read( $decoded, false, '', true );

		if ( null === $read['entry'] || array() !== $read['issues'] ) {
			return null;
		}

		$entry = $read['entry']->to_array();

		return Canon::encode( $entry ) === $text ? $entry : null;
	}

	/**
	 * Reads the schema document of the post fresh through the service: the entries by identifier, the choice about the templates, the revision, and why it cannot be
	 * written, if it cannot.
	 *
	 * @param Item $item The item.
	 * @return array{blocked: string, entries: array<string, array<string, mixed>>, templates: string, revision: string}
	 */
	private function read( Item $item ): array {
		$none = array(
			'blocked'   => '',
			'entries'   => array(),
			'templates' => PostDocument::TEMPLATES_INHERIT,
			'revision'  => '',
		);

		if ( Item::OBJECT_POST !== $item->object_type ) {
			return array_replace( $none, array( 'blocked' => Code::NOT_SUPPORTED ) );
		}

		$post = $item->object_id > 0 ? get_post( $item->object_id ) : null;

		if ( ! $post instanceof WP_Post ) {
			return array_replace( $none, array( 'blocked' => Code::OBJECT_MISSING ) );
		}

		$snapshot = $this->posts->snapshot( $item->object_id );

		if ( null === $snapshot ) {
			return array_replace( $none, array( 'blocked' => Code::FORBIDDEN ) );
		}

		if ( ! $snapshot['writable'] ) {
			return array_replace(
				$none,
				array(
					'blocked'  => Code::BLOCKED_DOCUMENT,
					'revision' => $snapshot['revision'],
				)
			);
		}

		$entries = array();

		foreach ( $snapshot['entries'] as $entry ) {
			if ( isset( $entry['id'] ) && is_string( $entry['id'] ) ) {
				$entries[ $entry['id'] ] = $entry;
			}
		}

		return array(
			'blocked'   => '',
			'entries'   => $entries,
			'templates' => $snapshot['templates'],
			'revision'  => $snapshot['revision'],
		);
	}
}
