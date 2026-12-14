<?php
/**
 * The rate of every host the link checker talks to: when its next request may start and who has one in flight.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Crawler;

/**
 * One immutable, versioned document of its own, shared by every kind of request the checker makes: a robots file, a status check, a hop of a redirect, a
 * retry, "process now". The key is the normalised host (never the address, so every path of one host shares one rate; the scheme does not matter either).
 * A host has:
 *
 *  - n: the earliest Unix time its next request may START (the gap is counted from the end of the last request, plus any wait a robots file or a server
 *    asked for);
 *  - l: the request in flight, a token and the time that hold ends (Limits::CONCURRENCY is one: no second request to the host while one is in flight; a
 *    holder that died leaves a hold that simply ends).
 *
 * Waiting never sleeps: a caller that finds the host closed gets the seconds to wait and tries another candidate or the next run. At most Limits::RATE_HOSTS
 * hosts are tracked; a host that has been quiet for Limits::RATE_KEEP seconds is forgotten, and when the table is full of live hosts a new host is
 * refused (full), never swapped for a live one. Pure: no clock (the time is an argument), no random (the token is an argument).
 */
final class RateState implements Document {

	use Versioned;

	/**
	 * The version of the stored document that this build reads and writes.
	 */
	public const VERSION = 1;

	/**
	 * The largest counter value.
	 */
	private const MAX_COUNT = 2147483647;

	/**
	 * Creates the state from checked values.
	 *
	 * @param int                                                            $revision The revision, counting every change.
	 * @param array<string, array{n: int, l: array{t: string, u: int}|null}> $hosts    The hosts by name.
	 */
	private function __construct( public readonly int $revision, public readonly array $hosts ) {
	}

	/**
	 * An empty state.
	 */
	public static function defaults(): self {
		return new self( 0, array() );
	}

	/**
	 * Reads a stored document of this version that is exactly the canonical one.
	 *
	 * @param mixed $stored The stored value, any type.
	 */
	public static function from_stored( mixed $stored ): ?self {
		if ( ! is_array( $stored ) || array( 'version', 'revision', 'hosts' ) !== array_keys( $stored ) || self::VERSION !== $stored['version'] ) {
			return null;
		}

		if ( ! is_int( $stored['revision'] ) || $stored['revision'] < 0 || $stored['revision'] > self::MAX_COUNT || ! is_array( $stored['hosts'] ) || count( $stored['hosts'] ) > Limits::RATE_HOSTS ) {
			return null;
		}

		$hosts = array();

		foreach ( $stored['hosts'] as $name => $entry ) {
			if ( ! self::is_host( (string) $name ) || ! is_array( $entry ) || array( 'n', 'l' ) !== array_keys( $entry ) || ! is_int( $entry['n'] ) || $entry['n'] < 0 ) {
				return null;
			}

			$hold = $entry['l'];

			if ( null !== $hold && ( ! is_array( $hold ) || array( 't', 'u' ) !== array_keys( $hold ) || ! is_string( $hold['t'] ) || 1 !== preg_match( '/\A[0-9a-f]{32}\z/', $hold['t'] ) || ! is_int( $hold['u'] ) || $hold['u'] < 0 ) ) {
				return null;
			}

			$hosts[ (string) $name ] = array(
				'n' => $entry['n'],
				'l' => null === $hold ? null : array(
					't' => $hold['t'],
					'u' => $hold['u'],
				),
			);
		}

		return new self( $stored['revision'], $hosts );
	}

	/**
	 * The stored document.
	 *
	 * @return array{version: int, revision: int, hosts: array<string, array{n: int, l: array{t: string, u: int}|null}>}
	 */
	public function to_array(): array {
		return array(
			'version'  => self::VERSION,
			'revision' => $this->revision,
			'hosts'    => $this->hosts,
		);
	}

	/**
	 * Whether a text is a host key: lower-case letters, digits, dots, hyphens and colons (an IPv6 address), one to 253 characters.
	 *
	 * @param string $host The text.
	 */
	public static function is_host( string $host ): bool {
		return 1 === preg_match( '/\A[a-z0-9.:\-]{1,253}\z/D', $host );
	}

