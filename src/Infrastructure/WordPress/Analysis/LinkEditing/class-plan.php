<?php
/**
 * A built preview: the rows, the exact changes, what to show and why a request was refused.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing;

use MagneroSEO\Domain\Analysis\LinkEditing\EditRequest;
use MagneroSEO\Domain\Analysis\LinkEditing\ObjectRow;
use MagneroSEO\Domain\Analysis\LinkEditing\Patch;

/**
 * The result of Planner::plan(): one ObjectRow for every post the request named or found (planned or skipped, each with its reason), the Patch of every planned
 * post (the exact byte ranges that a confirmation will write and the journal will keep), what a person is shown for each post (title, whether it may be edited,
 * a few exact fragments) and the digest that a confirmation must name. A plan that is refused has a code and may still carry rows, to show why.
 *
 * The patches and the fragments exist only in memory: what is stored by a preview is the rows and the digest; the patches are stored when a post is about to be
 * written (the journal), and are rebuilt from the same body by the same code if a preview is shown again, and the digest proves the rebuilt plan is the one confirmed.
 */
final class Plan {

	/**
	 * Creates the plan.
	 *
	 * @param EditRequest                                                                                                                                 $request  The request.
	 * @param array<int, ObjectRow>                                                                                                                       $rows     The posts, in the order they were named or found.
	 * @param array<int, Patch>                                                                                                                           $patches  The changes of each planned post, by post ID.
	 * @param array<int, array{title: string, edit: string, fragments: array<int, array{prefix: string, before: string, after: string, suffix: string}>}> $display  What to show for each post, by post ID.
	 * @param string                                                                                                                                      $digest   The first 32 digits of the fingerprint of the plan; empty when refused.
	 * @param string                                                                                                                                      $code     A Code word when the request is refused, empty otherwise.
	 * @param string                                                                                                                                      $detail   A fixed word that says more about a refusal (the reason a target is not eligible), empty for none.
	 * @param array<string, string>                                                                                                                       $problems Rules that were left out and why: rule id => reason.
	 * @param int                                                                                                                                         $bytes    What the journal of the operation will need, in bytes.
	 * @param bool                                                                                                                                        $more     Whether the posts found go beyond this page.
	 * @param int                                                                                                                                         $found    How many posts were found in all (for a finding mode), 0 otherwise.
	 * @param bool                                                                                                                                        $capped   Whether the stored link facts list fewer posts than link to the address (a finding mode that reads them).
	 * @param Target|null                                                                                                                                 $target   The new target of a replacement or an insertion, when it is a post of this site.
	 */
	public function __construct(
		public readonly EditRequest $request,
		public readonly array $rows,
		public readonly array $patches,
		public readonly array $display,
		public readonly string $digest,
		public readonly string $code,
		public readonly string $detail,
		public readonly array $problems,
		public readonly int $bytes,
		public readonly bool $more,
		public readonly int $found,
		public readonly bool $capped,
		public readonly ?Target $target,
	) {
	}

	/**
	 * A plan that is refused as a whole.
	 *
	 * @param EditRequest                                                                                                                                 $request  The request.
	 * @param string                                                                                                                                      $code     A Code word.
	 * @param string                                                                                                                                      $detail   A fixed word that says more, empty for none.
	 * @param array<string, string>                                                                                                                       $problems Rules that were left out and why.
	 * @param array<int, ObjectRow>                                                                                                                       $rows     The rows that were built before the refusal, to show why.
	 * @param array<int, array{title: string, edit: string, fragments: array<int, array{prefix: string, before: string, after: string, suffix: string}>}> $display What to show for each of those rows, by post ID.
	 */
	public static function refused( EditRequest $request, string $code, string $detail = '', array $problems = array(), array $rows = array(), array $display = array() ): self {
		return new self( $request, $rows, array(), $display, '', $code, $detail, $problems, 0, false, 0, false, null );
	}

	/**
	 * Whether the plan is refused.
	 */
	public function is_refused(): bool {
		return '' !== $this->code;
	}

	/**
	 * How many posts have changes planned.
	 */
	public function planned(): int {
		return count( $this->patches );
	}

	/**
	 * How many changes are planned in all.
	 */
	public function edits(): int {
		$total = 0;

		foreach ( $this->patches as $patch ) {
			$total += $patch->count();
		}

		return $total;
	}
}
