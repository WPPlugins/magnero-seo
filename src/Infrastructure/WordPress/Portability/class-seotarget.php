<?php
/**
 * The SEO document of a post or a term as a target of an operation: exact compare-and-swap by meta_id and bytes, inside the fence of the run.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\MetaSchema;
use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Domain\Portability\Canon;
use MagneroSEO\Domain\Portability\Code;
use MagneroSEO\Domain\Portability\FieldChange;
use MagneroSEO\Domain\Portability\Item;
use MagneroSEO\Domain\Portability\Names;
use MagneroSEO\Domain\VersionDecision;
use MagneroSEO\Domain\Versioning;
use MagneroSEO\Infrastructure\Queue\Clock;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use Throwable;
use WP_Post;
use WP_Term;

/**
 * Reads and writes the "_magneroseo_meta" row of one post or term for the engine. The row is the one versioned document of the fields that were set
 * (MetaSchema); this class changes only the fields an item names, keeps every other field exactly as it is stored now, and writes the whole normalised
 * document back with ONE conditional statement (FencedSql): the row is found by its meta_id and compared by bytes, and the statement also requires that
 * the run that writes still holds the operation. The same bytes the repository of the product writes are written (a PHP serialized array "v" first, the
 * fields in schema order), so a document written here and one written by the editor box are the same thing.
 *
 * What a write does, in this order:
 *  1. the object is looked at (it exists, it is of a supported type, the row of the key is one row or none, its document is a version this build writes);
 *  2. every field the item changes is compared with the value BEFORE of the item: a field that already holds the value AFTER is left (the item is
 *     partly or wholly done); a field that holds anything else is STALE and nothing at all is written (CONFLICT), so an editor's change is never overwritten;
 *  3. the lease is read again (after everything that runs the hooks of other plugins): a run whose lease is over writes nothing (EXPIRED);
 *  4. the statement: replace the row, delete it when the document becomes empty, or add the first row (with a second look for a concurrent insert, which
 *     is taken back, never the other's). Zero rows changed with the fence closed is FENCED, with the fence open and the bytes changed it is CONFLICT;
 *  5. only after a row really changed, the product's own action "magneroseo_meta_written" is fired with the document before and after (the sitemap
 *     modification tracker and the revision recorder listen to it), inside a WriteContext that names the operation. A handler that throws does not undo the
 *     write: the result says the events did not run (events false).
 *
 * The rollback takes back exactly the fields that still hold the value this operation wrote, and leaves every field that holds anything else; the
 * recovery of an item that a run claimed and never settled compares the stored fields with the planned ones.
 */
final class SeoTarget implements Target {

	/**
	 * Creates the target.
	 *
	 * @param ObjectSupport         $support   The supported post types and taxonomies.
	 * @param Clock                 $clock     The clock (the lease of a batch is read from it right before the write).
	 * @param string                $source    The WriteContext source of the writes of this target ("import", "csv", "bulk", "restore", "settings").
	 * @param AllowedVariables|null $variables The template variables of the registered ACF mappings, judged against the type of the very object written; none when null.
	 */
	public function __construct(
		private readonly ObjectSupport $support,
		private readonly Clock $clock,
		private readonly string $source = WriteContext::IMPORT,
		private readonly ?AllowedVariables $variables = null,
	) {
	}

	/**
	 * The values the document holds right now for the fields of an item.
	 *
	 * @param Item $item The item.
	 * @return array{status: string, code: string, values: array<string, mixed>}
	 */
	public function snapshot( Item $item ): array {
		$state = $this->read( $item );

		if ( '' !== $state['blocked'] ) {
			return array(
				'status' => 'blocked',
				'code'   => $state['blocked'],
				'values' => array(),
			);
		}

		$values = array();

		foreach ( $item->fields as $field ) {
			$values[ $field->field ] = $state['doc'][ $field->field ] ?? null;
		}

		return array(
			'status' => 'ok',
			'code'   => '',
			'values' => $values,
		);
	}

