<?php
/**
 * Single WP-Cron events that wake the queue.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\Queue;

use MagneroSEO\Infrastructure\WordPress\OptionRowFrame;

/**
 * The scheduler on WP-Cron: one single event of the tick hook at a time. A request for a later time never moves an earlier
 * event; a request for an earlier time replaces a later event. Whether cron runs by itself is reported (DISABLE_WP_CRON), so a
 * screen can say so instead of leaving a job to wait in silence.
 *
 * Without a frame (the default, and what every caller that does not hand one in keeps) it asks the ambient WordPress cron exactly as before and never checks which site that is. A composition that has
 * already captured its site hands the scheduler its frame as the second constructor argument: the scheduler keeps its own copy of it (a pinned one stays bound to that site, a closed one answers as in any
 * other frame, forever, an unbound one binds by its own first use), reads no environment when it is made and never shares the instance with the caller or with a clone of the scheduler. A framed scheduler
 * asks the frame to enter before it does anything outside and checks that the frame still holds after each outside call (the clock, the question for an event, the removal of an event, the request of an
 * event) and before the next one; in any other frame it asks the cron nothing and answers "cannot say": schedule() and once() false, next() null, clear() does nothing and is_automatic() false. That is a
 * check before and after each call, not a rollback: an event that was requested or removed while the frame moved is not undone, and the answer of that call is then false or null whatever the cron has done. The
 * frame changes no hook, argument, time or earlier-event rule, never switches a site and never cleans up another site. Exceptions of WordPress itself still propagate as without a frame.
 */
final class CronScheduler implements Scheduler {

	/**
	 * The site frame of this instance: its own helper, never shared with the caller that handed one in or with a clone of this scheduler; null when the scheduler is not framed. Assigned only when the scheduler
	 * is made and when it is cloned (see __clone()), so it is not readonly.
	 *
	 * @var OptionRowFrame|null
	 */
	private ?OptionRowFrame $frame;

	/**
	 * Creates the scheduler.
	 *
	 * @param string              $hook  Cron hook of the tick (from StorageNames).
	 * @param OptionRowFrame|null $frame The frame of a composition that has already captured its site (pinned or closed): the scheduler works on its own copy of it, never on the instance itself, and reads no
	 *                                   environment. None keeps the unframed behaviour of the ambient WordPress cron.
	 */
	public function __construct( private readonly string $hook, ?OptionRowFrame $frame = null ) {
		$this->frame = null === $frame ? null : clone $frame;
	}

	/**
	 * A clone of a framed scheduler gets its own helper, which keeps the frame of the original as it is now (a bound copy stays bound to the same site, a closed copy stays closed, an unbound copy binds by its own first use); it
	 * reads no environment, asks no cron and never shares the helper with the original. An unframed scheduler has nothing to copy.
	 */
	public function __clone(): void {
		if ( null !== $this->frame ) {
			$this->frame = clone $this->frame;
		}
	}

	/**
	 * Asks for a tick in about $delay seconds, unless one is already due sooner.
	 *
	 * With a frame, false also when the frame is not the one of the scheduler or moved between two calls (the answer of a call that moved is false even when the event was requested meanwhile).
	 *
	 * @param int $delay Seconds from now.
	 */
	public function schedule( int $delay ): bool {
		if ( null !== $this->frame ) {
			return $this->schedule_in_frame( $this->frame, $delay );
		}

		$when = time() + max( 1, $delay );
		$next = wp_next_scheduled( $this->hook );

		if ( false !== $next && $next <= $when ) {
			return true;
		}

		if ( false !== $next ) {
			wp_unschedule_event( $next, $this->hook );
		}

		return false !== wp_schedule_single_event( $when, $this->hook );
	}

