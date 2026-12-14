<?php
/**
 * Plans the one item of the write of an approved AI suggestion, and says whether an operation is the one that was made for a draft.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use Closure;
use MagneroSEO\Domain\AI\Drafts;
use MagneroSEO\Domain\AI\Kind;
use MagneroSEO\Domain\AI\Suggestion;
use MagneroSEO\Domain\Portability\Canon;
use MagneroSEO\Domain\Portability\Capacity;
use MagneroSEO\Domain\Portability\Code;
use MagneroSEO\Domain\Portability\FieldChange;
use MagneroSEO\Domain\Portability\Item;
use MagneroSEO\Domain\Portability\Operation;
use MagneroSEO\Domain\Schema\Advanced\Entry;
use MagneroSEO\Domain\Schema\Advanced\Limits;
use MagneroSEO\Domain\Schema\Advanced\PostDocument;
use MagneroSEO\Infrastructure\WordPress\Local\JsonOption;
use Throwable;

/**
 * What an approved suggestion becomes in the engine of the portability family: ONE operation of the kind "ai" with ONE item, whose source is "ai" (the word that the rights, the revision history and the view read it by).
 *
 *  - The SEO title and the SEO description of a post are an item of the SEO document with ONE field ("title" or "description"): the value before is what the document holds now (null when the field is not set), the value
 *    after is the suggestion exactly as the validator accepted it. Every other field of the document is not in the item, so the target keeps it exactly as it is stored.
 *  - A FAQ and a how-to are an item of the typed schema entries of the post with ONE pseudo field "doc": before null, after the canonical text of ONE new entry of the type that the suggestion is for, read strictly by the
 *    typed model, SWITCHED OFF (an entry that is not enabled is never printed, so nothing unreviewed becomes a public fact by itself), with the next free identifier of the document. An entry the document already has (the
 *    same type and the same fields) is nothing to write, and the entries that are there are never touched.
 *
 * The planner asks, in this order, what the engine will ask again at the claim and at the write: the right of the person on that very post (and the content permission, because the item says "ai"), the document of the
 * post read fresh (a newer or a damaged document, two rows or a database that could not be asked refuse the plan with a reason) and the target's own judgement of the item. Nothing is written here.
 *  - The alternative text of an attachment is an item of the typed target "attachment_alt" with ONE field, "alt": the value before is null (no row) or the exact wrapped value of the cell now, the value after is the wrapped value
 *    of the validated suggestion (AltValue::for_text). It is planned only when the typed target was given (the image path is wired); otherwise the kind is not wired and is refused. When the cell already holds the same
 *    TEXT, the item is a read-only no-op whose value after is the exact wrapped value that is stored (a legacy serialized cell is never re-encoded by it).
 *
 * binds() is the other half: given an operation that a draft names, it says whether that operation is exactly the one that was prepared for that draft, that approval and that person, so that a retry never takes a journal
 * of something else for its own.
 *
 * @phpstan-import-type Draft from Drafts
 */
final class AiPlanner {

	/**
	 * The source word of every item of an operation of the kind "ai".
	 */
	public const SOURCE = 'ai';

	/**
	 * The field of the SEO document that each of the two plain kinds writes.
	 */
	public const SEO_FIELDS = array(
		Kind::TITLE       => 'title',
		Kind::DESCRIPTION => 'description',
	);

	/**
	 * Creates the planner.
	 *
	 * @param Target       $seo     The target that writes the SEO document for the kind "ai" (it answers the current value and judges the item).
	 * @param Target|null  $schema  The target that writes a schema entry for the kind "ai", null when the advanced schema is not wired.
	 * @param Closure|null $entries What is stored for the schema entries of a post (PostManagement::snapshot()), null when the advanced schema is not wired.
	 * @param Rights       $rights  Who may write what.
	 * @param int          $blog    The ID of this site.
	 * @param string       $site    The short hash of the home address of this site.
	 * @param Target|null  $alt     The typed target of the alternative text of an attachment (it answers the current value and judges the item), null when the image path is not wired.
	 *
	 * @phpstan-param (Closure(int): (array{state: string, revision: string, writable: bool, templates?: string, entries: array<int, array<string, mixed>>}|null))|null $entries
	 */
	public function __construct(
		private readonly Target $seo,
		private readonly ?Target $schema,
		private readonly ?Closure $entries,
		private readonly Rights $rights,
		private readonly int $blog,
		private readonly string $site,
		private readonly ?Target $alt = null,
	) {
	}

