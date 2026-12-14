<?php
/**
 * Limits a target of the engine to what an approved AI suggestion may write, and never lets a failed write of it stand as "not written" when that is not known.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use Closure;
use MagneroSEO\Domain\AI\Kind;
use MagneroSEO\Domain\Portability\Canon;
use MagneroSEO\Domain\Portability\Code;
use MagneroSEO\Domain\Portability\FieldChange;
use MagneroSEO\Domain\Portability\Item;
use Throwable;

/**
 * The target behind the keys "seo:ai" and "schema:ai" of Targets: the ordinary target of its document (the SEO document, the typed schema entries) wrapped so that an operation of the kind "ai" can reach NOTHING but what a
 * suggestion is allowed to change, whatever plan it was made from:
 *
 *  - the SEO document: exactly one field, "title" or "description", set to a text (every other field of the document, the robots directives included, stays exactly as it is stored; the inner target keeps them);
 *  - a same-value journal row: a guarded fresh read only, without apply, rollback or write-recovery inference; existing schema enabled state is preserved;
 *  - changed typed schema entries: exactly one NEW entry of the type FAQPage or HowTo, SWITCHED OFF (nothing unreviewed is ever printed by itself), with nothing before it;
 *  - the alternative text of an attachment (mode ALT): exactly one row of the typed target "attachment_alt", field "alt", whose value after is the canonical wrapped value of a new text (or byte-identical to the value
 *    before for a read-only row). A document mode that is none of the three refuses every item.
 *
 * An item that is anything else is refused before anything is read or written (INVALID_VALUE), for the engine's check at the claim as much as for the write. The rest is delegated as it is: the snapshot, the recovery of a
 * claimed item and the take-back go to the inner target.
 *
 * One more thing is added, because the engine settles an item that FAILED as "the write did not happen, it can be tried again": a write that failed by a database or service error (Code::WRITE_FAILED) is looked at again
 * through the inner target's recovery, which judges from the stored values alone. If they are the values after, the write happened (it is answered as written, without its announcement); if they are the values before, it
 * did not (the failure stands); if they are anything else, it is not known, and the answer is a failure that says so (Code::AMBIGUOUS), which the writer of the suggestion never treats as "nothing was written". A failure
 * that happened before anything was attempted (a read that failed) is passed on unchanged.
 */
final class AiTarget implements Target {

	/**
	 * The document the target is for: the SEO document of a post.
	 */
	public const SEO = 'seo';

	/**
	 * The document the target is for: the typed schema entries of a post.
	 */
	public const SCHEMA = 'schema';

	/**
	 * The document the target is for: the alternative text of an attachment (the typed target "attachment_alt").
	 */
	public const ALT = 'alt';

	/**
	 * Creates the target.
	 *
	 * @param Target       $inner     The target that really reads and writes the document.
	 * @param string       $document  SEO, SCHEMA or ALT.
	 * @param Closure|null $may_write Live draft claim and freshness check; null closes the write path.
	 *
	 * @phpstan-param (Closure(Item, array<string, mixed>): string)|null $may_write
	 */
	public function __construct(
		private readonly Target $inner,
		private readonly string $document,
		private readonly ?Closure $may_write = null,
	) {
	}

	/**
	 * The values the document holds now for the fields of an item; refused for an item that a suggestion may not write.
	 *
	 * @param Item $item The item.
	 * @return array{status: string, code: string, values: array<string, mixed>}
	 */
	public function snapshot( Item $item ): array {
		if ( ! $this->allows( $item ) ) {
			return array(
				'status' => 'blocked',
				'code'   => Code::INVALID_VALUE,
				'values' => array(),
			);
		}

		return $this->inner->snapshot( $item );
	}

	/**
	 * Whether the item can be written: it is what a suggestion may write, and the inner target accepts it.
	 *
	 * @param Item $item The item.
	 */
	public function validate( Item $item ): string {
		return $this->allows( $item ) ? $this->inner->validate( $item ) : Code::INVALID_VALUE;
	}

