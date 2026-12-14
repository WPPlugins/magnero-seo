<?php
/**
 * Where a notification goes.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Notifications;

/**
 * The closed set of the channels: an email (one message to one address, handed to the mail system of the site) and a Slack message (one post to the one incoming webhook of the site). Both are OFF until an
 * administrator switches them on, and a channel that is on still sends nothing without a recipient (an address with its confirmation) or a stored webhook.
 *
 * What a channel can say about a delivery is bounded by what it knows: an email that wp_mail() returned true for was HANDED OFF to the mail system, never "delivered"; a Slack post that the
 * webhook answered "ok" to was ACCEPTED by Slack, never "read". A request that timed out says nothing about whether the other side took the message.
 */
final class Channel {

	public const EMAIL = 'email';
	public const SLACK = 'slack';

	/**
	 * The channels.
	 *
	 * @return list<string>
	 */
	public static function all(): array {
		return array( self::EMAIL, self::SLACK );
	}

	/**
	 * Whether a value is a channel.
	 *
	 * @param mixed $value The value.
	 */
	public static function is_known( mixed $value ): bool {
		return is_string( $value ) && in_array( $value, self::all(), true );
	}

	/**
	 * The most characters of the text a channel sends.
	 *
	 * @param string $channel The channel.
	 */
	public static function text_limit( string $channel ): int {
		return self::SLACK === $channel ? Limits::SLACK_TEXT_CHARS : Limits::EMAIL_BODY_CHARS;
	}

	/**
	 * The state a delivery of this channel ends in when the other side took it: HANDED_OFF for an email, ACCEPTED for Slack.
	 *
	 * @param string $channel The channel.
	 */
	public static function taken_state( string $channel ): string {
		return self::SLACK === $channel ? Delivery::ACCEPTED : Delivery::HANDED_OFF;
	}
}
