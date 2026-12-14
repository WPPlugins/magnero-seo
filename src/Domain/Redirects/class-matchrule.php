<?php
/**
 * One redirect rule with a match type and a query mode: validated input and the compiled regex.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Redirects;

use InvalidArgumentException;

/**
 * One redirect rule of RDR-02 as a pure, immutable value: what to match (a source path or a regex pattern, a match type, a
 * case option, a query and a query mode), what to answer (a status and a target or target template) and whether it is in force.
 * RuleMatcher applies it. It uses no WordPress function, no database, no HTTP function and no global state (the matcher only
 * borrows the PHP error handler for the length of one PCRE call).
 *
 * Match types: exact, contains, starts_with, ends_with and regex. The type is always named; nothing falls back to a regex.
 *
 * Source path (exact and starts_with): an origin-form path of the site root with exactly the rules of Rule: one leading slash,
 * ASCII path bytes only, no query, no fragment, no dot segment, valid percent escapes, at most 2048 bytes. Source fragment
 * (contains and ends_with): a literal piece of a path, such as ".php", "old" or "/old/": at least one and at most 2048 bytes of
 * ASCII URI path bytes (letters, digits and "-._~!$&'()*+,;=:@/%", so no query mark, no "#", no space, no control byte, no
 * backslash and no non-ASCII byte, which has to arrive percent-encoded), every percent sign starting a valid escape, no leading
 * slash needed and no dot segment judged (a fragment is not a path). Both kinds are kept in the canonical form of Rule: hex digits
 * in upper case, ASCII unreserved escapes (letters, digits, "-._~") decoded, reserved escapes kept, and the request path gets the
 * same canonicalization before it is compared. Matching is by bytes: contains finds the source anywhere in the path, starts_with
 * is a byte prefix (so "/old" matches "/older"), ends_with a byte suffix (so ".php" matches "/dir/index.php", and "old" matches
 * "/bold"), exact the whole path. Path case and a trailing slash are significant and nothing is trimmed, unless ignore_case is
 * true, which compares the ASCII letters of the path without case (for the regex type: the PCRE "i" option).
 *
 * Regex (type regex): the source is a PCRE pattern over the canonical request path, kept without delimiters, at most 512
 * bytes of printable ASCII (no space, no control byte, no non-ASCII byte) that contains neither "#" (the product's fixed
 * delimiter, which a path cannot contain, so no pattern needs it) nor the two bytes "(*" anywhere (PCRE verbs and
 * start-of-pattern options could switch limits, newline conventions or the UTF mode). It is not anchored and not trimmed: the
 * pattern decides. The compiled form is "#(*LIMIT_MATCH=20000)" + pattern + "#D" (+ "i" for ignore_case): the match limit is
 * embedded in every expression, so it is lower than the PHP default of 1,000,000 and a lower host setting still wins. The
 * limit was chosen from measurements (see LIMIT_MATCH). The rest of PCRE2 syntax is accepted (lookarounds, backreferences,
 * recursion, atomic groups): the safety boundary is the limit, the byte caps and the fail-closed matcher, not the syntax. A pattern
 * that does not compile, or that runs into a PCRE error on an empty subject, is refused here; it is checked again every time it
 * runs, because stored data can be stale.
 *
 * Query: kept apart from the path. source_query is a query string without the leading question mark (at most 2048 bytes of
 * printable ASCII without quote, angle brackets, backtick, backslash and "#", with valid percent escapes). The mode decides what
 * it means: exact compares the name/value pairs of the request with the configured ones, in any order and keeping duplicates
 * (an empty configured query matches only a request query that is the empty string, not "&" or "&&"); ignore matches every query and discards it; ignore_and_pass
 * matches every query and carries the raw query bytes on to the destination; ignore_except_utm compares only the parameters
 * whose names start with "utm_" (ASCII case-insensitive) and carries only the request's UTM pairs on, as they were written.
 * That last carry-on behaviour is our product choice: the upstream label only says that the other parameters are ignored. The
 * modes ignore and ignore_and_pass take no configured query (it must be empty); the other parameters of ignore_except_utm are
 * ignored. A configured query that is not empty has to hold at least one pair (it is not only "&" signs). Names and values are
 * compared after application/x-www-form-urlencoded decoding ("+" is a space), the raw bytes are what is carried on.
 *
 * Target: for every type but regex the target is Rule's: a root-relative reference or a credential-free absolute http(s) URL,
 * empty for 410 and needed otherwise; a "$" in it is a plain character. For the regex type the target is a template: "$0" is
 * the whole match, "$1", "$12" and so on are groups by their number (the digits after the dollar sign are read together, up to
 * 99, without a leading zero, and the group has to exist: "$10" is group 10, never group 1 and a "0"), "${n}" is the same group
 * written with braces so that a digit can follow it ("${1}0" is group 1 and a "0"), "$$" is a plain "$" ("$$10" is "$10"), every
 * other "$" is a plain character, and the substitution is literal text, never evaluated and never decoded again. A group that
 * did not take part is empty. A template must refer only to groups its pattern has, must be a valid target as it stands (a "$"
 * is a valid byte of a target, so it starts with "/" or with an absolute scheme and host that are written out, never with a
 * reference), and must not use "$" in the scheme, host or port of an absolute template: a capture can never choose where the
 * redirect goes. The destination that a request
 * produces is checked with Rule again when the match is made (a capture can still make it invalid, for instance a second slash
 * at the start), and that answer is an invalid_input, not a different destination.
 *
 * Every check that refuses a byte, a percent escape, a template reference or an authority that holds a reference reads bytes
 * (strspn(), Rule::canonical_escapes(), strcspn()) or checks the result of its PCRE call and refuses on false and on any PCRE
 * error: preg_match() reports an error as false, which is not a match and not "nothing found", so a low host PCRE limit can
 * never make an invalid query, pattern, fragment, target or template pass.
 *
 * Status is an integer and exactly one of 301, 302, 307, 308 and 410; the flags are real bools. Invalid input throws an
 * InvalidArgumentException with a fixed message; the rejected value is never in the message.
 */
