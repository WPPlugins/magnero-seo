<?php
/**
 * The one-click Google connection of this site: connect, come back, complete, choose the properties, disconnect.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

use Closure;
use MagneroSEO\Infrastructure\WordPress\Platform\PlatformConfig;
use MagneroSEO\Infrastructure\WordPress\Platform\PlatformCrypto;
use MagneroSEO\Infrastructure\WordPress\Platform\PlatformSite;
use Throwable;

/**
 * The service behind "Connect Google account" (docs/implementation/google-broker/CONTRACT.md §1 to §6 and §8) over the pieces that exist: the BrokerAuthority (identity and signing), the BrokerClient (the signed requests), the
 * BrokerLinkStore (the one pending record of a person) and BrokerManagement (the saved backend choice and status snapshot). It has no HTML, no nonce, no request reading and no redirect: the admin layer (BrokerLinkPanel) owns
 * those, and every method answers one closed result word, never a message, header, body or token of the broker (the plugin never has a Google token).
 *
 * Who may act. Every operation needs the LIVE right to manage the connections (the closure the composition gives; none answers no, a throw is no) and a positive WordPress user with a login session; the pending record is
 * bound to that user and that session (BrokerLinkStore), so another person, or another browser session of the same person, finds none. The broker's panel adds its own gate (a signed-in owner or admin of the account
 * that owns the site must continue on the panel's page); nothing here replaces it.
 *
 * The flow, each step one signed request at most:
 *
 *   begin( $return_url )         attempt id, binding secret (random, 32 bytes), sealed into the pending record; POST authorizations with the SHA-256 of the secret; answers the launch address (accepted only on the
 *                                configured panel origin) the browser is sent to. The return address must be on the origin of this site's canonical address (the broker's own rule).
 *   arrive( $tx, $outcome )      what the browser came back with, read once: the transaction and the outcome word must be the pending record's; "ok" is then confirmed by a signed GET (the state "ready" and the masked
 *                                account label are the broker's, not the address's). Nothing is finalized by a request that only read.
 *   finalize()                   POST finalize with the binding secret, server to server. On success the properties are listed (GET) and kept for the picker. The panel runs it (proceed()) in the request that
 *                                came back from Google, so the person lands on the one step that chooses the properties; it never switches the reports module on.
 *   properties()                 lists the properties again (or for a site that is already connected: "Change").
 *   map( $search, $analytics )   PUT the mapping (ids must be in the listing that was kept, and the revision is the listing's "current.revision"), then the backend is chosen as "central" and the status is
 *                                synchronized (the pin).
 *   disconnect()                 DELETE the link, then the status is synchronized.
 *   cancel()                     forgets the pending record (nothing is sent: the broker's transaction expires by itself).
 *
 * Honest limits: a reply that is ok but whose follow-up (the backend choice, the status sync) failed is answered "saved": the broker has the change and the card needs a Sync. The account label is the broker's masked text,
 * kept in the pending record for the picker only; it is not stored beyond it (the status of CONTRACT.md §7 has no label).
 */
final class BrokerLinking {

	/**
	 * The words of a result: ok, saved (done at the broker, the local sync did not finish), forbidden, not_connected, blocked, invalid, expired, denied, failed, malformed, stale, conflict, needs_reconnect, quota,
	 * unavailable, auth_expired, mismatch, and the words of the contract's error codes: not_granted (provider_not_granted), property_missing (property_not_found), unverified (property_unverified), google_error
	 * (google_upstream_error) and disabled (google_disabled); consent (the module is off and the consent box of the property save was not ticked: nothing was sent) and module (done at the broker, but the module could not be switched on).
	 */
	public const OK = 'ok';

	public const SAVED = 'saved';

	/**
	 * The outcome words of the return address (the closed list of CONTRACT.md step 2).
	 */
	public const OUTCOMES = array( 'ok', 'denied', 'expired', 'error' );