	/**
	 * Whether the item can be written in the form it was planned: the values after pass the schema of the document exactly as they are, and the object
	 * and its document can be written.
	 *
	 * @param Item $item The item.
	 * @return string The Code word of the problem, empty when the item can be written.
	 */
	public function validate( Item $item ): string {
		if ( ! $this->acceptable( $item ) ) {
			return Code::INVALID_VALUE;
		}

		return $this->read( $item )['blocked'];
	}

	/**
	 * Whether the values after of an item are values the schema takes as they are, judged NOW: against the type of the object as it is at this moment and the mappings the settings hold at
	 * this moment (a template may name only a variable whose mapping covers that type). A value the schema would change on its way in (trimmed text, a stripped tag, an unknown token) is never
	 * written: what was previewed is what is stored. The undo of an operation (the ROLLBACK source) puts back what was stored before, which is read the way stored data is read: a variable it
	 * spells is kept whatever the registry says now.
	 *
	 * @param Item $item The item.
	 */
	private function acceptable( Item $item ): bool {
		$patch = array();

		foreach ( $item->fields as $field ) {
			if ( $field->changes() ) {
				$patch[ $field->field ] = $field->after;
			}
		}

		if ( WriteContext::ROLLBACK === $this->source ) {
			$custom = AllowedVariables::shaped( $patch );
		} else {
			$custom = null === $this->variables ? array() : $this->variables->for_object( $item->object_type, $item->object_id );
		}

		return array() === MetaSchema::validate( $patch, $custom ) && MetaSchema::normalize_patch( $patch ) === $patch;
	}

