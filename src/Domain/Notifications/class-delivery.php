<?php
/**
 * One delivery of the outbox.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Notifications;

/**
 * One message that is to be sent to one recipient (or to the Slack channel) and what became of it. It holds no text: the message is made from the facts at the moment it is sent, and the delivery holds only what
 * it is pinned to: the channel, the recipient and the revision of the recipient it was planned for, the topics, the kind (a summary of a period, an alert about a change, a one-off summary), the period (what the
 * idempotency key stands for), the person whose rights it runs under, and its place in the life of a delivery:
 *
 *  - SCHEDULED: waits for its time (due), or for the time of the retry after a rate limit (retry).
 *  - CLAIMED: a run took it under a lease and has not started to send. A lease that runs out here sends nothing: the delivery goes back to SCHEDULED.
 *  - SENDING: the run marked it just before the request, so that a crash after this point can never be taken for "not sent". A lease that runs out here leaves it UNKNOWN.
 *  - HANDED_OFF (email): the mail function of the site took it. That is all that is known: not that it was delivered, not that it was read.
 *  - ACCEPTED (Slack): the webhook answered that it took the message. Not that anybody saw it.
 *  - FAILED: the other side, or the product, said clearly that it was NOT sent (the word says why).
 *  - UNKNOWN: it may or may not have been sent (a timeout, an answer that cannot be read, a lease that ran out while sending). It is NEVER sent again by itself: only a person's explicit resend makes another delivery.
 *  - CANCELLED: a person (or a change of the settings) cancelled it before it was taken. A message that was already sent cannot be recalled.
 *  - SKIPPED: not sent because something no longer holds (the recipient changed, the channel was switched off, the cause of an alert is gone, there was nothing to say); the word says which.
 */
final class Delivery {

	public const SCHEDULED  = 'scheduled';
	public const CLAIMED    = 'claimed';
	public const SENDING    = 'sending';
	public const HANDED_OFF = 'handed_off';
	public const ACCEPTED   = 'accepted';
	public const FAILED     = 'failed';
	public const UNKNOWN    = 'unknown';
	public const CANCELLED  = 'cancelled';
	public const SKIPPED    = 'skipped';

	public const DIGEST = 'digest';
	public const ALERT  = 'alert';
	public const MANUAL = 'manual';

	/**
	 * The word of an UNKNOWN delivery whose lease ran out while it was sending (a later answer of the very run that held the lease may still settle it).
	 */
	public const LEASE_EXPIRED = 'lease_expired';

	/**
	 * Creates the value; from_array() and plan() are the way in.
	 *
	 * @param string                        $id       The id ("d12").
	 * @param string                        $key      The idempotency key (32 hexadecimal characters).
	 * @param string                        $channel  The channel.
	 * @param string                        $to       The recipient id, or "s" for the Slack channel.
	 * @param int                           $rev      The revision of the recipient (or of the Slack channel) it was planned for.
	 * @param array<int, string>            $topics   The topics.
	 * @param string                        $kind     DIGEST, ALERT or MANUAL.
	 * @param string                        $period   The period the key stands for.
	 * @param int                           $due      The time it is due.
	 * @param string                        $state    The state.
	 * @param int                           $created  The time it was planned.
	 * @param int                           $updated  The time it last changed.
	 * @param int                           $attempts How many times a request was started for it.
	 * @param int                           $actor    The person whose rights it runs under.
	 * @param array{t: string, u: int}|null $lease    The lease: the token of the run and the time it runs out.
	 * @param string                        $word     The fixed word of the last thing that happened to it, empty for none.
	 * @param int                           $at       The time of that.
	 * @param int                           $sent     The time a request was last started, 0 for never.
	 * @param int                           $retry    The time before which it is not tried again, 0 for none.
	 *
	 * @phpstan-param list<string> $topics
	 */
	private function __construct(
		public readonly string $id,
		public readonly string $key,
		public readonly string $channel,
		public readonly string $to,
		public readonly int $rev,
		public readonly array $topics,
		public readonly string $kind,
		public readonly string $period,
		public readonly int $due,
		public readonly string $state,
		public readonly int $created,
		public readonly int $updated,
		public readonly int $attempts,
		public readonly int $actor,
		public readonly ?array $lease,
		public readonly string $word,
		public readonly int $at,
		public readonly int $sent,
		public readonly int $retry,
	) {
	}

