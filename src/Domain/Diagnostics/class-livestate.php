<?php
/**
 * The working state of the live audit phase: the run in progress, the network lease, the last run and a short history, and the preview of a rules import.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Diagnostics;

use MagneroSEO\Domain\Crawler\Document;
use MagneroSEO\Domain\Crawler\Versioned;

/**
 * One immutable, versioned document of its own (derived, working data: nothing in it is authored), changed only by compare-and-swap on the exact stored bytes:
 *
 *  - run: the run in progress, keyed by the id of its job in the shared queue: the configuration epoch it started under, who started it, its stage (robots, sitemap, objects,
 *    scan or retries), its cursor (the last post ID handled in the objects stage), a sequence number, where it is in the sitemap, how many ticks in a row had to wait, its counts
 *    so far (LiveSummary) and the objects that wait for another attempt (post ID, attempts so far, earliest Unix time). The stored position is the truth: the checkpoint of the
 *    shared queue only mirrors it, so a batch that is replayed after a crash resumes from here and a merge that names another sequence number changes nothing, so no batch is
 *    counted twice.
 *  - lease: the one network worker (a token and the time it ends). A run takes it before any request and renews it while it works; a holder that died leaves a lease that
 *    simply ends. Nothing here sends: the lease is only the record of who may.
 *  - last: the last finished run, with its counts, the findings about the site as a whole, and its coverage (how many objects were planned, and how the sitemap scan ended).
 *  - history: at most Limits::HISTORY lines of earlier runs (when, objects, and the number of findings in attention, inconclusive and unavailable), oldest first.
 *  - preview: the preview of a rules import that waits for its apply (the digest, when, for whom, the text and where it came from), for Limits::PREVIEW_TTL seconds.
 *
 * Stored as exactly these keys in this order. A newer or unreadable value is never replaced. Pure and stateless: the clock and the tokens are arguments.
 */
final class LiveState implements Document {

	use Versioned;

	/**
	 * The version of the stored document that this build reads and writes.
	 */
	public const VERSION = 1;

	public const ROBOTS  = 'robots';
	public const SITEMAP = 'sitemap';
	public const SCAN    = 'scan';
	public const OBJECTS = 'objects';
	public const RETRIES = 'retries';

	/**
	 * The stages of a run: the robots.txt, the general sitemap index, the scan of its child files, the objects, and the objects that wait for another attempt.
	 */
	public const STAGES = array( self::ROBOTS, self::SITEMAP, self::SCAN, self::OBJECTS, self::RETRIES );

	/**
	 * The coverage words of the sitemap scan of a finished run.
	 */
	public const SITEMAP_STATES = array( 'complete', 'partial', 'failed', 'none' );

	private const MAX_COUNT = 2147483647;

	/**
	 * Creates the state from checked values.
	 *
	 * @param int                            $revision The revision, counting every change.
	 * @param array<string, mixed>|null      $run      The run in progress (see the class comment).
	 * @param array<string, mixed>|null      $lease    The network lease: t (token) and u (until).
	 * @param array<string, mixed>|null      $last     The last finished run.
	 * @param array<int, array<string, int>> $history  The earlier runs, oldest first.
	 * @param array<string, mixed>|null      $preview  The preview of a rules import.
	 */
	private function __construct(
		public readonly int $revision,
		public readonly ?array $run,
		public readonly ?array $lease,
		public readonly ?array $last,
		public readonly array $history,
		public readonly ?array $preview,
	) {
	}

	/**
	 * An empty state.
	 */
	public static function defaults(): self {
		return new self( 0, null, null, null, array(), null );
	}

