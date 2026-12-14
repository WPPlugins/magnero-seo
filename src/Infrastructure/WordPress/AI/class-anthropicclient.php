<?php
/**
 * The client of the Claude Messages API.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\AI;

use MagneroSEO\Domain\AI\Answer;
use MagneroSEO\Domain\AI\Contract;
use MagneroSEO\Domain\AI\Counted;
use MagneroSEO\Domain\AI\Limits;
use MagneroSEO\Domain\AI\MessageRequest;
use MagneroSEO\Domain\AI\ModelClient;
use MagneroSEO\Domain\Connections\ServiceCredential;
use MagneroSEO\Infrastructure\Http\Request;
use MagneroSEO\Infrastructure\Http\Response;
use MagneroSEO\Infrastructure\Http\Transport;

/**
 * The only place that talks to the model provider. It makes ONE POST per call, of the exact bytes the payload holds, over the transport it is given (the guarded one: the allowlist of AnthropicPolicy, no redirect
 * followed, a cap on the answer), with the headers of the contract ("x-api-key", "anthropic-version" and the content type) and a wait of at most Limits::COUNT_TIMEOUT seconds for a count and Limits::TIMEOUT for a message. The key
 * is read from the credential for the length of the call and is in the request and nowhere else: nothing of it, of the request or of the message of an error reaches an answer, a word, a draft, a ledger row or a log.
 * It never retries, never follows a redirect, never streams and never sends a tool, an image, a link or a file.
 *
 * What an answer to the message request means (the line between known and unknown):
 *
 *  - 2xx with a message whose usage is readable: the usage is KNOWN. The input tokens are "input_tokens" plus the two cache fields when they are whole numbers (an absent or null cache field is nothing, never a measured
 *    zero), the output tokens are "output_tokens". Then: "end_turn" or "stop_sequence" with only text blocks and some text is OK; "refusal" is REFUSED (an HTTP 200 that is billed and may not match the schema);
 *    "max_tokens" is INCOMPLETE; every other stop reason, a block that is not text or no text at all is INCOMPLETE with the word "unexpected". None of the last three is ever used or tried again.
 *  - 2xx with no readable usage, an answer that is not JSON, not a message or the wrong role: UNKNOWN (the call may have been processed and billed).
 *  - any other status: ERROR, with the status, the word of the error type (Contract::error_word(): the message of the error is never read into anything) and the retry-after seconds when the header is a plain whole number.
 *    What such a call cost is NOT known (Contract::REJECTION_RELEASES), and the gateway counts it so.
 *  - the connection, the certificate or the time failed, the answer was too large, or the redirect that is never followed: UNKNOWN.
 *  - the address or the method was refused by the policy before anything was sent: BLOCKED.
 *
 * What an answer to the count request means: a whole number of at least 1 in "input_tokens" is a count (an estimate); anything else is no count, with a word.
 */
final class AnthropicClient implements ModelClient {

	/**
	 * Creates the client.
	 *
	 * @param Transport $transport The transport that sends (held to AnthropicPolicy by the guard).
	 */
	public function __construct( private readonly Transport $transport ) {
	}

	/**
	 * Asks the provider to count the input tokens of a payload.
	 *
	 * @param MessageRequest    $payload The request.
	 * @param ServiceCredential $key     The credential of the provider.
	 */
	public function count( MessageRequest $payload, ServiceCredential $key ): Counted {
		if ( ServiceCredential::ANTHROPIC_API !== $key->provider() ) {
			return Counted::none( 'key' );
		}

		$answer = $this->post( Contract::COUNT, $payload->count_json(), $key, Limits::COUNT_TIMEOUT );

		if ( '' !== $answer->error ) {
			return Counted::none( Response::BLOCKED === $answer->error ? 'blocked' : ( Response::TOO_LARGE === $answer->error ? 'too_large' : 'transport' ) );
		}

		if ( ! $answer->ok() ) {
			return Counted::none( 'error' );
		}

		$data = $answer->json();

		if ( null === $data || array_is_list( $data ) ) {
			return Counted::none( 'not_json' );
		}

		$tokens = $data['input_tokens'] ?? null;

		return is_int( $tokens ) && $tokens >= 1 ? Counted::of( $tokens ) : Counted::none( 'unexpected' );
	}