final class MatchRule {

	public const EXACT       = 'exact';
	public const CONTAINS    = 'contains';
	public const STARTS_WITH = 'starts_with';
	public const ENDS_WITH   = 'ends_with';
	public const REGEX       = 'regex';

	/**
	 * The match types.
	 */
	public const MATCH_TYPES = array( self::EXACT, self::CONTAINS, self::STARTS_WITH, self::ENDS_WITH, self::REGEX );

	public const QUERY_EXACT             = 'exact';
	public const QUERY_IGNORE            = 'ignore';
	public const QUERY_IGNORE_AND_PASS   = 'ignore_and_pass';
	public const QUERY_IGNORE_EXCEPT_UTM = 'ignore_except_utm';

	/**
	 * The query modes.
	 */
	public const QUERY_MODES = array( self::QUERY_EXACT, self::QUERY_IGNORE, self::QUERY_IGNORE_AND_PASS, self::QUERY_IGNORE_EXCEPT_UTM );

	/**
	 * The most bytes a regex pattern has. Measured on PHP 8.3.33 with PCRE 10.46 (JIT on and off): a 507 byte pattern compiles
	 * in 0.03 ms, a 501 byte pattern of 250 nested groups in 0.2 ms, and compile bombs inside that size fail at compile time
	 * in microseconds.
	 */
	public const MAX_PATTERN_BYTES = 512;

	/**
	 * The most bytes a source path or a request path has: the width of the URL columns of the rule table.
	 */
	public const MAX_PATH_BYTES = Rule::MAX_LENGTH;

	/**
	 * The most bytes a configured or a request query has.
	 */
	public const MAX_QUERY_BYTES = 2048;

