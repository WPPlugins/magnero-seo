<?php
/**
 * The one facade of the notifications: every change and every read, for administrators.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Notifications;

use Closure;
use MagneroSEO\Domain\Notifications\Channel;
use MagneroSEO\Domain\Notifications\Composer;
use MagneroSEO\Domain\Notifications\Delivery;
use MagneroSEO\Domain\Notifications\FactsSource;
use MagneroSEO\Domain\Notifications\Frequency;
use MagneroSEO\Domain\Notifications\History;
use MagneroSEO\Domain\Notifications\Limits;
use MagneroSEO\Domain\Notifications\Outbox;
use MagneroSEO\Domain\Notifications\Recipient;
use MagneroSEO\Domain\Notifications\Result;
use MagneroSEO\Domain\Notifications\Settings;
use MagneroSEO\Domain\Notifications\Topic;
use MagneroSEO\Infrastructure\Queue\Scheduler;
use MagneroSEO\Infrastructure\WordPress\Connections\Context;

/**
 * Everything the screen, the tools and the commands do with the notifications goes through this class, so they cannot disagree, and every call of it asks the one permission closure of the code that composes the plugin
 * (the connections permission, which only an administrator holds and no role policy can delegate; the settings are personal data (addresses) and a credential (the Slack webhook)). Nothing is read for a caller who is not allowed.
 *
 *  - Changes (the settings, the recipients, the Slack channel and its webhook) carry the revision they were based on and are written by compare-and-swap on the exact stored text: a form opened on an older revision, or a
 *    competing write, is STALE and changes nothing. A change that adds an address needs the confirmation of the person (the address agreed to receive these messages); one that removes something needs the confirmation too.
 *    After a change the deliveries that wait and would not be sent any more are cancelled (Lifecycle), and the next run is asked for.
 *  - Reads (the snapshot, the preview, the outbox and the history) send nothing and call no other server. The snapshot and the preview read the stored facts only, with the state (current, stale, unknown) and the time of
 *    each; a number that was not measured is "unknown", never zero. The addresses can be masked for a caller that only needs to tell recipients apart (the tools).
 *  - Sending: schedule() puts one-off summaries into the outbox (the same outbox, the same worker, the same checks); process() runs the worker now (an explicit send). Neither sends anything by itself in this class.
 *    There is no way to put text, an address or a header into a message: it is made by the Composer from numbers and fixed words.
 *  - What is never done: a delivery that is UNKNOWN or FAILED is sent again only by resend(), at the explicit request of a person, as ANOTHER delivery with its own key, and only while none for the same thing is pending;
 *    a cancel of a delivery that a run holds is refused (a message that was sent cannot be recalled); the webhook is never returned, logged, exported or shown in any form but "stored".
 *
 * Every answer is a Result: a fixed code, a fixed detail word, the revision to base the next change on, and counters and words. It never holds an address (but for the snapshot of an administrator that did not ask for the
 * mask), a message text (but for the preview), a secret or a message of another server.
 */
final class Management {

	/**
	 * Creates the management.
	 *
	 * @param Store       $settings   The store of the settings.
	 * @param Store       $outbox     The store of the outbox.
	 * @param Store       $history    The store of the history.
	 * @param KeyStore    $keys       The store of the Slack webhook.
	 * @param Intake      $intake     The planner of deliveries.
	 * @param Worker      $worker     The run that sends.
	 * @param Lifecycle   $lifecycle  What a change does to the deliveries that wait.
	 * @param FactsSource $facts      The facts of the topics.
	 * @param Scheduler   $schedule   The scheduler of the run.
	 * @param Context     $context    The time, the person and the random source.
	 * @param Closure     $can_manage Returns whether the current person may manage the notifications (the connections permission); anything but true is no.
	 * @param Closure     $site_name  Returns the name of the site.
	 * @param Closure     $offset     Takes the Unix time and returns the seconds the site's time is ahead of UTC then.
	 *
	 * @phpstan-param Store<Settings> $settings
	 * @phpstan-param Store<Outbox> $outbox
	 * @phpstan-param Store<History> $history
	 * @phpstan-param Closure(): bool $can_manage
	 * @phpstan-param Closure(): string $site_name
	 * @phpstan-param Closure(int): int $offset
	 */
	public function __construct(
		private readonly Store $settings,
		private readonly Store $outbox,
		private readonly Store $history,
		private readonly KeyStore $keys,
		private readonly Intake $intake,
		private readonly Worker $worker,
		private readonly Lifecycle $lifecycle,
		private readonly FactsSource $facts,
		private readonly Scheduler $schedule,
		private readonly Context $context,
		private readonly Closure $can_manage,
		private readonly Closure $site_name,
		private readonly Closure $offset,
	) {
	}

