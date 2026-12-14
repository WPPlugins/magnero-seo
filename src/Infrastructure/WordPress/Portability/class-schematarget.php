<?php
/**
 * The typed schema entries of a post (the advanced schema) as a target of an operation: entries are added through the one service that owns that document.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\Portability\Canon;
use MagneroSEO\Domain\Portability\Code;
use MagneroSEO\Domain\Portability\FieldChange;
use MagneroSEO\Domain\Portability\Item;
use MagneroSEO\Domain\Schema\Advanced\Entry;
use MagneroSEO\Domain\Schema\Advanced\Limits;
use MagneroSEO\Infrastructure\Queue\Clock;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\PostManagement;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\Result;
use Closure;
use WP_Post;

/**
 * An item of this target has one pseudo field, "doc": the value before is null (the entries did not exist), the value after is the canonical JSON TEXT of
 * the list of entries to add (a text, not a nested array: the journal document has a fixed depth, and a text is compared byte for byte). Every entry has
 * its identifier chosen at planning (the next free one of the document), is read strictly by the typed model of the advanced schema (Entry::read with
 * $strict, so a type, a field, a value or a list outside the model is refused, never guessed) and is written through PostManagement::apply(), the one
 * service that owns the document: its own rights (the right to edit that very post and the content permission), its compare-and-swap on the exact stored
 * text by the revision, its capacity, and its own announcement for the sitemap.
 *
 * What this target adds to that, and what it cannot:
 *  - Entries are ADDED. An entry whose identifier is taken by something that is not exactly the planned entry is a conflict, never an overwrite. The
 *    revision the change is based on is read fresh and the write is repeated from a fresh read a few times when the document changed in between.
 *  - The fence of the run is checked ONCE, right before the call (the lease and the slot as the database sees them). PostManagement is a service this
 *    class does not own, so the statement that writes the document cannot carry the fence the way a meta row write does, and a run that is cancelled in the
 *    few milliseconds between that check and the write still adds its entries (which a rollback then takes back). Reported, not hidden.
 *  - The rollback removes exactly the entries that are still the planned ones (by identifier and canonical content); an entry that was edited since is
 *    left and reported, an entry that is gone is not an error. The document is written once, with the revision read right before.
 *  - It never writes the document itself: a document of a newer version, a damaged one or two rows are BLOCKED by PostManagement and stay as they are.
 *  - The revision of a write is recorded by the history of the service itself (PostManagement fires its announcement once, after the write was read back); this
 *    class only runs its calls inside a WriteContext, so that the revision says where the change came from (the source of this target for an apply, a rollback
 *    for the removal) and which operation made it. It announces nothing of its own, so a write never makes two revisions. The restore of a revision is NOT done by
 *    this class (it adds entries and takes them back, nothing else): see SchemaRestoreTarget.
 */
final class SchemaTarget implements Target {

	/**
	 * The most times a write is repeated from a fresh read when the document changed in between.
	 */
	private const TRIES = 3;

	/**
	 * Creates the target.
	 *
	 * @param PostManagement $posts  The one service of the schema entries of a post.
	 * @param Clock          $clock  The clock.
	 * @param string         $source The WriteContext source of the adds of this target ("import").
	 */
	public function __construct(
		private readonly PostManagement $posts,
		private readonly Clock $clock,
		private readonly string $source = WriteContext::IMPORT,
	) {
	}

	/**
	 * The text of the planned entries as they are stored now (only the ones that exist), null when none of them exists.
	 *
	 * @param Item $item The item.
	 * @return array{status: string, code: string, values: array<string, mixed>}
	 */
	public function snapshot( Item $item ): array {
		$planned = $this->planned( $item );
		$read    = $this->read( $item );

		if ( null === $planned || '' !== $read['blocked'] ) {
			return array(
				'status' => 'blocked',
				'code'   => null === $planned ? Code::INVALID_VALUE : $read['blocked'],
				'values' => array(),
			);
		}

		$present = array();

		foreach ( $planned as $entry ) {
			if ( isset( $read['entries'][ $entry['id'] ] ) ) {
				$present[] = $read['entries'][ $entry['id'] ];
			}
		}

		return array(
			'status' => 'ok',
			'code'   => '',
			'values' => array( 'doc' => array() === $present ? null : Canon::encode( $present ) ),
		);
	}

	/**
	 * Whether the item can be written: every planned entry is read strictly by the typed model, the post exists and its document can be written.
	 *
	 * @param Item $item The item.
	 * @return string The Code word of the problem, empty when the item can be written.
	 */
	public function validate( Item $item ): string {
		if ( null === $this->planned( $item ) ) {
			return Code::INVALID_VALUE;
		}

		return $this->read( $item )['blocked'];
	}

