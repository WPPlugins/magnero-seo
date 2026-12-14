<?php
/**
 * The indexed-version answer of URL Inspection as a bounded typed value.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analytics\GoogleTools;

/**
 * What the product keeps of one answer of the Search Console URL Inspection API. The answer describes the version of the page that Google has INDEXED: it is no live test (the API
 * cannot test whether a page could be indexed now) and no request to index it. The value keeps the verdict, the coverage sentence, the robots.txt state, the indexing state, the page
 * fetch state, the user agent of the last crawl, the time of the last crawl, the canonical Google chose and the one the page declares (as text: they may name another site, they are
 * escaped wherever they are printed and are never fetched), at most three sitemaps and referring pages, the verdict of the AMP result and of the rich results with the number of
 * detected items, and the link to the Search Console page (kept only when it is an https address of search.google.com).
 *
 * A word the build does not know, and a field the answer did not carry, are "unknown": never "indexed", never "healthy". An answer without an "indexStatusResult" is kept with every
 * index field unknown and index_status false. Every text is cleaned and cut at its bound, so nothing larger than the bound is kept; the value is built only from an answer
 * (from_response()) or from a stored copy (from_array()), both read strictly. The time the answer was observed is the time of the stored entry, not part of the value.
 */
final class InspectionResult {

	/**
	 * The word of everything the answer did not say or this build does not know.
	 */
	public const UNKNOWN = 'unknown';

	/**
	 * The words of the verdicts, the robots.txt state, the indexing state, the page fetch state and the crawling user agent.
	 */
	public const VERDICTS = array( 'PASS', 'PARTIAL', 'FAIL', 'NEUTRAL' );
	public const ROBOTS   = array( 'ALLOWED', 'DISALLOWED' );
	public const INDEXING = array( 'INDEXING_ALLOWED', 'BLOCKED_BY_META_TAG', 'BLOCKED_BY_HTTP_HEADER', 'BLOCKED_BY_ROBOTS_TXT' );
	public const FETCH    = array( 'SUCCESSFUL', 'SOFT_404', 'BLOCKED_ROBOTS_TXT', 'NOT_FOUND', 'ACCESS_DENIED', 'SERVER_ERROR', 'REDIRECT_ERROR', 'ACCESS_FORBIDDEN', 'BLOCKED_4XX', 'INTERNAL_CRAWL_ERROR', 'INVALID_URL' );
	public const CRAWLERS = array( 'DESKTOP', 'MOBILE' );

	/**
	 * Most sitemaps and referring pages kept, and the longest canonical, address and coverage sentence.
	 */
	public const MAX_LISTED    = 3;
	public const MAX_CANONICAL = 500;
	public const MAX_ADDRESS   = 300;
	public const MAX_COVERAGE  = 200;
	public const MAX_LINK      = 400;

	/**
	 * Creates the value; use from_response() or from_array().
	 *
	 * @param bool                                    $index_status Whether the answer carried an index status at all.
	 * @param string                                  $verdict      A word of VERDICTS or UNKNOWN.
	 * @param string                                  $coverage     The coverage sentence, empty when unknown.
	 * @param string                                  $robots       A word of ROBOTS or UNKNOWN.
	 * @param string                                  $indexing     A word of INDEXING or UNKNOWN.
	 * @param string                                  $fetch        A word of FETCH or UNKNOWN.
	 * @param string                                  $crawled_as   A word of CRAWLERS or UNKNOWN.
	 * @param int|null                                $last_crawl   The time of the last crawl, null when unknown.
	 * @param string                                  $google_canon The canonical Google chose, empty when unknown.
	 * @param string                                  $user_canon   The canonical the page declares, empty when unknown.
	 * @param array<int, string>                      $sitemaps     The sitemaps that name the address.
	 * @param array<int, string>                      $referring    The pages that refer to the address.
	 * @param string                                  $amp          A word of VERDICTS or UNKNOWN, an empty text when the answer had no AMP result.
	 * @param array{verdict: string, items: int|null} $rich      The rich results: a verdict word (empty when none) and the number of detected items (null when none was said).
	 * @param string                                  $link         The link to the Search Console page, empty when none or not accepted.
	 *
	 * @phpstan-param list<string> $sitemaps
	 * @phpstan-param list<string> $referring
	 */
	private function __construct(
		public readonly bool $index_status,
		public readonly string $verdict,
		public readonly string $coverage,
		public readonly string $robots,
		public readonly string $indexing,
		public readonly string $fetch,
		public readonly string $crawled_as,
		public readonly ?int $last_crawl,
		public readonly string $google_canon,
		public readonly string $user_canon,
		public readonly array $sitemaps,
		public readonly array $referring,
		public readonly string $amp,
		public readonly array $rich,
		public readonly string $link,
	) {
	}

