<?php
/**
 * The record behind the "found SEO data of another plugin" notice: what was found, when, and what the person dismissed.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Portability;

/**
 * One small stored document (OwnedData::OPTION_IMPORT_HINT): the result of the last cheap look for the data of Yoast SEO, Rank Math, SEOPress or All in One SEO that this site has and the product
 * does not have yet, the moment of that look, and the sources whose notice the person dismissed. It is a cache and a preference, never a fact of an import: an import plans from its own proven reads.
 *
 * The document is {"v":1,"checked":<unix time>,"found":{"<provider>":<posts>},"dismissed":["<provider>"]}. A count is the number of posts that hold a value of the source and no document of
 * the product (stopping at COUNT_CAP), or UNKNOWN_COUNT when the source holds posts in a place that is not counted (All in One SEO keeps them in a table). A document that does not read this way
 * is an empty one, never repaired. Pure: nothing is read, written or hooked here.
 */
final class ImportHint {

	/**
	 * The version of the document.
	 */
	public const VERSION = 1;

	/**
	 * The count of a source that has posts that are not counted.
	 */
	public const UNKNOWN_COUNT = -1;

	/**
	 * The most posts one count reads.
	 */
	public const COUNT_CAP = 5000;

	/**
	 * How long a look is kept before the next screen looks again, in seconds.
	 */
	public const LIFETIME = 3600;

	/**
	 * The most bytes of a stored document that are read at all.
	 */
	private const MAX_BYTES = 2048;

	/**
	 * The post meta keys that mark a post of a source as having SEO data worth importing (its title, description and focus keyphrase), by source. A source that is not here is looked for
	 * by its reader and has no count.
	 */
	private const POST_KEYS = array(
		Provider::YOAST    => array( '_yoast_wpseo_title', '_yoast_wpseo_metadesc', '_yoast_wpseo_focuskw' ),
		Provider::RANKMATH => array( 'rank_math_title', 'rank_math_description', 'rank_math_focus_keyword' ),
		Provider::SEOPRESS => array( '_seopress_titles_title', '_seopress_titles_desc', '_seopress_analysis_target_kw' ),
	);

	/**
	 * The meta keys of a source that are counted, empty for a source that has none.
	 *
	 * @param string $provider A Provider identifier.
	 * @return list<string>
	 */
	public static function post_keys( string $provider ): array {
		return self::POST_KEYS[ $provider ] ?? array();
	}

	/**
	 * An empty document: nothing found, never looked, nothing dismissed.
	 *
	 * @return array{checked: int, found: array<string, int>, dismissed: list<string>}
	 */
	public static function blank(): array {
		return array(
			'checked'   => 0,
			'found'     => array(),
			'dismissed' => array(),
		);
	}

	/**
	 * Reads the stored text; a text that is not a document of this version is the blank one.
	 *
	 * @param string|null $text The stored text.
	 * @return array{checked: int, found: array<string, int>, dismissed: list<string>}
	 */
	public static function decode( ?string $text ): array {
		if ( null === $text || '' === $text || strlen( $text ) > self::MAX_BYTES ) {
			return self::blank();
		}

		$data = json_decode( $text, true );

		if ( ! is_array( $data ) || self::VERSION !== ( $data['v'] ?? null ) || ! is_int( $data['checked'] ?? null ) || ! is_array( $data['found'] ?? null ) || ! is_array( $data['dismissed'] ?? null ) ) {
			return self::blank();
		}

		$found = array();

		foreach ( $data['found'] as $provider => $count ) {
			if ( Provider::is_known( $provider ) && is_int( $count ) && ( $count >= 1 || self::UNKNOWN_COUNT === $count ) ) {
				$found[ $provider ] = min( $count, self::COUNT_CAP );
			}
		}

		$dismissed = array();

		foreach ( $data['dismissed'] as $provider ) {
			if ( Provider::is_known( $provider ) && ! in_array( $provider, $dismissed, true ) ) {
				$dismissed[] = $provider;
			}
		}

		return array(
			'checked'   => max( 0, $data['checked'] ),
			'found'     => $found,
			'dismissed' => $dismissed,
		);
	}

	/**
	 * The text of a document, in the order of Provider::ALL so that the same document is always the same bytes.
	 *
	 * @param array{checked: int, found: array<string, int>, dismissed: list<string>} $doc The document.
	 */
	public static function encode( array $doc ): string {
		$found     = array();
		$dismissed = array();

		foreach ( Provider::ALL as $provider ) {
			if ( isset( $doc['found'][ $provider ] ) ) {
				$found[ $provider ] = $doc['found'][ $provider ];
			}

			if ( in_array( $provider, $doc['dismissed'], true ) ) {
				$dismissed[] = $provider;
			}
		}

		$text = json_encode(
			array(
				'v'         => self::VERSION,
				'checked'   => $doc['checked'],
				'found'     => (object) $found,
				'dismissed' => $dismissed,
			)
		);

		return is_string( $text ) ? $text : '';
	}

	/**
	 * Whether the look is older than its lifetime (or was never made, or is from the future).
	 *
	 * @param array{checked: int, found: array<string, int>, dismissed: list<string>} $doc The document.
	 * @param int                                                                     $now The time now.
	 */
	public static function stale( array $doc, int $now ): bool {
		return $doc['checked'] < 1 || $doc['checked'] > $now || $now - $doc['checked'] >= self::LIFETIME;
	}

	/**
	 * The sources to tell the person about: found and not dismissed, in the order of Provider::ALL.
	 *
	 * @param array{checked: int, found: array<string, int>, dismissed: list<string>} $doc The document.
	 * @return list<array{provider: string, posts: int}>
	 */
	public static function visible( array $doc ): array {
		$out = array();

		foreach ( Provider::ALL as $provider ) {
			if ( isset( $doc['found'][ $provider ] ) && ! in_array( $provider, $doc['dismissed'], true ) ) {
				$out[] = array(
					'provider' => $provider,
					'posts'    => $doc['found'][ $provider ],
				);
			}
		}

		return $out;
	}

	/**
	 * The document with a new look: what was found and when; the dismissals stay.
	 *
	 * @param array{checked: int, found: array<string, int>, dismissed: list<string>} $doc   The document.
	 * @param array<string, int>                                                      $found What was found, by source (a count of at least 1 or UNKNOWN_COUNT).
	 * @param int                                                                     $now   The time now.
	 * @return array{checked: int, found: array<string, int>, dismissed: list<string>}
	 */
	public static function with_look( array $doc, array $found, int $now ): array {
		$doc['checked'] = $now;
		$doc['found']   = array();

		foreach ( $found as $provider => $count ) {
			if ( Provider::is_known( $provider ) && ( $count >= 1 || self::UNKNOWN_COUNT === $count ) ) {
				$doc['found'][ $provider ] = min( $count, self::COUNT_CAP );
			}
		}

		return $doc;
	}

	/**
	 * The document with a source dismissed; a name that is not a source changes nothing.
	 *
	 * @param array{checked: int, found: array<string, int>, dismissed: list<string>} $doc      The document.
	 * @param string                                                                  $provider A Provider identifier.
	 * @return array{checked: int, found: array<string, int>, dismissed: list<string>}
	 */
	public static function with_dismissed( array $doc, string $provider ): array {
		if ( Provider::is_known( $provider ) && ! in_array( $provider, $doc['dismissed'], true ) ) {
			$doc['dismissed'][] = $provider;
		}

		return $doc;
	}
}
