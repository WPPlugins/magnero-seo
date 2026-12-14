<?php
/**
 * "Add this site to Search Console": the verification token, the meta tag, the verification at Google and the new property.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

use Closure;
use Throwable;

/**
 * The service behind the button "Add this site to Search Console" of the Google card (docs/implementation/google-broker/CONTRACT.md "Add this site to Search Console"), for a connected Google account that has no Search
 * Console property for this site yet. It has no HTML, no nonce and no request reading: the admin layer (BrokerSitePanel) owns those, and every method answers one closed result word, never a message, header, body or token of
 * the broker (the plugin never has a Google token).
 *
 * One call of add() does everything that can be done in a request, each step only after the one before it:
 *
 *   1. the right to manage the connections (the live closure the composition gives; none answers no) and the pinned installation;
 *   2. the address: the URL-prefix address of the installation's canonical address (BrokerSiteRequest::address()). A local, development or private address, an IP address or a port is "site_local": Google cannot reach it and
 *      nothing is sent;
 *   3. the META token (one signed request). It is saved as the Google verification code through the SiteCodeOwner (the verification codes of the technical module: the Manual setup card shows it and the home page prints it).
 *      A Google code that is already saved and is not this token is never replaced ("site_code": it may belong to another account's verification, and a replacement would end that one); the same token is a repeat and is kept;
 *   4. the verification (one signed request): the broker asks Google, which fetches the home page itself. A page cache that serves the page without the tag is the usual reason for "site_pending": the person is told to clear it
 *      and press the button again (the whole call is a repeat, every step idempotent). A site that is verified but could not be added is "site_partial" (a repeat finishes it);
 *   5. when added: the properties are listed again and, when the reports module is on (the consent was given before) and the listing suggests the new property, it is mapped like any chosen property ("site_added"). With the
 *      module off the mapping needs the consent box of the picker: the picker then has the new property selected ("site_picked").
 *
 * Nothing is stored here but what the owner of the code stores. Local state of the pending record is touched only by the properties listing and the mapping of BrokerLinking.
 */
final class BrokerSiteVerification {

	/**
	 * Creates the service; reads, asks and writes nothing.
	 *
	 * @param BrokerAuthority $authority The identity of the site.
	 * @param BrokerClient    $client    The signed transport.
	 * @param BrokerLinking   $linking   The connection service (the listing and the mapping after the site was added).
	 * @param Closure|null    $permit    function (): bool, whether the current person may manage the connections now; none is closed.
	 */
	public function __construct(
		private readonly BrokerAuthority $authority,
		private readonly BrokerClient $client,
		private readonly BrokerLinking $linking,
		private readonly ?Closure $permit = null,
	) {
	}

