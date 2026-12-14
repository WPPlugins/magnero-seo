<?php
/**
 * The ledger of the token budget.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AI;

/**
 * The versioned document that keeps the account of the tokens, in tokens (the hard bound of the family; money is only ever an estimate made from typed prices). Time is UTC: a day is "YYYYMMDD" and a month "YYYYMM".
 *
 * Each window (a day, a month) holds three numbers: reserved (tokens held for a call that has not ended), spent (tokens a finished call reported) and unknown (tokens held for a call that was sent and whose usage is not
 * known). The room of a window is its cap minus the three. A call goes through states: RESERVED (the tokens are held BEFORE the request is sent), then SETTLED (the answer reported its usage: the held tokens are replaced by
 * what was used, which may be more than was held and is then recorded as an overrun), UNKNOWN (the request may have been sent and its usage is not known: the held tokens STAY counted, as unknown for the window, and are
 * never given back and never treated as zero) or RELEASED (the request was certainly not sent: the held tokens are given back). A reservation that nobody ended within Limits::LEASE seconds becomes UNKNOWN by itself
 * (a request that died with its process may have been sent), so a crash costs the reservation, never the budget's honesty.
 *
 * Every step is a pure function that returns the next ledger (or a fixed word that refuses it), written by the store by compare-and-swap, so two requests that reserve at the same time cannot both take the last room: the
 * one that loses starts again from a fresh read. The ledger knows nothing of a person, a post or a prompt: a call holds a word for its kind, the times, the tokens and the two window keys, nothing else. The list of calls
 * is only the history that is shown (the oldest finished one is dropped when it is full); what is counted is in the windows, which outlive it.
 *
 * Stored form, in this order: version, revision, next_id, days (a list of at most Limits::DAYS_KEPT windows, oldest first), months (at most Limits::MONTHS_KEPT), calls (at most Limits::CALLS_MAX, oldest first).
 *
 * @phpstan-type Window array{k: string, r: int, s: int, u: int}
 * @phpstan-type Call array{id: int, at: int, kind: string, state: string, reserve: int, input: int, output: int, dk: string, mk: string, over: bool}
 */
final class Ledger implements Document {

	/**
	 * The version of the document.
	 */
	public const VERSION = 1;

	/**
	 * The states of a call.
	 */
	public const RESERVED = 'reserved';
	public const SETTLED  = 'settled';
	public const UNKNOWN  = 'unknown';
	public const RELEASED = 'released';
	public const STATES   = array( self::RESERVED, self::SETTLED, self::UNKNOWN, self::RELEASED );

	/**
	 * The keys of a window and of a call, in the order they are stored.
	 */
	private const WINDOW = array( 'k', 'r', 's', 'u' );
	private const CALL   = array( 'id', 'at', 'kind', 'state', 'reserve', 'input', 'output', 'dk', 'mk', 'over' );

	/**
	 * Creates the value; defaults() and from_stored() are the way in.
	 *
	 * @param int   $revision The revision.
	 * @param int   $next_id  The identifier the next call gets.
	 * @param array $days     The windows of the days.
	 * @param array $months   The windows of the months.
	 * @param array $calls    The calls.
	 *
	 * @phpstan-param list<Window> $days
	 * @phpstan-param list<Window> $months
	 * @phpstan-param list<Call> $calls
	 */
	private function __construct(
		private readonly int $revision,
		private readonly int $next_id,
		private readonly array $days,
		private readonly array $months,
		private readonly array $calls,
	) {
	}

	/**
	 * The ledger of a site that never spent anything.
	 */
	public static function defaults(): self {
		return new self( 0, 1, array(), array(), array() );
	}

	/**
	 * Reads a stored document; null when it is not exactly what to_array() writes.
	 *
	 * @param array<array-key, mixed> $document The decoded document.
	 */
	public static function from_stored( array $document ): ?self {
		if ( ! Shape::exact( $document, array( 'version', 'revision', 'next_id', 'days', 'months', 'calls' ) ) || self::VERSION !== $document['version'] ) {
			return null;
		}

		if ( ! Shape::whole( $document['revision'], 0, 2147483647 ) || ! Shape::whole( $document['next_id'], 1, 2147483647 ) || ! Shape::list_of( $document['days'], Limits::DAYS_KEPT ) || ! Shape::list_of( $document['months'], Limits::MONTHS_KEPT ) || ! Shape::list_of( $document['calls'], Limits::CALLS_MAX ) ) {
			return null;
		}

		$days   = self::read_windows( $document['days'], 8 );
		$months = self::read_windows( $document['months'], 6 );
		$calls  = self::read_calls( $document['calls'], $document['next_id'] );

		return null === $days || null === $months || null === $calls ? null : new self( $document['revision'], $document['next_id'], $days, $months, $calls );
	}

