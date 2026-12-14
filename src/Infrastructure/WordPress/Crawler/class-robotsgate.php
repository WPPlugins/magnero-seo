<?php
/**
 * The robots gate of the link checker: what the robots file of an origin says about an address, and how the file is fetched and kept.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Crawler;

use MagneroSEO\Domain\Crawler\Limits;
use MagneroSEO\Domain\Crawler\Reason;
use MagneroSEO\Domain\Crawler\RobotsLibrary;
use MagneroSEO\Domain\Crawler\RobotsRules;
use MagneroSEO\Domain\Crawler\StatusJudge;
use MagneroSEO\Domain\Crawler\Target;
use MagneroSEO\Infrastructure\Http\Crawler\FetchResponse;

/**
 * The two halves of robots handling (CRL-02), both over the bounded library of answers (RobotsLibrary):
 *
 *  - check(): before an address is asked about, what the library says for its origin: ALLOW (with the crawl delay of the rules, a product extension), BLOCK
 *    (the rules disallow it: the result is "not checked: robots_disallowed", never "broken"), STOP (the file could not be used: denied, throttled,
 *    unreachable, too large, incomplete, an unsafe or too long redirect: "not checked" with its own word, and some are tried again later), FETCH (there is
 *    no fresh answer or a fetch is in progress: the next request is for the file, at the address it names) or BLOCKED (the stored library is newer or
 *    damaged and is never replaced: nothing is checked).
 *  - absorb(): what a request for the file answered, turned into the library entry (RFC 9309, with the product's choices named below), or into one more
 *    redirect hop to ask about next (at most Limits::ROBOTS_REDIRECTS, each judged like any address: never a private one, never a loop; the rules apply to
 *    the origin that was asked, as the standard says, not to the origin the file came from).
 *
 * Status handling: 2xx is read (a body over Limits::ROBOTS_BYTES or rules the parser cannot keep completely are not allow-all: robots_too_large,
 * robots_incomplete); 404, 410 and other 4xx that mean "no file" are "unavailable" (everything may be checked, RFC 9309); 401 and 403 are NOT treated like
 * that: the product is more careful and does not check the address (robots_denied), a choice that differs from the standard and is shown as such; 429 is
 * throttled (tried again after the wait the server asked for, bounded); 408, 5xx and every network, name, certificate or timeout problem are unreachable
 * (RFC 9309: assume disallowed; tried again later with the backoff, never allowed). A file that is unreachable for more than 30 days is NOT then treated as
 * unavailable (the standard allows it; this build does not implement it). A robots permission is never confused with a caller permission: this class knows
 * nothing about people.
 */
final class RobotsGate {

	public const ALLOW   = 'allow';
	public const BLOCK   = 'block';
	public const STOP    = 'stop';
	public const FETCH   = 'fetch';
	public const BLOCKED = 'blocked';

	/**
	 * Creates the gate.
	 *
	 * @param Store $library The stored library.
	 *
	 * @phpstan-param Store<RobotsLibrary> $library
	 */
	public function __construct( private readonly Store $library ) {
	}

