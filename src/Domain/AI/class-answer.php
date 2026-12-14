<?php
/**
 * What the provider answered to a request for a message.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AI;

/**
 * The answer to one message request, as plain data with a fixed word for its state, and never a word of the provider that was not checked: the text is the text of the content blocks of an answer that completed, the usage
 * are the whole numbers the answer reported, the error is one of the fixed words of Contract::error_word(), and nothing of the request, the key or the message of an error is kept.
 *
 * The states:
 *  - OK: the answer completed ("end_turn" or "stop_sequence") with its text and its usage. The text is still only data (see Validator).
 *  - REFUSED: the provider stopped with "refusal". The answer is an HTTP 200 that is billed and may not hold what the schema asked for: it is never used, and its usage is known.
 *  - INCOMPLETE: the provider stopped at the ceiling of the output tokens ("max_tokens"): the text is cut, is never used, and its usage is known.
 *  - ERROR: the provider answered with an error status and the error body of its API. The request was refused or failed on the provider's side; what it cost is NOT known (see Contract::REJECTION_RELEASES), so the call
 *    stays counted as unknown. The status, the word of the error type and the retry-after seconds (when the provider gave a plain whole number) are kept.
 *  - UNKNOWN: no answer that can be read arrived (the connection broke, the time ran out, the answer was too large, had no usage, or was not what the provider's API answers). The request may have been processed and billed:
 *    never tried again by itself and never counted as zero.
 *  - BLOCKED: nothing was sent (the key could not be opened, the host policy refused the address, the body could not be made). The request certainly did not leave: the tokens held for it are given back.
 */
final class Answer {

	/**
	 * The states.
	 */
	public const OK         = 'ok';
	public const REFUSED    = 'refused';
	public const INCOMPLETE = 'incomplete';
	public const ERROR      = 'error';
	public const UNKNOWN    = 'unknown';
	public const BLOCKED    = 'blocked';

	/**
	 * Creates the value; the named constructors are the way in.
	 *
	 * @param string   $state       One of the states.
	 * @param string   $text        The text of the answer (empty unless the state is OK).
	 * @param int      $input       The input tokens the answer reported (0 when not known).
	 * @param int      $output      The output tokens the answer reported (0 when not known).
	 * @param bool     $usage_known Whether the answer reported its usage.
	 * @param int      $status      The HTTP status that was answered, 0 for none.
	 * @param string   $word        A fixed word that says more (an error type, a reason), empty for none.
	 * @param int|null $retry_after The seconds the provider asked to wait, when it gave a plain whole number.
	 */
	private function __construct(
		public readonly string $state,
		public readonly string $text,
		public readonly int $input,
		public readonly int $output,
		public readonly bool $usage_known,
		public readonly int $status,
		public readonly string $word,
		public readonly ?int $retry_after,
	) {
	}

	/**
	 * An answer that completed.
	 *
	 * @param string $text   The text.
	 * @param int    $input  The input tokens.
	 * @param int    $output The output tokens.
	 */
	public static function ok( string $text, int $input, int $output ): self {
		return new self( self::OK, $text, max( 0, $input ), max( 0, $output ), true, 200, '', null );
	}

	/**
	 * An answer that the provider refused to complete.
	 *
	 * @param int $input  The input tokens.
	 * @param int $output The output tokens.
	 */
	public static function refused( int $input, int $output ): self {
		return new self( self::REFUSED, '', max( 0, $input ), max( 0, $output ), true, 200, 'refusal', null );
	}

	/**
	 * An answer that is not usable text although it was answered with its usage: it stopped at the ceiling of the output tokens ("max_tokens"), or it ended in a way that completes no answer ("unexpected": another
	 * stop reason, a block that is not text, no text).
	 *
	 * @param int    $input  The input tokens.
	 * @param int    $output The output tokens.
	 * @param string $word   "max_tokens" or "unexpected".
	 */
	public static function incomplete( int $input, int $output, string $word = 'max_tokens' ): self {
		return new self( self::INCOMPLETE, '', max( 0, $input ), max( 0, $output ), true, 200, $word, null );
	}

	/**
	 * An error answer of the provider's API.
	 *
	 * @param int      $status      The HTTP status.
	 * @param string   $word        The word of the error type (Contract::error_word()).
	 * @param int|null $retry_after The seconds to wait, or null.
	 */
	public static function error( int $status, string $word, ?int $retry_after ): self {
		return new self( self::ERROR, '', 0, 0, false, $status, $word, $retry_after );
	}

	/**
	 * No answer that can be read arrived.
	 *
	 * @param string $word A fixed word: "timeout", "transport", "too_large", "no_usage", "not_json", "unexpected".
	 */
	public static function unknown( string $word ): self {
		return new self( self::UNKNOWN, '', 0, 0, false, 0, $word, null );
	}

	/**
	 * Nothing was sent.
	 *
	 * @param string $word A fixed word that says why ("key", "blocked", "body").
	 */
	public static function blocked( string $word ): self {
		return new self( self::BLOCKED, '', 0, 0, false, 0, $word, null );
	}
}
