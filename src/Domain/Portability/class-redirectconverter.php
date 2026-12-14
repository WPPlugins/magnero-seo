<?php
/**
 * The redirect rules of the four sources, converted to rules of the redirect domain of Magnero SEO.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Portability;

use InvalidArgumentException;
use MagneroSEO\Domain\Redirects\MatchRule;
use MagneroSEO\Domain\Redirects\Rule;

/**
 * Two steps, both pure. First a record of a source (a row of an option, of a table, or a post of the type "seopress_404", as a reader found it) is made
 * into a NORMALISED record: the provider, an identifier, the kind of match, the pattern, the target, the status, the flags and the way the source treats the
 * query string. Then convert() judges the normalised record with the rules of Magnero SEO (MatchRule, Rule) and answers the rules that may be added, each with
 * its notes, and the losses of the record. Nothing is ever labelled exact: a rule that is converted carries the notes that say how it differs.
 *
 * What is converted, and how:
 *  - STATUS: 301, 302, 307, 308 and 410 only. Every other status (451, 404, ...) is NOT imported and reported; it is never turned into a 301.
 *  - TARGET: a 410 has none (a target of the source is dropped, it means nothing); every other status needs one: an empty or invalid target is reported and the
 *    rule is not imported, and no "/" is ever invented. A target without a leading slash is read as a path of the site (reported); a target on another host is
 *    kept as an absolute address.
 *  - SOURCE: an absolute address of this site is made a path; another host, a fragment, or a path the rule domain refuses (after the characters outside ASCII
 *    are written as percent escapes) is not imported. Plain matching in the source ignores a trailing slash: it is imported as TWO exact rules (the path
 *    with and the path without the trailing slash), each its own rule with its own identity (and its own rollback), reported; nothing is widened.
 *  - COMPARISONS: exact and plain become exact rules; regular expressions are imported only when the rule domain accepts the pattern as written (PCRE,
 *    printable ASCII, at most 512 bytes, the match limit), with a note that the source may match it against another form of the path; "contains", "start"
 *    and "end" are NOT imported (no equivalence was proven with the sources) and reported.
 *  - QUERY STRING: the source's way is mapped to the nearest mode and reported: ignore (the query is dropped) is "ignore", pass (the query is carried
 *    on) is "ignore_and_pass", exact is "exact" with the query of the source; "utm" is NOT the mode "ignore_except_utm" (the two select different
 *    parameters) and is not imported; a source that says nothing is imported as "exact" without a configured query, which matches the requests that
 *    carry no query only. An empty configured query of "exact" means "no query" in Magnero SEO, where a source may mean "any query": reported.
 *  - ENABLED: a rule that is switched off in the source is imported switched off (reported). Hit counters, schedules and the cache of a source are not
 *    imported.
 *
 * ORDER: the sources try their rules in orders of their own (Rank Math: by the time of the last update, newest first); Magnero SEO decides by match type,
 * then by length of the source, then by the order of the rules. Rules that overlap may therefore answer differently: the preview says so once.
 */
final class RedirectConverter {

	public const PLAIN    = 'plain';
	public const EXACT    = 'exact';
	public const REGEX    = 'regex';
	public const CONTAINS = 'contains';
	public const START    = 'start';
	public const END      = 'end';

	public const QUERY_NONE   = 'none';
	public const QUERY_IGNORE = 'ignore';
	public const QUERY_PASS   = 'pass';
	public const QUERY_UTM    = 'utm';
	public const QUERY_EXACT  = 'exact';

