<?php
/**
 * The redirect rules written as Apache or nginx text, only where the server can answer them exactly as the plugin does.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Redirects\Export;

use InvalidArgumentException;
use MagneroSEO\Domain\Redirects\MatchRule;
use MagneroSEO\Domain\Redirects\Rule;
use MagneroSEO\Domain\Redirects\Schedule;

/**
 * Turns stored rules into the text of a server configuration that a person reads and pastes by hand: Apache (mod_rewrite lines for the .htaccess of the
 * WordPress directory) or nginx (location blocks for the server block). Pure and deterministic: no WordPress function, no clock, no database, no file and no
 * server is touched, and the same rules in the same order always give the same bytes (the text holds no date and no site name).
 *
 * The promise is narrow. A rule is written only when a server can answer it exactly as the redirect output of the plugin does; every other rule is left
 * out and named with the reason, never approximated, so no file claims an equivalence it does not have:
 *  - disabled: the rule is switched off.
 *  - schedule: the rule has a start or an end; a server file has no clock.
 *  - regex and match_type: only exact rules are written (the contains, starts_with and ends_with types compare canonical bytes, which a server does not).
 *  - query: a rule with a configured query, the mode ignore_except_utm, and for nginx the mode exact (which matches only a request without a query).
 *    The modes written are ignore (the query is dropped), ignore_and_pass (the query is carried on) and, for Apache only, exact with no configured query
 *    (a condition on an empty query string). nginx cannot append a query to a target that has one of its own, so that combination is left out there.
 *  - source: the path is outside the home path of the site, or it holds a byte or an escape that a server reads differently (the server matches the path
 *    after percent-decoding): only letters, digits and "-_.~/,:@=&!()*+;" are written as they are, a percent escape only for a byte over 0x7E that makes
 *    valid UTF-8 (written as the UTF-8 character), and no empty segment ("//").
 *  - target: a root-relative target, or an absolute one of the host of the site (no port, no other host), in the same safe bytes; a "$" is never
 *    written, "%" and "#" only for nginx (mod_rewrite reads "%1" and escapes "#" in a substitution). The plugin may redirect to hosts of an allowlist; a
 *    file does not carry that list, so such a target is left out.
 *  - case: ignore_case together with a non-ASCII path (the plugin folds ASCII letters only).
 *  - loop and chain: the target leads back to a request already visited, or a chain is longer than ten answers (the first one included), looked for
 *    through the rules of this file only (the rules that were left out, and the rules of other parts, are not followed).
 *  - overlap: for nginx, a rule whose address is also taken by a rule with a lower id in a way nginx orders differently (the same exact address twice, or
 *    a case-insensitive rule that the plugin would have applied first); the rule with the lower id is the one written.
 *  - corrupt: a stored row that does not decode (added by the caller).
 *
 * What a written file is not: a server answers before WordPress, so it counts no hit, applies no allowlist of hosts and no chain audit of the plugin, and
 * keeps answering while the plugin is off. The header of the file says so. The caller never writes the text to a configuration file: it is offered as a
 * download and nothing else.
 *
 * @phpstan-type Entry array{id: int, source: string, fold: bool, mode: string, status: int, target: string, full: string, relative: string}
 */
final class ServerRules {

	public const APACHE = 'apache';
	public const NGINX  = 'nginx';

	/**
	 * The formats that can be written.
	 */
	public const FORMATS = array( self::APACHE, self::NGINX );

	/**
	 * The most rules one file is made of (and the most a caller hands in at once): a part is small enough to look for loops in.
	 */
	public const MAX_RULES = 1000;

	/**
	 * The most answers a chain may have, the first one included (the bound of the redirect output of the plugin).
	 */
	public const MAX_HOPS = 10;

	public const SKIP_DISABLED   = 'disabled';
	public const SKIP_SCHEDULE   = 'schedule';
	public const SKIP_REGEX      = 'regex';
	public const SKIP_MATCH_TYPE = 'match_type';
	public const SKIP_QUERY      = 'query';
	public const SKIP_SOURCE     = 'source';
	public const SKIP_TARGET     = 'target';
	public const SKIP_CASE       = 'case';
	public const SKIP_LOOP       = 'loop';
	public const SKIP_CHAIN      = 'chain';
	public const SKIP_OVERLAP    = 'overlap';
	public const SKIP_CORRUPT    = 'corrupt';

