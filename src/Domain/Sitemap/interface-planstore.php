<?php
/**
 * The contract of a bounded keeper of the windows of sitemap sources.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Sitemap;

/**
 * A place where the windows of a source (the metadata of its child files, see Window: ids, counts, bytes and one lastmod
 * each, never an entry, a URL or a document) can be kept between two requests, so that a sitemap request does not have to
 * walk a whole source again to learn where its files begin and end. It is a contract only: where the windows are kept, for
 * how long and under what name belongs to the adapter that implements it, and nothing here knows WordPress.
 *
 * What a keeper promises and what it does not. A window list that was handed to remember() is given back by windows() only
 * for the same source key AND the same scope text, and only while nothing the adapter watches has changed; anything else is a
 * miss (null), never a guess. A keeper may forget at any time (it is a cache): a miss only costs a walk, it is never an error.
 * What it gives back is what remember() was given, checked again before it is returned (see PlanRecord), so a damaged or
 * foreign value is a miss too. It does not promise that a list it still holds describes the store as it is now: the code that
 * serves the windows finds out (the renderer refuses a window that is not the planned one) and calls forget() when it does.
 *
 * The scope text is the caller's description of everything that decides the windows besides the content: the home address, the
 * form of the addresses and the settings of the request. Two different scopes never see each other's lists. The key is the key
 * of the source (Source::key()).
 */
interface PlanStore {

	/**
	 * The windows kept for a source in a scope, or null for a miss.
	 *
	 * @param string $source_key The key of the source (Source::key()).
	 * @param string $scope      The description of the request facts that decide the windows; never empty.
	 * @return Window[]|null The windows in order (an empty list for a source without an accepted entry), or null when there is no valid list.
	 */
	public function windows( string $source_key, string $scope ): ?array;

	/**
	 * Keeps the windows of a source in a scope. A list the keeper cannot hold within its bounds is simply not kept.
	 *
	 * @param string   $source_key The key of the source.
	 * @param string   $scope      The description of the request facts that decide the windows; never empty.
	 * @param Window[] $windows    The windows of the source in order, as a plan holds them.
	 */
	public function remember( string $source_key, string $scope, array $windows ): void;

	/**
	 * Makes every list kept so far a miss. Called when a kept list was found not to describe the store any more.
	 */
	public function forget(): void;
}
