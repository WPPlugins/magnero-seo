<?php
/**
 * One bounded run of the notifications: plans what is due and sends what is ready.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Notifications;

use Closure;
use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\Connections\ServiceCredential;
use MagneroSEO\Domain\Notifications\Channel;
use MagneroSEO\Domain\Notifications\Composer;
use MagneroSEO\Domain\Notifications\Delivery;
use MagneroSEO\Domain\Notifications\FactsSource;
use MagneroSEO\Domain\Notifications\Frequency;
use MagneroSEO\Domain\Notifications\History;
use MagneroSEO\Domain\Notifications\Limits;
use MagneroSEO\Domain\Notifications\Outbox;
use MagneroSEO\Domain\Notifications\Planner;
use MagneroSEO\Domain\Notifications\Result;
use MagneroSEO\Domain\Notifications\Settings;
use MagneroSEO\Domain\Notifications\Verdict;
use MagneroSEO\Infrastructure\Queue\Scheduler;
use MagneroSEO\Infrastructure\WordPress\Connections\Context;
use Throwable;

/**
 * The only place that sends. One run, in this order, never more than TICK_DELIVERIES deliveries:
 *
 *  1. Gates, read from the stored settings themselves: the module is on. Nothing else runs while it is off, and the cron event is cleared then, so a switched-off module leaves no schedule behind.
 *  2. Looks at the leases that ran out (Outbox::recovered()): a delivery that was only claimed goes back to scheduled; one that was sending becomes UNKNOWN (it may have been sent: it is never sent again by itself).
 *  3. Plans what is due (Intake): the summaries of the period and the alerts the facts ask for, each once (idempotency key and marks).
 *  4. For each delivery that is due, one at a time: takes it under a lease by compare-and-swap (only one run holds it), then checks, from the stored rows themselves and as the person whose rights it runs under, that it
 *     may still go: the module is on, the channel is on, the recipient (or the Slack channel) is still the revision the delivery was planned for and was confirmed, the person it runs under still holds the permission, and
 *     for an alert the cause is still there. A delivery for which any of this no longer holds is SKIPPED with the word that says which; nothing is sent.
 *  5. Opens the webhook (Slack) and marks the delivery SENDING by compare-and-swap right BEFORE the request, so that a crash after this point can never be taken for "not sent". It then looks at the settings once more
 *     (and at whether the webhook is still the very one it opened: its binding, its encryption key and the exact bytes of its row, see KeyStore::proves()): a change here is NOT_SENT, and nothing is sent. Only after
 *     that last look is the message made, from the facts of this moment and the level of detail of the settings of THAT look, so a level that an administrator narrowed in between is the level of what leaves the site
 *     (the gate compares the revision of the recipient and of the channel, which a change of the level does not raise).
 *  6. Sends ONE message (the mailer, or one POST to the webhook) and settles the delivery by compare-and-swap, only for the token that holds its lease, by what the attempt came to (Verdict): handed off or accepted, failed,
 *     retry later (a rate limit: at most MAX_ATTEMPTS tries), or UNKNOWN (a timeout or any answer that does not say). A channel whose webhook is gone is halted until a person lifts it.
 *  7. Records the result in the history (a second row) and asks for the next run: at the time the earliest waiting delivery is ready, when a lease runs out, or at the next summary, never later than POLL_SECONDS.
 *
 * Atomicity, honestly: the request to the other side and the rows (the outbox and the history) cannot be one transaction. A run that dies after the request and before step 6 leaves the lease to expire and the delivery
 * becomes UNKNOWN: it is not sent again, and a person decides whether to send another. At-most-once per delivery, never claimed exactly-once. A message that was sent cannot be recalled: cancelling a delivery that
 * a run already holds is refused.
 *
 * What the outcome means: an email that the mail system took is HANDED OFF (not delivered, not read); a Slack message the webhook answered "ok" to is ACCEPTED (not seen). Nothing here is ever described as delivered.
 */
final class Worker {

