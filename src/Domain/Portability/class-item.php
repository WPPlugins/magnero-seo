<?php
/**
 * One object of an operation: what is to be written to it, where the values came from, what happened, and how to take it back.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Portability;

use MagneroSEO\Domain\Analysis\Document;

/**
 * The row of one target of an operation (a post or a term, a typed schema document, a focus document, a redirect rule or a settings document), with
 * everything the rollback needs: the exact field values before and after (FieldChange), the identity of the source (provider, site of the source,
 * source object, source keys), the losses of the conversion, and the two small state machines of the run.
 *
 * The apply state: pending (planned), claimed (the batch that holds it wrote its intent to the journal; the write may or may not have happened and a
 * recovery decides from the stored values), applied (written), uncertain (a run was interrupted after the claim and the stored values do not say whether, or
 * which, write happened, or they cannot be read safely now: the write may have happened, so the journal keeps the before and after values and the
 * promise of rollback; it is never counted as applied and never applied again), conflict (the stored values were not the planned ones, or the write found
 * them changed: nothing was written), blocked (the object or its document cannot be written: not allowed, missing, newer or damaged document; nothing was
 * ever claimed for it), failed (the write did not happen for a technical reason: it can be run again) and skipped (nothing to do).
 *
 * The undo state: none, claimed (a rollback batch holds it), done (every field is back as it was), partial (some fields were taken back, the others
 * were changed by somebody after this operation wrote them and were left alone), conflict (none was taken back for that reason), failed (a technical
 * failure: it can be tried again), skipped (never written, nothing to take back) and released (a person gave up the rollback on purpose; what the item
 * wrote, if it wrote anything, stays as it is: it is not counted as taken back).
 *
 * "claim" is the proof of which batch holds the row (48 hex digits, see Claim of link editing: the run in front, 128 random bits after). It stands
 * right after the index in the stored text, and the statement that writes a target asks the database for exactly that text (claim_text()), so a run
 * that was cancelled or taken over writes nothing.
 *
 * Stored form, in this order: i index, z claim, s state, u undo, t target, ot object type, o object id, tx key (taxonomy or option name), f fields,
 * sr source, ls losses, cd reason word, m the meta ID or the rule ID that was written, rh hash of the exact stored row after the write, at time of
 * the last settlement.
 */
final class Item {

	public const TARGET_SEO    = 'seo';
	public const TARGET_FOCUS  = 'focus';
	public const TARGET_SCHEMA = 'schema';
	public const TARGET_RULE   = 'rule';
	public const TARGET_OPTION = 'option';

	/**
	 * The one core-owned value an approved AI suggestion may write: the alternative text of an attachment (meta "_wp_attachment_image_alt"). Appended, so every value that was stored before stays valid.
	 */
	public const TARGET_ALT = 'attachment_alt';
	public const TARGETS    = array( self::TARGET_SEO, self::TARGET_FOCUS, self::TARGET_SCHEMA, self::TARGET_RULE, self::TARGET_OPTION, self::TARGET_ALT );

	public const OBJECT_POST = 'post';
	public const OBJECT_TERM = 'term';
	public const OBJECT_SITE = 'site';
	public const OBJECT_RULE = 'rule';
	public const OBJECTS     = array( self::OBJECT_POST, self::OBJECT_TERM, self::OBJECT_SITE, self::OBJECT_RULE );

	public const PENDING   = 'pending';
	public const CLAIMED   = 'claimed';
	public const APPLIED   = 'applied';
	public const UNCERTAIN = 'uncertain';
	public const CONFLICT  = 'conflict';
	public const BLOCKED   = 'blocked';
	public const FAILED    = 'failed';
	public const SKIPPED   = 'skipped';
	public const STATES    = array( self::PENDING, self::CLAIMED, self::APPLIED, self::UNCERTAIN, self::CONFLICT, self::BLOCKED, self::FAILED, self::SKIPPED );

	public const UNDO_NONE     = 'none';
	public const UNDO_CLAIMED  = 'claimed';
	public const UNDO_DONE     = 'done';
	public const UNDO_PARTIAL  = 'partial';
	public const UNDO_CONFLICT = 'conflict';
	public const UNDO_FAILED   = 'failed';
	public const UNDO_SKIPPED  = 'skipped';
	public const UNDO_RELEASED = 'released';
	public const UNDO_STATES   = array( self::UNDO_NONE, self::UNDO_CLAIMED, self::UNDO_DONE, self::UNDO_PARTIAL, self::UNDO_CONFLICT, self::UNDO_FAILED, self::UNDO_SKIPPED, self::UNDO_RELEASED );

