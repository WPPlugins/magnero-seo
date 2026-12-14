<?php
/**
 * Reads what Rank Math stored, without touching the plugin.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\Portability\Capacity;
use MagneroSEO\Domain\Portability\Provider;
use MagneroSEO\Domain\Portability\RankMathConverter;
use MagneroSEO\Domain\Portability\RedirectConverter;
use MagneroSEO\Domain\Portability\SchemaConverter;
use MagneroSEO\Domain\Portability\SourceFacts;

/**
 * The places, all by exact name: the post meta and term meta "rank_math_*" (RankMathConverter::KEYS, and for posts the schema rows
 * "rank_math_schema_<Type>" of a fixed list of types); the settings in the option "rank-math-options-titles"; the redirects in the table
 * "<prefix>rank_math_redirections" (columns id, sources, url_to, header_code, status; read by keyset on id; the cache table and the hit counters are never
 * read). The robots, the advanced robots and the schema rows are serialized values: they are unserialized without classes. Nothing of Rank Math is
 * loaded, called or hooked, and nothing is written.
 */
final class RankMathReader implements SourceReader {

	private const TABLE   = 'rank_math_redirections';
	private const OPTION  = 'rank-math-options-titles';
	private const COLUMNS = array( 'id', 'sources', 'url_to', 'header_code', 'status' );

	/**
	 * The keys that hold a serialized value.
	 */
	private const SERIALIZED = array( 'rank_math_robots', 'rank_math_advanced_robots' );

	/**
	 * Creates the reader.
	 *
	 * @param SourceDb $db The bounded database reads.
	 */
	public function __construct( private readonly SourceDb $db ) {
	}

	/**
	 * The identifier of the source.
	 */
	public function provider(): string {
		return Provider::RANKMATH;
	}

	/**
	 * What Rank Math has on this site.
	 *
	 * @return array{posts: bool, terms: bool, settings: bool, redirects: bool}
	 */
	public function detect(): array {
		$keys = array( 'rank_math_title', 'rank_math_description', 'rank_math_robots', 'rank_math_focus_keyword', 'rank_math_canonical_url' );

		return array(
			'posts'     => $this->db->any_meta( 'post', $keys ),
			'terms'     => $this->db->any_meta( 'term', $keys ),
			'settings'  => SourceDb::OPTION_ABSENT !== $this->db->option( self::OPTION, 1 )['state'],
			'redirects' => $this->db->any_row( self::TABLE ),
		);
	}

	/**
	 * Rank Math has no site name of its own: its variable is the name of the site.
	 */
	public function site_name_overridden(): bool {
		return false;
	}

	/**
	 * The stored values of up to one page of posts.
	 *
	 * @param array<int, int> $ids The post IDs.
	 * @return array<int, SourceFacts>
	 *
	 * @phpstan-param list<int> $ids
	 */
	public function post_facts( array $ids ): array {
		$schema = SchemaConverter::rankmath_keys();
		$keys   = array_merge( RankMathConverter::KEYS, $schema );
		$out    = array();

		foreach ( $this->db->meta( 'post', $ids, $keys ) as $id => $rows ) {
			$values = FactBuilder::meta( $rows, array_merge( self::SERIALIZED, $schema ) );
			$values = FactBuilder::with_image( $values, 'rank_math_facebook_image', 'rank_math_facebook_image_id' );
			$values = FactBuilder::with_image( $values, 'rank_math_twitter_image', 'rank_math_twitter_image_id' );

			$out[ $id ] = new SourceFacts( $values );
		}

		return $out;
	}

	/**
	 * The stored values of up to one page of terms.
	 *
	 * @param string          $taxonomy The taxonomy (every term ID is globally unique, so it only names the page).
	 * @param array<int, int> $ids      The term IDs.
	 * @return array<int, SourceFacts>
	 *
	 * @phpstan-param list<int> $ids
	 */
	public function term_facts( string $taxonomy, array $ids ): array {
		$out = array();

		foreach ( $this->db->meta( 'term', $ids, RankMathConverter::KEYS ) as $id => $rows ) {
			$values = FactBuilder::meta( $rows, self::SERIALIZED );
			$values = FactBuilder::with_image( $values, 'rank_math_facebook_image', 'rank_math_facebook_image_id' );
			$values = FactBuilder::with_image( $values, 'rank_math_twitter_image', 'rank_math_twitter_image_id' );

			$out[ $id ] = new SourceFacts( $values );
		}

		return $out;
	}

