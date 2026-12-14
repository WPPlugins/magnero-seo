<?php
/**
 * The Search Console connection as the Google tools see it: one identity from one reading.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analytics\GoogleTools;

use MagneroSEO\Domain\Connections\Config;
use MagneroSEO\Domain\Connections\ReportBinding;
use MagneroSEO\Domain\Connections\Result;
use MagneroSEO\Domain\Connections\Service;
use MagneroSEO\Infrastructure\WordPress\Connections\ConfigStore;
use MagneroSEO\Infrastructure\WordPress\Connections\Context;
use MagneroSEO\Infrastructure\WordPress\Connections\PrefsStore;

/**
 * The very objects of the connections module (the configuration store, the module switch and the request facts), asked the way the report service asks them, but for a person that is named by
 * the caller (the report service answers only for the current person): the module must be on (read from the database row, for a decision made after something was waited for), the service
 * must be connected with an authorization Google still accepts, and a property must be chosen under it. The answer is ONE identity (a ReportBinding made from one reading of the configuration
 * and the current site: the service, the site, the client, the authorization, the scope and the property) with the chosen property, or the reason there is none. Nothing is sent, no
 * token is asked for, nothing is written. A stored copy of the identity (the digest of it, or its plain array) is compared with a later reading, never rebuilt.
 *
 * The readiness for a screen (status()) is read from the options cache and carries no identity.
 */
final class Connection {

	/**
	 * Creates the reader.
	 *
	 * @param ConfigStore $config  The stored configuration of the connections.
	 * @param PrefsStore  $prefs   The switch of the connections module.
	 * @param Context     $context The request facts.
	 */
	public function __construct(
		private readonly ConfigStore $config,
		private readonly PrefsStore $prefs,
		private readonly Context $context,
	) {
	}

	/**
	 * Whether the connections module is on right now (read from the database row).
	 */
	public function module_on(): bool {
		return $this->prefs->enabled_now();
	}

	/**
	 * The ID of the site the request runs for.
	 */
	public function site(): int {
		return $this->context->site();
	}

	/**
	 * The identity and the chosen property of the Search Console connection, from one fresh reading, or the reason there is none.
	 *
	 * @return array{binding: ReportBinding, property: array{id: string, label: string}}|Result DISABLED (the module is off), BLOCKED (the configuration is newer or damaged, or its identity cannot be made), NOT_CONNECTED (not connected, or no property chosen: detail "property"), AUTH (the person has to connect again).
	 */
	public function search_console(): array|Result {
		if ( ! $this->prefs->enabled_now() ) {
			return new Result( Result::DISABLED );
		}

		$config = $this->config->fresh()['config'];

		if ( null === $config ) {
			return new Result( Result::BLOCKED );
		}

		$slot = $config->service( Service::SEARCH_CONSOLE );

		if ( null === $slot ) {
			return new Result( Result::NOT_CONNECTED );
		}

		if ( Config::CONNECTED !== $slot['status'] ) {
			return new Result( Result::AUTH );
		}

		$property = $config->property( Service::SEARCH_CONSOLE );

		if ( null === $property ) {
			return new Result( Result::NOT_CONNECTED, 'property' );
		}

		$binding = ReportBinding::of( Service::SEARCH_CONSOLE, $this->context->site(), $slot['authorization'], $config->client_id(), $slot['scope'], $property['id'] );

		return null === $binding ? new Result( Result::BLOCKED, 'binding' ) : array(
			'binding'  => $binding,
			'property' => $property,
		);
	}

	/**
	 * What a screen may say about the connection, without any secret and without an identity: "off", "not_connected", "reauthorize", "no_property" or "ready", with the label of the chosen
	 * property. Read from the options cache; nothing is asked of anybody.
	 *
	 * @return array{state: string, property: string}
	 */
	public function status(): array {
		$config = $this->config->cached()['config'];
		$slot   = null === $config ? null : $config->service( Service::SEARCH_CONSOLE );
		$state  = match ( true ) {
			! $this->prefs->enabled() => 'off',
			null === $slot => 'not_connected',
			Config::CONNECTED !== $slot['status'] => 'reauthorize',
			null === $config->property( Service::SEARCH_CONSOLE ) => 'no_property',
			default => 'ready',
		};

		return array(
			'state'    => $state,
			'property' => null === $config ? '' : ( $config->property( Service::SEARCH_CONSOLE )['label'] ?? '' ),
		);
	}
}
