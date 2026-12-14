<?php
/**
 * The verification codes of the search engines and services that can be checked with a tag on the home page.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Technical;

/**
 * Five providers and the fixed name of the meta tag each one reads on the home page of a site. The names are a closed list (there is no tag name, no attribute and no
 * markup that a caller can give), and a code is only a value: ASCII letters and digits and the characters . _ ~ + / = -, at most Limits::VERIFICATION_CODE_BYTES bytes. A code with
 * a space or another control character, a quote, an angle bracket, an ampersand (which would start an entity), a semicolon, a hash sign, a backslash or any non ASCII
 * character is refused, never repaired. An empty code means "no tag" and the tag is not written. The limit and the character set are a product policy for a value that goes into
 * one attribute; they are not a protocol of any provider. This class only names tags and checks values: it verifies nothing, requests nothing and says nothing about whether
 * an account is verified. Google's HTML tag method is for URL-prefix properties; a domain property needs a DNS record, which this feature does not provide.
 *
 *  - google: google-site-verification (Google Search Console)
 *  - bing: msvalidate.01 (Bing Webmaster Tools)
 *  - yandex: yandex-verification (Yandex Webmaster)
 *  - pinterest: p:domain_verify (Pinterest)
 *  - baidu: baidu-site-verification (Baidu Search Resource Platform)
 *
 * The exact tag names of Pinterest and Baidu are the ones the public metadata table of another SEO plugin publishes (Yoast SEO), next to the help pages of the providers
 * that describe the HTML tag method; no account of any provider was used to check them. Pure.
 */
final class Verification {

	/**
	 * The name of the meta tag of each provider.
	 */
	public const PROVIDERS = array(
		'google'    => 'google-site-verification',
		'bing'      => 'msvalidate.01',
		'yandex'    => 'yandex-verification',
		'pinterest' => 'p:domain_verify',
		'baidu'     => 'baidu-site-verification',
	);

	/**
	 * The name of each provider as a person reads it.
	 */
	public const LABELS = array(
		'google'    => 'Google Search Console',
		'bing'      => 'Bing Webmaster Tools',
		'yandex'    => 'Yandex Webmaster',
		'pinterest' => 'Pinterest',
		'baidu'     => 'Baidu',
	);

	/**
	 * Why a code is refused, as a fixed word, or null when it is acceptable. The empty code is acceptable (it removes the tag).
	 *
	 * @param string $code The code.
	 */
	public static function issue( string $code ): ?string {
		if ( strlen( $code ) > Limits::VERIFICATION_CODE_BYTES ) {
			return 'too_long';
		}

		return '' === $code || 1 === preg_match( '/\A[A-Za-z0-9._~+\/=-]+\z/D', $code ) ? null : 'invalid_characters';
	}

	/**
	 * The tags to write, in the fixed order of the providers: only the providers that have a code that is acceptable and not empty.
	 *
	 * @param array<string, string> $codes The code of each provider, by its key.
	 * @return list<array{name: string, content: string}>
	 */
	public static function tags( array $codes ): array {
		$tags = array();

		foreach ( self::PROVIDERS as $provider => $name ) {
			$code = $codes[ $provider ] ?? '';

			if ( is_string( $code ) && '' !== $code && null === self::issue( $code ) ) {
				$tags[] = array(
					'name'    => $name,
					'content' => $code,
				);
			}
		}

		return $tags;
	}
}
