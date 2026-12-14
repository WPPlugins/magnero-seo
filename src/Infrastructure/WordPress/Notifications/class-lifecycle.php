<?php
/**
 * What a change of the settings does to the deliveries that wait.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Notifications;

use MagneroSEO\Domain\Notifications\Channel;
use MagneroSEO\Domain\Notifications\Delivery;
use MagneroSEO\Domain\Notifications\Outbox;
use MagneroSEO\Domain\Notifications\Settings;
use MagneroSEO\Infrastructure\WordPress\Connections\Context;

/**
 * Keeps a promise that was made to a recipient from outliving the choice that made it. A delivery is planned for a recipient at a revision and waits in the outbox; when the settings change so that it would not be sent
 * any more (the module was switched off, a channel was switched off, the recipient was removed or changed, the Slack channel got another webhook or other choices), the deliveries that only WAIT are cancelled in one
 * compare-and-swap, with the word "settings_changed". A delivery that a run holds (claimed, sending) is left to the run, which looks at the stored settings again right before it sends and skips it, and a delivery that
 * finished is never touched: a message that was sent cannot be recalled. This is a convenience that keeps the list honest, not a guard: the worker's own checks at the moment of sending are the guard.
 *
 * It changes nothing but the outbox and sends nothing.
 */
final class Lifecycle {

	/**
	 * Creates the lifecycle.
	 *
	 * @param Store   $outbox  The store of the outbox.
	 * @param Context $context The time.
	 *
	 * @phpstan-param Store<Outbox> $outbox
	 */
	public function __construct( private readonly Store $outbox, private readonly Context $context ) {
	}

	/**
	 * Whether a waiting delivery would not be sent under these settings.
	 *
	 * @param Delivery $delivery The delivery.
	 * @param Settings $settings The settings.
	 */
	public static function stale( Delivery $delivery, Settings $settings ): bool {
		if ( ! $settings->enabled() ) {
			return true;
		}

		if ( Channel::EMAIL === $delivery->channel ) {
			$recipient = $settings->recipient( $delivery->to );

			return ! $settings->email_on() || null === $recipient || $recipient->rev !== $delivery->rev;
		}

		return ! $settings->slack_ready() || $settings->slack()['rev'] !== $delivery->rev;
	}

	/**
	 * Cancels the deliveries that wait and would not be sent under these settings.
	 *
	 * @param Settings $settings The settings as they are now.
	 * @return int How many deliveries were cancelled.
	 */
	public function reconcile( Settings $settings ): int {
		$now   = $this->context->now();
		$count = 0;
		$done  = $this->outbox->update(
			static function ( Outbox $outbox ) use ( $settings, $now, &$count ): ?Outbox {
				$next  = $outbox->cancelled_where( static fn ( Delivery $delivery ): bool => self::stale( $delivery, $settings ), 'settings_changed', $now );
				$count = $outbox->counts()[ Delivery::SCHEDULED ] - $next->counts()[ Delivery::SCHEDULED ];

				return $next === $outbox ? null : $next;
			}
		);

		return Store::APPLIED === $done['status'] ? $count : 0;
	}
}
