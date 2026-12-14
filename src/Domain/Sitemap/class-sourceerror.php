<?php
/**
 * Typed failure of a sitemap source.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Sitemap;

use RuntimeException;

/**
 * What a Source raises when it cannot give a batch that can be trusted, and what the code that reads batches raises when
 * a source breaks the contract. The reason is one of the constants below, a fixed code. The message is a fixed sentence
 * for that reason: it never carries a query, a path, a URL, a nonce, a database message, an identifier or anything an
 * object holds, and no previous exception is kept (getPrevious() is null).
 *
 * That is the whole guarantee: the reason and getMessage() are safe to show and to log. The exception object itself is a
 * PHP exception and also carries a file, a line and a trace that none of the rules above cover, so the object as a whole
 * is not claimed to be safe to serialize or to print: whatever answers a request or writes a log uses the reason and the
 * message only.
 *
 * Nothing in this namespace retries, falls back or swallows it: a source that fails fails the call that asked it, as it
 * is. The standard integer code of the exception is not used and not redefined; the reason is its own string field.
 */
final class SourceError extends RuntimeException {

	/**
	 * The batch is not what the contract says: identifiers that are not a strictly ascending list of positive integers
	 * after the requested cursor, entries that are not a strictly ascending subset of them, an empty batch that does not say
	 * the source is exhausted, a batch that continues from another cursor, or one that holds more rows than were asked for.
	 */
	public const ORDER_BROKEN = 'order_broken';

	/**
	 * The source could not stay inside its memory budget (one object alone is more than the budget allows, for one).
	 */
	public const MEMORY_BUDGET = 'memory_budget';

	/**
	 * The source could not read the objects it is made of.
	 */
	public const QUERY_FAILED = 'query_failed';

	/**
	 * The objects of a window are not the ones the window was planned with.
	 */
	public const WINDOW_MISMATCH = 'window_mismatch';

	/**
	 * Creates the error; use the named constructors.
	 *
	 * @param string $message Fixed sentence of the reason; no query, path, URL, identifier or content.
	 * @param string $reason  One of the constants of this class.
	 */
	private function __construct(
		string $message,
		public readonly string $reason,
	) {
		parent::__construct( $message );
	}

	/**
	 * A batch or a source broke the ordering contract.
	 */
	public static function order_broken(): self {
		return new self( 'A sitemap source broke its batch contract.', self::ORDER_BROKEN );
	}

	/**
	 * A source could not stay inside its memory budget.
	 */
	public static function memory_budget(): self {
		return new self( 'A sitemap source could not stay inside its memory budget.', self::MEMORY_BUDGET );
	}

	/**
	 * A source could not read its objects.
	 */
	public static function query_failed(): self {
		return new self( 'A sitemap source could not read its objects.', self::QUERY_FAILED );
	}

	/**
	 * The objects of a window are not the planned ones.
	 */
	public static function window_mismatch(): self {
		return new self( 'The objects of a sitemap window are not the planned ones.', self::WINDOW_MISMATCH );
	}
}