	/**
	 * The PCRE match limit written into every pattern, "(*LIMIT_MATCH=n)". It limits work, not time. Measured sample (PHP 8.3.33,
	 * PCRE 10.46, JIT on and off; the patterns and numbers are in the task report): the ordinary redirect patterns tried
	 * (permalinks, language prefixes, extensions, three or four greedy or lazy groups on a 2048 byte path, backreferences,
	 * lookarounds, atomic groups) needed at most 2,044 units with JIT on and 2,049 with JIT off, most of them fewer than 60, so
	 * 20,000 leaves ten times the largest need in that sample; the nested quantifiers tried ("^(a+)+$", "^(.*a){12}$" and
	 * similar) needed more than a million and were stopped here in well under a millisecond in that sample. No general time bound
	 * follows from a few measured patterns and none is claimed. The limit is below the PHP default of 1,000,000, and a lower host
	 * setting (pcre.backtrack_limit) still wins because a pattern can only lower a limit.
	 */
	public const LIMIT_MATCH = 20000;

	/**
	 * The fixed PCRE delimiter. A path cannot contain it, so a pattern is refused when it does.
	 */
	public const DELIMITER = '#';

	/**
	 * The highest group number a template may refer to, and so the most groups a match carries (with the whole match).
	 */
	public const MAX_GROUP_REFERENCE = 99;

	/**
	 * A reference of a target template, read left to right: "$$" (a plain dollar sign), "${n}" or "$n", where n is a run of
	 * digits. Capture 1 holds "$" for the first form, capture 2 the digits of the braced form and capture 3 the digits of the
	 * plain form. Everything else, including a "$" that is followed by something else, is plain text.
	 */
	public const TEMPLATE_TOKEN = '/\$(?:(\$)|\{([0-9]+)\}|([0-9]+))/';

	/**
	 * Every byte of a source path or fragment: the unreserved and the sub-delimiter bytes, ":", "@", the slash and the percent
	 * sign (the same set as Rule).
	 */
	private const PATH_BYTES = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~!$&\'()*+,;=:@/%';

	/**
	 * Every byte of a regex pattern: printable ASCII, 0x21 to 0x7E.
	 */
	private const PATTERN_BYTES = '!"#$%&\'()*+,-./0123456789:;<=>?@ABCDEFGHIJKLMNOPQRSTUVWXYZ[\\]^_`abcdefghijklmnopqrstuvwxyz{|}~';

	/**
	 * Every byte of a query: printable ASCII except the double quote, the angle brackets, the backslash, the backtick and "#".
	 */
	private const QUERY_BYTES = '!$%&\'()*+,-./0123456789:;=?@ABCDEFGHIJKLMNOPQRSTUVWXYZ[]^_abcdefghijklmnopqrstuvwxyz{|}~';

	/**
	 * Builds a rule from validated parts; use create().
	 *
	 * @param string $source_path  Canonical source path, or the regex pattern.
	 * @param string $source_query Configured query, empty when none.
	 * @param string $query_mode   One of QUERY_MODES.
	 * @param string $target       Target, or the target template of a regex rule; empty for 410.
	 * @param int    $status       One of Rule::STATUSES.
	 * @param string $match_type   One of MATCH_TYPES.
	 * @param bool   $enabled      Whether the rule is in force.
	 * @param bool   $ignore_case  Whether the path is compared without ASCII case.
	 * @param string $pattern      The compiled PCRE expression of a regex rule, empty for the other types.
	 * @param int    $groups       The capturing groups of the pattern, 0 for the other types.
	 */
	private function __construct(
		public readonly string $source_path,
		public readonly string $source_query,
		public readonly string $query_mode,
		public readonly string $target,
		public readonly int $status,
		public readonly string $match_type,
		public readonly bool $enabled,
		public readonly bool $ignore_case,
		public readonly string $pattern,
		public readonly int $groups
	) {
	}

