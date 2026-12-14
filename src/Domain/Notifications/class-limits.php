<?php
/**
 * Every bound of the notifications.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Notifications;

/**
 * The closed bounds of the notification family, in one place, as constants: how large a stored document may be, how many recipients, deliveries, marks and history rows there are, how long a
 * lease lasts, how often a failed delivery may be asked again, and how long a text that is sent may be. A value over a bound is refused or cut by the class that owns it and is never silently
 * widened: nothing in the family grows with the size of the site, the number of its posts or the number of 404 rows.
 *
 *  - Documents: the settings (the switches, the schedule, at most MAX_RECIPIENTS addresses), the outbox (at most MAX_ENTRIES deliveries of which at most MAX_UNFINISHED wait or are in flight, and
 *    at most MAX_MARKS "already planned" marks) and the history (at most HISTORY_ROWS rows within HISTORY_DAYS days). The row of a delivery that is finished is kept FINISHED_DAYS days, so that the
 *    idempotency key of a delivery that already happened is still known; after that only its mark remains.
 *  - A run: at most TICK_DELIVERIES deliveries, each under a lease of LEASE_SECONDS (far longer than the one request of a delivery, which is at most SEND_TIMEOUT seconds). A lease that runs out while a
 *    delivery was being sent leaves the delivery UNKNOWN, never sent again by itself.
 *  - Alerts: a topic that changed asks for at most one alert per recipient every ALERT_COOLDOWN seconds and at most ALERT_DAILY_CAP alerts a day.
 *  - Text: the subject, the plain text of an email and the text of a Slack message are cut at the bounds below (the cut is said in the message).
 */
final class Limits {

	/**
	 * The most bytes of the stored documents.
	 */
	public const SETTINGS_BYTES = 32768;
	public const OUTBOX_BYTES   = 262144;
	public const HISTORY_BYTES  = 65536;

	/**
	 * The most addresses that can receive an email, and the longest address (RFC 5321).
	 */
	public const MAX_RECIPIENTS = 20;
	public const ADDRESS_BYTES  = 254;

	/**
	 * The outbox: deliveries kept in all, deliveries that wait or are in flight, marks of what was already planned, and the days a finished delivery is kept.
	 */
	public const MAX_ENTRIES    = 240;
	public const MAX_UNFINISHED = 120;
	public const MAX_MARKS      = 100;
	public const FINISHED_DAYS  = 14;

	/**
	 * The history: rows kept and days they are kept.
	 */
	public const HISTORY_ROWS = 200;
	public const HISTORY_DAYS = 90;

	/**
	 * The rows of one page of the outbox or the history.
	 */
	public const PAGE_ROWS = 20;

	/**
	 * What one run does: deliveries at most, the lease of a delivery, the seconds the next run is asked for when work waits, and the seconds between two looks at the sources for an alert.
	 */
	public const TICK_DELIVERIES = 5;
	public const LEASE_SECONDS   = 120;
	public const TICK_DELAY      = 60;
	public const POLL_SECONDS    = 900;

	/**
	 * The tries of a delivery that the other side said it did NOT take (a rate limit), and the waits between them.
	 */
	public const MAX_ATTEMPTS   = 3;
	public const RETRY_MIN_WAIT = 60;
	public const RETRY_MAX_WAIT = 3600;

	/**
	 * Alerts: seconds between two alerts of one topic to one recipient, and alerts a day to one recipient.
	 */
	public const ALERT_COOLDOWN  = 21600;
	public const ALERT_DAILY_CAP = 4;

	/**
	 * Seconds after which the result of the last site audit is called stale.
	 */
	public const STALE_AUDIT = 1209600;

	/**
	 * The longest texts that are sent, in characters.
	 */
	public const SUBJECT_CHARS    = 120;
	public const EMAIL_BODY_CHARS = 4000;
	public const SLACK_TEXT_CHARS = 3000;
	public const SITE_NAME_CHARS  = 80;

	/**
	 * The one request of a Slack delivery: seconds to wait and the most bytes of the answer that are read.
	 */
	public const SEND_TIMEOUT        = 8;
	public const SEND_RESPONSE_BYTES = 2048;

	/**
	 * How far ahead a one-off delivery may be scheduled, in seconds.
	 */
	public const MANUAL_AHEAD = 2592000;

	/**
	 * The default hour (site time) and weekday (1 = Monday) of the digests.
	 */
	public const DEFAULT_HOUR    = 8;
	public const DEFAULT_WEEKDAY = 1;

	/**
	 * The most characters of a rule name or a code in a message.
	 */
	public const WORD_CHARS = 40;
}
