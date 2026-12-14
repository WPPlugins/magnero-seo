<?php
/**
 * One page named by the llms.txt guide.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AIVisibility;

/**
 * A public page as the guide names it: its address (the page's own, the canonical one the shared policy accepted), its plain title and an optional plain description. The adapter makes it only for a page that the shared
 * indexing policy lets through at the time of the request; this class holds the three texts and nothing else (no identifier, no date, no author, no status).
 */
final class LlmsEntry {

	/**
	 * Creates the entry.
	 *
	 * @param string $url         The absolute address of the page.
	 * @param string $title       The title of the page, as WordPress gives it (it may hold markup or entities).
	 * @param string $description The description, as it is stored (a plain text, possibly empty).
	 */
	public function __construct(
		public readonly string $url,
		public readonly string $title,
		public readonly string $description,
	) {
	}
}
