<?php
/**
 * Bot detection of the 404 monitor, from the user agent of one request, without storing it.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\NotFound;

/**
 * Whether a request comes from a crawler or a script, from its user agent: a case-insensitive search for the words of a fixed list in the first 256
 * bytes. A missing, empty or non-text user agent counts as a bot. Only a yes or a no leaves the class; the user agent is never stored. A heuristic
 * (a bot can name itself anything); the owner's exclusions and the capacity limit bound the rest. Pure.
 */
final class Bots {

	/**
	 * How many bytes of the user agent are looked at.
	 */
	public const LOOKED_AT_BYTES = 256;

	/**
	 * The words that mark a crawler or a script.
	 */
	public const WORDS = array(
		'bot',
		'crawl',
		'spider',
		'slurp',
		'archiver',
		'scrape',
		'scan',
		'monitor',
		'check',
		'fetch',
		'probe',
		'headless',
		'phantomjs',
		'lighthouse',
		'pingdom',
		'facebookexternalhit',
		'curl/',
		'wget',
		'python',
		'go-http-client',
		'java/',
		'libwww',
		'httpclient',
		'okhttp',
		'node-fetch',
		'axios',
		'nikto',
		'sqlmap',
		'masscan',
		'zgrab',
	);

	/**
	 * Whether the request is, or may be, a crawler or a script.
	 *
	 * @param mixed $user_agent The user agent as the server received it, any type.
	 */
	public static function is_bot( mixed $user_agent ): bool {
		if ( ! is_string( $user_agent ) ) {
			return true;
		}

		$agent = strtolower( substr( trim( $user_agent ), 0, self::LOOKED_AT_BYTES ) );

		if ( '' === $agent ) {
			return true;
		}

		foreach ( self::WORDS as $word ) {
			if ( str_contains( $agent, $word ) ) {
				return true;
			}
		}

		return false;
	}
}
