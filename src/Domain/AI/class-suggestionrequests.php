<?php
/**
 * The closed way to make the request of a suggestion.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AI;

/**
 * Chooses the request a Content is sent in, by its kind and nothing else: the alternative text of an attachment is a VisionRequest (which checks the attachment and the real image), every other kind is a Payload (which
 * refuses a kind that needs an image and a Content that carries one). A caller therefore never has to decide, and the text request can never be handed the image of an attachment by mistake.
 *
 * It only constructs: it grants no consent, turns no capability on and calls no provider. The fixed words of the two builders are returned unchanged.
 */
final class SuggestionRequests {

	/**
	 * Makes the request of a content for a model, or the fixed word the builder of its kind says why there is none (see Payload::make() and VisionRequest::make()).
	 *
	 * @param Content $content    The content.
	 * @param string  $model      The model.
	 * @param int     $max_tokens The ceiling of the output tokens.
	 */
	public static function make( Content $content, string $model, int $max_tokens ): SuggestionRequest|string {
		return Kind::ALT === $content->kind ? VisionRequest::make( $content, $model, $max_tokens ) : Payload::make( $content, $model, $max_tokens );
	}
}
