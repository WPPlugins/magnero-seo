<?php
/**
 * The bounded library of the robots answers the link checker has fetched.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Crawler;

/**
 * One immutable, versioned document of its own: for each origin (scheme and host) the last answer of its robots file, reduced to the rules of the product
 * token (RobotsRules), or the progress of a fetch that is not finished. An entry is one of:
 *
 *  - ok: the file was read completely; its rules apply.
 *  - unavailable: the server answered 404, 410 or another 4xx that says "there is no file" (RFC 9309: everything may be crawled).
 *  - denied: 401 or 403. RFC 9309 would treat these like "unavailable"; the product is more careful and does not check the address (robots_denied).
 *  - throttled: 429 (robots_throttled): tried again later.
 *  - unreachable: a 5xx, a 408, a network, name or certificate problem, a timeout (RFC 9309: assume everything is disallowed): robots_unreachable, tried
 *    again later.
 *  - too_large, incomplete, redirect: the file is larger than the parser reads, cannot be read completely, or a redirect of the file is not safe, is a loop or
 *    is longer than five hops: robots_too_large, robots_incomplete, robots_redirect. Never taken for "allowed".
 *  - fetching: the file is being fetched and a redirect was followed so far (one request per step, so a run never waits for a host): the address to ask
 *    next and the requests made (their status, address for display and key), at most Limits::ROBOTS_REDIRECTS redirects. It is fresh for a short time only;
 *    a later run that needs the file continues from it, and when it went stale the fetch starts again from the file of the origin.
 *
 * An answer is fresh for at most Limits::ROBOTS_TTL seconds (RFC 9309: 24 hours); the answers that say "try again later" are fresh for the shorter
 * Limits::ROBOTS_NEGATIVE_TTL, or for as long as the server asked with Retry-After (never more than Limits::RETRY_AFTER_CAP). At most Limits::ROBOTS_ORIGINS
 * origins are kept and the stored text stays under Limits::ROBOTS_DOC_BYTES: when a new entry does not fit, expired entries go first and then the oldest
 * ones, and every eviction is counted and shown (a cache that forgets is not a result that was lost, but it is never silent). Pure: no clock (the time is
 * an argument).
 */
final class RobotsLibrary implements Document {

	use Versioned;

	/**
	 * The version of the stored document that this build reads and writes.
	 */
	public const VERSION = 1;

	/**
	 * The states of an entry.
	 */
	public const OK          = 'ok';
	public const UNAVAILABLE = 'unavailable';
	public const DENIED      = 'denied';
	public const THROTTLED   = 'throttled';
	public const UNREACHABLE = 'unreachable';
	public const TOO_LARGE   = 'too_large';
	public const INCOMPLETE  = 'incomplete';
	public const REDIRECT    = 'redirect';
	public const FETCHING    = 'fetching';

	/**
	 * What lookup() says when there is no fresh entry.
	 */
	public const MISSING = 'missing';

	/**
	 * Every state an entry may have.
	 */
	public const STATES = array( self::OK, self::UNAVAILABLE, self::DENIED, self::THROTTLED, self::UNREACHABLE, self::TOO_LARGE, self::INCOMPLETE, self::REDIRECT, self::FETCHING );

	/**
	 * Seconds a fetch in progress stays fresh.
	 */
	public const PROGRESS_TTL = 300;

	/**
	 * The states whose answer is fresh for the short time only.
	 */
	private const SHORT = array( self::DENIED, self::THROTTLED, self::UNREACHABLE, self::TOO_LARGE, self::INCOMPLETE, self::REDIRECT );

	/**
	 * The largest counter value.
	 */
	private const MAX_COUNT = 2000000000;

	/**
	 * Bytes of a stored entry that are not its rules or its origin, counted for the bound of the stored text.
	 */
	private const ENTRY_OVERHEAD = 96;

	/**
	 * The keys of an entry, in their stored order.
	 */
	private const ENTRY_KEYS = array( 'at', 'ex', 'st', 'rl', 'pr' );

	/**
	 * Creates the library from checked values.
	 *
	 * @param int                                 $revision The revision, counting every change.
	 * @param array<string, array<string, mixed>> $origins  The entries by origin.
	 * @param int                                 $evicted  Entries that were dropped to make room, over the lifetime.
	 */
	private function __construct(
		public readonly int $revision,
		public readonly array $origins,
		public readonly int $evicted,
	) {
	}

