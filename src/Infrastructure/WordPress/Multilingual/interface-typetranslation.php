<?php
/**
 * The optional ability of a provider to say whether it manages languages for a post type or a taxonomy.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Multilingual;

/**
 * Not every provider can say it, and none has to: the base Provider interface is not changed and a provider that does not implement this is simply asked nothing (the answer is then "unknown"). A
 * caller that needs the fact (the sitemap queries, to tell a post type that Polylang does not translate from a filter that something took away) asks the service (LanguageService::translated()), which
 * forwards only while the layer is in use.
 *
 * The answer is exactly true or false when the provider's own documented API said so, and null for everything else: an error, an answer that is not a boolean, a function that is not there, a kind that
 * is not known. Null is "unknown" and is never read as "not translated".
 */
interface TypeTranslation {

	public const POST_TYPE = 'post_type';
	public const TAXONOMY  = 'taxonomy';

	/**
	 * Whether the provider manages languages for a post type or a taxonomy.
	 *
	 * @param string $kind One of POST_TYPE and TAXONOMY.
	 * @param string $name The name of the post type or the taxonomy.
	 * @return bool|null True and false as the provider's API said, null for unknown.
	 */
	public function translated( string $kind, string $name ): ?bool;
}
