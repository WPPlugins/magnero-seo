<?php
/**
 * What an attempt to send came to.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Notifications;

/**
 * The answer of a channel to one attempt, in the few kinds the outbox can act on. The line it draws is between what is KNOWN and what is not:
 *
 *  - TAKEN: the other side said it took the message (the webhook answered "ok", the mail function returned true). An email is then HANDED_OFF, a Slack message ACCEPTED; neither says it was delivered or read.
 *  - REFUSED: the message was provably not sent (the mail function returned false, the webhook said the payload is invalid, the address was refused before any request). It is FAILED and never tried again by itself.
 *  - HALT: provably not sent, and nothing will be until a person acts (the webhook is gone or forbidden). The channel stops.
 *  - RETRY: provably not taken, and the other side said when to come back (a rate limit). The delivery waits, at most MAX_ATTEMPTS times.
 *  - UNKNOWN: it may or may not have been sent (the request timed out, the connection broke, the answer is not the one expected, the server failed, an exception was thrown after the request started). The delivery
 *    is UNKNOWN and is NOT tried again: another message could be a duplicate of one that arrived.
 *  - NOT_SENT: something the delivery depends on changed before the request was made; nothing was sent. The delivery is SKIPPED.
 *
 * The word is a fixed lower case word, never a text of the other side, an address or a part of a webhook.
 */
final class Verdict {

	public const TAKEN    = 'taken';
	public const REFUSED  = 'refused';
	public const HALT     = 'halt';
	public const RETRY    = 'retry';
	public const UNKNOWN  = 'unknown';
	public const NOT_SENT = 'not_sent';

	/**
	 * Creates the verdict; the named constructors are the way in.
	 *
	 * @param string $kind        One of the kind constants.
	 * @param string $word        A fixed word that says more.
	 * @param int    $status      The HTTP status of the answer, 0 when there was none.
	 * @param int    $retry_after Seconds the other side asked to wait, 0 for none.
	 */
	private function __construct(
		public readonly string $kind,
		public readonly string $word,
		public readonly int $status = 0,
		public readonly int $retry_after = 0,
	) {
	}

	/**
	 * The other side took it.
	 *
	 * @param int $status The HTTP status, 0 for none (an email).
	 */
	public static function taken( int $status = 0 ): self {
		return new self( self::TAKEN, 'ok', $status );
	}

	/**
	 * Provably not sent.
	 *
	 * @param string $word   The fixed word.
	 * @param int    $status The HTTP status, 0 for none.
	 */
	public static function refused( string $word, int $status = 0 ): self {
		return new self( self::REFUSED, self::plain( $word ), $status );
	}

	/**
	 * Provably not sent, and the channel stops until a person acts.
	 *
	 * @param string $word   The fixed word.
	 * @param int    $status The HTTP status, 0 for none.
	 */
	public static function halted( string $word, int $status = 0 ): self {
		return new self( self::HALT, self::plain( $word ), $status );
	}

	/**
	 * Provably not taken; try again after a wait.
	 *
	 * @param string $word        The fixed word.
	 * @param int    $status      The HTTP status.
	 * @param int    $retry_after Seconds the other side asked to wait.
	 */
	public static function retry_later( string $word, int $status, int $retry_after ): self {
		return new self( self::RETRY, self::plain( $word ), $status, max( 0, min( 86400, $retry_after ) ) );
	}

	/**
	 * It may or may not have been sent.
	 *
	 * @param string $word   The fixed word.
	 * @param int    $status The HTTP status, 0 for none.
	 */
	public static function unknown( string $word, int $status = 0 ): self {
		return new self( self::UNKNOWN, self::plain( $word ), $status );
	}

	/**
	 * Nothing was sent because something changed first.
	 *
	 * @param string $word The fixed word.
	 */
	public static function not_sent( string $word ): self {
		return new self( self::NOT_SENT, self::plain( $word ) );
	}

	/**
	 * Whether the other side took the message.
	 */
	public function took(): bool {
		return self::TAKEN === $this->kind;
	}

	/**
	 * A fixed word: a plain lower case word of at most 30 characters, "failed" for anything else, so that no text of another server is ever kept.
	 *
	 * @param string $word The word.
	 */
	private static function plain( string $word ): string {
		return Shape::token( $word ) ? $word : 'failed';
	}
}
