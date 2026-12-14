<?php
/**
 * A render that could not be done, with the code of why.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis\Rendering;

use RuntimeException;

/**
 * Thrown inside a render (by the context, by an adapter) to say that the text could not be made, with a fixed code that ends up as the reason of the provenance. It carries
 * no text of the content and no message of another plugin: ContentSource turns every other throwable into the plain code "render_error".
 */
final class RenderFailure extends RuntimeException {

	/**
	 * Creates the failure.
	 *
	 * @param string $reason The code: lower-case letters, digits and underscores, at most 40.
	 */
	public function __construct( public readonly string $reason ) {
		parent::__construct( 'The content could not be rendered.' );
	}
}