	/**
	 * Writes the item, only when it is what a suggestion may write.
	 *
	 * @param Item                 $item  The item, claimed by the batch.
	 * @param array<string, mixed> $fence The fence of the batch.
	 */
	public function apply( Item $item, array $fence ): WriteResult {
		if ( ! $this->allows( $item ) ) {
			return WriteResult::of( WriteResult::BLOCKED, Code::INVALID_VALUE );
		}

		if ( null === $this->may_write ) {
			return WriteResult::of( WriteResult::BLOCKED, Code::UNAVAILABLE );
		}

		try {
			$refused = ( $this->may_write )( $item, $fence );
		} catch ( Throwable ) {
			return WriteResult::of( WriteResult::BLOCKED, Code::READ_FAILED );
		}

		if ( '' !== $refused ) {
			return WriteResult::of( WriteResult::BLOCKED, Code::is_known( $refused ) ? $refused : Code::FORBIDDEN );
		}

		if ( AiPlanner::unchanged( $item ) ) {
			return $this->already_current( $item );
		}

		try {
			$result = $this->inner->apply( $item, $fence );
		} catch ( Throwable ) {
			$result = WriteResult::of( WriteResult::FAILED, Code::WRITE_FAILED );
		}

		if ( WriteResult::FAILED !== $result->status || Code::WRITE_FAILED !== $result->code ) {
			return $result;
		}

		try {
			$judged = $this->inner->recover( $item );
		} catch ( Throwable ) {
			return WriteResult::of( WriteResult::FAILED, Code::AMBIGUOUS );
		}

		return match ( $judged->status ) {
			WriteResult::WRITTEN => WriteResult::written( $judged->ref, $judged->row_hash, false ),
			WriteResult::NOT_WRITTEN => $result,
			default => WriteResult::of( WriteResult::FAILED, Code::AMBIGUOUS ),
		};
	}

	/**
	 * Takes back what the operation wrote (the inner target decides, field by field or entry by entry).
	 *
	 * @param Item                 $item  The item, claimed by the batch.
	 * @param array<string, mixed> $fence The fence of the batch.
	 */
	public function rollback( Item $item, array $fence ): WriteResult {
		if ( AiPlanner::unchanged( $item ) ) {
			return WriteResult::of( $this->allows( $item ) ? WriteResult::UNCHANGED : WriteResult::BLOCKED, $this->allows( $item ) ? Code::NO_CHANGE : Code::INVALID_VALUE );
		}
		if ( $this->closed() && ! $this->allows( $item ) ) {
			return WriteResult::of( WriteResult::BLOCKED, Code::INVALID_VALUE );
		}
		return $this->inner->rollback( $item, $fence );
	}

	/**
	 * Judges an item that a run claimed and never settled, from the stored values alone.
	 *
	 * @param Item $item The item.
	 */
	public function recover( Item $item ): WriteResult {
		if ( AiPlanner::unchanged( $item ) ) {
			// This branch can only read. Never infer WRITTEN from equal before/after values after a lost acknowledgement.
			return WriteResult::of( $this->allows( $item ) ? WriteResult::NOT_WRITTEN : WriteResult::BLOCKED, $this->allows( $item ) ? Code::RECOVERED_UNDONE : Code::INVALID_VALUE );
		}
		if ( $this->closed() && ! $this->allows( $item ) ) {
			return WriteResult::of( WriteResult::BLOCKED, Code::INVALID_VALUE );
		}
		return $this->inner->recover( $item );
	}

	/**
	 * Whether the take-back and the recovery of this target judge the item themselves before they reach the inner target: the alternative text and every document mode that is not one of the two documents of
	 * the first families. (The SEO and schema documents delegate those two calls as they always did.)
	 */
	private function closed(): bool {
		return self::SEO !== $this->document && self::SCHEMA !== $this->document;
	}

	/**
	 * Revalidates a no-op through fresh storage without ever reaching an inner writer.
	 *
	 * @param Item $item Guarded same-value item.
	 */
	private function already_current( Item $item ): WriteResult {
		try {
			$snapshot = $this->inner->snapshot( $item );
		} catch ( Throwable ) {
			return WriteResult::of( WriteResult::BLOCKED, Code::READ_FAILED );
		}
		if ( 'ok' !== $snapshot['status'] ) {
			return WriteResult::of( WriteResult::BLOCKED, Code::is_known( $snapshot['code'] ) ? $snapshot['code'] : Code::READ_FAILED );
		}
		$field = $item->fields[0];
		if ( ! array_key_exists( $field->field, $snapshot['values'] ) ) {
			return WriteResult::of( WriteResult::BLOCKED, Code::READ_FAILED );
		}
		return Canon::same( $snapshot['values'][ $field->field ], $field->after )
			? WriteResult::of( WriteResult::UNCHANGED, Code::ALREADY_CURRENT )
			: WriteResult::of( WriteResult::CONFLICT, Code::STALE_FIELD );
	}