	/**
	 * Whether a kind can be planned at all: the title and the description always, a FAQ and a how-to only when the advanced schema is wired, the alternative text of an image only when its typed target was given.
	 *
	 * @param string $kind The kind.
	 */
	public function wires( string $kind ): bool {
		if ( isset( self::SEO_FIELDS[ $kind ] ) ) {
			return true;
		}

		if ( Kind::ALT === $kind ) {
			return null !== $this->alt;
		}

		return Kind::is_schema( $kind ) && null !== $this->schema && null !== $this->entries;
	}

	/**
	 * The request that is stored in the operation of a draft: it binds the operation to the draft, to what was approved (the digest of the draft: its suggestion and everything it was made from) and to the person who
	 * approved it, and holds no value. The identifier of the claim is not in it: the claim names the operation, not the other way round.
	 *
	 * @param array  $draft  The draft.
	 * @param string $digest The digest of the draft that was approved (Approval::digest()).
	 * @param int    $user   The person who approved it.
	 * @return array<string, mixed>
	 *
	 * @phpstan-param Draft $draft
	 */
	public static function request( array $draft, string $digest, int $user ): array {
		return array(
			'op'     => 'ai',
			'scope'  => Item::OBJECT_POST,
			'kind'   => $draft['kind'],
			'draft'  => $draft['id'],
			'object' => $draft['oid'],
			'digest' => $digest,
			'by'     => $user,
		);
	}

	/**
	 * Plans the item of a draft for the person who approves it. The answer carries the item, a Code word (why nothing can be written) and whether the object already holds exactly what the suggestion says (nothing to write).
	 *
	 * @param array                      $draft The draft.
	 * @param int                        $user  The person who approves it.
	 * @param list<array<string, mixed>> $reserved Earlier schema entries reserved by this batch.
	 * @param bool                       $include_unchanged Whether a batch needs an explicit read-only journal item.
	 * @return array{item: Item|null, code: string, unchanged: bool}
	 *
	 * @phpstan-param Draft $draft
	 */
	public function plan( array $draft, int $user, array $reserved = array(), bool $include_unchanged = false ): array {
		$none = array(
			'item'      => null,
			'code'      => '',
			'unchanged' => false,
		);
		$kind = $draft['kind'];

		if ( ! $this->wires( $kind ) ) {
			return array_replace( $none, array( 'code' => Code::UNAVAILABLE ) );
		}

		$made = Suggestion::from_stored( $draft['suggestion'] );

		if ( null === $made || $made->kind !== $kind || Kind::object_type( $kind ) !== $draft['otype'] || $draft['oid'] < 1 ) {
			return array_replace( $none, array( 'code' => Code::INVALID_VALUE ) );
		}

		if ( Kind::ALT === $kind ) {
			return $this->plan_alt( $draft, $made, $user, $include_unchanged );
		}

		return isset( self::SEO_FIELDS[ $kind ] ) ? $this->plan_seo( $draft, $made, $user, $include_unchanged ) : $this->plan_schema( $draft, $made, $user, $reserved, $include_unchanged );
	}