	/**
	 * Reads the answer of the API; null when it does not carry an inspection result at all.
	 *
	 * @param array<array-key, mixed> $body The decoded body.
	 */
	public static function from_response( array $body ): ?self {
		$inspection = $body['inspectionResult'] ?? null;

		if ( ! is_array( $inspection ) ) {
			return null;
		}

		$index = $inspection['indexStatusResult'] ?? null;
		$known = is_array( $index );
		$index = $known ? $index : array();
		$amp   = $inspection['ampResult'] ?? null;
		$rich  = $inspection['richResultsResult'] ?? null;

		return new self(
			$known,
			self::word( $index['verdict'] ?? null, self::VERDICTS ),
			Shape::clean( $index['coverageState'] ?? '', self::MAX_COVERAGE ),
			self::word( $index['robotsTxtState'] ?? null, self::ROBOTS ),
			self::word( $index['indexingState'] ?? null, self::INDEXING ),
			self::word( $index['pageFetchState'] ?? null, self::FETCH ),
			self::word( $index['crawledAs'] ?? null, self::CRAWLERS ),
			Shape::time( $index['lastCrawlTime'] ?? null ),
			Shape::clean( $index['googleCanonical'] ?? '', self::MAX_CANONICAL ),
			Shape::clean( $index['userCanonical'] ?? '', self::MAX_CANONICAL ),
			self::listed( $index['sitemap'] ?? null ),
			self::listed( $index['referringUrls'] ?? null ),
			is_array( $amp ) ? self::word( $amp['verdict'] ?? null, self::VERDICTS ) : '',
			self::rich( $rich ),
			self::link( $inspection['inspectionResultLink'] ?? null )
		);
	}

	/**
	 * Reads a stored copy; null when it is not exactly what to_array() writes.
	 *
	 * @param array<array-key, mixed> $stored The decoded copy.
	 */
	public static function from_array( array $stored ): ?self {
		$keys = array( 'index_status', 'verdict', 'coverage', 'robots', 'indexing', 'fetch', 'crawled_as', 'last_crawl', 'google_canonical', 'user_canonical', 'sitemaps', 'referring', 'amp', 'rich', 'link' );

		if ( ! Shape::exact( $stored, $keys ) ) {
			return null;
		}

		$unknown = array( self::UNKNOWN );
		$rich    = $stored['rich'];
		$valid   = is_bool( $stored['index_status'] )
			&& Shape::word( $stored['verdict'], array_merge( self::VERDICTS, $unknown ) ) && Shape::text( $stored['coverage'], self::MAX_COVERAGE )
			&& Shape::word( $stored['robots'], array_merge( self::ROBOTS, $unknown ) ) && Shape::word( $stored['indexing'], array_merge( self::INDEXING, $unknown ) )
			&& Shape::word( $stored['fetch'], array_merge( self::FETCH, $unknown ) ) && Shape::word( $stored['crawled_as'], array_merge( self::CRAWLERS, $unknown ) )
			&& ( null === $stored['last_crawl'] || Shape::whole( $stored['last_crawl'], 946684800, 4102444800 ) )
			&& Shape::text( $stored['google_canonical'], self::MAX_CANONICAL ) && Shape::text( $stored['user_canonical'], self::MAX_CANONICAL )
			&& Shape::word( $stored['amp'], array_merge( array( '' ), self::VERDICTS, $unknown ) )
			&& Shape::exact( $rich, array( 'verdict', 'items' ) ) && Shape::word( $rich['verdict'], array_merge( array( '' ), self::VERDICTS, $unknown ) ) && ( null === $rich['items'] || Shape::whole( $rich['items'], 0, 1000 ) )
			&& self::link_ok( $stored['link'] );

		$sitemaps  = self::read_list( $stored['sitemaps'] );
		$referring = self::read_list( $stored['referring'] );

		if ( ! $valid || null === $sitemaps || null === $referring ) {
			return null;
		}

		return new self(
			$stored['index_status'],
			(string) $stored['verdict'],
			(string) $stored['coverage'],
			(string) $stored['robots'],
			(string) $stored['indexing'],
			(string) $stored['fetch'],
			(string) $stored['crawled_as'],
			$stored['last_crawl'],
			(string) $stored['google_canonical'],
			(string) $stored['user_canonical'],
			$sitemaps,
			$referring,
			(string) $stored['amp'],
			array(
				'verdict' => (string) $rich['verdict'],
				'items'   => $rich['items'],
			),
			(string) $stored['link']
		);
	}