	/**
	 * The one field of an item, or null when what stands at index 0 is not a FieldChange (absent, as in a list that is not a list, or another value). The constructor of Item has a native array and does not enforce the
	 * element type or the index, so the field is judged here as a raw element, whatever the PHPDoc of Item says; nothing is read from a field that is not a FieldChange.
	 *
	 * @param Item $item The item (its count of fields was proven to be 1).
	 */
	private static function sole_field( Item $item ): ?FieldChange {
		$fields = self::untyped( $item->fields );
		$field  = is_array( $fields ) ? ( $fields[0] ?? null ) : null;

		return $field instanceof FieldChange ? $field : null;
	}

	/**
	 * Gives a value back as it is, typed as what it really is at this boundary: anything.
	 *
	 * @param mixed $value The value.
	 */
	private static function untyped( mixed $value ): mixed {
		return $value;
	}

	/**
	 * Whether an item is one that a suggestion may write through this target.
	 *
	 * @param Item $item The item.
	 */
	private function allows( Item $item ): bool {
		if ( WriteContext::AI !== ( $item->source['p'] ?? null ) || Item::OBJECT_POST !== $item->object_type || $item->object_id < 1 || '' !== $item->key || 1 !== count( $item->fields ) ) {
			return false;
		}

		$field = self::sole_field( $item );

		if ( null === $field ) {
			return false;
		}

		if ( self::SEO === $this->document ) {
			return Item::TARGET_SEO === $item->target && in_array( $field->field, array( Kind::TITLE, Kind::DESCRIPTION ), true ) && is_string( $field->after ) && '' !== $field->after && ( null === $field->before || is_string( $field->before ) );
		}

		if ( self::ALT === $this->document ) {
			return $this->allows_alt( $item, $field );
		}

		if ( self::SCHEMA !== $this->document ) {
			return false;
		}

		if ( Item::TARGET_SCHEMA !== $item->target || 'doc' !== $field->field || ( null !== $field->before && ! AiPlanner::unchanged( $item ) ) || ! is_string( $field->after ) ) {
			return false;
		}

		$list = json_decode( $field->after, true, 12 );

		if ( ! is_array( $list ) || ! array_is_list( $list ) || 1 !== count( $list ) || ! is_array( $list[0] ) ) {
			return false;
		}

		$types = array( Kind::schema_type( Kind::FAQ ), Kind::schema_type( Kind::HOWTO ) );

		return in_array( $list[0]['type'] ?? null, $types, true ) && ( false === ( $list[0]['enabled'] ?? null ) || ( AiPlanner::unchanged( $item ) && is_bool( $list[0]['enabled'] ?? null ) ) ) && Canon::encode( $list ) === $field->after;
	}

	/**
	 * Whether an item is the one alternative text row of an attachment that a suggestion may write: the typed target, the one field "alt", a value after that is a valid wrapped value and a value before that is null or one.
	 * A row that changes the cell must carry the canonical wrapped value of its new text and a value before that is not the same text; a read-only row is byte-identical on both sides. Nothing else passes.
	 *
	 * @param Item        $item  The item (its source, object, key and field count have been judged).
	 * @param FieldChange $field The one field of the item.
	 */
	private function allows_alt( Item $item, FieldChange $field ): bool {
		if ( Item::TARGET_ALT !== $item->target || AltTarget::FIELD !== $field->field || 'ai:' . Kind::ALT !== $field->source_key || 'a' !== $field->source_state ) {
			return false;
		}

		// The identity of the source is read before the live guard is asked (the guard reads the draft by it): the draft and the site as numbers, the home hash as a text, and the one key list a plan writes.
		$source = $item->source;

		if ( ! is_int( $source['so'] ?? null ) || $source['so'] < 1 || ! is_int( $source['sb'] ?? null ) || $source['sb'] < 1 || ! is_string( $source['sh'] ?? null ) || '' === $source['sh'] || array( 'ai:' . Kind::ALT ) !== ( $source['sk'] ?? null ) ) {
			return false;
		}

		$after = AltValue::from_value( $field->after );

		if ( null === $after || ( null !== $field->before && null === AltValue::from_value( $field->before ) ) ) {
			return false;
		}

		if ( AiPlanner::unchanged( $item ) ) {
			return true;
		}

		return Canon::same( $field->after, AltValue::for_text( $after['text'] ) ) && ( null === $field->before || AltValue::from_value( $field->before )['text'] !== $after['text'] );
	}
}