	/**
	 * The reasons a rule is left out, in the order the header lists them.
	 */
	public const REASONS = array( self::SKIP_DISABLED, self::SKIP_SCHEDULE, self::SKIP_REGEX, self::SKIP_MATCH_TYPE, self::SKIP_QUERY, self::SKIP_SOURCE, self::SKIP_TARGET, self::SKIP_CASE, self::SKIP_LOOP, self::SKIP_CHAIN, self::SKIP_OVERLAP, self::SKIP_CORRUPT );

	/**
	 * The bytes of a path that are written as they are: letters, digits and "-_.~/,:@=&!()*+;".
	 */
	private const PATH_BYTES = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_.~/,:@=&!()*+;';

	/**
	 * The bytes of a target that are written as they are: the path bytes and "?" (a query). "%" and "#" are added for nginx.
	 */
	private const TARGET_BYTES = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_.~/,:@=&!()*+;?';

	/**
	 * Writes the text of one part.
	 *
	 * @param array<int, array{id: int, rule: MatchRule, schedule: Schedule}> $stored     The rules of the part, in the order of their ids (the order the plugin tries them in), at most MAX_RULES.
	 * @param string                                                          $format     One of FORMATS.
	 * @param string                                                          $home_host  The host of the home URL of the site, without a port.
	 * @param string                                                          $home_path  The canonical path of the home URL: a leading and a trailing slash ("/" or "/blog/").
	 * @param int                                                             $after_id   The cursor the part starts after (only the rules with a higher id were read), 0 for the first part.
	 * @param int                                                             $next_after The cursor of the next part, 0 when no rule follows this part.
	 * @param array<int, int>                                                 $corrupt    The ids of stored rows that did not decode; they are left out as corrupt.
	 * @return array{format: string, content: string, exported: list<int>, skipped: list<array{id: int, reason: string}>, left_out: array<string, int>}
	 * @throws InvalidArgumentException When the format, the host, the home path, a cursor or the number of rules is not valid; the message is fixed.
	 *
	 * @phpstan-param list<int> $corrupt
	 */
	public static function build( array $stored, string $format, string $home_host, string $home_path, int $after_id = 0, int $next_after = 0, array $corrupt = array() ): array {
		if ( ! in_array( $format, self::FORMATS, true ) ) {
			throw new InvalidArgumentException( 'A server rule format is apache or nginx.' );
		}

		if ( '' === $home_host || strlen( $home_path ) < 1 || '/' !== $home_path[0] || '/' !== substr( $home_path, -1 ) || $after_id < 0 || $next_after < 0 || count( $stored ) > self::MAX_RULES ) {
			throw new InvalidArgumentException( 'A server rule part has a home host, a home path with a leading and a trailing slash, cursors from 0 and at most 1000 rules.' );
		}

		$entries = array();
		$skipped = array();

		foreach ( $stored as $item ) {
			$plan = self::plan( $item['id'], $item['rule'], $item['schedule'], $format, $home_host, $home_path );

			if ( null === $plan['entry'] ) {
				$skipped[] = array(
					'id'     => $item['id'],
					'reason' => $plan['reason'],
				);
				continue;
			}

			$entries[] = $plan['entry'];
		}

		foreach ( $corrupt as $id ) {
			$skipped[] = array(
				'id'     => $id,
				'reason' => self::SKIP_CORRUPT,
			);
		}

		$entries = self::without_loops( $entries, $home_host, $skipped );

		if ( self::NGINX === $format ) {
			$entries = self::without_overlaps( $entries, $skipped );
		}

		usort(
			$skipped,
			static fn ( array $first, array $second ): int => $first['id'] <=> $second['id']
		);

		$left_out = array();

		foreach ( $skipped as $one ) {
			$left_out[ $one['reason'] ] = ( $left_out[ $one['reason'] ] ?? 0 ) + 1;
		}

		$blocks = array();
		$ids    = array();

		foreach ( $entries as $entry ) {
			$blocks[] = self::APACHE === $format ? self::apache_block( $entry ) : self::nginx_block( $entry );
			$ids[]    = $entry['id'];
		}

		return array(
			'format'   => $format,
			'content'  => self::document( $format, $blocks, $after_id, $next_after, $left_out ),
			'exported' => $ids,
			'skipped'  => $skipped,
			'left_out' => $left_out,
		);
	}

