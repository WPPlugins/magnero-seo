<?php
/**
 * The robots.txt rules that apply to the link checker, parsed and matched as RFC 9309 says.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Crawler;

/**
 * A robots.txt file reduced to what matters for one product token, and the matching of an address against it (RFC 9309):
 *
 *  - Lines end with LF, CR or CRLF; a leading byte order mark is skipped; a comment starts at "#"; a field name is read without case, a line without a
 *    colon is ignored; every other field (sitemap, host and the like) is ignored.
 *  - A group is one or more "user-agent" lines followed by rules ("allow" and "disallow"); a "user-agent" line after a rule starts a new group; a rule before
 *    any "user-agent" line belongs to nobody and is ignored.
 *  - The groups whose user agent is the product token (compared without case; a "/version" or anything after a space is not part of the token) are merged;
 *    when there is none, the groups of "*" are merged; when there is none, everything is allowed. A group that names the token but has no rule allows
 *    everything (the "*" group is not consulted then).
 *  - A rule value is matched from the start of the path plus the query. "*" matches any run of characters (also none), a "$" at the end of the value ties the
 *    rule to the end of the address. Before the comparison, in the rule and in the address alike (section 2.2.2): bytes outside ASCII are written as their
 *    UTF-8 percent-encoded bytes with upper-case hex, percent-encoded octets that are unreserved characters (letters, digits, "-", ".", "_", "~") are
 *    unencoded ("/foo/bar/%62%61%7A" matches the address "/foo/bar/baz"), and every other escape stays an escape (so an escaped "*" or "$" is a plain
 *    character, never an operator).
 *  - The longest matching rule (by the length of its value) wins; at equal length "allow" wins; no match allows. An empty "disallow" allows everything; an
 *    empty "allow" and a value that starts with neither "/" nor "*" are ignored.
 *  - Crawl-delay is a product extension (not part of the standard): a whole or decimal number of seconds in the chosen group, kept as whole seconds rounded up.
 *
 * Capacity, honestly: a file larger than Limits::ROBOTS_BYTES, a rule longer than Limits::ROBOTS_RULE_BYTES, a rule line longer than
 * Limits::ROBOTS_LINE_BYTES, more than Limits::ROBOTS_RULES rules in the chosen groups or more than ENTRY_BYTES of rule text cannot be used and the parse
 * answers "robots_too_large" or "robots_incomplete" (the address is then "not checked", never "allowed"); a match that would need more than MAX_STEPS steps
 * answers "undecided" (null) for the same reason.
 *
 * Pure: no network, no clock.
 */
final class RobotsRules {

	/**
	 * Most characters of rule text kept for one origin.
	 */
	public const ENTRY_BYTES = 32768;

	/**
	 * Most steps one match may take, so a hostile file cannot burn the time of a request.
	 */
	private const MAX_STEPS = 1000000;

	/**
	 * The field names that carry a rule or a group, for the lines that are too long to read.
	 */
	private const RULE_FIELDS = array( 'user-agent', 'allow', 'disallow', 'crawl-delay' );

	/**
	 * Creates the rules; parse() and from_stored() are the way in.
	 *
	 * @param list<array{0: string, 1: string}> $rules       Each rule: "a" (allow) or "d" (disallow) and its value.
	 * @param int                               $crawl_delay The crawl delay in seconds, 0 for none.
	 */
	private function __construct( public readonly array $rules, public readonly int $crawl_delay ) {
	}

	/**
	 * The rules of a site that has no robots file (or only one for other crawlers): everything is allowed.
	 */
	public static function allow_all(): self {
		return new self( array(), 0 );
	}