	/**
	 * Creates the worker.
	 *
	 * @param Store       $settings  The store of the settings.
	 * @param Store       $outbox    The store of the outbox.
	 * @param Store       $history   The store of the history.
	 * @param KeyStore    $keys      The store of the Slack webhook.
	 * @param Intake      $intake    The planner of deliveries.
	 * @param FactsSource $facts     The facts of the topics.
	 * @param Mailer      $mailer    The mail system.
	 * @param SlackSender $slack     The Slack webhook.
	 * @param Scheduler   $schedule  The scheduler of the next run.
	 * @param Context     $context   The time, the site and the random source.
	 * @param Closure     $allows    Takes a user ID and a Permission constant and returns whether that person holds it NOW (the role policy, asked about the person the delivery runs under).
	 * @param Closure     $offset    Takes the Unix time and returns the seconds the site's time is ahead of UTC then.
	 * @param Closure     $site_name Returns the name of the site.
	 *
	 * @phpstan-param Store<Settings> $settings
	 * @phpstan-param Store<Outbox> $outbox
	 * @phpstan-param Store<History> $history
	 * @phpstan-param Closure(int, string): bool $allows
	 * @phpstan-param Closure(int): int $offset
	 * @phpstan-param Closure(): string $site_name
	 */
	public function __construct(
		private readonly Store $settings,
		private readonly Store $outbox,
		private readonly Store $history,
		private readonly KeyStore $keys,
		private readonly Intake $intake,
		private readonly FactsSource $facts,
		private readonly Mailer $mailer,
		private readonly SlackSender $slack,
		private readonly Scheduler $schedule,
		private readonly Context $context,
		private readonly Closure $allows,
		private readonly Closure $offset,
		private readonly Closure $site_name,
	) {
	}

	/**
	 * The callback of the cron event: one run, and the next one asked for when something waits. Nothing runs while the module is off, and the event is cleared then.
	 */
	public function tick(): void {
		$settings = $this->settings->read( true )['doc'];

		if ( null === $settings || ! $settings->enabled() ) {
			$this->schedule->clear();

			return;
		}

		$this->run( History::CRON );
	}

	/**
	 * One run.
	 *
	 * @param string $origin History::CRON or History::MANUAL.
	 */
	public function run( string $origin = History::CRON ): Result {
		try {
			return $this->execute( History::MANUAL === $origin ? History::MANUAL : History::CRON );
		} finally {
			$this->rearm();
		}
	}

	/**
	 * The run itself (see the class comment).
	 *
	 * @param string $origin History::CRON or History::MANUAL.
	 */
	private function execute( string $origin ): Result {
		$now      = $this->context->now();
		$settings = $this->settings->read( true )['doc'];

		if ( null === $settings ) {
			return new Result( Result::BLOCKED, 'settings' );
		}

		if ( ! $settings->enabled() ) {
			return new Result( Result::DISABLED );
		}

		$this->outbox->update(
			static function ( Outbox $outbox ) use ( $now ): ?Outbox {
				$next = $outbox->recovered( $now );

				return $next === $outbox ? null : $next;
			}
		);

		$planned = $this->intake->plan( $now );
		$counts  = array(
			'planned' => $planned['added'],
			'taken'   => 0,
			'failed'  => 0,
			'unknown' => 0,
			'skipped' => 0,
			'retry'   => 0,
			'busy'    => 0,
		);

		for ( $round = 0; $round < Limits::TICK_DELIVERIES; ++$round ) {
			$box = $this->outbox->read( true )['doc'];

			if ( null === $box ) {
				break;
			}

			$due = $box->due( $this->context->now(), 1 );

			if ( array() === $due ) {
				break;
			}

			$word = $this->deliver( $due[0]->id, $origin );

			++$counts[ $word ];

			// Another run holds the delivery, or it could not be taken: the rest waits for the next run instead of fighting for it.
			if ( 'busy' === $word ) {
				break;
			}
		}

		$box = $this->outbox->read( true )['doc'];
		$out = array_merge( $counts, array( 'pending' => null === $box ? 0 : $box->unfinished() ) );

		return array_sum( $counts ) > 0 ? new Result( Result::OK, '', null === $box ? 0 : $box->revision(), $out ) : new Result( Result::NOTHING, '', null === $box ? 0 : $box->revision(), $out );
	}

