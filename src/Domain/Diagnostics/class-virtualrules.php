<?php
/**
 * The virtual robots.txt rules an administrator authored, parsed with a strict grammar.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Diagnostics;

use MagneroSEO\Domain\Url;

/**
 * The plain text of the rules the site adds to the robots.txt that WordPress generates (TEC-02), reduced to a strictly accepted grammar and written back in one canonical
 * form. Nothing here touches a file: the text is added to the virtual robots.txt through the "robots_txt" filter (RobotsComposer), and a physical robots.txt of the web server
 * is never read, written or replaced by it.
 *
 * What is accepted (the field names are read without case and written as shown), at most Limits::RULES_BYTES bytes of valid UTF-8, Limits::RULES_LINES lines and
 * Limits::RULE_LINE_BYTES bytes a line:
 *
 *  - blank lines (kept as one blank line between groups) and comment lines ("# text", at most 512 bytes; a comment that imitates the ownership markers of the product is refused);
 *  - "User-agent: *" or "User-agent: Token" (a token is a letter followed by up to 63 letters, digits, hyphens and underscores: the product token of a crawler);
 *  - "Disallow: path" and "Allow: path" after at least one user-agent line, the path empty (a Disallow with no path allows everything) or starting with "/" or "*", written
 *    with ASCII letters, digits and the characters - . _ ~ ! $ & ( ) * + , ; = : @ / % ? only, every "%" starting a valid percent escape (write any other byte percent-encoded);
 *  - "Crawl-delay: n", a whole number of seconds from 1 to 30 (a hint some crawlers read; Google ignores it);
 *  - "Sitemap: address", an absolute credential-free http or https address (Url::sanitize()); the Sitemap lines are kept once each, in order, after the groups.
 *
 * Everything else is refused, never repaired and never dropped: an unknown directive, a line without a colon, an inline comment, a character of markup, a control character
 * (a NUL byte, a bell, an escape; a tab is only white space), a path with a space or a raw non-ASCII byte, a rule before any user-agent line. An input that has any issue has no
 * rules: the whole text is refused (the issues name the line and a fixed code), so a half accepted file can never be applied.
 *
 * Pure: it reads no setting, request, clock or global.
 */
final class VirtualRules {

	/**
	 * The comment lines that mark the block of the product in a robots.txt: an authored comment may not look like them.
	 */
	public const MARK_BEGIN = '# BEGIN Magnero SEO virtual rules';
	public const MARK_END   = '# END Magnero SEO virtual rules';

	/**
	 * The most bytes of one comment line and the most Sitemap lines.
	 */
	private const COMMENT_BYTES = 512;
	private const SITEMAP_MAX   = 20;

	/**
	 * Creates the rules; parse() and empty() are the way in.
	 *
	 * @param string   $text       The canonical text, empty for no rules, otherwise ending with one line feed.
	 * @param int      $directives How many directive lines (user-agent, allow, disallow, crawl-delay and sitemap) it has.
	 * @param string[] $sitemaps   The Sitemap addresses it names.
	 */
	private function __construct(
		public readonly string $text,
		public readonly int $directives,
		public readonly array $sitemaps,
	) {
	}

	/**
	 * No rules at all.
	 */
	public static function empty(): self {
		return new self( '', 0, array() );
	}

	/**
	 * Whether there is no text.
	 */
	public function is_empty(): bool {
		return '' === $this->text;
	}

	/**
	 * The SHA-256 of the canonical text, 64 lower-case hexadecimal characters.
	 */
	public function digest(): string {
		return hash( 'sha256', $this->text );
	}

	/**
	 * The rules of a stored canonical text, null when the text is not exactly what this class writes.
	 *
	 * @param string $text The stored text.
	 */
	public static function from_stored( string $text ): ?self {
		$read = self::parse( $text );

		return null !== $read['rules'] && $read['rules']->text === $text ? $read['rules'] : null;
	}