	/**
	 * Most fields of one item and most source keys.
	 */
	public const FIELDS_MAX = 32;
	public const KEYS_MAX   = 24;

	/**
	 * Creates the item; make() and from_array() are the way in.
	 *
	 * @param int                                                              $index       Position in the operation, from 1.
	 * @param string                                                           $claim       The claim of the batch that holds the row, empty for none.
	 * @param string                                                           $state       One of STATES.
	 * @param string                                                           $undo        One of UNDO_STATES.
	 * @param string                                                           $target      One of TARGETS.
	 * @param string                                                           $object_type One of OBJECTS.
	 * @param int                                                              $object_id   The post, term or rule ID; 0 for a settings document.
	 * @param string                                                           $key         The taxonomy of a term, the option name of a settings document, else empty.
	 * @param array<int, FieldChange>                                          $fields      The fields.
	 * @param array{p: string, sb: int, so: int, sk: list<string>, sh: string} $source      The identity of the source.
	 * @param array<int, Loss>                                                 $losses      The losses and notes of the conversion.
	 * @param string                                                           $code        A Code word, empty for none.
	 * @param int                                                              $ref         The meta ID or rule ID that was written, 0 for none.
	 * @param string                                                           $row_hash    Hash of the exact stored row after the write, empty for none.
	 * @param int                                                              $at          Unix time of the last settlement, 0 for none.
	 *
	 * @phpstan-param list<FieldChange> $fields
	 * @phpstan-param list<Loss>        $losses
	 */
	public function __construct(
		public readonly int $index,
		public readonly string $claim,
		public readonly string $state,
		public readonly string $undo,
		public readonly string $target,
		public readonly string $object_type,
		public readonly int $object_id,
		public readonly string $key,
		public readonly array $fields,
		public readonly array $source,
		public readonly array $losses,
		public readonly string $code,
		public readonly int $ref,
		public readonly string $row_hash,
		public readonly int $at,
	) {
	}

	/**
	 * A new planned item.
	 *
	 * @param int                     $index       Position in the operation, from 1.
	 * @param string                  $target      One of TARGETS.
	 * @param string                  $object_type One of OBJECTS.
	 * @param int                     $object_id   The post, term or rule ID; 0 for a settings document.
	 * @param string                  $key         The taxonomy of a term, the option name of a settings document, else empty.
	 * @param array<int, FieldChange> $fields      The fields.
	 * @param string                  $provider    The provider ID, empty for none.
	 * @param int                     $source_blog The site (blog) ID the source was read on.
	 * @param int                     $source_id   The ID of the source object.
	 * @param array<int, string>      $source_keys The keys of the source fields the values came from.
	 * @param string                  $site_hash   A short hash that identifies the site the source was read on (see Operation).
	 * @param array<int, Loss>        $losses      The losses and notes of the conversion.
	 *
	 * @phpstan-param list<FieldChange> $fields
	 * @phpstan-param list<string>      $source_keys
	 * @phpstan-param list<Loss>        $losses
	 */
	public static function make( int $index, string $target, string $object_type, int $object_id, string $key, array $fields, string $provider, int $source_blog, int $source_id, array $source_keys, string $site_hash, array $losses ): self {
		return new self(
			$index,
			'',
			self::PENDING,
			self::UNDO_NONE,
			$target,
			$object_type,
			$object_id,
			$key,
			$fields,
			array(
				'p'  => $provider,
				'sb' => $source_blog,
				'so' => $source_id,
				'sk' => self::bounded_keys( $source_keys ),
				'sh' => $site_hash,
			),
			self::bounded_losses( $losses ),
			'',
			0,
			'',
			0
		);
	}

	/**
	 * The losses of an item inside the bound, without hiding that there were more. The order of what is kept decides what survives a cut: first the losses
	 * that stop the WHOLE item (a blocking loss with no field), then the losses that stop one field from being written, then the notes, each group in the
	 * order it came. When some do not fit, the last place holds one summary loss that says how many were left out. The item-level decision (blocking_code())
	 * therefore never depends on a loss that was cut: the first group is kept whole (a plan that has more than Capacity::LOSSES_PER_ITEM - 1 of them is not
	 * made into an item at all, see Planner), and a blocked FIELD is never in the field list of the item in the first place (see Planner::field_changes()).
	 *
	 * @param array<int, Loss> $losses Every loss of the conversion.
	 * @return list<Loss>
	 *
	 * @phpstan-param list<Loss> $losses
	 */
	public static function bounded_losses( array $losses ): array {
		if ( count( $losses ) <= Capacity::LOSSES_PER_ITEM ) {
			return array_values( $losses );
		}

		$global = array();
		$fields = array();
		$notes  = array();

		foreach ( $losses as $loss ) {
			if ( $loss->is_blocking() && '' === $loss->field ) {
				$global[] = $loss;
			} elseif ( $loss->is_blocking() ) {
				$fields[] = $loss;
			} else {
				$notes[] = $loss;
			}
		}

		$ordered = array_merge( $global, $fields, $notes );
		$kept    = array_slice( $ordered, 0, Capacity::LOSSES_PER_ITEM - 1 );
		$kept[]  = new Loss( Code::UNSUPPORTED_FIELD, '', 'more:' . ( count( $losses ) - count( $kept ) ) );

		return $kept;
	}

