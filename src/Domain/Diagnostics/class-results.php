<?php
/**
 * The observations of the diagnostics that are kept for the screens: the served robots.txt, the sitemap and the findings per object of the live phase.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Diagnostics;

use MagneroSEO\Domain\Crawler\Document;
use MagneroSEO\Domain\Crawler\Versioned;

/**
 * One immutable, versioned document of its own (derived data: nothing in it is authored and nothing in it is a body, a header or a message of a server), changed only by
 * compare-and-swap on the exact stored bytes:
 *
 *  - run: the live run the rows belong to (its job id, the configuration epoch it ran under and when it started). A row observed before the run started is an older observation
 *    and is shown as such; a row of an earlier epoch is kept as history and never read as current. The rows are replaced object by object as the run observes them, and the
 *    rows of objects the run never reached again are dropped when it finishes, so an old finding never stays on the screen as a current one.
 *  - robots and sitemap: the latest observation of the served robots.txt and of the sitemap (fixed words, numbers, the cleaned addresses and the findings of the site as a whole),
 *    or null. They are written by the explicit checks of the site and by the first stages of a live run.
 *  - rows: at most Limits::RESULT_ROWS objects with at least one finding that is not a pass, in ascending post order: {p: post id, at: when it was observed, f: its findings}.
 *    A row that does not fit is counted in "dropped" (visible on the screen), never silently lost; the counts of a run (LiveSummary) are complete regardless.
 *
 * Stored as exactly these keys in this order. A newer or unreadable value is never replaced. Pure and stateless.
 */
final class Results implements Document {

	use Versioned;

	/**
	 * The version of the stored document that this build reads and writes.
	 */
	public const VERSION = 1;

	private const MAX_COUNT  = 2147483647;
	private const FINDINGS   = 8;
	private const NODES_MAX  = 12000;
	private const DEPTH_MAX  = 5;
	private const LEVEL_MAX  = 1100;
	private const STRING_MAX = 2048;

	/**
	 * Creates the document from checked values.
	 *
	 * @param int                              $revision The revision.
	 * @param array<string, int|string>|null   $run      The live run the rows belong to: id, epoch, at.
	 * @param array<string, mixed>|null        $robots   The latest observation of the robots.txt.
	 * @param array<string, mixed>|null        $sitemap  The latest observation of the sitemap.
	 * @param array<int, array<string, mixed>> $rows     The rows.
	 * @param int                              $dropped  Rows that did not fit.
	 */
	private function __construct(
		public readonly int $revision,
		public readonly ?array $run,
		public readonly ?array $robots,
		public readonly ?array $sitemap,
		public readonly array $rows,
		public readonly int $dropped,
	) {
	}

	/**
	 * An empty document.
	 */
	public static function defaults(): self {
		return new self( 0, null, null, null, array(), 0 );
	}

	/**
	 * Reads a stored document of this version that is exactly the canonical one.
	 *
	 * @param mixed $stored The stored value, any type.
	 */
	public static function from_stored( mixed $stored ): ?self {
		if ( ! is_array( $stored ) || array( 'version', 'revision', 'run', 'robots', 'sitemap', 'rows', 'dropped' ) !== array_keys( $stored ) || self::VERSION !== $stored['version'] ) {
			return null;
		}

		if ( ! self::whole( $stored['revision'] ) || ! self::whole( $stored['dropped'] ) || ! self::run_ok( $stored['run'] ) || ! self::bounded( $stored['robots'] ) || ! self::bounded( $stored['sitemap'] ) ) {
			return null;
		}

		if ( ! is_array( $stored['rows'] ) || ! array_is_list( $stored['rows'] ) || count( $stored['rows'] ) > Limits::RESULT_ROWS ) {
			return null;
		}

		$above = 0;

		foreach ( $stored['rows'] as $row ) {
			if ( ! self::row_ok( $row ) || $row['p'] <= $above ) {
				return null;
			}

			$above = $row['p'];
		}

		return new self( $stored['revision'], $stored['run'], $stored['robots'], $stored['sitemap'], $stored['rows'], $stored['dropped'] );
	}

	/**
	 * The stored document.
	 *
	 * @return array{version: int, revision: int, run: array<string, int|string>|null, robots: array<string, mixed>|null, sitemap: array<string, mixed>|null, rows: array<int, array<string, mixed>>, dropped: int}
	 */
	public function to_array(): array {
		return array(
			'version'  => self::VERSION,
			'revision' => $this->revision,
			'run'      => $this->run,
			'robots'   => $this->robots,
			'sitemap'  => $this->sitemap,
			'rows'     => $this->rows,
			'dropped'  => $this->dropped,
		);
	}

