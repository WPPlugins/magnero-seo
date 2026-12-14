<?php
/**
 * The redirect and 404 table catalog: names per site and the declared schema.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Redirects;

use InvalidArgumentException;
use wpdb;

/**
 * The two custom tables of the redirect and 404 modules and the schema version that describes them.
 *
 * Table names are the site's own table prefix (wpdb::$prefix, which is the blog prefix of the current site on
 * a multisite network) plus the product name: "{prefix}magneroseo_redirects" and "{prefix}magneroseo_404". Nothing is
 * stored under a hard coded "wp_".
 *
 * Both table names (as register entries, without the site's table prefix) and the version marker option are in the
 * data register (Domain\OwnedData::TABLE_REDIRECTS, TABLE_NOT_FOUND and OPTION_REDIRECT_SCHEMA_VERSION). The
 * activation hook and the admin version check of Bootstrap create, repair and verify the tables with the schema
 * installer, and the uninstaller drops them by exact name, and only when the site owner opted in. This class stays
 * the catalog of the declared schema: it assembles the names from NAME_PREFIX and a suffix instead of repeating
 * whole literals, and the unit tests of the register compare every suffix and the marker name with the register
 * entries, so the two cannot drift apart.
 *
 * Personal data is out of the schema by design: no IP address, no cookie value, no user agent and no user id
 * column exists. The 404 table keeps a normalized path with its hash, an aggregate counter, two timestamps and
 * at most the host of the referrer.
 *
 * Match types, query modes, status codes and the length rules are stored as plain values; the database neither
 * enforces "exact/contains/starts_with/ends_with/regex", "exact/ignore/ignore_and_pass/ignore_except_utm" nor
 * "301/302/307/308/410" (no CHECK constraint, which MySQL and MariaDB handle differently), the domain layer that
 * writes the rows does (Domain\Redirects\RuleCodec reads and writes them as MatchRule values).
 *
 * The three columns of version 2 sit at the end of the declaration, so that a fresh install and an upgraded table have
 * the same column order: source_query (the configured raw query of the rule, empty by default), query_mode (a query mode
 * word, "exact" by default) and ignore_case (0 or 1, 0 by default). Their defaults are the conservative reading of a
 * version 1 row, an exact rule with no configured query that compares the case of the path. They are not indexed: the
 * identity of a rule is its source_hash, which RuleCodec computes (the legacy hash of the source for such a default rule,
 * a version-tagged hash of the whole configuration otherwise), and the existing unique index over source_hash and
 * match_type stays the arbiter of "one rule per identity".
 */
final class Tables {

	/**
	 * The schema version this catalog describes, and what a verified install records.
	 *
	 * Version 1 was the first declaration (exact rules). Version 2 adds three columns to the redirect table, and nothing
	 * else: source_query, query_mode and ignore_case (the match configuration that Domain\Redirects\RuleCodec stores).
	 * Every existing column, the index names and definitions and the 404 table are what they were. The upgrade is the
	 * installer's ordinary repair (a missing column is added with its declared default): no index is rewritten and no row is
	 * rehashed, so a version 1 row keeps its id, source, source_hash, target, status, schedule, counters and timestamps and
	 * reads as an exact, case-sensitive rule with no configured query.
	 */
	public const SCHEMA_VERSION = 2;

	/**
	 * Start of every table and option name of the product.
	 */
	public const NAME_PREFIX = 'magneroseo_';

	/**
	 * Key of the redirect rule table (in names() and specs()); its table name ends in "redirects".
	 */
	public const REDIRECTS = 'redirects';

	/**
	 * Key of the bounded 404 table; its table name ends in "404". The key is a word on purpose: a numeric string
	 * such as "404" becomes an integer array key in PHP.
	 */
	public const NOT_FOUND = 'not_found';

	/**
	 * What follows the product prefix in the table name, by key.
	 */
	private const SUFFIXES = array(
		self::REDIRECTS => 'redirects',
		self::NOT_FOUND => '404',
	);

	/**
	 * The longest URL-ish text a row keeps (source, target, URI); the writers truncate or refuse longer values.
	 */
	public const URL_LENGTH = 2048;

	/**
	 * The name of the non-autoloaded option that records the verified schema version of the site.
	 */
	public static function marker_option(): string {
		return self::NAME_PREFIX . 'redirect_schema_version';
	}