	/**
	 * Adds the planned entries that are not in the document yet.
	 *
	 * @param Item                 $item  The item, claimed by the batch.
	 * @param array<string, mixed> $fence The fence of the batch.
	 */
	public function apply( Item $item, array $fence ): WriteResult {
		$planned = $this->planned( $item );
		$field   = $item->field( 'doc' );

		if ( null === $planned || null === $field ) {
			return WriteResult::of( WriteResult::BLOCKED, Code::INVALID_VALUE );
		}

		for ( $try = 0; $try < self::TRIES; ++$try ) {
			$read = $this->read( $item );

			if ( '' !== $read['blocked'] ) {
				return WriteResult::of( WriteResult::BLOCKED, $read['blocked'] );
			}

			$missing = array();

			foreach ( $planned as $entry ) {
				$current = $read['entries'][ $entry['id'] ] ?? null;

				if ( null === $current ) {
					$missing[] = $entry;
				} elseif ( ! Canon::same( $current, $entry ) ) {
					return WriteResult::of( WriteResult::CONFLICT, Code::STALE_FIELD );
				}
			}

			if ( array() === $missing ) {
				return WriteResult::of( WriteResult::UNCHANGED, Code::ALREADY_CURRENT );
			}

			$closed = $this->closed( $fence );

			if ( null !== $closed ) {
				return $closed;
			}

			$result = $this->through( $this->source, $fence, fn (): Result => $this->posts->apply( $item->object_id, array( 'upsert' => $missing ), $read['revision'] ) );

			if ( Result::STALE === $result->code ) {
				continue;
			}

			return match ( $result->code ) {
				Result::OK => WriteResult::written( 0, Canon::hash( $field->after ), true ),
				Result::UNCHANGED => WriteResult::of( WriteResult::UNCHANGED, Code::ALREADY_CURRENT ),
				Result::FORBIDDEN => WriteResult::of( WriteResult::BLOCKED, Code::FORBIDDEN ),
				Result::NOT_FOUND => WriteResult::of( WriteResult::BLOCKED, Code::OBJECT_MISSING ),
				Result::BLOCKED => WriteResult::of( WriteResult::BLOCKED, Code::BLOCKED_DOCUMENT ),
				Result::INVALID => WriteResult::of( WriteResult::BLOCKED, Code::INVALID_VALUE ),
				Result::OVER_CAPACITY => WriteResult::of( WriteResult::BLOCKED, Code::ITEM_TOO_LARGE ),
				default => WriteResult::of( WriteResult::FAILED, Code::WRITE_FAILED ),
			};
		}

		return WriteResult::of( WriteResult::CONFLICT, Code::OBJECT_CONFLICT );
	}

	/**
	 * Removes the entries that are still exactly the planned ones.
	 *
	 * @param Item                 $item  The item, claimed by the batch.
	 * @param array<string, mixed> $fence The fence of the batch.
	 */
	public function rollback( Item $item, array $fence ): WriteResult {
		$planned = $this->planned( $item );
		$field   = $item->field( 'doc' );

		if ( null === $planned || null === $field ) {
			return WriteResult::of( WriteResult::BLOCKED, Code::INVALID_VALUE );
		}

		for ( $try = 0; $try < self::TRIES; ++$try ) {
			$read = $this->read( $item );

			if ( '' !== $read['blocked'] ) {
				return WriteResult::of( WriteResult::BLOCKED, $read['blocked'] );
			}

			$remove    = array();
			$conflicts = 0;

			foreach ( $planned as $entry ) {
				$current = $read['entries'][ $entry['id'] ] ?? null;

				if ( null === $current ) {
					continue;
				}

				if ( Canon::same( $current, $entry ) ) {
					$remove[] = $entry['id'];
				} else {
					++$conflicts;
				}
			}

			if ( array() === $remove ) {
				return 0 === $conflicts
					? WriteResult::rolled_back( WriteResult::UNCHANGED, Code::NO_CHANGE, array( $field->with_undo( FieldChange::UNDO_RESTORED ) ), '', true )
					: WriteResult::rolled_back( WriteResult::CONFLICT, Code::FIELD_CONFLICT, array( $field->with_undo( FieldChange::UNDO_CONFLICT ) ), '', true );
			}

			$closed = $this->closed( $fence );

			if ( null !== $closed ) {
				return $closed;
			}

			$result = $this->through( WriteContext::ROLLBACK, $fence, fn (): Result => $this->posts->delete( $item->object_id, $remove, $read['revision'] ) );

			if ( Result::STALE === $result->code ) {
				continue;
			}

			if ( ! $result->ok() ) {
				return match ( $result->code ) {
					Result::FORBIDDEN => WriteResult::of( WriteResult::BLOCKED, Code::FORBIDDEN ),
					Result::NOT_FOUND => WriteResult::of( WriteResult::BLOCKED, Code::OBJECT_MISSING ),
					Result::BLOCKED => WriteResult::of( WriteResult::BLOCKED, Code::BLOCKED_DOCUMENT ),
					default => WriteResult::of( WriteResult::FAILED, Code::WRITE_FAILED ),
				};
			}

			return 0 === $conflicts
				? WriteResult::rolled_back( WriteResult::RESTORED, '', array( $field->with_undo( FieldChange::UNDO_RESTORED ) ), '', true )
				: WriteResult::rolled_back( WriteResult::PARTIAL, Code::FIELD_CONFLICT, array( $field->with_undo( FieldChange::UNDO_CONFLICT ) ), '', true );
		}

		return WriteResult::of( WriteResult::CONFLICT, Code::OBJECT_CONFLICT );
	}

