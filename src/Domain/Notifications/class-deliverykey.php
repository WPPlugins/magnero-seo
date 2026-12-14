<?php
/**
 * The idempotency key of a delivery.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Notifications;

/**
 * Thirty-two hexadecimal characters that are the same for the same thing and different for anything else: the site, the channel, the recipient and the revision of the recipient it was planned for, the kind, the period
 * (or the event) and the topics. The outbox plans a delivery only when no delivery with its key is there, so a run that looks at the same period twice, two runs that overlap and a crash between the plan and the
 * mark that the period was planned all end with one delivery. A recipient that changed (a new revision) is another key: what was promised to the old choices is not sent to the new ones.
 *
 * The key is made of a hash of identities, never of an address, a text or a secret, and it is only ever compared: it opens nothing and says nothing about the recipient.
 */
final class DeliveryKey {

	/**
	 * The key of a planned delivery.
	 *
	 * @param int                $site    The ID of the site (a network has several).
	 * @param string             $channel The channel.
	 * @param string             $to      The recipient id, or "s".
	 * @param int                $rev     The revision of the recipient.
	 * @param string             $kind    The kind of the delivery.
	 * @param string             $period  The period or the event.
	 * @param array<int, string> $topics  The topics.
	 *
	 * @phpstan-param list<string> $topics
	 */
	public static function of( int $site, string $channel, string $to, int $rev, string $kind, string $period, array $topics ): string {
		return substr( hash( 'sha256', implode( "\0", array( 'magneroseo-notification', (string) $site, $channel, $to, (string) $rev, $kind, $period, implode( ',', $topics ) ) ) ), 0, 32 );
	}

	/**
	 * The key of a delivery that a person asked to send again: made of the key of the one it repeats and the number of the repeat, so that asking twice does not make the same key twice.
	 *
	 * @param string $key    The key of the delivery that is repeated.
	 * @param int    $repeat The number of the repeat (1 for the first).
	 */
	public static function again( string $key, int $repeat ): string {
		return substr( hash( 'sha256', $key . "\0" . $repeat ), 0, 32 );
	}
}
