<?php
/**
 * The preview of a bulk edit of the SEO fields of posts or terms: explicit edits of listed objects, or one field set on every matching object, part by part.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\MetaSchema;
use MagneroSEO\Domain\Portability\Canon;
use MagneroSEO\Domain\Portability\Capacity;
use MagneroSEO\Domain\Portability\Code;
use MagneroSEO\Domain\Portability\FieldValues;
use MagneroSEO\Domain\Portability\Item;
use MagneroSEO\Domain\Portability\Operation;
use MagneroSEO\Domain\Portability\Provider;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;

/**
 * Two ways to plan a bulk edit, both through the one shared edit planner (EditPlanner: the right of the person on each object, the document read fresh, the
 * stale conflict, the fields that really change), so a bulk edit, a CSV import and a restore of a revision judge an object in exactly the same way:
 *
 *  - EDITS (plan_edits): a list of at most Capacity::OBJECTS objects, each with the values to set and, optionally, the values the editor SAW. An object whose
 *    field holds something else than what the editor saw is a stale conflict (the editor's screen is out of date) and is refused with the field named; nothing
 *    of it is written. This is what the list table of the screen posts.
 *  - SET (plan_set): ONE field and ONE value for every matching object of one post type or one taxonomy, walked by the primary key from a cursor (SourceDb),
 *    at most Capacity::OBJECTS objects in a part, at most Capacity::SCAN_OBJECTS looked at; the next part starts at the cursor the answer gives. The default mode
 *    is "keep": only objects that do not have the field set yet are changed, and the others are reported, never overwritten. A site of a thousand posts is ten parts,
 *    each with its own preview, its own confirmation, its own journal and its own rollback; nothing loads the whole site.
 *
 * An object that fails is reported (its ID, a fixed word and the field) in the summary of the request and left out of the plan; the other objects stand. An
 * object the person may not edit is only counted, in both ways to plan (never named). The PRIVATE request of a "set" (the stored operation) keeps the canonical value
 * of the field, for the next part of the job; no PUBLIC answer holds it: the projection of the request (OperationView) rebuilds the summary from a schema that does not
 * name "value", and shows the objects it names only while the person may see them (the value of a "set" is also in the items, where the right of the person on each
 * object decides who reads it). A request of the edits never holds a value. Nothing is written by planning.
 *
 * THE PRIVATE CONTINUATION. The next part of a "set" is made by the server from the stored (private) operation of the part before it, never from a value or a cursor that
 * a client sends: continuation() is the ONE strict reader of what that operation stored. It reads the request ("op", "scope", "type", "subtype", "field", "mode", the start
 * "after" and the canonical "value", each checked against its own form and bound) and the cursor of the operation ("next": exactly the key "after", a whole number beyond
 * the start, so a cursor can never replay or go back), asks the module of the field (FieldValues) whether the stored value is still exactly a valid value of that field, and
 * checks that the journal agrees with it (every item is an item of this very "set": the SEO document, this object type and subtype, this one field, and the value after
 * that the request names). It reconstructs nothing that was not stored: an operation of an earlier build that did not keep its value, a value that is not valid any more, a
 * request that is not of this shape or a journal that disagrees with its request says WHY it cannot continue, in a fixed word of REASONS, and nothing is guessed from
 * another operation or another person's rows. Only a part that was confirmed and finished (COMPLETED) with something left to look at (a cursor) can continue. What the person
 * may do with it (the owner or administrator rule, the right on every object, the supported type, the acknowledgment of the unresolved rows) is asked by the facade and by
 * plan_set() as for any other preview; nothing here reads or writes anything.
 *
 * THE SCAN-ONLY PART. A share that found nothing to write and has more to scan has no item, and the engine stores no operation without an item. So that the job can still go on
 * from the server, scan_plan() makes of it (and of the shares before it that needed no decision) a plan with NO item whose request carries a strict scan marker (v, from, looked_at,
 * unchanged, refused) beside the same private value, start and cursor as an ordinary part, and Engine::create_scan() journals it as a clearly labelled, digest-covered preview of
 * its own that a person confirms or cancels. Only scan_request() decides whether a request and a cursor are such a part (counts that add up, the summary that says the same,
 * a cursor beyond the start, a kept valid value, no item): a forged or self-contradicting request, or an ordinary operation with no item, is never one. A scan-only part writes
 * nothing and counts nothing as written; the objects it refused are "unresolved" (unresolved()) and need the same acknowledgment as a conflict before the job goes on.
 *
 * THE SOURCE REFUSALS OF AN ORDINARY PART. A part that has items was made by looking at more objects than it holds: the ones it planned (its items), the ones that were left as they
 * were, and the ones that EditPlanner refused (a value the module of the field refused, an object the person may not edit, ...). The refused objects are never items, and the next
 * part starts beyond them, so nothing would look at them again. Their number is in the summary of the request (stats.refused), which the digest covers. ordinary_summary() is the one
 * strict reader of that summary (exactly the keys the planner writes, whole numbers, "planned" equal to the number of items, "looked_at" equal to planned plus left as they were
 * plus refused or one more, for the one object that did not fit the journal and starts the next part, the refusals counted by word adding up to "refused", the named ones bounded),
 * and summary_of() hands out its numbers, for the scan-only part too (scan_of()). continuation() refuses a part whose summary is not exactly that (summary_invalid: a summary that is
 * missing, of another shape or that does not add up is never read as zero, and nothing is repaired or guessed), and unresolved() adds the refused number ONCE to the items that were
 * not written, so the facade asks for the acknowledgment whenever either of the two is above zero. Objects that were left as they were are not unresolved.
 */
