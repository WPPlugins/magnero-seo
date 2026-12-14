<?php
/**
 * The preparation of a source image for a request.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AI;

/**
 * Turns the snapshot of a source image into the ONE image a request carries: the complete frame of the source, scaled proportionally down to what VisionImage takes. An implementation never changes the source, never
 * writes a file the site keeps, never sends output to the visitor and never fetches an address.
 */
interface ImagePreparation {

	/**
	 * Prepares the image, or answers with a fixed word that says why there is none: "invalid" (the body of the source cannot be decoded, or disagrees with its header), "unsupported" (no backend takes this kind of
	 * source), "too_large" (no finite size fits the bound of a request), "unavailable" (no backend is there) or "resource_limit" (a bound of memory, time or the like would be crossed).
	 *
	 * @param SourceImage $source The snapshot of the source.
	 */
	public function prepare( SourceImage $source ): VisionImage|string;
}
