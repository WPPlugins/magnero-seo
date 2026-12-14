<?php
/**
 * The allowlist of the addresses the product may talk to.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\Http;

/**
 * The strict list of official addresses a request may go to, as exact host, method and path shape. There is no "any address" and no way to add
 * one at run time: a rule is a host written out in full (never a suffix or a pattern), an HTTP method, a path pattern that allows nothing but the
 * documented path and the query words it may carry. The scheme must be https, the port the default one, and the address holds no user name, no
 * password, no fragment and no control character, so a lookalike (a longer host, a userinfo trick, a second path) never matches.
 *
 * A rule marked "browser" names a page only the administrator's browser is sent to (the Google consent screen): the server never fetches it,
 * so check() refuses it and check_browser() accepts it.
 */
final class HostPolicy {

	/**
	 * Why a request is accepted: nothing to say.
	 */
	public const OK = '';

	/**
	 * The rules: host, method, path pattern, the query words allowed, and whether only a browser may go there.
	 *
	 * @var list<array{host: string, method: string, path: string, query: list<string>, browser: bool}>
	 */
	private readonly array $rules;

	/**
	 * Creates the policy.
	 *
	 * @param list<array{host: string, method: string, path: string, query: list<string>, browser: bool}> $rules The rules.
	 */
	public function __construct( array $rules ) {
		$this->rules = $rules;
	}

	/**
	 * The policy of the Google services of the product: the consent screen, the token endpoint, the revocation endpoint, the Search Console
	 * list of properties and query, the Analytics Admin list of properties and the Analytics Data report, the one URL Inspection POST (the
	 * exact path, no query) and the one PageSpeed Insights GET (the canonical host and path; the query words are the five fixed ones the
	 * typed request writes, each at most once, so the duplicate-query protection stays: one category per request).
	 */
	public static function google(): self {
		return new self(
			array(
				array(
					'host'    => 'accounts.google.com',
					'method'  => 'GET',
					'path'    => '#^/o/oauth2/v2/auth$#D',
					'query'   => array( 'client_id', 'redirect_uri', 'response_type', 'scope', 'access_type', 'state', 'prompt' ),
					'browser' => true,
				),
				array(
					'host'    => 'oauth2.googleapis.com',
					'method'  => 'POST',
					'path'    => '#^/token$#D',
					'query'   => array(),
					'browser' => false,
				),
				array(
					'host'    => 'oauth2.googleapis.com',
					'method'  => 'POST',
					'path'    => '#^/revoke$#D',
					'query'   => array(),
					'browser' => false,
				),
				array(
					'host'    => 'www.googleapis.com',
					'method'  => 'GET',
					'path'    => '#^/webmasters/v3/sites$#D',
					'query'   => array(),
					'browser' => false,
				),
				array(
					'host'    => 'www.googleapis.com',
					'method'  => 'POST',
					'path'    => '#^/webmasters/v3/sites/[A-Za-z0-9._~%-]{1,1500}/searchAnalytics/query$#D',
					'query'   => array(),
					'browser' => false,
				),
				array(
					'host'    => 'analyticsadmin.googleapis.com',
					'method'  => 'GET',
					'path'    => '#^/v1beta/accountSummaries$#D',
					'query'   => array( 'pageSize', 'pageToken' ),
					'browser' => false,
				),
				array(
					'host'    => 'analyticsdata.googleapis.com',
					'method'  => 'POST',
					'path'    => '#^/v1beta/properties/[0-9]{1,20}:runReport$#D',
					'query'   => array(),
					'browser' => false,
				),
				array(
					'host'    => 'searchconsole.googleapis.com',
					'method'  => 'POST',
					'path'    => '#^/v1/urlInspection/index:inspect$#D',
					'query'   => array(),
					'browser' => false,
				),
				array(
					'host'    => 'pagespeedonline.googleapis.com',
					'method'  => 'GET',
					'path'    => '#^/pagespeedonline/v5/runPagespeed$#D',
					'query'   => array( 'url', 'strategy', 'category', 'fields', 'key' ),
					'browser' => false,
				),
			)
		);
	}

