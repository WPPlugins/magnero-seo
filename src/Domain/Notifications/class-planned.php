<?php
/**
 * A delivery that the planner wants in the outbox.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Notifications;

/**
 * What the planner hands to the outbox for one delivery: the target (a channel and a recipient with the revision it was judged for), what it is about (topics, kind, period), when it is due, the person whose rights it
 * runs under, the idempotency key, and the "already planned" mark that goes with it (for an alert, the topic and the fingerprint of the facts it is about; for a summary, the frequency and the name of the period).
 * A value only: planning it changes nothing.
 */
final class Planned {

	/**
	 * Creates the value.
	 *
	 * @param string                                $channel The channel.
	 * @param string                                $to      The recipient id, or "s".
	 * @param int                                   $rev     The revision of the recipient it was judged for.
	 * @param array<int, string>                    $topics  The topics.
	 * @param string                                $kind    DIGEST, ALERT or MANUAL.
	 * @param string                                $period  The period or the event.
	 * @param int                                   $due     The time it is due.
	 * @param int                                   $actor   The person whose rights it runs under.
	 * @param string                                $key     The idempotency key.
	 * @param array{topic: string, fp: string}|null $mark    The "already planned" mark, null for none (a one-off).
	 *
	 * @phpstan-param list<string> $topics
	 */
	public function __construct(
		public readonly string $channel,
		public readonly string $to,
		public readonly int $rev,
		public readonly array $topics,
		public readonly string $kind,
		public readonly string $period,
		public readonly int $due,
		public readonly int $actor,
		public readonly string $key,
		public readonly ?array $mark = null,
	) {
	}
}