	/**
	 * Creates the service; reads, asks and writes nothing.
	 *
	 * @param BrokerAuthority  $authority         The identity and the signing key of the site.
	 * @param BrokerClient     $client            The signed transport.
	 * @param BrokerManagement $management        The saved backend choice and the status synchronization.
	 * @param BrokerLinkStore  $store             The pending record of a person.
	 * @param PlatformConfig   $config            The configuration (the trusted panel origin).
	 * @param Closure|null     $permit            function (): bool, whether the current person may manage the connections now; none is closed.
	 * @param Closure|null     $actor             function (): int, the current WordPress user (get_current_user_id() when null).
	 * @param Closure|null     $session           function (): string, the login session token of the current user (wp_get_session_token() when null).
	 * @param Closure|null     $clock             function (): int, Unix seconds (time() when null).
	 * @param Closure|null     $random            function ( int $bytes ): string, random bytes (random_bytes() when null).
	 * @param Closure|null     $module_on         function (): bool, whether the Google reports module is on; none means there is no switch to ask.
	 * @param Closure|null     $enable            function (): string, switches the module on and answers the code "ok" when it did; none means the module cannot be switched from here.
	 * @param Closure|null     $on_adsense_change function ( string $installation ): void, called after disconnect or an AdSense mapping change so site-side cached financial data is purged.
	 */
	public function __construct(
		private readonly BrokerAuthority $authority,
		private readonly BrokerClient $client,
		private readonly BrokerManagement $management,
		private readonly BrokerLinkStore $store,
		private readonly PlatformConfig $config,
		private readonly ?Closure $permit = null,
		private readonly ?Closure $actor = null,
		private readonly ?Closure $session = null,
		private readonly ?Closure $clock = null,
		private readonly ?Closure $random = null,
		private readonly ?Closure $module_on = null,
		private readonly ?Closure $enable = null,
		private readonly ?Closure $on_adsense_change = null,
	) {
	}