	/**
	 * The states of a delivery that waits or is in flight.
	 *
	 * @return list<string>
	 */
	public static function unfinished_states(): array {
		return array( self::SCHEDULED, self::CLAIMED, self::SENDING );
	}

	/**
	 * Every state.
	 *
	 * @return list<string>
	 */
	public static function states(): array {
		return array( self::SCHEDULED, self::CLAIMED, self::SENDING, self::HANDED_OFF, self::ACCEPTED, self::FAILED, self::UNKNOWN, self::CANCELLED, self::SKIPPED );
	}

	/**
	 * Whether a text has the shape of a period name: a day, a week, an alert or a one-off, with an optional resend number.
	 *
	 * @param mixed $period The text.
	 */
	public static function period_ok( mixed $period ): bool {
		return is_string( $period ) && 1 === preg_match( '/^(?:d:\d{4}-\d{2}-\d{2}|w:\d{4}-W\d{2}|e:[0-9a-f]{8}|m:[0-9a-f]{8})(?:#[1-9][0-9]{0,2})?$/D', $period );
	}

	/**
	 * Makes a new, scheduled delivery.
	 *
	 * @param string             $id      The id.
	 * @param string             $key     The idempotency key.
	 * @param string             $channel The channel.
	 * @param string             $to      The recipient id, or "s".
	 * @param int                $rev     The revision it is planned for.
	 * @param array<int, string> $topics  The topics.
	 * @param string             $kind    The kind.
	 * @param string             $period  The period.
	 * @param int                $due     The time it is due.
	 * @param int                $actor   The person whose rights it runs under.
	 * @param int                $now     The time.
	 *
	 * @phpstan-param list<string> $topics
	 */
	public static function plan( string $id, string $key, string $channel, string $to, int $rev, array $topics, string $kind, string $period, int $due, int $actor, int $now ): ?self {
		return self::from_array(
			array(
				'id'       => $id,
				'key'      => $key,
				'channel'  => $channel,
				'to'       => $to,
				'rev'      => $rev,
				'topics'   => $topics,
				'kind'     => $kind,
				'period'   => $period,
				'due'      => $due,
				'state'    => self::SCHEDULED,
				'created'  => $now,
				'updated'  => $now,
				'attempts' => 0,
				'actor'    => $actor,
				'lease'    => null,
				'word'     => '',
				'at'       => 0,
				'sent'     => 0,
				'retry'    => 0,
			)
		);
	}