	/**
	 * An empty library.
	 */
	public static function defaults(): self {
		return new self( 0, array(), 0 );
	}

	/**
	 * Reads a stored document of this version that is exactly the canonical one.
	 *
	 * @param mixed $stored The stored value, any type.
	 */
	public static function from_stored( mixed $stored ): ?self {
		if ( ! is_array( $stored ) || array( 'version', 'revision', 'origins', 'evicted' ) !== array_keys( $stored ) || self::VERSION !== $stored['version'] ) {
			return null;
		}

		if ( ! is_int( $stored['revision'] ) || $stored['revision'] < 0 || $stored['revision'] > self::MAX_COUNT || ! is_int( $stored['evicted'] ) || $stored['evicted'] < 0 || $stored['evicted'] > self::MAX_COUNT ) {
			return null;
		}

		if ( ! is_array( $stored['origins'] ) || count( $stored['origins'] ) > Limits::ROBOTS_ORIGINS ) {
			return null;
		}

		$origins = array();

		foreach ( $stored['origins'] as $origin => $entry ) {
			$checked = self::entry_of( (string) $origin, $entry );

			if ( null === $checked ) {
				return null;
			}

			$origins[ (string) $origin ] = $checked;
		}

		return new self( $stored['revision'], $origins, $stored['evicted'] );
	}

	/**
	 * The stored document.
	 *
	 * @return array{version: int, revision: int, origins: array<string, array<string, mixed>>, evicted: int}
	 */
	public function to_array(): array {
		return array(
			'version'  => self::VERSION,
			'revision' => $this->revision,
			'origins'  => $this->origins,
			'evicted'  => $this->evicted,
		);
	}

	/**
	 * Whether a text is an origin key: http or https, "://" and a host (an IPv6 address in brackets), nothing else.
	 *
	 * @param string $origin The text.
	 */
	public static function is_origin( string $origin ): bool {
		return 1 === preg_match( '#\Ahttps?://[a-z0-9.\-\[\]:]{1,260}\z#D', $origin );
	}

	/**
	 * How many origins are kept.
	 */
	public function count(): int {
		return count( $this->origins );
	}

	/**
	 * What the library knows about an origin at a time.
	 *
	 * @param string $origin The origin.
	 * @param int    $now    The Unix time.
	 * @return array{state: string, rules: RobotsRules|null, expires: int, progress: array{u: string, h: list<array{0: int, 1: string, 2: string}>}|null} The state of the fresh entry (MISSING when there is none or it is stale), its rules (for "ok" and "unavailable", the latter allowing everything), when it stops being fresh, and the progress of a fetch in progress.
	 */
	public function lookup( string $origin, int $now ): array {
		$entry = $this->origins[ $origin ] ?? null;

		if ( null === $entry || $entry['ex'] <= $now ) {
			return self::missing();
		}

		$rules = null;

		if ( self::OK === $entry['st'] ) {
			$rules = null === $entry['rl'] ? null : RobotsRules::from_stored( $entry['rl'] );

			// A stored "ok" whose rules cannot be read is not trusted: the entry counts as missing and the file is fetched again.
			if ( null === $rules ) {
				return self::missing();
			}
		} elseif ( self::UNAVAILABLE === $entry['st'] ) {
			$rules = RobotsRules::allow_all();
		}

		return array(
			'state'    => $entry['st'],
			'rules'    => $rules,
			'expires'  => $entry['ex'],
			'progress' => $entry['pr'],
		);
	}

	/**
	 * Stores the answer for an origin (replacing an older one, never a newer one) and makes room when needed.
	 *
	 * @param string           $origin The origin.
	 * @param string           $state  One of STATES except FETCHING.
	 * @param RobotsRules|null $rules  The rules, for "ok" only.
	 * @param int              $now    The Unix time the answer was received.
	 * @param int|null         $wait   Seconds the answer is fresh for when the server asked for a wait (a "try again later" answer only); null for the usual time.
	 */
	public function with_entry( string $origin, string $state, ?RobotsRules $rules, int $now, ?int $wait = null ): self {
		if ( ! self::is_origin( $origin ) || self::FETCHING === $state || ! in_array( $state, self::STATES, true ) || ( self::OK === $state && null === $rules ) ) {
			return $this;
		}

		$old = $this->origins[ $origin ] ?? null;

		// An answer that was received after this one wins: a late writer does not bring an old answer back.
		if ( null !== $old && $old['at'] > $now ) {
			return $this;
		}

		$ttl = Limits::ROBOTS_TTL;

		if ( in_array( $state, self::SHORT, true ) ) {
			$ttl = Limits::ROBOTS_NEGATIVE_TTL;

			if ( null !== $wait && $wait > 0 ) {
				$ttl = max( $ttl, min( Limits::RETRY_AFTER_CAP, $wait ) );
			}
		}

		return $this->stored(
			$origin,
			array(
				'at' => $now,
				'ex' => $now + $ttl,
				'st' => $state,
				'rl' => self::OK === $state && null !== $rules ? $rules->to_stored() : null,
				'pr' => null,
			),
			$now
		);
	}