	/**
	 * The source keys of an item inside the bound: the first ones, and when some do not fit the last place holds "more:N" (how many were left out).
	 *
	 * @param array<int, string> $keys The keys of the source fields.
	 * @return list<string>
	 *
	 * @phpstan-param list<string> $keys
	 */
	public static function bounded_keys( array $keys ): array {
		$unique = array_values( array_unique( $keys ) );

		if ( count( $unique ) <= self::KEYS_MAX ) {
			return $unique;
		}

		$kept   = array_slice( $unique, 0, self::KEYS_MAX - 1 );
		$kept[] = 'more:' . ( count( $unique ) - count( $kept ) );

		return $kept;
	}

	/**
	 * The text of the stored item that the statement that writes its target asks the database for: the index and the claim side by side. Quotes inside any
	 * stored string are escaped, so no text of a field can make this up; it can only be the head of the item with that index and that claim.
	 *
	 * @param int    $index The index of the item.
	 * @param string $claim The claim.
	 */
	public static function claim_text( int $index, string $claim ): string {
		return '"i":' . $index . ',"z":"' . $claim . '"';
	}

	/**
	 * A copy with some properties changed.
	 *
	 * @param array<string, mixed> $changes Property name => new value.
	 */
	public function with( array $changes ): self {
		return new self( ...array_merge( get_object_vars( $this ), $changes ) );
	}

	/**
	 * A copy that a batch holds for the apply: claimed, with the claim.
	 *
	 * @param string $claim The claim (48 hex digits).
	 * @param int    $now   Unix time.
	 */
	public function claimed( string $claim, int $now ): self {
		return $this->with(
			array(
				'claim' => $claim,
				'state' => self::CLAIMED,
				'at'    => $now,
			)
		);
	}

	/**
	 * A copy that a batch holds for the rollback.
	 *
	 * @param string $claim The claim (48 hex digits).
	 * @param int    $now   Unix time.
	 */
	public function undo_claimed( string $claim, int $now ): self {
		return $this->with(
			array(
				'claim' => $claim,
				'undo'  => self::UNDO_CLAIMED,
				'at'    => $now,
			)
		);
	}

	/**
	 * A copy that the apply has settled: the claim is released.
	 *
	 * @param string $state    One of STATES.
	 * @param string $code     A Code word, empty for none.
	 * @param int    $ref      The meta ID or rule ID that was written, 0 for none (the earlier one stays).
	 * @param string $row_hash Hash of the exact stored row after the write, empty for none (the earlier one stays).
	 * @param int    $now      Unix time.
	 */
	public function settled( string $state, string $code, int $ref, string $row_hash, int $now ): self {
		return $this->with(
			array(
				'claim'    => '',
				'state'    => $state,
				'code'     => $code,
				'ref'      => $ref > 0 ? $ref : $this->ref,
				'row_hash' => '' !== $row_hash ? $row_hash : $this->row_hash,
				'at'       => $now,
			)
		);
	}

	/**
	 * A copy that the rollback has settled: the claim is released.
	 *
	 * @param string                  $undo     One of UNDO_STATES.
	 * @param string                  $code     A Code word, empty for none.
	 * @param array<int, FieldChange> $fields   The fields with their undo results.
	 * @param string                  $row_hash Hash of the exact stored row after the rollback, empty for none.
	 * @param int                     $now      Unix time.
	 *
	 * @phpstan-param list<FieldChange> $fields
	 */
	public function undo_settled( string $undo, string $code, array $fields, string $row_hash, int $now ): self {
		return $this->with(
			array(
				'claim'    => '',
				'undo'     => $undo,
				'code'     => $code,
				'fields'   => $fields,
				'row_hash' => '' !== $row_hash ? $row_hash : $this->row_hash,
				'at'       => $now,
			)
		);
	}

