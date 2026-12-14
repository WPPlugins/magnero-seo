<?php
/**
 * Where the surfaces of the index status get their rows and their one inspection.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analytics\GoogleTools;

/**
 * The narrow door of the "Google index" column of the post lists and of the box of the block editor: the stored status of posts, the order of a sorted list, and the one inspection of a post. The one
 * implementation is IndexStatusService, over the Google tools services; a surface asks nothing else, so it can be proved without them.
 */
interface IndexStatusSource {

	/**
	 * The stored status of some posts (or of every stored post).
	 *
	 * @param list<int>|null $ids The post IDs, null for every stored post.
	 * @return array{ok: bool, code: string, rows: array<int, array<string, mixed>>} Not ok: the code of the refusal, no rows.
	 */
	public function read( ?array $ids ): array;

	/**
	 * The IDs of every post that has a stored result, in the order of a sorted list.
	 *
	 * @param bool $ascending Whether the order is ascending (the pages that need a look first).
	 * @return list<int>
	 */
	public function order( bool $ascending ): array;

	/**
	 * Inspects one post now (or queues the inspection), through the existing flow.
	 *
	 * @param int $id The post ID.
	 * @return array{ok: bool, queued: bool, code: string, detail: string}
	 */
	public function inspect( int $id ): array;
}
