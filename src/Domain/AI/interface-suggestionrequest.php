<?php
/**
 * One request for a suggestion about a stored object: a MessageRequest that carries the Content it was made from.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AI;

/**
 * A MessageRequest whose input is the Content of ONE stored object (a post or an attachment) and whose answer is a suggestion for it. The text request (Payload) and the request of an image (VisionRequest) are the two
 * implementations, and SuggestionRequests is the one closed way to make either. A request of another kind of call (the brand sampling prompts) is a MessageRequest only: it has no Content and never pretends to have one.
 *
 * Every method is a pure read of a value that was built once. The review object returned by readable() is bounded plain data for a person who consents: it never holds a byte of an image, its base64 text, a path or a
 * file identifier (an image is named there by its descriptor). The prompt version is the identity of the prompt, schema and limits set the request was built with (Prompts::version() of its kind), the one that a draft
 * and an approval compare.
 */
interface SuggestionRequest extends MessageRequest {

	/**
	 * The content the request was made from (the very instance, never a copy).
	 */
	public function content(): Content;

	/**
	 * The version of the prompts and schemas this request was built with (a "p" and a number, see Prompts::version()).
	 */
	public function prompt_version(): string;

	/**
	 * The worst case of the input tokens of a call: what is shown before anything is counted.
	 */
	public function input_ceiling(): int;

	/**
	 * The bytes of the message request.
	 */
	public function bytes(): int;

	/**
	 * What a person is shown to consent to, as bounded plain data that never holds the bytes of an image.
	 *
	 * @return array<string, mixed>
	 */
	public function readable(): array;
}