	/**
	 * What the library says about an address.
	 *
	 * @param Target $target The address that is about to be asked about.
	 * @param int    $now    The Unix time.
	 * @return array{status: string, word: string, delay: int, until: int, url: string, hops: list<array{0: int, 1: string, 2: string}>} The status (ALLOW, BLOCK, STOP, FETCH, BLOCKED), the fixed word of Reason for BLOCK and STOP, the crawl delay in seconds for ALLOW, when a STOP stops holding, and the address and the requests so far for FETCH.
	 */
	public function check( Target $target, int $now ): array {
		$read = $this->library->read();

		if ( ! $read['document'] instanceof RobotsLibrary ) {
			return self::answer( self::BLOCKED );
		}

		$origin = $target->origin();
		$found  = $read['document']->lookup( $origin, $now );

		switch ( $found['state'] ) {
			case RobotsLibrary::MISSING:
				return self::answer( self::FETCH, '', 0, 0, $origin . '/robots.txt' );

			case RobotsLibrary::FETCHING:
				$progress = $found['progress'];

				return null === $progress ? self::answer( self::FETCH, '', 0, 0, $origin . '/robots.txt' ) : self::answer( self::FETCH, '', 0, 0, $progress['u'], $progress['h'] );

			case RobotsLibrary::OK:
				$rules = $found['rules'];
				$allow = null === $rules ? null : $rules->allows( $target->request_target() );

				if ( null === $allow ) {
					return self::answer( self::STOP, Reason::REASON_ROBOTS_INCOMPLETE, 0, $found['expires'] );
				}

				return $allow ? self::answer( self::ALLOW, '', null === $rules ? 0 : $rules->crawl_delay ) : self::answer( self::BLOCK, Reason::REASON_ROBOTS_DISALLOWED );

			case RobotsLibrary::UNAVAILABLE:
				return self::answer( self::ALLOW );
		}

		return self::answer(
			self::STOP,
			match ( $found['state'] ) {
				RobotsLibrary::DENIED => Reason::REASON_ROBOTS_DENIED,
				RobotsLibrary::THROTTLED => Reason::REASON_ROBOTS_THROTTLED,
				RobotsLibrary::UNREACHABLE => Reason::REASON_ROBOTS_UNREACHABLE,
				RobotsLibrary::TOO_LARGE => Reason::REASON_ROBOTS_TOO_LARGE,
				RobotsLibrary::REDIRECT => Reason::REASON_ROBOTS_REDIRECT,
				default => Reason::REASON_ROBOTS_INCOMPLETE,
			},
			0,
			$found['expires']
		);
	}

	/**
	 * Takes the answer of one request for the robots file.
	 *
	 * @param string                                    $origin    The origin the rules are for: the origin of the address that is waiting for them.
	 * @param Target                                    $requested The address of the file that was asked for (the file of the origin, or a redirect hop).
	 * @param list<array{0: int, 1: string, 2: string}> $hops      The requests of the fetch before this one.
	 * @param FetchResponse                             $response  The answer.
	 * @param int                                       $now       The Unix time the answer was received.
	 * @return array{outcome: string, word: string} "stored" (the library has the answer), "progress" (the library has the next hop to ask), "abort" (nothing is stored: the word says why the address cannot be checked), or "blocked" (the stored library cannot be changed).
	 */
	public function absorb( string $origin, Target $requested, array $hops, FetchResponse $response, int $now ): array {
		if ( '' !== $response->error ) {
			if ( in_array( $response->error, array( Reason::REASON_UNSAFE_ADDRESS, Reason::REASON_UNSUPPORTED_TRANSPORT, Reason::REASON_UNSUPPORTED_PROXY, Reason::REASON_PIN_FAILED, Reason::REASON_EXTERNAL_BLOCKED ), true ) ) {
				return array(
					'outcome' => 'abort',
					'word'    => $response->error,
				);
			}

			return $this->keep( $origin, RobotsLibrary::UNREACHABLE, null, $now, null );
		}

		$status = $response->status;

		if ( $status >= 200 && $status < 300 ) {
			return $this->keep_file( $origin, $response, $now );
		}

		if ( StatusJudge::is_redirect( $status ) ) {
			$hops[] = array( $status, $requested->redacted(), $requested->key() );
			$next   = StatusJudge::next_hop( (string) $response->location, $requested, $hops, Limits::ROBOTS_REDIRECTS );

			if ( is_string( $next ) ) {
				return $this->keep( $origin, RobotsLibrary::REDIRECT, null, $now, null );
			}

			return $this->progress( $origin, $next->url(), $hops, $now );
		}

		return match ( true ) {
			401 === $status || 403 === $status => $this->keep( $origin, RobotsLibrary::DENIED, null, $now, null ),
			429 === $status => $this->keep( $origin, RobotsLibrary::THROTTLED, null, $now, $response->retry_after ),
			408 === $status || ( $status >= 500 && $status < 600 ) => $this->keep( $origin, RobotsLibrary::UNREACHABLE, null, $now, $response->retry_after ),
			$status >= 400 && $status < 500 => $this->keep( $origin, RobotsLibrary::UNAVAILABLE, null, $now, null ),
			default => $this->keep( $origin, RobotsLibrary::INCOMPLETE, null, $now, null ),
		};
	}