	/**
	 * Validates the input and builds the rule.
	 *
	 * @param mixed $source_path  Source path, or the pattern of a regex rule (a string).
	 * @param mixed $target       Target or template (a string; empty for 410).
	 * @param mixed $status       Status code (an int of Rule::STATUSES).
	 * @param mixed $match_type   One of MATCH_TYPES (a string).
	 * @param mixed $source_query Configured query without the question mark (a string, empty by default).
	 * @param mixed $query_mode   One of QUERY_MODES (a string).
	 * @param mixed $enabled      Whether the rule is in force (a bool).
	 * @param mixed $ignore_case  Whether the path is compared without ASCII case (a bool).
	 * @throws InvalidArgumentException When any part is invalid; the message is fixed and never carries the rejected value.
	 */
	public static function create( mixed $source_path, mixed $target, mixed $status, mixed $match_type = self::EXACT, mixed $source_query = '', mixed $query_mode = self::QUERY_EXACT, mixed $enabled = true, mixed $ignore_case = false ): self {
		if ( ! is_int( $status ) || ! in_array( $status, Rule::STATUSES, true ) ) {
			throw new InvalidArgumentException( 'A match rule status is 301, 302, 307, 308 or 410, given as an integer.' );
		}

		if ( ! is_string( $match_type ) || ! in_array( $match_type, self::MATCH_TYPES, true ) ) {
			throw new InvalidArgumentException( 'A match type is exact, contains, starts_with, ends_with or regex.' );
		}

		if ( ! is_string( $query_mode ) || ! in_array( $query_mode, self::QUERY_MODES, true ) ) {
			throw new InvalidArgumentException( 'A query mode is exact, ignore, ignore_and_pass or ignore_except_utm.' );
		}

		if ( ! is_bool( $enabled ) || ! is_bool( $ignore_case ) ) {
			throw new InvalidArgumentException( 'The enabled and ignore_case flags of a match rule are true or false.' );
		}

		$query = self::valid_query( $source_query );

		if ( null === $query || ( '' !== $query && in_array( $query_mode, array( self::QUERY_IGNORE, self::QUERY_IGNORE_AND_PASS ), true ) ) || ( '' !== $query && '' === str_replace( '&', '', $query ) ) ) {
			throw new InvalidArgumentException( 'A match query is at most 2048 bytes of query characters with valid percent escapes, holds a pair when it is not empty, and is empty for the ignore and ignore_and_pass modes.' );
		}

		if ( ! is_string( $target ) ) {
			throw new InvalidArgumentException( 'A match target is a string.' );
		}

		if ( self::REGEX === $match_type ) {
			if ( ! is_string( $source_path ) ) {
				throw new InvalidArgumentException( 'A regex pattern is 1 to 512 bytes of printable ASCII without spaces, "#" and "(*", and PCRE has to compile it.' );
			}

			$compiled = self::compile( $source_path, $ignore_case );
			$groups   = null === $compiled ? null : self::count_groups( $source_path, $ignore_case );

			if ( null === $compiled || null === $groups ) {
				throw new InvalidArgumentException( 'A regex pattern is 1 to 512 bytes of printable ASCII without spaces, "#" and "(*", and PCRE has to compile it.' );
			}

			self::check_template( $target, $status, $groups );

			return new self( $source_path, $query, $query_mode, $target, $status, $match_type, $enabled, $ignore_case, $compiled, $groups );
		}

		$fragment  = self::CONTAINS === $match_type || self::ENDS_WITH === $match_type;
		$canonical = $fragment ? self::normalize_fragment( $source_path ) : Rule::normalize_source( $source_path );

		if ( null === $canonical ) {
			throw new InvalidArgumentException( $fragment ? 'A contains or ends_with source is 1 to 2048 bytes of ASCII URI path bytes with valid percent escapes: no query, no fragment, no space, no control byte, no backslash.' : 'A match source is a path of the site root: one leading slash, ASCII path bytes only, no query, no fragment, no dot segment, at most 2048 bytes.' );
		}

		self::check_target( $target, $status );

		return new self( $canonical, $query, $query_mode, $target, $status, $match_type, $enabled, $ignore_case, '', 0 );
	}

