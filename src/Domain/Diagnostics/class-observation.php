<?php
/**
 * What one real request to a page of the same site (and its redirects) observed.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Diagnostics;

/**
 * The outcome of requesting ONE address of the site, as plain data: either no usable answer (state "failed", with the fixed word of why, and for a request that was never sent the
 * word of the gate that stopped it), or an answer (state "answered") with the final status, the address that gave it, the redirects that led there, the content type, whether the
 * body was cut at its bound, the allowlisted response headers (null when they could not be read completely: never "the server sent none") and the facts parsed from an HTML body
 * (null with a fixed word when there is nothing to parse). It holds no body, no cookie and no header besides the two allowlisted ones.
 */
final class Observation {

	public const ANSWERED = 'answered';
	public const FAILED   = 'failed';

	/**
	 * How a redirect chain ended: "" for no redirect or a chain that was followed to an answer, or one of these words.
	 */
	public const END_OFFSITE  = 'offsite';
	public const END_LOOP     = 'loop';
	public const END_TOO_MANY = 'too_many';
	public const END_INVALID  = 'invalid';
	public const END_UNSAFE   = 'unsafe';
	public const END_BUDGET   = 'budget';

	/**
	 * Creates the observation; answered() and failed() are the way in.
	 *
	 * @param string                               $state        ANSWERED or FAILED.
	 * @param string                               $error        The fixed word of a failure, an empty text for an answer.
	 * @param int                                  $status       The final HTTP status, 0 for none.
	 * @param string                               $final_url    The address that gave the final status (cleaned, no fragment), an empty text for none.
	 * @param array<int, array{0: int, 1: string}> $chain        The redirects that were followed: the status and the cleaned address of each hop.
	 * @param string                               $chain_end    How the chain ended (the END words), an empty text when it did not end badly.
	 * @param string                               $type         The content type without parameters, an empty text for none.
	 * @param bool                                 $truncated    Whether the body was cut at its bound.
	 * @param array<string, string[]>|null         $headers      The allowlisted headers with every value, null when they could not be read completely.
	 * @param string                               $headers_note The fixed word for null headers, an empty text otherwise.
	 * @param PageFacts|null                       $facts        The facts of the HTML, null when none were parsed.
	 * @param string                               $facts_note   The fixed word for null facts, an empty text otherwise.
	 */
	private function __construct(
		public readonly string $state,
		public readonly string $error,
		public readonly int $status,
		public readonly string $final_url,
		public readonly array $chain,
		public readonly string $chain_end,
		public readonly string $type,
		public readonly bool $truncated,
		public readonly ?array $headers,
		public readonly string $headers_note,
		public readonly ?PageFacts $facts,
		public readonly string $facts_note,
	) {
	}

	/**
	 * A request that ended without a usable answer.
	 *
	 * @param string                               $error     The fixed word of why.
	 * @param array<int, array{0: int, 1: string}> $chain     The redirects followed before it failed.
	 * @param string                               $chain_end How the chain ended, when it did.
	 */
	public static function failed( string $error, array $chain = array(), string $chain_end = '' ): self {
		return new self( self::FAILED, $error, 0, '', $chain, $chain_end, '', false, null, 'unavailable', null, 'no_answer' );
	}

	/**
	 * A request that was answered.
	 *
	 * @param int                                  $status       The final status.
	 * @param string                               $final_url    The address that gave it.
	 * @param array<int, array{0: int, 1: string}> $chain        The redirects followed.
	 * @param string                               $chain_end    How the chain ended, when it ended badly.
	 * @param string                               $type         The content type.
	 * @param bool                                 $truncated    Whether the body was cut.
	 * @param array<string, string[]>|null         $headers      The allowlisted headers, null when unavailable.
	 * @param string                               $headers_note The word for null headers.
	 * @param PageFacts|null                       $facts        The parsed facts.
	 * @param string                               $facts_note   The word for null facts.
	 */
	public static function answered( int $status, string $final_url, array $chain, string $chain_end, string $type, bool $truncated, ?array $headers, string $headers_note, ?PageFacts $facts, string $facts_note ): self {
		return new self( self::ANSWERED, '', $status, $final_url, $chain, $chain_end, $type, $truncated, $headers, $headers_note, $facts, $facts_note );
	}

	/**
	 * Whether an answer arrived.
	 */
	public function is_answered(): bool {
		return self::ANSWERED === $this->state;
	}

	/**
	 * Whether the final answer is a success status (2xx).
	 */
	public function is_ok(): bool {
		return self::ANSWERED === $this->state && $this->status >= 200 && $this->status < 300;
	}
}