	/**
	 * Everything a screen or a tool shows of the notifications, or null when the caller may not look.
	 *
	 * @param bool $mask Whether the addresses are written with most of them hidden.
	 * @return array<string, mixed>|null
	 */
	public function snapshot( bool $mask = false ): ?array {
		if ( ! $this->allowed() ) {
			return null;
		}

		$now      = $this->context->now();
		$read     = $this->settings->read( true );
		$settings = $read['doc'];
		$box      = $this->outbox->read( true );
		$hist     = $this->history->read( true );
		$offset   = (int) ( $this->offset )( $now );

		$snapshot = array(
			'state'    => $read['state'],
			'enabled'  => null !== $settings && $settings->enabled(),
			'revision' => null === $settings ? 0 : $settings->revision(),
			'privacy'  => null === $settings ? Settings::NUMBERS : $settings->privacy(),
			'schedule' => array(
				'hour'      => null === $settings ? Limits::DEFAULT_HOUR : $settings->hour(),
				'weekday'   => null === $settings ? Limits::DEFAULT_WEEKDAY : $settings->weekday(),
				'offset'    => $offset,
				'next'      => $this->schedule->next(),
				'automatic' => $this->schedule->is_automatic(),
			),
			'email'    => array(
				'on'         => null !== $settings && $settings->email_on(),
				'recipients' => null === $settings ? array() : array_map( static fn ( Recipient $recipient ): array => self::recipient( $recipient, $mask ), $settings->recipients() ),
				'room'       => null === $settings ? 0 : max( 0, Limits::MAX_RECIPIENTS - count( $settings->recipients() ) ),
			),
			'slack'    => null === $settings ? null : $this->slack_view( $settings, $box['doc'] ),
			'outbox'   => array(
				'state'         => $box['state'],
				'revision'      => null === $box['doc'] ? 0 : $box['doc']->revision(),
				'counts'        => null === $box['doc'] ? array() : $box['doc']->counts(),
				'unfinished'    => null === $box['doc'] ? 0 : $box['doc']->unfinished(),
				'totals'        => null === $box['doc'] ? array() : $box['doc']->totals(),
				'next_ready_at' => null === $box['doc'] ? null : $box['doc']->next_ready_at(),
			),
			'history'  => array(
				'state'    => $hist['state'],
				'revision' => null === $hist['doc'] ? 0 : $hist['doc']->revision(),
				'count'    => null === $hist['doc'] ? 0 : $hist['doc']->count(),
				'last'     => null === $hist['doc'] ? null : $hist['doc']->last(),
			),
			'facts'    => $this->facts->read( $now )->to_array(),
			'limits'   => self::limits(),
		);

		return $snapshot;
	}

	/**
	 * Changes the switches, the level of detail and the schedule of the summaries (give at least one).
	 *
	 * @param bool|null   $enabled  The module switch.
	 * @param bool|null   $email_on The switch of the email channel.
	 * @param bool|null   $slack_on The switch of the Slack channel (it needs the webhook to be stored).
	 * @param string|null $privacy  The level of detail: "numbers" or "rules".
	 * @param int|null    $hour     The hour of the summaries (0 to 23, site time).
	 * @param int|null    $weekday  The weekday of the weekly summary (1 = Monday to 7).
	 * @param int         $revision The revision of the settings the caller saw.
	 */
	public function configure( ?bool $enabled, ?bool $email_on, ?bool $slack_on, ?string $privacy, ?int $hour, ?int $weekday, int $revision ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		if ( null === $enabled && null === $email_on && null === $slack_on && null === $privacy && null === $hour && null === $weekday ) {
			return new Result( Result::INVALID, 'nothing' );
		}

		$actor = $this->context->user();
		$now   = $this->context->now();

		return $this->change(
			$revision,
			static function ( Settings $found ) use ( $enabled, $email_on, $slack_on, $privacy, $hour, $weekday, $actor, $now ): Settings|string {
				$out = $found;

				if ( null !== $enabled ) {
					$out = $out->with_enabled( $enabled, $now );
				}

				if ( null !== $email_on ) {
					$out = $out->with_email_on( $email_on, $now );
				}

				if ( null !== $slack_on ) {
					$step = $out->with_slack_on( $slack_on, $actor, $now );

					if ( null === $step ) {
						return 'slack_on';
					}

					$out = $step;
				}

				if ( null !== $privacy ) {
					$step = $out->with_privacy( $privacy );

					if ( null === $step ) {
						return 'privacy';
					}

					$out = $step;
				}

				if ( null !== $hour || null !== $weekday ) {
					$step = $out->with_schedule( $hour ?? $out->hour(), $weekday ?? $out->weekday() );

					if ( null === $step ) {
						return 'schedule';
					}

					$out = $step;
				}

				return $out->folded( $found );
			}
		);
	}

