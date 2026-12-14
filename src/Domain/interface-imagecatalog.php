<?php
/**
 * Port to the media library facts the social image policy needs.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain;

/**
 * What the social image policy asks of the media library: the stored facts of a whole batch of image candidates in one
 * call. The adapter owns every lookup (and its query budget); the policy (SocialImage) owns every decision.
 */
interface ImageCatalog {

	/**
	 * Most candidates one call is given: a custom Open Graph and a custom Twitter image, the featured image, the first
	 * sixteen images of the content and the global default.
	 */
	public const MAX_CANDIDATES = 20;

	/**
	 * Looks up the registered media behind every candidate, as one batch.
	 *
	 * A candidate is either an absolute http(s) URL, or, with an empty URL, the attachment ID of an image whose own
	 * URL is wanted (the featured image). A positive ID next to a URL is only a hint (the "wp-image-ID" class of an
	 * image in the content): the URL still has to be the registered URL of an image, or of one of its generated sizes,
	 * for the answer to be facts. Nothing may be fetched over the network and no file may be read.
	 *
	 * @param array<int, array{url: string, id: int}> $candidates At most MAX_CANDIDATES candidates, keyed by their position.
	 * @return array<int, ImageFacts> One answer per candidate, with the same keys: the facts of the registered image the candidate stands for, or the rejection that says why it cannot be tied to one.
	 */
	public function inspect( array $candidates ): array;
}