	/**
	 * Whether a pending record (BrokerLinking::pending()) calls for the offer: the Search Console listing was read, the account allowed Search Console, Google listed it without an error, and no listed property is
	 * one the person can use for this site (a property that matches the site but is unverified for the person does not count). Pure.
	 *
	 * @param array<string, mixed>|null $pending The pending record of the person, or null.
	 */
	public static function offered( ?array $pending ): bool {
		if ( null === $pending || BrokerLinkStore::CONNECTED !== ( $pending['state'] ?? '' ) || ! is_array( $pending['properties'] ?? null ) ) {
			return false;
		}

		$services    = is_array( $pending['services'] ?? null ) ? $pending['services'] : array();
		$unavailable = is_array( $pending['unavailable'] ?? null ) ? $pending['unavailable'] : array();

		if ( false === ( $services['search_console'] ?? true ) || null !== ( $unavailable['search_console'] ?? null ) ) {
			return false;
		}

		foreach ( (array) ( $pending['properties']['search_console'] ?? array() ) as $item ) {
			if ( is_array( $item ) && true === ( $item['matches_site'] ?? false ) && 'siteUnverifiedUser' !== ( $item['permission'] ?? '' ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether this site's address is one only this computer or network can reach (a local or development name, an IP address, a port): Google cannot verify it, and the screen says so instead of offering the button.
	 * Local state only; nothing is sent.
	 */
	public function local(): bool {
		try {
			$local = $this->authority->installation();
		} catch ( Throwable ) {
			return false;
		}

		return null !== $local && BrokerSiteRequest::is_local( $local->site_url );
	}

	/**
	 * Adds this site to Search Console. The result word: site_added, site_picked, site_pending, site_unreachable, site_partial, site_failed (Google refused the verification for another reason), site_local, site_code,
	 * site_mismatch, site_rejected, and the words of BrokerLinking::word() (forbidden, not_connected, needs_reconnect, not_granted, quota, unavailable, google_error, auth_expired, disabled, malformed, stale, blocked, failed).
	 *
	 * @param SiteCodeOwner $owner The owner of the Google verification code.
	 */
	public function add( SiteCodeOwner $owner ): string {
		if ( ! $this->allowed() ) {
			return 'forbidden';
		}

		$local = $this->authority->installation();

		if ( null === $local ) {
			return 'not_connected';
		}

		$address = BrokerSiteRequest::address( $local->site_url );

		if ( null === $address ) {
			return BrokerSiteRequest::is_local( $local->site_url ) ? 'site_local' : 'invalid';
		}

		$reply = $this->client->site_token( $local, $address );
		$data  = $reply->link_data();

		if ( ! $reply->is_ok() || null === $data || BrokerSiteReader::SITE_TOKEN !== $data->kind ) {
			return $reply->is_ok() ? 'malformed' : self::word( $reply );
		}

		$kept = $this->keep( $owner, (string) $data->get( 'token' ) );

		if ( 'ok' !== $kept ) {
			return $kept;
		}

		$reply = $this->client->site_verify( $local, $address );
		$data  = $reply->link_data();

		if ( ! $reply->is_ok() || null === $data || BrokerSiteReader::SITE_VERIFY !== $data->kind ) {
			return $reply->is_ok() ? 'malformed' : self::word( $reply );
		}

		$reason = $data->get( 'reason' );

		return match ( $data->get( 'state' ) ) {
			BrokerSiteReader::ADDED => $this->after_added(),
			BrokerSiteReader::NOT_VERIFIED => match ( $reason ) {
				'token_not_found' => 'site_pending',
				'site_unreachable' => 'site_unreachable',
				default => 'site_failed',
			},
			default => 'not_granted' === $reason ? 'not_granted' : 'site_partial',
		};
	}

	/**
	 * The result word of a reply that is not good: the words of this flow first, then the table of the connection service.
	 *
	 * @param BrokerReply $reply The reply.
	 */
	public static function word( BrokerReply $reply ): string {
		return match ( $reply->code ) {
			'site_not_public' => 'site_local',
			'site_mismatch' => 'site_mismatch',
			'site_rejected' => 'site_rejected',
			default => BrokerLinking::word( $reply ),
		};
	}

	/**
	 * Whether the current person may manage the connections now (impure: asks the live role state each time).
	 *
	 * @phpstan-impure
	 */
	private function allowed(): bool {
		try {
			return null !== $this->permit && true === ( $this->permit )();
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Makes sure the token is the saved Google code: saved when there is none, kept when it is the same, and never replacing another one. "ok" or the result word that ends the flow.
	 *
	 * @param SiteCodeOwner $owner The owner of the code.
	 * @param string        $token The token of the broker.
	 */
	private function keep( SiteCodeOwner $owner, string $token ): string {
		try {
			$current = $owner->current();
		} catch ( Throwable ) {
			$current = null;
		}

		if ( null === $current ) {
			return 'blocked';
		}

		if ( $current === $token ) {
			return 'ok';
		}

		if ( '' !== $current ) {
			return 'site_code';
		}

		try {
			$saved = $owner->save( $token );
		} catch ( Throwable ) {
			$saved = 'failed';
		}

		return match ( $saved ) {
			'ok', 'unchanged' => 'ok',
			'forbidden' => 'forbidden',
			'stale' => 'stale',
			'blocked' => 'blocked',
			default => 'failed',
		};
	}

	/**
	 * After the site is verified and added: the properties are listed again and the new property is mapped when that needs no consent the person has not given. "site_added" when it is mapped, "site_picked" when the
	 * person finishes it in the picker (the listing failed, the module is off, or the mapping did not go through).
	 */
	private function after_added(): string {
		if ( 'ok' !== $this->linking->properties() ) {
			return 'site_picked';
		}

		$pending   = $this->linking->pending();
		$suggested = is_array( $pending['suggested'] ?? null ) ? $pending['suggested'] : array();
		$current   = is_array( $pending['current'] ?? null ) ? $pending['current'] : array();
		$property  = $suggested['search_console'] ?? null;

		if ( ! is_string( $property ) || ! $this->linking->module_on() ) {
			return 'site_picked';
		}

		// The Analytics choice stays what it was: the saved one while the listing still has it, else the suggestion.
		$analytics = null;

		foreach ( array( $current['analytics'] ?? null, $suggested['analytics'] ?? null ) as $choice ) {
			if ( is_string( $choice ) && in_array( $choice, array_column( (array) ( $pending['properties']['analytics'] ?? array() ), 'id' ), true ) ) {
				$analytics = $choice;

				break;
			}
		}

		$mapped = $this->linking->map( $property, $analytics );

		return in_array( $mapped, array( BrokerLinking::OK, BrokerLinking::SAVED, 'module' ), true ) ? 'site_added' : 'site_picked';
	}
}