	/**
	 * Asks for one event of another hook with arguments, unless the same event is already waiting (WordPress keeps one event per hook
	 * and arguments). Used for work on one object, for example the analysis of a post after it was saved.
	 *
	 * With a frame, false also when the frame is not the one of the scheduler or moved between two calls (see schedule()).
	 *
	 * @param string            $hook  Cron hook.
	 * @param array<int, mixed> $args  Arguments of the event.
	 * @param int               $delay Seconds from now.
	 */
	public function once( string $hook, array $args, int $delay ): bool {
		if ( null !== $this->frame ) {
			return $this->once_in_frame( $this->frame, $hook, $args, $delay );
		}

		if ( false !== wp_next_scheduled( $hook, $args ) ) {
			return true;
		}

		return false !== wp_schedule_single_event( time() + max( 1, $delay ), $hook, $args );
	}

	/**
	 * Unix time of the next requested tick, null when none is pending (with a frame also null when the frame is not the one of the scheduler or moved while the question was asked: then nothing can be said).
	 */
	public function next(): ?int {
		if ( null !== $this->frame ) {
			if ( null === $this->frame->enter() ) {
				return null;
			}

			$next = wp_next_scheduled( $this->hook );

			return $this->frame->holds() && false !== $next ? $next : null;
		}

		$next = wp_next_scheduled( $this->hook );

		return false === $next ? null : $next;
	}

	/**
	 * Cancels every requested tick.
	 *
	 * With a frame it does nothing when the frame is not the one of the scheduler, and checks the frame once more after the removal; the void answer cannot say that it refused or that the frame moved meanwhile, and
	 * it is not a proof that the ticks are gone or that nothing was removed in another site.
	 */
	public function clear(): void {
		if ( null !== $this->frame ) {
			if ( null === $this->frame->enter() ) {
				return;
			}

			wp_unschedule_hook( $this->hook );
			$this->frame->holds();

			return;
		}

		wp_unschedule_hook( $this->hook );
	}

	/**
	 * Whether WP-Cron runs by itself (with a frame also false when the frame is not the one of the scheduler or moved while the constant was read: a status that cannot be proven is not reported as running).
	 */
	public function is_automatic(): bool {
		if ( null !== $this->frame ) {
			if ( null === $this->frame->enter() ) {
				return false;
			}

			$automatic = ! ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON );

			return $this->frame->holds() && $automatic;
		}

		return ! ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON );
	}

	/**
	 * schedule() under a frame: enter first, then the clock, the question for the waiting event, the removal of a later event and the request, each one only while the frame still holds. A frame that moved after an outside
	 * call ends the operation with false at once; what that call has already done to the cron is not undone.
	 *
	 * @param OptionRowFrame $frame The frame of this scheduler.
	 * @param int            $delay Seconds from now.
	 */
	private function schedule_in_frame( OptionRowFrame $frame, int $delay ): bool {
		if ( null === $frame->enter() ) {
			return false;
		}

		$now = time();

		if ( ! $frame->holds() ) {
			return false;
		}

		$when = $now + max( 1, $delay );
		$next = wp_next_scheduled( $this->hook );

		if ( ! $frame->holds() ) {
			return false;
		}

		if ( false !== $next && $next <= $when ) {
			return true;
		}

		if ( false !== $next ) {
			wp_unschedule_event( $next, $this->hook );

			if ( ! $frame->holds() ) {
				return false;
			}
		}

		$scheduled = wp_schedule_single_event( $when, $this->hook );

		return $frame->holds() && false !== $scheduled;
	}

	/**
	 * once() under a frame: enter first, then the question for the waiting event, the clock and the request, each one only while the frame still holds (see schedule_in_frame()).
	 *
	 * @param OptionRowFrame    $frame The frame of this scheduler.
	 * @param string            $hook  Cron hook.
	 * @param array<int, mixed> $args  Arguments of the event.
	 * @param int               $delay Seconds from now.
	 */
	private function once_in_frame( OptionRowFrame $frame, string $hook, array $args, int $delay ): bool {
		if ( null === $frame->enter() ) {
			return false;
		}

		$waiting = wp_next_scheduled( $hook, $args );

		if ( ! $frame->holds() ) {
			return false;
		}

		if ( false !== $waiting ) {
			return true;
		}

		$now = time();

		if ( ! $frame->holds() ) {
			return false;
		}

		$scheduled = wp_schedule_single_event( $now + max( 1, $delay ), $hook, $args );

		return $frame->holds() && false !== $scheduled;
	}
}
