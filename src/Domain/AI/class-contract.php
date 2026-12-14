<?php
/**
 * What this build knows about the provider's interface, and how well it is established.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AI;

/**
 * The one place that names the provider (the Claude Messages API of Anthropic), its two addresses, its version header, the status words of its errors and the parts of its interface this build has NOT established. Nothing
 * else in the family writes an address, a header value or an error word of the provider.
 *
 * What is established (read from the provider's primary documentation on 13 October 2026 by the coordinator, from the pages below; not run against the real service in this build):
 *  - platform.claude.com/docs/en/api/overview: POST https://api.anthropic.com/v1/messages with the header "x-api-key" (the legacy key header, still supported; "Authorization: Bearer" is the other), the header
 *    "anthropic-version" (required, "2023-06-01" in the documentation's example) and "content-type: application/json". A key that belongs to several workspaces also needs the header "anthropic-workspace-id", which this
 *    build never sends: a key of that kind is not claimed to work. The shape "sk-ant-…" of a key is NOT stated there; the shape check of the credential store is a limit of the product, not a promise of the provider.
 *  - platform.claude.com/docs/en/api/errors: an error is JSON, {"type":"error","error":{"type":…,"message":…},"request_id":…}, and the types may expand: invalid_request_error (400), authentication_error (401),
 *    billing_error (402), permission_error (403), not_found_error (404), conflict (409), request_too_large (413), rate_limit_error (429), api_error (500), timeout_error (504), overloaded_error (529). A 429 that comes
 *    from a spend limit may carry no retry-after. The message of an error, the request, the key and the prompt are never shown, stored or logged by this family; only a fixed word is.
 *  - platform.claude.com/docs/en/models/overview: the four API aliases of Models, each with a context of 1,000,000 tokens and an output of up to 128,000 tokens (this product asks for far fewer, Limits::MAX_TOKENS_MAX).
 *    Whether a given account may use a model was not verified.
 *  - platform.claude.com/docs/en/build-with-claude/structured-outputs: the four models support "output_config": {"format": {"type": "json_schema", "schema": …}}; every object of a schema has "additionalProperties": false;
 *    a schema of this product therefore holds only basic types, "required" and arrays of such objects (no minimum, maximum, minLength, maxLength or maxItems, which are not supported and are judged locally instead);
 *    a "refusal" stop reason is an HTTP 200 whose answer may not conform to the schema and is billed; a "max_tokens" stop reason is an incomplete answer. Neither is ever applied or tried again. A schema does not make the
 *    content trusted: every answer is validated again by the domain. The first use of a schema may take longer to prepare, so a call can take more than TIMEOUT seconds.
 *  - The official SDK types (github.com/anthropics/anthropic-sdk-python, src/anthropic/types/message_create_params.py, message.py and usage.py, read on 13 October 2026): a request requires "model", "max_tokens" and "messages";
 *    "system" is a top level field and not a message role; "metadata" and "stop_sequences" are optional and this build sends neither (and no assistant prefill, no tool, no server tool, no MCP server and no URL or file source; the one image block this build can ever send is the base64 one of the separate, opted-in attachment alternative text, see the Vision bullet).
 *    A message answer has type "message", role "assistant", "content" (a list of typed blocks), "model", "stop_reason", "stop_sequence" and "usage". Only text blocks are accepted as the text of an answer, any other block is
 *    refused; of the stop reasons only "end_turn" and "stop_sequence" complete an answer ("refusal", "max_tokens", "pause_turn", "tool_use" and the context window reason are never approved content). The input tokens of
 *    an answer are "input_tokens" plus "cache_creation_input_tokens" plus "cache_read_input_tokens" (the two cache fields may be absent or null, which this build counts as nothing and never reports as a measured zero), and
 *    "output_tokens" is the whole output.
 *  - platform.claude.com/docs/en/build-with-claude/token-counting: POST https://api.anthropic.com/v1/messages/count_tokens takes the model, the system and the messages and answers {"input_tokens": n}, an ESTIMATE
 *    of the input, at no charge but under its own request limits. It is also a disclosure of the content to the provider, so it needs the same consent as the message itself and is never made for a preview.
 *
 *  - platform.claude.com/docs/en/build-with-claude/vision (read on 25 October 2026 from the primary documentation; not run against the real service): a message may hold an image content block whose "source" has "type":
 *    "base64", a "media_type" (JPEG, PNG, GIF or WebP; an animated image is read by its first frame) and the "data"; the image costs about ceil(width / 28) * ceil(height / 28) tokens up to the documented resolution tier,
 *    and the direct API takes at most 10 MB of base64 per image and 32 MB per request. This product never uses those larger limits (VisionImage: 131072 decoded bytes and 1024 pixels a side; VisionRequest: 262144 bytes a body)
 *    and never sends a URL or file source. The token counting page (same date) says the same structured input, base64 images included, can be counted (an estimate, a disclosure of the same content, so it needs the same
 *    consent as the message); the models overview (same date) lists text and image input for the four aliases of Models. This is an interface fact only: it does not establish that a given account may use it, what it costs,
 *    or the quality of an answer.
 *
 * What is NOT established (and so is refused or left as it is, never assumed): REJECTION_RELEASES (whether a request that the provider refuses before any processing is certainly free: until it is, every call that was
 * sent and does not end in an answer with usage stays counted), the real behaviour of any account, model or key, and, for images, the access of an account, the bill and the quality of an answer.
 */