	/**
	 * Decides one rule: the entry that is written, or the reason it is left out.
	 *
	 * @param int       $id        The id of the rule.
	 * @param MatchRule $rule      The rule.
	 * @param Schedule  $schedule  The schedule of the rule.
	 * @param string    $format    One of FORMATS.
	 * @param string    $home_host The host of the home URL.
	 * @param string    $home_path The canonical home path.
	 * @return array{reason: string, entry: Entry|null}
	 */
	private static function plan( int $id, MatchRule $rule, Schedule $schedule, string $format, string $home_host, string $home_path ): array {
		if ( ! $rule->enabled ) {
			return self::left_out( self::SKIP_DISABLED );
		}

		if ( null !== $schedule->starts_at || null !== $schedule->ends_at ) {
			return self::left_out( self::SKIP_SCHEDULE );
		}

		if ( MatchRule::REGEX === $rule->match_type ) {
			return self::left_out( self::SKIP_REGEX );
		}

		if ( MatchRule::EXACT !== $rule->match_type ) {
			return self::left_out( self::SKIP_MATCH_TYPE );
		}

		if ( '' !== $rule->source_query || MatchRule::QUERY_IGNORE_EXCEPT_UTM === $rule->query_mode || ( self::NGINX === $format && MatchRule::QUERY_EXACT === $rule->query_mode ) ) {
			return self::left_out( self::SKIP_QUERY );
		}

		$source = $rule->source_path;

		if ( ! str_starts_with( $source, $home_path ) ) {
			return self::left_out( self::SKIP_SOURCE );
		}

		$full     = self::literal( $source );
		$relative = self::literal( substr( $source, strlen( $home_path ) ) );

		if ( null === $full || null === $relative ) {
			return self::left_out( self::SKIP_SOURCE );
		}

		// The plugin folds the case of ASCII letters; a server folds more, so a non-ASCII path is not written for a case-insensitive rule.
		if ( $rule->ignore_case && strspn( $full, self::PATH_BYTES ) !== strlen( $full ) ) {
			return self::left_out( self::SKIP_CASE );
		}

		$target = '';

		if ( Rule::GONE !== $rule->status ) {
			$written = self::written_target( $rule->target, $format, $home_host );

			if ( null === $written ) {
				return self::left_out( self::SKIP_TARGET );
			}

			// nginx cannot append the query of the request to a target that already has a query or a fragment.
			if ( self::NGINX === $format && MatchRule::QUERY_IGNORE_AND_PASS === $rule->query_mode && ( str_contains( $written, '?' ) || str_contains( $written, '#' ) ) ) {
				return self::left_out( self::SKIP_QUERY );
			}

			$target = $written;
		}

		return array(
			'reason' => '',
			'entry'  => array(
				'id'       => $id,
				'source'   => $source,
				'fold'     => $rule->ignore_case,
				'mode'     => $rule->query_mode,
				'status'   => $rule->status,
				'target'   => $target,
				'full'     => $full,
				'relative' => $relative,
			),
		);
	}

	/**
	 * The answer of a rule that is left out.
	 *
	 * @param string $reason One of REASONS.
	 * @return array{reason: string, entry: null}
	 */
	private static function left_out( string $reason ): array {
		return array(
			'reason' => $reason,
			'entry'  => null,
		);
	}

	/**
	 * The path as a server reads it: the canonical path with the percent escapes of bytes over 0x7E decoded, or null when any byte or escape cannot be
	 * written as it is (see the class comment). The result is valid UTF-8, has no empty segment and holds only PATH_BYTES and bytes over 0x7E.
	 *
	 * @param string $canonical A canonical source path, or the part of one that follows the home path.
	 */
	private static function literal( string $canonical ): ?string {
		$length  = strlen( $canonical );
		$written = '';

		for ( $index = 0; $index < $length; ++$index ) {
			$char = $canonical[ $index ];

			if ( '%' === $char ) {
				$digits = substr( $canonical, $index + 1, 2 );

				if ( 2 !== strlen( $digits ) || 2 !== strspn( $digits, '0123456789ABCDEFabcdef' ) || hexdec( $digits ) < 128 ) {
					return null;
				}

				$written .= chr( (int) hexdec( $digits ) );
				$index   += 2;
				continue;
			}

			if ( 1 !== strspn( $char, self::PATH_BYTES ) ) {
				return null;
			}

			$written .= $char;
		}

		if ( str_contains( $written, '//' ) ) {
			return null;
		}

		// A PCRE error gives false, which is not a valid text: the path is left out.
		return strlen( $written ) === strspn( $written, self::PATH_BYTES ) || 1 === preg_match( '//u', $written ) ? $written : null;
	}

