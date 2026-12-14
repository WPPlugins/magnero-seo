<?php
/**
 * The queue handler that prepares the existing sites of one network, a bounded page at a time.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Multisite;

use MagneroSEO\Infrastructure\Queue\Batch;
use MagneroSEO\Infrastructure\Queue\Budget;
use MagneroSEO\Infrastructure\Queue\Handler;
use MagneroSEO\Infrastructure\Queue\Job;

/**
 * The worker of the job type "network-provision" of the existing queue (the queue owns locking, checkpoints, cancellation, retries and crash resume; this class adds no engine and no codec).
 *
 * Contract of a job. The parameters are EXACTLY network, main and schema (positive integers that must equal the ones this handler was made for) and ceiling (the canonical decimal string of the
 * largest site ID the job may visit, 0 to PHP_INT_MAX; a string, so that no cast is lossy). Any other key, a missing key, another type or a value of a later build (a later schema, another network or main
 * site) is refused: params() answers null and process() answers a failed batch, never touching a site. The stage is "site_<last site ID handled>" (the canonical decimal ID, 5 + 19 characters at most, within the
 * 24 of a stage; "site_0" at the start) and is validated again on every restored process(): it must be canonical and not above the ceiling. The cursor is NOT a site ID: it counts the sites visited, so
 * a large valid site ID never meets the counter bound of the queue.
 *
 * One process(). It asks the source whether it is ready, then for one page of at most Budget::items() (never more than 25) IDs after the stage and up to the ceiling, asks again whether the source is still ready (also for an
 * empty page: a page read by a context that cannot be proved any more is no checkpoint), validates the WHOLE page (list of integers, ascending, after the stage, not above the ceiling, at most the limit) before any work, and then prepares the sites in order: has_room() is asked before every site (one site may exceed the soft time budget; there is
 * no hard cancellation of a site's DDL), and the source must be ready before and after each site. Every attempted site advances the stage and the cursor. Counters (increments, never totals): verified (only the
 * top-level status verified), skipped (only the reasons site_missing and site_moved) and failed (every other answer: refusals, uninitialized sites, schema failures, a malformed answer). A failed site does NOT stop the
 * others; a scan that reaches its end is a COMPLETED job even with failed above zero, which the presentation must call partial and never "all sites prepared". A rescan after a repair is a new job.
 *
 * An unknown source or page (null), a source that is no longer ready, a page that is not what was asked, parameters or stage that are not this handler's, or counters too close to the queue bound answer Batch::failed
 * with a fixed code and no checkpoint: the queue retries the batch from its previous checkpoint, so DDL that was already performed in that batch may run again (it is idempotent) and a crash or an unknown write
 * repeats at most one batch. The job is done only when every returned row was consumed and the page was exhausted or the ceiling was reached; an empty known page is done (no progress is not a stall). The
 * class holds no state between batches, stores no secret, SQL or setting text, and reads nothing of WordPress itself: the source is the seam.
 */
final class ProvisioningHandler implements Handler {

	/**
	 * The job type.
	 */
	public const TYPE = 'network-provision';

	/**
	 * The parameters of a job, in the order they are stored.
	 */
	private const KEYS = array( 'network', 'main', 'schema', 'ceiling' );

	/**
	 * The reasons of the answer of a site that count as skipped (the site is gone or belongs to another network now).
	 */
	private const SKIPPED = array( 'site_missing', 'site_moved' );

	/**
	 * Creates the handler of one network.
	 *
	 * @param ProvisionSites $sites   The source of the sites of that network (made inside the main-site scope).
	 * @param int            $network The explicit network ID.
	 * @param int            $main    The main site of that network.
	 * @param int            $schema  The schema version of this build (Tables::SCHEMA_VERSION).
	 */
	public function __construct( private readonly ProvisionSites $sites, private readonly int $network, private readonly int $main, private readonly int $schema ) {
	}

