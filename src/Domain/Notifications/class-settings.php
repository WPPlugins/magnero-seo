<?php
/**
 * What an administrator chose for the notifications.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Notifications;

/**
 * The versioned document of the choices, as plain data with no secret in it: the module switch (OFF until somebody turns it on), the level of detail of a message, the hour and the weekday of the summaries
 * (site time), the email channel (its switch, OFF by default, and at most MAX_RECIPIENTS recipients) and the Slack channel (its switch, OFF by default, the topics and the frequency it receives, and the pairing of
 * its stored webhook: whether one is stored, the binding it was saved under, never the address, never a part of it and never a digest of it).
 *
 * Nothing is sent because of a stored choice alone. A delivery needs the module on, its channel on, and a recipient that was confirmed (an address with the time and the person who confirmed it) or a webhook that is
 * stored and paired. Every change makes the revision grow by one, so a form that was opened on an older revision is refused; every writer also names the exact stored text it is based on (Store). The
 * revision of ONE recipient (and of the Slack channel) grows with every change of what it receives, and a delivery that was planned for an older revision is never sent (see Recipient).
 *
 * Switching the module or the email channel on records the time (armed_at). A target is written to only from the later of its own confirmation and that time (targets()), so switching something on never sends
 * a summary for a period that was already over, nor an alert for something that happened before. Turning the Slack channel on needs the webhook to be stored; removing the webhook turns the channel off in
 * the same change, so the document never says "on" without something to send to.
 *
 * A stored value that is not exactly what to_array() writes (another version, another shape) is not a Settings: from_stored() answers null and the caller keeps what is stored and refuses to replace it.
 */
final class Settings implements Document {

	/**
	 * The version of the document.
	 */
	public const VERSION = 1;

	/**
	 * The levels of detail of a message: counts only, or counts and the fixed names of the rules.
	 */
	public const NUMBERS = 'numbers';
	public const RULES   = 'rules';

	/**
	 * Creates the value; defaults() and from_stored() are the way in.
	 *
	 * @param int                   $revision   The revision.
	 * @param bool                  $enabled    The module switch.
	 * @param int                   $armed_at   The time the module or the email channel was last switched on (0 for never): nothing that was due before it is sent.
	 * @param string                $privacy    NUMBERS or RULES.
	 * @param int                   $hour       The hour of the summaries (site time).
	 * @param int                   $weekday    The weekday of the weekly summary (1 = Monday).
	 * @param bool                  $email_on   The switch of the email channel.
	 * @param int                   $next_id    The number the next recipient gets.
	 * @param array<int, Recipient> $recipients The recipients.
	 * @param array<string, mixed>  $slack      The Slack channel: on, topics, frequency, rev, since, actor and the pairing of the webhook (key).
	 *
	 * @phpstan-param list<Recipient> $recipients
	 * @phpstan-param array{on: bool, topics: list<string>, frequency: string, rev: int, since: int, actor: int, key: array{stored: bool, binding: string, saved_at: int}} $slack
	 */
	private function __construct(
		private readonly int $revision,
		private readonly bool $enabled,
		private readonly int $armed_at,
		private readonly string $privacy,
		private readonly int $hour,
		private readonly int $weekday,
		private readonly bool $email_on,
		private readonly int $next_id,
		private readonly array $recipients,
		private readonly array $slack,
	) {
	}

	/**
	 * The settings of a site that chose nothing: everything off, no recipient, no webhook.
	 */
	public static function defaults(): self {
		return new self(
			0,
			false,
			0,
			self::NUMBERS,
			Limits::DEFAULT_HOUR,
			Limits::DEFAULT_WEEKDAY,
			false,
			1,
			array(),
			array(
				'on'        => false,
				'topics'    => Topic::all(),
				'frequency' => Frequency::WEEKLY,
				'rev'       => 1,
				'since'     => 0,
				'actor'     => 0,
				'key'       => array(
					'stored'   => false,
					'binding'  => '',
					'saved_at' => 0,
				),
			)
		);
	}