	/**
	 * A copy that a recovery could not judge: the write may have happened, so the claim is released and the item is kept as uncertain, with the reason
	 * word, and with the promise of rollback it had. Nothing about its fields is changed (the before and after values stay in the journal).
	 *
	 * @param string $code A Code word, empty for none.
	 * @param int    $now  Unix time.
	 */
	public function uncertain( string $code, int $now ): self {
		return $this->with(
			array(
				'claim' => '',
				'state' => self::UNCERTAIN,
				'code'  => $code,
				'at'    => $now,
			)
		);
	}

	/**
	 * A copy whose rollback was given up on purpose: the claim is dropped and the undo state is "released". A write that may have happened and was never
	 * judged (claimed) becomes uncertain, so it is never read as applied; an applied item stays applied; the reason word is "released". The promise of
	 * rollback ends, and nothing is counted as taken back.
	 *
	 * @param int $now Unix time.
	 */
	public function released( int $now ): self {
		return $this->with(
			array(
				'claim' => '',
				'state' => self::CLAIMED === $this->state ? self::UNCERTAIN : $this->state,
				'undo'  => self::UNDO_RELEASED,
				'code'  => Code::RELEASED,
				'at'    => $now,
			)
		);
	}

	/**
	 * Whether the item may have written something: it is applied, uncertain, or claimed by a batch that never said how it ended.
	 */
	public function may_have_written(): bool {
		return in_array( $this->state, array( self::APPLIED, self::UNCERTAIN, self::CLAIMED ), true );
	}

	/**
	 * Whether the item holds a promise of rollback: it was written (or may have been) and has not been taken back or given up.
	 */
	public function promises_rollback(): bool {
		return $this->may_have_written() && in_array( $this->undo, array( self::UNDO_NONE, self::UNDO_CLAIMED, self::UNDO_FAILED ), true );
	}

	/**
	 * Whether a rollback run can take the item now: written or uncertain, not claimed by a batch, and neither taken back nor given up.
	 */
	public function is_undoable(): bool {
		return ( self::APPLIED === $this->state || self::UNCERTAIN === $this->state ) && in_array( $this->undo, array( self::UNDO_NONE, self::UNDO_FAILED ), true );
	}

	/**
	 * The Code word of the loss that stops the whole item from being written (a blocking loss with no field), empty when there is none. The engine refuses
	 * to claim such an item, whatever else it holds.
	 */
	public function blocking_code(): string {
		foreach ( $this->losses as $loss ) {
			if ( $loss->is_blocking() && '' === $loss->field ) {
				return $loss->code;
			}
		}

		return '';
	}