	/**
	 * The document that is stored.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'version'  => self::VERSION,
			'revision' => $this->revision,
			'next_id'  => $this->next_id,
			'days'     => $this->days,
			'months'   => $this->months,
			'calls'    => $this->calls,
		);
	}

	/**
	 * The revision.
	 */
	public function revision(): int {
		return $this->revision;
	}

	/**
	 * The key of the day of a time (UTC).
	 *
	 * @param int $now The Unix time.
	 */
	public static function day_key( int $now ): string {
		return gmdate( 'Ymd', $now );
	}

	/**
	 * The key of the month of a time (UTC).
	 *
	 * @param int $now The Unix time.
	 */
	public static function month_key( int $now ): string {
		return gmdate( 'Ym', $now );
	}

	/**
	 * The three numbers of a window and what they add up to, zero for a window that is not kept.
	 *
	 * @param string $key The key of a day (8 digits) or of a month (6 digits).
	 * @return array{reserved: int, spent: int, unknown: int, used: int}
	 */
	public function window( string $key ): array {
		$rows = 8 === strlen( $key ) ? $this->days : $this->months;

		foreach ( $rows as $row ) {
			if ( $row['k'] === $key ) {
				return array(
					'reserved' => $row['r'],
					'spent'    => $row['s'],
					'unknown'  => $row['u'],
					'used'     => $row['r'] + $row['s'] + $row['u'],
				);
			}
		}

		return array(
			'reserved' => 0,
			'spent'    => 0,
			'unknown'  => 0,
			'used'     => 0,
		);
	}

	/**
	 * The calls, oldest first.
	 *
	 * @return list<Call>
	 */
	public function calls(): array {
		return $this->calls;
	}

	/**
	 * One call, null when it is not in the ledger (it is older than the ledger keeps, or never existed).
	 *
	 * @param int $id The identifier.
	 * @return Call|null
	 */
	public function call( int $id ): ?array {
		foreach ( $this->calls as $call ) {
			if ( $call['id'] === $id ) {
				return $call;
			}
		}

		return null;
	}

	/**
	 * How many calls are in each state.
	 *
	 * @return array<string, int>
	 */
	public function counts(): array {
		$counts = array_fill_keys( self::STATES, 0 );

		foreach ( $this->calls as $call ) {
			++$counts[ $call['state'] ];
		}

		return $counts;
	}

	/**
	 * The ledger after the reservations that nobody ended in time were made unknown. The same ledger when there is none.
	 *
	 * @param int $now The Unix time.
	 */
	public function expired( int $now ): self {
		$next = $this;

		foreach ( $this->calls as $call ) {
			if ( self::RESERVED === $call['state'] && $call['at'] + Limits::LEASE <= $now ) {
				$next = $next->unknown( $call['id'] ) ?? $next;
			}
		}

		return $next;
	}

	/**
	 * Holds tokens for a call that is about to be sent. The ledger first lets the reservations that nobody ended in time become unknown (so an abandoned one counts), then refuses with a fixed word when the caps leave no
	 * room: "no_budget" (a cap is 0: nothing may be spent), "day_cap" or "month_cap" (the window cannot take the tokens), "too_small" (fewer than one token), "full" (the ledger holds too many calls that are still held).
	 *
	 * @param int    $now       The Unix time.
	 * @param string $kind      A short fixed word for what the call is for (a Kind, "sample").
	 * @param int    $tokens    The tokens to hold, at least 1.
	 * @param int    $day_cap   The cap of the day, 0 for nothing.
	 * @param int    $month_cap The cap of the month, 0 for nothing.
	 * @return array{ledger: self, id: int}|string The next ledger and the identifier of the call, or the word of the refusal.
	 */
	public function reserve( int $now, string $kind, int $tokens, int $day_cap, int $month_cap ): array|string {
		if ( $tokens < 1 ) {
			return 'too_small';
		}

		if ( $day_cap < 1 || $month_cap < 1 ) {
			return 'no_budget';
		}

		$base = $this->expired( $now );
		$dk   = self::day_key( $now );
		$mk   = self::month_key( $now );

		if ( $base->window( $dk )['used'] + $tokens > $day_cap ) {
			return 'day_cap';
		}

		if ( $base->window( $mk )['used'] + $tokens > $month_cap ) {
			return 'month_cap';
		}

		$calls = $base->calls;

		if ( count( $calls ) >= Limits::CALLS_MAX ) {
			$calls = self::pruned( $calls );
		}

		if ( count( $calls ) >= Limits::CALLS_MAX ) {
			return 'full';
		}

		$id      = $base->next_id;
		$calls[] = array(
			'id'      => $id,
			'at'      => $now,
			'kind'    => $kind,
			'state'   => self::RESERVED,
			'reserve' => $tokens,
			'input'   => 0,
			'output'  => 0,
			'dk'      => $dk,
			'mk'      => $mk,
			'over'    => false,
		);

		return array(
			'ledger' => new self( $base->revision + 1, $id + 1, self::moved( $base->days, $dk, $tokens, 0, 0, Limits::DAYS_KEPT ), self::moved( $base->months, $mk, $tokens, 0, 0, Limits::MONTHS_KEPT ), $calls ),
			'id'     => $id,
		);
	}