	/**
	 * The query itself when it is a valid query string, null otherwise: a string of at most 2048 bytes made of printable ASCII
	 * without a quote, an angle bracket, a backtick, a backslash or "#" (a fragment is not part of a query), with every percent
	 * sign starting an escape of two hex digits. The empty string is valid. The question mark that introduces a query is not part of it.
	 *
	 * @param mixed $query A configured or a request query, any type.
	 */
	public static function valid_query( mixed $query ): ?string {
		if ( ! is_string( $query ) || strlen( $query ) > self::MAX_QUERY_BYTES ) {
			return null;
		}

		// Both checks read bytes: a PCRE error (preg_match() gives false, not a match) can never let a control byte, a raw line feed
		// or a malformed percent escape through.
		if ( strspn( $query, self::QUERY_BYTES ) !== strlen( $query ) || null === Rule::canonical_escapes( $query ) ) {
			return null;
		}

		return $query;
	}

	/**
	 * The canonical form of a literal source fragment (the source of contains and ends_with), or null when it is not valid: a
	 * string of 1 to 2048 bytes made of ASCII URI path bytes only, every percent sign starting an escape of two hex digits. The hex
	 * digits of an escape go to upper case and an escape of an ASCII unreserved byte is decoded, once, as Rule does for a path. It
	 * has no leading slash to need and no dot segment to refuse.
	 *
	 * @param mixed $fragment A source fragment, any type.
	 */
	private static function normalize_fragment( mixed $fragment ): ?string {
		if ( ! is_string( $fragment ) ) {
			return null;
		}

		$length = strlen( $fragment );

		if ( $length < 1 || $length > self::MAX_PATH_BYTES || strspn( $fragment, self::PATH_BYTES ) !== $length ) {
			return null;
		}

		// Null for a percent sign that does not start an escape; no regular expression is involved.
		return Rule::canonical_escapes( $fragment );
	}

	/**
	 * The full PCRE expression of a pattern, or null when the pattern is not acceptable (size, bytes, delimiter, verbs) or does
	 * not compile and run on an empty subject without a PCRE error.
	 *
	 * @param string $pattern     The pattern as the admin wrote it.
	 * @param bool   $ignore_case Whether the "i" option is set.
	 */
	private static function compile( string $pattern, bool $ignore_case ): ?string {
		$length = strlen( $pattern );

		if ( $length < 1 || $length > self::MAX_PATTERN_BYTES || strspn( $pattern, self::PATTERN_BYTES ) !== $length ) {
			return null;
		}

		if ( str_contains( $pattern, self::DELIMITER ) || str_contains( $pattern, '(*' ) ) {
			return null;
		}

		$compiled = self::DELIMITER . '(*LIMIT_MATCH=' . self::LIMIT_MATCH . ')' . $pattern . self::DELIMITER . 'D' . ( $ignore_case ? 'i' : '' );

		return self::attempt( $compiled, false ) === null ? null : $compiled;
	}

	/**
	 * The number of capturing groups of a pattern that compiled: it is run on an empty subject inside "(?:...)|" so that the
	 * empty alternative takes part and PCRE reports every group. Wrapping is only exact for a pattern that compiled on its own.
	 *
	 * @param string $pattern     The pattern (it compiled on its own).
	 * @param bool   $ignore_case Whether the "i" option is set.
	 */
	private static function count_groups( string $pattern, bool $ignore_case ): ?int {
		$wrapped = self::DELIMITER . '(*LIMIT_MATCH=' . self::LIMIT_MATCH . ')(?:' . $pattern . ')|' . self::DELIMITER . 'D' . ( $ignore_case ? 'i' : '' );
		$groups  = self::attempt( $wrapped, true );

		if ( null === $groups ) {
			return null;
		}

		return count( array_filter( array_keys( $groups ), 'is_int' ) ) - 1;
	}

	/**
	 * Runs an expression on the empty subject and answers the matches, or null on any PCRE error. The PHP error handler is
	 * replaced for this one call because a pattern that does not compile is reported by PHP as a warning that would carry the
	 * pattern into logs.
	 *
	 * @param string $expression      The full expression.
	 * @param bool   $unmatched_nulls Whether groups that did not take part are reported as null (PREG_UNMATCHED_AS_NULL).
	 * @return array<int|string, string|null>|null
	 */
	private static function attempt( string $expression, bool $unmatched_nulls ): ?array {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Swallows the E_WARNING PHP raises for an expression that does not compile, for the length of one call and restored in finally: the warning would put the admin's pattern into a log.
		set_error_handler( static fn (): bool => true );

		try {
			$matches = array();
			$result  = $unmatched_nulls ? preg_match( $expression, '', $matches, PREG_UNMATCHED_AS_NULL ) : preg_match( $expression, '', $matches );
			$error   = preg_last_error();
		} finally {
			restore_error_handler();
		}

		return false === $result || PREG_NO_ERROR !== $error ? null : $matches;
	}