	/**
	 * Parses a robots file that was answered with a 2xx and keeps the outcome.
	 *
	 * @param string        $origin   The origin the rules are for.
	 * @param FetchResponse $response The answer.
	 * @param int           $now      The Unix time.
	 * @return array{outcome: string, word: string}
	 */
	private function keep_file( string $origin, FetchResponse $response, int $now ): array {
		if ( $response->truncated ) {
			return $this->keep( $origin, RobotsLibrary::TOO_LARGE, null, $now, null );
		}

		$rules = RobotsRules::parse( $response->body, Limits::PRODUCT_TOKEN );

		if ( is_string( $rules ) ) {
			return $this->keep( $origin, Reason::REASON_ROBOTS_TOO_LARGE === $rules ? RobotsLibrary::TOO_LARGE : RobotsLibrary::INCOMPLETE, null, $now, null );
		}

		return $this->keep( $origin, RobotsLibrary::OK, $rules, $now, null );
	}

	/**
	 * Stores an answer in the library. When the stored text would be too large for the library, the origin is kept as "incomplete" (small, no rules): the
	 * address is then not checked, never allowed.
	 *
	 * @param string           $origin The origin.
	 * @param string           $state  The state of the entry.
	 * @param RobotsRules|null $rules  The rules for "ok".
	 * @param int              $now    The Unix time.
	 * @param int|null         $wait   The seconds the server asked to wait.
	 * @return array{outcome: string, word: string}
	 */
	private function keep( string $origin, string $state, ?RobotsRules $rules, int $now, ?int $wait ): array {
		$done = $this->library->update(
			static fn ( RobotsLibrary $library ): RobotsLibrary => $library->with_entry( $origin, $state, $rules, $now, $wait )
		);

		if ( Store::TOO_LARGE === $done['status'] && RobotsLibrary::INCOMPLETE !== $state ) {
			return $this->keep( $origin, RobotsLibrary::INCOMPLETE, null, $now, null );
		}

		return Store::settled( $done['status'] ) ? $this->done( 'stored' ) : $this->done( 'blocked' );
	}

	/**
	 * Stores the next hop of a fetch in progress.
	 *
	 * @param string                                    $origin The origin.
	 * @param string                                    $url    The address to ask next.
	 * @param list<array{0: int, 1: string, 2: string}> $hops   The requests so far.
	 * @param int                                       $now    The Unix time.
	 * @return array{outcome: string, word: string}
	 */
	private function progress( string $origin, string $url, array $hops, int $now ): array {
		$done = $this->library->update(
			static fn ( RobotsLibrary $library ): RobotsLibrary => $library->with_progress( $origin, $url, $hops, $now )
		);

		return Store::settled( $done['status'] ) ? $this->done( 'progress' ) : $this->done( 'blocked' );
	}

	/**
	 * An answer of absorb().
	 *
	 * @param string $outcome The outcome.
	 * @return array{outcome: string, word: string}
	 */
	private function done( string $outcome ): array {
		return array(
			'outcome' => $outcome,
			'word'    => '',
		);
	}

	/**
	 * An answer of check().
	 *
	 * @param string                                    $status The status.
	 * @param string                                    $word   The fixed word.
	 * @param int                                       $delay  The crawl delay.
	 * @param int                                       $until  When a stop stops holding.
	 * @param string                                    $url    The address to fetch next.
	 * @param list<array{0: int, 1: string, 2: string}> $hops   The requests so far.
	 * @return array{status: string, word: string, delay: int, until: int, url: string, hops: list<array{0: int, 1: string, 2: string}>}
	 */
	private static function answer( string $status, string $word = '', int $delay = 0, int $until = 0, string $url = '', array $hops = array() ): array {
		return array(
			'status' => $status,
			'word'   => $word,
			'delay'  => $delay,
			'until'  => $until,
			'url'    => $url,
			'hops'   => $hops,
		);
	}
}