	/**
	 * The target as it is written, or null when it cannot be: a root-relative reference, or an absolute one of the host of the site without a port, made of
	 * the safe bytes only ("%" and "#" are safe for nginx).
	 *
	 * @param string $target    The target of the rule.
	 * @param string $format    One of FORMATS.
	 * @param string $home_host The host of the home URL.
	 */
	private static function written_target( string $target, string $format, string $home_host ): ?string {
		$safe = self::TARGET_BYTES . ( self::NGINX === $format ? '%#' : '' );

		if ( '' === $target || strspn( $target, $safe ) !== strlen( $target ) ) {
			return null;
		}

		if ( '/' === $target[0] ) {
			return $target;
		}

		// An absolute target is written only for the host of the site, without a port (a port, credentials or another host are not matched).
		if ( 1 !== preg_match( '#\Ahttps?://([^/?\#:@]+)(?:[/?\#].*)?\z#iD', $target, $match ) ) {
			return null;
		}

		return 0 === strcasecmp( $match[1], $home_host ) ? $target : null;
	}

	/**
	 * Takes out the rules whose answer leads into a loop or a chain that is too long, looked for through the rules of this file only: the request is
	 * followed from the target of each rule through the rules that would answer it (the lowest id wins, as in the plugin).
	 *
	 * @param array<int, array<string, mixed>>           $entries  The written candidates, in the order of their ids.
	 * @param string                                     $home     The host of the site.
	 * @param array<int, array{id: int, reason: string}> &$skipped The rules left out so far (appended to).
	 * @return list<Entry>
	 *
	 * @phpstan-param list<Entry> $entries
	 */
	private static function without_loops( array $entries, string $home, array &$skipped ): array {
		$by_source = array();
		$by_fold   = array();

		foreach ( $entries as $position => $entry ) {
			if ( $entry['fold'] ) {
				$by_fold[ strtolower( $entry['source'] ) ][] = $position;
			} else {
				$by_source[ $entry['source'] ][] = $position;
			}
		}

		$kept = array();

		foreach ( $entries as $entry ) {
			$verdict = self::follow( $entry, $entries, $by_source, $by_fold, $home );

			if ( null !== $verdict ) {
				$skipped[] = array(
					'id'     => $entry['id'],
					'reason' => $verdict,
				);
				continue;
			}

			$kept[] = $entry;
		}

		return $kept;
	}

	/**
	 * Follows the answer of one rule through the candidates: null when the chain ends, SKIP_LOOP or SKIP_CHAIN when it does not.
	 *
	 * @param array<string, mixed>             $first     The rule the chain starts with.
	 * @param array<int, array<string, mixed>> $entries   All candidates.
	 * @param array<string, int[]>             $by_source The positions of the case-sensitive candidates by source.
	 * @param array<string, int[]>             $by_fold   The positions of the case-insensitive candidates by lower case source.
	 * @param string                           $home      The host of the site.
	 *
	 * @phpstan-param Entry       $first
	 * @phpstan-param list<Entry> $entries
	 */
	private static function follow( array $first, array $entries, array $by_source, array $by_fold, string $home ): ?string {
		$visited = array( $first['source'] => true );
		$hit     = $first;
		$count   = 1;

		while ( Rule::GONE !== $hit['status'] ) {
			$next = self::next_request( $hit['target'], $home );

			if ( null === $next ) {
				return null;
			}

			$key = $next['path'] . ( $next['query'] ? '?' : '' );

			if ( isset( $visited[ $key ] ) ) {
				return self::SKIP_LOOP;
			}

			$visited[ $key ] = true;
			$found           = self::lookup( $next['path'], $next['query'], $entries, $by_source, $by_fold );

			if ( null === $found ) {
				return null;
			}

			if ( $count >= self::MAX_HOPS ) {
				return self::SKIP_CHAIN;
			}

			++$count;
			$hit = $found;
		}

		return null;
	}

