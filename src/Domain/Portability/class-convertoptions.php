<?php
/**
 * The choices of one conversion that do not come from the source.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Portability;

/**
 * Immutable. "accept semantic" says whether a template variable whose output is not identical in Magnero SEO (the page number with its words, an excerpt that the
 * source builds from the body) may be converted to its closest variable; without it such a field is not converted and the reason is reported. "site name
 * overridden" is a fact about the source site that a reader found (the source keeps a site name of its own that differs from the one of WordPress), which
 * decides whether the variable of the site name is exact or only close. "targets" are the documents the import may write (see Provider::TARGETS), so the
 * focus keyphrases and the typed schema entries are only converted when they are asked for.
 */
final class ConvertOptions {

	/**
	 * Creates the options.
	 *
	 * @param bool               $accept_semantic     Whether SEMANTIC variables are converted.
	 * @param bool               $site_name_overridden Whether the source site has a site name of its own.
	 * @param array<int, string> $targets             The documents that may be written.
	 *
	 * @phpstan-param list<string> $targets
	 */
	public function __construct(
		public readonly bool $accept_semantic = false,
		public readonly bool $site_name_overridden = false,
		public readonly array $targets = array( Provider::TARGET_SEO, Provider::TARGET_FOCUS ),
	) {
	}

	/**
	 * Whether a document may be written.
	 *
	 * @param string $target One of Provider::TARGETS.
	 */
	public function wants( string $target ): bool {
		return in_array( $target, $this->targets, true );
	}
}
