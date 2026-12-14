<?php
/**
 * The site context an operation starts in, and the one scoped switch into another site.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Multisite;

use Closure;
use Throwable;

/**
 * The origin of one multisite operation (the raw current site and the core switch stack at the moment it was captured) and the single place that switches
 * into another site for it and gives the context back.
 *
 * capture() reads the current site (a positive integer) and the core switch stack ($GLOBALS['_wp_switched_stack'], which must be a list; it is read, never written
 * here) and answers null when either cannot be proven. holds() says whether that origin is still exactly the current context.
 *
 * run() refuses an origin that moved (context_changed, nothing is switched), switches only when the target differs from the origin (switch_to_blog()), and verifies
 * that the target is current and that the stack is exactly the origin stack plus this call's own entry before the body is called. The body is called with one closure
 * that answers whether the target and that owned stack are still in place (a body that makes several outside calls asks it between them). Whatever the body throws is
 * the fixed reason "exception" (never its text). In a finally block only this call's own frame is given back, with exactly one restore_current_blog(): when the target
 * and the owned stack are positively there (also after a switch call that threw after it had formed the frame), or, when they are not, only when the origin is simply still
 * the current context and the switch call never returned. A site or stack that the body or an outside call changed, consumed, pushed or replaced is not repaired and
 * not unwound (that would unwind a foreign switch): "restored" is then false. There is no loop, no global rewrite and no switch beyond that one.
 *
 * The answer is array{value, reason, restored}. The reason is empty when the body completed, else one of context_unavailable (the target was not provable or the
 * switch did not take), context_changed (the origin had moved before anything was done), exception, or context_restore_failed (restored is false; it wins over every
 * other reason a caller reports, and the value of a body that ran is kept for code-only diagnostics). It makes no promise of database, permission or atomicity, and a switch away
 * and back that happens invisibly inside one outside call is not seen. Nothing is cached; every call reads the context again.
 */
final class SiteContext {

	/**
	 * Creates the origin; capture() is the way in.
	 *
	 * @param int   $blog  The current site at capture.
	 * @param array $stack The core switch stack at capture.
	 *
	 * @phpstan-param list<mixed> $stack
	 */
	private function __construct( private readonly int $blog, private readonly array $stack ) {
	}

	/**
	 * The current context as the origin of an operation, or null when it cannot be proven (a current site that is not a positive integer, a stack that is not a list, or anything that throws).
	 *
	 * @phpstan-impure
	 */
	public static function capture(): ?self {
		try {
			$blog  = get_current_blog_id();
			$stack = self::stack();
		} catch ( Throwable ) {
			return null;
		}

		if ( ! is_int( $blog ) || $blog < 1 || null === $stack ) {
			return null;
		}

		return new self( $blog, $stack );
	}

	/**
	 * Whether the current site and the core switch stack are still exactly the captured origin.
	 *
	 * @phpstan-impure
	 */
	public function holds(): bool {
		try {
			return self::is( $this->blog, $this->stack );
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Runs the body inside the target site and gives the context back.
	 *
	 * A caller accepts the value only when the reason is empty AND restored is true. restored is true also for an early refusal (context_unavailable for a target below 1, context_changed): that says only that
	 * no frame of this call was left behind (nothing was switched), it does NOT prove that the origin is the current context (ask holds() for that).
	 *
	 * @param int     $blog The target site (a positive integer).
	 * @param Closure $body Called with one closure that says whether the target and this call's owned stack are still in place (a body written for no argument may ignore it); its answer is kept as the value.
	 * @return array{value: mixed, reason: string, restored: bool}
	 *
	 * @phpstan-param Closure(Closure():bool): mixed $body
	 * @phpstan-impure
	 */
	public function run( int $blog, Closure $body ): array {
		if ( $blog < 1 ) {
			return self::answer( null, 'context_unavailable', true );
		}

		if ( ! $this->holds() ) {
			return self::answer( null, 'context_changed', true );
		}

		$switch  = $this->blog !== $blog;
		$owned   = $switch ? array_merge( $this->stack, array( $this->blog ) ) : $this->stack;
		$entered = false;
		$value   = null;
		$reason  = 'context_unavailable';

		try {
			if ( $switch ) {
				switch_to_blog( $blog );
				$entered = true;
			}

			if ( self::is( $blog, $owned ) ) {
				$reason = '';
				$value  = $body( static fn (): bool => self::is( $blog, $owned ) );
			}
		} catch ( Throwable ) {
			$value  = null;
			$reason = 'exception';
		} finally {
			$restored = $this->restore( $switch, $entered, $blog, $owned );
		}

		return self::answer( $value, $reason, $restored );
	}

	/**
	 * Gives the context back: exactly the one switch this call made, and only when the site and the stack are still as this call left them.
	 *
	 * Without a switch the context must simply still be the origin. With one, this call's own frame must be positively there (the target current and the stack the origin
	 * stack plus the origin site: also when the switch call threw after it had pushed it) and is then popped once; when it is not there, the only acceptable state is the
	 * origin with a switch call that never returned (it threw before doing anything). A site or stack that a callback changed or consumed is not repaired and not unwound.
	 *
	 * @param bool  $switch  Whether this call needed a switch.
	 * @param bool  $entered Whether this call's switch_to_blog() returned.
	 * @param int   $blog    The target site.
	 * @param array $owned   The stack this call's switch produced.
	 *
	 * @phpstan-param list<mixed> $owned
	 */
	private function restore( bool $switch, bool $entered, int $blog, array $owned ): bool {
		try {
			if ( ! $switch ) {
				return $this->holds();
			}

			if ( self::is( $blog, $owned ) ) {
				return true === restore_current_blog() && $this->holds();
			}

			return ! $entered && $this->holds();
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Whether the current site is this one and the core switch stack is exactly this list.
	 *
	 * @param int   $blog  The site that must be current.
	 * @param array $stack The stack that must be in place.
	 *
	 * @phpstan-param list<mixed> $stack
	 */
	private static function is( int $blog, array $stack ): bool {
		return get_current_blog_id() === $blog && self::stack() === $stack;
	}

	/**
	 * The core switch stack as a list, or null when it cannot be read as one (no write to it happens anywhere in this class).
	 *
	 * @return list<mixed>|null
	 */
	private static function stack(): ?array {
		$stack = $GLOBALS['_wp_switched_stack'] ?? array();

		return is_array( $stack ) && array_is_list( $stack ) ? $stack : null;
	}

	/**
	 * Shapes one answer.
	 *
	 * @param mixed  $value    What the body answered (null when it did not run or threw).
	 * @param string $reason   The fixed reason, empty when the body completed.
	 * @param bool   $restored Whether the context is back as it was (nothing owned was left behind).
	 * @return array{value: mixed, reason: string, restored: bool}
	 */
	private static function answer( mixed $value, string $reason, bool $restored ): array {
		return array(
			'value'    => $value,
			'reason'   => $restored ? $reason : 'context_restore_failed',
			'restored' => $restored,
		);
	}
}