	/**
	 * Whether an operation is exactly the one that was prepared for a draft, an approval and a person: the empty text when it is, else a fixed word ("kind", "owner", "request" or "items") for what is not the same. An
	 * operation of another draft, of another approval (another digest, so another suggestion or another basis) or of another person is never taken for it, whatever identifier a claim holds.
	 *
	 * @param Operation $op     The operation.
	 * @param array     $draft  The draft.
	 * @param string    $digest The digest of the draft that was approved.
	 *
	 * @phpstan-param Draft $draft
	 */
	public function binds( Operation $op, array $draft, string $digest ): string {
		if ( ! $this->wires( $draft['kind'] ) || Operation::KIND_AI !== $op->kind || '' !== $op->provider || $op->blog !== $this->blog || $op->site !== $this->site ) {
			return 'kind';
		}

		$by = $op->request['by'] ?? null;

		if ( ! is_int( $by ) || $by !== $op->owner ) {
			return 'owner';
		}

		if ( ! Canon::same( $op->request, self::request( $draft, $digest, $by ) ) ) {
			return 'request';
		}

		$made = Suggestion::from_stored( $draft['suggestion'] );
		$item = 1 === count( $op->items ) ? $op->items[0] : null;

		if ( null === $made || null === $item || ! $this->is_item_of( $item, $draft, $made ) ) {
			return 'items';
		}

		return '';
	}

	/**
	 * Whether one item still contains exactly one reviewed suggestion. This grants no rights and validates no operation identity.
	 *
	 * @param Item  $item Planned or claimed item.
	 * @param array $draft Stored draft.
	 * @phpstan-param Draft $draft
	 */
	public function matches( Item $item, array $draft ): bool {
		$made = Suggestion::from_stored( $draft['suggestion'] );

		return $this->wires( $draft['kind'] ) && null !== $made && $made->kind === $draft['kind'] && $this->is_item_of( $item, $draft, $made );
	}

	/**
	 * Whether the stored object holds what the item wrote, read fresh through the target: "holds" (every field is the value after), "differs" (it is readable and holds something else, which a later writer may have done) or
	 * "unreadable" (the target could not say). Nothing is written.
	 *
	 * @param Item $item The item.
	 */
	public function readback( Item $item ): string {
		$target = match ( $item->target ) {
			Item::TARGET_SCHEMA => $this->schema,
			Item::TARGET_ALT => $this->alt,
			default => $this->seo,
		};

		if ( null === $target ) {
			return 'unreadable';
		}

		try {
			$snapshot = $target->snapshot( $item );
		} catch ( Throwable ) {
			return 'unreadable';
		}

		if ( 'ok' !== $snapshot['status'] ) {
			return 'unreadable';
		}

		foreach ( $item->fields as $field ) {
			if ( ! Canon::same( $snapshot['values'][ $field->field ] ?? null, $field->after ) ) {
				return 'differs';
			}
		}

		return 'holds';
	}

	/**
	 * Plans the title or the description.
	 *
	 * @param array      $draft The draft.
	 * @param Suggestion $made  The suggestion of the draft.
	 * @param int        $user  The person who approves it.
	 * @param bool       $include_unchanged Whether to return a same-value journal row.
	 * @return array{item: Item|null, code: string, unchanged: bool}
	 *
	 * @phpstan-param Draft $draft
	 */
	private function plan_seo( array $draft, Suggestion $made, int $user, bool $include_unchanged ): array {
		$none  = array(
			'item'      => null,
			'code'      => '',
			'unchanged' => false,
		);
		$field = self::SEO_FIELDS[ $draft['kind'] ];
		$after = $made->values[ $field ] ?? null;

		if ( ! is_string( $after ) || '' === $after ) {
			return array_replace( $none, array( 'code' => Code::INVALID_VALUE ) );
		}

		$shell   = $this->item( $draft, array( new FieldChange( $field, null, $after, 'ai:' . $field, 's' ) ) );
		$problem = $this->rights->refusal( $shell, $user );

		if ( '' !== $problem ) {
			return array_replace( $none, array( 'code' => $problem ) );
		}

		$snapshot = $this->seo->snapshot( $shell );

		if ( 'ok' !== $snapshot['status'] ) {
			return array_replace( $none, array( 'code' => $snapshot['code'] ) );
		}

		$before = $snapshot['values'][ $field ] ?? null;

		if ( Canon::same( $before, $after ) ) {
			return $this->already_current( $this->item( $draft, array( new FieldChange( $field, $before, $after, 'ai:' . $field, 's' ) ) ), $this->seo, $include_unchanged );
		}

		return $this->judged( $this->item( $draft, array( new FieldChange( $field, $before, $after, 'ai:' . $field, 's' ) ) ), $this->seo );
	}