	/**
	 * With a live run started: the rows stay (they are older observations until the run replaces them), the count of dropped rows starts again.
	 *
	 * @param string $id    The job id.
	 * @param int    $epoch The configuration epoch.
	 * @param int    $now   Unix time.
	 */
	public function with_run( string $id, int $epoch, int $now ): self {
		return $this->changed(
			array(
				'id'    => $id,
				'epoch' => $epoch,
				'at'    => $now,
			),
			$this->robots,
			$this->sitemap,
			$this->rows,
			0
		);
	}

	/**
	 * With the object's observation recorded: its row is replaced, or removed when it has no finding that needs a look (an object that was fixed leaves the list). A row that
	 * does not fit is counted as dropped.
	 *
	 * @param int       $post_id  The post ID.
	 * @param int       $at       Unix time of the observation.
	 * @param Finding[] $findings Its findings (every rule).
	 */
	public function with_row( int $post_id, int $at, array $findings ): self {
		$kept = array();

		foreach ( $findings as $finding ) {
			if ( Status::PASS !== $finding->status && count( $kept ) < self::FINDINGS ) {
				$kept[] = $finding->to_array();
			}
		}

		$rows   = array();
		$placed = false;
		$had    = false;

		foreach ( $this->rows as $row ) {
			if ( $row['p'] === $post_id ) {
				$had = true;

				continue;
			}

			if ( ! $placed && array() !== $kept && $row['p'] > $post_id ) {
				$rows[] = self::make_row( $post_id, $at, $kept );
				$placed = true;
			}

			$rows[] = $row;
		}

		if ( array() === $kept ) {
			return $had ? $this->changed( $this->run, $this->robots, $this->sitemap, $rows, $this->dropped ) : $this;
		}

		if ( ! $placed ) {
			$rows[] = self::make_row( $post_id, $at, $kept );
		}

		if ( count( $rows ) > Limits::RESULT_ROWS || self::estimate( $rows ) > Limits::RESULT_DOC_BYTES - 65536 ) {
			return $this->changed( $this->run, $this->robots, $this->sitemap, $this->rows, min( self::MAX_COUNT, $this->dropped + 1 ) );
		}

		return $this->changed( $this->run, $this->robots, $this->sitemap, $rows, $this->dropped );
	}

	/**
	 * With the rows observed before a time dropped (the rows of objects a finished run did not reach again).
	 *
	 * @param int $since Unix time: rows observed before it go.
	 */
	public function without_older( int $since ): self {
		$rows = array_values( array_filter( $this->rows, static fn ( array $row ): bool => $row['at'] >= $since ) );

		return count( $rows ) === count( $this->rows ) ? $this : $this->changed( $this->run, $this->robots, $this->sitemap, $rows, $this->dropped );
	}

	/**
	 * With the observation of the robots.txt replaced (null clears it).
	 *
	 * @param array<string, mixed>|null $robots The observation.
	 */
	public function with_robots( ?array $robots ): self {
		return self::bounded( $robots ) ? $this->changed( $this->run, $robots, $this->sitemap, $this->rows, $this->dropped ) : $this;
	}

	/**
	 * With the observation of the sitemap replaced (null clears it).
	 *
	 * @param array<string, mixed>|null $sitemap The observation.
	 */
	public function with_sitemap( ?array $sitemap ): self {
		return self::bounded( $sitemap ) ? $this->changed( $this->run, $this->robots, $sitemap, $this->rows, $this->dropped ) : $this;
	}

	/**
	 * With every row and observation cleared (an explicit clear by a person; the history of the runs is not here).
	 */
	public function cleared(): self {
		return $this->changed( null, null, null, array(), 0 );
	}

	/**
	 * The row of a post, null when it has none.
	 *
	 * @param int $post_id The post ID.
	 * @return array<string, mixed>|null
	 */
	public function row_of( int $post_id ): ?array {
		foreach ( $this->rows as $row ) {
			if ( $row['p'] === $post_id ) {
				return $row;
			}
		}

		return null;
	}