	/**
	 * Reads a stored document; null when it is not exactly what to_array() writes.
	 *
	 * @param array<array-key, mixed> $document The decoded document.
	 */
	public static function from_stored( array $document ): ?self {
		if ( ! Shape::exact( $document, array( 'version', 'revision', 'enabled', 'armed_at', 'privacy', 'schedule', 'email', 'slack' ) ) || self::VERSION !== $document['version'] ) {
			return null;
		}

		$schedule = $document['schedule'];
		$email    = $document['email'];
		$slack    = self::read_slack( $document['slack'] );

		if ( ! Shape::whole( $document['revision'], 0, 2147483647 ) || ! is_bool( $document['enabled'] ) || ! Shape::whole( $document['armed_at'], 0, 4102444800 ) || ! Shape::word( $document['privacy'], array( self::NUMBERS, self::RULES ) ) ) {
			return null;
		}

		if ( ! Shape::exact( $schedule, array( 'hour', 'weekday' ) ) || ! Shape::whole( $schedule['hour'], 0, 23 ) || ! Shape::whole( $schedule['weekday'], 1, 7 ) ) {
			return null;
		}

		if ( ! Shape::exact( $email, array( 'on', 'next_id', 'recipients' ) ) || ! is_bool( $email['on'] ) || ! Shape::whole( $email['next_id'], 1, 999999 ) || ! Shape::list_of( $email['recipients'], Limits::MAX_RECIPIENTS ) ) {
			return null;
		}

		$recipients = self::read_recipients( $email['recipients'], $email['next_id'] );

		if ( null === $recipients || null === $slack ) {
			return null;
		}

		return new self( $document['revision'], $document['enabled'], $document['armed_at'], $document['privacy'], $schedule['hour'], $schedule['weekday'], $email['on'], $email['next_id'], $recipients, $slack );
	}

	/**
	 * The document that is stored.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'version'  => self::VERSION,
			'revision' => $this->revision,
			'enabled'  => $this->enabled,
			'armed_at' => $this->armed_at,
			'privacy'  => $this->privacy,
			'schedule' => array(
				'hour'    => $this->hour,
				'weekday' => $this->weekday,
			),
			'email'    => array(
				'on'         => $this->email_on,
				'next_id'    => $this->next_id,
				'recipients' => array_map( static fn ( Recipient $recipient ): array => $recipient->to_array(), $this->recipients ),
			),
			'slack'    => $this->slack,
		);
	}

	/**
	 * The revision: grows by one with every change.
	 */
	public function revision(): int {
		return $this->revision;
	}

	/**
	 * Whether the module switch is on.
	 */
	public function enabled(): bool {
		return $this->enabled;
	}

	/**
	 * The time the module or the email channel was last switched on, 0 for never. A summary that was due before it, and an event that happened before it, is not for the people who are about to be written to: the first
	 * message after switching something on is the next one, never one for a period that was over already.
	 */
	public function armed_at(): int {
		return $this->armed_at;
	}

	/**
	 * NUMBERS or RULES.
	 */
	public function privacy(): string {
		return $this->privacy;
	}

	/**
	 * The hour of the summaries, in the site's time.
	 */
	public function hour(): int {
		return $this->hour;
	}

	/**
	 * The weekday of the weekly summary (1 = Monday to 7 = Sunday).
	 */
	public function weekday(): int {
		return $this->weekday;
	}

	/**
	 * Whether the email channel is on.
	 */
	public function email_on(): bool {
		return $this->email_on;
	}

	/**
	 * Whether the Slack channel is on.
	 */
	public function slack_on(): bool {
		return $this->slack['on'];
	}

	/**
	 * The recipients, in the order they were added.
	 *
	 * @return list<Recipient>
	 */
	public function recipients(): array {
		return $this->recipients;
	}

	/**
	 * One recipient, null when there is none with that id.
	 *
	 * @param string $id The id.
	 */
	public function recipient( string $id ): ?Recipient {
		foreach ( $this->recipients as $recipient ) {
			if ( $recipient->id === $id ) {
				return $recipient;
			}
		}

		return null;
	}

	/**
	 * The Slack channel: its switch, the topics and the frequency it receives, its revision, the time and the person that confirmed it, and the pairing of the stored webhook.
	 *
	 * @return array{on: bool, topics: list<string>, frequency: string, rev: int, since: int, actor: int, key: array{stored: bool, binding: string, saved_at: int}}
	 */
	public function slack(): array {
		return $this->slack;
	}

