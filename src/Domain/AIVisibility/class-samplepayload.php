<?php
/**
 * The exact request of one brand sample.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AIVisibility;

use MagneroSEO\Domain\AI\Contract;
use MagneroSEO\Domain\AI\Limits as AiLimits;
use MagneroSEO\Domain\AI\MessageRequest;
use MagneroSEO\Domain\AI\Models;
use MagneroSEO\Domain\Portability\Canon;

/**
 * The two request bodies of one sample, as the exact JSON text that would be sent: the fixed system text (SampleLabel::SYSTEM) and the ONE prompt that an administrator wrote, as the only user message. No page of the
 * site, no title, no brand name and no other text is added to it: what the model is asked is exactly what the person typed, and what a person consents to is exactly this text, the model and the ceiling of the answer. The
 * answer is free text (no structured output, no tool). The digest names both bodies, and the worst case of the tokens is every byte of the request a token plus the framing plus the whole answer, as for every call of the
 * family.
 */
final class SamplePayload implements MessageRequest {

	/**
	 * Creates the value; make() is the way in.
	 *
	 * @param string $prompt      The prompt, exactly as it is sent.
	 * @param string $model       The model.
	 * @param int    $max_tokens  The ceiling of the output tokens.
	 * @param string $create_json The exact body of the message request.
	 * @param string $count_json  The exact body of the count request.
	 */
	private function __construct(
		public readonly string $prompt,
		private readonly string $model,
		private readonly int $max_tokens,
		private readonly string $create_json,
		private readonly string $count_json,
	) {
	}

	/**
	 * Makes the request of a prompt, or a fixed word that says why there is none: "prompt" (empty, too long or not plain), "model" (not a model of the table), "tokens" (out of bounds or above what the model can
	 * answer), "encode" or "too_large".
	 *
	 * @param string $prompt     The prompt.
	 * @param string $model      The model.
	 * @param int    $max_tokens The ceiling of the output tokens.
	 */
	public static function make( string $prompt, string $model, int $max_tokens ): self|string {
		if ( '' === $prompt || mb_strlen( $prompt, 'UTF-8' ) > Limits::PROMPT_CHARS || ! mb_check_encoding( $prompt, 'UTF-8' ) || 1 === preg_match( '/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f<>]/', $prompt ) ) {
			return 'prompt';
		}

		if ( ! Models::has( $model ) ) {
			return 'model';
		}

		if ( $max_tokens < Limits::TOKENS_MIN || $max_tokens > Limits::TOKENS_MAX || $max_tokens > Models::max_output( $model ) ) {
			return 'tokens';
		}

		$messages = array(
			array(
				'role'    => 'user',
				'content' => $prompt,
			),
		);
		$create   = Canon::encode(
			array(
				'model'      => $model,
				'max_tokens' => $max_tokens,
				'system'     => SampleLabel::SYSTEM,
				'messages'   => $messages,
			)
		);
		$count    = Canon::encode(
			array(
				'model'    => $model,
				'system'   => SampleLabel::SYSTEM,
				'messages' => $messages,
			)
		);

		if ( null === $create || null === $count ) {
			return 'encode';
		}

		return strlen( $create ) > AiLimits::REQUEST_BYTES ? 'too_large' : new self( $prompt, $model, $max_tokens, $create, $count );
	}

	/**
	 * The word of the kind of the call, as the ledger names it.
	 */
	public function kind(): string {
		return 'sample';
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
	 * The digest that names both bodies (SHA-256 of the two texts with a line feed between them, 64 hexadecimal characters).
	 */
	public function digest(): string {
		return hash( 'sha256', $this->create_json . "\n" . $this->count_json );
	}

	/**
	 * The worst case of all the tokens of the call: every byte of the request a token, the framing and the whole output.
	 */
	public function ceiling(): int {
		return strlen( $this->create_json ) + AiLimits::OVERHEAD_TOKENS + $this->max_tokens;
	}

	/**
	 * What a person is shown to consent to: the two requests as text and what is in them.
	 *
	 * @return array{model: string, max_tokens: int, system: string, user: string, bytes: int, digest: string, requests: list<array{purpose: string, method: string, url: string, body: string}>}
	 */
	public function readable(): array {
		return array(
			'model'      => $this->model,
			'max_tokens' => $this->max_tokens,
			'system'     => SampleLabel::SYSTEM,
			'user'       => $this->prompt,
			'bytes'      => strlen( $this->create_json ),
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