	/**
	 * Whether a row exists whose rule carries a finding of the given rule that needs attention.
	 *
	 * @param array<string, mixed> $row  A row.
	 * @param string               $rule A live rule id.
	 */
	public static function row_has_attention( array $row, string $rule ): bool {
		foreach ( $row['f'] as $finding ) {
			if ( $finding['r'] === $rule && Status::ATTENTION === $finding['s'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * A copy with the parts replaced and the revision raised.
	 *
	 * @param array<string, int|string>|null   $run     The run.
	 * @param array<string, mixed>|null        $robots  The robots observation.
	 * @param array<string, mixed>|null        $sitemap The sitemap observation.
	 * @param array<int, array<string, mixed>> $rows    The rows.
	 * @param int                              $dropped The dropped count.
	 */
	private function changed( ?array $run, ?array $robots, ?array $sitemap, array $rows, int $dropped ): self {
		return new self( min( self::MAX_COUNT, $this->revision + 1 ), $run, $robots, $sitemap, $rows, $dropped );
	}

	/**
	 * One row.
	 *
	 * @param int                               $post_id  The post ID.
	 * @param int                               $at       Unix time.
	 * @param array<int, array<string, string>> $findings The findings in their stored form.
	 * @return array<string, mixed>
	 */
	private static function make_row( int $post_id, int $at, array $findings ): array {
		return array(
			'p'  => $post_id,
			'at' => $at,
			'f'  => $findings,
		);
	}

	/**
	 * An upper estimate of the bytes of the rows in their stored form.
	 *
	 * @param array<int, array<string, mixed>> $rows The rows.
	 */
	private static function estimate( array $rows ): int {
		$bytes = 0;

		foreach ( $rows as $row ) {
			$bytes += 48;

			foreach ( $row['f'] as $finding ) {
				$bytes += 64 + ( 2 * strlen( (string) $finding['d'] ) ) + strlen( (string) $finding['c'] );
			}
		}

		return $bytes;
	}

	/**
	 * Whether a value is a whole number from 0 to the largest count.
	 *
	 * @param mixed $value The value.
	 */
	private static function whole( mixed $value ): bool {
		return is_int( $value ) && $value >= 0 && $value <= self::MAX_COUNT;
	}

	/**
	 * Whether a value is the run entry or null.
	 *
	 * @param mixed $value The value.
	 */
	private static function run_ok( mixed $value ): bool {
		if ( null === $value ) {
			return true;
		}

		return is_array( $value ) && array( 'id', 'epoch', 'at' ) === array_keys( $value ) && is_string( $value['id'] ) && 1 === preg_match( '/\A[0-9a-f]{16}\z/', $value['id'] ) && self::whole( $value['epoch'] ) && self::whole( $value['at'] );
	}

	/**
	 * Whether a value is one row.
	 *
	 * @param mixed $row The value.
	 */
	private static function row_ok( mixed $row ): bool {
		if ( ! is_array( $row ) || array( 'p', 'at', 'f' ) !== array_keys( $row ) || ! self::whole( $row['p'] ) || $row['p'] < 1 || ! self::whole( $row['at'] ) || ! is_array( $row['f'] ) || ! array_is_list( $row['f'] ) || array() === $row['f'] || count( $row['f'] ) > self::FINDINGS ) {
			return false;
		}

		foreach ( $row['f'] as $finding ) {
			if ( null === Finding::from_array( $finding ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether a value is null or a bounded plain structure: arrays of scalars and arrays, at most DEPTH_MAX deep, LEVEL_MAX entries a level, NODES_MAX in all, no string longer
	 * than STRING_MAX bytes. The observations are written by this product only; the bound is what lets the reader trust the size of what it decodes.
	 *
	 * @param mixed $value The value.
	 */
	private static function bounded( mixed $value ): bool {
		if ( null === $value ) {
			return true;
		}

		$nodes = 0;

		return is_array( $value ) && self::walk( $value, 1, $nodes );
	}

	/**
	 * Walks a structure and counts what it holds.
	 *
	 * @param array<array-key, mixed> $value The array.
	 * @param int                     $depth The depth of the array.
	 * @param int                     $nodes The nodes counted so far (updated).
	 */
	private static function walk( array $value, int $depth, int &$nodes ): bool {
		if ( $depth > self::DEPTH_MAX || count( $value ) > self::LEVEL_MAX ) {
			return false;
		}

		foreach ( $value as $key => $item ) {
			++$nodes;

			if ( $nodes > self::NODES_MAX || ( is_string( $key ) && strlen( $key ) > 64 ) ) {
				return false;
			}

			if ( is_array( $item ) ) {
				if ( ! self::walk( $item, $depth + 1, $nodes ) ) {
					return false;
				}

				continue;
			}

			if ( ! is_scalar( $item ) && null !== $item ) {
				return false;
			}

			if ( is_float( $item ) || ( is_string( $item ) && strlen( $item ) > self::STRING_MAX ) ) {
				return false;
			}
		}

		return true;
	}
}
