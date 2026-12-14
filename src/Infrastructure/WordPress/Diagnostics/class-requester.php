<?php
/**
 * The only place of the diagnostics that sends a request: every gate first, then one request through the pinned fetcher.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Diagnostics;

use MagneroSEO\Domain\Crawler\Limits as CrawlerLimits;
use MagneroSEO\Domain\Crawler\RateState;
use MagneroSEO\Domain\Crawler\Target;
use MagneroSEO\Domain\Diagnostics\Config;
use MagneroSEO\Domain\Diagnostics\Limits;
use MagneroSEO\Domain\Diagnostics\LiveState;
use MagneroSEO\Infrastructure\WordPress\Connections\Context;
use MagneroSEO\Infrastructure\WordPress\Crawler\Store;

/**
 * One request, in this order, every time (an explicit check, a hop of a redirect, a retry, a request of a live run: no request of the diagnostics goes around it):
 *
 *  1. the module is on AND the explicit opt-in to requests is on (the stored configuration, read from the row itself), under the epoch the caller started in;
 *  2. the person the request is made for still has the right to work on the object (the caller's check, asked again for every request);
 *  3. the address is on the one origin the caller named (a hop of a redirect that left the site is never requested here);
 *  4. the budget of the tick still has room (every hop, retry and fallback spends one request of the five, and a request is not started with less than two seconds left);
 *  5. the worker holds the network lease (taken or renewed here by compare-and-swap; a holder that died leaves a lease that simply ends): one active network worker;
 *  6. this server can make a pinned, verified request at all (nothing is sent otherwise);
 *  7. the host rate of the link checker, shared by every kind of request (a robots file, a status check, a hop, a retry): the gap since the last request to the host has passed
 *     and nobody has one in flight to it. A closed host is never waited for with a sleep: the answer says how many seconds to wait and the caller ends its tick.
 *
 * Then ONE request goes out over the pinned fetcher, and the host is given back with the extra wait a server asked for (a Retry-After on a 429 or a 503, bounded). A request
 * that was in flight when a switch was turned off or a lease ended is not undone and its answer is not trusted by the caller (at-least-once, never exactly-once, and said so).
 * No request is ever made because a page was shown, a post was saved, the plugin was activated or the module was switched on.
 *
 * The answer is the array of PageFetcher plus "sent" (whether a request went out) and "wait" (the seconds until the host is ready, for a closed host). A request that was
 * stopped has ok = false and the fixed word of the gate in "error": not_enabled, not_permitted, origin_mismatch, budget, lease_lost, rate_wait, rate_unreadable, or a word of the
 * transport (unsupported_transport, unsupported_proxy, external_blocked).
 */
final class Requester {

	/**
	 * Creates the requester.
	 *
	 * @param Store       $config  The stored configuration.
	 * @param Store       $state   The stored live state, for the lease.
	 * @param Store       $rates   The stored host rates of the link checker.
	 * @param PageFetcher $fetcher The adapter of the pinned fetcher.
	 * @param Context     $context The time and the random source.
	 *
	 * @phpstan-param Store<Config>    $config
	 * @phpstan-param Store<LiveState> $state
	 * @phpstan-param Store<RateState> $rates
	 */
	public function __construct(
		private readonly Store $config,
		private readonly Store $state,
		private readonly Store $rates,
		private readonly PageFetcher $fetcher,
		private readonly Context $context,
	) {
	}

	/**
	 * Why this server cannot make a pinned request at all, an empty text when it can. Nothing is sent.
	 */
	public function unsupported(): string {
		return $this->fetcher->unsupported();
	}

	/**
	 * Takes the network lease for a worker, or renews it: false when another worker holds it or the state cannot be used.
	 *
	 * @param string $token The token of the worker.
	 */
	public function lease( string $token ): bool {
		$now  = $this->context->now();
		$read = $this->state->read()['document'];

		if ( ! $read instanceof LiveState ) {
			return false;
		}

		if ( $read->owns( $token, $now ) && null !== $read->lease && $read->lease['u'] - $now > CrawlerLimits::RENEW_MARGIN ) {
			return true;
		}

		$taken = false;
		$done  = $this->state->update(
			static function ( LiveState $state ) use ( $token, $now, &$taken ): ?LiveState {
				$next  = $state->lease_for( $token, $now );
				$taken = null !== $next;

				return $next;
			}
		);

		return $taken && Store::settled( $done['status'] );
	}

	/**
	 * Gives the network lease back; only the lease of this token is released.
	 *
	 * @param string $token The token of the worker.
	 */
	public function release_lease( string $token ): void {
		$this->state->update(
			static function ( LiveState $state ) use ( $token ): ?LiveState {
				$next = $state->released( $token );

				return $next === $state ? null : $next;
			}
		);
	}