	/**
	 * Seconds until the host can take a request: 0 when it can take one now. A host that is not tracked can.
	 *
	 * @param string $host The host key.
	 * @param int    $now  The Unix time.
	 */
	public function wait( string $host, int $now ): int {
		$entry = $this->hosts[ $host ] ?? null;

		if ( null === $entry ) {
			return 0;
		}

		$until = $entry['n'];

		if ( null !== $entry['l'] && $entry['l']['u'] > $until ) {
			$until = $entry['l']['u'];
		}

		return max( 0, $until - $now );
	}

	/**
	 * Whether the host can take a request now.
	 *
	 * @param string $host The host key.
	 * @param int    $now  The Unix time.
	 */
	public function ready( string $host, int $now ): bool {
		return 0 === $this->wait( $host, $now );
	}

	/**
	 * Whether a host that is not tracked cannot be added because the table is full of live hosts.
	 *
	 * @param string $host The host key.
	 * @param int    $now  The Unix time.
	 */
	public function is_full_for( string $host, int $now ): bool {
		return ! isset( $this->hosts[ $host ] ) && count( $this->pruned( $now )->hosts ) >= Limits::RATE_HOSTS;
	}

	/**
	 * Takes the host for one request: its next start is pushed to the end of the gap and the hold on it is the token's. Null when the host is closed (see
	 * wait()) or when it is new and the table is full.
	 *
	 * @param string $host  The host key.
	 * @param int    $now   The Unix time.
	 * @param int    $gap   The gap between two requests, in seconds.
	 * @param string $token The 32 lower-case hexadecimal characters that name the run.
	 */
	public function acquire( string $host, int $now, int $gap, string $token ): ?self {
		if ( ! self::is_host( $host ) || 1 !== preg_match( '/\A[0-9a-f]{32}\z/', $token ) || ! $this->ready( $host, $now ) || $this->is_full_for( $host, $now ) ) {
			return null;
		}

		$hosts          = $this->pruned( $now )->hosts;
		$hosts[ $host ] = array(
			'n' => $now + max( Limits::GAP_MIN, $gap ),
			'l' => array(
				't' => $token,
				'u' => $now + Limits::REQUEST_LEASE,
			),
		);

		return $this->changed( $hosts );
	}

	/**
	 * Gives the host back after a request: the hold ends and the next start is the end of the request plus the gap, plus any extra wait (a crawl delay, a
	 * Retry-After). Null when the hold is not the token's any more (it ran out and another run has the host): nothing of that run is touched.
	 *
	 * @param string $host  The host key.
	 * @param string $token The token of the run.
	 * @param int    $now   The Unix time at the end of the request.
	 * @param int    $gap   The gap between two requests, in seconds.
	 * @param int    $extra The extra seconds to wait before the next request.
	 */
	public function release( string $host, string $token, int $now, int $gap, int $extra = 0 ): ?self {
		$entry = $this->hosts[ $host ] ?? null;

		if ( null === $entry || null === $entry['l'] || ! hash_equals( $entry['l']['t'], $token ) ) {
			return null;
		}

		$hosts          = $this->hosts;
		$hosts[ $host ] = array(
			'n' => max( $entry['n'], $now + max( Limits::GAP_MIN, $gap ), $now + max( 0, $extra ) ),
			'l' => null,
		);

		return $this->changed( $hosts );
	}

	/**
	 * The earliest Unix time a host can take a request, the given time when it can take one now.
	 *
	 * @param string $host The host key.
	 * @param int    $now  The Unix time.
	 */
	public function ready_at( string $host, int $now ): int {
		return $now + $this->wait( $host, $now );
	}

	/**
	 * Every host forgotten, every hold ended.
	 */
	public function cleared(): self {
		return $this->changed( array() );
	}

	/**
	 * The state without the hosts that have been quiet for Limits::RATE_KEEP seconds and hold nothing.
	 *
	 * @param int $now The Unix time.
	 */
	public function pruned( int $now ): self {
		$kept = array();

		foreach ( $this->hosts as $name => $entry ) {
			$held = null !== $entry['l'] && $entry['l']['u'] > $now;

			if ( $held || $entry['n'] > $now - Limits::RATE_KEEP ) {
				$kept[ $name ] = $entry;
			}
		}

		return count( $kept ) === count( $this->hosts ) ? $this : new self( $this->revision, $kept );
	}

	/**
	 * A copy with the hosts replaced and the revision raised.
	 *
	 * @param array<string, array{n: int, l: array{t: string, u: int}|null}> $hosts The hosts.
	 */
	private function changed( array $hosts ): self {
		return new self( min( self::MAX_COUNT, $this->revision + 1 ), $hosts );
	}
}