	/**
	 * Stores the progress of a fetch: the address to ask next and the requests made so far. It does not replace a fresh answer that is not a progress.
	 *
	 * @param string                                    $origin The origin.
	 * @param string                                    $url    The address to ask next.
	 * @param list<array{0: int, 1: string, 2: string}> $hops   The requests made so far.
	 * @param int                                       $now    The Unix time.
	 */
	public function with_progress( string $origin, string $url, array $hops, int $now ): self {
		if ( ! self::is_origin( $origin ) || strlen( $url ) < 8 || strlen( $url ) > Limits::URL_BYTES || count( $hops ) > Limits::ROBOTS_REDIRECTS ) {
			return $this;
		}

		$old = $this->origins[ $origin ] ?? null;

		if ( null !== $old && ( $old['at'] > $now || ( self::FETCHING !== $old['st'] && $old['ex'] > $now ) ) ) {
			return $this;
		}

		$kept = array();

		foreach ( $hops as $hop ) {
			$kept[] = array( $hop[0], mb_substr( $hop[1], 0, Limits::HOP_URL_CHARS, 'UTF-8' ), $hop[2] );
		}

		return $this->stored(
			$origin,
			array(
				'at' => $now,
				'ex' => $now + self::PROGRESS_TTL,
				'st' => self::FETCHING,
				'rl' => null,
				'pr' => array(
					'u' => $url,
					'h' => $kept,
				),
			),
			$now
		);
	}

	/**
	 * Every entry removed (the counter of evictions stays).
	 */
	public function cleared(): self {
		return new self( min( self::MAX_COUNT, $this->revision + 1 ), array(), $this->evicted );
	}

	/**
	 * The lookup answer for no fresh entry.
	 *
	 * @return array{state: string, rules: null, expires: int, progress: null}
	 */
	private static function missing(): array {
		return array(
			'state'    => self::MISSING,
			'rules'    => null,
			'expires'  => 0,
			'progress' => null,
		);
	}

	/**
	 * Puts an entry in the table (as the newest) and makes the table fit.
	 *
	 * @param string               $origin The origin.
	 * @param array<string, mixed> $entry  The entry.
	 * @param int                  $now    The Unix time.
	 */
	private function stored( string $origin, array $entry, int $now ): self {
		$origins = $this->origins;

		unset( $origins[ $origin ] );

		$origins[ $origin ] = $entry;

		return $this->fitted( $origins, $now );
	}

	/**
	 * Makes the table fit: the entries that are no longer fresh go first, then the oldest, while there are more origins than the limit or the stored text
	 * would be larger than the limit. Every dropped entry is counted.
	 *
	 * @param array<string, array<string, mixed>> $origins The entries.
	 * @param int                                 $now     The Unix time.
	 */
	private function fitted( array $origins, int $now ): self {
		$evicted = $this->evicted;
		$newest  = array_key_last( $origins );
		$size    = count( $origins );

		while ( $size > Limits::ROBOTS_ORIGINS || self::weight( $origins ) > Limits::ROBOTS_DOC_BYTES - 8192 ) {
			$victim = null;
			$rank   = array( 2, 0 );

			// The victim is the entry that is no longer fresh and, among those, the oldest; when all are fresh, the oldest. The entry just stored is never it.
			foreach ( $origins as $name => $entry ) {
				if ( $name === $newest ) {
					continue;
				}

				$candidate = array( $entry['ex'] <= $now ? 0 : 1, $entry['at'] );

				if ( null === $victim || $candidate < $rank ) {
					$victim = $name;
					$rank   = $candidate;
				}
			}

			if ( null === $victim ) {
				break;
			}

			unset( $origins[ $victim ] );
			--$size;
			$evicted = min( self::MAX_COUNT, $evicted + 1 );
		}

		return new self( min( self::MAX_COUNT, $this->revision + 1 ), $origins, $evicted );
	}

