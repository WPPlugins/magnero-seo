<?php
/**
 * Defaults an adapter knows about single pages.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain;

/**
 * What an optional module knows about one stored page that the site settings cannot say: today that a shop's cart, checkout or account
 * page is noindex by default. The answer is given by the page ID alone, never by a query flag or the request that is running, so the head
 * output and every output that has to agree with it (the sitemaps) ask the same question about the same stored page and get the same
 * answer. It is the lowest layer of the indexing contract (see Indexing): the editor's explicit value, privacy and visibility all decide
 * before it, and the module that is off, damaged or newer than this build answers "no" for every page.
 *
 * An implementation whose facts cannot be proved (a read that failed, a site that was left) may throw a fixed unavailability instead of claiming a
 * successful empty answer: "no page" and "unknown" are different answers, and a caller must not turn an exception into "no default" or an empty
 * signature by itself. Which callers handle it is theirs to say; this contract changes no signature and no policy.
 */
interface PageDefaults {

	/**
	 * Whether a default makes the page noindex. False for a page the module knows nothing about.
	 *
	 * @param int $post_id The ID of the stored post.
	 */
	public function noindex( int $post_id ): bool;

	/**
	 * A short text that is the same for two states of the module only when noindex() answers the same for every page in both: a
	 * result that was computed from the defaults (a kept list of the windows of a sitemap, a kept head resolution) is current for as
	 * long as it is unchanged. It is empty when no page has such a default (a module that is off answers the same as one that is
	 * absent).
	 */
	public function signature(): string;
}
