<?php
/**
 * The alternative text of an attachment as the one core-owned target an approved AI suggestion may write, with exact rollback.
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
use MagneroSEO\Infrastructure\Queue\Clock;
use WP_Post;

/**
 * The target behind the keys "attachment_alt:ai" and "attachment_alt:rollback" of Targets. It reads and writes ONE row of ONE kind of object and nothing else: the meta "_wp_attachment_image_alt" of a post
 * whose type is "attachment". The key is fixed here (no key, table or SQL comes from an item or a person); the item is the target "attachment_alt" of an operation of the kind "ai", object type post, a positive
 * ID, no key, source provider "ai" and exactly ONE field, "alt". An item of any other shape is refused (INVALID_VALUE) at every public entry, the snapshot, the check, the write, the take-back and the
 * recovery included: Item::make() does not judge it.
 *
 * The value of the field is null (no row) or the value of AltValue (the exact cell and its text). A missing row and an existing empty row are two values; a row that cannot be proven (the database could
 * not be asked, the cell is over the bound, the answer is not the answer of this statement) is never a missing row, and neither is a second row (DUPLICATE_ROWS). The row is read fresh through
 * VerifiedReads, bounded by Capacity::SOURCE_VALUE_BYTES, never through the meta cache, and every decision below compares the exact bytes of the cell:
 *
 *  - apply writes only while the cell is exactly the value before (a missing row for a null before), with the same one conditional statement as the other documents (RowWriter: the row found by its meta ID
 *    and its object, the exact bytes, the fence of the run, the lease read right before it). A cell that already is the value after is UNCHANGED; anything else is a CONFLICT, so a text that a person wrote after
 *    the preview or after the write is never replaced. A read-only row (the value before is byte for byte the value after, a legacy cell included) is accepted as it is and can only answer UNCHANGED or CONFLICT: it never reaches the writer. A write whose outcome is not known is answered as RowWriter answers it (FAILED, READ_FAILED, READBACK_UNKNOWN) and is never repeated here;
 *  - rollback puts the exact old cell back (or deletes the row when there was none) only while the cell is still exactly the value after; one that already is the value before is UNCHANGED, any other cell
 *    (a person edited it, even to an unusable value) is a CONFLICT and is left alone. A long old text, with markup, is restored byte for byte: the 200 characters rule judges only a NEW text;
 *  - recover writes nothing: the exact value before is "not written", the exact value after is "written" with the meta ID and the hash of the cell that is there, anything else is "ambiguous". A person (or
 *    another writer) who recreates exactly these bytes cannot be told from this operation; nothing here claims to.
 *
 * The cache of the meta rows of the post is cleared by the statement itself (FencedSql). No action of the product is announced: the attachment has no product document and no revision, so the journal of the
 * operation is the history of this change, and "events" is false in every answer. The plugin's own registry of owned data does not list this key: it is data of WordPress.
 */
final class AltTarget implements Target {

	/**
	 * The one meta key of the target.
	 */
	public const META_KEY = '_wp_attachment_image_alt';

	/**
	 * The one field of the item.
	 */
	public const FIELD = 'alt';

	/**
	 * Creates the target.
	 *
	 * @param Clock $clock The clock (the lease of a batch is read from it right before the write).
	 */
	public function __construct( private readonly Clock $clock ) {
	}

	/**
	 * The text the row of the attachment holds now: null for no row, else the value of AltValue.
	 *
	 * @param Item $item The item.
	 * @return array{status: string, code: string, values: array<string, mixed>}
	 */
	public function snapshot( Item $item ): array {
		$blocked = array(
			'status' => 'blocked',
			'code'   => Code::INVALID_VALUE,
			'values' => array(),
		);

		if ( ! self::has_shape( $item ) ) {
			return $blocked;
		}

		$state = $this->read( $item );

		if ( '' !== $state['blocked'] ) {
			return array_replace( $blocked, array( 'code' => $state['blocked'] ) );
		}

		$value = null === $state['raw'] ? null : AltValue::from_raw( $state['raw'] );

		// A cell that is there and cannot be read as a text is neither "missing" nor a baseline to plan from.
		if ( null !== $state['raw'] && null === $value ) {
			return array_replace( $blocked, array( 'code' => Code::CORRUPT_DOCUMENT ) );
		}

		return array(
			'status' => 'ok',
			'code'   => '',
			'values' => array( self::FIELD => $value ),
		);
	}

	/**
	 * Whether the item can be written in the form it was planned: its shape, its new text (exactly what a suggestion may write, nothing changed on the way in), its value before, the size of its journal row,
	 * and an attachment whose row can be read for certain.
	 *
	 * @param Item $item The item.
	 * @return string The Code word of the problem, empty when the item can be written.
	 */
	public function validate( Item $item ): string {
		$plan = $this->judge( $item, true );

		if ( is_string( $plan ) ) {
			return $plan;
		}

		return $this->read( $item )['blocked'];
	}