	/**
	 * A normalised record of a Yoast Premium redirect (an entry of the option; the older options are the same entries, read by the legacy reader).
	 *
	 * @param array<array-key, mixed> $row       The entry: origin, url, type, format.
	 * @param string                  $home_host The host of this site.
	 * @param bool                    $legacy    Whether it came from an older option.
	 * @return array<string, mixed>|null Null when the entry is not an entry.
	 */
	public static function yoast( array $row, string $home_host, bool $legacy ): ?array {
		$origin = $row['origin'] ?? null;
		$target = $row['url'] ?? ( $row['target'] ?? null );
		$type   = $row['type'] ?? null;
		$format = $row['format'] ?? self::PLAIN;

		if ( ! is_string( $origin ) || ! is_string( $target ) || ! ( is_int( $type ) || ( is_string( $type ) && ctype_digit( $type ) ) ) ) {
			return null;
		}

		$regex = 'regex' === $format;

		return array(
			'provider'    => Provider::YOAST,
			'id'          => Loss::safe( substr( $origin, 0, 40 ) ),
			'kind'        => $regex ? self::REGEX : self::PLAIN,
			'pattern'     => $origin,
			'target'      => $target,
			'status'      => (int) $type,
			'enabled'     => true,
			'ignore_case' => false,
			'slash'       => ! $regex,
			'query'       => self::QUERY_NONE,
			'legacy'      => $legacy,
			'home_host'   => $home_host,
		);
	}

	/**
	 * The normalised records of a Rank Math redirection (one row has one or more sources; each source is a rule of its own).
	 *
	 * @param array<array-key, mixed> $row       The row: id, sources (a list of {pattern, comparison, ignore}), url_to, header_code, status.
	 * @param string                  $home_host The host of this site.
	 * @return list<array<string, mixed>>
	 */
	public static function rankmath( array $row, string $home_host ): array {
		$sources = $row['sources'] ?? null;
		$target  = $row['url_to'] ?? '';
		$status  = $row['header_code'] ?? null;
		$records = array();

		if ( ! is_array( $sources ) || ! is_string( $target ) || ! ( is_int( $status ) || ( is_string( $status ) && ctype_digit( $status ) ) ) ) {
			return array();
		}

		foreach ( $sources as $index => $source ) {
			if ( ! is_array( $source ) || ! isset( $source['pattern'], $source['comparison'] ) || ! is_string( $source['pattern'] ) || ! is_string( $source['comparison'] ) ) {
				continue;
			}

			$kind = $source['comparison'];

			$records[] = array(
				'provider'    => Provider::RANKMATH,
				'id'          => Loss::safe( (string) ( $row['id'] ?? '' ) . '.' . (string) $index ),
				'kind'        => $kind,
				'pattern'     => $source['pattern'],
				'target'      => $target,
				'status'      => (int) $status,
				'enabled'     => 'active' === ( $row['status'] ?? '' ),
				'ignore_case' => 'case' === ( $source['ignore'] ?? '' ),
				'slash'       => self::EXACT === $kind,
				'query'       => self::QUERY_PASS,
				'legacy'      => false,
				'home_host'   => $home_host,
			);
		}

		return $records;
	}

	/**
	 * A normalised record of a SEOPress redirect (a post of the type "seopress_404": its title is the source).
	 *
	 * @param array<array-key, mixed> $row       The post: id, title, status, and the values of the meta keys enabled, regex, type, value, param (as texts).
	 * @param string                  $home_host The host of this site.
	 * @return array<string, mixed>|null Null when the post is not usable.
	 */
	public static function seopress( array $row, string $home_host ): ?array {
		$title  = $row['title'] ?? null;
		$target = $row['value'] ?? '';
		$type   = $row['type'] ?? null;

		if ( ! is_string( $title ) || ! is_string( $target ) || ! ( is_int( $type ) || ( is_string( $type ) && ctype_digit( $type ) ) ) ) {
			return null;
		}

		$param = $row['param'] ?? 'exact_match';
		$mode  = match ( $param ) {
			'without_param' => self::QUERY_IGNORE,
			'with_ignored_param' => self::QUERY_PASS,
			default => self::QUERY_EXACT,
		};
		$regex = 'yes' === ( $row['regex'] ?? '' );

		return array(
			'provider'    => Provider::SEOPRESS,
			'id'          => Loss::safe( (string) ( $row['id'] ?? '' ) ),
			'kind'        => $regex ? self::REGEX : self::EXACT,
			'pattern'     => $title,
			'target'      => $target,
			'status'      => (int) $type,
			'enabled'     => 'yes' === ( $row['enabled'] ?? '' ) && 'publish' === ( $row['status'] ?? 'publish' ),
			'ignore_case' => false,
			'slash'       => ! $regex,
			'query'       => $mode,
			'legacy'      => false,
			'home_host'   => $home_host,
		);
	}