	/**
	 * Parses a robots file for a product token.
	 *
	 * @param string $body  The file.
	 * @param string $token The product token of the checker.
	 * @return self|string The rules, or the fixed word of Reason (robots_too_large, robots_incomplete) when the file cannot be used completely.
	 */
	public static function parse( string $body, string $token ): self|string {
		if ( strlen( $body ) > Limits::ROBOTS_BYTES ) {
			return Reason::REASON_ROBOTS_TOO_LARGE;
		}

		if ( str_starts_with( $body, "\xEF\xBB\xBF" ) ) {
			$body = substr( $body, 3 );
		}

		$lines = preg_split( '/\r\n|\n|\r/', $body );

		if ( ! is_array( $lines ) ) {
			return Reason::REASON_ROBOTS_INCOMPLETE;
		}

		$token  = strtolower( $token );
		$sets   = array(
			'token' => array(
				'found' => false,
				'rules' => array(),
				'bytes' => 0,
				'delay' => 0,
			),
			'star'  => array(
				'found' => false,
				'rules' => array(),
				'bytes' => 0,
				'delay' => 0,
			),
		);
		$open   = false;
		$is_tok = false;
		$is_all = false;

		foreach ( $lines as $line ) {
			$field = self::field( $line );

			if ( false === $field ) {
				return Reason::REASON_ROBOTS_INCOMPLETE;
			}

			if ( null === $field ) {
				continue;
			}

			if ( 'user-agent' === $field[0] ) {
				if ( ! $open ) {
					$is_tok = false;
					$is_all = false;
				}

				$agent  = self::agent( $field[1] );
				$is_tok = $is_tok || ( '' !== $agent && $agent === $token );
				$is_all = $is_all || '*' === $agent;
				$open   = true;

				if ( $is_tok ) {
					$sets['token']['found'] = true;
				} elseif ( $is_all ) {
					$sets['star']['found'] = true;
				}

				continue;
			}

			if ( ! in_array( $field[0], array( 'allow', 'disallow', 'crawl-delay' ), true ) ) {
				continue;
			}

			$open = false;
			$into = $is_tok ? 'token' : ( $is_all ? 'star' : '' );

			if ( '' === $into ) {
				continue;
			}

			if ( 'crawl-delay' === $field[0] ) {
				if ( 0 === $sets[ $into ]['delay'] ) {
					$sets[ $into ]['delay'] = self::delay( $field[1] );
				}

				continue;
			}

			$value = self::pattern( $field[1] );

			if ( false === $value ) {
				return Reason::REASON_ROBOTS_INCOMPLETE;
			}

			// An empty "disallow" allows everything and an empty "allow" says nothing: neither adds a rule. A value that starts with neither "/" nor "*" is ignored.
			if ( null === $value || '' === $value ) {
				continue;
			}

			$sets[ $into ]['bytes'] += strlen( $value );

			if ( count( $sets[ $into ]['rules'] ) >= Limits::ROBOTS_RULES || $sets[ $into ]['bytes'] > self::ENTRY_BYTES ) {
				return Reason::REASON_ROBOTS_INCOMPLETE;
			}

			$sets[ $into ]['rules'][] = array( 'allow' === $field[0] ? 'a' : 'd', $value );
		}

		$chosen = $sets['token']['found'] ? $sets['token'] : ( $sets['star']['found'] ? $sets['star'] : null );

		return null === $chosen ? self::allow_all() : new self( $chosen['rules'], $chosen['delay'] );
	}

	/**
	 * Reads rules that were stored by to_stored(), strictly.
	 *
	 * @param mixed $stored The stored value.
	 */
	public static function from_stored( mixed $stored ): ?self {
		if ( ! is_array( $stored ) || array( 'r', 'd' ) !== array_keys( $stored ) || ! is_array( $stored['r'] ) || ! array_is_list( $stored['r'] ) || ! is_int( $stored['d'] ) || $stored['d'] < 0 || $stored['d'] > 86400 ) {
			return null;
		}

		if ( count( $stored['r'] ) > Limits::ROBOTS_RULES ) {
			return null;
		}

		$rules = array();
		$bytes = 0;

		foreach ( $stored['r'] as $rule ) {
			if ( ! is_array( $rule ) || 2 !== count( $rule ) || ! array_is_list( $rule ) || ! in_array( $rule[0], array( 'a', 'd' ), true ) || ! is_string( $rule[1] ) ) {
				return null;
			}

			$length = strlen( $rule[1] );
			$bytes += $length;

			if ( $length < 1 || $length > Limits::ROBOTS_RULE_BYTES || ( '/' !== $rule[1][0] && '*' !== $rule[1][0] ) || $bytes > self::ENTRY_BYTES ) {
				return null;
			}

			$rules[] = array( $rule[0], $rule[1] );
		}

		return new self( $rules, $stored['d'] );
	}

	/**
	 * The stored form.
	 *
	 * @return array{r: list<array{0: string, 1: string}>, d: int}
	 */
	public function to_stored(): array {
		return array(
			'r' => $this->rules,
			'd' => $this->crawl_delay,
		);
	}

	/**
	 * Whether the address is allowed for the product token: the path and the query of the address as they would be sent.
	 *
	 * @param string $target The path and the query, for example "/a/b?c=d" (see Target::request_target()).
	 * @return bool|null True or false by the rules, null when the match is too complex to decide within the bound (the caller reports "not checked").
	 */
	public function allows( string $target ): ?bool {
		$subject = self::normalize( $target );
		$best    = -1;
		$allow   = true;
		$steps   = 0;

		foreach ( $this->rules as $rule ) {
			$hit = self::matches( $rule[1], $subject, $steps );

			if ( null === $hit ) {
				return null;
			}

			if ( ! $hit ) {
				continue;
			}

			$length = strlen( $rule[1] );
			$grant  = 'a' === $rule[0];

			if ( $length > $best || ( $length === $best && $grant ) ) {
				$best  = $length;
				$allow = $grant;
			}
		}

		return $allow;
	}