	/**
	 * Judges an item that a run claimed and never settled: all planned entries are there (written), none is (not written), anything else is ambiguous.
	 *
	 * @param Item $item The item.
	 */
	public function recover( Item $item ): WriteResult {
		$planned = $this->planned( $item );
		$field   = $item->field( 'doc' );

		if ( null === $planned || null === $field ) {
			return WriteResult::of( WriteResult::BLOCKED, Code::INVALID_VALUE );
		}

		$read = $this->read( $item );

		if ( '' !== $read['blocked'] ) {
			return WriteResult::of( WriteResult::BLOCKED, $read['blocked'] );
		}

		$equal  = 0;
		$absent = 0;

		foreach ( $planned as $entry ) {
			$current = $read['entries'][ $entry['id'] ] ?? null;

			if ( null === $current ) {
				++$absent;
			} elseif ( Canon::same( $current, $entry ) ) {
				++$equal;
			}
		}

		if ( count( $planned ) === $equal ) {
			return WriteResult::written( 0, Canon::hash( $field->after ), false );
		}

		if ( count( $planned ) === $absent ) {
			return WriteResult::of( WriteResult::NOT_WRITTEN, Code::RECOVERED_UNDONE );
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
	 * The entries the item plans to add, each read strictly by the typed model; null when the text is not exactly a list of valid entries of the model.
	 *
	 * @param Item $item The item.
	 * @return list<array<string, mixed>>|null
	 */
	private function planned( Item $item ): ?array {
		$field = $item->field( 'doc' );

		if ( null === $field || ! is_string( $field->after ) || strlen( $field->after ) > Limits::POST_DOCUMENT_BYTES ) {
			return null;
		}

		$list = json_decode( $field->after, true, 12 );

		if ( ! is_array( $list ) || ! array_is_list( $list ) || array() === $list || count( $list ) > Limits::ENTRIES_PER_POST ) {
			return null;
		}

		$entries = array();
		$seen    = array();

		foreach ( $list as $raw ) {
			$read = Entry::read( $raw, false, '', true );

			if ( null === $read['entry'] || array() !== $read['issues'] ) {
				return null;
			}

			$entry = $read['entry']->to_array();

			if ( isset( $seen[ $entry['id'] ] ) || ! Canon::same( $entry, $raw ) ) {
				return null;
			}

			$seen[ $entry['id'] ] = true;
			$entries[]            = $entry;
		}

		return Canon::encode( $entries ) === $field->after ? $entries : null;
	}

	/**
	 * Reads the schema document of the post fresh through the service: the entries by identifier, the revision, and why it cannot be written, if it cannot.
	 *
	 * @param Item $item The item.
	 * @return array{blocked: string, entries: array<string, array<string, mixed>>, revision: string}
	 */
	private function read( Item $item ): array {
		if ( Item::OBJECT_POST !== $item->object_type ) {
			return array(
				'blocked'  => Code::NOT_SUPPORTED,
				'entries'  => array(),
				'revision' => '',
			);
		}

		$post = $item->object_id > 0 ? get_post( $item->object_id ) : null;

		if ( ! $post instanceof WP_Post ) {
			return array(
				'blocked'  => Code::OBJECT_MISSING,
				'entries'  => array(),
				'revision' => '',
			);
		}

		$snapshot = $this->posts->snapshot( $item->object_id );

		if ( null === $snapshot ) {
			return array(
				'blocked'  => Code::FORBIDDEN,
				'entries'  => array(),
				'revision' => '',
			);
		}

		if ( ! $snapshot['writable'] ) {
			return array(
				'blocked'  => Code::BLOCKED_DOCUMENT,
				'entries'  => array(),
				'revision' => $snapshot['revision'],
			);
		}

		$entries = array();

		foreach ( $snapshot['entries'] as $entry ) {
			if ( isset( $entry['id'] ) && is_string( $entry['id'] ) ) {
				$entries[ $entry['id'] ] = $entry;
			}
		}

		return array(
			'blocked'  => '',
			'entries'  => $entries,
			'revision' => $snapshot['revision'],
		);
	}
}