	/**
	 * The job type this handler runs.
	 */
	public function type(): string {
		return self::TYPE;
	}

	/**
	 * The parameters of a new job when they are exactly the four of this handler's network, main site and schema with a canonical decimal ceiling, else null.
	 *
	 * @param array<string, int|bool|string> $params Requested parameters.
	 * @return array<string, int|bool|string>|null
	 */
	public function params( array $params ): ?array {
		if ( $this->network < 1 || $this->main < 1 || $this->schema < 1 || count( $params ) !== count( self::KEYS ) || array() !== array_diff( self::KEYS, array_keys( $params ) ) ) {
			return null;
		}

		$ceiling = $params['ceiling'];

		if ( $params['network'] !== $this->network || $params['main'] !== $this->main || $params['schema'] !== $this->schema || ! is_string( $ceiling ) || null === self::decimal( $ceiling ) ) {
			return null;
		}

		return array(
			'network' => $this->network,
			'main'    => $this->main,
			'schema'  => $this->schema,
			'ceiling' => $ceiling,
		);
	}

	/**
	 * Where a new job starts: the cursor 0 and the stage "site_0". The source is not read.
	 *
	 * @param array<string, int|bool|string> $params Normalised parameters (not read: they were validated by params()).
	 * @return array{cursor: int, stage: string, total: int|null}
	 */
	public function begin( array $params ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- The signature of the interface; the start of every job is the same.
		return array(
			'cursor' => 0,
			'stage'  => 'site_0',
			'total'  => null,
		);
	}

	/**
	 * Prepares the next sites from the checkpoint of the job, within the budget.
	 *
	 * @param Job    $job    The job with its checkpoint.
	 * @param Budget $budget What this batch may spend.
	 *
	 * @phpstan-impure
	 */
	public function process( Job $job, Budget $budget ): Batch {
		$scope = $this->scope( $job );

		if ( is_string( $scope ) ) {
			return Batch::failed( $scope );
		}

		if ( self::exhausted( $job ) ) {
			return Batch::failed( 'count_exhausted' );
		}

		if ( ! $this->sites->ready() ) {
			return Batch::failed( 'source_unavailable' );
		}

		if ( $scope['last'] >= $scope['ceiling'] ) {
			return Batch::ok( true, $job->cursor, $job->stage, 0 );
		}

		$limit = $budget->items();
		$page  = $this->sites->page( $scope['last'], $scope['ceiling'], $limit );

		if ( null === $page ) {
			return Batch::failed( 'source_unavailable' );
		}

		// The page was read by outside code: not even an empty page is accepted (no successful checkpoint) from a context that cannot be proved any more.
		if ( ! $this->sites->ready() ) {
			return Batch::failed( 'context_lost' );
		}

		if ( ! self::valid_page( $page, $scope['last'], $scope['ceiling'], $limit ) ) {
			return Batch::failed( 'page_invalid' );
		}

		if ( array() === $page ) {
			return Batch::ok( true, $job->cursor, $job->stage, 0 );
		}

		$handled  = 0;
		$last     = $scope['last'];
		$counters = array(
			'verified' => 0,
			'skipped'  => 0,
			'failed'   => 0,
		);

		foreach ( $page as $blog ) {
			if ( ! $budget->has_room( $handled ) ) {
				break;
			}

			if ( ! $this->sites->ready() ) {
				return Batch::failed( 'context_lost' );
			}

			$answer = $this->sites->provision( $blog );

			if ( ! $this->sites->ready() ) {
				return Batch::failed( 'context_lost' );
			}

			++$counters[ self::counter( $answer ) ];
			++$handled;

			$last = $blog;
		}

		$done = $last >= $scope['ceiling'] || ( count( $page ) === $handled && count( $page ) < $limit );

		return Batch::ok( $done, $job->cursor + $handled, 'site_' . $last, $handled, $counters );
	}

