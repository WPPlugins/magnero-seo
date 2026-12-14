<?php
/**
 * Reads what All in One SEO stored, without touching the plugin.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\Portability\AioseoConverter;
use MagneroSEO\Domain\Portability\Capacity;
use MagneroSEO\Domain\Portability\Provider;
use MagneroSEO\Domain\Portability\RedirectConverter;
use MagneroSEO\Domain\Portability\SourceFacts;

/**
 * The places, all by exact name and never through the models of the plugin (a model loads and may rewrite the very row it reads: the older keyword column
 * is moved to the new columns when a row is loaded, a statement that writes). The reader selects the FIXED columns (AioseoConverter::POST_COLUMNS and
 * TERM_COLUMNS, the ones that exist in the table of the site) of "<prefix>aioseo_posts" and "<prefix>aioseo_terms" by the key column "post_id" / "term_id",
 * the older copies in post meta and term meta (AioseoConverter::MIRROR_KEYS), the settings in the options "aioseo_options" and "aioseo_options_dynamic" (JSON
 * texts, decoded to arrays) and the redirects in "<prefix>aioseo_redirects" (columns id, source_url, target_url, type, query_param, custom_rules, regex,
 * ignore_slash, ignore_case, enabled; read by keyset on id).
 *
 * The facts of an object are "~has_row" (a table row exists, so the table is the one authority, see AioseoConverter), "row.<column>" for the columns and the
 * keys of the copies. An object with neither a row nor a copy has no facts. A second row for the same ID is reported (the facts get "~dup") and the object is
 * refused by the importer, because it is not known which row is the real one.
 */
final class AioseoReader implements SourceReader {

	private const POSTS     = 'aioseo_posts';
	private const TERMS     = 'aioseo_terms';
	private const REDIRECTS = 'aioseo_redirects';
	private const OPTIONS   = 'aioseo_options';
	private const DYNAMIC   = 'aioseo_options_dynamic';

	private const REDIRECT_COLUMNS = array( 'id', 'source_url', 'target_url', 'type', 'query_param', 'custom_rules', 'regex', 'ignore_slash', 'ignore_case', 'enabled' );

