<?php
/**
 * The index status of a page, said in four words from a stored URL Inspection result.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analytics\GoogleTools;

/**
 * Pure rules, no WordPress call and no network. The "Google index" column of the post lists and the box of the editor show ONE word per page, taken from the verdict of the last stored URL
 * Inspection of that page: PASS is "indexed", PARTIAL is "indexed with issues", FAIL and NEUTRAL (Google's word for a page it left out on purpose, for example because of a noindex or a
 * canonical elsewhere) are "not indexed", and everything else, including an answer without an index status and a verdict this build does not know, is "unknown": never "indexed". A page with
 * no stored result has no status at all (the caller says "not inspected"), which is a different thing from "unknown".
 *
 * It describes the version of the page Google INDEXED at the time of the result; it is no live test and says nothing about whether the page could be indexed now. The reason is the coverage
 * sentence Google gave (for example "Crawled - currently not indexed"), already cleaned and bounded by InspectionResult.
 */
final class IndexStatus {

	/**
	 * The four words.
	 */
	public const INDEXED     = 'indexed';
	public const ISSUES      = 'indexed_with_issues';
	public const NOT_INDEXED = 'not_indexed';
	public const UNKNOWN     = 'unknown';

	/**
	 * The word of a stored result.
	 *
	 * @param InspectionResult $result The stored result.
	 */
	public static function of( InspectionResult $result ): string {
		if ( ! $result->index_status ) {
			return self::UNKNOWN;
		}

		return match ( $result->verdict ) {
			'PASS' => self::INDEXED,
			'PARTIAL' => self::ISSUES,
			'FAIL', 'NEUTRAL' => self::NOT_INDEXED,
			default => self::UNKNOWN,
		};
	}

	/**
	 * The word of the stored result as plain data (the "result" member of a stored view), for the same rules.
	 *
	 * @param array<string, mixed> $result The result as InspectionResult::to_array() writes it.
	 */
	public static function of_array( array $result ): string {
		return match ( true ) {
			true !== ( $result['index_status'] ?? null ) => self::UNKNOWN,
			'PASS' === ( $result['verdict'] ?? null ) => self::INDEXED,
			'PARTIAL' === ( $result['verdict'] ?? null ) => self::ISSUES,
			in_array( $result['verdict'] ?? null, array( 'FAIL', 'NEUTRAL' ), true ) => self::NOT_INDEXED,
			default => self::UNKNOWN,
		};
	}

	/**
	 * The place of a word when the list is sorted by it: the pages that need a look come first when the order is ascending (not indexed, then indexed with issues, then indexed, then unknown).
	 *
	 * @param string $status One of the four words; any other word is placed as unknown.
	 */
	public static function rank( string $status ): int {
		return match ( $status ) {
			self::NOT_INDEXED => 1,
			self::ISSUES => 2,
			self::INDEXED => 3,
			default => 4,
		};
	}
}
