<?php
/**
 * Binds one reviewed AI selection to one bounded multi-item operation.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\AI\{Approval, BatchApproval, Drafts, Kind};
use MagneroSEO\Domain\Portability\{Canon, Code, Item, Operation};
use MagneroSEO\Domain\Schema\Advanced\Entry;
use Throwable;

/**
 * Reuses the single-item planner without weakening its operation binding. No journal or content is written here. Different kinds may share a post;
 * repeated kinds on one post are refused, and schema entry identifiers are reserved across the complete selection. Already-current rows retain explicit same-value journal items. Invalid rows reject admission without returning a partial plan.
 */
final class AiBatchPlanner {
	/**
	 * Creates a lazy planner and binder.
	 *
	 * @param AiPlanner $single Existing one-draft planner.
	 * @param AiBasis   $basis Current content and settings.
	 * @param Rights    $rights Live rights.
	 * @param int       $blog Site ID.
	 * @param string    $site Home hash.
	 */
	public function __construct( private readonly AiPlanner $single, private readonly AiBasis $basis, private readonly Rights $rights, private readonly int $blog, private readonly string $site ) {
	}

	/**
	 * The exact private operation request. No suggestion text is copied into it.
	 *
	 * @param BatchApproval $selection Reviewed draft digests.
	 * @param int           $user Approving owner.
	 * @return array<string,mixed>
	 */
	public static function request( BatchApproval $selection, int $user ): array {
		return array(
			'op'     => 'ai-batch',
			'scope'  => Item::OBJECT_POST,
			'items'  => $selection->items(),
			'digest' => $selection->digest(),
			'by'     => $user,
		);
	}

	/**
	 * Plans the whole selection or returns no items with a fixed refusal code.
	 *
	 * @param BatchApproval $selection Reviewed selection.
	 * @param Drafts        $doc Fresh stored drafts.
	 * @param int           $user Actor.
	 * @return array{items:list<Item>,code:string}
	 */
	public function plan( BatchApproval $selection, Drafts $doc, int $user ): array {
		if ( ! $this->rights->may_run( Operation::KIND_AI, $user ) ) {
			return array(
				'items' => array(),
				'code'  => Code::FORBIDDEN,
			);
		}
		$items    = array();
		$objects  = array();
		$reserved = array();
		try {
			foreach ( $selection->items() as $row ) {
				$draft = $doc->draft( $row['draft'] );
				if ( null === $draft || Drafts::PENDING !== $draft['state'] || ! hash_equals( $row['digest'], Approval::digest( $draft ) ) ) {
					return array(
						'items' => array(),
						'code'  => Code::INVALID_VALUE,
					);
				}
				if ( ! $this->rights->may_manage( $draft['user'], $user ) ) {
					return array(
						'items' => array(),
						'code'  => Code::FORBIDDEN,
					);
				}
				if ( isset( $objects[ $draft['oid'] . ':' . $draft['kind'] ] ) ) {
					return array(
						'items' => array(),
						'code'  => Code::OBJECT_CONFLICT,
					);
				}
				if ( ! $this->single->wires( $draft['kind'] ) ) {
					return array(
						'items' => array(),
						'code'  => Code::UNAVAILABLE,
					);
				}
				if ( '' !== $this->basis->stale( $draft, $user ) ) {
					return array(
						'items' => array(),
						'code'  => Code::STALE_FIELD,
					);
				}
				$planned = $this->single->plan( $draft, $user, $reserved[ $draft['oid'] ] ?? array(), true );
				if ( null === $planned['item'] ) {
					return array(
						'items' => array(),
						'code'  => $planned['unchanged'] ? Code::NO_CHANGE : ( Code::is_known( $planned['code'] ) ? $planned['code'] : Code::INVALID_VALUE ),
					);
				}
				$items[] = $planned['item']->with( array( 'index' => count( $items ) + 1 ) );
				$objects[ $draft['oid'] . ':' . $draft['kind'] ] = true;
				if ( Kind::is_schema( $draft['kind'] ) && ! $planned['unchanged'] ) {
					$entry = json_decode( (string) $planned['item']->fields[0]->after, true, 12 );
					if ( ! is_array( $entry ) || ! isset( $entry[0] ) || ! is_array( $entry[0] ) ) {
						return array(
							'items' => array(),
							'code'  => Code::INVALID_VALUE,
						);
					}
					$reserved[ $draft['oid'] ][] = $entry[0];
				}
			}
		} catch ( Throwable ) {
			return array(
				'items' => array(),
				'code'  => Code::READ_FAILED,
			);
		}
		return array(
			'items' => $items,
			'code'  => '',
		);
	}

	/**
	 * Reads only an exact bounded request belonging to this site and operation owner.
	 *
	 * @param Operation $op Stored operation.
	 */
	public function selection( Operation $op ): ?BatchApproval {
		if ( Operation::KIND_AI !== $op->kind || '' !== $op->provider || $op->blog !== $this->blog || $op->site !== $this->site || null !== $op->next || $op->owner < 1 ) {
			return null;
		}
		$selection = BatchApproval::from_input( $op->request['items'] ?? null );
		return null !== $selection && Canon::same( $op->request, self::request( $selection, $op->owner ) ) ? $selection : null;
	}

	/**
	 * Validates the entire exact item/selection/draft binding, independent of runtime item states.
	 *
	 * @param Operation $op Stored operation.
	 * @param Drafts    $doc Fresh drafts, potentially already claimed.
	 */
	public function binds( Operation $op, Drafts $doc ): string {
		$selection = $this->selection( $op );
		if ( null === $selection || count( $op->items ) !== count( $selection->items() ) ) {
			return 'request';
		}
		$objects = array();
		$entries = array();
		foreach ( $selection->items() as $position => $row ) {
			$draft = $doc->draft( $row['draft'] );
			$item  = $op->items[ $position ];
			if ( null === $draft || ! hash_equals( $row['digest'], Approval::digest( $draft ) ) || $item->index !== $position + 1 || ! $this->single->matches( $item, $draft ) || isset( $objects[ $item->object_id . ':' . $draft['kind'] ] ) ) {
				return 'items';
			}
			$objects[ $item->object_id . ':' . $draft['kind'] ] = true;
			if ( Item::TARGET_SCHEMA === $item->target ) {
				$decoded = json_decode( (string) $item->fields[0]->after, true, 12 );
				if ( ! is_array( $decoded ) || ! isset( $decoded[0] ) || ! is_array( $decoded[0] ) ) {
					return 'items';
				}
				$read = Entry::read( $decoded[0], false, '', true );
				if ( null === $read['entry'] || array() !== $read['issues'] || ! Canon::same( $decoded[0], $read['entry']->to_array() ) ) {
					return 'items';
				}
				$key = $item->object_id . ':' . $read['entry']->id;
				if ( isset( $entries[ $key ] ) ) {
					return 'items';
				}
				$entries[ $key ] = true;
			}
		}
		return '';
	}
}