	/**
	 * Whether the Google reports module is on (the module switch of the site, read from its row). With no switch given there is nothing to ask and the answer is yes.
	 *
	 * @phpstan-impure
	 */
	public function module_on(): bool {
		try {
			return null === $this->module_on || true === ( $this->module_on )();
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Whether the current person may manage the connections now (impure: asks the live role state each time).
	 *
	 * @phpstan-impure
	 */
	public function allowed(): bool {
		try {
			return null !== $this->permit && true === ( $this->permit )();
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * The pending record of the current person for a screen, without any secret: the state, the masked account label, the granted services and the property listing; null when there is none or the person may not manage.
	 * Local only: nothing is sent.
	 *
	 * @return array{state: string, label: string|null, services: array{search_console: bool, analytics: bool}|null, properties: array{search_console: list<array<string, mixed>>, analytics: list<array<string, mixed>>}|null, suggested: array{search_console: string|null, analytics: string|null}|null, unavailable: array{search_console: string|null, analytics: string|null}|null, current: array{revision: int|null, search_console: string|null, analytics: string|null}|null, adsense: array{items: list<array{id: string, label: string}>, suggested: string|null, unavailable: string|null, current: string|null}|null}|null
	 */
	public function pending(): ?array {
		$who = $this->who();

		if ( null === $who || ! $this->allowed() ) {
			return null;
		}

		$record = $this->store->get( $who['user'], $who['session'], $this->now() );

		if ( null === $record ) {
			return null;
		}

		return array(
			'state'       => $record['state'],
			'label'       => $record['label'],
			'services'    => $record['services'],
			'properties'  => $record['properties'],
			'suggested'   => $record['suggested'],
			'unavailable' => $record['unavailable'],
			'current'     => $record['current'],
			// The AdSense accounts of the listing; null while the connection does not hold the AdSense permission (the picker then offers no AdSense choice).
			'adsense'     => $record['adsense'],
		);
	}

	/**
	 * Starts a connection: returns the address the browser is sent to, or the result word of the refusal.
	 *
	 * @param string $return_url The WordPress admin address the browser comes back to (the current screen).
	 * @return array{result: string, url: string|null}
	 */
	public function begin( string $return_url ): array {
		$who = $this->gate();

		if ( is_string( $who ) ) {
			return self::refused( $who );
		}

		$local = $this->authority->installation();

		if ( null === $local ) {
			return self::refused( 'not_connected' );
		}

		// The broker accepts a return address only on the origin of the site address it knows (CONTRACT.md §1): the same rule is checked here, so that nothing is started that could not come back.
		$origin = PlatformSite::origin( $local->site_url );

		if ( ! BrokerLinkRequest::is_return_url( $return_url ) || null === $origin || PlatformSite::origin( $return_url ) !== $origin ) {
			return self::refused( 'invalid' );
		}

		$attempt = $this->uuid();
		$secret  = $this->secret();

		if ( null === $attempt || null === $secret ) {
			return self::refused( 'failed' );
		}

		$now = $this->now();

		if ( ! $this->store->start( $who['user'], $who['session'], $local->installation_id, $attempt, $secret, $return_url, $now ) ) {
			return self::refused( 'blocked' );
		}

		$reply = $this->client->authorize( $local, $attempt, hash( 'sha256', $secret ), $return_url );
		$data  = $reply->link_data();

		if ( ! $reply->is_ok() || null === $data || BrokerLinkData::AUTHORIZATION !== $data->kind ) {
			$this->store->forget( $who['user'] );

			return self::refused( $reply->is_ok() ? 'malformed' : self::word( $reply ) );
		}

		$launch = (string) $data->get( 'launch_url' );

		if ( ! self::is_launch_address( $launch, $this->config ) ) {
			$this->store->forget( $who['user'] );

			return self::refused( 'malformed' );
		}

		$kept = $this->store->change( $who['user'], $who['session'], array( 'tx' => $data->get( 'transaction_id' ) ), $now, BrokerLinkStore::START_TTL );

		if ( ! $kept ) {
			$this->store->forget( $who['user'] );

			return self::refused( 'blocked' );
		}

		return array(
			'result' => self::OK,
			'url'    => $launch,
		);
	}

	/**
	 * What the browser came back with: the transaction and outcome words of the return address, which are judged against the pending record, and an outcome "ok" confirmed by a signed read. A READ: nothing is finalized.
	 *
	 * @param string $transaction The transaction id of the address.
	 * @param string $outcome     The outcome word of the address.
	 */
	public function arrive( string $transaction, string $outcome ): string {
		$who = $this->gate();

		if ( is_string( $who ) ) {
			return $who;
		}

		$now    = $this->now();
		$record = $this->store->get( $who['user'], $who['session'], $now );
		$local  = $this->authority->installation();

		if ( null === $record || ! in_array( $record['state'], array( BrokerLinkStore::STARTED, BrokerLinkStore::READY ), true ) || null === BrokerShape::uuid( $transaction ) || ! in_array( $outcome, self::OUTCOMES, true ) ) {
			return 'expired';
		}

		if ( $record['tx'] !== $transaction ) {
			return 'mismatch';
		}

		// The same address read again (a reload, a second tab) changes nothing and sends nothing: the record already says what the broker said.
		if ( BrokerLinkStore::READY === $record['state'] ) {
			return 'ok' === $outcome ? self::OK : 'mismatch';
		}

		if ( null === $local || $local->installation_id !== $record['installation'] ) {
			return 'not_connected';
		}

		if ( 'ok' !== $outcome ) {
			// A refusal of the person or an end of the attempt: nothing to complete, the secret is dropped with the record's next state.
			$state = match ( $outcome ) {
				'denied' => BrokerLinkStore::DENIED,
				'expired' => BrokerLinkStore::EXPIRED,
				default => BrokerLinkStore::FAILED,
			};

			$this->end_as( $who, $state, $now );

			return 'error' === $outcome ? 'failed' : $outcome;
		}

		$reply = $this->client->transaction( $local, $transaction );
		$data  = $reply->link_data();

		if ( ! $reply->is_ok() || null === $data || BrokerLinkData::TRANSACTION !== $data->kind ) {
			return $reply->is_ok() ? 'malformed' : self::word( $reply );
		}

		$status = $data->get( 'status' );

		if ( 'ready' !== $status ) {
			if ( 'pending' === $status ) {
				// Still waiting on Google: do not drop the sealed secret of an attempt that has not ended.
				return 'failed';
			}

			if ( 'finalized' === $status ) {
				// A transaction that is already finalized has no secret to send again: keep the label and granted services for the picker.
				$kept = $this->store->change(
					$who['user'],
					$who['session'],
					array(
						'state'    => BrokerLinkStore::CONNECTED,
						'sealed'   => '',
						'label'    => $data->get( 'account_label' ),
						'services' => $data->get( 'services' ),
					),
					$now,
					BrokerLinkStore::PICK_TTL
				);

				return $kept ? self::OK : 'blocked';
			}

			$state = match ( $status ) {
				'denied' => BrokerLinkStore::DENIED,
				'expired' => BrokerLinkStore::EXPIRED,
				default => BrokerLinkStore::FAILED,
			};

			$this->end_as( $who, $state, $now );

			return match ( $status ) {
				'denied' => 'denied',
				'expired' => 'expired',
				default => 'failed',
			};
		}

		$kept = $this->store->change(
			$who['user'],
			$who['session'],
			array(
				'state'    => BrokerLinkStore::READY,
				'label'    => $data->get( 'account_label' ),
				'services' => $data->get( 'services' ),
			),
			$now,
			BrokerLinkStore::START_TTL
		);

		return $kept ? self::OK : 'blocked';
	}

	/**
	 * The completion of the sign-in: finalizes the authorization with the binding secret, server to server, then lists the properties for the picker. It connects the account and nothing else: the reports module is never switched
	 * here (that is the consent of the save that chooses the properties, map()), so the person sees the properties of the account before anything is turned on.
	 */
	public function finalize(): string {
		$who = $this->gate();

		if ( is_string( $who ) ) {
			return $who;
		}

		$now    = $this->now();
		$record = $this->store->get( $who['user'], $who['session'], $now );
		$local  = $this->authority->installation();

		if ( null === $record || BrokerLinkStore::READY !== $record['state'] || null === $record['tx'] ) {
			return 'expired';
		}

		if ( null === $local || $local->installation_id !== $record['installation'] ) {
			return 'not_connected';
		}

		$secret = $this->store->secret( $record );

		if ( null === $secret ) {
			return 'failed';
		}

		$reply = $this->client->finalize( $local, $record['tx'], $record['attempt'], $secret );
		$data  = $reply->link_data();

		if ( ! $reply->is_ok() || null === $data || BrokerLinkData::CONNECTION !== $data->kind ) {
			return $reply->is_ok() ? 'malformed' : self::word( $reply );
		}

		// The secret is no longer needed: the record is kept for the picker without it.
		$kept = $this->store->change(
			$who['user'],
			$who['session'],
			array(
				'state'    => BrokerLinkStore::CONNECTED,
				'sealed'   => '',
				'label'    => $data->get( 'account_label' ),
				'services' => $data->get( 'services' ),
			),
			$now,
			BrokerLinkStore::PICK_TTL
		);

		if ( ! $kept ) {
			return 'blocked';
		}

		// The account is connected whatever happens to the listing: a listing that fails is asked again from the card.
		$this->list_into( $who, $local );

		return self::OK;
	}

	/**
	 * What follows a confirmed return in the same request: a pending record that is "ready" is completed (finalize()), one that was connected already but has no listing yet gets its listing (properties()); anything else is
	 * left alone. The caller has the person's own started connection (arrive() just judged it), and the module switch is not touched.
	 */
	public function proceed(): string {
		$pending = $this->pending();

		return match ( $pending['state'] ?? '' ) {
			BrokerLinkStore::READY => $this->finalize(),
			BrokerLinkStore::CONNECTED => null === $pending['properties'] ? $this->properties() : self::OK,
			default => self::OK,
		};
	}

	/**
	 * Lists the properties of the connected account for the picker (also for a site that is connected already: the record is opened for it).
	 */
	public function properties(): string {
		$who = $this->gate();

		if ( is_string( $who ) ) {
			return $who;
		}

		$now   = $this->now();
		$local = $this->authority->installation();

		if ( null === $local ) {
			return 'not_connected';
		}

		$record = $this->store->get( $who['user'], $who['session'], $now );

		if ( null === $record && ! $this->store->picker( $who['user'], $who['session'], $local->installation_id, $now ) ) {
			return 'blocked';
		}

		if ( null !== $record && ( BrokerLinkStore::CONNECTED !== $record['state'] || $record['installation'] !== $local->installation_id ) ) {
			return 'expired';
		}

		return $this->list_into( $who, $local );
	}

	/**
	 * Saves the chosen properties at the broker, chooses the central backend and synchronizes the status. The ids must be in the listing the record kept, or none.
	 *
	 * @param string|null       $search_console The chosen Search Console property id, or null for none.
	 * @param string|null       $analytics      The chosen Analytics property id, or null for none.
	 * @param bool              $consent        Whether the person ticked the consent box of the picker form (needed only while the module is off: this save is also the consent to switch the module on).
	 * @param string|false|null $adsense        The chosen AdSense account (accounts/pub-…), null for none, or false (the default) when the save does not touch the AdSense choice (the AdSense account stays as it is at the broker). A string or null needs the AdSense part of the listing the record kept.
	 */
	public function map( ?string $search_console, ?string $analytics, bool $consent = false, string|false|null $adsense = false ): string {
		$who = $this->gate();

		if ( is_string( $who ) ) {
			return $who;
		}

		$now    = $this->now();
		$record = $this->store->get( $who['user'], $who['session'], $now );
		$local  = $this->authority->installation();

		if ( null === $record || BrokerLinkStore::CONNECTED !== $record['state'] || null === $record['properties'] ) {
			return 'expired';
		}

		if ( null === $local || $local->installation_id !== $record['installation'] ) {
			return 'not_connected';
		}

		$kept = $record['properties'];
		$gone = $record['unavailable'] ?? array(
			'search_console' => null,
			'analytics'      => null,
		);

		// A service the listing could not read for a reason of Google's is not saved over (the save would clear what it could not see): it is read again first. A service that was not allowed on Google can only be "none".
		$blocked = 'google_error' === $gone['search_console'] || 'google_error' === $gone['analytics']
			|| ( null !== $gone['search_console'] && null !== $search_console ) || ( null !== $gone['analytics'] && null !== $analytics );

		if ( ( null === $search_console && null === $analytics && ! is_string( $adsense ) ) || $blocked || ! self::listed( $kept['search_console'], $search_console ) || ! self::listed( $kept['analytics'], $analytics ) ) {
			return 'invalid';
		}

		// The AdSense choice (when the save carries one) is judged like the other two: the account must be in the listing that was kept, and an AdSense list that could not be read is not saved over.
		if ( false !== $adsense ) {
			$offered = $record['adsense'];

			if ( null === $offered || ( null !== $offered['unavailable'] && ( 'google_error' === $offered['unavailable'] || null !== $adsense ) ) || ! self::listed( $offered['items'], $adsense ) ) {
				return 'invalid';
			}
		}

		if ( ! $consent && ! $this->module_on() ) {
			return 'consent';
		}

		// The mapping revision is the broker's: the one of the listing that was read ("current.revision": null only while the link has no mapping yet), so a choice made on an older listing is a conflict.
		$reply = $this->client->map( $local, $search_console, $analytics, $record['current']['revision'] ?? null, $adsense );
		$data  = $reply->link_data();

		if ( ! $reply->is_ok() || null === $data || BrokerLinkData::MAPPING !== $data->kind ) {
			return $reply->is_ok() ? 'malformed' : self::word( $reply );
		}

		$this->store->forget( $who['user'] );

		if ( false !== $adsense ) {
			$this->purge_adsense( $local->installation_id );
		}

		if ( $search_console !== ( $record['current']['search_console'] ?? null ) && function_exists( 'do_action' ) ) {
			do_action( 'magneroseo_search_console_changed' );
		}

		// The reports module is switched on with the consent of this very save (a connection that is usable but off reads nothing).
		$on = $this->switch_on();

		return $this->settle() ? ( $on ? self::OK : 'module' ) : self::SAVED;
	}

	/**
	 * Switches the Google reports module on when it is off (the caller has the person's consent). True when it is on afterwards.
	 */
	private function switch_on(): bool {
		if ( $this->module_on() ) {
			return true;
		}

		try {
			return null !== $this->enable && 'ok' === ( $this->enable )() && $this->module_on();
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Removes the link at the broker (the Google token is revoked there when its last link goes), drops the pending record and synchronizes the status.
	 */
	public function disconnect(): string {
		$who = $this->gate();

		if ( is_string( $who ) ) {
			return $who;
		}

		$local = $this->authority->installation();

		if ( null === $local ) {
			return 'not_connected';
		}

		$reply = $this->client->unlink( $local );
		$data  = $reply->link_data();

		if ( ! $reply->is_ok() || null === $data || BrokerLinkData::UNLINKED !== $data->kind ) {
			return $reply->is_ok() ? 'malformed' : self::word( $reply );
		}

		$this->store->forget( $who['user'] );
		$this->purge_adsense( $local->installation_id );

		if ( function_exists( 'do_action' ) ) {
			do_action( 'magneroseo_search_console_changed' );
		}

		return $this->settle( false ) ? self::OK : self::SAVED;
	}

	/**
	 * Notifies the site-side AdSense earnings cache to drop cached financial figures when the account mapping or link changes.
	 *
	 * @param string $installation The installation id.
	 */
	private function purge_adsense( string $installation ): void {
		if ( null === $this->on_adsense_change ) {
			return;
		}

		try {
			( $this->on_adsense_change )( $installation );
		} catch ( Throwable ) {
			return;
		}
	}

	/**
	 * Forgets the pending record of the current person. Nothing is sent.
	 */
	public function cancel(): string {
		$who = $this->gate();

		if ( is_string( $who ) ) {
			return $who;
		}

		$this->store->forget( $who['user'] );

		return self::OK;
	}

	/**
	 * Whether an address is a launch address the browser may be sent to: the panel origin of the configuration (the trusted API origin or the origin of the configured portal page) and the fixed path
	 * /google/connect/{launch id}, with no query, fragment or credentials. Pure.
	 *
	 * @param string         $url    The address from the broker.
	 * @param PlatformConfig $config The configuration.
	 */
	public static function is_launch_address( string $url, PlatformConfig $config ): bool {
		if ( ! $config->enabled() || strlen( $url ) > 1024 || 1 !== preg_match( '/^[\x21-\x7E]+$/D', $url ) ) {
			return false;
		}

		$origin = PlatformConfig::origin_of( $url );
		$known  = array( $config->api_origin(), PlatformConfig::origin_of( $config->portal_url() ) );

		return '' !== $origin && in_array( $origin, $known, true ) && 1 === preg_match( '#^/google/connect/[A-Za-z0-9_-]{16,200}$#D', substr( $url, strlen( $origin ) ) );
	}

	/**
	 * The result word of a reply that is not good: a closed table, no message of the broker.
	 *
	 * @param BrokerReply $reply The reply.
	 */
	public static function word( BrokerReply $reply ): string {
		return match ( $reply->result ) {
			BrokerReply::RATE_LIMITED => BrokerReader::KEYWORD_LIMIT === $reply->code ? 'keyword_limit' : 'quota',
			BrokerReply::UNAVAILABLE => match ( $reply->code ) {
				'google_upstream_error' => 'google_error',
				'google_disabled' => 'disabled',
				default => 'unavailable',
			},
			BrokerReply::UNAUTHENTICATED => 'auth_expired',
			BrokerReply::UPGRADE => 'upgrade_required',
			BrokerReply::DENIED => 'forbidden',
			BrokerReply::NOT_FOUND => 'not_connected',
			BrokerReply::CONFLICT => match ( $reply->code ) {
				'revision_conflict' => 'conflict',
				'needs_reconnect', 'google_needs_reconnect' => 'needs_reconnect',
				'not_connected', 'google_not_connected' => 'not_connected',
				default => 'stale',
			},
			BrokerReply::REJECTED => match ( $reply->code ) {
				'provider_not_granted' => 'not_granted',
				'property_not_found' => 'property_missing',
				'property_unverified' => 'unverified',
				default => 'invalid',
			},
			BrokerReply::MALFORMED => 'malformed',
			BrokerReply::MISMATCH => 'stale',
			BrokerReply::REFUSED => 'blocked',
			default => 'failed',
		};
	}

	/**
	 * The listing of the properties, kept in the record for the picker (the matching ones first, at most MAX_KEPT of each service). The record must exist and be CONNECTED.
	 *
	 * @param array{user: int, session: string} $who   The current person.
	 * @param BrokerInstallation                $local The local frame.
	 */
	private function list_into( array $who, BrokerInstallation $local ): string {
		$reply = $this->client->properties( $local );
		$data  = $reply->link_data();

		if ( ! $reply->is_ok() || null === $data || BrokerLinkData::PROPERTIES !== $data->kind ) {
			return $reply->is_ok() ? 'malformed' : self::word( $reply );
		}

		$services = array( 'search_console', 'analytics' );
		$lists    = array();

		foreach ( $services as $service ) {
			$items = $data->get( $service );
			$items = is_array( $items ) ? $items : array();

			// Stable: the matching ones first, the broker's order inside each group.
			usort( $items, static fn ( array $left, array $right ): int => (int) $right['matches_site'] <=> (int) $left['matches_site'] );

			$lists[ $service ] = array_slice( $items, 0, BrokerLinkStore::MAX_KEPT );
		}

		$suggested   = $data->get( 'suggested' );
		$unavailable = $data->get( 'unavailable' );
		$current     = $data->get( 'current' );
		$adsense     = $data->get( 'adsense' );

		// The AdSense accounts (only when the connection holds the AdSense permission): kept like the other lists, at most MAX_KEPT of them.
		if ( is_array( $adsense ) && is_array( $adsense['items'] ?? null ) ) {
			$adsense['items'] = array_slice( $adsense['items'], 0, BrokerLinkStore::MAX_KEPT );
		}

		$kept = $this->store->change(
			$who['user'],
			$who['session'],
			array(
				'properties'  => $lists,
				'suggested'   => is_array( $suggested ) ? $suggested : null,
				'unavailable' => is_array( $unavailable ) ? $unavailable : null,
				'current'     => is_array( $current ) ? $current : null,
				'adsense'     => is_array( $adsense ) ? $adsense : null,
			),
			$this->now(),
			BrokerLinkStore::PICK_TTL
		);

		return $kept ? self::OK : 'blocked';
	}

	/**
	 * Puts the pending record in a state in which nothing is completed any more (a refusal, an end, an already finalized transaction) and drops the sealed binding secret from it.
	 *
	 * @param array{user: int, session: string} $who   The current person.
	 * @param string                            $state One of the states of BrokerLinkStore.
	 * @param int                               $now   Unix seconds.
	 */
	private function end_as( array $who, string $state, int $now ): void {
		$this->store->change(
			$who['user'],
			$who['session'],
			array(
				'state'  => $state,
				'sealed' => '',
			),
			$now,
			BrokerLinkStore::START_TTL
		);
	}

	/**
	 * Chooses the central backend when asked (and not already chosen) and synchronizes the status snapshot, so that the card and the reports see what the broker now has. True when every step ended well.
	 *
	 * @param bool $choose_central Whether to switch the report source to central first (true on mapping save, false on disconnect).
	 */
	private function settle( bool $choose_central = true ): bool {
		$snapshot = $this->management->snapshot();

		if ( null === $snapshot ) {
			return false;
		}

		if ( $choose_central && BrokerStore::CENTRAL !== $snapshot['backend'] ) {
			$chosen = $this->management->select_backend( BrokerStore::CENTRAL, $snapshot['epoch'], $snapshot['revision'] );

			if ( 'ok' !== $chosen['result'] ) {
				return false;
			}

			$snapshot = $this->management->snapshot();

			if ( null === $snapshot ) {
				return false;
			}
		}

		$synced = $this->management->sync( $snapshot['epoch'], $snapshot['revision'] );

		return in_array( $synced['result'], array( 'ok', 'unchanged' ), true );
	}

	/**
	 * Whether a choice is none or one of the ids of a kept list.
	 *
	 * @param array<int, array<string, mixed>> $items  The kept list.
	 * @param string|null                      $choice The chosen id.
	 */
	private static function listed( array $items, ?string $choice ): bool {
		if ( null === $choice ) {
			return true;
		}

		foreach ( $items as $item ) {
			if ( ( $item['id'] ?? null ) === $choice ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The right and the person: the user and the session of this request, or the result word of a refusal.
	 *
	 * @return array{user: int, session: string}|string
	 */
	private function gate(): array|string {
		if ( ! $this->allowed() ) {
			return 'forbidden';
		}

		return $this->who() ?? 'forbidden';
	}

	/**
	 * The current person and the login session, or null when there is none.
	 *
	 * @return array{user: int, session: string}|null
	 */
	private function who(): ?array {
		try {
			$user    = null === $this->actor ? get_current_user_id() : ( $this->actor )();
			$session = null === $this->session ? wp_get_session_token() : ( $this->session )();
		} catch ( Throwable ) {
			return null;
		}

		return is_int( $user ) && $user >= 1 && is_string( $session ) && '' !== $session ? array(
			'user'    => $user,
			'session' => $session,
		) : null;
	}

	/**
	 * Unix seconds now.
	 */
	private function now(): int {
		return null === $this->clock ? time() : ( $this->clock )();
	}

	/**
	 * A new binding secret: base64url of 32 random bytes; null when no randomness is available.
	 */
	private function secret(): ?string {
		$bytes = $this->bytes( 32 );

		return null === $bytes ? null : PlatformCrypto::encode( $bytes );
	}

	/**
	 * A new random (version 4) lowercase UUID; null when no randomness is available.
	 */
	private function uuid(): ?string {
		$bytes = $this->bytes( 16 );

		if ( null === $bytes ) {
			return null;
		}

		$bytes[6] = chr( ( ord( $bytes[6] ) & 0x0f ) | 0x40 );
		$bytes[8] = chr( ( ord( $bytes[8] ) & 0x3f ) | 0x80 );
		$hex      = bin2hex( $bytes );

		return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-' . substr( $hex, 12, 4 ) . '-' . substr( $hex, 16, 4 ) . '-' . substr( $hex, 20, 12 );
	}

	/**
	 * Random bytes of the exact length, or null.
	 *
	 * @param int $length The length.
	 */
	private function bytes( int $length ): ?string {
		try {
			$bytes = null === $this->random ? random_bytes( $length ) : ( $this->random )( $length );
		} catch ( Throwable ) {
			return null;
		}

		return is_string( $bytes ) && strlen( $bytes ) === $length ? $bytes : null;
	}

	/**
	 * The refusal shape of begin().
	 *
	 * @param string $result The result word.
	 * @return array{result: string, url: string|null}
	 */
	private static function refused( string $result ): array {
		return array(
			'result' => $result,
			'url'    => null,
		);
	}
}