	/**
	 * The policy of IndexNow: the one fixed notification endpoint (a POST of the JSON document, no query) and, when the site's own host and the path
	 * of its key file are given in the plain shape, one GET of exactly that file on exactly that host (no query). There is no other rule: not
	 * another path of the endpoint, not another path of the site, not a redirect target. A host or a path that is not in the plain shape (or a site
	 * host that is the endpoint's own) leaves the key file rule out, so the check of the key file is refused rather than widened.
	 *
	 * @param string $site_host The host of the configured home address, lower case.
	 * @param string $key_path  The path of the key file, for example /0123456789abcdef0123456789abcdef.txt or /blog/<key>.txt.
	 */
	public static function indexnow( string $site_host, string $key_path ): self {
		$rules = array(
			array(
				'host'    => 'api.indexnow.org',
				'method'  => 'POST',
				'path'    => '#^/indexnow$#D',
				'query'   => array(),
				'browser' => false,
			),
		);

		if ( 1 === preg_match( '/\A[a-z0-9.-]{1,253}\z/D', $site_host ) && 'api.indexnow.org' !== $site_host && 1 === preg_match( '#\A/[A-Za-z0-9._~%/-]{1,300}\z#D', $key_path ) && 1 !== preg_match( '#(?:\A|/)\.{1,2}(?:/|\z)#', $key_path ) && ! str_contains( $key_path, '//' ) ) {
			$rules[] = array(
				'host'    => $site_host,
				'method'  => 'GET',
				'path'    => '#^' . preg_quote( $key_path, '#' ) . '$#D',
				'query'   => array(),
				'browser' => false,
			);
		}

		return new self( $rules );
	}

	/**
	 * The policy of a request the server sends: the reason it is refused, or OK.
	 *
	 * @param string $method GET or POST.
	 * @param string $url    The absolute address.
	 * @return string OK, or one of: scheme, host, port, userinfo, fragment, path, query, method, browser_only.
	 */
	public function check( string $method, string $url ): string {
		return $this->judge( $method, $url, false );
	}

	/**
	 * The policy of an address the administrator's browser is sent to (a redirect): the reason it is refused, or OK.
	 *
	 * @param string $url The absolute address.
	 * @return string OK, or one of the reasons of check().
	 */
	public function check_browser( string $url ): string {
		return $this->judge( 'GET', $url, true );
	}

	/**
	 * Judges one address.
	 *
	 * @param string $method  GET or POST.
	 * @param string $url     The absolute address.
	 * @param bool   $browser Whether a browser is the one that goes there.
	 * @return string OK, or one of the reasons of check().
	 */
	private function judge( string $method, string $url, bool $browser ): string {
		if ( strlen( $url ) > 4096 || 1 === preg_match( '/[\x00-\x20\x7f-\xff\\\\]/', $url ) ) {
			return 'path';
		}

		if ( ! str_starts_with( $url, 'https://' ) ) {
			return 'scheme';
		}

		if ( str_contains( $url, '#' ) ) {
			return 'fragment';
		}

		// Authority, path and query, each in the one plain shape; a user name, a password, a second host or an odd port cannot fit the authority.
		if ( 1 !== preg_match( '#^https://([a-z0-9.-]{1,253})(?::([0-9]{1,5}))?(/[^?]*)?(?:\?(.*))?$#D', $url, $parts ) ) {
			return str_contains( explode( '/', substr( $url, 8 ), 2 )[0], '@' ) ? 'userinfo' : 'host';
		}

		if ( '' !== ( $parts[2] ?? '' ) && '443' !== $parts[2] ) {
			return 'port';
		}

		$host = $parts[1];
		$path = $parts[3] ?? '';
		$seen = array();

		foreach ( $this->rules as $rule ) {
			if ( $rule['host'] === $host ) {
				$seen[] = $rule;
			}
		}

		if ( array() === $seen ) {
			return 'host';
		}

		$failure = 'path';

		foreach ( $seen as $rule ) {
			if ( 1 !== preg_match( $rule['path'], $path ) ) {
				continue;
			}

			if ( $rule['method'] !== $method ) {
				if ( 'path' === $failure ) {
					$failure = 'method';
				}
				continue;
			}

			if ( $rule['browser'] !== $browser ) {
				if ( $rule['browser'] && ( 'path' === $failure || 'method' === $failure ) ) {
					$failure = 'browser_only';
				}
				continue;
			}

			if ( $this->query_allowed( $parts[4] ?? '', $rule['query'] ) ) {
				return self::OK;
			}

			$failure = 'query';
		}

		return $failure;
	}

	/**
	 * Whether a query string carries only words the rule allows, each once and each with a plain value.
	 *
	 * @param string   $query   The query string without the question mark.
	 * @param string[] $allowed The words the rule allows.
	 */
	private function query_allowed( string $query, array $allowed ): bool {
		if ( '' === $query ) {
			return true;
		}

		$words = array();

		foreach ( explode( '&', $query ) as $pair ) {
			$at   = strpos( $pair, '=' );
			$word = false === $at ? $pair : substr( $pair, 0, $at );

			if ( ! in_array( $word, $allowed, true ) || isset( $words[ $word ] ) ) {
				return false;
			}

			$words[ $word ] = true;
		}

		return true;
	}
}