	/**
	 * The decoded settings option.
	 *
	 * @return array{status: string, source: array<string, mixed>}
	 */
	public function settings(): array {
		$read = $this->db->option( self::OPTION );

		if ( SourceDb::OPTION_ABSENT === $read['state'] ) {
			return array(
				'status' => 'absent',
				'source' => array(),
			);
		}

		if ( SourceDb::OPTION_LARGE === $read['state'] ) {
			return array(
				'status' => 'large',
				'source' => array(),
			);
		}

		// A database that failed is not an option that is absent: it is unreadable.
		$decoded = SourceDb::OPTION_OK === $read['state'] ? SafeData::stored( (string) $read['raw'] ) : array(
			'ok'    => false,
			'value' => null,
		);

		if ( ! $decoded['ok'] || ! is_array( $decoded['value'] ) ) {
			return array(
				'status' => 'unreadable',
				'source' => array(),
			);
		}

		return array(
			'status' => 'ok',
			'source' => array( 'titles' => $decoded['value'] ),
		);
	}

	/**
	 * One page of redirect records, by keyset on the ID of the table.
	 *
	 * @param int    $after     The ID after which the page continues.
	 * @param int    $limit     How many rows at most.
	 * @param string $home_host The host of this site.
	 * @return array{status: string, records: list<array<string, mixed>>, next: int|null, skipped: int, large: int}
	 */
	public function redirects( int $after, int $limit, string $home_host ): array {
		$state = $this->db->table_state( self::TABLE );

		if ( SourceDb::TABLE_ABSENT === $state ) {
			return $this->answer( 'absent', array(), null, 0, 0 );
		}

		$have = SourceDb::TABLE_PRESENT === $state ? $this->db->columns( self::TABLE, self::COLUMNS ) : null;

		// A table the database could not be asked about, or whose columns could not be listed, is unreadable: never "no redirects".
		if ( null === $have ) {
			return $this->answer( 'unreadable', array(), null, 0, 0 );
		}

		if ( array() !== array_diff( self::COLUMNS, $have ) ) {
			return $this->answer( 'schema', array(), null, 0, 0 );
		}

		$limit = max( 1, min( Capacity::READ_PAGE, $limit ) );
		$rows  = $this->db->page( self::TABLE, 'id', self::COLUMNS, $after, $limit );

		if ( null === $rows ) {
			return $this->answer( 'unreadable', array(), null, 0, 0 );
		}

		$records = array();
		$skipped = 0;
		$large   = 0;
		$last    = null;

		foreach ( $rows as $row ) {
			$last = (int) $row['id'];

			// A cell over the bound was never sent: the rule is not imported (counted as too large), never imported from the cells that did arrive.
			if ( array() !== ( $row['~big'] ?? array() ) ) {
				++$skipped;
				++$large;

				continue;
			}

			$decoded = SafeData::stored( (string) ( $row['sources'] ?? '' ) );

			if ( ! $decoded['ok'] || ! is_array( $decoded['value'] ) || ! in_array( $row['status'] ?? '', array( 'active', 'inactive' ), true ) ) {
				++$skipped;

				continue;
			}

			$made = RedirectConverter::rankmath(
				array(
					'id'          => $row['id'],
					'sources'     => $decoded['value'],
					'url_to'      => (string) ( $row['url_to'] ?? '' ),
					'header_code' => $row['header_code'] ?? null,
					'status'      => $row['status'],
				),
				$home_host
			);

			if ( array() === $made ) {
				++$skipped;
			}

			foreach ( $made as $record ) {
				$record['row'] = $last;
				$records[]     = $record;
			}
		}

		return $this->answer( 'ok', $records, count( $rows ) >= $limit && null !== $last ? $last : null, $skipped, $large );
	}

	/**
	 * A page answer.
	 *
	 * @param string                     $status  The status.
	 * @param list<array<string, mixed>> $records The records.
	 * @param int|null                   $next    The next cursor.
	 * @param int                        $skipped Rows that are not imported.
	 * @param int                        $large   How many of those were over the bound of a cell.
	 * @return array{status: string, records: list<array<string, mixed>>, next: int|null, skipped: int, large: int}
	 */
	private function answer( string $status, array $records, ?int $next, int $skipped, int $large ): array {
		return array(
			'status'  => $status,
			'records' => $records,
			'next'    => $next,
			'skipped' => $skipped,
			'large'   => $large,
		);
	}
}
