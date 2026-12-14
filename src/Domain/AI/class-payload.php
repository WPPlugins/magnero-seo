<?php
/**
 * The exact request a model call would send.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AI;

use MagneroSEO\Domain\Portability\Canon;

/**
 * The two request bodies of one call, as the exact JSON text that would be sent, and the digest that names them: the body that asks the provider to COUNT the input tokens (the model, the system text and the one user
 * message) and the body that asks for the message (the same three, the ceiling of the output tokens and the answer schema). Nothing is sent by making one. A person who consents consents to THESE bytes (to both of
 * them: the count is also a disclosure of the content), and a call that is about to be made sends the text the digest was taken of, never a rebuilt one: if the content, the model, the ceiling, the prompt or the settings
 * changed since the preview, the digest is another one and the old consent does not apply.
 *
 * The user message is ONE JSON text (the task, the language, the limits and the parts of the page, see Prompts), the system text is the fixed text of the kind, and no tool, no image, no link and no file is part of it
 * (a kind that needs an image, or a Content that carries one, is refused for good: with "image_unverified" while the contract of images is not established and with "image_required" once it is, because the image of
 * an attachment travels only in a VisionRequest). A request body over Limits::REQUEST_BYTES is refused.
 *
 * The ceiling of the tokens a call can take is the one that is shown BEFORE anything is counted: every byte of the request a token, plus the framing the provider adds (Limits::OVERHEAD_TOKENS), plus the whole output the
 * call may produce. It is a worst case, not a prediction: the real use is usually far lower, and a guarded estimate from the provider's count replaces it for the reservation (Estimate).
 */
final class Payload implements SuggestionRequest {

	/**
	 * Creates the value; make() is the way in.
	 *
	 * @param Content              $content     The content that is sent.
	 * @param string               $model       The model.
	 * @param int                  $max_tokens  The ceiling of the output tokens.
	 * @param string               $system      The system text.
	 * @param string               $user        The user message (one JSON text).
	 * @param array<string, mixed> $schema      The schema of the answer.
	 * @param string               $create_json The exact body of the message request.
	 * @param string               $count_json  The exact body of the count request.
	 */
	private function __construct(
		public readonly Content $content,
		public readonly string $model,
		public readonly int $max_tokens,
		public readonly string $system,
		public readonly string $user,
		public readonly array $schema,
		private readonly string $create_json,
		private readonly string $count_json,
	) {
	}

	/**
	 * Makes the payload of a content for a model, or a fixed word that says why there is none: "kind" (not a kind that has a prompt), "model" (not a model of the table, or one without the structured output), "tokens"
	 * (the ceiling is out of bounds or above what the model can answer), "image_unverified" (the kind needs an image, or the content carries one, and the contract of images is not established), "image_required" (the
	 * same, once the contract of images is established: the image is sent only by a VisionRequest, never by this one), "encode" (the text cannot be written as JSON) or "too_large" (the request body is over
	 * Limits::REQUEST_BYTES).
	 *
	 * @param Content $content    The content.
	 * @param string  $model      The model.
	 * @param int     $max_tokens The ceiling of the output tokens.
	 */
	public static function make( Content $content, string $model, int $max_tokens ): self|string {
		$system = Prompts::system( $content->kind );

		if ( '' === $system ) {
			return 'kind';
		}

		if ( ! Models::has( $model ) || ! Models::structured( $model ) ) {
			return 'model';
		}

		if ( $max_tokens < Limits::MAX_TOKENS_MIN || $max_tokens > Limits::MAX_TOKENS_MAX || $max_tokens > Models::max_output( $model ) ) {
			return 'tokens';
		}

		if ( Kind::needs_image( $content->kind ) || null !== $content->image ) {
			return Contract::images() ? 'image_required' : 'image_unverified';
		}

		$user   = Canon::encode(
			array(
				'task'     => $content->kind,
				'language' => $content->language,
				'limits'   => Prompts::limits( $content->kind ),
				'page'     => $content->parts,
			)
		);
		$schema = Prompts::schema( $content->kind );

		if ( null === $user ) {
			return 'encode';
		}

		$messages = array(
			array(
				'role'    => 'user',
				'content' => $user,
			),
		);
		$create   = Canon::encode(
			array(
				'model'         => $model,
				'max_tokens'    => $max_tokens,
				'system'        => $system,
				'messages'      => $messages,
				'output_config' => array(
					'format' => array(
						'type'   => 'json_schema',
						'schema' => $schema,
					),
				),
			)
		);
		$count    = Canon::encode(
			array(
				'model'    => $model,
				'system'   => $system,
				'messages' => $messages,
			)
		);

		if ( null === $create || null === $count ) {
			return 'encode';
		}

		return strlen( $create ) > Limits::REQUEST_BYTES ? 'too_large' : new self( $content, $model, $max_tokens, $system, $user, $schema, $create, $count );
	}

	/**
	 * The content the request was made from (the very instance).
	 */
	public function content(): Content {
		return $this->content;
	}

	/**
	 * The version of the prompts and schemas of the kind of the request.
	 */
	public function prompt_version(): string {
		return Prompts::version( $this->content->kind );
	}

	/**
	 * The word of the kind of the call: the kind of the suggestion.
	 */
	public function kind(): string {
		return $this->content->kind;
	}

	/**
	 * The model.
	 */
	public function model(): string {
		return $this->model;
	}

	/**
	 * The ceiling of the output tokens.
	 */
	public function max_tokens(): int {
		return $this->max_tokens;
	}

	/**
	 * The exact body of the message request.
	 */
	public function create_json(): string {
		return $this->create_json;
	}

	/**
	 * The exact body of the count request.
	 */
	public function count_json(): string {
		return $this->count_json;
	}

	/**
	 * The digest that names both bodies: SHA-256 of the two texts, in this order, with a line feed between them, as 64 hexadecimal characters.
	 */
	public function digest(): string {
		return hash( 'sha256', $this->create_json . "\n" . $this->count_json );
	}

	/**
	 * The bytes of the message request.
	 */
	public function bytes(): int {
		return strlen( $this->create_json );
	}

	/**
	 * The worst case of the input tokens of a call (every byte of the request a token, and the framing): what is shown before anything is counted.
	 */
	public function input_ceiling(): int {
		return strlen( $this->create_json ) + Limits::OVERHEAD_TOKENS;
	}

	/**
	 * The worst case of all the tokens of a call: the input ceiling and the whole output the call may produce.
	 */
	public function ceiling(): int {
		return $this->input_ceiling() + $this->max_tokens;
	}

	/**
	 * What a person is shown to consent to, as plain data: the two requests (the address and the exact body of each, as text) and what is in them.
	 *
	 * @return array{model: string, max_tokens: int, system: string, user: string, schema: string, bytes: int, digest: string, requests: list<array{purpose: string, method: string, url: string, body: string}>}
	 */
	public function readable(): array {
		return array(
			'model'      => $this->model,
			'max_tokens' => $this->max_tokens,
			'system'     => $this->system,
			'user'       => $this->user,
			'schema'     => (string) Canon::encode( $this->schema ),
			'bytes'      => $this->bytes(),
			'digest'     => $this->digest(),
			'requests'   => array(
				array(
					'purpose' => 'count',
					'method'  => 'POST',
					'url'     => 'https://' . Contract::HOST . Contract::COUNT,
					'body'    => $this->count_json,
				),
				array(
					'purpose' => 'message',
					'method'  => 'POST',
					'url'     => 'https://' . Contract::HOST . Contract::MESSAGES,
					'body'    => $this->create_json,
				),
			),
		);
	}
}
