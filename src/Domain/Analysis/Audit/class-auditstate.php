<?php
/**
 * The audit summary and its history, in one small document.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\Audit;

use MagneroSEO\Domain\Analysis\Document;

/**
 * The one state document of the site audit (ANA-06): the run in progress (its counts so far and the cursor they cover), the last
 * finished run (its counts, when it started and ended, and the site-level findings of that moment) and a short history of earlier
 * runs (at most MAX_HISTORY entries of four numbers). It never grows with the site: the counts are per rule, not per post.
 *
 * Merging a batch is idempotent: a batch carries the cursor it started from and the one it reached, and it is added only while the
 * run's cursor is exactly where it started, so a batch that is replayed after a crash is not counted twice.
 *
 * Stored as {"v":1,"run":null|{"id","at","c","s"},"last":null|{"id","at","end","s","site"},"h":[{"at","p","cr","w","i"}]}.
 */
final class AuditState {

	public const VERSION = 1;

	public const MAX_HISTORY = 12;

	/**
	 * Creates the state; blank() and from_document() are the way in.
	 *
	 * @param array{id: string, at: int, cursor: int, summary: AuditSummary}|null                        $run     The run in progress.
	 * @param array{id: string, at: int, end: int, summary: AuditSummary, site: array<int, string>}|null $last    The last finished run.
	 * @param array<int, array{at: int, posts: int, critical: int, warning: int, info: int}>             $history Earlier runs, oldest first.
	 */
	private function __construct(
		public readonly ?array $run,
		public readonly ?array $last,
		public readonly array $history,
	) {
	}

	/**
	 * The state before any audit.
	 */
	public static function blank(): self {
		return new self( null, null, array() );
	}

	/**
	 * The state with a new run started (a run in progress is dropped).
	 *
	 * @param string $id  Id of the job that runs the audit.
	 * @param int    $now Unix time.
	 */
	public function begin_run( string $id, int $now ): self {
		return new self(
			array(
				'id'      => $id,
				'at'      => $now,
				'cursor'  => 0,
				'summary' => AuditSummary::blank(),
			),
			$this->last,
			$this->history
		);
	}

	/**
	 * Whether the run of a job is the one in progress.
	 *
	 * @param string $id Job id.
	 */
	public function is_run( string $id ): bool {
		return null !== $this->run && $this->run['id'] === $id;
	}

	/**
	 * Whether the run of a job already finished (so a replay of its last batch must not start another run).
	 *
	 * @param string $id Job id.
	 */
	public function is_finished( string $id ): bool {
		return null !== $this->last && $this->last['id'] === $id;
	}

	/**
	 * The state with a batch added to the run of a job: only if that run is the one in progress and its cursor is where the batch
	 * started. Anything else (another run, a replay) leaves the state as it is.
	 *
	 * @param string       $id    Job id.
	 * @param int          $from  Cursor the batch started from.
	 * @param int          $to    Cursor the batch reached.
	 * @param AuditSummary $delta The counts of the batch.
	 */
	public function merge_batch( string $id, int $from, int $to, AuditSummary $delta ): self {
		if ( null === $this->run || $this->run['id'] !== $id || $this->run['cursor'] !== $from || $to < $from ) {
			return $this;
		}

		return new self(
			array(
				'id'      => $id,
				'at'      => $this->run['at'],
				'cursor'  => $to,
				'summary' => $this->run['summary']->merge( $delta ),
			),
			$this->last,
			$this->history
		);
	}

	/**
	 * The state with the run of a job finished: it becomes the last run and one line is added to the history.
	 *
	 * @param string   $id         Job id.
	 * @param int      $now        Unix time.
	 * @param string[] $site_rules The site-level findings at this moment.
	 */
	public function finish( string $id, int $now, array $site_rules ): self {
		if ( null === $this->run || $this->run['id'] !== $id ) {
			return $this;
		}

		$summary = $this->run['summary'];
		$totals  = $summary->severity_totals();

		foreach ( $site_rules as $rule ) {
			++$totals[ AuditCatalog::severity( $rule ) ];
		}

		$history   = $this->history;
		$history[] = array(
			'at'       => $now,
			'posts'    => $summary->posts,
			'critical' => $totals[ AuditCatalog::CRITICAL ],
			'warning'  => $totals[ AuditCatalog::WARNING ],
			'info'     => $totals[ AuditCatalog::INFO ],
		);

		return new self(
			null,
			array(
				'id'      => $id,
				'at'      => $this->run['at'],
				'end'     => $now,
				'summary' => $summary,
				'site'    => array_values( $site_rules ),
			),
			array_slice( $history, -self::MAX_HISTORY )
		);
	}

	/**
	 * The stored text, or null when it cannot be encoded.
	 */
	public function to_document(): ?string {
		return Document::encode(
			array(
				'v'    => self::VERSION,
				'run'  => null === $this->run ? null : array(
					'id' => $this->run['id'],
					'at' => $this->run['at'],
					'c'  => $this->run['cursor'],
					's'  => $this->run['summary']->to_array(),
				),
				'last' => null === $this->last ? null : array(
					'id'   => $this->last['id'],
					'at'   => $this->last['at'],
					'end'  => $this->last['end'],
					's'    => $this->last['summary']->to_array(),
					'site' => $this->last['site'],
				),
				'h'    => array_map(
					static fn ( array $line ): array => array(
						'at' => $line['at'],
						'p'  => $line['posts'],
						'cr' => $line['critical'],
						'w'  => $line['warning'],
						'i'  => $line['info'],
					),
					$this->history
				),
			)
		);
	}

