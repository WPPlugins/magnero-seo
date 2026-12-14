<?php
/**
 * Visits the posts of a batch with their exact meta read within a byte budget.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\SpecialSitemaps;

use Closure;
use InvalidArgumentException;
use MagneroSEO\Domain\Sitemap\SourceError;
use MagneroSEO\Infrastructure\WordPress\Sitemap\MetaRows;
use MagneroSEO\Infrastructure\WordPress\Sitemap\MetaScope;
use MagneroSEO\Infrastructure\WordPress\Sitemap\OperationGuard;
use RuntimeException;
use WP_Post;

/**
 * Runs a callback over every post of a batch while the single reads of a few exact meta keys (get_post_meta( $id, $key, true ), as the indexing policy
 * and the document of the post read them) are answered from rows that the bounded reader of the sitemap measured on the database server first
 * (MetaRows through MetaScope): WordPress never loads every meta key of every post of the batch for this. The scope covers the longest prefix of the
 * posts whose stored values fit the budget; the rest are visited in the next round, until every post was visited exactly once.
 *
 * A post whose first value alone does not fit the budget (the fixed SourceError MEMORY_BUDGET) is not skipped silently: the callback is called for it
 * with readable = false, outside any scope, and it must not read that post's meta. Any other failure of the reader is the SourceError it raised,
 * unchanged. What a callback of WordPress or of another plugin reads while the scope runs is outside the budget.
 *
 * Inside a routed operation a copy made by with_guard() proves the operation at the entry of scan(), around the preparation of every scope, around every run of a scope, around every single visit (the visit of a post
 * whose meta cannot be read included), and once more when the last round is done. A visit that leaves the site is therefore the last one: the next post of the round and the next round are never reached, while the
 * scope keeps its own existing cleanup (the finally of MetaScope::run() still attempts to remove its exact filter closure; an outside remove_filter that throws is swallowed only when another error is already on its
 * way, so a removal is not guaranteed after a throwing outside call; nothing is added to it, nothing else is reset here and nothing is promised beyond what that scope does). The latch of scan() of that copy is set before the guard is asked and released when the
 * call ends, so a call that is reached again by itself while it runs (through the guard, the database or a visit) is refused with a fixed text before anything is asked. Without a guard none of this applies. What a
 * scope or a visit does inside one call is not seen, and nothing here undoes it.
 */
final class Reader {

	/**
	 * The fixed text of the refusal of a call that is reached again while it runs.
	 */
	private const REENTERED = 'The special meta reader is already running.';

	/**
	 * Whether scan() is running on a guarded copy.
	 *
	 * @var bool
	 */
	private bool $running = false;

	/**
	 * Creates the reader. Nothing is asked of the database, the environment or the guard here.
	 *
	 * @param MetaRows            $rows  The bounded reader of exact meta rows.
	 * @param OperationGuard|null $guard The proof of a routed operation; null for a reader that is used on its own.
	 */
	public function __construct( private readonly MetaRows $rows, private readonly ?OperationGuard $guard = null ) {
	}

	/**
	 * The same reader of the same meta rows with another guard. Pure: the copy has its own latch and nothing is asked here.
	 *
	 * @param OperationGuard $guard The proof of the routed operation the copy works in.
	 */
	public function with_guard( OperationGuard $guard ): self {
		return new self( $this->rows, $guard );
	}