	/**
	 * Reads a stored document of this version that is exactly the canonical one.
	 *
	 * @param mixed $stored The stored value, any type.
	 */
	public static function from_stored( mixed $stored ): ?self {
		if ( ! is_array( $stored ) || array( 'version', 'revision', 'run', 'lease', 'last', 'history', 'preview' ) !== array_keys( $stored ) || self::VERSION !== $stored['version'] || ! self::whole( $stored['revision'] ) ) {
			return null;
		}

		$run     = self::read_run( $stored['run'] );
		$lease   = self::read_lease( $stored['lease'] );
		$last    = self::read_last( $stored['last'] );
		$history = self::read_history( $stored['history'] );
		$preview = self::read_preview( $stored['preview'] );

		if ( false === $run || false === $lease || false === $last || null === $history || false === $preview ) {
			return null;
		}

		return new self( $stored['revision'], $run, $lease, $last, $history, $preview );
	}

	/**
	 * The stored document.
	 *
	 * @return array{version: int, revision: int, run: array<string, mixed>|null, lease: array<string, mixed>|null, last: array<string, mixed>|null, history: array<int, array<string, int>>, preview: array<string, mixed>|null}
	 */
	public function to_array(): array {
		return array(
			'version'  => self::VERSION,
			'revision' => $this->revision,
			'run'      => $this->run,
			'lease'    => $this->lease,
			'last'     => $this->last,
			'history'  => $this->history,
			'preview'  => $this->preview,
		);
	}

	/**
	 * The summary of the run in progress, an empty one when there is none.
	 */
	public function run_summary(): LiveSummary {
		return null === $this->run ? LiveSummary::blank() : ( LiveSummary::from_array( $this->run['summary'] ) ?? LiveSummary::blank() );
	}

	/**
	 * The summary of the last finished run, null when there is none.
	 */
	public function last_summary(): ?LiveSummary {
		return null === $this->last ? null : LiveSummary::from_array( $this->last['summary'] );
	}

	/**
	 * Whether the run of a job is the one in progress.
	 *
	 * @param string $id The job id.
	 */
	public function is_run( string $id ): bool {
		return null !== $this->run && $this->run['id'] === $id;
	}

	/**
	 * Whether the run of a job already finished (so a replay of its last batch must not start another run).
	 *
	 * @param string $id The job id.
	 */
	public function is_finished( string $id ): bool {
		return null !== $this->last && $this->last['id'] === $id;
	}

	/**
	 * With a new run started (a run in progress is dropped, its lease is kept: the lease belongs to a worker, not to a run).
	 *
	 * @param string $id    The job id: 16 lower-case hexadecimal characters.
	 * @param int    $epoch The configuration epoch the run starts under.
	 * @param int    $user  The user who started it.
	 * @param int    $now   Unix time.
	 */
	public function begin_run( string $id, int $epoch, int $user, int $now ): self {
		return $this->changed(
			array(
				'id'      => $id,
				'epoch'   => $epoch,
				'user'    => $user,
				'at'      => $now,
				'stage'   => self::ROBOTS,
				'cursor'  => 0,
				'seq'     => 0,
				'sm'      => array(
					'i' => 0,
					'n' => 0,
				),
				'waits'   => 0,
				'summary' => LiveSummary::blank()->to_array(),
				'retry'   => array(),
			),
			$this->lease,
			$this->last,
			$this->history,
			$this->preview
		);
	}

	/**
	 * With a batch applied to the run of a job: only while that run is the one in progress and its sequence number is the one the batch was based on. Anything else (another run,
	 * a replay) leaves the state as it is. The keys of $set are stage, cursor, sm, waits and retry; a value that is not valid is refused as a whole.
	 *
	 * @param string               $id    The job id.
	 * @param int                  $seq   The sequence number the batch started from.
	 * @param array<string, mixed> $set   The new position: any of stage, cursor, sm, waits, retry.
	 * @param LiveSummary|null     $delta The counts of the batch.
	 */
	public function advance( string $id, int $seq, array $set, ?LiveSummary $delta ): self {
		if ( null === $this->run || $this->run['id'] !== $id || $this->run['seq'] !== $seq || $seq >= self::MAX_COUNT ) {
			return $this;
		}

		$run = $this->run;

		foreach ( $set as $key => $value ) {
			if ( ! in_array( $key, array( 'stage', 'cursor', 'sm', 'waits', 'retry' ), true ) ) {
				return $this;
			}

			$run[ $key ] = $value;
		}

		if ( null !== $delta ) {
			$run['summary'] = ( LiveSummary::from_array( $this->run['summary'] ) ?? LiveSummary::blank() )->merge( $delta )->to_array();
		}

		$run['seq'] = $seq + 1;

		if ( false === self::read_run( $run ) ) {
			return $this;
		}

		return $this->changed( $run, $this->lease, $this->last, $this->history, $this->preview );
	}