	/**
	 * Plans the alternative text of an attachment: one wrapped value through the typed target. The right of the person is asked before the row is read, and a row that cannot be proven (unusable, duplicated, unreadable) is
	 * never an absence.
	 *
	 * @param array      $draft The draft.
	 * @param Suggestion $made  The suggestion of the draft.
	 * @param int        $user  The person who approves it.
	 * @param bool       $include_unchanged Whether to return a same-value journal row.
	 * @return array{item: Item|null, code: string, unchanged: bool}
	 *
	 * @phpstan-param Draft $draft
	 */
	private function plan_alt( array $draft, Suggestion $made, int $user, bool $include_unchanged ): array {
		$none = array(
			'item'      => null,
			'code'      => '',
			'unchanged' => false,
		);
		$text = $made->values[ AltTarget::FIELD ] ?? null;
		$new  = is_string( $text ) ? AltValue::for_text( $text ) : null;

		if ( null === $new ) {
			return array_replace( $none, array( 'code' => Code::INVALID_VALUE ) );
		}

		if ( null === $this->alt ) {
			return array_replace( $none, array( 'code' => Code::UNAVAILABLE ) );
		}

		$source  = 'ai:' . Kind::ALT;
		$shell   = $this->item( $draft, array( new FieldChange( AltTarget::FIELD, null, $new, $source, 'a' ) ) );
		$problem = $this->rights->refusal( $shell, $user );

		if ( '' !== $problem ) {
			return array_replace( $none, array( 'code' => $problem ) );
		}

		$snapshot = $this->alt->snapshot( $shell );

		if ( 'ok' !== $snapshot['status'] ) {
			return array_replace( $none, array( 'code' => $snapshot['code'] ) );
		}

		if ( ! array_key_exists( AltTarget::FIELD, $snapshot['values'] ) ) {
			return array_replace( $none, array( 'code' => Code::READ_FAILED ) );
		}

		$before = $snapshot['values'][ AltTarget::FIELD ];

		if ( null !== $before && null === AltValue::from_value( $before ) ) {
			return array_replace( $none, array( 'code' => Code::CORRUPT_DOCUMENT ) );
		}

		if ( null !== $before && $before['text'] === $new['text'] ) {
			// The same logical text: nothing to write, and the exact stored wrapper is kept as the value after so that a legacy cell is never re-encoded.
			return $this->already_current( $this->item( $draft, array( new FieldChange( AltTarget::FIELD, $before, $before, $source, 'a' ) ) ), $this->alt, $include_unchanged );
		}

		return $this->judged( $this->item( $draft, array( new FieldChange( AltTarget::FIELD, $before, $new, $source, 'a' ) ) ), $this->alt );
	}