	/**
	 * Asks the provider for the message.
	 *
	 * @param MessageRequest    $payload The request.
	 * @param ServiceCredential $key     The credential of the provider.
	 */
	public function complete( MessageRequest $payload, ServiceCredential $key ): Answer {
		if ( ServiceCredential::ANTHROPIC_API !== $key->provider() ) {
			return Answer::blocked( 'key' );
		}

		$answer = $this->post( Contract::MESSAGES, $payload->create_json(), $key, Limits::TIMEOUT );

		if ( '' !== $answer->error ) {
			return Response::BLOCKED === $answer->error ? Answer::blocked( 'blocked' ) : Answer::unknown( Response::TOO_LARGE === $answer->error ? 'too_large' : 'transport' );
		}

		if ( ! $answer->ok() ) {
			return Answer::error( $answer->status, self::error_word( $answer ), self::retry_after( $answer ) );
		}

		return self::message( $answer );
	}

	/**
	 * Makes the one POST.
	 *
	 * @param string            $path    The path of the contract.
	 * @param string            $body    The exact body.
	 * @param ServiceCredential $key     The credential of the provider.
	 * @param int               $timeout The seconds to wait.
	 */
	private function post( string $path, string $body, ServiceCredential $key, int $timeout ): Response {
		$headers = array(
			'x-api-key'         => $key->secret(),
			'anthropic-version' => Contract::VERSION,
			'content-type'      => 'application/json',
		);

		return $this->transport->send( new Request( 'POST', 'https://' . Contract::HOST . $path, $headers, $body, $timeout, Limits::RESPONSE_BYTES ) );
	}

	/**
	 * What a 2xx answer to the message request is.
	 *
	 * @param Response $answer The answer.
	 */
	private static function message( Response $answer ): Answer {
		$data = $answer->json();

		if ( null === $data || array_is_list( $data ) ) {
			return Answer::unknown( 'not_json' );
		}

		if ( 'message' !== ( $data['type'] ?? null ) || 'assistant' !== ( $data['role'] ?? null ) ) {
			return Answer::unknown( 'unexpected' );
		}

		$usage = $data['usage'] ?? null;
		$input = is_array( $usage ) ? $usage['input_tokens'] ?? null : null;
		$out   = is_array( $usage ) ? $usage['output_tokens'] ?? null : null;

		if ( ! is_int( $input ) || ! is_int( $out ) || $input < 0 || $out < 0 ) {
			return Answer::unknown( 'no_usage' );
		}

		foreach ( array( 'cache_creation_input_tokens', 'cache_read_input_tokens' ) as $field ) {
			$extra = $usage[ $field ] ?? null;

			if ( is_int( $extra ) && $extra > 0 ) {
				$input += $extra;
			}
		}

		$stop = $data['stop_reason'] ?? null;

		if ( 'refusal' === $stop ) {
			return Answer::refused( $input, $out );
		}

		if ( 'max_tokens' === $stop ) {
			return Answer::incomplete( $input, $out );
		}

		$text = self::text( $data['content'] ?? null );

		if ( ! in_array( $stop, array( 'end_turn', 'stop_sequence' ), true ) || null === $text || '' === trim( $text ) ) {
			return Answer::incomplete( $input, $out, 'unexpected' );
		}

		return Answer::ok( $text, $input, $out );
	}

	/**
	 * The text of the content blocks of an answer: the text blocks joined in order, or null when the content is not a list or holds a block that is not text.
	 *
	 * @param mixed $content The "content" of the answer.
	 */
	private static function text( mixed $content ): ?string {
		if ( ! is_array( $content ) || ! array_is_list( $content ) || array() === $content ) {
			return null;
		}

		$text = '';

		foreach ( $content as $block ) {
			if ( ! is_array( $block ) || 'text' !== ( $block['type'] ?? null ) || ! is_string( $block['text'] ?? null ) ) {
				return null;
			}

			$text .= $block['text'];
		}

		return $text;
	}

	/**
	 * The word of the error type of an error answer: one of the types the contract lists, or "other". The message of the error is never read.
	 *
	 * @param Response $answer The answer.
	 */
	private static function error_word( Response $answer ): string {
		$data  = $answer->json();
		$error = is_array( $data ) && is_array( $data['error'] ?? null ) ? $data['error'] : array();

		return Contract::error_word( $error['type'] ?? null );
	}

	/**
	 * The seconds the provider asked to wait, when the header is a plain whole number of at most a day, null otherwise.
	 *
	 * @param Response $answer The answer.
	 */
	private static function retry_after( Response $answer ): ?int {
		$value = $answer->headers['retry-after'] ?? '';

		return 1 === preg_match( '/^[0-9]{1,5}$/D', $value ) && (int) $value <= 86400 ? (int) $value : null;
	}
}