	/**
	 * With the run of a job finished: it becomes the last run, one line is added to the history and the lease is released.
	 *
	 * @param string    $id       The job id.
	 * @param int       $now      Unix time.
	 * @param Finding[] $site     The findings about the site as a whole.
	 * @param int       $planned  How many objects the run planned to look at.
	 * @param string    $sitemap  How the sitemap scan ended (SITEMAP_STATES).
	 */
	public function finish( string $id, int $now, array $site, int $planned, string $sitemap ): self {
		if ( null === $this->run || $this->run['id'] !== $id || ! in_array( $sitemap, self::SITEMAP_STATES, true ) ) {
			return $this;
		}

		$summary = LiveSummary::from_array( $this->run['summary'] ) ?? LiveSummary::blank();
		$found   = array_map( static fn ( Finding $finding ): array => $finding->to_array(), array_slice( $site, 0, Limits::HISTORY ) );
		$history = $this->history;

		$history[] = array(
			'at' => $now,
			'o'  => $summary->objects,
			'a'  => $summary->total_of( Status::ATTENTION ),
			'i'  => $summary->total_of( Status::INCONCLUSIVE ),
			'u'  => $summary->total_of( Status::UNAVAILABLE ),
		);

		return $this->changed(
			null,
			null,
			array(
				'id'      => $id,
				'at'      => $this->run['at'],
				'end'     => $now,
				'summary' => $summary->to_array(),
				'site'    => $found,
				'cov'     => array(
					't' => max( 0, $planned ),
					'm' => $sitemap,
				),
			),
			array_slice( $history, -Limits::HISTORY ),
			$this->preview
		);
	}

	/**
	 * With the run dropped (a cancel, a failure, or a switch of the configuration): nothing becomes the last run, the lease is released.
	 */
	public function without_run(): self {
		return null === $this->run && null === $this->lease ? $this : $this->changed( null, null, $this->last, $this->history, $this->preview );
	}

	/**
	 * Whether the lease is held by a worker other than the token, now.
	 *
	 * @param string $token The token of the asking worker.
	 * @param int    $now   Unix time.
	 */
	public function is_leased_by_other( string $token, int $now ): bool {
		return null !== $this->lease && $this->lease['u'] > $now && ! hash_equals( $this->lease['t'], $token );
	}

	/**
	 * Whether the token holds the lease, now.
	 *
	 * @param string $token The token of the worker.
	 * @param int    $now   Unix time.
	 */
	public function owns( string $token, int $now ): bool {
		return null !== $this->lease && $this->lease['u'] > $now && hash_equals( $this->lease['t'], $token );
	}

	/**
	 * With the lease taken or renewed by a worker: null when another worker holds it. The lease ends Limits::RUN_LEASE seconds from now.
	 *
	 * @param string $token The token of the worker: 32 lower-case hexadecimal characters.
	 * @param int    $now   Unix time.
	 */
	public function lease_for( string $token, int $now ): ?self {
		if ( 1 !== preg_match( '/\A[0-9a-f]{32}\z/', $token ) || $this->is_leased_by_other( $token, $now ) ) {
			return null;
		}

		return $this->changed(
			$this->run,
			array(
				't' => $token,
				'u' => $now + Limits::RUN_LEASE,
			),
			$this->last,
			$this->history,
			$this->preview
		);
	}