	/**
	 * The ceiling and the last handled site of a job when it is this handler's, or the fixed failure code when it is not.
	 *
	 * @param Job $job The job.
	 * @return array{ceiling: int, last: int}|string
	 */
	private function scope( Job $job ): array|string {
		$params = $job->params;

		if ( self::TYPE !== $job->type || count( $params ) !== count( self::KEYS ) || array() !== array_diff( self::KEYS, array_keys( $params ) ) ) {
			return 'params_invalid';
		}

		$ceiling = $params['ceiling'];

		if ( ! is_int( $params['network'] ) || ! is_int( $params['main'] ) || ! is_int( $params['schema'] ) || ! is_string( $ceiling ) || null === self::decimal( $ceiling ) ) {
			return 'params_invalid';
		}

		if ( $params['schema'] > $this->schema ) {
			return 'schema_newer';
		}

		if ( $this->network < 1 || $this->main < 1 || $params['network'] !== $this->network || $params['main'] !== $this->main || $params['schema'] !== $this->schema ) {
			return 'scope_foreign';
		}

		$limit = self::decimal( $ceiling );
		$last  = 1 === preg_match( '/^site_(0|[1-9][0-9]*)$/D', $job->stage, $found ) ? self::decimal( $found[1] ) : null;

		// $limit is a whole number: the same pure decimal() of the same text was proven not null above.
		if ( null === $last || $last > $limit || $job->cursor < 0 ) {
			return 'stage_invalid';
		}

		return array(
			'ceiling' => $limit,
			'last'    => $last,
		);
	}

	/**
	 * Whether the queue counters of the job are too close to their bound for another batch (the queue saturates them, so a handler that went on would report numbers that are no longer true).
	 *
	 * @param Job $job The job.
	 */
	private static function exhausted( Job $job ): bool {
		$room = Job::MAX_COUNT - Budget::MAX_ITEMS;

		if ( $job->cursor > $room || $job->processed > $room ) {
			return true;
		}

		foreach ( $job->counters as $count ) {
			if ( $count > $room ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a page is exactly what was asked: a list of integers, at most the limit, ascending without duplicates, after the cursor and not above the ceiling.
	 *
	 * @param array<array-key, mixed> $page    The page.
	 * @param int                     $after   Last handled site.
	 * @param int                     $ceiling Largest site to include.
	 * @param int                     $limit   Most IDs.
	 */
	private static function valid_page( array $page, int $after, int $ceiling, int $limit ): bool {
		if ( ! array_is_list( $page ) || count( $page ) > $limit ) {
			return false;
		}

		$last = $after;

		foreach ( $page as $blog ) {
			if ( ! is_int( $blog ) || $blog <= $last || $blog > $ceiling ) {
				return false;
			}

			$last = $blog;
		}

		return true;
	}

	/**
	 * The counter one answer of the source belongs to.
	 *
	 * @param array{status: string, reason: string} $answer What provision() answered.
	 */
	private static function counter( array $answer ): string {
		$status = $answer['status'] ?? null;
		$reason = $answer['reason'] ?? null;

		if ( 'verified' === $status ) {
			return 'verified';
		}

		return 'skipped' === $status && is_string( $reason ) && in_array( $reason, self::SKIPPED, true ) ? 'skipped' : 'failed';
	}

	/**
	 * A canonical decimal string (0, or digits without a sign, space or leading zero) within PHP_INT_MAX as an integer, or null.
	 *
	 * @param string $text The text.
	 */
	private static function decimal( string $text ): ?int {
		if ( 1 !== preg_match( '/^(0|[1-9][0-9]*)$/D', $text ) ) {
			return null;
		}

		$max = (string) PHP_INT_MAX;

		if ( strlen( $text ) > strlen( $max ) || ( strlen( $text ) === strlen( $max ) && strcmp( $text, $max ) > 0 ) ) {
			return null;
		}

		return (int) $text;
	}
}
