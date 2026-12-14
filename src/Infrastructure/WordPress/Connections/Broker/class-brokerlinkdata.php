<?php
/**
 * The checked answer of one connect or account route of the central Google broker.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

/**
 * What BrokerLinkReader made of a good answer (CONTRACT.md §1 to §6 and §8): the kind of the route that was asked and the members of its "data", every one of them read exactly (a missing or an additional member, a
 * wrong type or an out of range value is a malformed answer and no value of it is made). The members are the canonical, non-secret ones of the contract and never a Google token, a header, a body or a message of
 * the broker. The shape of "fields" is fixed by the kind:
 *
 *   AUTHORIZATION  transaction_id, launch_url, expires_at (Unix seconds)
 *   TRANSACTION    transaction_id, status, account_label (text or null), services {search_console, analytics}, expires_at (Unix seconds)
 *   CONNECTION     connection_id, status, account_label (text or null), services {search_console, analytics}
 *   PROPERTIES     search_console (list of {id, label, permission, matches_site}), analytics (list of {id, label, account_label, matches_site}), suggested {search_console, analytics} (an id or null),
 *                  unavailable {search_console, analytics} (null, "not_granted" or "google_error": why a service could not be listed), current {revision (a positive whole number or null), search_console, analytics}
 *                  (the saved mapping; the revision is the one the next save must carry), adsense (null when the connection does not hold the AdSense permission, else {items: list of {id, label}, suggested,
 *                  unavailable, current}: the accounts, the suggested account id, why the list is empty, the saved account id)
 *   MAPPING        mapping_id, revision, search_console (an id or null), analytics (an id or null), and adsense (an id or null) only when the save carried it
 *   UNLINKED       status ("disconnected")
 */
final class BrokerLinkData {

	public const AUTHORIZATION = 'authorization';
	public const TRANSACTION   = 'transaction';
	public const CONNECTION    = 'connection';
	public const PROPERTIES    = 'properties';
	public const MAPPING       = 'mapping';
	public const UNLINKED      = 'unlinked';

	/**
	 * Creates the value; BrokerLinkReader is the only maker.
	 *
	 * @param string                  $kind   One of the kinds above.
	 * @param array<array-key, mixed> $fields The members, as the kind fixes them.
	 */
	public function __construct( public readonly string $kind, public readonly array $fields ) {
	}

	/**
	 * One member of the answer; null when the kind has none of that name.
	 *
	 * @param string $name The member.
	 */
	public function get( string $name ): mixed {
		return $this->fields[ $name ] ?? null;
	}
}