	/**
	 * Lowers the tokens held for a call that is still held (the count of the provider can say that less is needed). Null when the call is not held or the number is not between 1 and what is held.
	 *
	 * @param int $id     The call.
	 * @param int $tokens The tokens to hold from now on.
	 */
	public function refined( int $id, int $tokens ): ?self {
		$call = $this->call( $id );

		if ( null === $call || self::RESERVED !== $call['state'] || $tokens < 1 || $tokens > $call['reserve'] ) {
			return null;
		}

		return $this->changed( $call, self::RESERVED, $tokens, 0, 0, false, -( $call['reserve'] - $tokens ), 0, 0 );
	}

	/**
	 * Ends a held call with the usage its answer reported: the held tokens are replaced by the tokens used (all input and output, whatever the kind of the token), which may be more than were held (an overrun that is
	 * recorded and counted). Null when the call is not held.
	 *
	 * @param int $id     The call.
	 * @param int $input  The input tokens the answer reported.
	 * @param int $output The output tokens the answer reported.
	 */
	public function settled( int $id, int $input, int $output ): ?self {
		$call = $this->call( $id );

		if ( null === $call || self::RESERVED !== $call['state'] || $input < 0 || $output < 0 ) {
			return null;
		}

		return $this->changed( $call, self::SETTLED, $call['reserve'], $input, $output, $input + $output > $call['reserve'], -$call['reserve'], $input + $output, 0 );
	}

	/**
	 * Ends a held call whose usage is not known: the held tokens stay counted (as unknown) and are never given back. Null when the call is not held.
	 *
	 * @param int $id The call.
	 */
	public function unknown( int $id ): ?self {
		$call = $this->call( $id );

		if ( null === $call || self::RESERVED !== $call['state'] ) {
			return null;
		}

		return $this->changed( $call, self::UNKNOWN, $call['reserve'], 0, 0, false, -$call['reserve'], 0, $call['reserve'] );
	}

	/**
	 * Ends a held call whose request was certainly not sent: the held tokens are given back. Null when the call is not held.
	 *
	 * @param int $id The call.
	 */
	public function released( int $id ): ?self {
		$call = $this->call( $id );

		if ( null === $call || self::RESERVED !== $call['state'] ) {
			return null;
		}

		return $this->changed( $call, self::RELEASED, 0, 0, 0, false, -$call['reserve'], 0, 0 );
	}

	/**
	 * The ledger with one call changed and the windows of that call moved by the given differences.
	 *
	 * @param array  $call    The call as it is.
	 * @param string $state   Its new state.
	 * @param int    $reserve Its tokens held from now on.
	 * @param int    $input   Its input tokens.
	 * @param int    $output  Its output tokens.
	 * @param bool   $over    Whether it used more than it held.
	 * @param int    $d_r     The change of the reserved tokens of its windows.
	 * @param int    $d_s     The change of the spent tokens of its windows.
	 * @param int    $d_u     The change of the unknown tokens of its windows.
	 *
	 * @phpstan-param Call $call
	 */
	private function changed( array $call, string $state, int $reserve, int $input, int $output, bool $over, int $d_r, int $d_s, int $d_u ): self {
		$calls = array();

		foreach ( $this->calls as $row ) {
			$calls[] = $row['id'] === $call['id']
				? array(
					'id'      => $row['id'],
					'at'      => $row['at'],
					'kind'    => $row['kind'],
					'state'   => $state,
					'reserve' => $reserve,
					'input'   => $input,
					'output'  => $output,
					'dk'      => $row['dk'],
					'mk'      => $row['mk'],
					'over'    => $over,
				)
				: $row;
		}

		return new self( $this->revision + 1, $this->next_id, self::moved( $this->days, $call['dk'], $d_r, $d_s, $d_u, Limits::DAYS_KEPT ), self::moved( $this->months, $call['mk'], $d_r, $d_s, $d_u, Limits::MONTHS_KEPT ), $calls );
	}