	/**
	 * A normalised record of an All in One SEO redirect (a row of the table "aioseo_redirects").
	 *
	 * @param array<array-key, mixed> $row       The row: id, source_url, target_url, type, query_param, regex, ignore_slash, ignore_case, enabled.
	 * @param string                  $home_host The host of this site.
	 * @return array<string, mixed>|null Null when the row is not usable.
	 */
	public static function aioseo( array $row, string $home_host ): ?array {
		$source = $row['source_url'] ?? null;
		$target = $row['target_url'] ?? '';
		$type   = $row['type'] ?? null;

		if ( ! is_string( $source ) || ! is_string( $target ) || ! ( is_int( $type ) || ( is_string( $type ) && ctype_digit( $type ) ) ) ) {
			return null;
		}

		$regex = in_array( $row['regex'] ?? 0, array( 1, '1', true ), true );
		$param = $row['query_param'] ?? 'ignore';
		$mode  = match ( $param ) {
			'ignore' => self::QUERY_IGNORE,
			'pass' => self::QUERY_PASS,
			'utm' => self::QUERY_UTM,
			'exact' => self::QUERY_EXACT,
			default => self::QUERY_NONE,
		};

		return array(
			'provider'    => Provider::AIOSEO,
			'id'          => Loss::safe( (string) ( $row['id'] ?? '' ) ),
			'kind'        => $regex ? self::REGEX : self::EXACT,
			'pattern'     => $source,
			'target'      => $target,
			'status'      => (int) $type,
			'enabled'     => in_array( $row['enabled'] ?? 1, array( 1, '1', true ), true ),
			'ignore_case' => in_array( $row['ignore_case'] ?? 1, array( 1, '1', true ), true ),
			'slash'       => ! $regex && in_array( $row['ignore_slash'] ?? 1, array( 1, '1', true ), true ),
			'query'       => $mode,
			'legacy'      => false,
			'home_host'   => $home_host,
		);
	}

	/**
	 * Judges a normalised record and answers the rules that may be added and the losses of the record.
	 *
	 * @param array<string, mixed> $record A normalised record.
	 * @return array{rules: list<array{definition: array<string, mixed>, losses: list<Loss>}>, losses: list<Loss>}
	 */
	public static function convert( array $record ): array {
		$losses = array();
		$status = (int) $record['status'];
		$kind   = (string) $record['kind'];

		if ( ! in_array( $status, Rule::STATUSES, true ) ) {
			return self::refused( Code::REDIRECT_STATUS, (string) $status );
		}

		if ( in_array( $kind, array( self::CONTAINS, self::START, self::END ), true ) ) {
			return self::refused( Code::REDIRECT_COMPARISON, $kind );
		}

		if ( self::QUERY_UTM === $record['query'] ) {
			return self::refused( Code::REDIRECT_QUERY, 'utm' );
		}

		$target = self::target( (string) $record['target'], $status, $losses );

		if ( null === $target ) {
			return array(
				'rules'  => array(),
				'losses' => $losses,
			);
		}

		if ( ! $record['enabled'] ) {
			$losses[] = new Loss( Code::REDIRECT_DISABLED );
		}

		if ( ! empty( $record['legacy'] ) ) {
			$losses[] = new Loss( Code::LEGACY_FORMAT, '', 'redirect' );
		}

		if ( self::REGEX === $kind ) {
			return self::regex( $record, $status, $target, $losses );
		}

		$parsed = self::source( (string) $record['pattern'], (string) $record['home_host'] );

		if ( null === $parsed ) {
			return self::refused( Code::REDIRECT_SOURCE, 'source' );
		}

		$mode = match ( $record['query'] ) {
			self::QUERY_IGNORE => MatchRule::QUERY_IGNORE,
			self::QUERY_PASS => MatchRule::QUERY_IGNORE_AND_PASS,
			default => MatchRule::QUERY_EXACT,
		};
		$query = $parsed['query'];

		if ( '' !== $query && in_array( $mode, array( MatchRule::QUERY_IGNORE, MatchRule::QUERY_IGNORE_AND_PASS ), true ) ) {
			return self::refused( Code::REDIRECT_QUERY, 'source_has_query' );
		}

		$losses[] = new Loss( Code::REDIRECT_QUERY, '', Loss::safe( 'mode:' . $mode ) );

		$paths = array( $parsed['path'] );

		if ( ! empty( $record['slash'] ) && '/' !== $parsed['path'] ) {
			$base  = rtrim( $parsed['path'], '/' );
			$paths = array( $base, $base . '/' );

			$losses[] = new Loss( Code::REDIRECT_SLASH, '', 'two_rules' );
		}

		$rules = array();

		foreach ( $paths as $path ) {
			$definition = array(
				'match_type'  => MatchRule::EXACT,
				'source'      => $path,
				'query'       => $query,
				'query_mode'  => $mode,
				'ignore_case' => (bool) $record['ignore_case'],
				'target'      => $target,
				'status'      => $status,
				'enabled'     => (bool) $record['enabled'],
				'starts_at'   => null,
				'ends_at'     => null,
			);

			$checked = self::validated( $definition );

			if ( null !== $checked ) {
				return $checked;
			}

			$rules[] = array(
				'definition' => $definition,
				'losses'     => $losses,
			);
		}

		return array(
			'rules'  => $rules,
			'losses' => array(),
		);
	}

