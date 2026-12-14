<?php
/**
 * What the 404 monitor keeps of a request: a normalised path, and only when nothing excludes it.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\NotFound;

use MagneroSEO\Domain\Redirects\Request;
use MagneroSEO\Domain\Redirects\Rule;

/**
 * What the 404 monitor keeps of a request that ended in a 404: the canonical path, and only when nothing excludes it. Pure.
 *
 * Steps (the first refusal ends it; Observation names the reason): Request::parse() reads the request (GET or HEAD, an origin-form target with ASCII
 * path bytes, no endpoint of WordPress); the path is at most MAX_PATH_BYTES; Privacy; Bots (while that exclusion is on); the owner's exclusion
 * lists on the path below the home path (Exclusions). The query is never part of the answer, and the referrer, cookies, address and user agent are
 * not kept (the user agent is only judged by Bots).
 */
final class Policy {

	/**
	 * The longest canonical path, in bytes, that is recorded; a longer one is not stored (it is not cut). The table column is wider
	 * (2048), so a row can never be refused by the database for its length, and an attack with long paths cannot grow the table by
	 * more than this much a row.
	 */
	public const MAX_PATH_BYTES = 512;

	/**
	 * Judges one request.
	 *
	 * @param mixed           $method      The request method as received, any type.
	 * @param mixed           $uri         The request target as received (REQUEST_URI), any type.
	 * @param string          $home_url    The absolute home URL of the site, with its path.
	 * @param string          $rest_prefix The REST prefix of the site, "" for none.
	 * @param mixed           $user_agent  The user agent as received, any type; judged and dropped.
	 * @param MonitorSettings $settings    The settings of the monitor.
	 */
	public static function observe( mixed $method, mixed $uri, string $home_url, string $rest_prefix, mixed $user_agent, MonitorSettings $settings ): Observation {
		$request = Request::parse( $method, $uri, $home_url, $rest_prefix );

		if ( null === $request ) {
			return Observation::skip( Observation::REQUEST );
		}

		$path = $request->canonical_path;

		if ( strlen( $path ) > self::MAX_PATH_BYTES ) {
			return Observation::skip( Observation::TOO_LONG );
		}

		if ( Privacy::is_sensitive( $path ) ) {
			return Observation::skip( Observation::SENSITIVE );
		}

		if ( $settings->exclude_bots() && Bots::is_bot( $user_agent ) ) {
			return Observation::skip( Observation::BOT );
		}

		$excluded = Exclusions::reason( self::site_path( $path, $home_url ), $settings );

		if ( null !== $excluded ) {
			return Observation::skip( $excluded );
		}

		return Observation::record( $path, Rule::hash_for( $path ) );
	}

	/**
	 * The path below the home path, with a leading slash: the path the owner thinks of when writing an exclusion. A site in "/blog/"
	 * has its requests at "/blog/..."; the home path is taken off for the exclusion lists only, never for what is stored (a redirect
	 * rule made from an entry needs the full path). Without a readable home path, the path is returned as it is. Public because the same form is what an
	 * address that the owner ignores is stored in (the management service turns a logged path into it).
	 *
	 * @param string $path     The canonical request path.
	 * @param string $home_url The absolute home URL of the site.
	 */
	public static function site_path( string $path, string $home_url ): string {
		if ( 1 !== preg_match( '#\A[A-Za-z][A-Za-z0-9+.-]*://[^/?\#]*(/[^?\#]*)?#', $home_url, $found ) || ! isset( $found[1] ) ) {
			return $path;
		}

		$canonical = Rule::canonical_escapes( $found[1] );

		if ( null === $canonical ) {
			return $path;
		}

		$home = rtrim( $canonical, '/' ) . '/';

		return '/' !== $home && str_starts_with( $path, $home ) ? '/' . substr( $path, strlen( $home ) ) : $path;
	}
}
