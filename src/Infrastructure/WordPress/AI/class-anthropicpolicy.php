<?php
/**
 * The rule set of the calls to the model provider.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\AI;

use MagneroSEO\Domain\AI\Contract;
use MagneroSEO\Infrastructure\Http\HostPolicy;

/**
 * The exact host, method and path the shared HostPolicy judges for the AI family: a POST to https://api.anthropic.com/v1/messages and a POST to https://api.anthropic.com/v1/messages/count_tokens, with no query, and nothing
 * else: no other host, no other path (so no tool endpoint, no file endpoint, no batch endpoint, no model list), no other method, no query, no port, no user name, no fragment, no redirect (the guarded transport never
 * follows one). There is no way to add a rule at run time, and the two paths are the ones of Contract.
 */
final class AnthropicPolicy {

	/**
	 * The policy of the provider: the two POSTs.
	 */
	public static function policy(): HostPolicy {
		return new HostPolicy(
			array(
				array(
					'host'    => Contract::HOST,
					'method'  => 'POST',
					'path'    => '#^' . preg_quote( Contract::MESSAGES, '#' ) . '$#D',
					'query'   => array(),
					'browser' => false,
				),
				array(
					'host'    => Contract::HOST,
					'method'  => 'POST',
					'path'    => '#^' . preg_quote( Contract::COUNT, '#' ) . '$#D',
					'query'   => array(),
					'browser' => false,
				),
			)
		);
	}
}