	/**
	 * Whether a field that a blocking loss is about is still in the field list of the item: a plan that was not made by the planner. The engine refuses to
	 * claim such an item.
	 */
	public function has_blocked_field(): bool {
		foreach ( $this->losses as $loss ) {
			if ( $loss->is_blocking() && '' !== $loss->field && null !== $this->field( $loss->field ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The fields that really change something.
	 *
	 * @return list<FieldChange>
	 */
	public function changed_fields(): array {
		return array_values( array_filter( $this->fields, static fn ( FieldChange $field ): bool => $field->changes() ) );
	}

	/**
	 * The field of a name, null when the item has none.
	 *
	 * @param string $name The field name.
	 */
	public function field( string $name ): ?FieldChange {
		foreach ( $this->fields as $field ) {
			if ( $field->field === $name ) {
				return $field;
			}
		}

		return null;
	}

	/**
	 * The number of bytes of the stored form (what this item takes of the journal).
	 */
	public function size(): int {
		$text = Document::encode( $this->to_array() );

		return null === $text ? PHP_INT_MAX : strlen( $text );
	}

	/**
	 * The stored form.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'i'  => $this->index,
			'z'  => $this->claim,
			's'  => $this->state,
			'u'  => $this->undo,
			't'  => $this->target,
			'ot' => $this->object_type,
			'o'  => $this->object_id,
			'tx' => $this->key,
			'f'  => array_map( static fn ( FieldChange $field ): array => $field->to_array(), $this->fields ),
			'sr' => $this->source,
			'ls' => array_map( static fn ( Loss $loss ): array => $loss->to_array(), $this->losses ),
			'cd' => $this->code,
			'm'  => $this->ref,
			'rh' => $this->row_hash,
			'at' => $this->at,
		);
	}

	/**
	 * An item read from its stored form, or null when the value is not exactly that form.
	 *
	 * @param mixed $raw The decoded value.
	 */
	public static function from_array( mixed $raw ): ?self {
		if ( ! is_array( $raw ) || array_is_list( $raw ) ) {
			return null;
		}

		$index  = Document::int( $raw['i'] ?? null, 1, Capacity::OBJECTS );
		$claim  = $raw['z'] ?? null;
		$state  = $raw['s'] ?? null;
		$undo   = $raw['u'] ?? null;
		$target = $raw['t'] ?? null;
		$type   = $raw['ot'] ?? null;
		$object = Document::int( $raw['o'] ?? null );
		$key    = $raw['tx'] ?? null;
		$code   = $raw['cd'] ?? null;
		$ref    = Document::int( $raw['m'] ?? null );
		$hash   = $raw['rh'] ?? null;
		$at     = Document::int( $raw['at'] ?? null );

		if ( null === $index || null === $object || null === $ref || null === $at ) {
			return null;
		}

		if ( ! is_string( $claim ) || ( '' !== $claim && 1 !== preg_match( '/^[0-9a-f]{48}$/D', $claim ) ) || ! is_string( $state ) || ! in_array( $state, self::STATES, true ) || ! is_string( $undo ) || ! in_array( $undo, self::UNDO_STATES, true ) ) {
			return null;
		}

		if ( ! is_string( $target ) || ! in_array( $target, self::TARGETS, true ) || ! is_string( $type ) || ! in_array( $type, self::OBJECTS, true ) || ! is_string( $key ) || strlen( $key ) > 191 ) {
			return null;
		}

		if ( ! is_string( $code ) || ( '' !== $code && ! Code::is_known( $code ) ) || ! is_string( $hash ) || ( '' !== $hash && ! Canon::is_hash( $hash ) ) ) {
			return null;
		}

		$fields = self::fields_from( $raw['f'] ?? null );
		$losses = self::losses_from( $raw['ls'] ?? null );
		$source = self::source_from( $raw['sr'] ?? null );

		if ( null === $fields || null === $losses || null === $source ) {
			return null;
		}

		return new self( $index, $claim, $state, $undo, $target, $type, $object, $key, $fields, $source, $losses, $code, $ref, $hash, $at );
	}

	/**
	 * The fields of a stored list, null when it is not a list of valid fields without a repeated name.
	 *
	 * @param mixed $raw The decoded value.
	 * @return list<FieldChange>|null
	 */
	private static function fields_from( mixed $raw ): ?array {
		if ( ! is_array( $raw ) || ! array_is_list( $raw ) || count( $raw ) > self::FIELDS_MAX ) {
			return null;
		}

		$fields = array();
		$seen   = array();

		foreach ( $raw as $entry ) {
			$field = FieldChange::from_array( $entry );

			if ( null === $field || isset( $seen[ $field->field ] ) ) {
				return null;
			}

			$seen[ $field->field ] = true;
			$fields[]              = $field;
		}

		return $fields;
	}

	/**
	 * The losses of a stored list.
	 *
	 * @param mixed $raw The decoded value.
	 * @return list<Loss>|null
	 */
	private static function losses_from( mixed $raw ): ?array {
		if ( ! is_array( $raw ) || ! array_is_list( $raw ) || count( $raw ) > Capacity::LOSSES_PER_ITEM ) {
			return null;
		}

		$losses = array();

		foreach ( $raw as $entry ) {
			$loss = Loss::from_array( $entry );

			if ( null === $loss ) {
				return null;
			}

			$losses[] = $loss;
		}

		return $losses;
	}

	/**
	 * The source identity of a stored value.
	 *
	 * @param mixed $raw The decoded value.
	 * @return array{p: string, sb: int, so: int, sk: list<string>, sh: string}|null
	 */
	private static function source_from( mixed $raw ): ?array {
		if ( ! is_array( $raw ) || array_is_list( $raw ) ) {
			return null;
		}

		$provider = $raw['p'] ?? null;
		$blog     = Document::int( $raw['sb'] ?? null );
		$object   = Document::int( $raw['so'] ?? null );
		$keys     = $raw['sk'] ?? null;
		$site     = $raw['sh'] ?? null;

		if ( ! is_string( $provider ) || 1 !== preg_match( '/^[a-z]{0,16}$/D', $provider ) || null === $blog || null === $object || ! is_array( $keys ) || ! array_is_list( $keys ) || count( $keys ) > self::KEYS_MAX || ! is_string( $site ) || 1 !== preg_match( '/^[0-9a-f]{0,12}$/D', $site ) ) {
			return null;
		}

		$clean = array();

		foreach ( $keys as $key ) {
			if ( ! is_string( $key ) || strlen( $key ) > 96 ) {
				return null;
			}

			$clean[] = $key;
		}

		return array(
			'p'  => $provider,
			'sb' => $blog,
			'so' => $object,
			'sk' => $clean,
			'sh' => $site,
		);
	}
}
