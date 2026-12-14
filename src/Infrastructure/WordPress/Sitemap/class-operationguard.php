<?php
/**
 * The proof of a routed sitemap operation: one question, asked again at every explicit boundary of the operation.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Sitemap;

use Closure;
use RuntimeException;
use Throwable;

/**
 * Holds the one closure that says whether the operation may still go on (the caller makes it from its own proof, for example that the site the operation started in is still the current one) and asks it
 * at the boundaries the operation names: check() before and after an explicit call of run(), and wherever the operation calls it itself. The constructor only stores the closure; nothing is asked there.
 *
 * Only the literal true allows. Any other answer, and a closure that throws, is the one fixed refusal (a RuntimeException with a fixed text, no previous exception and no detail of what the closure said or threw). The
 * question has a latch that is set BEFORE the closure is called, so a closure (or a getter it calls) that reaches back to check() or run() of the same guard is refused at once instead of recursing, and the latch is
 * released when the closure returns or throws. The guard remembers nothing else: a refusal is not kept, so a later check of an operation whose closure answers true again passes. An operation that has to stay
 * refused after the first refusal does it in its own closure.
 *
 * What it does not do: run() does not undo anything. A call that changed something before the proof after it failed has changed it; only the NEXT explicit call is stopped. What happens inside the call (a driver,
 * a hook, a getter), and a change that happens and is undone between two checks, is not seen.
 */
final class OperationGuard {

	/**
	 * The fixed text of the refusal.
	 */
	private const REFUSED = 'The sitemap operation is no longer allowed to continue.';

	/**
	 * Whether the question is being asked, so that a closure that asks it again is refused.
	 *
	 * @var bool
	 */
	private bool $checking = false;

	/**
	 * Creates the guard. Nothing is asked here.
	 *
	 * @param Closure $allow Called without arguments at every check; the operation may go on only when it gives the literal true.
	 */
	public function __construct( private readonly Closure $allow ) {
	}

	/**
	 * Asks the question once.
	 *
	 * @throws RuntimeException With the fixed text when the answer is anything but the literal true, when the closure throws, and when the question is already being asked.
	 */
	public function check(): void {
		if ( $this->checking ) {
			$error = new RuntimeException( self::REFUSED );

			throw $error;
		}

		$this->checking = true;
		$allowed        = false;

		try {
			$allowed = true === ( $this->allow )();
		} catch ( Throwable ) {
			$allowed = false;
		} finally {
			$this->checking = false;
		}

		if ( ! $allowed ) {
			$error = new RuntimeException( self::REFUSED );

			throw $error;
		}
	}

	/**
	 * Makes one explicit call between two proofs: the proof before it, the call, the proof after it. What the call gives is returned unchanged, and what it throws reaches the caller as it is (no proof after a failure:
	 * the failure is what the caller sees). A failed proof after the call means the value is not handed on.
	 *
	 * @template T
	 * @param Closure $read The call, made with no arguments.
	 * @return T What the call gave.
	 * @throws RuntimeException With the fixed text when a proof fails.
	 *
	 * @phpstan-param Closure(): T $read
	 */
	public function run( Closure $read ): mixed {
		$this->check();

		$value = $read();

		$this->check();

		return $value;
	}
}