	/**
	 * Whether a Slack message could be sent now: the channel is on and the webhook is stored (whether it opens is for the key store to say).
	 */
	public function slack_ready(): bool {
		return $this->slack['on'] && $this->slack['key']['stored'];
	}

	/**
	 * What may receive something now, one row per target: every confirmed recipient while the email channel is on, and the Slack channel while it is ready. Nothing when the module is off (unless the caller asks for
	 * the targets as they would be, which is what a preview shows).
	 *
	 * @param bool $even_off Whether to answer for a module that is off as if it were on.
	 * @return list<array{channel: string, to: string, rev: int, since: int, actor: int, topics: list<string>, frequency: string}>
	 */
	public function targets( bool $even_off = false ): array {
		if ( ! $this->enabled && ! $even_off ) {
			return array();
		}

		$rows = array();

		// The time a target is written to from: the later of its own confirmation and the time something was last switched on.
		if ( $this->email_on ) {
			foreach ( $this->recipients as $recipient ) {
				$rows[] = array(
					'channel'   => Channel::EMAIL,
					'to'        => $recipient->id,
					'rev'       => $recipient->rev,
					'since'     => max( $recipient->since, $this->armed_at ),
					'actor'     => $recipient->actor,
					'topics'    => $recipient->topics,
					'frequency' => $recipient->frequency,
				);
			}
		}

		if ( $this->slack_ready() ) {
			$rows[] = array(
				'channel'   => Channel::SLACK,
				'to'        => 's',
				'rev'       => $this->slack['rev'],
				'since'     => max( $this->slack['since'], $this->armed_at ),
				'actor'     => $this->slack['actor'],
				'topics'    => $this->slack['topics'],
				'frequency' => $this->slack['frequency'],
			);
		}

		return $rows;
	}

	/**
	 * The choices that may travel in a settings file: the switches, the level of detail, the schedule and what the channels receive. Never an address, a person, a time of confirmation, a webhook or its pairing: a file
	 * does not confirm anybody and cannot carry a secret. A site that imports it chooses its own recipients and stores its own webhook.
	 *
	 * @return array{enabled: bool, privacy: string, hour: int, weekday: int, email_on: bool, slack: array{topics: list<string>, frequency: string}}
	 */
	public function portable(): array {
		return array(
			'enabled'  => $this->enabled,
			'privacy'  => $this->privacy,
			'hour'     => $this->hour,
			'weekday'  => $this->weekday,
			'email_on' => $this->email_on,
			'slack'    => array(
				'topics'    => $this->slack['topics'],
				'frequency' => $this->slack['frequency'],
			),
		);
	}

	/**
	 * The module switch. Switching it on records the time (see armed_at()).
	 *
	 * @param bool $enabled Whether it is on.
	 * @param int  $now     The time.
	 */
	public function with_enabled( bool $enabled, int $now ): self {
		return $enabled === $this->enabled ? $this : $this->next(
			array(
				'enabled'  => $enabled,
				'armed_at' => $enabled ? max( 0, $now ) : $this->armed_at,
			)
		);
	}

	/**
	 * The level of detail of a message; null when it is not one of the two.
	 *
	 * @param string $privacy NUMBERS or RULES.
	 */
	public function with_privacy( string $privacy ): ?self {
		if ( ! Shape::word( $privacy, array( self::NUMBERS, self::RULES ) ) ) {
			return null;
		}

		return $privacy === $this->privacy ? $this : $this->next( array( 'privacy' => $privacy ) );
	}

	/**
	 * The hour and the weekday of the summaries; null when one is out of range.
	 *
	 * @param int $hour    The hour (0 to 23), site time.
	 * @param int $weekday The weekday (1 to 7).
	 */
	public function with_schedule( int $hour, int $weekday ): ?self {
		if ( ! Shape::whole( $hour, 0, 23 ) || ! Shape::whole( $weekday, 1, 7 ) ) {
			return null;
		}

		return $hour === $this->hour && $weekday === $this->weekday ? $this : $this->next(
			array(
				'hour'    => $hour,
				'weekday' => $weekday,
			)
		);
	}

	/**
	 * The switch of the email channel. Switching it on records the time (see armed_at()).
	 *
	 * @param bool $on  Whether it is on.
	 * @param int  $now The time.
	 */
	public function with_email_on( bool $on, int $now ): self {
		return $on === $this->email_on ? $this : $this->next(
			array(
				'email_on' => $on,
				'armed_at' => $on ? max( 0, $now ) : $this->armed_at,
			)
		);
	}

