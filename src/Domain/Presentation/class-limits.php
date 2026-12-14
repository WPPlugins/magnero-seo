<?php
/**
 * The hard bounds of the public SEO projection.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Presentation;

/**
 * Every number that bounds the public projection, in one place, so that the input parser, the projection, the REST route, the block source and the tools cannot
 * drift apart. An input over a bound is refused and an output over a bound makes the whole projection unavailable: nothing is cut, repaired or rounded (a script or a
 * tag is never truncated).
 */
final class Limits {

	/**
	 * Longest address the projection takes, in bytes (the longest address the product stores).
	 */
	public const URL_BYTES = 2047;

	/**
	 * Most path segments below the home address.
	 */
	public const PATH_SEGMENTS = 24;

	/**
	 * Longest path segment, in bytes, as it was written.
	 */
	public const SEGMENT_BYTES = 255;

	/**
	 * Most query arguments of an address.
	 */
	public const QUERY_ARGS = 4;

	/**
	 * Longest name of a query argument, in bytes.
	 */
	public const QUERY_KEY_BYTES = 40;

	/**
	 * Longest value of a query argument, in bytes, as it was written.
	 */
	public const QUERY_VALUE_BYTES = 200;

	/**
	 * Highest page of a paginated page or archive that is looked at.
	 */
	public const PAGE_MAX = 100000;

	/**
	 * Longest single text of the typed values (title, description, the social texts), in bytes.
	 */
	public const TEXT_BYTES = 4096;

	/**
	 * Longest address of the typed values and of a tag, in bytes.
	 */
	public const VALUE_URL_BYTES = 2047;

	/**
	 * Most bytes of the HTML head of one projection.
	 */
	public const HTML_BYTES = 65536;

	/**
	 * Most nodes of the structured data graph (the number the shared validator keeps).
	 */
	public const SCHEMA_NODES = 64;

	/**
	 * Most bytes of the one structured data script.
	 */
	public const SCHEMA_BYTES = 49152;

	/**
	 * Most bytes of the whole encoded answer.
	 */
	public const RESPONSE_BYTES = 262144;

	/**
	 * Most notes of a diagnostics list.
	 */
	public const DIAGNOSTICS = 16;

	/**
	 * Most projections one request keeps (a small bounded memo, never stored).
	 */
	public const MEMO_ENTRIES = 8;

	/**
	 * How long a public answer may be reused by a cache, in seconds.
	 */
	public const PUBLIC_MAX_AGE = 60;

	/**
	 * Most bytes of the stored settings document.
	 */
	public const DOCUMENT_BYTES = 1024;
}