	/**
	 * Parses an authored text.
	 *
	 * @param string $input The text as typed or fetched.
	 * @return array{rules: self|null, issues: array<int, array{line: int, code: string}>} The rules (null when anything was refused) and the refusals.
	 */
	public static function parse( string $input ): array {
		if ( strlen( $input ) > Limits::RULES_BYTES ) {
			return self::refused( array( array( 0, 'too_large' ) ) );
		}

		if ( ! mb_check_encoding( $input, 'UTF-8' ) ) {
			return self::refused( array( array( 0, 'bad_encoding' ) ) );
		}

		if ( str_starts_with( $input, "\xEF\xBB\xBF" ) ) {
			$input = substr( $input, 3 );
		}

		if ( 1 === preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $input ) ) {
			return self::refused( array( array( 0, 'control_character' ) ) );
		}

		$lines = preg_split( '/\r\n|\r|\n/', $input );

		if ( ! is_array( $lines ) || count( $lines ) > Limits::RULES_LINES + 1 ) {
			return self::refused( array( array( 0, 'too_many_lines' ) ) );
		}

		$out      = array();
		$issues   = array();
		$sitemaps = array();
		$agent    = false;
		$count    = 0;

		foreach ( $lines as $index => $raw ) {
			$number = $index + 1;
			$line   = trim( $raw, " \t" );

			if ( '' === $line ) {
				if ( array() !== $out && '' !== end( $out ) ) {
					$out[] = '';
				}

				continue;
			}

			$problem = self::line( $line, $agent, $out, $sitemaps );

			if ( '' !== $problem ) {
				$issues[] = array( $number, $problem );

				continue;
			}

			if ( '#' !== $line[0] ) {
				++$count;
			}
		}

		if ( $count > Limits::RULES_LINES ) {
			$issues[] = array( 0, 'too_many_lines' );
		}

		if ( array() !== $issues ) {
			return self::refused( $issues );
		}

		while ( array() !== $out && '' === end( $out ) ) {
			array_pop( $out );
		}

		if ( array() !== $sitemaps ) {
			if ( array() !== $out ) {
				$out[] = '';
			}

			foreach ( $sitemaps as $address ) {
				$out[] = 'Sitemap: ' . $address;
			}
		}

		$text = array() === $out ? '' : implode( "\n", $out ) . "\n";

		if ( strlen( $text ) > Limits::RULES_BYTES ) {
			return self::refused( array( array( 0, 'too_large' ) ) );
		}