	/**
	 * Takes one delivery and sends it, or says why it was not sent. Every step reads the stored rows again.
	 *
	 * @param string $id     The delivery.
	 * @param string $origin History::CRON or History::MANUAL.
	 * @return string One of taken, failed, unknown, skipped, retry, busy.
	 */
	private function deliver( string $id, string $origin ): string {
		$now   = $this->context->now();
		$token = $this->context->random( 8 );
		$mine  = false;
		$claim = $this->outbox->update(
			static function ( Outbox $outbox ) use ( $id, $token, $now, &$mine ): ?Outbox {
				$next = $outbox->claim( $id, $token, $now );
				$mine = null !== $next;

				return $next;
			}
		);

		$delivery = null === $claim['doc'] ? null : $claim['doc']->find( $id );

		if ( ! $mine || Store::APPLIED !== $claim['status'] || null === $delivery ) {
			return 'busy';
		}

		$settings = $this->settings->read( true )['doc'];
		$why      = null === $settings ? 'settings_unreadable' : $this->gate( $delivery, $settings );

		if ( null === $settings || '' !== $why ) {
			return $this->skip( $id, $token, '' === $why ? 'settings_unreadable' : $why, $origin );
		}

		$facts = $this->facts->read( $now );

		// An alert is sent only while its cause is still there: the same facts that planned it, judged now.
		if ( Delivery::ALERT === $delivery->kind ) {
			$print = Planner::alert_fingerprint( $facts->get( $delivery->topics[0] ) );
			$base  = (string) preg_replace( '/#[0-9]+$/D', '', $delivery->period );

			if ( null === $print || 'e:' . substr( $print, 0, 8 ) !== $base ) {
				return $this->skip( $id, $token, 'condition_changed', $origin );
			}
		}

		$opened = $this->open( $delivery, $settings );

		if ( '' !== $opened['word'] ) {
			return $this->skip( $id, $token, $opened['word'], $origin );
		}

		$begun = false;
		$begin = $this->outbox->update(
			static function ( Outbox $outbox ) use ( $id, $token, $now, &$begun ): ?Outbox {
				$next  = $outbox->begin( $id, $token, $now );
				$begun = null !== $next;

				return $next;
			}
		);

		if ( ! $begun || Store::APPLIED !== $begin['status'] ) {
			return 'busy';
		}

		$latest = $this->settings_now();
		$late   = null === $latest ? 'settings_unreadable' : $this->gate( $delivery, $latest );

		if ( null !== $latest && '' === $late && null !== $opened['credential'] && ! $this->keys->proves( $latest, $opened ) ) {
			$late = 'key_changed';
		}

		if ( null === $latest || '' !== $late ) {
			return $this->settle( $id, $token, Verdict::not_sent( '' === $late ? 'settings_unreadable' : $late ), $origin );
		}

		try {
			// The text is made only now, from the settings of this last look: the level of detail that an administrator chose between the first look and this one (a change of it raises no revision that the gate above
			// compares) is the level of what is sent, so a message is never more detailed than the settings say at the moment it leaves.
			$message   = Composer::compose( $delivery->kind, $delivery->period, $delivery->topics, $facts, $now, $latest->privacy(), ( $this->site_name )() );
			$recipient = Channel::EMAIL === $delivery->channel ? $latest->recipient( $delivery->to ) : null;
			$verdict   = null !== $opened['credential']
				? $this->slack->send( $opened['credential'], $message->slack_text() )
				: ( null === $recipient ? Verdict::not_sent( 'recipient_gone' ) : $this->mailer->send( $recipient->address, $message->subject, $message->email_text() ) );
		} catch ( Throwable ) {
			$verdict = Verdict::unknown( 'exception' );
		}

		return $this->settle( $id, $token, $verdict, $origin );
	}

	/**
	 * The settings as the stored row has them right now (read from the row itself, never from a cache), or null when they cannot be read. The last look before a request asks it a second time, so that what was read when
	 * the delivery was taken can never stand in for it.
	 */
	private function settings_now(): ?Settings {
		return $this->settings->read( true )['doc'];
	}

	/**
	 * Whether a delivery may still go, from the stored settings: an empty text when it may, else the fixed word of what no longer holds. The person it runs under is asked again here (the role policy, as of now).
	 *
	 * @param Delivery $delivery The delivery.
	 * @param Settings $settings The settings as they are now.
	 */
	private function gate( Delivery $delivery, Settings $settings ): string {
		if ( ! $settings->enabled() ) {
			return 'module_off';
		}

		if ( Channel::EMAIL === $delivery->channel ) {
			$recipient = $settings->recipient( $delivery->to );

			if ( ! $settings->email_on() ) {
				return 'channel_off';
			}

			if ( null === $recipient ) {
				return 'recipient_gone';
			}

			if ( $recipient->rev !== $delivery->rev ) {
				return 'recipient_changed';
			}
		} else {
			if ( ! $settings->slack_ready() ) {
				return 'channel_off';
			}

			if ( $settings->slack()['rev'] !== $delivery->rev ) {
				return 'channel_changed';
			}
		}

		return true === ( $this->allows )( $delivery->actor, Permission::CONNECTIONS ) ? '' : 'actor_not_allowed';
	}