	/**
	 * With the lease given back, only when it is the token's.
	 *
	 * @param string $token The token of the worker.
	 */
	public function released( string $token ): self {
		if ( null === $this->lease || ! hash_equals( $this->lease['t'], $token ) ) {
			return $this;
		}

		return $this->changed( $this->run, null, $this->last, $this->history, $this->preview );
	}

	/**
	 * With the preview of a rules import kept (or cleared with null).
	 *
	 * @param array{d: string, at: int, user: int, text: string, src: string, n: int}|null $preview The preview.
	 */
	public function with_preview( ?array $preview ): self {
		return $this->changed( $this->run, $this->lease, $this->last, $this->history, $preview );
	}

	/**
	 * The preview when it is still valid at a time, null otherwise.
	 *
	 * @param int $now Unix time.
	 * @return array{d: string, at: int, user: int, text: string, src: string, n: int}|null
	 */
	public function preview_at( int $now ): ?array {
		return null !== $this->preview && $now >= $this->preview['at'] && $now - $this->preview['at'] <= Limits::PREVIEW_TTL ? $this->preview : null;
	}

	/**
	 * A copy with the parts replaced and the revision raised.
	 *
	 * @param array<string, mixed>|null      $run     The run.
	 * @param array<string, mixed>|null      $lease   The lease.
	 * @param array<string, mixed>|null      $last    The last run.
	 * @param array<int, array<string, int>> $history The history.
	 * @param array<string, mixed>|null      $preview The preview.
	 */
	private function changed( ?array $run, ?array $lease, ?array $last, array $history, ?array $preview ): self {
		return new self( min( self::MAX_COUNT, $this->revision + 1 ), $run, $lease, $last, $history, $preview );
	}

	/**
	 * Validates the run entry.
	 *
	 * @param mixed $raw The decoded value.
	 * @return array<string, mixed>|null|false The run, null for none, false for a malformed one.
	 */
	private static function read_run( mixed $raw ): array|null|false {
		if ( null === $raw ) {
			return null;
		}

		if ( ! is_array( $raw ) || array( 'id', 'epoch', 'user', 'at', 'stage', 'cursor', 'seq', 'sm', 'waits', 'summary', 'retry' ) !== array_keys( $raw ) ) {
			return false;
		}

		$sm = $raw['sm'];

		if ( ! is_string( $raw['id'] ) || 1 !== preg_match( '/\A[0-9a-f]{16}\z/', $raw['id'] ) || ! self::whole( $raw['epoch'] ) || ! self::whole( $raw['user'] ) || ! self::whole( $raw['at'] ) || ! self::whole( $raw['cursor'] ) || ! self::whole( $raw['seq'] ) || ! self::whole( $raw['waits'] ) ) {
			return false;
		}

		if ( ! is_string( $raw['stage'] ) || ! in_array( $raw['stage'], self::STAGES, true ) || ! is_array( $sm ) || array( 'i', 'n' ) !== array_keys( $sm ) || ! self::whole( $sm['i'] ) || ! self::whole( $sm['n'] ) || $sm['i'] > $sm['n'] ) {
			return false;
		}

		if ( null === LiveSummary::from_array( $raw['summary'] ) || ! is_array( $raw['retry'] ) || ! array_is_list( $raw['retry'] ) || count( $raw['retry'] ) > Limits::RETRY_ITEMS ) {
			return false;
		}

		foreach ( $raw['retry'] as $item ) {
			if ( ! is_array( $item ) || ! array_is_list( $item ) || 3 !== count( $item ) || ! self::whole( $item[0] ) || $item[0] < 1 || ! self::whole( $item[1] ) || ! self::whole( $item[2] ) ) {
				return false;
			}
		}

		return $raw;
	}

