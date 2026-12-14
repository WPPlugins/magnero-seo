<?php
/**
 * Reads the robots directives of a robots meta tag and of an X-Robots-Tag header.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Diagnostics;

/**
 * The directive words of a "robots" meta tag content or of one X-Robots-Tag header value, as the live checks need them: whether the page asks not to be indexed (noindex, or
 * none) and not to have its links followed (nofollow, or none). A value may start with the name of a crawler ("googlebot: noindex, nofollow") and may switch to another one later
 * in the list; a word that is a directive is never taken for a crawler name ("unavailable_after: ..." is a directive with a value). Only the directives for every crawler and for
 * Googlebot and Bingbot count towards the answer; a directive for any other named crawler is not this page's answer for a generic visitor.
 *
 * It reads the directives that exist and says nothing about the ones that do not: a header that was not read is not "no directive" (the caller keeps the two apart). Pure.
 */
final class RobotsTokens {

	/**
	 * The words that are directives and therefore never the name of a crawler.
	 */
	private const DIRECTIVES = array( 'all', 'none', 'noindex', 'nofollow', 'index', 'follow', 'noarchive', 'nosnippet', 'notranslate', 'noimageindex', 'nocache', 'nositelinkssearchbox', 'indexifembedded', 'unavailable_after', 'max-snippet', 'max-image-preview', 'max-video-preview' );

	/**
	 * The crawlers whose directives count: every crawler (the empty name), Googlebot and Bingbot.
	 */
	private const AGENTS = array( '', 'googlebot', 'bingbot' );

	/**
	 * The most directive words kept of one value.
	 */
	private const TOKENS_MAX = 50;

	/**
	 * Whether the values ask not to index and not to follow.
	 *
	 * @param string[] $values The contents of robots meta tags, or the values of the X-Robots-Tag headers.
	 * @return array{noindex: bool, nofollow: bool}
	 */
	public static function effective( array $values ): array {
		$noindex  = false;
		$nofollow = false;

		foreach ( $values as $value ) {
			foreach ( self::parse( (string) $value ) as $agent => $words ) {
				if ( ! in_array( (string) $agent, self::AGENTS, true ) ) {
					continue;
				}

				foreach ( $words as $word ) {
					if ( 'noindex' === $word || 'none' === $word ) {
						$noindex = true;
					}

					if ( 'nofollow' === $word || 'none' === $word ) {
						$nofollow = true;
					}
				}
			}
		}

		return array(
			'noindex'  => $noindex,
			'nofollow' => $nofollow,
		);
	}

	/**
	 * The directive words of one value, by crawler name ('' for every crawler).
	 *
	 * @param string $value The content of a meta tag or the value of one header.
	 * @return array<string, string[]>
	 */
	public static function parse( string $value ): array {
		$agent = '';
		$out   = array();
		$kept  = 0;

		foreach ( explode( ',', $value ) as $part ) {
			$part = trim( $part );

			if ( 1 === preg_match( '/\A([A-Za-z][A-Za-z0-9_\-]*)[ \t]*:[ \t]*(.*)\z/s', $part, $found ) && ! in_array( strtolower( $found[1] ), self::DIRECTIVES, true ) ) {
				$agent = strtolower( $found[1] );
				$part  = trim( $found[2] );
			}

			if ( '' === $part ) {
				continue;
			}

			$word = strtolower( trim( explode( ':', $part, 2 )[0] ) );

			if ( '' === $word ) {
				continue;
			}

			$out[ $agent ][] = $word;

			++$kept;

			if ( $kept >= self::TOKENS_MAX ) {
				break;
			}
		}

		return $out;
	}
}