final class BulkPlanner {

	/**
	 * The words that say why an operation cannot continue as a bulk "set": the ten that continuation() answers, in the order it asks them (the last three are the disagreement of the
	 * journal with the request, a scan marker that is not exactly what the planner makes, and a summary of an ordinary part that is not exactly what the planner writes), and the two
	 * more that the facade adds (unresolved rows that were not acknowledged, and an operation that changed while the part was made). Fixed words, never a value.
	 */
	public const REASONS = array( 'not_bulk_set', 'not_completed', 'no_next', 'request_invalid', 'cursor_invalid', 'value_not_stored', 'value_invalid', 'items_disagree', 'scan_invalid', 'summary_invalid', 'unresolved_rows', 'changed_meanwhile' );

	/**
	 * How many shares (each at most Capacity::SCAN_OBJECTS objects looked at, plus the page that crosses the limit) one scan-only part may cover: the first and the shares that the
	 * facade passes over when nothing in them needs a decision. The counts of a scan-only part are bounded by it.
	 */
	public const SCAN_SHARES = 3;

	/**
	 * The fields the table of the screen edits; the tools take every field of the SEO document.
	 */
	public const TABLE_FIELDS = array( 'title', 'description', 'canonical', 'noindex', 'nofollow' );

	/**
	 * The room an operation keeps for its header and the summary of the request, and the most refusals the summary names.
	 */
	private const HEADER_ROOM  = 16384;
	private const ERRORS_SHOWN = 50;
	private const VALUE_BYTES  = 4096;

	/**
	 * Creates the planner.
	 *
	 * @param EditPlanner           $edits     The shared planner of one edit.
	 * @param SourceDb              $db        The bounded database reads (the pages of IDs).
	 * @param ObjectSupport         $support   The supported post types and taxonomies.
	 * @param Rights                $rights    Who may write what.
	 * @param AllowedVariables|null $variables The template variables of the registered ACF mappings, for the title and description templates of an edit; none when null.
	 */
	public function __construct(
		private readonly EditPlanner $edits,
		private readonly SourceDb $db,
		private readonly ObjectSupport $support,
		private readonly Rights $rights,
		private readonly ?AllowedVariables $variables = null,
	) {
	}

	/**
	 * The template variable names a value of an edit may use: every registered one (the type of each object is judged again when it is written).
	 *
	 * @return array<int, string>
	 */
	private function additional(): array {
		return null === $this->variables ? array() : $this->variables->all();
	}

	/**
	 * Plans explicit edits of listed objects.
	 *
	 * @param int                                                                        $user     The user who asks.
	 * @param string                                                                     $type     Item::OBJECT_POST or Item::OBJECT_TERM.
	 * @param string                                                                     $taxonomy The taxonomy of the terms, empty for posts.
	 * @param list<array{id: int, set: array<string, mixed>, saw: array<string, mixed>}> $edits    The objects, the values to set (typed: null unsets) and the values the editor saw.
	 * @param string                                                                     $mode     Provider::KEEP or Provider::OVERWRITE.
	 */
	public function plan_edits( int $user, string $type, string $taxonomy, array $edits, string $mode ): Plan {
		$mode    = Provider::KEEP === $mode ? Provider::KEEP : Provider::OVERWRITE;
		$request = array(
			'op'       => 'bulk',
			'scope'    => 'edits',
			'type'     => $type,
			'taxonomy' => $taxonomy,
			'mode'     => $mode,
		);

		if ( ! $this->rights->may_run( Operation::KIND_BULK, $user ) ) {
			return Plan::refused( Code::NOT_PERMITTED, $request );
		}

		if ( ! in_array( $type, array( Item::OBJECT_POST, Item::OBJECT_TERM ), true ) || ( Item::OBJECT_TERM === $type && ! $this->support->supports_taxonomy( $taxonomy ) ) ) {
			return Plan::refused( Code::INVALID_REQUEST, $request );
		}

		if ( array() === $edits ) {
			return Plan::refused( Code::NOTHING_TO_DO, $request );
		}

		if ( count( $edits ) > Capacity::OBJECTS ) {
			return Plan::refused( Code::CAPACITY, $request );
		}

		$items   = array();
		$errors  = array();
		$by_code = array();
		$bytes   = 0;
		$seen    = array();
		$same    = 0;

		foreach ( $edits as $edit ) {
			$id = $edit['id'];

			if ( isset( $seen[ $id ] ) ) {
				$this->refuse( $errors, $by_code, $id, Code::ROW_DUPLICATE, '' );

				continue;
			}

			$seen[ $id ] = true;
			$wanted      = array();

			foreach ( $edit['set'] as $field => $value ) {
				$read = FieldValues::from_typed( (string) $field, $value, $this->additional() );

				if ( ! $read['ok'] ) {
					$this->refuse( $errors, $by_code, $id, $read['code'], (string) $field );

					continue 2;
				}

				$wanted[ (string) $field ] = $read['value'];
			}

			$expected = array();

			foreach ( $edit['saw'] as $field => $saw ) {
				$expected[ (string) $field ] = $saw;
			}

			if ( array() === $wanted ) {
				++$same;

				continue;
			}

			$made = $this->edits->plan( count( $items ) + 1, $type, $id, $taxonomy, $wanted, $mode, $expected, 'bulk', $id, $user );

			if ( null !== $made['item'] ) {
				if ( $bytes + $made['item']->size() > Capacity::item_budget() - self::HEADER_ROOM ) {
					$this->refuse( $errors, $by_code, $id, Code::CAPACITY, '' );

					continue;
				}

				$bytes  += $made['item']->size();
				$items[] = $made['item'];
			} elseif ( '' !== $made['code'] ) {
				// An object the person may not edit is counted and never named, in this mode as in the other; every other refusal is named in the summary.
				if ( Code::FORBIDDEN === $made['code'] ) {
					$by_code[ $made['code'] ] = ( $by_code[ $made['code'] ] ?? 0 ) + 1;
				} else {
					$this->refuse( $errors, $by_code, $id, $made['code'], $made['field'] );
				}
			} else {
				++$same;
			}
		}

		$request['stats']  = array(
			'objects'   => count( $edits ),
			'planned'   => count( $items ),
			'unchanged' => $same,
			'refused'   => array_sum( $by_code ),
			'by_code'   => $by_code,
		);
		$request['errors'] = $errors;

		return array() === $items ? Plan::refused( Code::NOTHING_TO_DO, $request ) : Plan::ok( $items, $request, null );
	}

