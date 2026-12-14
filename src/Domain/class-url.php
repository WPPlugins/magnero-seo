<?php
/**
 * Pure URL rules shared by validation and the resolver.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain;

/**
 * Pure URL rules shared by meta validation, settings validation and the resolver.
 */
final class Url {

	/**
	 * The sitemap gate writes only locations shorter than 2048 characters, so stored URLs stop at 2047.
	 */
	public const MAX_LENGTH = 2047;

	/**
	 * Returns the trimmed URL when it is an absolute, credential-free http(s) URL, null otherwise.
	 *
	 * @param mixed $value Candidate URL, any type.
	 */
	public static function sanitize( mixed $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}

		$url = trim( $value );

		if ( '' === $url || ! mb_check_encoding( $url, 'UTF-8' ) || mb_strlen( $url, 'UTF-8' ) > self::MAX_LENGTH ) {
			return null;
		}

		// ASCII whitespace/control bytes and the characters that break out of attributes or inline scripts.
		if ( preg_match( '/[\x00-\x20\x7F<>"\\\\`]/', $url ) === 1 ) {
			return null;
		}

		// Unicode controls, format characters (bidi overrides, zero-width) and separators.
		if ( preg_match( '/[\p{Cc}\p{Cf}\p{Z}]/u', $url ) === 1 ) {
			return null;
		}

		if ( preg_match( '#^https?://#i', $url ) !== 1 ) {
			return null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Domain stays WordPress-free; only absolute http(s) URLs reach this point, where wp_parse_url() differs from parse_url() only for protocol-relative input, which is rejected above.
		$parts = parse_url( $url );

		if ( ! is_array( $parts ) || ! isset( $parts['host'] ) || '' === $parts['host'] ) {
			return null;
		}

		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return null;
		}

		if ( ! in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), array( 'http', 'https' ), true ) ) {
			return null;
		}

		$host = $parts['host'];

		if ( str_contains( $host, '..' ) || preg_match( '/^[\p{L}\p{N}](?:[\p{L}\p{N}\-.]*[\p{L}\p{N}])?$/u', $host ) !== 1 ) {
			return null;
		}

		return $url;
	}

	/**
	 * Whether sanitize() accepts the value.
	 *
	 * @param mixed $value Candidate URL, any type.
	 */
	public static function is_valid( mixed $value ): bool {
		return self::sanitize( $value ) !== null;
	}

	/**
	 * URL of page $page of an archive that starts at $base. Page one is the base itself.
	 *
	 * @param string $base            Absolute URL of page one.
	 * @param int    $page            Page number, 1-based.
	 * @param bool   $pretty          Whether the site uses pretty permalinks.
	 * @param bool   $trailing_slash  Whether pretty permalinks end with a slash.
	 * @param string $pagination_base The rewrite pagination base ("page").
	 */
	public static function paged( string $base, int $page, bool $pretty, bool $trailing_slash, string $pagination_base = 'page' ): string {
		if ( $page <= 1 ) {
			return $base;
		}

		$base = (string) preg_replace( '/#.*$/s', '', $base );

		if ( $pretty && ! str_contains( $base, '?' ) ) {
			$path = rtrim( $base, '/' ) . '/' . $pagination_base . '/' . $page;

			return $trailing_slash ? $path . '/' : $path;
		}

		$base = (string) preg_replace( '/([?&])paged=[^&]*(&|$)/', '$1', $base );
		$base = rtrim( $base, '?&' );

		return $base . ( str_contains( $base, '?' ) ? '&' : '?' ) . 'paged=' . $page;
	}
}