	/**
	 * The approximate stored size of a table of entries, in bytes.
	 *
	 * @param array<string, array<string, mixed>> $origins The entries.
	 */
	private static function weight( array $origins ): int {
		$bytes = 0;

		foreach ( $origins as $origin => $entry ) {
			$bytes += self::ENTRY_OVERHEAD + strlen( (string) $origin );

			foreach ( $entry['rl']['r'] ?? array() as $rule ) {
				$bytes += strlen( $rule[1] ) + 12;
			}

			if ( null !== $entry['pr'] ) {
				$bytes += strlen( $entry['pr']['u'] ) + 80 * count( $entry['pr']['h'] );
			}
		}

		return $bytes;
	}

	/**
	 * Reads one stored entry strictly.
	 *
	 * @param string $origin The origin key.
	 * @param mixed  $entry  The stored value.
	 * @return array<string, mixed>|null
	 */
	private static function entry_of( string $origin, mixed $entry ): ?array {
		if ( ! self::is_origin( $origin ) || ! is_array( $entry ) || self::ENTRY_KEYS !== array_keys( $entry ) ) {
			return null;
		}

		if ( ! is_int( $entry['at'] ) || $entry['at'] < 0 || ! is_int( $entry['ex'] ) || $entry['ex'] < $entry['at'] || $entry['ex'] - $entry['at'] > Limits::ROBOTS_TTL || ! is_string( $entry['st'] ) || ! in_array( $entry['st'], self::STATES, true ) ) {
			return null;
		}

		if ( self::FETCHING === $entry['st'] ) {
			$progress = self::progress_of( $entry['pr'] );

			return null === $progress || null !== $entry['rl'] ? null : array(
				'at' => $entry['at'],
				'ex' => $entry['ex'],
				'st' => $entry['st'],
				'rl' => null,
				'pr' => $progress,
			);
		}

		if ( null !== $entry['pr'] ) {
			return null;
		}

		if ( self::OK === $entry['st'] ) {
			$rules = RobotsRules::from_stored( $entry['rl'] );

			return null === $rules ? null : array(
				'at' => $entry['at'],
				'ex' => $entry['ex'],
				'st' => $entry['st'],
				'rl' => $rules->to_stored(),
				'pr' => null,
			);
		}

		return null === $entry['rl'] ? array(
			'at' => $entry['at'],
			'ex' => $entry['ex'],
			'st' => $entry['st'],
			'rl' => null,
			'pr' => null,
		) : null;
	}

	/**
	 * Reads the stored progress of a fetch strictly.
	 *
	 * @param mixed $value The stored value.
	 * @return array{u: string, h: list<array{0: int, 1: string, 2: string}>}|null
	 */
	private static function progress_of( mixed $value ): ?array {
		if ( ! is_array( $value ) || array( 'u', 'h' ) !== array_keys( $value ) || ! is_string( $value['u'] ) || strlen( $value['u'] ) < 8 || strlen( $value['u'] ) > Limits::URL_BYTES || 1 !== preg_match( '#\Ahttps?://#', $value['u'] ) ) {
			return null;
		}

		if ( ! is_array( $value['h'] ) || ! array_is_list( $value['h'] ) || count( $value['h'] ) > Limits::ROBOTS_REDIRECTS ) {
			return null;
		}

		$hops = array();

		foreach ( $value['h'] as $hop ) {
			if ( ! is_array( $hop ) || 3 !== count( $hop ) || ! array_is_list( $hop ) || ! is_int( $hop[0] ) || $hop[0] < 0 || $hop[0] > 599 || ! is_string( $hop[1] ) || mb_strlen( $hop[1], 'UTF-8' ) > Limits::HOP_URL_CHARS || ! is_string( $hop[2] ) || 1 !== preg_match( '/\A[0-9a-f]{16}\z/', $hop[2] ) ) {
				return null;
			}

			$hops[] = array( $hop[0], $hop[1], $hop[2] );
		}

		return array(
			'u' => $value['u'],
			'h' => $hops,
		);
	}
}