	/**
	 * The field and the value of a line, or null for a line that says nothing, or false for a rule line that is too long to be read (the file is then
	 * incomplete: a rule that cannot be read must not be taken for "allowed").
	 *
	 * @param string $line One line of the file.
	 * @return array{0: string, 1: string}|null|false
	 */
	private static function field( string $line ): array|null|false {
		$hash = strpos( $line, '#' );

		if ( false !== $hash ) {
			$line = substr( $line, 0, $hash );
		}

		$line  = trim( $line, " \t\v\f\0" );
		$colon = strpos( $line, ':' );

		if ( false === $colon ) {
			return null;
		}

		$name = strtolower( trim( substr( $line, 0, $colon ), " \t" ) );

		if ( strlen( $line ) > Limits::ROBOTS_LINE_BYTES ) {
			return in_array( $name, self::RULE_FIELDS, true ) ? false : null;
		}

		return array( $name, trim( substr( $line, $colon + 1 ), " \t" ) );
	}

	/**
	 * The user agent of a "user-agent" line: lower case, without a version ("/1.0") or anything after a space.
	 *
	 * @param string $value The value.
	 */
	private static function agent( string $value ): string {
		$value = strtolower( $value );
		$cut   = strcspn( $value, "/ \t" );

		return substr( $value, 0, $cut );
	}

	/**
	 * The crawl delay of a value in whole seconds rounded up, 0 when it is not a plain non-negative number of at most four digits.
	 *
	 * @param string $value The value.
	 */
	private static function delay( string $value ): int {
		return 1 === preg_match( '/\A[0-9]{1,4}(?:\.[0-9]{1,3})?\z/', $value ) ? (int) ceil( (float) $value ) : 0;
	}

	/**
	 * The value of a rule in its comparison form: an empty text for an empty value (it says nothing), null for a value that starts with neither "/" nor
	 * "*" (ignored), false for a value that is too long to keep, else the value with its non-ASCII bytes and escapes normalised.
	 *
	 * @param string $value The value.
	 */
	private static function pattern( string $value ): string|false|null {
		if ( '' === $value ) {
			return '';
		}

		if ( '/' !== $value[0] && '*' !== $value[0] ) {
			return null;
		}

		$value = self::normalize( $value );

		return strlen( $value ) > Limits::ROBOTS_RULE_BYTES ? false : $value;
	}

	/**
	 * The comparison form of a path, a query or a rule value, as RFC 9309 section 2.2.2 asks for both the rule and the address: a byte outside ASCII is
	 * written as its upper-case %XX; a percent-encoded octet that is an UNRESERVED character of RFC 3986 (a letter, a digit, "-", ".", "_", "~") is
	 * unencoded; every other escape stays encoded, with its hex digits in upper case. A reserved character (including "*" and "$") that is written as an
	 * escape therefore stays an escape and is never read as an operator of a rule, and "/%62%61%7A" and "/baz" compare as the same text.
	 *
	 * @param string $text The text.
	 */
	private static function normalize( string $text ): string {
		if ( 1 === preg_match( '/[\x80-\xff]/', $text ) ) {
			$text = (string) preg_replace_callback(
				'/[\x80-\xff]/',
				static fn ( array $found ): string => '%' . strtoupper( bin2hex( $found[0] ) ),
				$text
			);
		}

		if ( ! str_contains( $text, '%' ) ) {
			return $text;
		}

		return (string) preg_replace_callback(
			'/%([0-9A-Fa-f]{2})/',
			static function ( array $found ): string {
				$octet = chr( (int) hexdec( $found[1] ) );

				return 1 === preg_match( '/\A[A-Za-z0-9\-._~]\z/', $octet ) ? $octet : '%' . strtoupper( $found[1] );
			},
			$text
		);
	}

	/**
	 * Whether a rule value matches the start of the subject ("*" is any run, a final "$" ends the address).
	 *
	 * @param string $pattern The rule value.
	 * @param string $subject The path and the query in comparison form.
	 * @param int    $steps   The steps taken so far by this call of allows(); it is raised here.
	 * @return bool|null Null when the bound of steps was passed.
	 */
	private static function matches( string $pattern, string $subject, int &$steps ): ?bool {
		if ( str_ends_with( $pattern, '$' ) ) {
			$pattern = substr( $pattern, 0, -1 );
		} else {
			$pattern .= '*';
		}

		$length = strlen( $pattern );
		$size   = strlen( $subject );
		$at     = 0;
		$pos    = 0;
		$star   = -1;
		$resume = 0;

		while ( $pos < $size ) {
			if ( ++$steps > self::MAX_STEPS ) {
				return null;
			}

			if ( $at < $length && '*' === $pattern[ $at ] ) {
				$star   = $at;
				$resume = $pos;
				++$at;

				continue;
			}

			if ( $at < $length && $pattern[ $at ] === $subject[ $pos ] ) {
				++$at;
				++$pos;

				continue;
			}

			if ( $star >= 0 ) {
				$at = $star + 1;
				++$resume;
				$pos = $resume;

				continue;
			}

			return false;
		}

		while ( $at < $length && '*' === $pattern[ $at ] ) {
			++$at;
		}

		return $at === $length;
	}
}