	/**
	 * What a stored value is (a Document constant).
	 *
	 * @param mixed $raw Stored value, null when absent.
	 */
	public static function inspect( mixed $raw ): string {
		$document = Document::decode( $raw, self::VERSION );

		return Document::CURRENT === $document['state'] && null === self::from_document( $raw ) ? Document::INVALID : $document['state'];
	}

	/**
	 * The state of a stored value; the blank state for an absent one, null for one that is not exactly this format.
	 *
	 * @param mixed $raw Stored value, null when absent.
	 */
	public static function from_document( mixed $raw ): ?self {
		$document = Document::decode( $raw, self::VERSION );

		if ( Document::ABSENT === $document['state'] ) {
			return self::blank();
		}

		if ( Document::CURRENT !== $document['state'] ) {
			return null;
		}

		$data    = $document['data'];
		$run     = self::read_run( $data['run'] ?? null );
		$last    = self::read_last( $data['last'] ?? null );
		$history = self::read_history( $data['h'] ?? null );

		if ( false === $run || false === $last || null === $history ) {
			return null;
		}

		return new self( $run, $last, $history );
	}

	/**
	 * Validates the run entry.
	 *
	 * @param mixed $raw Decoded value.
	 * @return array{id: string, at: int, cursor: int, summary: AuditSummary}|null|false The run, null for none, false for a malformed one.
	 */
	private static function read_run( mixed $raw ): array|null|false {
		if ( null === $raw ) {
			return null;
		}

		$summary = is_array( $raw ) ? AuditSummary::from_array( $raw['s'] ?? null ) : null;
		$id      = is_array( $raw ) ? ( $raw['id'] ?? null ) : null;
		$at      = is_array( $raw ) ? Document::int( $raw['at'] ?? null ) : null;
		$cursor  = is_array( $raw ) ? Document::int( $raw['c'] ?? null ) : null;

		if ( null === $summary || ! is_string( $id ) || 1 !== preg_match( '/^[0-9a-f]{16}$/D', $id ) || null === $at || null === $cursor ) {
			return false;
		}

		return array(
			'id'      => $id,
			'at'      => $at,
			'cursor'  => $cursor,
			'summary' => $summary,
		);
	}

	/**
	 * Validates the last-run entry.
	 *
	 * @param mixed $raw Decoded value.
	 * @return array{id: string, at: int, end: int, summary: AuditSummary, site: array<int, string>}|null|false The last run, null for none, false for a malformed one.
	 */
	private static function read_last( mixed $raw ): array|null|false {
		if ( null === $raw ) {
			return null;
		}

		$summary = is_array( $raw ) ? AuditSummary::from_array( $raw['s'] ?? null ) : null;
		$id      = is_array( $raw ) ? ( $raw['id'] ?? null ) : null;
		$at      = is_array( $raw ) ? Document::int( $raw['at'] ?? null ) : null;
		$end     = is_array( $raw ) ? Document::int( $raw['end'] ?? null ) : null;
		$site    = is_array( $raw ) ? ( $raw['site'] ?? null ) : null;

		if ( null === $summary || ! is_string( $id ) || 1 !== preg_match( '/^[0-9a-f]{16}$/D', $id ) || null === $at || null === $end || ! is_array( $site ) || ! array_is_list( $site ) || count( $site ) > AuditCatalog::MAX_RULES ) {
			return false;
		}

		foreach ( $site as $rule ) {
			if ( ! is_string( $rule ) || ! AuditCatalog::has( $rule ) || AuditCatalog::SCOPE_SITE !== AuditCatalog::scope( $rule ) ) {
				return false;
			}
		}

		return array(
			'id'      => $id,
			'at'      => $at,
			'end'     => $end,
			'summary' => $summary,
			'site'    => $site,
		);
	}

	/**
	 * Validates the history.
	 *
	 * @param mixed $raw Decoded value.
	 * @return array<int, array{at: int, posts: int, critical: int, warning: int, info: int}>|null
	 */
	private static function read_history( mixed $raw ): ?array {
		if ( ! is_array( $raw ) || ! array_is_list( $raw ) || count( $raw ) > self::MAX_HISTORY ) {
			return null;
		}

		$history = array();

		foreach ( $raw as $line ) {
			$values = array();

			foreach ( array( 'at', 'p', 'cr', 'w', 'i' ) as $key ) {
				$value = is_array( $line ) ? Document::int( $line[ $key ] ?? null ) : null;

				if ( null === $value ) {
					return null;
				}

				$values[ $key ] = $value;
			}

			$history[] = array(
				'at'       => $values['at'],
				'posts'    => $values['p'],
				'critical' => $values['cr'],
				'warning'  => $values['w'],
				'info'     => $values['i'],
			);
		}

		return $history;
	}
}