	/**
	 * Adds a recipient. The caller confirms that the address agreed to receive these messages: the time and the person are kept with it.
	 *
	 * @param string $address   The address.
	 * @param mixed  $topics    The topics (a list of topic words).
	 * @param string $frequency "event", "daily" or "weekly".
	 * @param bool   $confirm   Whether the caller confirms the address agreed.
	 * @param int    $revision  The revision of the settings the caller saw.
	 */
	public function recipient_add( string $address, mixed $topics, string $frequency, bool $confirm, int $revision ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		if ( ! $confirm ) {
			return new Result( Result::INVALID, 'confirm' );
		}

		$actor = $this->context->user();
		$now   = $this->context->now();

		return $this->change(
			$revision,
			static function ( Settings $found ) use ( $address, $topics, $frequency, $actor, $now ): Settings|string {
				$why = $found->check_recipient( $address, $topics, $frequency );

				if ( '' !== $why ) {
					return $why;
				}

				$added = $found->with_recipient_added( $address, $topics, $frequency, $actor, $now );

				return null === $added ? 'input' : $added['settings'];
			},
			static fn ( Settings $changed ): array => array( 'recipient' => ( $changed->recipients()[ count( $changed->recipients() ) - 1 ] ?? null )?->id )
		);
	}

	/**
	 * Changes a recipient: its topics and frequency, or its address (which needs the confirmation of the new address).
	 *
	 * @param string      $id        The recipient.
	 * @param string|null $address   The new address, null to keep it.
	 * @param mixed       $topics    The new topics, null to keep them.
	 * @param string|null $frequency The new frequency, null to keep it.
	 * @param bool        $confirm   Whether the caller confirms a new address agreed.
	 * @param int         $revision  The revision of the settings the caller saw.
	 */
	public function recipient_update( string $id, ?string $address, mixed $topics, ?string $frequency, bool $confirm, int $revision ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		if ( null === $address && null === $topics && null === $frequency ) {
			return new Result( Result::INVALID, 'nothing' );
		}

		$actor = $this->context->user();
		$now   = $this->context->now();

		return $this->change(
			$revision,
			static function ( Settings $found ) use ( $id, $address, $topics, $frequency, $confirm, $actor, $now ): Settings|string|null {
				$recipient = $found->recipient( $id );

				if ( null === $recipient ) {
					return 'not_found';
				}

				if ( null !== $address && ! $confirm && Recipient::canonical( $address ) !== $recipient->address ) {
					return 'confirm';
				}

				$why = $found->check_recipient( $address ?? $recipient->address, $topics ?? $recipient->topics, $frequency ?? $recipient->frequency, $id );

				return '' !== $why ? $why : $found->with_recipient_changed( $id, $address, $topics, $frequency, $actor, $now );
			}
		);
	}

	/**
	 * Removes a recipient (the deliveries that wait for it are cancelled).
	 *
	 * @param string $id       The recipient.
	 * @param bool   $confirm  Whether the caller confirms the removal.
	 * @param int    $revision The revision of the settings the caller saw.
	 */
	public function recipient_remove( string $id, bool $confirm, int $revision ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		if ( ! $confirm ) {
			return new Result( Result::INVALID, 'confirm' );
		}

		return $this->change(
			$revision,
			static fn ( Settings $found ): Settings|string|null => null === $found->recipient( $id ) ? 'not_found' : $found->with_recipient_removed( $id )
		);
	}

	/**
	 * Changes what the Slack channel receives.
	 *
	 * @param mixed  $topics    The topics (a list of topic words).
	 * @param string $frequency "event", "daily" or "weekly".
	 * @param int    $revision  The revision of the settings the caller saw.
	 */
	public function slack_choices( mixed $topics, string $frequency, int $revision ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		$actor = $this->context->user();
		$now   = $this->context->now();

		return $this->change(
			$revision,
			static function ( Settings $found ) use ( $topics, $frequency, $actor, $now ): Settings|string|null {
				$topic_list = Topic::normalize( $topics );

				if ( null === $topic_list ) {
					return 'topics';
				}

				return Frequency::fits( $frequency, $topic_list ) ? $found->with_slack_choices( $topics, $frequency, $actor, $now ) : 'frequency';
			}
		);
	}