	/**
	 * Writes the values after of the item, only while its fields hold the values before.
	 *
	 * @param Item                 $item  The item, claimed by the batch.
	 * @param array<string, mixed> $fence The fence of the batch.
	 */
	public function apply( Item $item, array $fence ): WriteResult {
		// The batch judged the item when it was planned and claimed; the object and the mappings may have changed since (the first write of a batch runs hooks of other plugins and may change
		// the post type of the next object or the settings), so the values are judged again, right before they are written, against the type and the mappings of this moment.
		if ( ! $this->acceptable( $item ) ) {
			return WriteResult::of( WriteResult::FAILED, Code::INVALID_VALUE );
		}

		$state = $this->read( $item );

		if ( '' !== $state['blocked'] ) {
			return WriteResult::unreadable( $state['blocked'], true );
		}

		$patch = array();

		foreach ( $item->fields as $field ) {
			if ( ! $field->changes() ) {
				continue;
			}

			$current = $state['doc'][ $field->field ] ?? null;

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

		return $this->write( $item, $state, $patch, $fence );
	}

	/**
	 * Takes back what the operation wrote: the fields that still hold the value after go back to the value before; the others are left.
	 *
	 * @param Item                 $item  The item, claimed by the batch.
	 * @param array<string, mixed> $fence The fence of the batch.
	 */
	public function rollback( Item $item, array $fence ): WriteResult {
		$state = $this->read( $item );

		if ( '' !== $state['blocked'] ) {
			return WriteResult::unreadable( $state['blocked'], true );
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

			$current = $state['doc'][ $field->field ] ?? null;

			if ( Canon::same( $current, $field->after ) ) {
				$patch[ $field->field ] = $field->before;
				$fields[]               = $field->with_undo( FieldChange::UNDO_RESTORED );
				++$restored;
			} elseif ( Canon::same( $current, $field->before ) ) {
				// Somebody (or an earlier attempt that did not get to settle) already put the value back: there is nothing to write for this field.
				$fields[] = $field->with_undo( FieldChange::UNDO_RESTORED );
				++$restored;
			} else {
				$fields[] = $field->with_undo( FieldChange::UNDO_CONFLICT );
				++$conflicts;
			}
		}

		if ( array() === $patch ) {
			if ( 0 === $conflicts ) {
				return WriteResult::rolled_back( WriteResult::UNCHANGED, Code::NO_CHANGE, $fields, '', false );
			}

			return WriteResult::rolled_back( $restored > 0 ? WriteResult::PARTIAL : WriteResult::CONFLICT, Code::FIELD_CONFLICT, $fields, '', false );
		}

		$written = $this->write( $item, $state, $patch, $fence );

		if ( WriteResult::WRITTEN !== $written->status ) {
			return $written;
		}

		return WriteResult::rolled_back( $conflicts > 0 ? WriteResult::PARTIAL : WriteResult::RESTORED, $conflicts > 0 ? Code::FIELD_CONFLICT : '', $fields, $written->row_hash, $written->events );
	}

	/**
	 * Judges an item that a run claimed and never settled.
	 *
	 * @param Item $item The item.
	 */
	public function recover( Item $item ): WriteResult {
		$state = $this->read( $item );

		if ( '' !== $state['blocked'] ) {
			return WriteResult::unreadable( $state['blocked'], false );
		}

		$all_after  = true;
		$all_before = true;
		$changed    = 0;

		foreach ( $item->fields as $field ) {
			if ( ! $field->changes() ) {
				continue;
			}

			++$changed;

			$current = $state['doc'][ $field->field ] ?? null;

			$all_after  = $all_after && Canon::same( $current, $field->after );
			$all_before = $all_before && Canon::same( $current, $field->before );
		}

		if ( 0 === $changed || $all_before ) {
			return WriteResult::of( WriteResult::NOT_WRITTEN, Code::RECOVERED_UNDONE );
		}

		if ( $all_after ) {
			return WriteResult::written( $state['meta_id'], Canon::raw_hash( $state['raw'] ), false );
		}

		return WriteResult::of( WriteResult::AMBIGUOUS, Code::AMBIGUOUS );
	}

	/**
	 * Merges a patch into the document that was read and writes the result with one conditional statement.
	 *
	 * @param Item                                                                                                                                                                           $item  The item.
	 * @param array{blocked: string, rows: list<array{meta_id: int, object_id: int, meta_key: string, meta_value: string}>, meta_id: int, raw: string|null, doc: array<string, string|bool>} $state The state that was read.
	 * @param array<string, string|bool|null>                                                                                                                                                $patch The fields to change; null unsets.
	 * @param array<string, mixed>                                                                                                                                                           $fence The fence of the batch.
	 */
	private function write( Item $item, array $state, array $patch, array $fence ): WriteResult {
		$merged = MetaSchema::merge( $state['doc'], $patch );
		$stored = MetaSchema::to_stored( $merged );

		// The document must read back as itself: a value the schema would change on its way in is never written.
		if ( MetaSchema::from_stored( $stored ) !== $merged ) {
			return WriteResult::of( WriteResult::FAILED, Code::INVALID_VALUE );
		}

		$new_raw = array() === $stored ? null : maybe_serialize( $stored );
		$result  = RowWriter::put( $item->object_type, $item->object_id, OwnedData::META_KEY, $state['meta_id'], $state['raw'], $new_raw, $fence, $this->clock );

		if ( WriteResult::WRITTEN !== $result->status ) {
			return $result;
		}

		// A write that stands next to a second row (see RowWriter) is not announced: what the document holds now is not known.
		$events = '' === $result->code ? $this->announce( $item, $state['doc'], $merged, (string) ( $fence['operation'] ?? '' ) ) : false;

		return WriteResult::written( $result->ref, $result->row_hash, $events, $result->code );
	}

	/**
	 * Reads the row of the key of the object fresh from the database, with the decision about writing it and the document it holds.
	 *
	 * @param Item $item The item.
	 * @return array{blocked: string, rows: list<array{meta_id: int, object_id: int, meta_key: string, meta_value: string}>, meta_id: int, raw: string|null, doc: array<string, string|bool>}
	 */
	private function read( Item $item ): array {
		$empty = array(
			'blocked' => '',
			'rows'    => array(),
			'meta_id' => 0,
			'raw'     => null,
			'doc'     => array(),
		);

		$problem = $this->object_problem( $item );

		if ( '' !== $problem ) {
			return array_replace( $empty, array( 'blocked' => $problem ) );
		}

		$rows = VerifiedReads::meta_rows_of_object( $item->object_type, $item->object_id, OwnedData::META_KEY );

		// A database that could not be asked is not "there is no document": the item is neither judged nor written (Code::READ_FAILED).
		if ( null === $rows ) {
			return array_replace( $empty, array( 'blocked' => Code::READ_FAILED ) );
		}

		if ( count( $rows ) > 1 ) {
			return array_replace( $empty, array( 'blocked' => Code::DUPLICATE_ROWS ) );
		}

		if ( array() === $rows ) {
			return $empty;
		}

		// Plain data only: the stored text is decoded without ever building a class from it, before the version and the schema are looked at; a text that cannot be
		// read as plain data is a damaged document (never an absent one).
		$decoded = SafeData::stored( $rows[0]['meta_value'] );

		if ( ! $decoded['ok'] ) {
			return array_replace( $empty, array( 'blocked' => Code::CORRUPT_DOCUMENT ) );
		}

		$value    = $decoded['value'];
		$decision = Versioning::meta( $value, true );

		if ( $decision->is_blocked() ) {
			return array_replace( $empty, array( 'blocked' => self::blocked_code( $decision ) ) );
		}

		return array(
			'blocked' => '',
			'rows'    => $rows,
			'meta_id' => $rows[0]['meta_id'],
			'raw'     => $rows[0]['meta_value'],
			'doc'     => MetaSchema::from_stored( $value ),
		);
	}

	/**
	 * The Code word of a decision that blocks writing.
	 *
	 * @param VersionDecision $decision A blocked decision.
	 */
	private static function blocked_code( VersionDecision $decision ): string {
		return match ( $decision->code ) {
			VersionDecision::FUTURE_VERSION => Code::FUTURE_DOCUMENT,
			VersionDecision::CORRUPT_DOCUMENT => Code::CORRUPT_DOCUMENT,
			default => Code::BLOCKED_DOCUMENT,
		};
	}

	/**
	 * Whether the object of an item exists and is of a supported type: the Code word of the problem, empty for none.
	 *
	 * @param Item $item The item.
	 */
	private function object_problem( Item $item ): string {
		if ( Item::OBJECT_POST === $item->object_type ) {
			$post = $item->object_id > 0 ? get_post( $item->object_id ) : null;

			if ( ! $post instanceof WP_Post ) {
				return Code::OBJECT_MISSING;
			}

			return $this->support->supports_post_type( $post->post_type ) ? '' : Code::NOT_SUPPORTED;
		}

		if ( Item::OBJECT_TERM === $item->object_type ) {
			$term = $item->object_id > 0 && '' !== $item->key ? get_term( $item->object_id, $item->key ) : null;

			if ( ! $term instanceof WP_Term ) {
				return Code::OBJECT_MISSING;
			}

			return $this->support->supports_taxonomy( $item->key ) ? '' : Code::NOT_SUPPORTED;
		}

		return Code::NOT_SUPPORTED;
	}

	/**
	 * Tells the listeners that the stored document of an object changed, after the write: the same action the repository of the product fires, with the
	 * normalised document before and after. A handler that throws does not undo the write.
	 *
	 * @param Item                       $item      The item.
	 * @param array<string, string|bool> $before    The normalised document before.
	 * @param array<string, string|bool> $after     The normalised document after.
	 * @param string                     $operation The operation identifier.
	 * @return bool Whether every handler ran without an error.
	 */
	private function announce( Item $item, array $before, array $after, string $operation ): bool {
		if ( $before === $after ) {
			return true;
		}

		try {
			WriteContext::run(
				$this->source,
				$operation,
				static function () use ( $item, $before, $after ): void {
					do_action( Names::EVENT_META_WRITTEN, $item->object_type, $item->object_id, $before, $after ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- The product's own action, named once in Names and fired by the repository of the product for the same event with the same arguments.
				}
			);
		} catch ( Throwable ) {
			return false;
		}

		return true;
	}
}
