<?php
/**
 * The fixed words of what happened to one part of a save.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Editor;

/**
 * The outcome of one part (meta, schema or focus) of a save, as a fixed word. A save never answers one word for the whole request: every part named in the request has its own outcome,
 * because the three parts are written by three different services and are not one transaction. Nothing here is a sentence; the sidebar makes its own words from these.
 *
 *  - SAVED: the part was written and read back from the database.
 *  - UNCHANGED: the part asked for nothing that changes what is stored (nothing was written).
 *  - CONFLICT: the stored document is not the one the edits were based on (somebody changed it since the sidebar read it). Nothing of this part was written.
 *  - INVALID: the input of the part was refused (the issues say which field). Nothing of this part was written.
 *  - FORBIDDEN: the person may not change this part of this post. Nothing of this part was written.
 *  - BLOCKED: the stored document is of a newer or unknown version, or damaged, and is never replaced.
 *  - OVER_CAPACITY: the change would take the schema document over its limits; nothing is cut.
 *  - NOT_FOUND: the post (or an entry) is not there.
 *  - FAILED: the write did not end with the document stored as given; the row may or may not have changed (the note says what is known).
 *  - UNAVAILABLE: the database did not answer provably, so nothing is known and nothing was written.
 *  - SKIPPED: not attempted (for example the part was not requested).
 */
final class Outcome {

	public const SAVED         = 'saved';
	public const UNCHANGED     = 'unchanged';
	public const CONFLICT      = 'conflict';
	public const INVALID       = 'invalid';
	public const FORBIDDEN     = 'forbidden';
	public const BLOCKED       = 'blocked';
	public const OVER_CAPACITY = 'over_capacity';
	public const NOT_FOUND     = 'not_found';
	public const FAILED        = 'failed';
	public const UNAVAILABLE   = 'unavailable';
	public const SKIPPED       = 'skipped';

	/**
	 * Whether the outcome leaves what is stored as the part's edits ask for it (written, or already so): the sidebar may drop its local edits of that part.
	 *
	 * @param string $outcome One of the constants.
	 */
	public static function settles( string $outcome ): bool {
		return self::SAVED === $outcome || self::UNCHANGED === $outcome;
	}
}