	/**
	 * A regular expression rule: the pattern as written, only when the rule domain accepts it.
	 *
	 * @param array<string, mixed> $record The record.
	 * @param int                  $status The status.
	 * @param string               $target The target.
	 * @param array<int, Loss>     $losses The losses so far.
	 * @return array{rules: list<array{definition: array<string, mixed>, losses: list<Loss>}>, losses: list<Loss>}
	 *
	 * @phpstan-param list<Loss> $losses
	 */
	private static function regex( array $record, int $status, string $target, array $losses ): array {
		$mode = match ( $record['query'] ) {
			self::QUERY_IGNORE => MatchRule::QUERY_IGNORE,
			self::QUERY_PASS => MatchRule::QUERY_IGNORE_AND_PASS,
			default => MatchRule::QUERY_EXACT,
		};

		$definition = array(
			'match_type'  => MatchRule::REGEX,
			'source'      => (string) $record['pattern'],
			'query'       => '',
			'query_mode'  => $mode,
			'ignore_case' => (bool) $record['ignore_case'],
			'target'      => $target,
			'status'      => $status,
			'enabled'     => (bool) $record['enabled'],
			'starts_at'   => null,
			'ends_at'     => null,
		);

		$checked = self::validated( $definition, true );

		if ( null !== $checked ) {
			return $checked;
		}

		$losses[] = new Loss( Code::REDIRECT_REGEX_NOTE );
		$losses[] = new Loss( Code::REDIRECT_QUERY, '', Loss::safe( 'mode:' . $mode ) );

		return array(
			'rules'  => array(
				array(
					'definition' => $definition,
					'losses'     => $losses,
				),
			),
			'losses' => array(),
		);
	}

	/**
	 * Judges a definition with the rule domain; null when it is accepted, else the refusal.
	 *
	 * @param array<string, mixed> $definition The definition.
	 * @param bool                 $regex      Whether the rule is a regular expression.
	 * @return array{rules: list<array{definition: array<string, mixed>, losses: list<Loss>}>, losses: list<Loss>}|null
	 */
	private static function validated( array $definition, bool $regex = false ): ?array {
		try {
			MatchRule::create( $definition['source'], $definition['target'], $definition['status'], $definition['match_type'], $definition['query'], $definition['query_mode'], $definition['enabled'], $definition['ignore_case'] );
		} catch ( InvalidArgumentException ) {
			if ( $regex ) {
				return self::refused( Code::REDIRECT_REGEX, 'pattern' );
			}

			try {
				Rule::create( '/x', $definition['target'], $definition['status'] );
			} catch ( InvalidArgumentException ) {
				return self::refused( Code::REDIRECT_TARGET, 'target' );
			}

			return self::refused( Code::REDIRECT_SOURCE, 'source' );
		}

		return null;
	}