	/**
	 * The JSON columns of a row.
	 */
	private const JSON_COLUMNS = array( 'row.additional_keywords', 'row.keyphrases', 'row.schema' );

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
		return Provider::AIOSEO;
	}

	/**
	 * What All in One SEO has on this site.
	 *
	 * @return array{posts: bool, terms: bool, settings: bool, redirects: bool}
	 */
	public function detect(): array {
		$mirror = array( '_aioseo_title', '_aioseo_description', '_aioseop_title', '_aioseop_description' );

		return array(
			'posts'     => $this->db->any_row( self::POSTS ) || $this->db->any_meta( 'post', $mirror ),
			'terms'     => $this->db->any_row( self::TERMS ) || $this->db->any_meta( 'term', array( '_aioseo_title', '_aioseo_description' ) ),
			'settings'  => SourceDb::OPTION_ABSENT !== $this->db->option( self::OPTIONS, 1 )['state'],
			'redirects' => $this->db->any_row( self::REDIRECTS ),
		);
	}

	/**
	 * The plugin has no site name variable of its own.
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
		return $this->facts( 'post', self::POSTS, 'post_id', AioseoConverter::POST_COLUMNS, $ids );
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
		return $this->facts( 'term', self::TERMS, 'term_id', AioseoConverter::TERM_COLUMNS, $ids );
	}

	/**
	 * The decoded settings options.
	 *
	 * @return array{status: string, source: array<string, mixed>}
	 */
	public function settings(): array {
		$options = $this->json_option( self::OPTIONS );

		if ( 'ok' !== $options['status'] ) {
			return array(
				'status' => $options['status'],
				'source' => array(),
			);
		}

		$dynamic = $this->json_option( self::DYNAMIC );

		return array(
			'status' => 'ok',
			'source' => array(
				'options' => is_array( $options['value'] ) ? $options['value'] : array(),
				'dynamic' => 'ok' === $dynamic['status'] && is_array( $dynamic['value'] ) ? $dynamic['value'] : array(),
			),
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
		$empty = array(
			'records' => array(),
			'next'    => null,
			'skipped' => 0,
			'large'   => 0,
		);

		$state = $this->db->table_state( self::REDIRECTS );

		if ( SourceDb::TABLE_ABSENT === $state ) {
			return array( 'status' => 'absent' ) + $empty;
		}

		$have = SourceDb::TABLE_PRESENT === $state ? $this->db->columns( self::REDIRECTS, self::REDIRECT_COLUMNS ) : null;

		// A table that the database could not be asked about, or whose columns could not be listed, is unreadable: never "there are no redirects".
		if ( null === $have ) {
			return array( 'status' => 'unreadable' ) + $empty;
		}

		if ( array() !== array_diff( self::REDIRECT_COLUMNS, $have ) ) {
			return array( 'status' => 'schema' ) + $empty;
		}

		$limit = max( 1, min( Capacity::READ_PAGE, $limit ) );
		$rows  = $this->db->page( self::REDIRECTS, 'id', self::REDIRECT_COLUMNS, $after, $limit );

		if ( null === $rows ) {
			return array( 'status' => 'unreadable' ) + $empty;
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

			$rules = $row['custom_rules'] ?? null;

			// Extra conditions of a rule (who is logged in, which device, ...) have no equivalent: the rule is not imported, never imported without them.
			if ( is_string( $rules ) && '' !== trim( $rules ) && '[]' !== trim( $rules ) && '{}' !== trim( $rules ) && 'null' !== trim( $rules ) ) {
				++$skipped;

				continue;
			}

			$record = RedirectConverter::aioseo( $row, $home_host );

			if ( null === $record ) {
				++$skipped;

				continue;
			}

			$record['row'] = $last;
			$records[]     = $record;
		}

		return array(
			'status'  => 'ok',
			'records' => $records,
			'next'    => count( $rows ) >= $limit && null !== $last ? $last : null,
			'skipped' => $skipped,
			'large'   => $large,
		);
	}

	/**
	 * The facts of up to one page of objects: the table row (the authority when it exists) and the copies in meta.
	 *
	 * The table decides first, and what could not be read is never read as "no row":
	 *
	 *  - the table is there and was read: an object with a row has the facts of the row, an object without a row may have the older copy (the mirror), which the
	 *    converter reads only because the table has NO row for the object;
	 *  - the table is absent (the database answered): the objects can only have the copies;
	 *  - the table could not be asked about, its columns could not be listed, it has no key column this build knows, or the read of an object failed: every object
	 *    (or that object) has only "~err". The copy is NEVER read to stand in for a table that was not read, and no plan is made from it;
	 *  - a cell over the bound of the read (a column named in "~big") or an object with more rows than the bound ("~overflow") refuses the object as a whole.
	 *
	 * @param string             $type    Object type: post or term.
	 * @param string             $suffix  The literal part of the table name.
	 * @param string             $key     The key column.
	 * @param array<int, string> $columns The fixed columns of the table that may be read.
	 * @param array<int, int>    $ids     The object IDs.
	 * @return array<int, SourceFacts>
	 *
	 * @phpstan-param list<string> $columns
	 * @phpstan-param list<int>    $ids
	 */
	private function facts( string $type, string $suffix, string $key, array $columns, array $ids ): array {
		$state  = $this->db->table_state( $suffix );
		$rows   = array();
		$failed = SourceDb::TABLE_ERROR === $state;

		if ( SourceDb::TABLE_PRESENT === $state ) {
			$have = $this->db->columns( $suffix, $columns );

			if ( null === $have || ! in_array( $key, $have, true ) ) {
				$failed = true;
			} else {
				$rows = $this->db->rows( $suffix, $key, $have, $ids );
			}
		}

		if ( $failed ) {
			$out = array();

			foreach ( array_values( array_unique( array_map( 'intval', $ids ) ) ) as $id ) {
				$out[ $id ] = new SourceFacts( array( '~err' => true ) );
			}

			return $out;
		}

		$mirror = $this->db->meta( $type, $ids, AioseoConverter::MIRROR_KEYS );
		$out    = array();

		foreach ( array_values( array_unique( array_merge( array_keys( $rows ), array_keys( $mirror ) ) ) ) as $id ) {
			$values = FactBuilder::meta( $mirror[ $id ] ?? array() );

			if ( isset( $rows[ $id ] ) ) {
				$values['~has_row'] = true;

				foreach ( $rows[ $id ] as $column => $value ) {
					if ( '~rows' === $column ) {
						$values['~dup'] = array_merge( is_array( $values['~dup'] ?? null ) ? $values['~dup'] : array(), array( 'rows' ) );

						continue;
					}

					if ( '~err' === $column ) {
						$values['~err'] = true;

						continue;
					}

					if ( '~overflow' === $column ) {
						$values['~overflow'] = true;

						continue;
					}

					if ( '~big' === $column ) {
						$named = array();

						foreach ( is_array( $value ) ? $value : array() as $name ) {
							$named[] = 'row.' . (string) $name;
						}

						$values['~big'] = array_values( array_unique( array_merge( is_array( $values['~big'] ?? null ) ? $values['~big'] : array(), $named ) ) );

						continue;
					}

					if ( $column === $key ) {
						continue;
					}

					$cell = null === $value ? null : (string) $value;

					if ( null !== $cell && in_array( 'row.' . $column, self::JSON_COLUMNS, true ) ) {
						$decoded = SafeData::json( $cell );

						if ( ! $decoded['ok'] ) {
							$values['~bad'] = array_merge( is_array( $values['~bad'] ?? null ) ? $values['~bad'] : array(), array( 'row.' . $column ) );

							continue;
						}

						$values[ 'row.' . $column ] = $decoded['value'];

						continue;
					}

					$values[ 'row.' . $column ] = $cell;
				}
			} else {
				$values['~has_row'] = false;
			}

			$out[ (int) $id ] = new SourceFacts( $values );
		}

		return $out;
	}

	/**
	 * A JSON option decoded to arrays.
	 *
	 * @param string $name The exact option name.
	 * @return array{status: string, value: mixed}
	 */
	private function json_option( string $name ): array {
		$read = $this->db->option( $name );

		if ( SourceDb::OPTION_ABSENT === $read['state'] ) {
			return array(
				'status' => 'absent',
				'value'  => null,
			);
		}

		if ( SourceDb::OPTION_LARGE === $read['state'] ) {
			return array(
				'status' => 'large',
				'value'  => null,
			);
		}

		// A database that failed is not an option that is absent: it is unreadable.
		if ( SourceDb::OPTION_OK !== $read['state'] ) {
			return array(
				'status' => 'unreadable',
				'value'  => null,
			);
		}

		$decoded = SafeData::json( (string) $read['raw'] );

		return array(
			'status' => $decoded['ok'] ? 'ok' : 'unreadable',
			'value'  => $decoded['value'],
		);
	}
}