	/**
	 * Writes the new text, only while the row holds exactly the value before and the fence is open.
	 *
	 * @param Item                 $item  The item, claimed by the batch.
	 * @param array<string, mixed> $fence The fence of the batch.
	 */
	public function apply( Item $item, array $fence ): WriteResult {
		$plan = $this->judge( $item, true );

		if ( is_string( $plan ) ) {
			return WriteResult::of( WriteResult::BLOCKED, $plan );
		}

		$state = $this->read( $item );

		if ( '' !== $state['blocked'] ) {
			return WriteResult::unreadable( $state['blocked'], true );
		}

		if ( self::holds( $state['raw'], $plan['after'] ) ) {
			return WriteResult::of( WriteResult::UNCHANGED, Code::ALREADY_CURRENT );
		}

		if ( ! self::holds( $state['raw'], $plan['before'] ) ) {
			return WriteResult::of( WriteResult::CONFLICT, Code::STALE_FIELD );
		}

		return RowWriter::put( 'post', $item->object_id, self::META_KEY, $state['meta_id'], $state['raw'], $plan['after']['raw'], $fence, $this->clock );
	}

	/**
	 * Takes the new text back: the exact old cell returns (or the row is deleted when there was none) only while the row still holds exactly the value after.
	 *
	 * @param Item                 $item  The item, claimed by the batch.
	 * @param array<string, mixed> $fence The fence of the batch.
	 */
	public function rollback( Item $item, array $fence ): WriteResult {
		$plan = $this->judge( $item, false );

		if ( is_string( $plan ) ) {
			return WriteResult::of( WriteResult::BLOCKED, $plan );
		}

		$field = $item->fields[0];

		// Nothing to take back is still judged on the ACTUAL object: a missing post or a post that is not an attachment is never answered as "unchanged".
		if ( ! $field->changes() || FieldChange::UNDO_RESTORED === $field->undo ) {
			$refused = self::object_refusal( $item );

			return '' === $refused ? WriteResult::rolled_back( WriteResult::UNCHANGED, Code::NO_CHANGE, array( $field ), '', false ) : WriteResult::of( WriteResult::BLOCKED, $refused );
		}

		$state = $this->read( $item );

		if ( '' !== $state['blocked'] ) {
			return WriteResult::unreadable( $state['blocked'], true );
		}

		if ( self::holds( $state['raw'], $plan['after'] ) ) {
			$result = RowWriter::put( 'post', $item->object_id, self::META_KEY, $state['meta_id'], $state['raw'], null === $plan['before'] ? null : $plan['before']['raw'], $fence, $this->clock );

			if ( WriteResult::WRITTEN !== $result->status ) {
				return $result;
			}

			return WriteResult::rolled_back( WriteResult::RESTORED, '', array( $field->with_undo( FieldChange::UNDO_RESTORED ) ), $result->row_hash, false );
		}

		if ( self::holds( $state['raw'], $plan['before'] ) ) {
			return WriteResult::rolled_back( WriteResult::UNCHANGED, Code::NO_CHANGE, array( $field->with_undo( FieldChange::UNDO_RESTORED ) ), '', false );
		}

		return WriteResult::rolled_back( WriteResult::CONFLICT, Code::FIELD_CONFLICT, array( $field->with_undo( FieldChange::UNDO_CONFLICT ) ), '', false );
	}

	/**
	 * Judges an item that a run claimed and never settled, from the stored cell alone. Nothing is written.
	 *
	 * @param Item $item The item.
	 */
	public function recover( Item $item ): WriteResult {
		$plan = $this->judge( $item, false );

		if ( is_string( $plan ) ) {
			return WriteResult::of( WriteResult::BLOCKED, $plan );
		}

		$state = $this->read( $item );

		if ( '' !== $state['blocked'] ) {
			return WriteResult::unreadable( $state['blocked'], false );
		}

		if ( ! $item->fields[0]->changes() || self::holds( $state['raw'], $plan['before'] ) ) {
			return WriteResult::of( WriteResult::NOT_WRITTEN, Code::RECOVERED_UNDONE );
		}

		if ( self::holds( $state['raw'], $plan['after'] ) ) {
			return WriteResult::written( $state['meta_id'], Canon::raw_hash( $state['raw'] ), false );
		}

		return WriteResult::of( WriteResult::AMBIGUOUS, Code::AMBIGUOUS );
	}