	/**
	 * The windows with one of them moved (it is added when it is new and the oldest are dropped past the number kept); a window that is older than the newest one kept is not added again (its tokens were aged out with it).
	 *
	 * @param array  $rows The windows, oldest first.
	 * @param string $key  The key of the window to move.
	 * @param int    $d_r  The change of the reserved tokens.
	 * @param int    $d_s  The change of the spent tokens.
	 * @param int    $d_u  The change of the unknown tokens.
	 * @param int    $kept The most windows kept.
	 * @return list<Window>
	 *
	 * @phpstan-param list<Window> $rows
	 */
	private static function moved( array $rows, string $key, int $d_r, int $d_s, int $d_u, int $kept ): array {
		$found = false;
		$out   = array();

		foreach ( $rows as $row ) {
			if ( $row['k'] === $key ) {
				$found = true;
				$row   = array(
					'k' => $key,
					'r' => max( 0, $row['r'] + $d_r ),
					's' => max( 0, $row['s'] + $d_s ),
					'u' => max( 0, $row['u'] + $d_u ),
				);
			}

			$out[] = $row;
		}

		if ( ! $found ) {
			$newest = array() === $out ? '' : $out[ count( $out ) - 1 ]['k'];

			if ( '' === $newest || $key > $newest ) {
				$out[] = array(
					'k' => $key,
					'r' => max( 0, $d_r ),
					's' => max( 0, $d_s ),
					'u' => max( 0, $d_u ),
				);
			}
		}

		return array_values( array_slice( $out, -max( 1, $kept ) ) );
	}

	/**
	 * The calls without the oldest one that is not held; the same calls when every one is held.
	 *
	 * @param array $calls The calls, oldest first.
	 * @return list<Call>
	 *
	 * @phpstan-param list<Call> $calls
	 */
	private static function pruned( array $calls ): array {
		foreach ( $calls as $at => $call ) {
			if ( self::RESERVED !== $call['state'] ) {
				unset( $calls[ $at ] );

				return array_values( $calls );
			}
		}

		return $calls;
	}

	/**
	 * Reads the windows of a stored list strictly.
	 *
	 * @param array $rows The stored windows.
	 * @param int   $size The length of a key.
	 * @return list<Window>|null
	 *
	 * @phpstan-param list<mixed> $rows
	 */
	private static function read_windows( array $rows, int $size ): ?array {
		$out  = array();
		$last = '';

		foreach ( $rows as $row ) {
			if ( ! Shape::exact( $row, self::WINDOW ) || ! is_string( $row['k'] ) || 1 !== preg_match( '/^[0-9]{' . $size . '}$/D', $row['k'] ) || $row['k'] <= $last ) {
				return null;
			}

			if ( ! Shape::whole( $row['r'], 0, PHP_INT_MAX ) || ! Shape::whole( $row['s'], 0, PHP_INT_MAX ) || ! Shape::whole( $row['u'], 0, PHP_INT_MAX ) ) {
				return null;
			}

			$last  = $row['k'];
			$out[] = array(
				'k' => $row['k'],
				'r' => $row['r'],
				's' => $row['s'],
				'u' => $row['u'],
			);
		}

		return $out;
	}

	/**
	 * Reads the calls of a stored list strictly.
	 *
	 * @param array $rows    The stored calls.
	 * @param int   $next_id The identifier the next call gets: every call is older.
	 * @return list<Call>|null
	 *
	 * @phpstan-param list<mixed> $rows
	 */
	private static function read_calls( array $rows, int $next_id ): ?array {
		$out  = array();
		$last = 0;

		foreach ( $rows as $row ) {
			if ( ! Shape::exact( $row, self::CALL ) || ! Shape::whole( $row['id'], $last + 1, $next_id - 1 ) || ! Shape::whole( $row['at'], 0, 4102444800 ) || ! Shape::token( $row['kind'], 20 ) || ! Shape::word( $row['state'], self::STATES ) ) {
				return null;
			}

			if ( ! Shape::whole( $row['reserve'], 0, PHP_INT_MAX ) || ! Shape::whole( $row['input'], 0, PHP_INT_MAX ) || ! Shape::whole( $row['output'], 0, PHP_INT_MAX ) || ! Shape::hex( $row['dk'], 8 ) || ! Shape::hex( $row['mk'], 6 ) || ! is_bool( $row['over'] ) ) {
				return null;
			}

			$last  = $row['id'];
			$out[] = array(
				'id'      => $row['id'],
				'at'      => $row['at'],
				'kind'    => $row['kind'],
				'state'   => $row['state'],
				'reserve' => $row['reserve'],
				'input'   => $row['input'],
				'output'  => $row['output'],
				'dk'      => $row['dk'],
				'mk'      => $row['mk'],
				'over'    => $row['over'],
			);
		}

		return $out;
	}
}