	/**
	 * Plans the FAQ or the how-to: one new entry, switched off.
	 *
	 * @param array                      $draft The draft.
	 * @param Suggestion                 $made  The suggestion of the draft.
	 * @param int                        $user  The person who approves it.
	 * @param list<array<string, mixed>> $reserved Earlier schema entries reserved by this batch.
	 * @param bool                       $include_unchanged Whether a batch needs an explicit read-only journal item.
	 * @return array{item: Item|null, code: string, unchanged: bool}
	 *
	 * @phpstan-param Draft $draft
	 */
	private function plan_schema( array $draft, Suggestion $made, int $user, array $reserved, bool $include_unchanged ): array {
		$none   = array(
			'item'      => null,
			'code'      => '',
			'unchanged' => false,
		);
		$source = 'ai:' . $draft['kind'];
		$shell  = $this->item( $draft, array( new FieldChange( 'doc', null, '[]', $source, 'a' ) ) );

		if ( null === $this->schema || null === $this->entries ) {
			return array_replace( $none, array( 'code' => Code::UNAVAILABLE ) );
		}

		$problem = $this->rights->refusal( $shell, $user );

		if ( '' !== $problem ) {
			return array_replace( $none, array( 'code' => $problem ) );
		}

		$snapshot = ( $this->entries )( $draft['oid'] );

		if ( null === $snapshot ) {
			return array_replace( $none, array( 'code' => Code::FORBIDDEN ) );
		}

		if ( ! $snapshot['writable'] ) {
			return array_replace( $none, array( 'code' => PostDocument::CORRUPT === $snapshot['state'] ? Code::CORRUPT_DOCUMENT : Code::FUTURE_DOCUMENT ) );
		}

		$entries = array_merge( $snapshot['entries'], $reserved );

		$used     = array();
		$existing = array();

		foreach ( $entries as $entry ) {
			if ( isset( $entry['id'] ) && is_string( $entry['id'] ) ) {
				$used[ $entry['id'] ] = true;
			}

			$existing[ Canon::hash( array( $entry['type'] ?? '', $entry['fields'] ?? array() ) ) ] = $entry;
		}

		$counter = 0;

		do {
			++$counter;
			$entry_id = 'i' . $counter;
		} while ( isset( $used[ $entry_id ] ) );

		$read = Entry::read(
			array(
				'id'      => $entry_id,
				'type'    => Kind::schema_type( $draft['kind'] ),
				'enabled' => false,
				'fields'  => $made->values,
			),
			false,
			'',
			true
		);

		if ( null === $read['entry'] || array() !== $read['issues'] ) {
			return array_replace( $none, array( 'code' => Code::INVALID_VALUE ) );
		}

		$planned = $read['entry']->to_array();

		// Nothing unreviewed is ever printed by itself: the entry is written switched off, and a plan that would write it on is refused here, before the engine is asked.
		if ( false !== ( $planned['enabled'] ?? null ) ) {
			return array_replace( $none, array( 'code' => Code::INVALID_VALUE ) );
		}

		$existing_entry = $existing[ Canon::hash( array( $planned['type'] ?? '', $planned['fields'] ?? array() ) ) ] ?? null;
		if ( null !== $existing_entry ) {
			$existing_read = Entry::read( $existing_entry, false, '', true );
			$text          = Canon::encode( array( $existing_entry ) );
			if ( null === $existing_read['entry'] || array() !== $existing_read['issues'] || ! Canon::same( $existing_entry, $existing_read['entry']->to_array() ) || null === $text ) {
				return array_replace( $none, array( 'code' => Code::INVALID_VALUE ) );
			}
			return $this->already_current( $this->item( $draft, array( new FieldChange( 'doc', $text, $text, $source, 'a' ) ) ), $this->schema, $include_unchanged );
		}
		if ( count( $entries ) >= Limits::ENTRIES_PER_POST ) {
			return array_replace( $none, array( 'code' => Code::SCHEMA_OVER ) );
		}

		$combined = PostDocument::from_array(
			array(
				'v'         => Limits::DOCUMENT_VERSION,
				'templates' => $snapshot['templates'] ?? PostDocument::TEMPLATES_INHERIT,
				'entries'   => array_merge( $entries, array( $planned ) ),
			)
		);
		if ( null === $combined['document'] ) {
			return array_replace( $none, array( 'code' => Code::INVALID_VALUE ) );
		}
		$stored = JsonOption::encode( $combined['document']->to_array() );
		if ( null === $stored || strlen( $stored ) > Limits::POST_DOCUMENT_BYTES ) {
			return array_replace( $none, array( 'code' => Code::SCHEMA_OVER ) );
		}

		$text = Canon::encode( array( $planned ) );

		if ( null === $text ) {
			return array_replace( $none, array( 'code' => Code::INVALID_VALUE ) );
		}

		return $this->judged( $this->item( $draft, array( new FieldChange( 'doc', null, $text, $source, 'a' ) ) ), $this->schema );
	}