	/**
	 * The switch of the Slack channel. Turning it on needs the webhook to be stored and records who confirmed it and when; turning it off keeps the topics and the pairing. Null when it cannot be turned on.
	 *
	 * @param bool $on    Whether it is on.
	 * @param int  $actor The person who changed it.
	 * @param int  $now   The time.
	 */
	public function with_slack_on( bool $on, int $actor, int $now ): ?self {
		if ( $on === $this->slack['on'] ) {
			return $this;
		}

		if ( $on && ( ! $this->slack['key']['stored'] || $actor < 1 || $now < 1 ) ) {
			return null;
		}

		return $this->next(
			array(
				'slack' => array_replace(
					$this->slack,
					array(
						'on'    => $on,
						'rev'   => $this->slack['rev'] + 1,
						'since' => $on ? $now : $this->slack['since'],
						'actor' => $on ? $actor : $this->slack['actor'],
					)
				),
			)
		);
	}

	/**
	 * The topics and the frequency the Slack channel receives; null when they are not valid together.
	 *
	 * @param mixed  $topics    The topics as sent.
	 * @param string $frequency The frequency.
	 * @param int    $actor     The person who changed them.
	 * @param int    $now       The time.
	 */
	public function with_slack_choices( mixed $topics, string $frequency, int $actor, int $now ): ?self {
		$normal = Topic::normalize( $topics );

		if ( null === $normal || ! Frequency::fits( $frequency, $normal ) || $actor < 1 || $now < 1 ) {
			return null;
		}

		if ( $normal === $this->slack['topics'] && $frequency === $this->slack['frequency'] ) {
			return $this;
		}

		return $this->next(
			array(
				'slack' => array_replace(
					$this->slack,
					array(
						'topics'    => $normal,
						'frequency' => $frequency,
						'rev'       => $this->slack['rev'] + 1,
						'since'     => $this->slack['on'] ? $now : $this->slack['since'],
						'actor'     => $this->slack['on'] ? $actor : $this->slack['actor'],
					)
				),
			)
		);
	}

	/**
	 * The pairing of the webhook: whether one is stored and the binding it was saved under. Removing it turns the Slack channel off in the same change, and every change of the pairing is a new revision of the channel,
	 * so a delivery planned under the old webhook is never sent under the new one.
	 *
	 * @param bool   $stored  Whether a webhook is stored.
	 * @param string $binding The identity of this configuration the webhook was saved for (16 hexadecimal characters), empty for none.
	 * @param int    $now     The time.
	 */
	public function with_slack_key( bool $stored, string $binding, int $now ): self {
		$key = $stored && Shape::hex( $binding, 16 ) && $now > 0
			? array(
				'stored'   => true,
				'binding'  => $binding,
				'saved_at' => $now,
			)
			: array(
				'stored'   => false,
				'binding'  => '',
				'saved_at' => 0,
			);

		if ( $key === $this->slack['key'] ) {
			return $this;
		}

		return $this->next(
			array(
				'slack' => array_replace(
					$this->slack,
					array(
						'on'  => $key['stored'] ? $this->slack['on'] : false,
						'rev' => $this->slack['rev'] + 1,
						'key' => $key,
					)
				),
			)
		);
	}

	/**
	 * Why a recipient (or a change of one) is refused, empty when it is fine: "address" (not one plain address), "topics", "frequency" (does not fit the topics), "duplicate" (another recipient has the address) or "full".
	 *
	 * @param string      $address   The address as typed.
	 * @param mixed       $topics    The topics as sent.
	 * @param string      $frequency The frequency.
	 * @param string|null $except    The id of the recipient that is being changed (its own address is not a duplicate), null for a new one.
	 */
	public function check_recipient( string $address, mixed $topics, string $frequency, ?string $except = null ): string {
		$canonical = Recipient::canonical( $address );
		$normal    = Topic::normalize( $topics );

		if ( ! Recipient::address_ok( $canonical ) ) {
			return 'address';
		}

		if ( null === $normal ) {
			return 'topics';
		}

		if ( ! Frequency::fits( $frequency, $normal ) ) {
			return 'frequency';
		}

		foreach ( $this->recipients as $recipient ) {
			if ( $recipient->id !== $except && strtolower( $recipient->address ) === strtolower( $canonical ) ) {
				return 'duplicate';
			}
		}

		return null === $except && count( $this->recipients ) >= Limits::MAX_RECIPIENTS ? 'full' : '';
	}