	/**
	 * Refuses a target that Rule refuses for this status.
	 *
	 * @param string $target Target as given.
	 * @param int    $status A status of Rule::STATUSES.
	 * @throws InvalidArgumentException When Rule refuses it; the message is fixed.
	 */
	private static function check_target( string $target, int $status ): void {
		try {
			Rule::create( '/', $target, $status );
		} catch ( InvalidArgumentException ) {
			throw new InvalidArgumentException( 'A match target is accepted by Rule as a target (a root-relative path or an absolute http(s) URL without credentials, at most 2048 bytes) and is empty for 410 and needed otherwise.' );
		}
	}

	/**
	 * Refuses a regex target template that cannot be a valid target, that refers to a group the pattern does not have, or that puts a
	 * reference into the scheme, host or port of an absolute template.
	 *
	 * @param string $template Template as given.
	 * @param int    $status   A status of Rule::STATUSES.
	 * @param int    $groups   Capturing groups of the pattern.
	 * @throws InvalidArgumentException When the template is not acceptable; the message is fixed.
	 */
	private static function check_template( string $template, int $status, int $groups ): void {
		if ( strlen( $template ) > Rule::MAX_LENGTH ) {
			throw new InvalidArgumentException( 'A match target is accepted by Rule as a target (a root-relative path or an absolute http(s) URL without credentials, at most 2048 bytes) and is empty for 410 and needed otherwise.' );
		}

		// Without a dollar sign there is no reference to read.
		if ( str_contains( $template, '$' ) ) {
			$read = preg_match_all( self::TEMPLATE_TOKEN, $template, $tokens, PREG_SET_ORDER );

			// A PCRE error leaves the references unread: that is a refusal, never "no references".
			if ( false === $read || PREG_NO_ERROR !== preg_last_error() ) {
				throw new InvalidArgumentException( 'A regex target template refers only to groups the pattern has (numbered 0 to 99, without a leading zero), and never to the scheme, host or port of an absolute URL.' );
			}

			foreach ( $tokens as $token ) {
				$digits = ( $token[2] ?? '' ) . ( $token[3] ?? '' );

				if ( '' === $digits ) {
					continue;
				}

				// A reference is a group number without a leading zero (the whole match is "0"), at most 99, of a group the pattern has.
				if ( ( strlen( $digits ) > 1 && '0' === $digits[0] ) || strlen( $digits ) > 2 || (int) $digits > $groups ) {
					throw new InvalidArgumentException( 'A regex target template refers only to groups the pattern has (numbered 0 to 99, without a leading zero), and never to the scheme, host or port of an absolute URL.' );
				}
			}
		}

		// The authority of an absolute template (after "http://" or "https://", up to the first "/", "?" or "#") has no reference in it.
		// Read by bytes, so that no PCRE error can let a reference into the host.
		foreach ( array( 'http://', 'https://' ) as $scheme ) {
			if ( 0 === strncasecmp( $template, $scheme, strlen( $scheme ) ) && str_contains( substr( $template, strlen( $scheme ), strcspn( $template, '/?#', strlen( $scheme ) ) ), '$' ) ) {
				throw new InvalidArgumentException( 'A regex target template refers only to groups the pattern has (numbered 0 to 99, without a leading zero), and never to the scheme, host or port of an absolute URL.' );
			}
		}

		// A "$" is a valid byte of a target, so the template itself has to be a valid target: it starts with a slash or with a
		// written-out scheme and host, never with a reference.
		self::check_target( $template, $status );
	}
}