	/**
	 * Full table names of a site by key.
	 *
	 * @param wpdb $db Database object whose prefix names the site (the global $wpdb for the current site).
	 * @return array<string, string>
	 * @throws InvalidArgumentException When the prefix or a resulting name cannot be a table name.
	 */
	public static function names( wpdb $db ): array {
		return self::names_for_prefix( $db->prefix );
	}

	/**
	 * Full table names of the site that owns a table prefix, by key: the same construction and the same identifier
	 * validation as names(), for a caller that knows the prefix of a site but is not (or not yet) in that site's context.
	 * Only the two names of this catalog are ever built; nothing is matched or listed from the database.
	 *
	 * @param string $prefix The table prefix of the site (wpdb::get_blog_prefix() of the site, which is wpdb::$prefix while that site is current).
	 * @return array<string, string>
	 * @throws InvalidArgumentException When the prefix or a resulting name cannot be a table name.
	 */
	public static function names_for_prefix( string $prefix ): array {
		$names = array();

		foreach ( self::SUFFIXES as $key => $suffix ) {
			$name = $prefix . self::NAME_PREFIX . $suffix;

			TableSpec::identifier( $name, 64 );

			$names[ $key ] = $name;
		}

		return $names;
	}

	/**
	 * The declared schema by key.
	 *
	 * Indexes, and why each exists: the redirect hash lookup is an equality on (source_hash, match_type), which the
	 * unique index also makes the arbiter of "one rule per normalized source and match type"; the full
	 * non-exact rule set is read as "enabled, by match type", which the second index serves; the 404 counter is an
	 * upsert on the unique hash and its TTL and capacity cleanup walk the rows by last_seen_at. Every key part is a
	 * whole column (a 64 byte hash, a short word, an integer or a datetime), so no index carries a prefix length,
	 * and the URL-sized columns are not indexed at all: they are compared after the hash found the row. No index
	 * is a left prefix of another one.
	 *
	 * @return array<string, TableSpec>
	 */
	public static function specs(): array {
		$redirects = ( new TableSpec( self::NAME_PREFIX . self::SUFFIXES[ self::REDIRECTS ] ) )
			->column( 'id', 'BIGINT UNSIGNED', false, null, true )
			->column( 'match_type', 'VARCHAR(16)', false, 'exact', false, true )
			->column( 'source', 'VARCHAR(' . self::URL_LENGTH . ')' )
			->column( 'source_hash', 'CHAR(64)', false, null, false, true )
			->column( 'target', 'VARCHAR(' . self::URL_LENGTH . ')', false, '' )
			->column( 'status_code', 'SMALLINT UNSIGNED', false, '301' )
			->column( 'enabled', 'TINYINT UNSIGNED', false, '1' )
			->column( 'starts_at', 'DATETIME', true )
			->column( 'ends_at', 'DATETIME', true )
			->column( 'hits', 'BIGINT UNSIGNED', false, '0' )
			->column( 'last_hit_at', 'DATETIME', true )
			->column( 'created_at', 'DATETIME' )
			->column( 'updated_at', 'DATETIME' )
			->column( 'source_query', 'VARCHAR(' . self::URL_LENGTH . ')', false, '' )
			->column( 'query_mode', 'VARCHAR(24)', false, 'exact' )
			->column( 'ignore_case', 'TINYINT UNSIGNED', false, '0' )
			->primary( 'id' )
			->unique( 'source_match', 'source_hash', 'match_type' )
			->key( 'enabled_match', 'enabled', 'match_type' );

		$not_found = ( new TableSpec( self::NAME_PREFIX . self::SUFFIXES[ self::NOT_FOUND ] ) )
			->column( 'id', 'BIGINT UNSIGNED', false, null, true )
			->column( 'uri_hash', 'CHAR(64)', false, null, false, true )
			->column( 'uri', 'VARCHAR(' . self::URL_LENGTH . ')' )
			->column( 'hits', 'BIGINT UNSIGNED', false, '1' )
			->column( 'first_seen_at', 'DATETIME' )
			->column( 'last_seen_at', 'DATETIME' )
			->column( 'referrer_host', 'VARCHAR(255)', true )
			->primary( 'id' )
			->unique( 'uri_hash', 'uri_hash' )
			->key( 'last_seen', 'last_seen_at' );

		return array(
			self::REDIRECTS => $redirects,
			self::NOT_FOUND => $not_found,
		);
	}
}
