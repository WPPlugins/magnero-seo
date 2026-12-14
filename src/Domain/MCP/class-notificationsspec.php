<?php
/**
 * The tools of the notifications.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\MCP;

use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\Notifications\Channel;
use MagneroSEO\Domain\Notifications\Frequency;
use MagneroSEO\Domain\Notifications\Limits;
use MagneroSEO\Domain\Notifications\Settings;
use MagneroSEO\Domain\Notifications\Topic;

/**
 * Definitions only (see Tool). The notifications belong to the connections (they hold personal data, the addresses of recipients, and a credential, the Slack webhook), so every tool needs the connections permission,
 * which only an administrator holds and no role policy can delegate; the MCP server's own switches and the write switch come first, exactly as for every other tool. The family has its own handler and its own service
 * (the management of the notifications): it is not part of any other family, whose services it never touches.
 *
 * What no tool does:
 *
 *  - take or return the Slack webhook (it is typed by an administrator on the screen and stored encrypted; a tool can only remove it) or an address of any server;
 *  - take the text of a message, a subject, a header, an attachment or a path: a message is made by the product from numbers and fixed words, and a tool can only preview it;
 *  - return an address in clear: the addresses of recipients are shown with most of them hidden, and a message never names another recipient;
 *  - send anything by itself. Only notifications-process sends, only with confirm:true, only what the outbox holds, and every delivery is judged again at the moment it is sent (the module, the channel, the recipient
 *    and its revision, the person it runs under and the cause of an alert);
 *  - claim that a message was delivered or read: an email that the mail system took is "handed_off", a Slack message the webhook accepted is "accepted", a request that timed out is "unknown" and is never sent again by itself;
 *  - report a count of 404 requests of a period: the 404 summary is stored URLs and cumulative counters, and says so.
 *
 * Its family word is "notifications": the composition adds it to the families of the catalog (Tool::FAMILY_NOTIFICATIONS and the list of the screen) when it wires the family.
 */
final class NotificationsSpec {

	/**
	 * The family of these tools.
	 */
	public const FAMILY = 'notifications';