	/**
	 * Stores the Slack webhook (write-only: it is never returned). The channel is NOT switched on by it.
	 *
	 * @param string $webhook  The webhook address.
	 * @param bool   $confirm  Whether the caller confirms that messages may be posted to the workspace behind it.
	 * @param int    $revision The revision of the settings the caller saw.
	 */
	public function slack_save( #[\SensitiveParameter] string $webhook, bool $confirm, int $revision ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		if ( ! $confirm ) {
			return new Result( Result::INVALID, 'confirm' );
		}

		return $this->after_key( $this->keys->save( $webhook, $revision, $this->context->now() ) );
	}

	/**
	 * Removes the stored Slack webhook (the Slack channel is switched off and its waiting deliveries are cancelled).
	 *
	 * @param bool $confirm  Whether the caller confirms the removal.
	 * @param int  $revision The revision of the settings the caller saw.
	 */
	public function slack_remove( bool $confirm, int $revision ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		if ( ! $confirm ) {
			return new Result( Result::INVALID, 'confirm' );
		}

		return $this->after_key( $this->keys->remove( $revision, $this->context->now() ) );
	}

	/**
	 * Deletes a stored Slack webhook that can never be opened again (the server key was lost or the row is damaged).
	 *
	 * @param bool $confirm  Whether the caller confirms.
	 * @param int  $revision The revision of the settings the caller saw.
	 */
	public function slack_discard( bool $confirm, int $revision ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		return $this->after_key( $this->keys->discard( $revision, $confirm, $this->context->now() ) );
	}

	/**
	 * The messages that would be made now, one per target, without sending, planning or writing anything and without any request: the exact subject and text, how long it is, whether it was shortened, and the facts
	 * it is made from (with their state). A target that cannot receive is listed with the reason.
	 *
	 * @param string|null $channel A channel to limit it to, null for every channel.
	 * @param string|null $to      A recipient id to limit it to ("s" for the Slack channel), null for every target.
	 * @param mixed       $topics  The topics to preview instead of the ones each target receives, null for the target's own.
	 */
	public function preview( ?string $channel, ?string $to, mixed $topics ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		if ( null !== $channel && ! Channel::is_known( $channel ) ) {
			return new Result( Result::INVALID, 'channel' );
		}

		$override = null === $topics ? null : Topic::normalize( $topics );

		if ( null !== $topics && null === $override ) {
			return new Result( Result::INVALID, 'topics' );
		}

		$basis    = $this->settings->read( true );
		$settings = $basis['doc'];

		if ( null === $settings ) {
			return $this->unreadable( $basis['state'] );
		}

		$now      = $this->context->now();
		$facts    = $this->facts->read( $now );
		$site     = (string) ( $this->site_name )();
		$previews = array();

		foreach ( $settings->targets( true ) as $target ) {
			if ( ( null !== $channel && $target['channel'] !== $channel ) || ( null !== $to && $target['to'] !== $to ) ) {
				continue;
			}

			$message    = Composer::compose( Delivery::MANUAL, 'm:00000000', $override ?? $target['topics'], $facts, $now, $settings->privacy(), $site );
			$text       = Channel::SLACK === $target['channel'] ? $message->slack_text() : $message->email_text();
			$previews[] = array(
				'channel'   => $target['channel'],
				'to'        => $target['to'],
				'topics'    => $message->topics,
				'subject'   => $message->subject,
				'text'      => $text,
				'chars'     => mb_strlen( $text, 'UTF-8' ),
				'truncated' => $message->truncated,
			);
		}

		return new Result(
			Result::OK,
			'',
			$settings->revision(),
			array(
				'previews' => $previews,
				'skipped'  => self::not_ready( $settings, $channel ),
				'facts'    => $facts->to_array(),
				'sent'     => false,
			)
		);
	}

	/**
	 * Plans one-off summaries for the targets that are ready, due now or at a time (up to MANUAL_AHEAD seconds ahead). The deliveries go through the same outbox and the same worker as every other: nothing is sent by this call.
	 * With $dry_run it only says how many would be planned.
	 *
	 * @param string|null $channel A channel to limit it to, null for every channel.
	 * @param int         $at      The Unix time they are due; 0 for now.
	 * @param bool        $dry_run Whether to only count.
	 */
	public function schedule( ?string $channel, int $at, bool $dry_run ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		$now = $this->context->now();
		$due = 0 === $at ? $now : $at;

		if ( null !== $channel && ! Channel::is_known( $channel ) ) {
			return new Result( Result::INVALID, 'channel' );
		}

		if ( $due < $now || $due > $now + Limits::MANUAL_AHEAD ) {
			return new Result( Result::INVALID, 'at' );
		}

		$actor = $this->context->user();

		if ( $actor < 1 ) {
			return new Result( Result::FORBIDDEN );
		}

		$basis    = $this->settings->read( true );
		$settings = $basis['doc'];

		if ( null === $settings ) {
			return $this->unreadable( $basis['state'] );
		}

		if ( ! $settings->enabled() ) {
			return new Result( Result::DISABLED );
		}

		if ( array() === $settings->targets() || ( null !== $channel && array() === array_filter( $settings->targets(), static fn ( array $target ): bool => $target['channel'] === $channel ) ) ) {
			return new Result( Result::UNAVAILABLE, 'no_target', $settings->revision() );
		}

		$report = $this->intake->plan_manual( $settings, $channel, $due, $actor, $dry_run );
		$data   = array(
			'planned'  => $report['added'],
			'existing' => $report['existing'],
			'dry_run'  => $dry_run,
		);

		if ( 'planned' !== $report['status'] ) {
			return match ( $report['status'] ) {
				'unchanged' => new Result( Result::NOTHING, '', $settings->revision(), $data ),
				'blocked' => new Result( Result::BLOCKED, 'outbox', $settings->revision() ),
				'conflict' => new Result( Result::BUSY, '', $settings->revision() ),
				default => new Result( Result::FAILED, 'outbox', $settings->revision() ),
			};
		}

		if ( 'full' === $report['refused'] ) {
			return new Result( Result::UNAVAILABLE, 'outbox_full', $settings->revision(), $data );
		}

		if ( ! $dry_run ) {
			$this->schedule->schedule( max( 1, $due - $now ) );
		}

		return new Result( Result::OK, '', $settings->revision(), $data );
	}

	/**
	 * Cancels a delivery that only waits. A delivery that a run holds, or that finished, is not cancelled: a message that was sent cannot be recalled.
	 *
	 * @param string $id       The delivery.
	 * @param int    $revision The revision of the outbox the caller saw.
	 */
	public function cancel( string $id, int $revision ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		$box = $this->outbox_basis( $revision );

		if ( $box instanceof Result ) {
			return $box;
		}

		$delivery = $box->find( $id );

		if ( null === $delivery ) {
			return new Result( Result::NOT_FOUND, '', $box->revision() );
		}

		if ( Delivery::SCHEDULED !== $delivery->state ) {
			return new Result( Result::INVALID, $delivery->is_unfinished() ? 'in_flight' : 'finished', $box->revision() );
		}

		$now = $this->context->now();

		return $this->outbox_write( $revision, static fn ( Outbox $found ): ?Outbox => $found->cancelled( $id, 'cancelled_by_person', $now ) );
	}

	/**
	 * Cancels every delivery that only waits. Deliveries that a run holds, or that finished, are left as they are.
	 *
	 * @param bool $confirm  Whether the caller confirms.
	 * @param int  $revision The revision of the outbox the caller saw.
	 */
	public function cancel_all( bool $confirm, int $revision ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		if ( ! $confirm ) {
			return new Result( Result::INVALID, 'confirm' );
		}

		$box = $this->outbox_basis( $revision );

		if ( $box instanceof Result ) {
			return $box;
		}

		$now     = $this->context->now();
		$cancel  = static fn (): bool => true;
		$waiting = $box->counts()[ Delivery::SCHEDULED ];

		if ( 0 === $waiting ) {
			return new Result( Result::NOTHING, '', $box->revision() );
		}

		return $this->outbox_write( $revision, static fn ( Outbox $found ): Outbox => $found->cancelled_where( $cancel, 'cancelled_by_person', $now ), array( 'cancelled' => $waiting ) );
	}

	/**
	 * Sends a delivery that is UNKNOWN or FAILED again: ANOTHER delivery with its own key, due now, for the person who asks. It refuses while another one for the same thing is pending (so a second click does not send twice),
	 * and the delivery it repeats is left as it is. The new delivery is judged again when it is taken (the recipient must still be the revision it was planned for).
	 *
	 * @param string $id       The delivery.
	 * @param bool   $confirm  Whether the caller confirms that a message that may already have been received is sent again.
	 * @param int    $revision The revision of the outbox the caller saw.
	 */
	public function resend( string $id, bool $confirm, int $revision ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		if ( ! $confirm ) {
			return new Result( Result::INVALID, 'confirm' );
		}

		$actor = $this->context->user();

		if ( $actor < 1 ) {
			return new Result( Result::FORBIDDEN );
		}

		$box = $this->outbox_basis( $revision );

		if ( $box instanceof Result ) {
			return $box;
		}

		$now  = $this->context->now();
		$plan = $box->resent( $id, $actor, $now );

		if ( null === $plan['outbox'] ) {
			return 'not_found' === $plan['reason'] ? new Result( Result::NOT_FOUND, '', $box->revision() ) : new Result( 'full' === $plan['reason'] ? Result::UNAVAILABLE : Result::INVALID, $plan['reason'], $box->revision() );
		}

		$result = $this->outbox_write(
			$revision,
			static function ( Outbox $found ) use ( $id, $actor, $now ): ?Outbox {
				return $found->resent( $id, $actor, $now )['outbox'];
			},
			array( 'delivery' => $plan['id'] )
		);

		if ( $result->ok() ) {
			$this->schedule->schedule( 1 );
		}

		return $result;
	}

	/**
	 * Lifts the stop of a channel (the webhook was gone) and asks for a run soon. The webhook has to be replaced first for anything to be sent.
	 *
	 * @param string $channel  The channel.
	 * @param int    $revision The revision of the outbox the caller saw.
	 */
	public function lift( string $channel, int $revision ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		if ( ! Channel::is_known( $channel ) ) {
			return new Result( Result::INVALID, 'channel' );
		}

		$box = $this->outbox_basis( $revision );

		if ( $box instanceof Result ) {
			return $box;
		}

		if ( null === $box->halt( $channel ) ) {
			return new Result( Result::NOTHING, '', $box->revision() );
		}

		$result = $this->outbox_write( $revision, static fn ( Outbox $found ): ?Outbox => $found->without_halt( $channel ) === $found ? null : $found->without_halt( $channel ) );

		if ( $result->ok() ) {
			$this->schedule->schedule( 1 );
		}

		return $result;
	}

	/**
	 * Runs the worker now: the same bounded run the schedule makes (it plans what is due and sends what is ready, with every check made at the moment of sending). An explicit send; it does nothing while the module is off.
	 */
	public function process(): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		return $this->worker->run( History::MANUAL );
	}

	/**
	 * One page of the outbox, newest first (no key, no lease token, no address), or null when the caller may not look.
	 *
	 * @param int $page The page number, from 1.
	 * @return array<string, mixed>|null
	 */
	public function outbox_page( int $page ): ?array {
		if ( ! $this->allowed() ) {
			return null;
		}

		$box = $this->outbox->read( true );

		return null === $box['doc']
			? array(
				'state'    => $box['state'],
				'revision' => 0,
				'rows'     => array(),
				'total'    => 0,
				'pages'    => 1,
				'page'     => 1,
			)
			: array_merge(
				array(
					'state'    => $box['state'],
					'revision' => $box['doc']->revision(),
				),
				$box['doc']->page( $page )
			);
	}

	/**
	 * One page of the history, newest first (fixed words and counters only), or null when the caller may not look.
	 *
	 * @param int $page The page number, from 1.
	 * @return array<string, mixed>|null
	 */
	public function history_page( int $page ): ?array {
		if ( ! $this->allowed() ) {
			return null;
		}

		$hist = $this->history->read( true );

		return null === $hist['doc']
			? array(
				'state'    => $hist['state'],
				'revision' => 0,
				'rows'     => array(),
				'total'    => 0,
				'pages'    => 1,
				'page'     => 1,
			)
			: array_merge(
				array(
					'state'    => $hist['state'],
					'revision' => $hist['doc']->revision(),
				),
				$hist['doc']->page( $page )
			);
	}

	/**
	 * Empties the history. The outbox and its keys and marks are not touched: what was already sent or planned is not forgotten.
	 *
	 * @param bool $confirm  Whether the caller confirms.
	 * @param int  $revision The revision of the history the caller saw.
	 */
	public function clear_history( bool $confirm, int $revision ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		if ( ! $confirm ) {
			return new Result( Result::INVALID, 'confirm' );
		}

		$basis = $this->history->read( true );

		if ( null === $basis['doc'] ) {
			return $this->unreadable( $basis['state'] );
		}

		if ( $basis['doc']->revision() !== $revision ) {
			return new Result( Result::STALE, '', $basis['doc']->revision() );
		}

		if ( 0 === $basis['doc']->count() ) {
			return new Result( Result::NOTHING, '', $revision );
		}

		$done = $this->history->update(
			static fn ( History $found ): ?History => $found->revision() === $revision ? $found->cleared() : null
		);

		if ( Store::APPLIED === $done['status'] && null !== $done['doc'] ) {
			return new Result( Result::OK, '', $done['doc']->revision() );
		}

		return new Result( Store::BLOCKED === $done['status'] ? Result::BLOCKED : ( Store::FAILED === $done['status'] ? Result::FAILED : Result::STALE ) );
	}

	/**
	 * The choices that may travel in a settings file (never an address, a person, a time of confirmation or the webhook), or null when the caller may not look or the settings cannot be read.
	 *
	 * @return array<string, mixed>|null
	 */
	public function portable(): ?array {
		if ( ! $this->allowed() ) {
			return null;
		}

		$settings = $this->settings->read( true )['doc'];

		return null === $settings ? null : $settings->portable();
	}

	/**
	 * Whether the current person may manage the notifications.
	 */
	private function allowed(): bool {
		return true === ( $this->can_manage )();
	}

	/**
	 * Changes the settings: the change is made on the settings that were read, must be based on the revision the caller saw, and is written by compare-and-swap on the exact stored text with the same pure change made
	 * again on a fresh read when it loses. The waiting deliveries that would not be sent any more are cancelled and the next run is asked for.
	 *
	 * @param int          $revision The revision the caller saw.
	 * @param Closure      $make     Takes the settings and returns the new settings, a fixed word that refuses the change (the detail of an INVALID answer), or null for "not valid". It must be pure.
	 * @param Closure|null $data     Takes the new settings and returns the data of the answer.
	 *
	 * @phpstan-param Closure(Settings): (Settings|string|null) $make
	 * @phpstan-param (Closure(Settings): array<string, mixed>)|null $data
	 */
	private function change( int $revision, Closure $make, ?Closure $data = null ): Result {
		$basis   = $this->settings->read( true );
		$current = $basis['doc'];

		if ( null === $current ) {
			return $this->unreadable( $basis['state'] );
		}

		if ( $current->revision() !== $revision ) {
			return new Result( Result::STALE, '', $current->revision() );
		}

		$made = $make( $current );

		if ( is_string( $made ) ) {
			return new Result( 'not_found' === $made ? Result::NOT_FOUND : Result::INVALID, $made, $current->revision() );
		}

		if ( null === $made ) {
			return new Result( Result::INVALID, 'input', $current->revision() );
		}

		if ( $made === $current ) {
			return new Result( Result::NOTHING, '', $current->revision() );
		}

		$done = $this->settings->update(
			static function ( Settings $found ) use ( $revision, $make ): ?Settings {
				if ( $found->revision() !== $revision ) {
					return null;
				}

				$out = $make( $found );

				return $out instanceof Settings && $out !== $found ? $out : null;
			}
		);

		if ( Store::APPLIED !== $done['status'] || null === $done['doc'] ) {
			return match ( $done['status'] ) {
				Store::BLOCKED => new Result( Result::BLOCKED, $done['state'] ),
				Store::FAILED => new Result( Result::FAILED ),
				default => new Result( Result::STALE, '', null === $done['doc'] ? 0 : $done['doc']->revision() ),
			};
		}

		$new = $done['doc'];

		$this->lifecycle->reconcile( $new );
		$this->arrange( $new );

		return new Result( Result::OK, '', $new->revision(), null === $data ? array() : $data( $new ) );
	}

	/**
	 * Asks for the next run after a change (or clears the schedule while the module is off).
	 *
	 * @param Settings $settings The settings as they are now.
	 */
	private function arrange( Settings $settings ): void {
		if ( $settings->enabled() ) {
			$this->schedule->schedule( 1 );

			return;
		}

		$this->schedule->clear();
	}

	/**
	 * What a change of the webhook leaves to do: the waiting deliveries that no longer apply are cancelled and the next run is asked for.
	 *
	 * @param Result $result What the key store answered.
	 */
	private function after_key( Result $result ): Result {
		if ( ! $result->ok() ) {
			return $result;
		}

		$settings = $this->settings->read( true )['doc'];

		if ( null !== $settings ) {
			$this->lifecycle->reconcile( $settings );
			$this->arrange( $settings );
		}

		return $result;
	}

	/**
	 * The outbox the caller based a change on, or the answer that says it cannot be changed (unreadable, or another revision than the caller saw).
	 *
	 * @param int $revision The revision the caller saw.
	 */
	private function outbox_basis( int $revision ): Outbox|Result {
		$basis = $this->outbox->read( true );

		if ( null === $basis['doc'] ) {
			return $this->unreadable( $basis['state'] );
		}

		return $basis['doc']->revision() === $revision ? $basis['doc'] : new Result( Result::STALE, '', $basis['doc']->revision() );
	}

	/**
	 * Writes a change of the outbox by compare-and-swap, only on the revision the caller saw.
	 *
	 * @param int                  $revision The revision the caller saw.
	 * @param Closure              $make     Takes the outbox and returns the new outbox, null when it does not apply. It must be pure.
	 * @param array<string, mixed> $data     The data of the answer.
	 *
	 * @phpstan-param Closure(Outbox): (Outbox|null) $make
	 */
	private function outbox_write( int $revision, Closure $make, array $data = array() ): Result {
		$done = $this->outbox->update(
			static fn ( Outbox $found ): ?Outbox => $found->revision() === $revision ? $make( $found ) : null
		);

		if ( Store::APPLIED === $done['status'] && null !== $done['doc'] ) {
			return new Result( Result::OK, '', $done['doc']->revision(), $data );
		}

		return match ( $done['status'] ) {
			Store::BLOCKED => new Result( Result::BLOCKED, $done['state'] ),
			Store::FAILED => new Result( Result::FAILED ),
			default => new Result( Result::STALE, '', null === $done['doc'] ? 0 : $done['doc']->revision() ),
		};
	}

	/**
	 * The answer for a document that cannot be read.
	 *
	 * @param string $state The state of the row.
	 */
	private function unreadable( string $state ): Result {
		return Store::UNAVAILABLE === $state ? new Result( Result::FAILED, 'unavailable' ) : new Result( Result::BLOCKED, $state );
	}

	/**
	 * The channels that cannot receive now, with the fixed word of why.
	 *
	 * @param Settings    $settings The settings.
	 * @param string|null $channel  A channel to limit it to, null for every channel.
	 * @return list<array{channel: string, reason: string}>
	 */
	private static function not_ready( Settings $settings, ?string $channel ): array {
		$rows = array();

		if ( null === $channel || Channel::EMAIL === $channel ) {
			if ( ! $settings->email_on() ) {
				$rows[] = array(
					'channel' => Channel::EMAIL,
					'reason'  => 'channel_off',
				);
			} elseif ( array() === $settings->recipients() ) {
				$rows[] = array(
					'channel' => Channel::EMAIL,
					'reason'  => 'no_recipients',
				);
			}
		}

		if ( ( null === $channel || Channel::SLACK === $channel ) && ! $settings->slack_ready() ) {
			$rows[] = array(
				'channel' => Channel::SLACK,
				'reason'  => $settings->slack()['key']['stored'] ? 'channel_off' : 'no_webhook',
			);
		}

		return $rows;
	}

	/**
	 * One recipient as a row of the snapshot.
	 *
	 * @param Recipient $recipient The recipient.
	 * @param bool      $mask      Whether the address is written with most of it hidden.
	 * @return array<string, mixed>
	 */
	private static function recipient( Recipient $recipient, bool $mask ): array {
		return array(
			'id'        => $recipient->id,
			'address'   => $mask ? $recipient->masked() : $recipient->address,
			'topics'    => $recipient->topics,
			'frequency' => $recipient->frequency,
			'rev'       => $recipient->rev,
			'since'     => $recipient->since,
			'actor'     => $recipient->actor,
		);
	}

	/**
	 * The Slack channel as a row of the snapshot: its choices and the state of the webhook (never the webhook), and whether it is halted.
	 *
	 * @param Settings    $settings The settings.
	 * @param Outbox|null $box      The outbox, null when it cannot be read.
	 * @return array<string, mixed>
	 */
	private function slack_view( Settings $settings, ?Outbox $box ): array {
		$slack = $settings->slack();
		$halt  = null === $box ? null : $box->halt( Channel::SLACK );

		return array(
			'on'        => $slack['on'],
			'topics'    => $slack['topics'],
			'frequency' => $slack['frequency'],
			'rev'       => $slack['rev'],
			'since'     => $slack['since'],
			'actor'     => $slack['actor'],
			'webhook'   => array_merge( $this->keys->status( $settings ), array( 'saved_at' => $slack['key']['saved_at'] ) ),
			'halt'      => $halt,
		);
	}

	/**
	 * Every bound the code enforces, for a screen or a tool to show.
	 *
	 * @return array<string, int>
	 */
	private static function limits(): array {
		return array(
			'recipients'        => Limits::MAX_RECIPIENTS,
			'deliveries'        => Limits::MAX_ENTRIES,
			'unfinished'        => Limits::MAX_UNFINISHED,
			'finished_days'     => Limits::FINISHED_DAYS,
			'history_rows'      => Limits::HISTORY_ROWS,
			'history_days'      => Limits::HISTORY_DAYS,
			'per_run'           => Limits::TICK_DELIVERIES,
			'lease_seconds'     => Limits::LEASE_SECONDS,
			'poll_seconds'      => Limits::POLL_SECONDS,
			'attempts'          => Limits::MAX_ATTEMPTS,
			'alert_cooldown'    => Limits::ALERT_COOLDOWN,
			'alerts_per_day'    => Limits::ALERT_DAILY_CAP,
			'stale_audit_days'  => intdiv( Limits::STALE_AUDIT, 86400 ),
			'manual_ahead_days' => intdiv( Limits::MANUAL_AHEAD, 86400 ),
			'page_rows'         => Limits::PAGE_ROWS,
		);
	}
}