	/**
	 * Plans one part of "set this field to this value on every matching object".
	 *
	 * @param int    $user    The user who asks.
	 * @param string $type    Item::OBJECT_POST or Item::OBJECT_TERM.
	 * @param string $subtype The post type of the posts, or the taxonomy of the terms.
	 * @param string $field   A field of the SEO document.
	 * @param mixed  $value   The value (typed: null unsets).
	 * @param string $mode    Provider::KEEP (the default: only objects that do not have the field set) or Provider::OVERWRITE.
	 * @param int    $after   The ID the part continues after, 0 for the first part.
	 */
	public function plan_set( int $user, string $type, string $subtype, string $field, mixed $value, string $mode, int $after ): Plan {
		$mode    = Provider::OVERWRITE === $mode ? Provider::OVERWRITE : Provider::KEEP;
		$request = array(
			'op'      => 'bulk',
			'scope'   => 'set',
			'type'    => $type,
			'subtype' => $subtype,
			'field'   => $field,
			'mode'    => $mode,
			'after'   => $after,
		);

		if ( ! $this->rights->may_run( Operation::KIND_BULK, $user ) ) {
			return Plan::refused( Code::NOT_PERMITTED, $request );
		}

		$terms = Item::OBJECT_TERM === $type;

		if ( ! in_array( $type, array( Item::OBJECT_POST, Item::OBJECT_TERM ), true ) || $after < 0 || ! in_array( $field, MetaSchema::FIELDS, true ) ) {
			return Plan::refused( Code::INVALID_REQUEST, $request );
		}

		if ( $terms ? ! $this->support->supports_taxonomy( $subtype ) : ! $this->support->supports_post_type( $subtype ) ) {
			return Plan::refused( Code::INVALID_REQUEST, $request );
		}

		$read = FieldValues::from_typed( $field, $value, $this->additional() );

		if ( ! $read['ok'] ) {
			return Plan::refused( $read['code'], $request );
		}

		// The canonical value of the "set" is kept in the PRIVATE request of this preview (the stored operation), typed as FieldValues made it (a text within the schema's own
		// limits, a boolean, or null for "not set"), and bounded again here: a part of a job that is larger than one operation continues with the same value, and the server
		// that makes the next part (Services::bulk_next(), which reads it back through continuation()) must not ask the person to type it again. It is private: the projection of a request
		// (OperationView::of, ::result, ::plan) drops "value" from every answer, whoever stored it, in every branch (an operation, a refusal, a "continue"), and the journal
		// is not exported. The items carry the value too (shown only for an object the person may see), and the digest of the preview covers the request, so a new preview of a
		// "set" has a digest that differs from the one an earlier build made for the same plan; an operation that was stored earlier keeps its stored request and digest.
		if ( null === $read['value'] || is_bool( $read['value'] ) || ( is_string( $read['value'] ) && strlen( $read['value'] ) <= self::VALUE_BYTES ) ) {
			$request['value'] = $read['value'];
		}

		$items   = array();
		$taken   = 0;
		$errors  = array();
		$by_code = array();
		$bytes   = 0;
		$same    = 0;
		$scanned = 0;
		$last    = $after;
		$more    = false;

		while ( $taken < Capacity::OBJECTS && ! $more ) {
			if ( $scanned >= Capacity::SCAN_OBJECTS ) {
				$more = true;

				break;
			}

			$ids = $terms ? $this->db->term_ids( $subtype, $last, Capacity::READ_PAGE ) : $this->db->post_ids( $last, Capacity::READ_PAGE, array( $subtype ) );

			// The database could not give a page of IDs: the preview is refused, never made from what was read so far.
			if ( null === $ids ) {
				return Plan::refused( Code::READ_FAILED, $request );
			}

			if ( array() === $ids ) {
				break;
			}

			foreach ( $ids as $id ) {
				if ( count( $items ) >= Capacity::OBJECTS ) {
					$more = true;

					break;
				}

				++$scanned;

				$last = $id;
				$made = $this->edits->plan( count( $items ) + 1, $type, $id, $terms ? $subtype : '', array( $field => $read['value'] ), $mode, array(), 'bulk', $id, $user );

				if ( null !== $made['item'] ) {
					if ( $bytes + $made['item']->size() > Capacity::item_budget() - self::HEADER_ROOM ) {
						// The part is full: this object starts the next one.
						$last = $id - 1;
						$more = true;

						break;
					}

					$bytes  += $made['item']->size();
					$items[] = $made['item'];
					++$taken;
				} elseif ( '' !== $made['code'] ) {
					// An object the person may not edit is counted and never named; every other refusal is named in the summary.
					if ( Code::FORBIDDEN === $made['code'] ) {
						$by_code[ $made['code'] ] = ( $by_code[ $made['code'] ] ?? 0 ) + 1;
					} else {
						$this->refuse( $errors, $by_code, $id, $made['code'], $made['field'] );
					}
				} else {
					++$same;
				}
			}

			if ( count( $ids ) < Capacity::READ_PAGE && ! $more ) {
				break;
			}
		}

		$next              = $more ? array( 'after' => $last ) : null;
		$request['stats']  = array(
			'looked_at' => $scanned,
			'planned'   => count( $items ),
			'unchanged' => $same,
			'refused'   => array_sum( $by_code ),
			'by_code'   => $by_code,
		);
		$request['errors'] = $errors;

		if ( array() === $items ) {
			return null === $next ? Plan::refused( Code::NOTHING_TO_DO, $request ) : Plan::refused( Code::SCAN_LIMIT, $request + array( 'next' => $next ) );
		}

		return Plan::ok( $items, $request, $next );
	}