	/**
	 * Adds a recipient that was confirmed. Null when check_recipient() would refuse it.
	 *
	 * @param string $address   The address as typed.
	 * @param mixed  $topics    The topics as sent.
	 * @param string $frequency The frequency.
	 * @param int    $actor     The person who confirmed the address.
	 * @param int    $now       The time.
	 * @return array{settings: self, id: string}|null
	 */
	public function with_recipient_added( string $address, mixed $topics, string $frequency, int $actor, int $now ): ?array {
		if ( '' !== $this->check_recipient( $address, $topics, $frequency ) || $actor < 1 || $now < 1 || $this->next_id >= 999999 ) {
			return null;
		}

		$id        = 'r' . $this->next_id;
		$recipient = Recipient::create( $id, Recipient::canonical( $address ), (array) Topic::normalize( $topics ), $frequency, 1, $now, $actor );

		if ( null === $recipient ) {
			return null;
		}

		return array(
			'settings' => $this->next(
				array(
					'next_id'    => $this->next_id + 1,
					'recipients' => array_merge( $this->recipients, array( $recipient ) ),
				)
			),
			'id'       => $id,
		);
	}

	/**
	 * Changes a recipient: a new address (which needs a new confirmation: the opt-in time and person move), other topics or another frequency. Null when the recipient is not there or check_recipient() would refuse it.
	 *
	 * @param string      $id        The recipient.
	 * @param string|null $address   The new address, null to keep it.
	 * @param mixed       $topics    The new topics, null to keep them.
	 * @param string|null $frequency The new frequency, null to keep it.
	 * @param int         $actor     The person who made the change.
	 * @param int         $now       The time.
	 */
	public function with_recipient_changed( string $id, ?string $address, mixed $topics, ?string $frequency, int $actor, int $now ): ?self {
		$current = $this->recipient( $id );

		if ( null === $current || $actor < 1 || $now < 1 ) {
			return null;
		}

		$address   = Recipient::canonical( $address ?? $current->address );
		$topics    = $topics ?? $current->topics;
		$frequency = $frequency ?? $current->frequency;

		if ( '' !== $this->check_recipient( $address, $topics, $frequency, $id ) ) {
			return null;
		}

		$changed = $current->changed( $address, (array) Topic::normalize( $topics ), $frequency, $actor, $now );

		if ( null === $changed ) {
			return null;
		}

		return $changed === $current ? $this : $this->next(
			array(
				'recipients' => array_map( static fn ( Recipient $recipient ): Recipient => $recipient->id === $id ? $changed : $recipient, $this->recipients ),
			)
		);
	}

	/**
	 * Removes a recipient. Null when there is none with that id.
	 *
	 * @param string $id The recipient.
	 */
	public function with_recipient_removed( string $id ): ?self {
		if ( null === $this->recipient( $id ) ) {
			return null;
		}

		return $this->next(
			array(
				'recipients' => array_values( array_filter( $this->recipients, static fn ( Recipient $recipient ): bool => $recipient->id !== $id ) ),
			)
		);
	}

	/**
	 * These settings as ONE change of a base: several steps made one after the other (each one made the revision grow) are written as a single change of the document, so the revision is the base's plus one.
	 * The settings themselves when nothing changed.
	 *
	 * @param self $base The settings the steps started from.
	 */
	public function folded( self $base ): self {
		$mine   = $this->to_array();
		$theirs = $base->to_array();

		unset( $mine['revision'], $theirs['revision'] );

		if ( $mine === $theirs ) {
			return $base;
		}

		return new self( $base->revision + 1, $this->enabled, $this->armed_at, $this->privacy, $this->hour, $this->weekday, $this->email_on, $this->next_id, $this->recipients, $this->slack );
	}

