<?php
/**
 * The wake of the network provisioning queue, asked only while its work is still wanted.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Multisite\Provisioning;

use Closure;
use MagneroSEO\Infrastructure\Queue\CronScheduler;
use MagneroSEO\Infrastructure\Queue\Scheduler as QueueScheduler;
use Throwable;

/**
 * The scheduler the provisioning queue is composed with: the framed CronScheduler of the main site, behind a question that is asked again every time. A wake is requested only while the
 * question says yes, and it is asked before the request and once more after it: when the answer changed meanwhile (the work was cancelled, the plugin was deactivated for the network, the frame
 * moved, the stored queue turned out unreadable) the wake that was just requested is cleared again and the answer of the call is false. That closes the common races of a cancel or a deactivation
 * with a request for a wake; it is two reads around one outside call and not an atomic guarantee: a wake can still be requested a moment before a cancel lands, and then the tick finds nothing to
 * run (see Services::tick()).
 *
 * The question is a Closure that answers true only when the main-site frame still holds, the exact plugin is network-active and the stored queue is readable, compatible and has an active job that
 * nobody asked to cancel. It is never cached here. A question that throws is a no. It implements exactly the four methods of the queue's Scheduler interface and schedules only the one hook of the
 * wrapped CronScheduler (OwnedData::CRON_NETWORK_PROVISION_TICK): there is no way to ask it for another hook or for arguments.
 *
 * next() and is_automatic() are the framed primitives as they are; clear() does not ask the question (a cancel needs it to remove the wake of a job that is no longer wanted).
 */
final class Scheduler implements QueueScheduler {

	/**
	 * Creates the scheduler.
	 *
	 * @param CronScheduler $cron    The framed scheduler of the tick hook of the provisioning (built inside the main-site scope).
	 * @param Closure       $allowed Asked before and after each request for a wake; returns bool and has no effect of its own.
	 *
	 * @phpstan-param Closure(): bool $allowed
	 */
	public function __construct( private readonly CronScheduler $cron, private readonly Closure $allowed ) {
	}

	/**
	 * Asks for a tick in about $delay seconds, while the question says yes before and after the request.
	 *
	 * @param int $delay Seconds from now.
	 */
	public function schedule( int $delay ): bool {
		if ( ! $this->permitted() ) {
			return false;
		}

		$scheduled = $this->cron->schedule( $delay );

		if ( ! $this->permitted() ) {
			// What was requested is taken back: the work is no longer wanted. The answer is false whatever the cron did.
			$this->cron->clear();

			return false;
		}

		return $scheduled;
	}

	/**
	 * Unix time of the next requested tick, null when none is pending or the frame cannot say. It reads the live cron event each time, and schedule() and clear() change it, so it is impure: an answer
	 * before a request says nothing of the answer after it.
	 *
	 * @phpstan-impure
	 */
	public function next(): ?int {
		return $this->cron->next();
	}

	/**
	 * Cancels the requested tick of the provisioning (the framed primitive; no question is asked).
	 */
	public function clear(): void {
		$this->cron->clear();
	}

	/**
	 * Whether WP-Cron runs by itself (false when the frame cannot say).
	 */
	public function is_automatic(): bool {
		return $this->cron->is_automatic();
	}

	/**
	 * The question, asked fresh: only a true answer is a yes, and a question that throws is a no. The closure reads live state (the person, the site, the network), and the request for the wake runs between
	 * two asks, so each ask is a new question: this is impure and the check after the request is a real one.
	 *
	 * @phpstan-impure
	 */
	private function permitted(): bool {
		try {
			return true === ( $this->allowed )();
		} catch ( Throwable ) {
			return false;
		}
	}
}
