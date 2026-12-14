<?php
/**
 * The declared schema of the daily rank series table.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analytics\RankTracker;

use InvalidArgumentException;
use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Infrastructure\WordPress\Redirects\TableSpec;
use wpdb;

/**
 * The table of the rank tracker: one row per tracked keyword and calendar day (UTC) with the average position, the clicks and the impressions Search Console reported for that keyword on that day. The name is the
 * site's own table prefix (wpdb::$prefix, the blog prefix of the current site on a network) and the registered suffix (OwnedData::TABLE_RANK_SERIES). The keyword id is the id of the watchlist item (ids only grow and are
 * never reused), so a row never points at another keyword than the one it was read for.
 *
 * Why these columns: the primary key (keyword_id, day_on) is the one place a day of a keyword can be, and also makes the write an upsert; the index on day_on serves the retention (drop what is older than the 16 months
 * Search Console keeps). No column holds a user, an address, an IP or a query text: the query lives in the watchlist, the table holds numbers and dates only. A day without a row means "no data" for that day.
 *
 * The schema version is of this table alone (SeriesInstaller keeps its own marker, OwnedData::OPTION_RANK_SERIES_SCHEMA_VERSION): the redirect and 404 tables, their version and their installer are not touched.
 */
final class SeriesTable {

	/**
	 * The version of this declaration, recorded after a verified install.
	 */
	public const SCHEMA_VERSION = 1;

	/**
	 * The full table name of a site.
	 *
	 * @param wpdb $db Database object whose prefix names the site.
	 * @throws InvalidArgumentException When the prefix or the resulting name cannot be a table name.
	 */
	public static function name( wpdb $db ): string {
		$name = $db->prefix . OwnedData::TABLE_RANK_SERIES;

		TableSpec::identifier( $name, 64 );

		return $name;
	}

	/**
	 * The declared schema.
	 *
	 * @throws InvalidArgumentException When the declaration is not one the builder accepts (never for the fixed one below).
	 */
	public static function spec(): TableSpec {
		return ( new TableSpec( OwnedData::TABLE_RANK_SERIES ) )
			->column( 'keyword_id', 'BIGINT UNSIGNED' )
			->column( 'day_on', 'DATE' )
			->column( 'avg_position', 'DOUBLE' )
			->column( 'clicks', 'INT UNSIGNED', false, '0' )
			->column( 'impressions', 'INT UNSIGNED', false, '0' )
			->primary( 'keyword_id', 'day_on' )
			->key( 'day_on', 'day_on' );
	}
}