	/**
	 * The value as it is stored.
	 *
	 * @return array{index_status: bool, verdict: string, coverage: string, robots: string, indexing: string, fetch: string, crawled_as: string, last_crawl: int|null, google_canonical: string, user_canonical: string, sitemaps: list<string>, referring: list<string>, amp: string, rich: array{verdict: string, items: int|null}, link: string}
	 */
	public function to_array(): array {
		return array(
			'index_status'     => $this->index_status,
			'verdict'          => $this->verdict,
			'coverage'         => $this->coverage,
			'robots'           => $this->robots,
			'indexing'         => $this->indexing,
			'fetch'            => $this->fetch,
			'crawled_as'       => $this->crawled_as,
			'last_crawl'       => $this->last_crawl,
			'google_canonical' => $this->google_canon,
			'user_canonical'   => $this->user_canon,
			'sitemaps'         => $this->sitemaps,
			'referring'        => $this->referring,
			'amp'              => $this->amp,
			'rich'             => $this->rich,
			'link'             => $this->link,
		);
	}

	/**
	 * A word of the answer when it is one of the fixed list, UNKNOWN otherwise (a missing field and an unrecognized word alike).
	 *
	 * @param mixed    $value The value.
	 * @param string[] $words The words that are known.
	 */
	private static function word( mixed $value, array $words ): string {
		return is_string( $value ) && in_array( $value, $words, true ) ? $value : self::UNKNOWN;
	}

	/**
	 * A short list of addresses of the answer, cleaned and cut (they are texts, never fetched).
	 *
	 * @param mixed $value The list.
	 * @return list<string>
	 */
	private static function listed( mixed $value ): array {
		$kept = array();

		foreach ( is_array( $value ) ? array_slice( $value, 0, 10 ) : array() as $address ) {
			$text = Shape::clean( $address, self::MAX_ADDRESS );

			if ( '' !== $text && count( $kept ) < self::MAX_LISTED ) {
				$kept[] = $text;
			}
		}

		return $kept;
	}

	/**
	 * The rich results of the answer: the verdict and the number of detected items.
	 *
	 * @param mixed $rich The "richResultsResult".
	 * @return array{verdict: string, items: int|null}
	 */
	private static function rich( mixed $rich ): array {
		if ( ! is_array( $rich ) ) {
			return array(
				'verdict' => '',
				'items'   => null,
			);
		}

		$items = $rich['detectedItems'] ?? null;

		return array(
			'verdict' => self::word( $rich['verdict'] ?? null, self::VERDICTS ),
			'items'   => is_array( $items ) && array_is_list( $items ) ? min( 1000, count( $items ) ) : null,
		);
	}

	/**
	 * The link to the Search Console page: kept only when it is a plain https address of search.google.com under /search-console/.
	 *
	 * @param mixed $value The "inspectionResultLink".
	 */
	private static function link( mixed $value ): string {
		return is_string( $value ) && self::link_ok( $value ) ? $value : '';
	}

	/**
	 * Whether a stored link is empty or such an address.
	 *
	 * @param mixed $value The value.
	 */
	private static function link_ok( mixed $value ): bool {
		return is_string( $value ) && ( '' === $value || ( strlen( $value ) <= self::MAX_LINK && 1 === preg_match( '#^https://search\.google\.com/search-console/[A-Za-z0-9\-._~!$&()*+,;=:@%/?]*$#D', $value ) ) );
	}

	/**
	 * Reads a stored list of short texts.
	 *
	 * @param mixed $value The stored list.
	 * @return list<string>|null
	 */
	private static function read_list( mixed $value ): ?array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) > self::MAX_LISTED ) {
			return null;
		}

		$clean = array();

		foreach ( $value as $text ) {
			if ( ! is_string( $text ) || '' === $text || ! Shape::text( $text, self::MAX_ADDRESS ) ) {
				return null;
			}

			$clean[] = $text;
		}

		return $clean;
	}
}