final class Contract {

	/**
	 * The provider.
	 */
	public const PROVIDER = 'anthropic';

	/**
	 * The host and the two paths the family may ever reach (see AnthropicPolicy: nothing else).
	 */
	public const HOST     = 'api.anthropic.com';
	public const MESSAGES = '/v1/messages';
	public const COUNT    = '/v1/messages/count_tokens';

	/**
	 * The value of the "anthropic-version" header.
	 */
	public const VERSION = '2023-06-01';

	/**
	 * Whether the image content blocks of a message are established as an INTERFACE of the provider (base64 source, media types, size and token shape: see the Vision bullet above, read on 25 October 2026). It is a statement
	 * about the documentation only. It sends nothing and grants nothing: every image still needs the separate image setting (off by default), the explicit pixel consent of that exact image and request, the key, the budget,
	 * the post type and object permission, the digest approval and the caller's guard, and it says nothing about an account's access, the cost or the quality.
	 */
	public const IMAGES = true;

	/**
	 * Whether a request that the provider refused with an error status is established to be free (so that its reservation could be released): not in this build, so such a call stays counted as unknown.
	 */
	public const REJECTION_RELEASES = false;

	/**
	 * The words of the error types the provider lists, as this family knows them; a type that is not one of them is "other", whatever it says.
	 */
	public const ERROR_TYPES = array(
		'invalid_request_error',
		'authentication_error',
		'billing_error',
		'permission_error',
		'not_found_error',
		'conflict',
		'request_too_large',
		'rate_limit_error',
		'api_error',
		'timeout_error',
		'overloaded_error',
	);

	/**
	 * Whether the image blocks of a message are established as a provider interface (IMAGES), asked as a question of the contract: a caller never reads the flag as a constant. "Yes" means the interface is documented, never that an image may be sent: the separate image setting and every consent and guard still decide that.
	 */
	public static function images(): bool {
		return self::IMAGES;
	}

	/**
	 * Whether a request that the provider refused with an error status is established to be free (REJECTION_RELEASES), asked as a question of the contract (see images()).
	 */
	public static function rejection_releases(): bool {
		return self::REJECTION_RELEASES;
	}

	/**
	 * The word of an error type: the type when the provider lists it, "other" for anything else.
	 *
	 * @param mixed $type The type as the answer gave it.
	 */
	public static function error_word( mixed $type ): string {
		return is_string( $type ) && in_array( $type, self::ERROR_TYPES, true ) ? $type : 'other';
	}
}