	/**
	 * The item of a draft with the fields it writes.
	 *
	 * @param array             $draft  The draft.
	 * @param array<int, mixed> $fields The fields (FieldChange).
	 *
	 * @phpstan-param Draft $draft
	 * @phpstan-param list<FieldChange> $fields
	 */
	private function item( array $draft, array $fields ): Item {
		return Item::make(
			1,
			self::target_of( $draft['kind'] ),
			Item::OBJECT_POST,
			$draft['oid'],
			'',
			$fields,
			self::SOURCE,
			$this->blog,
			$draft['id'],
			array( 'ai:' . $draft['kind'] ),
			$this->site,
			array()
		);
	}

	/**
	 * The target word of the item of a kind.
	 *
	 * @param string $kind The kind.
	 */
	private static function target_of( string $kind ): string {
		if ( Kind::ALT === $kind ) {
			return Item::TARGET_ALT;
		}

		return Kind::is_schema( $kind ) ? Item::TARGET_SCHEMA : Item::TARGET_SEO;
	}

	/**
	 * The plan of an item after its target judged it as the engine will judge it, and after its size was bounded.
	 *
	 * @param Item   $item   The item.
	 * @param Target $target The target that writes it.
	 * @return array{item: Item|null, code: string, unchanged: bool}
	 */
	private function judged( Item $item, Target $target ): array {
		$invalid = $target->validate( $item );

		if ( '' !== $invalid ) {
			return array(
				'item'      => null,
				'code'      => $invalid,
				'unchanged' => false,
			);
		}

		if ( $item->size() > Capacity::ITEM_BYTES ) {
			return array(
				'item'      => null,
				'code'      => Code::ITEM_TOO_LARGE,
				'unchanged' => false,
			);
		}

		return array(
			'item'      => $item,
			'code'      => '',
			'unchanged' => false,
		);
	}

	/**
	 * Identifies an explicit same-value AI journal shape, not proof that the value still holds. A text row is an equal string; an alternative text row is two byte-identical, valid wrapped values of the codec
	 * (never any two equal arrays).
	 *
	 * @param Item $item Exact item whose binding and live rights are checked separately.
	 */
	public static function unchanged( Item $item ): bool {
		$field = $item->fields[0] ?? null;

		if ( 1 !== count( $item->fields ) || ! $field instanceof FieldChange ) {
			return false;
		}

		if ( Item::TARGET_ALT === $item->target ) {
			return is_array( $field->before ) && null !== AltValue::from_value( $field->before ) && Canon::same( $field->before, $field->after );
		}

		return is_string( $field->before ) && $field->before === $field->after;
	}

	/**
	 * Preserves the single-draft no-op response while allowing a batch to journal a read-only item.
	 *
	 * @param Item   $item Same-value journal row.
	 * @param Target $target Live storage validator.
	 * @param bool   $include_unchanged Whether to include that row.
	 * @return array{item: Item|null, code: string, unchanged: bool}
	 */
	private function already_current( Item $item, Target $target, bool $include_unchanged ): array {
		if ( ! $include_unchanged ) {
			return array(
				'item'      => null,
				'code'      => '',
				'unchanged' => true,
			);
		}
		$result = $this->judged( $item, $target );
		if ( null !== $result['item'] ) {
			$result['unchanged'] = true;
		}
		return $result;
	}