	/**
	 * What a stored operation says about the next part of its "set": the type, the subtype, the field, the mode, the canonical value and the cursor to continue after, or the
	 * fixed word of why it cannot continue (see the class comment: this is the one strict reader of the private continuation). The operation must be of the kind "bulk" with
	 * the scope "set" and COMPLETED, with a cursor; the checks run in the order of the words of REASONS, the first that fails is the answer. The value is returned only to the
	 * server code that asked for a part and is never published: the facade hands it straight to plan_set(), and no projection copies it. A part can be an ordinary one (it has
	 * items that agree with its request and a summary that is exactly what the planner writes, ordinary_summary(): "summary_invalid" otherwise) or a SCAN-ONLY one (no item, and
	 * exactly the marker that scan_request() accepts: "scan" is then true). In both, "refused" is the number of objects that were looked at and could not be changed, which are not
	 * items, which the next part never looks at again and which the person has to acknowledge before the job goes on (zero only when the validated summary says zero).
	 *
	 * @param Operation $op The stored operation (the raw one, as the engine read it for a person who may manage it).
	 * @return array{ok: bool, reason: string, type: string, subtype: string, field: string, mode: string, value: string|bool|null, after: int, scan: bool, refused: int} "ok" is true only for a part that can be continued; "reason" is one of REASONS otherwise, and empty when "ok".
	 */
	public static function continuation( Operation $op ): array {
		$none = array(
			'ok'      => false,
			'reason'  => '',
			'type'    => '',
			'subtype' => '',
			'field'   => '',
			'mode'    => Provider::KEEP,
			'value'   => null,
			'after'   => 0,
			'scan'    => false,
			'refused' => 0,
		);

		$request = $op->request;

		if ( Operation::KIND_BULK !== $op->kind || 'bulk' !== ( $request['op'] ?? null ) || 'set' !== ( $request['scope'] ?? null ) ) {
			return array_replace( $none, array( 'reason' => 'not_bulk_set' ) );
		}

		if ( Operation::COMPLETED !== $op->status ) {
			return array_replace( $none, array( 'reason' => 'not_completed' ) );
		}

		if ( null === $op->next ) {
			return array_replace( $none, array( 'reason' => 'no_next' ) );
		}

		$strict = self::strict( $request, $op->next );

		if ( '' !== $strict['reason'] ) {
			return array_replace( $none, array( 'reason' => $strict['reason'] ) );
		}

		// A SCAN-ONLY part (an operation with no item, whose request carries the scan marker): the marker has to be exactly what the planner makes (scan_request()), and a part that
		// carries one never has an item. A part without the marker is an ordinary part, and an ordinary part with no item is not one that can continue.
		if ( array_key_exists( 'scan', $request ) ) {
			$scan = self::scan_of( $op );

			if ( null === $scan ) {
				return array_replace( $none, array( 'reason' => 'scan_invalid' ) );
			}

			return array(
				'ok'      => true,
				'reason'  => '',
				'type'    => $strict['type'],
				'subtype' => $strict['subtype'],
				'field'   => $strict['field'],
				'mode'    => $strict['mode'],
				'value'   => $strict['value'],
				'after'   => $strict['cursor'],
				'scan'    => true,
				'refused' => $scan['refused'],
			);
		}

		// The journal has to say the same as the request: every item is an item of THIS "set" (the SEO document of an object of this type and subtype, this one field, the value that
		// the request names), so a value that is not the one this operation planned is never continued.
		if ( array() === $op->items ) {
			return array_replace( $none, array( 'reason' => 'items_disagree' ) );
		}

		foreach ( $op->items as $item ) {
			$one = 1 === count( $item->fields ) ? $item->fields[0] : null;

			if ( Item::TARGET_SEO !== $item->target || $strict['type'] !== $item->object_type || ( Item::OBJECT_TERM === $strict['type'] ? $strict['subtype'] !== $item->key : '' !== $item->key ) || null === $one || $strict['field'] !== $one->field || ! Canon::same( $one->after, $strict['value'] ) ) {
				return array_replace( $none, array( 'reason' => 'items_disagree' ) );
			}
		}

		// The summary of the request says how many objects were looked at and refused for this part (they are not items): it has to be exactly what the planner writes, and a summary
		// that is missing or does not add up is a part that does not continue, never a part with no refusal.
		$summary = self::ordinary_summary( $request, count( $op->items ) );

		if ( null === $summary ) {
			return array_replace( $none, array( 'reason' => 'summary_invalid' ) );
		}

		return array(
			'ok'      => true,
			'reason'  => '',
			'type'    => $strict['type'],
			'subtype' => $strict['subtype'],
			'field'   => $strict['field'],
			'mode'    => $strict['mode'],
			'value'   => $strict['value'],
			'after'   => $strict['cursor'],
			'scan'    => false,
			'refused' => $summary['refused'],
		);
	}