	/**
	 * Visits the posts.
	 *
	 * @param array<int, WP_Post>           $posts  The posts, strictly ascending by ID.
	 * @param array<int, string>            $keys   The exact meta keys that are read, distinct.
	 * @param int                           $budget The most bytes the values of each key may take for one round, at least 1.
	 * @param callable(WP_Post, bool): void $visit  Called once for each post; the second argument is false for a post whose meta cannot be read within the budget.
	 * @throws SourceError When the database fails or the answer is not what was asked for (an InvalidArgumentException of the scope, when the posts or the keys are not valid, passes through unchanged).
	 * @throws RuntimeException Only on a guarded copy: with the fixed text of the guard when a proof fails, and with a fixed text when the call is reached again while it runs.
	 * @phpstan-throws InvalidArgumentException|SourceError
	 */
	public function scan( array $posts, array $keys, int $budget, callable $visit ): void {
		$guard = $this->guard;

		if ( null === $guard ) {
			$this->walk( $posts, $keys, $budget, $visit, null );

			return;
		}

		if ( $this->running ) {
			$error = new RuntimeException( self::REENTERED );

			throw $error;
		}

		$this->running = true;

		try {
			$guard->check();

			$this->walk( $posts, $keys, $budget, $visit, $guard );

			$guard->check();
		} finally {
			$this->running = false;
		}
	}

	/**
	 * The rounds of scan(): the same walk with or without the proof of a routed operation.
	 *
	 * @param array<int, WP_Post>           $posts  The posts, strictly ascending by ID.
	 * @param array<int, string>            $keys   The exact meta keys that are read, distinct.
	 * @param int                           $budget The most bytes the values of each key may take for one round.
	 * @param callable(WP_Post, bool): void $visit  Called once for each post.
	 * @param OperationGuard|null           $guard  The proof of the operation, null for none.
	 * @throws SourceError When the database fails or the answer is not what was asked for (an InvalidArgumentException of the scope passes through unchanged).
	 * @phpstan-throws InvalidArgumentException|SourceError
	 */
	private function walk( array $posts, array $keys, int $budget, callable $visit, ?OperationGuard $guard ): void {
		$remaining = array_values( $posts );

		while ( array() !== $remaining ) {
			try {
				$scope = self::through( $guard, fn (): MetaScope => MetaScope::prepare( $this->rows, $remaining, $keys, $budget ) );
			} catch ( SourceError $error ) {
				if ( SourceError::MEMORY_BUDGET !== $error->reason ) {
					throw $error;
				}

				$first = array_shift( $remaining );

				self::visiting( $guard, $visit, $first, false );

				continue;
			}

			$covered   = max( 1, $scope->covered() );
			$slice     = array_slice( $remaining, 0, $covered );
			$remaining = array_slice( $remaining, $covered );

			// The run of the scope is one explicit call between two proofs, and each visit inside it is another one: a visit that leaves the site is the last, and the existing cleanup of the scope is still attempted.
			self::through(
				$guard,
				static function () use ( $scope, $slice, $visit, $guard ): bool {
					$scope->run(
						static function () use ( $slice, $visit, $guard ): void {
							foreach ( $slice as $post ) {
								self::visiting( $guard, $visit, $post, true );
							}
						}
					);

					return true;
				}
			);
		}
	}

	/**
	 * One visit: between the two proofs of the guard when there is one, as it is without one.
	 *
	 * @param OperationGuard|null           $guard    The proof of the operation, null for none.
	 * @param callable(WP_Post, bool): void $visit    The callback of scan().
	 * @param WP_Post                       $post     The post.
	 * @param bool                          $readable Whether its meta can be read within the budget.
	 * @throws RuntimeException With the fixed text of the guard when a proof fails.
	 */
	private static function visiting( ?OperationGuard $guard, callable $visit, WP_Post $post, bool $readable ): void {
		self::through(
			$guard,
			static function () use ( $visit, $post, $readable ): bool {
				$visit( $post, $readable );

				return true;
			}
		);
	}

	/**
	 * Makes one explicit call: between the two proofs of the guard when there is one, as it is without one.
	 *
	 * @template T
	 * @param OperationGuard|null $guard The proof of the operation, null for none.
	 * @param Closure             $read  The call.
	 * @return T What the call gave.
	 * @throws RuntimeException With the fixed text of the guard when a proof fails.
	 *
	 * @phpstan-param Closure(): T $read
	 */
	private static function through( ?OperationGuard $guard, Closure $read ): mixed {
		return null === $guard ? $read() : $guard->run( $read );
	}
}