		return array(
			'rules'  => new self( $text, $count, $sitemaps ),
			'issues' => array(),
		);
	}

	/**
	 * Judges one non-blank line and adds its canonical form to the output.
	 *
	 * @param string   $line     The trimmed line.
	 * @param bool     $agent    Whether a user-agent line was seen (updated).
	 * @param string[] $out      The canonical lines so far (updated).
	 * @param string[] $sitemaps The Sitemap addresses so far (updated).
	 * @return string An empty text when the line is accepted, the fixed code of the refusal otherwise.
	 */
	private static function line( string $line, bool &$agent, array &$out, array &$sitemaps ): string {
		if ( strlen( $line ) > Limits::RULE_LINE_BYTES ) {
			return 'line_too_long';
		}

		if ( 1 === preg_match( '/[<>"`]/', $line ) ) {
			return 'markup_character';
		}

		if ( '#' === $line[0] ) {
			$comment = trim( substr( $line, 1 ), " \t" );

			if ( strlen( $comment ) > self::COMMENT_BYTES ) {
				return 'line_too_long';
			}

			if ( 1 === preg_match( '/\A(?:BEGIN|END)\s+Magnero\s+SEO/i', $comment ) ) {
				return 'reserved_comment';
			}

			$out[] = '' === $comment ? '#' : '# ' . $comment;

			return '';
		}

		$colon = strpos( $line, ':' );

		if ( false === $colon ) {
			return 'no_colon';
		}

		$field = strtolower( rtrim( substr( $line, 0, $colon ), " \t" ) );
		$value = trim( substr( $line, $colon + 1 ), " \t" );

		if ( str_contains( $value, '#' ) ) {
			return 'inline_comment';
		}

		return match ( $field ) {
			'user-agent' => self::user_agent( $value, $agent, $out ),
			'allow', 'disallow' => self::rule( $field, $value, $agent, $out ),
			'crawl-delay' => self::delay( $value, $agent, $out ),
			'sitemap' => self::sitemap( $value, $sitemaps ),
			default => 'unsupported_directive',
		};
	}

	/**
	 * A user-agent line.
	 *
	 * @param string   $value The token.
	 * @param bool     $agent Whether a user-agent line was seen (updated).
	 * @param string[] $out   The canonical lines so far (updated).
	 */
	private static function user_agent( string $value, bool &$agent, array &$out ): string {
		if ( 1 !== preg_match( '/\A(?:\*|[A-Za-z][A-Za-z0-9_\-]{0,63})\z/D', $value ) ) {
			return 'bad_agent';
		}

		// A user-agent line after a rule opens a new group: one blank line keeps the groups apart. Consecutive user-agent lines belong to one group.
		$last = array() === $out ? '' : (string) end( $out );

		if ( '' !== $last && ! str_starts_with( $last, 'User-agent:' ) && '#' !== $last[0] ) {
			$out[] = '';
		}

		$agent = true;
		$out[] = 'User-agent: ' . $value;

		return '';
	}

	/**
	 * An allow or disallow line.
	 *
	 * @param string   $field allow or disallow.
	 * @param string   $value The path.
	 * @param bool     $agent Whether a user-agent line was seen.
	 * @param string[] $out   The canonical lines so far (updated).
	 */
	private static function rule( string $field, string $value, bool $agent, array &$out ): string {
		if ( ! $agent ) {
			return 'rule_without_agent';
		}

		if ( '' !== $value && ( ( '/' !== $value[0] && '*' !== $value[0] ) || 1 !== preg_match( '/\A[A-Za-z0-9\-._~!$&()*+,;=:@\/%?]+\z/D', $value ) || 1 === preg_match( '/%(?![0-9A-Fa-f]{2})/', $value ) ) ) {
			return 'bad_path';
		}

		$out[] = rtrim( ( 'allow' === $field ? 'Allow: ' : 'Disallow: ' ) . $value );

		return '';
	}

	/**
	 * A crawl-delay line.
	 *
	 * @param string   $value The number of seconds.
	 * @param bool     $agent Whether a user-agent line was seen.
	 * @param string[] $out   The canonical lines so far (updated).
	 */
	private static function delay( string $value, bool $agent, array &$out ): string {
		if ( ! $agent ) {
			return 'rule_without_agent';
		}

		if ( 1 !== preg_match( '/\A[0-9]{1,2}\z/', $value ) || (int) $value < 1 || (int) $value > 30 ) {
			return 'bad_number';
		}

		$out[] = 'Crawl-delay: ' . (int) $value;

		return '';
	}

	/**
	 * A sitemap line: kept once, in order, and written after the groups.
	 *
	 * @param string   $value    The address.
	 * @param string[] $sitemaps The Sitemap addresses so far (updated).
	 */
	private static function sitemap( string $value, array &$sitemaps ): string {
		$address = Url::sanitize( $value );

		if ( null === $address || $address !== $value ) {
			return 'bad_sitemap';
		}

		if ( in_array( $address, $sitemaps, true ) ) {
			return '';
		}

		if ( count( $sitemaps ) >= self::SITEMAP_MAX ) {
			return 'too_many_sitemaps';
		}

		$sitemaps[] = $address;

		return '';
	}

	/**
	 * The answer of a refused input.
	 *
	 * @param array<int, array{0: int, 1: string}> $issues The line numbers and codes.
	 * @return array{rules: null, issues: array<int, array{line: int, code: string}>}
	 */
	private static function refused( array $issues ): array {
		$list = array();

		foreach ( array_slice( $issues, 0, 20 ) as $issue ) {
			$list[] = array(
				'line' => $issue[0],
				'code' => $issue[1],
			);
		}

		return array(
			'rules'  => null,
			'issues' => $list,
		);
	}
}