	/**
	 * Reads a stored delivery; null when it is not exactly what to_array() writes.
	 *
	 * @param mixed $data The decoded value.
	 */
	public static function from_array( mixed $data ): ?self {
		$keys = array( 'id', 'key', 'channel', 'to', 'rev', 'topics', 'kind', 'period', 'due', 'state', 'created', 'updated', 'attempts', 'actor', 'lease', 'word', 'at', 'sent', 'retry' );

		if ( ! Shape::exact( $data, $keys ) ) {
			return null;
		}

		$topics = Topic::normalize( $data['topics'] );
		$lease  = $data['lease'];

		$shape = is_string( $data['id'] ) && 1 === preg_match( '/^d[1-9][0-9]{0,8}$/D', $data['id'] )
			&& Shape::hex( $data['key'], 32 )
			&& Channel::is_known( $data['channel'] )
			&& is_string( $data['to'] ) && ( Channel::SLACK === $data['channel'] ? 's' === $data['to'] : Recipient::id_ok( $data['to'] ) )
			&& Shape::whole( $data['rev'], 1, 2147483647 )
			&& null !== $topics
			&& Shape::word( $data['kind'], array( self::DIGEST, self::ALERT, self::MANUAL ) )
			&& self::period_ok( $data['period'] )
			&& Shape::whole( $data['due'], 0, 4102444800 ) && Shape::whole( $data['created'], 1, 4102444800 ) && Shape::whole( $data['updated'], 1, 4102444800 )
			&& Shape::word( $data['state'], self::states() )
			&& Shape::whole( $data['attempts'], 0, 100 )
			&& Shape::whole( $data['actor'], 1, 2147483647 )
			&& ( null === $lease || ( Shape::exact( $lease, array( 't', 'u' ) ) && Shape::hex( $lease['t'], 16 ) && Shape::whole( $lease['u'], 1, 4102444800 ) ) )
			&& ( '' === $data['word'] || Shape::token( $data['word'] ) )
			&& Shape::whole( $data['at'], 0, 4102444800 ) && Shape::whole( $data['sent'], 0, 4102444800 ) && Shape::whole( $data['retry'], 0, 4102444800 );

		if ( ! $shape || null === $topics || $topics !== $data['topics'] ) {
			return null;
		}

		$flying = in_array( $data['state'], array( self::CLAIMED, self::SENDING ), true );
		$late   = self::UNKNOWN === $data['state'] && self::LEASE_EXPIRED === $data['word'];

		// A lease belongs to a delivery that is claimed or sending (or whose lease ran out while it was sending, which keeps it so that the very run that held it can still say what came of its request);
		// no other delivery holds one.
		if ( ( $flying || $late ) !== ( null !== $lease ) ) {
			return null;
		}

		return new self( $data['id'], $data['key'], $data['channel'], $data['to'], $data['rev'], $topics, $data['kind'], $data['period'], $data['due'], $data['state'], $data['created'], $data['updated'], $data['attempts'], $data['actor'], $lease, $data['word'], $data['at'], $data['sent'], $data['retry'] );
	}

	/**
	 * The stored form.
	 *
	 * @return array{id: string, key: string, channel: string, to: string, rev: int, topics: list<string>, kind: string, period: string, due: int, state: string, created: int, updated: int, attempts: int, actor: int, lease: array{t: string, u: int}|null, word: string, at: int, sent: int, retry: int}
	 */
	public function to_array(): array {
		return array(
			'id'       => $this->id,
			'key'      => $this->key,
			'channel'  => $this->channel,
			'to'       => $this->to,
			'rev'      => $this->rev,
			'topics'   => $this->topics,
			'kind'     => $this->kind,
			'period'   => $this->period,
			'due'      => $this->due,
			'state'    => $this->state,
			'created'  => $this->created,
			'updated'  => $this->updated,
			'attempts' => $this->attempts,
			'actor'    => $this->actor,
			'lease'    => $this->lease,
			'word'     => $this->word,
			'at'       => $this->at,
			'sent'     => $this->sent,
			'retry'    => $this->retry,
		);
	}

	/**
	 * The same delivery with some fields replaced (and "updated" set to $now); null when the result would not be a valid delivery.
	 *
	 * @param array<string, mixed> $changes The fields to replace.
	 * @param int                  $now     The time.
	 */
	public function with( array $changes, int $now ): ?self {
		return self::from_array( array_replace( $this->to_array(), $changes, array( 'updated' => max( $this->updated, $now ) ) ) );
	}

	/**
	 * Whether the delivery waits or is in flight.
	 */
	public function is_unfinished(): bool {
		return in_array( $this->state, self::unfinished_states(), true );
	}

	/**
	 * The time a scheduled delivery may be taken: its time, or the time of its retry when that is later.
	 */
	public function ready_at(): int {
		return max( $this->due, $this->retry );
	}

	/**
	 * Whether the lease is held by this token and has not run out.
	 *
	 * @param string $token The token.
	 * @param int    $now   The time.
	 */
	public function held_by( string $token, int $now ): bool {
		return null !== $this->lease && hash_equals( $this->lease['t'], $token ) && $this->lease['u'] > $now;
	}

	/**
	 * Whether the lease belongs to this token, running out or not (the very run that took it).
	 *
	 * @param string $token The token.
	 */
	public function owned_by( string $token ): bool {
		return null !== $this->lease && hash_equals( $this->lease['t'], $token );
	}
}