	/**
	 * Whether a stored cell is exactly a value: no row for a null value, else the same bytes.
	 *
	 * @param string|null                           $raw   The exact cell, null when there is no row.
	 * @param array{text: string, raw: string}|null $value The value.
	 */
	private static function holds( ?string $raw, ?array $value ): bool {
		return null === $value ? null === $raw : $raw === $value['raw'];
	}

	/**
	 * Whether an item has the one shape of this target: the target "attachment_alt", a post with a positive ID, no key, the provider "ai" and exactly the one field "alt".
	 *
	 * @param Item $item The item.
	 */
	private static function has_shape( Item $item ): bool {
		// An item that was built by hand can have no source, a sparse list or something that is not a field (Item::make() judges none of it): each is refused, without a warning and without a type error.
		$first = $item->fields[0] ?? null;

		return Item::TARGET_ALT === $item->target
			&& Item::OBJECT_POST === $item->object_type
			&& $item->object_id > 0
			&& '' === $item->key
			&& WriteContext::AI === ( $item->source['p'] ?? null )
			&& 1 === count( $item->fields )
			&& $first instanceof FieldChange
			&& self::FIELD === $first->field;
	}

	/**
	 * Why the object of an item cannot be judged, empty when it is an existing attachment (the actual post, never the word of the item).
	 *
	 * @param Item $item The item (its shape has been judged).
	 */
	private static function object_refusal( Item $item ): string {
		$post = get_post( $item->object_id );

		if ( ! $post instanceof WP_Post ) {
			return Code::OBJECT_MISSING;
		}

		return 'attachment' === $post->post_type ? '' : Code::NOT_SUPPORTED;
	}

	/**
	 * The values of an item, or the Code word of what is wrong with it: the shape, the value after (a value of AltValue and, for a write, exactly the value a new text makes), the value before (null or a value of
	 * AltValue, never judged by the rule of a new text) and, for a write, the size of the journal row of the item (nothing is cut, no limit is raised).
	 *
	 * @param Item $item     The item.
	 * @param bool $writable Whether the item is judged for a write (the rule of a new text and the size) and not for a take-back or a recovery of what the journal already holds.
	 * @return array{before: array{text: string, raw: string}|null, after: array{text: string, raw: string}}|string
	 */
	private function judge( Item $item, bool $writable ): array|string {
		if ( ! self::has_shape( $item ) ) {
			return Code::INVALID_VALUE;
		}

		$field = $item->fields[0];

		$after = AltValue::from_value( $field->after );

		if ( null === $after ) {
			return Code::INVALID_VALUE;
		}

		$before = null;

		if ( null !== $field->before ) {
			$before = AltValue::from_value( $field->before );

			if ( null === $before ) {
				return Code::INVALID_VALUE;
			}
		}

		// The one exception to "a new text is exactly what a suggestion may write": a read-only row whose value after is byte for byte the value before (a legacy cell included). It changes nothing and apply() never
		// reaches the writer for it; every row that changes the cell still needs the exact canonical value of its new text.
		$same = null !== $before && $before === $after;

		if ( $writable && ! $same && AltValue::for_text( $after['text'] ) !== $after ) {
			return Code::INVALID_VALUE;
		}

		// Both cells and both texts are in the journal row, and a JSON text is longer than the bytes it holds: a row that is over the bound is refused before anything is journalled.
		if ( $writable && $item->size() > Capacity::ITEM_BYTES ) {
			return Code::ITEM_TOO_LARGE;
		}

		return array(
			'before' => $before,
			'after'  => $after,
		);
	}

	/**
	 * Reads the row of the attachment fresh from the database: whether the item can be judged at all and the exact cell.
	 *
	 * @param Item $item The item (its shape has been judged).
	 * @return array{blocked: string, meta_id: int, raw: string|null}
	 */
	private function read( Item $item ): array {
		$none = array(
			'blocked' => '',
			'meta_id' => 0,
			'raw'     => null,
		);

		$refused = self::object_refusal( $item );

		if ( '' !== $refused ) {
			return array_replace( $none, array( 'blocked' => $refused ) );
		}

		$rows = VerifiedReads::meta_rows_of_object( 'post', $item->object_id, self::META_KEY, Capacity::SOURCE_VALUE_BYTES );

		// A database that could not be asked (or a cell over the bound) is not "there is no text".
		if ( null === $rows ) {
			return array_replace( $none, array( 'blocked' => Code::READ_FAILED ) );
		}

		if ( count( $rows ) > 1 ) {
			return array_replace( $none, array( 'blocked' => Code::DUPLICATE_ROWS ) );
		}

		if ( array() === $rows ) {
			return $none;
		}

		return array(
			'blocked' => '',
			'meta_id' => $rows[0]['meta_id'],
			'raw'     => $rows[0]['meta_value'],
		);
	}
}