	/**
	 * What a delivery needs to be sent: for Slack the opened webhook and what it was opened under (the binding, the fingerprint of the encryption key and the exact bytes of its row), which the last look before the
	 * request pins the webhook to; for an email nothing.
	 *
	 * @param Delivery $delivery The delivery.
	 * @param Settings $settings The settings.
	 * @return array{word: string, credential: ServiceCredential|null, key_id: string, binding: string, raw: string|null}
	 */
	private function open( Delivery $delivery, Settings $settings ): array {
		if ( Channel::SLACK !== $delivery->channel ) {
			return array(
				'word'       => '',
				'credential' => null,
				'key_id'     => '',
				'binding'    => '',
				'raw'        => null,
			);
		}

		$opened = $this->keys->open( $settings );

		return null === $opened['credential'] && '' === $opened['word'] ? array_replace( $opened, array( 'word' => 'key_missing' ) ) : $opened;
	}

	/**
	 * Ends a delivery that was only claimed (nothing was sent) because something no longer holds, and records it.
	 *
	 * @param string $id     The delivery.
	 * @param string $token  The token of the run.
	 * @param string $word   The fixed word that says why.
	 * @param string $origin History::CRON or History::MANUAL.
	 */
	private function skip( string $id, string $token, string $word, string $origin ): string {
		$now  = $this->context->now();
		$done = $this->outbox->update(
			static fn ( Outbox $outbox ): ?Outbox => $outbox->skipped( $id, $token, $word, $now )
		);
		$kept = null === $done['doc'] ? null : $done['doc']->find( $id );

		if ( Store::APPLIED === $done['status'] && null !== $kept ) {
			$this->record( $kept, $origin, $now );
		}

		return 'skipped';
	}

	/**
	 * Settles a delivery that was sending, by what the attempt came to, and records it. When the settling cannot be written the delivery stays as it is: its lease runs out and it becomes UNKNOWN, which is the honest
	 * thing to say about a request whose result was not recorded.
	 *
	 * @param string  $id      The delivery.
	 * @param string  $token   The token of the run.
	 * @param Verdict $verdict What the attempt came to.
	 * @param string  $origin  History::CRON or History::MANUAL.
	 */
	private function settle( string $id, string $token, Verdict $verdict, string $origin ): string {
		$now  = $this->context->now();
		$done = $this->outbox->update(
			static fn ( Outbox $outbox ): ?Outbox => $outbox->settle( $id, $token, $verdict, $now )
		);
		$kept = null === $done['doc'] ? null : $done['doc']->find( $id );

		if ( Store::APPLIED !== $done['status'] || null === $kept ) {
			return 'unknown';
		}

		$this->record( $kept, $origin, $now );

		return match ( $kept->state ) {
			Delivery::HANDED_OFF, Delivery::ACCEPTED => 'taken',
			Delivery::FAILED => 'failed',
			Delivery::SCHEDULED => 'retry',
			Delivery::SKIPPED => 'skipped',
			default => 'unknown',
		};
	}

	/**
	 * Adds the history row of a delivery that was settled (best effort: the outbox is the record, the history is the account of it).
	 *
	 * @param Delivery $delivery The delivery as it is now.
	 * @param string   $origin   History::CRON or History::MANUAL.
	 * @param int      $now      The time.
	 */
	private function record( Delivery $delivery, string $origin, int $now ): void {
		$this->history->update(
			static fn ( History $history ): History => $history->with_row( $now, $delivery->id, $delivery->channel, $delivery->kind, $delivery->state, $delivery->word, $delivery->attempts, $origin )
		);
	}

	/**
	 * Asks for the next run: at the time the earliest waiting delivery is ready, when a lease runs out, or at the next summary, never later than POLL_SECONDS from now, and not at all when nothing can happen (no
	 * target is ready and nothing waits).
	 */
	private function rearm(): void {
		$settings = $this->settings->read( true )['doc'];

		if ( null === $settings || ! $settings->enabled() ) {
			return;
		}

		$now     = $this->context->now();
		$box     = $this->outbox->read( true )['doc'];
		$targets = $settings->targets();
		$waiting = null !== $box && $box->unfinished() > 0;

		if ( array() === $targets && ! $waiting ) {
			return;
		}

		$at = $now + Limits::POLL_SECONDS;

		if ( null !== $box ) {
			$ready = $box->next_ready_at();
			$lease = $box->next_lease_end();
			$at    = null === $ready ? $at : min( $at, max( $ready, $now + Limits::TICK_DELAY ) );
			$at    = null === $lease ? $at : min( $at, max( $lease + 1, $now + 1 ) );
		}

		$offset = (int) ( $this->offset )( $now );

		foreach ( array_unique( array_column( $targets, 'frequency' ) ) as $frequency ) {
			$next = Frequency::next_due( $frequency, $now, $offset, $settings->hour(), $settings->weekday() );
			$at   = null === $next ? $at : min( $at, max( $next, $now + 1 ) );
		}

		$this->schedule->schedule( max( 1, $at - $now ) );
	}
}