	/**
	 * The strict reading of the request and the cursor of a "set" that both an ordinary part and a scan-only part have to pass: the form of every key of the request ("op" is
	 * checked by the callers), the cursor beyond the start, the value kept, and the value still exactly a valid value of its field.
	 *
	 * @param array<string, mixed>      $request The stored request.
	 * @param array<string, mixed>|null $next    The stored cursor.
	 * @return array{reason: string, type: string, subtype: string, field: string, mode: string, value: string|bool|null, after: int, cursor: int} "reason" is empty when everything holds, else request_invalid, cursor_invalid, value_not_stored or value_invalid.
	 */
	private static function strict( array $request, ?array $next ): array {
		$none = array(
			'reason'  => '',
			'type'    => '',
			'subtype' => '',
			'field'   => '',
			'mode'    => Provider::KEEP,
			'value'   => null,
			'after'   => 0,
			'cursor'  => 0,
		);

		$type    = $request['type'] ?? null;
		$subtype = $request['subtype'] ?? null;
		$field   = $request['field'] ?? null;
		$mode    = $request['mode'] ?? null;
		$after   = $request['after'] ?? null;

		if ( ! in_array( $type, array( Item::OBJECT_POST, Item::OBJECT_TERM ), true ) || ! is_string( $subtype ) || 1 !== preg_match( '/^[a-z0-9_\-]{1,32}$/D', $subtype ) || ! is_string( $field ) || ! in_array( $field, MetaSchema::FIELDS, true ) || ! in_array( $mode, Provider::MODES, true ) || ! is_int( $after ) || $after < 0 ) {
			return array_replace( $none, array( 'reason' => 'request_invalid' ) );
		}

		$cursor = null !== $next && array( 'after' ) === array_keys( $next ) ? $next['after'] : null;

		// The cursor must lie beyond the start of the part that made it: a part never continues from where it began, so nothing can be replayed or gone back to.
		if ( ! is_int( $cursor ) || $cursor <= $after ) {
			return array_replace( $none, array( 'reason' => 'cursor_invalid' ) );
		}

		// An operation of an earlier build, or one whose value was larger than a private request keeps, did not store it: nothing is made up for it.
		if ( ! array_key_exists( 'value', $request ) ) {
			return array_replace( $none, array( 'reason' => 'value_not_stored' ) );
		}

		$stored = $request['value'];
		// The stored value was judged against the registry when it was planned, and every object it is written to judges it again then (SeoTarget): here only the SHAPE of its variable names is asked.
		$read = FieldValues::from_typed( $field, $stored, AllowedVariables::shaped( array( $stored ) ) );

		if ( ! $read['ok'] || ! Canon::same( $read['value'], $stored ) || ( is_string( $stored ) && strlen( $stored ) > self::VALUE_BYTES ) ) {
			return array_replace( $none, array( 'reason' => 'value_invalid' ) );
		}

		return array(
			'reason'  => '',
			'type'    => $type,
			'subtype' => $subtype,
			'field'   => $field,
			'mode'    => $mode,
			'value'   => $read['value'],
			'after'   => $after,
			'cursor'  => $cursor,
		);
	}