	/**
	 * The tools of the notifications.
	 *
	 * @return list<Tool>
	 */
	public static function tools(): array {
		$perm     = Permission::CONNECTIONS;
		$settings = array( 'expected_revision' => Schema::counter( 'The revision notifications-status returned for the settings.' ) );
		$outbox   = array( 'expected_revision' => Schema::counter( 'The outbox revision notifications-status (or notifications-outbox) returned.' ) );
		$topics   = Schema::array_of( Schema::choice( Topic::all(), 'A topic: seo_alert (the last site audit), sitemap_alert (what the sitemap is doing) or notfound_summary (the stored 404 URLs and their cumulative counters).' ), count( Topic::all() ), 'The topics; each once.', 1, true );
		$freq     = Schema::choice( Frequency::all(), 'event (an alert when a topic that can alert changes; not for notfound_summary), daily or weekly (one summary per period).' );
		$channel  = Schema::choice( Channel::all(), 'The channel.' );
		$delivery = array(
			'type'        => 'string',
			'pattern'     => '^d[1-9][0-9]{0,8}$',
			'description' => 'The id of a delivery, as the outbox lists it (for example d12).',
		);
		$person   = array(
			'type'        => 'string',
			'pattern'     => '^r[1-9][0-9]{0,5}$',
			'description' => 'The id of a recipient, as the status lists it (for example r2).',
		);

		return array(
			new Tool( 'notifications-status', self::FAMILY, Tool::MODE_READ, 'Read the notifications', 'Reads the state of the notifications: the module switch and the revision every change must carry, the level of detail, the schedule of the summaries, the email channel with its recipients (the addresses are shown with most of them hidden, with the topics, the frequency, the revision and the time each address was confirmed), the Slack channel (its choices and whether a webhook is stored, never the webhook), the outbox (how many deliveries are in each state, its revision and the next time one is ready), the history summary, the facts every topic is measured from (each with its state, current, stale or unknown, the time of its source and exact numbers) and every limit the code enforces. Sends nothing and calls no other server. Administrators only.', Schema::object(), $perm ),
			new Tool(
				'notifications-preview',
				self::FAMILY,
				Tool::MODE_READ,
				'Preview the notifications',
				'Shows the messages that would be made now, one per target that can receive: the exact subject and text, how long it is, whether it was shortened and the facts it is made from. A target that cannot receive is listed with the reason. It is made from stored data only, sends nothing, plans nothing, writes nothing and calls no other server. The numbers are exact counts or "unknown"; a stale fact says that it is old. Administrators only.',
				Schema::object(
					array(
						'channel' => $channel,
						'to'      => array(
							'type'        => 'string',
							'pattern'     => '^(?:s|r[1-9][0-9]{0,5})$',
							'description' => 'Only this target: a recipient id, or "s" for the Slack channel.',
						),
						'topics'  => $topics,
					)
				),
				$perm
			),
			new Tool( 'notifications-outbox', self::FAMILY, Tool::MODE_READ, 'Read the notification outbox', 'Reads one page (' . Limits::PAGE_ROWS . ' rows, newest first) of the outbox: the id, the channel, the target (a recipient id or "s"), the kind, the period, the topics, the state (scheduled, claimed, sending, handed_off, accepted, failed, unknown, cancelled or skipped), a fixed word that says why, the times, the number of tries, and the revision a cancel, a resend or a lift must carry. No address, no key, no text. "handed_off" means the mail system of the site took the email, not that it arrived; "accepted" means the webhook took the message, not that anybody saw it; "unknown" means it may or may not have been sent. Administrators only.', Schema::object( array( 'page' => Schema::page( (int) ceil( Limits::MAX_ENTRIES / Limits::PAGE_ROWS ) ) ) ), $perm ),
			new Tool( 'notifications-history', self::FAMILY, Tool::MODE_READ, 'Read the notification history', 'Reads one page (' . Limits::PAGE_ROWS . ' rows, newest first) of the history of the last ' . Limits::HISTORY_ROWS . ' settled deliveries within ' . Limits::HISTORY_DAYS . ' days: the time, the delivery, the channel, the kind, the state it ended in, a fixed word, the try and who started the run. No address, no text and nothing a server answered. Administrators only.', Schema::object( array( 'page' => Schema::page( (int) ceil( Limits::HISTORY_ROWS / Limits::PAGE_ROWS ) ) ) ), $perm ),
			new Tool(
				'notifications-configure',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Change the notification settings',
				'Changes the module switch, the two channel switches, the level of detail of a message and the hour and weekday of the summaries (give at least one). Everything is off until switched on. Switching a channel on sends nothing by itself; the Slack channel needs a stored webhook. Switching the module or a channel off cancels the deliveries that only wait; a message that was already sent cannot be recalled. Administrators only.',
				Schema::object(
					$settings + array(
						'enabled'       => Schema::flag( 'True switches the notifications on, false off.' ),
						'email_enabled' => Schema::flag( 'True switches the email channel on, false off.' ),
						'slack_enabled' => Schema::flag( 'True switches the Slack channel on (it needs a stored webhook), false off.' ),
						'detail'        => Schema::choice( array( Settings::NUMBERS, Settings::RULES ), 'numbers: counts only; rules: counts and the fixed names of the audit rules. A message never holds an address, a path or the text of a page.' ),
						'hour'          => Schema::whole( 0, 23, 'The hour of the summaries, in the time of the site.' ),
						'weekday'       => Schema::whole( 1, 7, 'The weekday of the weekly summary, 1 = Monday to 7 = Sunday.' ),
					),
					array( 'expected_revision' )
				),
				$perm
			),
			new Tool(
				'notifications-recipient-add',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Add an email recipient',
				'Adds one email address with the topics and the frequency it receives. confirm:true says that the person behind the address agreed to receive these messages; the time and the person who confirmed are kept. An address is judged in one plain shape (one address, no name, no list), must not be there already, and at most ' . Limits::MAX_RECIPIENTS . ' fit. Every recipient is sent to alone and never sees another. Nothing is sent by adding. Administrators only.',
				Schema::object(
					$settings + array(
						'address'   => Schema::text( Limits::ADDRESS_BYTES, 'The email address.', 3 ),
						'topics'    => $topics,
						'frequency' => $freq,
						'confirm'   => Schema::confirm( 'Confirms that the person behind the address agreed to receive these messages.' ),
					),
					array( 'expected_revision', 'address', 'topics', 'frequency', 'confirm' )
				),
				$perm,
				null,
				null,
				false,
				false
			),
			new Tool(
				'notifications-recipient-update',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Change an email recipient',
				'Changes the topics, the frequency or the address of one recipient (give at least one). A new address needs confirm:true (the new person agreed) and moves the time and the person of the confirmation. Every change makes a new revision of the recipient: a delivery that was planned for the old one is not sent. Administrators only.',
				Schema::object(
					$settings + array(
						'id'        => $person,
						'address'   => Schema::text( Limits::ADDRESS_BYTES, 'The new email address.', 3 ),
						'topics'    => $topics,
						'frequency' => $freq,
						'confirm'   => Schema::flag( 'True confirms that the person behind a new address agreed to receive these messages.' ),
					),
					array( 'expected_revision', 'id' )
				),
				$perm
			),
			new Tool(
				'notifications-recipient-remove',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Remove an email recipient',
				'Removes one recipient. The deliveries that only wait for it are cancelled; a message that was already sent cannot be recalled. Needs confirm:true. Administrators only.',
				Schema::object(
					$settings + array(
						'id'      => $person,
						'confirm' => Schema::confirm( 'Confirms that the recipient is removed.' ),
					),
					array( 'expected_revision', 'id', 'confirm' )
				),
				$perm,
				null,
				null,
				true
			),
			new Tool(
				'notifications-slack-configure',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Change what Slack receives',
				'Changes the topics and the frequency of the Slack channel. The webhook itself is typed by an administrator on the screen and no tool can set or read it. A change makes a new revision of the channel: a delivery planned for the old one is not sent. Administrators only.',
				Schema::object(
					$settings + array(
						'topics'    => $topics,
						'frequency' => $freq,
					),
					array( 'expected_revision', 'topics', 'frequency' )
				),
				$perm
			),
			new Tool(
				'notifications-slack-remove',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Remove the Slack webhook',
				'Removes the stored webhook, switches the Slack channel off and cancels the deliveries that only wait for it. A message that was already posted cannot be removed through a webhook. Needs confirm:true. Administrators only.',
				Schema::object(
					$settings + array( 'confirm' => Schema::confirm( 'Confirms that the webhook is removed.' ) ),
					array( 'expected_revision', 'confirm' )
				),
				$perm,
				null,
				null,
				true
			),
			new Tool(
				'notifications-schedule',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Schedule a one-off summary',
				'Plans one summary for every target that can receive (or for one channel), due now or at a Unix time up to ' . intdiv( Limits::MANUAL_AHEAD, 86400 ) . ' days ahead. It goes through the same outbox and the same checks as every other delivery and sends nothing by this call: the schedule or notifications-process sends it. Refused while the module is off or when nothing can receive. With dry_run it only counts. Administrators only.',
				Schema::object(
					array(
						'channel' => $channel,
						'at'      => Schema::whole( 0, 4102444800, 'The Unix time they are due; 0 (the default) for now.' ),
						'dry_run' => Schema::dry_run(),
					)
				),
				$perm,
				null,
				null,
				false,
				false
			),
			new Tool(
				'notifications-cancel',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Cancel a waiting delivery',
				'Cancels one delivery that only waits (scheduled). It must carry the outbox revision notifications-outbox (or notifications-status) returned and needs confirm:true; without it nothing is changed. A delivery that a run holds, or that is finished, is not cancelled: a message that was sent cannot be recalled. Administrators only.',
				Schema::object(
					$outbox + array(
						'delivery' => $delivery,
						'confirm'  => Schema::confirm( 'Confirms that this waiting delivery is cancelled.' ),
					),
					array( 'expected_revision', 'delivery', 'confirm' )
				),
				$perm,
				null,
				null,
				true
			),
			new Tool(
				'notifications-cancel-all',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Cancel every waiting delivery',
				'Cancels every delivery that only waits. Deliveries that a run holds, and finished ones, are left as they are. Needs confirm:true. Administrators only.',
				Schema::object(
					$outbox + array( 'confirm' => Schema::confirm( 'Confirms that every waiting delivery is cancelled.' ) ),
					array( 'expected_revision', 'confirm' )
				),
				$perm,
				null,
				null,
				true
			),
			new Tool(
				'notifications-resend',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Send a delivery again',
				'Makes ANOTHER delivery of one that is "unknown" or "failed", due now, for the person who asks. A message that is "unknown" may already have been received, so confirm:true says that it is sent again anyway. It refuses while another delivery for the same thing is pending, so a second call does not send twice. The delivery is judged again when it is taken. Administrators only.',
				Schema::object(
					$outbox + array(
						'delivery' => $delivery,
						'confirm'  => Schema::confirm( 'Confirms that a message that may already have been received is sent again.' ),
					),
					array( 'expected_revision', 'delivery', 'confirm' )
				),
				$perm,
				null,
				null,
				false,
				false
			),
			new Tool(
				'notifications-lift',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Lift the stop of a channel',
				'Lifts the stop of a channel (the Slack webhook was revoked or points at a channel that is gone) and asks for a run soon. The webhook has to be replaced on the screen first, or nothing can be sent. Administrators only.',
				Schema::object(
					$outbox + array( 'channel' => $channel ),
					array( 'expected_revision', 'channel' )
				),
				$perm
			),
			new Tool(
				'notifications-process',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Send the waiting notifications now',
				'Runs the same bounded run the schedule makes: plans what is due, takes at most ' . Limits::TICK_DELIVERIES . ' ready deliveries and sends each to its recipient (an email to one address, a post to the Slack webhook), judging each one again at the moment it is sent. It sends real messages, so it needs confirm:true. An email that the mail system took is "handed_off", a Slack post the webhook answered ok to is "accepted", a request that timed out is "unknown" and is never sent again by itself. It does nothing while the module is off. Administrators only.',
				Schema::object(
					array( 'confirm' => Schema::confirm( 'Confirms that the waiting notifications are sent to their recipients now.' ) ),
					array( 'confirm' )
				),
				$perm,
				null,
				null,
				false,
				false
			),
			new Tool(
				'notifications-clear-history',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Empty the notification history',
				'Empties the history. The outbox, its keys and the marks of what was already planned are not touched, so nothing that was sent or planned is forgotten and nothing is sent twice because of it. It must carry the history revision notifications-history (or notifications-status) returned and needs confirm:true. Administrators only.',
				Schema::object(
					array(
						'expected_revision' => Schema::counter( 'The history revision notifications-status (or notifications-history) returned.' ),
						'confirm'           => Schema::confirm( 'Confirms that the history is emptied.' ),
					),
					array( 'expected_revision', 'confirm' )
				),
				$perm,
				null,
				null,
				true
			),
		);
	}
}
