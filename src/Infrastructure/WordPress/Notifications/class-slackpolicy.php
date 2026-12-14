<?php
/**
 * The allowlist of the one address a Slack message may go to.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Notifications;

use MagneroSEO\Infrastructure\Http\HostPolicy;

/**
 * The rule set of the Slack delivery, as the exact host, method and path shape the shared HostPolicy judges: a POST to https://hooks.slack.com/services/<three plain parts> with no query. It is the same shape the
 * credential store accepts for a webhook (ServiceCredential::is_secret()), so a stored webhook always passes it and nothing else can: no other host, no other path, no other method, no query, no port, no user name, no
 * fragment, no redirect (the guarded transport never follows one). There is no way to add a rule at run time.
 */
final class SlackPolicy {

	/**
	 * The policy of Slack: the one webhook POST.
	 */
	public static function policy(): HostPolicy {
		return new HostPolicy(
			array(
				array(
					'host'    => 'hooks.slack.com',
					'method'  => 'POST',
					'path'    => '#^/services/[A-Za-z0-9]{8,20}/[A-Za-z0-9]{8,20}/[A-Za-z0-9]{16,64}$#D',
					'query'   => array(),
					'browser' => false,
				),
			)
		);
	}
}