	/**
	 * Whether a request and a cursor are exactly a SCAN-ONLY part of a bulk "set", and what it says. A scan-only part is a bounded look at the objects of a list that found nothing
	 * to write, journalled so that the job can go on after it (the engine stores no operation without an item, except this one: Engine::create_scan() asks this method, and only
	 * this method, whether a plan qualifies, and continuation() asks it again of what is stored). It qualifies only when EVERYTHING holds: the request is a "set" request that
	 * keeps its value (strict()), the cursor lies beyond the start, the marker "scan" has exactly the keys v (1), from (the identifier of the part it continues from, or empty for
	 * the first part), looked_at (1 to SCAN_SHARES times the most one share looks at, Capacity::SCAN_OBJECTS plus the page that crosses it), unchanged and refused (whole numbers that add up to looked_at), and the summary of the request
	 * says the same numbers (stats: looked_at, planned 0, unchanged, refused, and the refusals counted by word that add up to refused, at most ERRORS_SHOWN named). So a request
	 * that is forged or contradicts itself (counts that do not add up, a cursor that does not advance, a value that is not kept, an item that was planned) is never a scan part and
	 * can never make a part pass unknown work.
	 *
	 * @param array<string, mixed>      $request The request of a plan or of a stored operation.
	 * @param array<string, mixed>|null $next    Its cursor.
	 * @return array{looked_at: int, unchanged: int, refused: int, from: string}|null The counts the scan says, null when it is not a valid scan-only part.
	 */
	public static function scan_request( array $request, ?array $next ): ?array {
		if ( 'bulk' !== ( $request['op'] ?? null ) || 'set' !== ( $request['scope'] ?? null ) || '' !== self::strict( $request, $next )['reason'] ) {
			return null;
		}

		$scan  = $request['scan'] ?? null;
		$stats = $request['stats'] ?? null;

		if ( ! is_array( $scan ) || array( 'v', 'from', 'looked_at', 'unchanged', 'refused' ) !== array_keys( $scan ) || 1 !== $scan['v'] || ! is_string( $scan['from'] ) || 1 !== preg_match( '/^(?:[0-9a-f]{32})?$/D', $scan['from'] ) ) {
			return null;
		}

		$looked    = $scan['looked_at'];
		$unchanged = $scan['unchanged'];
		$refused   = $scan['refused'];

		if ( ! is_int( $looked ) || ! is_int( $unchanged ) || ! is_int( $refused ) || $looked < 1 || $looked > self::SCAN_SHARES * ( Capacity::SCAN_OBJECTS + Capacity::READ_PAGE ) || $unchanged < 0 || $refused < 0 || $unchanged + $refused !== $looked ) {
			return null;
		}

		if ( ! is_array( $stats ) || array( 'looked_at', 'planned', 'unchanged', 'refused', 'by_code' ) !== array_keys( $stats ) || $looked !== $stats['looked_at'] || 0 !== $stats['planned'] || $unchanged !== $stats['unchanged'] || $refused !== $stats['refused'] || ! is_array( $stats['by_code'] ) ) {
			return null;
		}

		$counted = 0;

		foreach ( $stats['by_code'] as $word => $count ) {
			if ( ! is_string( $word ) || 1 !== preg_match( '/^[a-z0-9_]{1,40}$/D', $word ) || ! is_int( $count ) || $count < 1 ) {
				return null;
			}

			$counted += $count;
		}

		$errors = $request['errors'] ?? null;

		if ( $counted !== $refused || ! is_array( $errors ) || ! array_is_list( $errors ) || count( $errors ) > self::ERRORS_SHOWN || count( $errors ) > $refused ) {
			return null;
		}

		return array(
			'looked_at' => $looked,
			'unchanged' => $unchanged,
			'refused'   => $refused,
			'from'      => $scan['from'],
		);
	}

	/**
	 * What a stored operation says about being a SCAN-ONLY part: its counts, or null when it is not one (it has an item, it has no marker, or the marker is not exactly what
	 * scan_request() accepts). The counts are numbers only (no value, no object, no cursor).
	 *
	 * @param Operation $op The stored operation.
	 * @return array{looked_at: int, unchanged: int, refused: int, from: string}|null
	 */
	public static function scan_of( Operation $op ): ?array {
		if ( Operation::KIND_BULK !== $op->kind || array() !== $op->items || ! array_key_exists( 'scan', $op->request ) ) {
			return null;
		}

		return self::scan_request( $op->request, $op->next );
	}

