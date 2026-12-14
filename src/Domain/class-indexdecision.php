<?php
/**
 * The indexing decision of one page.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain;

/**
 * What the shared indexing policy (Indexing::decide) says about one page: whether it may be indexed and followed, the
 * address it declares for itself and the notes about input that was ignored on the way. The head output (through the
 * resolver) and every other output that has to agree with it read this one object; none of them decides again.
 *
 * The URL is kept for a noindex page too (the social tags still name it); only the canonical link is withheld, see
 * canonical_url().
 */
final class IndexDecision {

	/**
	 * Nothing forced the decision: the object's own value or the default of its type did.
	 */
	public const REASON_NONE = '';

	/**
	 * The site or the environment asks not to be indexed.
	 */
	public const REASON_SITE_PRIVATE = 'site_private';

	/**
	 * The content is not public (draft, private, password protected ...).
	 */
	public const REASON_RESTRICTED = 'restricted';

	/**
	 * An author archive of an author who is not known to be eligible.
	 */
	public const REASON_AUTHOR_INELIGIBLE = 'author_ineligible';

	/**
	 * The object's own noindex value says so.
	 */
	public const REASON_META_NOINDEX = 'meta_noindex';

	/**
	 * The setting or the default of the type of the page says so.
	 */
	public const REASON_DEFAULT_NOINDEX = 'default_noindex';

	/**
	 * Creates the decision.
	 *
	 * @param array<string, string|bool> $meta        The stored per object meta that counted: empty for restricted content.
	 * @param string|null                $own_url     The sanitized URL the context gave for the page itself, before a custom canonical.
	 * @param string|null                $url         The URL the page declares for itself (the custom canonical where it applies, else $own_url); kept for noindex pages.
	 * @param bool                       $noindex     Whether the page must not be indexed.
	 * @param bool                       $nofollow    Whether links on the page must not be followed.
	 * @param string[]                   $diagnostics Machine readable notes about ignored input, in the order they were found.
	 * @param string                     $reason      Which rule made the page noindex, one of the REASON_ constants.
	 */
	public function __construct(
		public readonly array $meta,
		public readonly ?string $own_url,
		public readonly ?string $url,
		public readonly bool $noindex,
		public readonly bool $nofollow,
		public readonly array $diagnostics = array(),
		public readonly string $reason = self::REASON_NONE,
	) {
	}

	/**
	 * The URL for <link rel="canonical">: absent for noindex pages. A stored custom canonical is not deleted by this; it
	 * is only not written where the page is not indexable.
	 */
	public function canonical_url(): ?string {
		return $this->noindex ? null : $this->url;
	}
}