	/**
	 * Validates the lease entry.
	 *
	 * @param mixed $raw The decoded value.
	 * @return array<string, mixed>|null|false The lease, null for none, false for a malformed one.
	 */
	private static function read_lease( mixed $raw ): array|null|false {
		if ( null === $raw ) {
			return null;
		}

		if ( ! is_array( $raw ) || array( 't', 'u' ) !== array_keys( $raw ) || ! is_string( $raw['t'] ) || 1 !== preg_match( '/\A[0-9a-f]{32}\z/', $raw['t'] ) || ! self::whole( $raw['u'] ) ) {
			return false;
		}

		return $raw;
	}

	/**
	 * Validates the last-run entry.
	 *
	 * @param mixed $raw The decoded value.
	 * @return array<string, mixed>|null|false The last run, null for none, false for a malformed one.
	 */
	private static function read_last( mixed $raw ): array|null|false {
		if ( null === $raw ) {
			return null;
		}

		if ( ! is_array( $raw ) || array( 'id', 'at', 'end', 'summary', 'site', 'cov' ) !== array_keys( $raw ) ) {
			return false;
		}

		$cov = $raw['cov'];

		if ( ! is_string( $raw['id'] ) || 1 !== preg_match( '/\A[0-9a-f]{16}\z/', $raw['id'] ) || ! self::whole( $raw['at'] ) || ! self::whole( $raw['end'] ) || null === LiveSummary::from_array( $raw['summary'] ) ) {
			return false;
		}

		if ( ! is_array( $raw['site'] ) || ! array_is_list( $raw['site'] ) || count( $raw['site'] ) > Limits::HISTORY || ! is_array( $cov ) || array( 't', 'm' ) !== array_keys( $cov ) || ! self::whole( $cov['t'] ) || ! is_string( $cov['m'] ) || ! in_array( $cov['m'], self::SITEMAP_STATES, true ) ) {
			return false;
		}

		foreach ( $raw['site'] as $finding ) {
			if ( null === Finding::from_array( $finding ) ) {
				return false;
			}
		}

		return $raw;
	}

	/**
	 * Validates the history.
	 *
	 * @param mixed $raw The decoded value.
	 * @return array<int, array<string, int>>|null
	 */
	private static function read_history( mixed $raw ): ?array {
		if ( ! is_array( $raw ) || ! array_is_list( $raw ) || count( $raw ) > Limits::HISTORY ) {
			return null;
		}

		foreach ( $raw as $line ) {
			if ( ! is_array( $line ) || array( 'at', 'o', 'a', 'i', 'u' ) !== array_keys( $line ) ) {
				return null;
			}

			foreach ( $line as $value ) {
				if ( ! self::whole( $value ) ) {
					return null;
				}
			}
		}

		return $raw;
	}

	/**
	 * Validates the preview entry.
	 *
	 * @param mixed $raw The decoded value.
	 * @return array<string, mixed>|null|false The preview, null for none, false for a malformed one.
	 */
	private static function read_preview( mixed $raw ): array|null|false {
		if ( null === $raw ) {
			return null;
		}

		if ( ! is_array( $raw ) || array( 'd', 'at', 'user', 'text', 'src', 'n' ) !== array_keys( $raw ) ) {
			return false;
		}

		if ( ! is_string( $raw['d'] ) || 1 !== preg_match( '/\A[0-9a-f]{64}\z/', $raw['d'] ) || ! self::whole( $raw['at'] ) || ! self::whole( $raw['user'] ) || ! self::whole( $raw['n'] ) ) {
			return false;
		}

		if ( ! is_string( $raw['text'] ) || null === VirtualRules::from_stored( $raw['text'] ) || ! is_string( $raw['src'] ) || strlen( $raw['src'] ) > 253 || 1 !== preg_match( '/\A[a-z0-9.\-:]*\z/D', $raw['src'] ) ) {
			return false;
		}

		return $raw;
	}

	/**
	 * Whether a value is a whole number from 0 to the largest count.
	 *
	 * @param mixed $value The value.
	 */
	private static function whole( mixed $value ): bool {
		return is_int( $value ) && $value >= 0 && $value <= self::MAX_COUNT;
	}
}
