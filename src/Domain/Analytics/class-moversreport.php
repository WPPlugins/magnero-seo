<?php
/**
 * The report of winning and losing keywords and pages, read from the stored reports or asked of Google through the report path.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analytics;

use DateTimeImmutable;
use MagneroSEO\Domain\Connections\Result;

/**
 * Puts Movers over the Reports door: for one dimension it asks the report service for the two bounded queries of Movers (search() to refresh, search_stored() to read) and joins the two tables.
 * It uses nothing but that door, so it works the same over the direct report service and the broker (central) one, caches exactly as every other report does (the stored report of each query, kept
 * and judged fresh by the service) and keeps no table, no row and no figure of its own anywhere.
 *
 * The answer says what it is in one state word and never invents a number: READY (two tables were read and joined; the lists may be empty: that is a true answer), MISSING (nothing is stored for the
 * period yet), PENDING (a central service accepted a request and has no table yet: neither empty nor failed), or ERROR with the code of the failure. A table that is older than the service keeps a
 * report fresh is used and marked stale (the screen says so); the oldest fetch time of the two tables is the time of the report.
 */
final class MoversReport {

	/**
	 * The states of an answer.
	 */
	public const READY   = 'ready';
	public const MISSING = 'missing';
	public const PENDING = 'pending';
	public const ERROR   = 'error';

	/**
	 * Creates the report.
	 *
	 * @param Reports $reports The reports.
	 */
	public function __construct( private readonly Reports $reports ) {
	}

	/**
	 * The report from the stored reports only: no token, no request, no write.
	 *
	 * @param string            $dimension "query" or "page".
	 * @param DateTimeImmutable $today     Today, at midnight UTC.
	 * @param int               $min       The least impressions a row needs in both periods (see Movers::threshold()).
	 * @return array<string, mixed>
	 */
	public function stored( string $dimension, DateTimeImmutable $today, int $min ): array {
		return $this->answer( $dimension, $today, $min, false );
	}

	/**
	 * The report, asking Google (through the report service, which answers a fresh stored table without a request) for each period that has no fresh table. It stops at the first period that fails.
	 *
	 * @param string            $dimension "query" or "page".
	 * @param DateTimeImmutable $today     Today, at midnight UTC.
	 * @param int               $min       The least impressions a row needs in both periods.
	 * @return array<string, mixed>
	 */
	public function refresh( string $dimension, DateTimeImmutable $today, int $min ): array {
		return $this->answer( $dimension, $today, $min, true );
	}

	/**
	 * Reads or fetches both periods and joins them.
	 *
	 * @param string            $dimension "query" or "page".
	 * @param DateTimeImmutable $today     Today, at midnight UTC.
	 * @param int               $min       The least impressions a row needs in both periods.
	 * @param bool              $fetch     Whether the service may ask Google.
	 * @return array<string, mixed>
	 */
	private function answer( string $dimension, DateTimeImmutable $today, int $min, bool $fetch ): array {
		$queries = Movers::queries( $today, $dimension );
		$periods = Movers::periods( $today );

		if ( null === $queries ) {
			return self::failure( self::ERROR, Result::INVALID, $periods );
		}

		$tables = array();
		$times  = array();
		$stale  = false;
		$error  = '';

		foreach ( $queries as $name => $query ) {
			$outcome = $fetch ? $this->reports->search( $query ) : $this->reports->search_stored( $query );

			if ( Outcome::PENDING === $outcome->state() ) {
				return self::failure( self::PENDING, '', $periods );
			}

			if ( null === $outcome->table ) {
				return $fetch || Result::NOT_FOUND !== $outcome->error ? self::failure( self::ERROR, '' === $outcome->error ? Result::FAILED : $outcome->error, $periods ) : self::failure( self::MISSING, '', $periods );
			}

			$tables[ $name ] = $outcome->table;
			$times[]         = $outcome->fetched_at;
			$stale           = $stale || $outcome->stale || '' !== $outcome->error;

			if ( '' === $error && '' !== $outcome->error ) {
				$error = $outcome->error;
			}
		}

		$joined = Movers::compare( $tables['current'], $tables['previous'], $min );

		return array(
			'state'      => self::READY,
			'error'      => $error,
			'periods'    => $periods,
			'min'        => $min,
			'fetched_at' => min( $times ),
			'stale'      => $stale,
		) + $joined;
	}

	/**
	 * An answer without lists.
	 *
	 * @param string               $state   MISSING, PENDING or ERROR.
	 * @param string               $error   A code of Result, empty for none.
	 * @param array<string, mixed> $periods The two periods (Movers::periods()).
	 * @return array<string, mixed>
	 */
	private static function failure( string $state, string $error, array $periods ): array {
		return array(
			'state'      => $state,
			'error'      => $error,
			'periods'    => $periods,
			'min'        => 0,
			'fetched_at' => 0,
			'stale'      => false,
			'winners'    => array(),
			'losers'     => array(),
			'compared'   => 0,
			'limited'    => false,
		);
	}
}