	/**
	 * The path and whether a query follows, of the request a target leads to; null when it leaves the site, or cannot be read.
	 *
	 * @param string $target The target (root-relative, or absolute of the host of the site).
	 * @param string $home   The host of the site.
	 * @return array{path: string, query: bool}|null
	 */
	private static function next_request( string $target, string $home ): ?array {
		$location = $target;

		if ( '/' !== $location[0] ) {
			if ( 1 !== preg_match( '#\Ahttps?://([^/?\#:@]+)([/?\#].*)?\z#iD', $location, $match ) || 0 !== strcasecmp( $match[1], $home ) ) {
				return null;
			}

			$location = $match[2] ?? '';
			$location = '' === $location || '/' !== $location[0] ? '/' . $location : $location;
		}

		$cut      = strcspn( $location, '?#' );
		$path     = Rule::normalize_source( substr( $location, 0, $cut ) );
		$has_mark = $cut < strlen( $location ) && '?' === $location[ $cut ];

		return null === $path ? null : array(
			'path'  => $path,
			'query' => $has_mark && strlen( $location ) - $cut > 1 && '#' !== $location[ $cut + 1 ],
		);
	}

	/**
	 * The candidate that answers a request: of the case-sensitive and the case-insensitive match, the one with the lower position (the lower id).
	 *
	 * @param string                           $path      The canonical path.
	 * @param bool                             $query     Whether the request has a query.
	 * @param array<int, array<string, mixed>> $entries   All candidates.
	 * @param array<string, int[]>             $by_source The positions of the case-sensitive candidates by source.
	 * @param array<string, int[]>             $by_fold   The positions of the case-insensitive candidates by lower case source.
	 * @return Entry|null
	 *
	 * @phpstan-param list<Entry> $entries
	 */
	private static function lookup( string $path, bool $query, array $entries, array $by_source, array $by_fold ): ?array {
		$best = null;

		foreach ( array( $by_source[ $path ] ?? array(), $by_fold[ strtolower( $path ) ] ?? array() ) as $positions ) {
			foreach ( $positions as $position ) {
				// A rule of the mode exact (no configured query) answers only a request without a query; the other modes answer every query.
				if ( MatchRule::QUERY_EXACT === $entries[ $position ]['mode'] && $query ) {
					continue;
				}

				$best = null === $best ? $position : min( $best, $position );
				break;
			}
		}

		return null === $best ? null : $entries[ $best ];
	}

	/**
	 * Takes out, for nginx, the rules that nginx would order differently from the plugin: the same exact address twice, a case-sensitive rule whose
	 * address a case-insensitive rule with a lower id also answers (nginx prefers an exact location to a pattern), and the same case-insensitive address
	 * twice.
	 *
	 * @param array<int, array<string, mixed>>           $entries  The candidates, in the order of their ids.
	 * @param array<int, array{id: int, reason: string}> &$skipped The rules left out so far (appended to).
	 * @return list<Entry>
	 *
	 * @phpstan-param list<Entry> $entries
	 */
	private static function without_overlaps( array $entries, array &$skipped ): array {
		$exact = array();
		$fold  = array();
		$kept  = array();

		foreach ( $entries as $entry ) {
			$lower = strtolower( $entry['source'] );
			$taken = $entry['fold'] ? isset( $fold[ $lower ] ) : isset( $exact[ $entry['source'] ] ) || isset( $fold[ $lower ] );

			if ( $taken ) {
				$skipped[] = array(
					'id'     => $entry['id'],
					'reason' => self::SKIP_OVERLAP,
				);
				continue;
			}

			if ( $entry['fold'] ) {
				$fold[ $lower ] = true;
			} else {
				$exact[ $entry['source'] ] = true;
			}

			$kept[] = $entry;
		}

		return $kept;
	}

	/**
	 * The lines of one rule for Apache: the id, an optional condition on an empty query, and one RewriteRule.
	 *
	 * @param array<string, mixed> $entry The rule.
	 *
	 * @phpstan-param Entry $entry
	 */
	private static function apache_block( array $entry ): string {
		$lines = array( '# rule ' . $entry['id'] );

		if ( MatchRule::QUERY_EXACT === $entry['mode'] ) {
			$lines[] = 'RewriteCond %{QUERY_STRING} ^$';
		}

		$flags = Rule::GONE === $entry['status'] ? array( 'G', 'L' ) : array( 'R=' . $entry['status'], 'L' );

		if ( $entry['fold'] ) {
			$flags[] = 'NC';
		}

		if ( Rule::GONE !== $entry['status'] && MatchRule::QUERY_IGNORE === $entry['mode'] ) {
			$flags[] = 'QSD';
		}

		if ( Rule::GONE !== $entry['status'] && MatchRule::QUERY_IGNORE_AND_PASS === $entry['mode'] ) {
			$flags[] = 'QSA';
		}

		$lines[] = 'RewriteRule ^' . self::quote( $entry['relative'] ) . '$ ' . ( Rule::GONE === $entry['status'] ? '-' : $entry['target'] ) . ' [' . implode( ',', $flags ) . ']';

		return implode( "\n", $lines );
	}