	/**
	 * The target of a rule: empty for a 410, else a path of the site or an absolute address, with the notes of what was done to it.
	 *
	 * @param string           $target The target as stored.
	 * @param int              $status The status.
	 * @param array<int, Loss> $losses The losses, appended to.
	 * @return string|null The target, null when the rule cannot be imported (a loss was added).
	 *
	 * @phpstan-param list<Loss> $losses
	 */
	private static function target( string $target, int $status, array &$losses ): ?string {
		if ( Rule::GONE === $status ) {
			return '';
		}

		$target = trim( $target );

		if ( '' === $target ) {
			$losses[] = new Loss( Code::REDIRECT_TARGET, '', 'empty' );

			return null;
		}

		$encoded = self::encode( $target );

		if ( 1 !== preg_match( '#^https?://#i', $encoded ) && '/' !== $encoded[0] ) {
			$encoded  = '/' . $encoded;
			$losses[] = new Loss( Code::REDIRECT_RELATIVE );
		}

		try {
			Rule::create( '/x', $encoded, $status );
		} catch ( InvalidArgumentException ) {
			$losses[] = new Loss( Code::REDIRECT_TARGET, '', 'invalid' );

			return null;
		}

		return $encoded;
	}

	/**
	 * The path and the query of a source that is not a regular expression: an address of this site is made a path, a path gets its leading slash, the
	 * characters outside printable ASCII are written as percent escapes; null when the source is another host, has a fragment or is not a path.
	 *
	 * @param string $pattern   The source as stored.
	 * @param string $home_host The host of this site.
	 * @return array{path: string, query: string}|null
	 */
	private static function source( string $pattern, string $home_host ): ?array {
		$text = trim( $pattern );

		if ( '' === $text || str_contains( $text, '#' ) ) {
			return null;
		}

		if ( 1 === preg_match( '#^https?://#i', $text ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Domain stays WordPress-free.
			$parts = parse_url( $text );

			if ( ! is_array( $parts ) || ! isset( $parts['host'] ) || 0 !== strcasecmp( (string) $parts['host'], $home_host ) ) {
				return null;
			}

			$text = ( $parts['path'] ?? '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
		}

		$cut   = strpos( $text, '?' );
		$path  = false === $cut ? $text : substr( $text, 0, $cut );
		$query = false === $cut ? '' : substr( $text, $cut + 1 );
		$path  = '/' . ltrim( $path, '/' );
		$path  = self::encode( $path );
		$query = self::encode( $query );

		if ( null === Rule::normalize_source( $path ) ) {
			return null;
		}

		return array(
			'path'  => (string) Rule::normalize_source( $path ),
			'query' => $query,
		);
	}

	/**
	 * Writes every byte outside printable ASCII (a space, a control byte, a byte of a multi-byte character) as a percent escape.
	 *
	 * @param string $text The text.
	 */
	private static function encode( string $text ): string {
		$encoded = preg_replace_callback(
			'/[^\x21-\x7E]/',
			static fn ( array $found ): string => sprintf( '%%%02X', ord( $found[0] ) ),
			$text
		);

		return null === $encoded ? $text : $encoded;
	}

	/**
	 * A refusal of a record.
	 *
	 * @param string $code   A Code word of a loss.
	 * @param string $detail A short detail.
	 * @return array{rules: list<array{definition: array<string, mixed>, losses: list<Loss>}>, losses: list<Loss>}
	 */
	private static function refused( string $code, string $detail ): array {
		return array(
			'rules'  => array(),
			'losses' => array( new Loss( $code, '', Loss::safe( $detail ) ) ),
		);
	}
}
