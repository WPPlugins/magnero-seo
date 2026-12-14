<?php
/**
 * What a planner made: the items of one operation part, the summary of the request, and where the next part would continue.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\Portability\Item;

/**
 * Immutable. A plan is never stored by itself: the engine stores it as the preview of an operation (Engine::create()). "status" is "ok" or "refused" (the
 * code says why); "items" are the planned items, indexes from 1; "request" is the summary that is stored with the operation (what was asked for and the counts
 * of what was found; it is the PRIVATE request of the stored operation, and the one value it may hold is the canonical value of a bulk "set", kept for the next part: no public
 * projection copies it, see OperationView); "next" is the cursor of the next part when the job is larger than one operation, null when nothing is left.
 *
 * A plan with no item is not stored by Engine::create() (it refuses one for every caller). The one plan with no item that the engine stores is the plan of a SCAN-ONLY part of a
 * bulk "set": an "ok" plan whose request carries the strict scan marker and whose cursor advances, made only by BulkPlanner::scan_plan() and judged again by
 * BulkPlanner::scan_request() inside Engine::create_scan(); anything else with no item is still refused.
 */
final class Plan {

	/**
	 * Creates the plan; ok() and refused() are the way in.
	 *
	 * @param string                    $status  "ok" or "refused".
	 * @param string                    $code    A Code word, empty for none.
	 * @param array<int, Item>          $items   The items.
	 * @param array<string, mixed>      $request The summary of the request.
	 * @param array<string, mixed>|null $next    The cursor of the next part, null for none.
	 *
	 * @phpstan-param list<Item> $items
	 */
	private function __construct(
		public readonly string $status,
		public readonly string $code,
		public readonly array $items,
		public readonly array $request,
		public readonly ?array $next,
	) {
	}

	/**
	 * A plan.
	 *
	 * @param array<int, Item>          $items   The items.
	 * @param array<string, mixed>      $request The summary of the request.
	 * @param array<string, mixed>|null $next    The cursor of the next part.
	 *
	 * @phpstan-param list<Item> $items
	 */
	public static function ok( array $items, array $request, ?array $next ): self {
		return new self( 'ok', '', $items, $request, $next );
	}

	/**
	 * A refusal.
	 *
	 * @param string               $code    A Code word.
	 * @param array<string, mixed> $request The summary of the request, for the answer.
	 */
	public static function refused( string $code, array $request = array() ): self {
		return new self( 'refused', $code, array(), $request, null );
	}

	/**
	 * Whether the plan can be made an operation.
	 */
	public function is_ok(): bool {
		return 'ok' === $this->status;
	}
}