	/**
	 * The lines of one rule for nginx: the id and one location block.
	 *
	 * @param array<string, mixed> $entry The rule.
	 *
	 * @phpstan-param Entry $entry
	 */
	private static function nginx_block( array $entry ): string {
		$location = $entry['fold'] ? 'location ~* "^' . self::quote( $entry['full'] ) . '$"' : 'location = "' . $entry['full'] . '"';

		if ( Rule::GONE === $entry['status'] ) {
			$answer = 'return 410;';
		} else {
			$answer = 'return ' . $entry['status'] . ' "' . $entry['target'] . ( MatchRule::QUERY_IGNORE_AND_PASS === $entry['mode'] ? '$is_args$args' : '' ) . '";';
		}

		return '# rule ' . $entry['id'] . "\n" . $location . ' { ' . $answer . ' }';
	}

	/**
	 * A path as a regular expression that matches exactly that path: the characters of the written set that PCRE reads as syntax get a backslash.
	 *
	 * @param string $literal A path made of PATH_BYTES and bytes over 0x7E.
	 */
	private static function quote( string $literal ): string {
		return strtr(
			$literal,
			array(
				'.' => '\\.',
				'(' => '\\(',
				')' => '\\)',
				'*' => '\\*',
				'+' => '\\+',
			)
		);
	}

	/**
	 * The whole text of a part: the header that says what the file is and is not, then the blocks.
	 *
	 * @param string             $format     One of FORMATS.
	 * @param array<int, string> $blocks     The blocks of the rules that are written.
	 * @param int                $after_id   The cursor the part starts after, 0 for the first part.
	 * @param int                $next_after The cursor of the next part, 0 when none follows.
	 * @param array<string, int> $left_out   How many rules were left out, by reason.
	 *
	 * @phpstan-param list<string> $blocks
	 */
	private static function document( string $format, array $blocks, int $after_id, int $next_after, array $left_out ): string {
		$apache = self::APACHE === $format;
		$lines  = array(
			'# Magnero SEO redirects for ' . ( $apache ? 'Apache' : 'nginx' ) . ( $after_id > 0 ? ': the rules with an ID above ' . $after_id . '.' : ': the rules from the start of the list.' ),
			'# This text is made to be read and pasted by hand. Magnero SEO never writes it to the server.',
			$apache ? '# Paste it into the .htaccess of the WordPress directory, above the "# BEGIN WordPress" block. It needs mod_rewrite (Apache 2.4).' : '# Paste it into the server block of the site, above the location blocks that serve WordPress, then test the configuration and reload nginx.',
			'# ' . count( $blocks ) . ' redirects are written here. The server answers them before WordPress runs: it counts no hits, and the host list and the chain check of the plugin do not apply to it.',
		);

		if ( array() !== $left_out ) {
			$parts = array();

			foreach ( self::REASONS as $reason ) {
				if ( isset( $left_out[ $reason ] ) ) {
					$parts[] = $left_out[ $reason ] . ' ' . $reason;
				}
			}

			$lines[] = '# Left out because a server cannot answer them exactly as the plugin does: ' . implode( ', ', $parts ) . '.';
		}

		$lines[] = '# Loops and chains are looked for among the redirects written in this part only.';

		if ( $next_after > 0 ) {
			$lines[] = '# More redirects follow: ask for the next part to start after rule ' . $next_after . '.';
		}

		$text = implode( "\n", $lines ) . "\n";

		if ( array() === $blocks ) {
			return $text;
		}

		if ( $apache ) {
			return $text . "\n<IfModule mod_rewrite.c>\nRewriteEngine On\n\n" . implode( "\n\n", $blocks ) . "\n</IfModule>\n";
		}

		return $text . "\n" . implode( "\n\n", $blocks ) . "\n";
	}
}