	/**
	 * The same settings with some fields replaced and the revision one higher.
	 *
	 * @param array<string, mixed> $changes The fields: enabled, armed_at, privacy, hour, weekday, email_on, next_id, recipients, slack.
	 *
	 * @phpstan-param array{enabled?: bool, armed_at?: int, privacy?: string, hour?: int, weekday?: int, email_on?: bool, next_id?: int, recipients?: list<Recipient>, slack?: array{on: bool, topics: list<string>, frequency: string, rev: int, since: int, actor: int, key: array{stored: bool, binding: string, saved_at: int}}} $changes
	 */
	private function next( array $changes ): self {
		return new self(
			$this->revision + 1,
			$changes['enabled'] ?? $this->enabled,
			$changes['armed_at'] ?? $this->armed_at,
			$changes['privacy'] ?? $this->privacy,
			$changes['hour'] ?? $this->hour,
			$changes['weekday'] ?? $this->weekday,
			$changes['email_on'] ?? $this->email_on,
			$changes['next_id'] ?? $this->next_id,
			$changes['recipients'] ?? $this->recipients,
			$changes['slack'] ?? $this->slack
		);
	}

	/**
	 * Reads the Slack part of a stored document.
	 *
	 * @param mixed $slack The decoded value.
	 * @return array{on: bool, topics: list<string>, frequency: string, rev: int, since: int, actor: int, key: array{stored: bool, binding: string, saved_at: int}}|null
	 */
	private static function read_slack( mixed $slack ): ?array {
		if ( ! Shape::exact( $slack, array( 'on', 'topics', 'frequency', 'rev', 'since', 'actor', 'key' ) ) || ! is_bool( $slack['on'] ) || ! is_string( $slack['frequency'] ) ) {
			return null;
		}

		$topics = Topic::normalize( $slack['topics'] );
		$key    = $slack['key'];

		if ( null === $topics || $topics !== $slack['topics'] || ! Frequency::fits( $slack['frequency'], $topics ) ) {
			return null;
		}

		if ( ! Shape::whole( $slack['rev'], 1, 2147483647 ) || ! Shape::whole( $slack['since'], 0, 4102444800 ) || ! Shape::whole( $slack['actor'], 0, 2147483647 ) || ( $slack['since'] > 0 ) !== ( $slack['actor'] > 0 ) ) {
			return null;
		}

		if ( ! Shape::exact( $key, array( 'stored', 'binding', 'saved_at' ) ) || ! is_bool( $key['stored'] ) || ! is_string( $key['binding'] ) || ! is_int( $key['saved_at'] ) ) {
			return null;
		}

		$paired = $key['stored'] ? Shape::hex( $key['binding'], 16 ) && Shape::whole( $key['saved_at'], 1, 4102444800 ) : '' === $key['binding'] && 0 === $key['saved_at'];

		// A channel that is on has something to send to and was confirmed by somebody.
		if ( ! $paired || ( $slack['on'] && ( ! $key['stored'] || $slack['since'] < 1 ) ) ) {
			return null;
		}

		return array(
			'on'        => $slack['on'],
			'topics'    => $topics,
			'frequency' => $slack['frequency'],
			'rev'       => $slack['rev'],
			'since'     => $slack['since'],
			'actor'     => $slack['actor'],
			'key'       => array(
				'stored'   => $key['stored'],
				'binding'  => $key['binding'],
				'saved_at' => $key['saved_at'],
			),
		);
	}

	/**
	 * Reads the recipients of a stored document: every one strict, the ids and the addresses all different, every id below the number the next one gets.
	 *
	 * @param array<int, mixed> $rows    The decoded list.
	 * @param int               $next_id The number the next recipient gets.
	 * @return list<Recipient>|null
	 */
	private static function read_recipients( array $rows, int $next_id ): ?array {
		$recipients = array();
		$ids        = array();
		$addresses  = array();

		foreach ( $rows as $row ) {
			$recipient = Recipient::from_array( $row );

			if ( null === $recipient ) {
				return null;
			}

			$lower = strtolower( $recipient->address );

			if ( isset( $ids[ $recipient->id ] ) || isset( $addresses[ $lower ] ) || (int) substr( $recipient->id, 1 ) >= $next_id ) {
				return null;
			}

			$ids[ $recipient->id ] = true;
			$addresses[ $lower ]   = true;
			$recipients[]          = $recipient;
		}

		return $recipients;
	}
}
