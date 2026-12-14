<?php
/**
 * Rechecks the stored AI approval immediately before a journalled content write.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\AI\Approval;
use MagneroSEO\Domain\AI\Drafts;
use MagneroSEO\Domain\Portability\Canon;
use MagneroSEO\Domain\Portability\Code;
use MagneroSEO\Domain\Portability\Item;
use MagneroSEO\Domain\Portability\Operation;
use MagneroSEO\Infrastructure\Queue\Clock;
use MagneroSEO\Infrastructure\WordPress\AI\Store;

/**
 * A general engine confirmation is insufficient: the same operation must also hold a real draft claim.
 * The inner target retains its SQL fence and byte comparison; these separate reads are not one transaction.
 */
final class AiWriteGuard {

	/**
	 * Holds the same stores and validators used by the approval path.
	 *
	 * @param SlotStore           $slots   The operation journal.
	 * @param Store               $drafts  The AI draft document, always read fresh.
	 * @param AiPlanner           $planner The exact request and item binding validator.
	 * @param AiBasis             $basis   Current content, model, prompt and retention checks.
	 * @param Rights              $rights  Live operation and object rights.
	 * @param Clock               $clock   The operation clock.
	 * @param AiBatchPlanner|null $batch Optional whole-selection validator; batches are refused when absent.
	 *
	 * @phpstan-param Store<Drafts> $drafts
	 */
	public function __construct(
		private readonly SlotStore $slots,
		private readonly Store $drafts,
		private readonly AiPlanner $planner,
		private readonly AiBasis $basis,
		private readonly Rights $rights,
		private readonly Clock $clock,
		private readonly ?AiBatchPlanner $batch = null,
	) {
	}

	/**
	 * Empty only for an exact live operation item with its matching approved draft; otherwise a fixed journal code.
	 *
	 * @param Item                 $item  The claimed item about to be written.
	 * @param array<string, mixed> $fence The operation fence.
	 */
	public function check( Item $item, array $fence ): string {
		if ( ! FencedSql::is_valid( $fence ) ) {
			return Code::FENCED;
		}

		$op = $this->slots->read( $fence['operation'] )['operation'];

		if ( null === $op || Operation::KIND_AI !== $op->kind || Operation::APPLYING !== $op->status || $op->run !== $fence['run'] || $op->lease !== $fence['deadline'] || $op->lease <= $this->clock->now() ) {
			return Code::FENCED;
		}

		$held = $op->item( $fence['index'] );

		if ( null === $held || Item::CLAIMED !== $held->state || $held->claim !== $fence['claim'] || ! Canon::same( $held->to_array(), $item->to_array() ) ) {
			return Code::FENCED;
		}

		$doc = $this->drafts->read( true )['doc'];

		if ( null === $doc ) {
			return Code::READ_FAILED;
		}

		$draft = $doc->draft( $item->source['so'] );

		if ( null === $draft || Drafts::APPLYING !== $draft['state'] || null === $draft['apply'] || Drafts::CLAIM !== $draft['apply']['status'] || $draft['apply']['op'] !== $op->id || $draft['apply']['user'] !== $op->actor ) {
			return Code::FORBIDDEN;
		}

		if ( ! $this->rights->may_run( Operation::KIND_AI, $op->actor ) || ! $this->rights->may_manage( $op->owner, $op->actor ) || ! $this->rights->may_manage( $draft['user'], $op->actor ) ) {
			return Code::FORBIDDEN;
		}

		$refused = $this->rights->refusal( $item, $op->actor );

		if ( '' !== $refused ) {
			return Code::is_known( $refused ) ? $refused : Code::FORBIDDEN;
		}

		if ( 'ai-batch' === ( $op->request['op'] ?? null ) ) {
			if ( null === $this->batch || '' !== $this->batch->binds( $op, $doc ) ) {
				return Code::INVALID_VALUE;
			}
			$selection = $this->batch->selection( $op );
			if ( null === $selection ) {
				return Code::INVALID_VALUE;
			}
			foreach ( $selection->items() as $row ) {
				$other = $doc->draft( $row['draft'] );
				if ( null === $other || Drafts::APPLYING !== $other['state'] || null === $other['apply'] || Drafts::CLAIM !== $other['apply']['status'] || $other['apply']['op'] !== $op->id || $other['apply']['user'] !== $op->actor || ! $this->rights->may_manage( $other['user'], $op->actor ) ) {
					return Code::FORBIDDEN;
				}
			}
			return '' === $this->basis->stale_after( $draft, $op->actor, $op, $item, $this->planner ) ? '' : Code::STALE_FIELD;
		} elseif ( '' !== $this->planner->binds( $op, $draft, Approval::digest( $draft ) ) ) {
			return Code::INVALID_VALUE;
		}

		return '' === $this->basis->stale( $draft, $op->actor ) ? '' : Code::STALE_FIELD;
	}
}
