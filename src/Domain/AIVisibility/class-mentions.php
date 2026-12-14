<?php
/**
 * What a sample's answer is searched for.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AIVisibility;

/**
 * Two small pure readers of the text of a model's answer, both deliberately weak and both said to be:
 *
 *  - count(): how many times each brand name occurs as a WORD in the answer (the text compared without regard to case). An occurrence is not a recommendation, not a positive opinion and not a ranking; it is a word that
 *    occurs in one answer of one model to one prompt at one time.
 *  - urls(): the addresses that the ANSWER names, as plain text, at most Limits::URLS_MAX, each at most 200 characters, no repeat. They are what the model said, not what is true: they are never fetched, opened, followed,
 *    shortened, resolved or checked, and are shown as "reported by the model, unverified".
 */
final class Mentions {

	/**
	 * How many times each brand occurs in a text.
	 *
	 * @param string $text   The text of the answer.
	 * @param array  $brands The brand names.
	 * @return list<array{brand: string, count: int}>
	 *
	 * @phpstan-param list<string> $brands
	 */
	public static function count( string $text, array $brands ): array {
		$haystack = mb_strtolower( $text, 'UTF-8' );
		$rows     = array();

		foreach ( $brands as $brand ) {
			$needle = mb_strtolower( $brand, 'UTF-8' );
			$rows[] = array(
				'brand' => $brand,
				'count' => '' === $needle ? 0 : mb_substr_count( $haystack, $needle, 'UTF-8' ),
			);
		}

		return $rows;
	}

	/**
	 * The addresses an answer names, as text.
	 *
	 * @param string $text The text of the answer.
	 * @return list<string>
	 */
	public static function urls( string $text ): array {
		if ( 1 > (int) preg_match_all( '#https?://[^\s<>"\'`\\\\\]\)]{1,200}#iu', $text, $found ) ) {
			return array();
		}

		$urls = array();

		foreach ( $found[0] as $candidate ) {
			$url = rtrim( $candidate, '.,;:!?' );

			if ( strlen( $url ) > 200 ) {
				$url = function_exists( 'mb_strcut' ) ? mb_strcut( $url, 0, 200, 'UTF-8' ) : substr( $url, 0, 200 );
				$url = rtrim( $url, '.,;:!?' );
			}

			if ( '' !== $url && ! in_array( $url, $urls, true ) ) {
				$urls[] = $url;
			}

			if ( count( $urls ) >= Limits::URLS_MAX ) {
				break;
			}
		}

		return $urls;
	}
}