	/**
	 * Sends one request, after every gate.
	 *
	 * @param Target      $target The address.
	 * @param string      $kind   PageFetcher::PAGE, DOCUMENT or ROBOTS.
	 * @param RequestGate $gate   What the caller binds to the request.
	 * @return array{sent: bool, wait: int, ok: bool, error: string, status: int, body: string, type: string, location: string|null, truncated: bool, retry_after: int|null, headers: array<string, string[]>|null, headers_note: string}
	 */
	public function get( Target $target, string $kind, RequestGate $gate ): array {
		$now    = $this->context->now();
		$config = $this->config->read()['document'];

		if ( ! $config instanceof Config || ! $config->enabled || ! $config->http || ( null !== $gate->epoch && $config->epoch !== $gate->epoch ) ) {
			return self::stopped( 'not_enabled' );
		}

		if ( $gate->user < 1 || ( null !== $gate->allowed && true !== ( $gate->allowed )() ) ) {
			return self::stopped( 'not_permitted' );
		}

		if ( null !== $gate->origin && $target->origin() !== $gate->origin ) {
			return self::stopped( 'origin_mismatch' );
		}

		if ( ! $gate->budget->can_start( $now ) ) {
			return self::stopped( 'budget' );
		}

		if ( $gate->leased && ! $this->lease( $gate->token ) ) {
			return self::stopped( 'lease_lost' );
		}

		$problem = $this->fetcher->unsupported();

		if ( '' !== $problem ) {
			return self::stopped( $problem );
		}

		$closed = $this->acquire( $target->host, $now, $config->gap, $gate->token );

		if ( null !== $closed ) {
			return self::stopped( 0 === $closed ? 'rate_unreadable' : 'rate_wait', $closed );
		}

		$gate->budget->spend();

		$raw = $this->fetcher->fetch( $target, $kind, $gate->budget->timeout( $now ) );
		$end = $this->context->now();

		$this->release( $target->host, $gate->token, $end, $config->gap, $this->extra( $raw ) );

		$sent = array(
			'sent' => true,
			'wait' => 0,
		);

		return $sent + $raw;
	}

	/**
	 * Takes the host of the shared rate state for one request.
	 *
	 * @param string $host  The host key.
	 * @param int    $now   Unix time.
	 * @param int    $gap   The gap between two request starts, in seconds.
	 * @param string $token The token of the worker.
	 * @return int|null Null when the host was taken; otherwise the seconds to wait, or 0 when the stored rate state cannot be used.
	 */
	private function acquire( string $host, int $now, int $gap, string $token ): ?int {
		$won  = false;
		$wait = 0;
		$done = $this->rates->update(
			static function ( RateState $rates ) use ( $host, $now, $gap, $token, &$won, &$wait ): ?RateState {
				$next = $rates->acquire( $host, $now, $gap, $token );
				$won  = null !== $next;
				$wait = $rates->wait( $host, $now );

				return $next;
			}
		);

		if ( Store::BLOCKED === $done['status'] ) {
			return 0;
		}

		if ( ! $won || ! Store::settled( $done['status'] ) ) {
			return max( 1, $wait, Limits::STEP_MIN_SECONDS );
		}

		return null;
	}

	/**
	 * Gives the host back after a request.
	 *
	 * @param string $host  The host key.
	 * @param string $token The token of the worker.
	 * @param int    $now   Unix time at the end of the request.
	 * @param int    $gap   The gap between two request starts, in seconds.
	 * @param int    $extra The extra seconds the host must rest.
	 */
	private function release( string $host, string $token, int $now, int $gap, int $extra ): void {
		$this->rates->update( static fn ( RateState $rates ): ?RateState => $rates->release( $host, $token, $now, $gap, $extra ) );
	}

	/**
	 * The extra seconds a host must rest after an answer: the Retry-After of a 429 or a 503, bounded.
	 *
	 * @param array<string, mixed> $raw The answer.
	 */
	private function extra( array $raw ): int {
		$status = (int) $raw['status'];
		$after  = $raw['retry_after'];

		return ( 429 === $status || 503 === $status ) && is_int( $after ) ? min( CrawlerLimits::RETRY_AFTER_CAP, max( 0, $after ) ) : 0;
	}

	/**
	 * The answer of a request that was not sent.
	 *
	 * @param string $word The fixed word of the gate.
	 * @param int    $wait Seconds until the host is ready, for a closed host.
	 * @return array{sent: bool, wait: int, ok: bool, error: string, status: int, body: string, type: string, location: string|null, truncated: bool, retry_after: int|null, headers: array<string, string[]>|null, headers_note: string}
	 */
	private static function stopped( string $word, int $wait = 0 ): array {
		return array(
			'sent'         => false,
			'wait'         => $wait,
			'ok'           => false,
			'error'        => $word,
			'status'       => 0,
			'body'         => '',
			'type'         => '',
			'location'     => null,
			'truncated'    => false,
			'retry_after'  => null,
			'headers'      => null,
			'headers_note' => 'unavailable',
		);
	}
}
