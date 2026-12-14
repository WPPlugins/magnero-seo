<?php
/**
 * Storage of the link facts of posts.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\Links;

/**
 * One LinksDocument per post. update() is a read-modify-write that the store makes atomic (it retries from a fresh read when
 * another writer got in between), so two scans that touch the same target post cannot lose each other's inbound entry.
 *
 * A stored document is one of four things (see state()): none, one this build reads, one of a newer version, or damaged (text this build
 * does not read, or more than one row of the key). A newer one and a damaged one are never changed and never read as "none": the link graph
 * keeps its fences in these documents, and a document that was replaced because it could not be read would start them again from nothing.
 */
interface LinkStore {

	public const UPDATED   = 'updated';
	public const UNCHANGED = 'unchanged';
	public const BLOCKED   = 'blocked';
	public const FAILED    = 'failed';
	public const DAMAGED   = 'damaged';

	/**
	 * The stored document of a post, null when there is none, it is not one this build reads, or it is damaged.
	 *
	 * @param int $post_id Post id.
	 *
	 * @phpstan-impure
	 */
	public function get( int $post_id ): ?LinksDocument;

	/**
	 * What is stored for a post, as the cached view says (for display; a write decides on the stored text itself): a Document constant, ABSENT
	 * for nothing, CURRENT for a document this build reads, NEWER for a later version, INVALID for damaged text or more than one row.
	 *
	 * @param int $post_id Post id.
	 *
	 * @phpstan-impure
	 */
	public function state( int $post_id ): string;

	/**
	 * Changes the document of a post. The callback may run more than once, so it must have no effect of its own; it gets null for
	 * a post without a document and returns the new document, or null for no change. The callback is not called for a document of a
	 * newer version (BLOCKED) or a damaged one (DAMAGED): such a document is left byte for byte as it is.
	 *
	 * @param int      $post_id Post id.
	 * @param callable $change  Receives ?LinksDocument and returns ?LinksDocument.
	 * @return string UPDATED, UNCHANGED, BLOCKED, DAMAGED or FAILED.
	 *
	 * @phpstan-impure
	 */
	public function update( int $post_id, callable $change ): string;
}