	/**
	 * Whether an item is exactly the item that this draft plans: the target of its kind, the object, the source, and one field that holds the suggestion itself (for the schema kinds: one entry of the right type,
	 * switched off, whose fields are the ones of the suggestion).
	 *
	 * @param Item       $item  The item of the operation.
	 * @param array      $draft The draft.
	 * @param Suggestion $made  The suggestion of the draft.
	 *
	 * @phpstan-param Draft $draft
	 */
	private function is_item_of( Item $item, array $draft, Suggestion $made ): bool {
		if ( Kind::ALT === $draft['kind'] ) {
			return $this->is_alt_item_of( $item, $draft, $made );
		}

		$schema = Kind::is_schema( $draft['kind'] );

		if ( ( $schema ? Item::TARGET_SCHEMA : Item::TARGET_SEO ) !== $item->target || Item::OBJECT_POST !== $item->object_type || $item->object_id !== $draft['oid'] || '' !== $item->key || 1 !== count( $item->fields ) ) {
			return false;
		}

		if ( self::SOURCE !== $item->source['p'] || $item->source['so'] !== $draft['id'] || $item->source['sb'] !== $this->blog || $item->source['sh'] !== $this->site ) {
			return false;
		}

		$field = $item->fields[0];

		if ( ! $schema ) {
			$name = self::SEO_FIELDS[ $draft['kind'] ];

			return $field->field === $name && Canon::same( $field->after, $made->values[ $name ] ?? null );
		}

		if ( 'doc' !== $field->field || ( null !== $field->before && ! self::unchanged( $item ) ) || ! is_string( $field->after ) ) {
			return false;
		}

		$list = json_decode( $field->after, true, 12 );

		if ( ! is_array( $list ) || ! array_is_list( $list ) || 1 !== count( $list ) || ! is_array( $list[0] ) ) {
			return false;
		}

		return ( $list[0]['type'] ?? null ) === Kind::schema_type( $draft['kind'] ) && ( false === ( $list[0]['enabled'] ?? null ) || ( self::unchanged( $item ) && is_bool( $list[0]['enabled'] ?? null ) ) ) && Canon::same( $list[0]['fields'] ?? null, $made->values );
	}

	/**
	 * Whether an item is exactly the item that an alternative text draft plans: the typed target, the attachment of the draft, no key, the source of the draft, and ONE field "alt" whose value after is the exact wrapped
	 * value of the suggestion. A row that changes the cell must carry the canonical wrapped value of the new text and a value before that is null or a different text; a read-only row must carry byte-identical valid
	 * wrapped values whose text is the text of the suggestion. Nothing is judged here that a hand-made item could break with a notice: every part is read defensively.
	 *
	 * @param Item       $item  The item of the operation.
	 * @param array      $draft The draft.
	 * @param Suggestion $made  The suggestion of the draft.
	 *
	 * @phpstan-param Draft $draft
	 */
	private function is_alt_item_of( Item $item, array $draft, Suggestion $made ): bool {
		$field = $item->fields[0] ?? null;
		$text  = $made->values[ AltTarget::FIELD ] ?? null;
		$new   = is_string( $text ) ? AltValue::for_text( $text ) : null;

		if ( null === $this->alt || null === $new || ! $field instanceof FieldChange || 1 !== count( $item->fields ) || Kind::object_type( Kind::ALT ) !== $draft['otype'] ) {
			return false;
		}

		if ( Item::TARGET_ALT !== $item->target || Item::OBJECT_POST !== $item->object_type || $item->object_id !== $draft['oid'] || '' !== $item->key || AltTarget::FIELD !== $field->field ) {
			return false;
		}

		// The journal keeps where the value came from: the plan wrote "ai:alt" and the state "a" (a suggestion), and nothing else is the plan of this draft.
		if ( 'ai:' . Kind::ALT !== $field->source_key || 'a' !== $field->source_state ) {
			return false;
		}

		if ( self::SOURCE !== ( $item->source['p'] ?? null ) || ( $item->source['so'] ?? null ) !== $draft['id'] || ( $item->source['sb'] ?? null ) !== $this->blog || ( $item->source['sh'] ?? null ) !== $this->site || array( 'ai:' . Kind::ALT ) !== ( $item->source['sk'] ?? null ) ) {
			return false;
		}

		$after = AltValue::from_value( $field->after );

		if ( null === $after || ( null !== $field->before && null === AltValue::from_value( $field->before ) ) ) {
			return false;
		}

		if ( self::unchanged( $item ) ) {
			return $after['text'] === $new['text'];
		}

		// A row that changes the cell: the exact canonical value of the new text, over a value before that is not the same text in another cell (that is a no-op, never a silent re-encoding).
		return Canon::same( $field->after, $new ) && ( null === $field->before || AltValue::from_value( $field->before )['text'] !== $new['text'] );
	}
}