	/**
	 * What a stored bulk "set" says, in numbers, about the objects that were looked at for it and are not written by it: how many were looked at, how many were left as they were, and how
	 * many were refused (they are not items; the next part never looks at them again, so they are unresolved). For a SCAN-ONLY part the numbers are those of the marker that scan_request()
	 * accepts; for an ordinary part (it has items) they are those of the summary of its request, and only when ordinary_summary() says that summary is exactly what the planner writes.
	 * Null for an operation that is not a bulk "set", and for one whose summary is not valid: the caller never reads null as "nothing was refused" (continuation() says summary_invalid or
	 * scan_invalid and the part does not continue). Numbers only: no value, no object, no cursor.
	 *
	 * @param Operation $op The stored operation.
	 * @return array{looked_at: int, unchanged: int, refused: int}|null
	 */
	public static function summary_of( Operation $op ): ?array {
		if ( Operation::KIND_BULK !== $op->kind || 'bulk' !== ( $op->request['op'] ?? null ) || 'set' !== ( $op->request['scope'] ?? null ) ) {
			return null;
		}

		if ( array_key_exists( 'scan', $op->request ) ) {
			$scan = self::scan_of( $op );

			return null === $scan ? null : array(
				'looked_at' => $scan['looked_at'],
				'unchanged' => $scan['unchanged'],
				'refused'   => $scan['refused'],
			);
		}

		$summary = array() === $op->items ? null : self::ordinary_summary( $op->request, count( $op->items ) );

		return null === $summary ? null : array(
			'looked_at' => $summary['looked_at'],
			'unchanged' => $summary['unchanged'],
			'refused'   => $summary['refused'],
		);
	}

	/**
	 * Whether the summary of the request of an ORDINARY part of a "set" (one that has items) is exactly what plan_set() writes, and what it says. It qualifies only when everything holds:
	 * "stats" has exactly the keys looked_at, planned, unchanged, refused and by_code, in that order; the first four are whole numbers; "planned" is the number of items of the operation
	 * (1 to Capacity::OBJECTS); "looked_at" is planned plus unchanged plus refused, or one more (the one object that did not fit the journal and starts the next part is looked at and is
	 * none of the three), and at most the most one share looks at (Capacity::SCAN_OBJECTS plus the page that crosses it); "by_code" is a map of words (a to z, 0 to 9 and the underscore,
	 * 1 to 40 characters) to whole numbers of at least one that add up to "refused"; and "errors" is a list of at most ERRORS_SHOWN entries and at most "refused". A summary that is missing,
	 * has other keys (an earlier build's, or a forged one) or does not add up is null: it is never read as zero, and nothing is repaired or made up for it.
	 *
	 * @param array<string, mixed> $request The stored request of the operation.
	 * @param int                  $items   The number of items of the operation.
	 * @return array{looked_at: int, planned: int, unchanged: int, refused: int}|null
	 */
	private static function ordinary_summary( array $request, int $items ): ?array {
		$stats = $request['stats'] ?? null;

		if ( ! is_array( $stats ) || array( 'looked_at', 'planned', 'unchanged', 'refused', 'by_code' ) !== array_keys( $stats ) ) {
			return null;
		}

		$looked    = $stats['looked_at'];
		$planned   = $stats['planned'];
		$unchanged = $stats['unchanged'];
		$refused   = $stats['refused'];

		if ( ! is_int( $looked ) || ! is_int( $planned ) || ! is_int( $unchanged ) || ! is_int( $refused ) || $planned !== $items || $planned < 1 || $planned > Capacity::OBJECTS || $unchanged < 0 || $refused < 0 ) {
			return null;
		}

		$accounted = $planned + $unchanged + $refused;

		if ( $looked < $accounted || $looked > $accounted + 1 || $looked > Capacity::SCAN_OBJECTS + Capacity::READ_PAGE || ! is_array( $stats['by_code'] ) ) {
			return null;
		}

		$counted = 0;

		foreach ( $stats['by_code'] as $word => $count ) {
			if ( ! is_string( $word ) || 1 !== preg_match( '/^[a-z0-9_]{1,40}$/D', $word ) || ! is_int( $count ) || $count < 1 ) {
				return null;
			}

			$counted += $count;
		}

		$errors = $request['errors'] ?? null;

		if ( $counted !== $refused || ! is_array( $errors ) || ! array_is_list( $errors ) || count( $errors ) > self::ERRORS_SHOWN || count( $errors ) > $refused ) {
			return null;
		}

		return array(
			'looked_at' => $looked,
			'planned'   => $planned,
			'unchanged' => $unchanged,
			'refused'   => $refused,
		);
	}

