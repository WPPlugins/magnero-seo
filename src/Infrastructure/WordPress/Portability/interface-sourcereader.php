<?php
/**
 * One source: where it keeps what an import reads, found by bounded, read-only reads of plain stored values.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\Portability\SourceFacts;

/**
 * The reader of one SEO plugin. It never loads, calls, hooks or boots anything of the plugin (the plugin does not even have to be active), never writes,
 * cleans up, deactivates or deletes anything of it, and reads only fixed names through SourceDb: a page of objects by keyset, a fixed list of meta keys, a
 * fixed list of columns of a fixed table, an option up to a size. A value that cannot be read safely is reported, never repaired.
 */
interface SourceReader {

	/**
	 * The identifier of the source (a Provider constant).
	 */
	public function provider(): string;

	/**
	 * What the source has on this site (a cheap look: one row at most per question): "posts", "terms", "settings" and "redirects" as booleans.
	 *
	 * @return array{posts: bool, terms: bool, settings: bool, redirects: bool}
	 */
	public function detect(): array;

	/**
	 * Whether the source site has a site name of its own that differs from the one of WordPress (decides whether its site name variable is exact).
	 */
	public function site_name_overridden(): bool;

	/**
	 * The stored values of up to one page of posts, only for posts that hold at least one value of the source. A post whose values could not be read as a whole has
	 * the pseudo facts of SourceDb ("~err", "~big", "~overflow") and is refused by the import; a post that is simply not in the result has nothing of the source.
	 *
	 * @param array<int, int> $ids The post IDs.
	 * @return array<int, SourceFacts>
	 *
	 * @phpstan-param list<int> $ids
	 */
	public function post_facts( array $ids ): array;

	/**
	 * The stored values of up to one page of terms of one taxonomy, only for terms that hold at least one value of the source.
	 *
	 * @param string          $taxonomy The taxonomy.
	 * @param array<int, int> $ids      The term IDs.
	 * @return array<int, SourceFacts>
	 *
	 * @phpstan-param list<int> $ids
	 */
	public function term_facts( string $taxonomy, array $ids ): array;

	/**
	 * The decoded options that hold the site settings of the source ("titles", "social", "options", "dynamic" as arrays).
	 *
	 * @return array{status: string, source: array<string, mixed>} status "ok", "absent" (the database answered: nothing stored), "large" (over the bound, no byte of it was sent) or "unreadable" (the database failed or the value cannot be read safely).
	 */
	public function settings(): array;

	/**
	 * One page of redirect records of the source, normalised for the redirect converter, by keyset (the cursor is the position or the ID after which the
	 * page continues).
	 *
	 * @param int    $after     The cursor.
	 * @param int    $limit     How many source rows at most.
	 * @param string $home_host The host of this site.
	 * @return array{status: string, records: list<array<string, mixed>>, next: int|null, skipped: int, large: int} status "ok", "absent" (the database answered: there is nothing), "large", "unreadable" (the database failed, or the value cannot be read: never reported as "absent") or "schema"; "skipped" counts the source rows that are not imported and "large" how many of those had a cell over the bound of the read (never sent).
	 */
	public function redirects( int $after, int $limit, string $home_host ): array;
}
