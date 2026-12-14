<?php
/**
 * The budget of one run of the link checker.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Crawler;

/**
 * What one run may still spend: at most Limits::TICK_REQUESTS requests and Limits::TICK_SECONDS seconds in all. A request is never started with less than
 * Limits::STEP_MIN_SECONDS left, and its own wait is cut to what is left (and to Limits::REQUEST_TIMEOUT), so a run cannot end later than its budget by
 * more than the one request in flight allows. Pure: the time is an argument.
 */
final class Budget {

	/**
	 * Requests not made yet.
	 *
	 * @var int
	 */
	private int $requests;

	/**
	 * Creates the budget.
	 *
	 * @param int $started  The Unix time the run started.
	 * @param int $seconds  The seconds the run may take.
	 * @param int $requests The requests the run may make.
	 */
	public function __construct( private readonly int $started, private readonly int $seconds = Limits::TICK_SECONDS, int $requests = Limits::TICK_REQUESTS ) {
		$this->requests = max( 0, $requests );
	}

	/**
	 * Seconds left of the run.
	 *
	 * @param int $now The Unix time.
	 */
	public function seconds_left( int $now ): int {
		return max( 0, $this->seconds - max( 0, $now - $this->started ) );
	}

	/**
	 * Whether another request may start now.
	 *
	 * @param int $now The Unix time.
	 */
	public function can_start( int $now ): bool {
		return $this->requests > 0 && $this->seconds_left( $now ) >= Limits::STEP_MIN_SECONDS;
	}

	/**
	 * The wait of the next request in seconds: the longest a request waits, cut to what is left of the run, at least one.
	 *
	 * @param int $now The Unix time.
	 */
	public function timeout( int $now ): int {
		return max( 1, min( Limits::REQUEST_TIMEOUT, $this->seconds_left( $now ) ) );
	}

	/**
	 * Takes one request out of the budget.
	 */
	public function spend(): void {
		$this->requests = max( 0, $this->requests - 1 );
	}

	/**
	 * Requests that may still be made.
	 */
	public function requests_left(): int {
		return $this->requests;
	}
}