	/**
	 * The plan of a SCAN-ONLY part, made from the plan of the last share that was looked at: a share that found nothing to write and has more to scan (plan_set(): refused with
	 * scan_limit and a cursor), together with the counts of the shares before it that were passed over because nothing in them needed a decision (only shares in which no object
	 * was refused: the facade stops at the first share that has a refusal, and that share is this one). The plan has no item; its request is the one plan_set() made for the last
	 * share, with the start moved back to where the whole scan started, the counts of the whole scan, and the marker; its cursor is the one the last share reached. Null when what
	 * it is made of does not qualify (not an empty share with more to scan, no kept value, counts that do not add up): nothing is journalled for it.
	 *
	 * @param Plan                                                            $last   The plan of the last share.
	 * @param int                                                             $start  The place the whole scan started from.
	 * @param array{parts: int, looked_at: int, unchanged: int, refused: int} $passed The counts of the shares passed over before it.
	 * @param string                                                          $from   The identifier of the operation the scan continues from, empty for none.
	 */
	public static function scan_plan( Plan $last, int $start, array $passed, string $from ): ?Plan {
		$cursor = is_array( $last->request['next'] ?? null ) ? ( $last->request['next']['after'] ?? null ) : null;
		$stats  = is_array( $last->request['stats'] ?? null ) ? $last->request['stats'] : array();

		if ( $last->is_ok() || Code::SCAN_LIMIT !== $last->code || ! is_int( $cursor ) || ! is_int( $stats['looked_at'] ?? null ) || ! is_int( $stats['unchanged'] ?? null ) || ! is_int( $stats['refused'] ?? null ) || ! is_array( $stats['by_code'] ?? null ) ) {
			return null;
		}

		$request = $last->request;

		unset( $request['next'] );

		$looked    = $passed['looked_at'] + $stats['looked_at'];
		$unchanged = $passed['unchanged'] + $stats['unchanged'];
		$refused   = $passed['refused'] + $stats['refused'];

		$request['after'] = $start;
		$request['stats'] = array(
			'looked_at' => $looked,
			'planned'   => 0,
			'unchanged' => $unchanged,
			'refused'   => $refused,
			'by_code'   => $stats['by_code'],
		);
		$request['scan']  = array(
			'v'         => 1,
			'from'      => $from,
			'looked_at' => $looked,
			'unchanged' => $unchanged,
			'refused'   => $refused,
		);

		$next = array( 'after' => $cursor );

		return null === self::scan_request( $request, $next ) ? null : Plan::ok( array(), $request, $next );
	}

	/**
	 * How many objects of an operation are NOT written: the items in every state but "applied" (a conflict, a block, a failure, an uncertain write, a skipped object, and anything
	 * that is still pending or claimed) PLUS the objects that were looked at and refused for the part, in an ordinary part and in a SCAN-ONLY one alike (they are never items, so they are
	 * added once and counted nowhere else: summary_of()). Objects that were left as they were are not counted. Continuing past them leaves work unresolved, which the facade makes a
	 * person acknowledge. It is asked only of a part that continuation() accepted: a part whose summary is not valid is refused there (summary_invalid, scan_invalid) and never reaches
	 * this count, so the zero that summary_of() gives for it cannot let a part continue.
	 *
	 * @param Operation $op The stored operation.
	 */
	public static function unresolved( Operation $op ): int {
		$count = self::summary_of( $op )['refused'] ?? 0;

		foreach ( $op->items as $item ) {
			if ( Item::APPLIED !== $item->state ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * The fixed sentence of a word of REASONS (plain English, for a tool; the screen says the same in its own words).
	 *
	 * @param string $reason The word.
	 */
	public static function reason_message( string $reason ): string {
		return match ( $reason ) {
			'not_bulk_set' => 'This operation is not a bulk set of one field, so it has no next part.',
			'not_completed' => 'Only a part that was confirmed and finished can be followed by the next part.',
			'no_next' => 'This was the last part: there is nothing left to look at.',
			'request_invalid' => 'The stored request of this operation is not in the form this release reads, so the next part cannot be made from it.',
			'cursor_invalid' => 'The place where the next part would start is not valid, so the next part cannot be made from this operation.',
			'value_not_stored' => 'This operation did not keep the value it set (it was made before the next part could continue from it, or the value was too large to keep), so it cannot continue. Start a new bulk set from its cursor with the value.',
			'value_invalid' => 'The value this operation kept is not a valid value of its field any more, so the next part cannot be made from it.',
			'items_disagree' => 'The journal of this operation does not agree with its request, so the next part cannot be made from it.',
			'scan_invalid' => 'The scan this operation recorded is not exactly what the planner makes (its counts, its place or its value do not agree), so the next part cannot be made from it.',
			'summary_invalid' => 'The counts this operation recorded of the objects it looked at (planned, left as they were, refused) are missing or do not add up, so the next part cannot be made from it.',
			'unresolved_rows' => 'Some objects of this part were not written, or were looked at and refused when it was planned and could not be changed. Acknowledge that they stay unresolved to continue.',
			'changed_meanwhile' => 'The operation changed while the next part was being made. Read it again.',
			default => '',
		};
	}

	/**
	 * Records one refusal: counted by word, and named (the ID, the word, the field) while the summary has room.
	 *
	 * @param list<array{id: int, c: string, f: string}> $errors  The refusals named so far (appended to).
	 * @param array<string, int>                         $by_code The refusals counted by word (updated).
	 * @param int                                        $id      The object.
	 * @param string                                     $code    A Code word.
	 * @param string                                     $field   The field it is about, empty for the object.
	 */
	private function refuse( array &$errors, array &$by_code, int $id, string $code, string $field ): void {
		$by_code[ $code ] = ( $by_code[ $code ] ?? 0 ) + 1;

		if ( count( $errors ) < self::ERRORS_SHOWN ) {
			$errors[] = array(
				'id' => $id,
				'c'  => $code,
				'f'  => $field,
			);
		}
	}
}
