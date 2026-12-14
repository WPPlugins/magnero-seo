<?php
/**
 * The platform connection of this site: pair with a Magnero account, check the pairing, keep and renew a signed grant, and prove the site to the platform.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Platform;

use Closure;
use MagneroSEO\Domain\Licensing\EntitlementResult;
use MagneroSEO\Domain\Licensing\EntitlementVerifier;
use MagneroSEO\Infrastructure\WordPress\Access\AuthorityContext;
use MagneroSEO\Infrastructure\WordPress\Connections\Broker\BrokerInstallation;
use MagneroSEO\Infrastructure\WordPress\Connections\Broker\BrokerSigningRequest;
use Throwable;

/**
 * The one place that decides anything about the connection. Network goes through PlatformClient, storage through PlatformState (one option, compare-and-swap), the grant is judged
 * by the real Domain EntitlementVerifier every time it is used, and nothing here runs while a page is served to a visitor.
 *
 * Who may do what:
 *
 * - connect(), check(), renew(), disconnect(), reset() are administrator actions: each asks the settings permission (the closure the gate gives) first, again after any network
 *   call and before any write, and refuses without it. A nonce and POST are checked by the form target in front of them. status() shows nothing of the state without the permission.
 * - renew_scheduled() is the callback of the cron event (no person is signed in; it asks nothing of anybody and writes only through the lock below).
 * - proof() is public for ONE thing: it signs the saved challenge of this site's own pending pairing, for the address this site has now, and for nobody else's.
 *
 * Trust: the API origin, the portal address, the product, the issuer, the audience and the public keys come from PlatformConfig only. A pairing answer is accepted only when
 * every field equals what was asked (or the configuration says); the grant is accepted only when the verifier accepts it for this installation id and this site's host
 * origin, and it is bound to the full canonical site address stored at pairing time, so a site that moved (also to another folder) or a copied database shows "moved" and
 * is not premium until it is connected again. The expiry that counts is the signed one (the verifier's expires_at); the API's own declared expiry is never read as a
 * decision. A grant that expired is not premium (there is no offline grace and nothing of the old unsigned grace of the license record is involved); an unreachable platform
 * keeps only a grant that has not expired; an explicit refusal (403, or a vanished installation) removes the grant.
 *
 * Secrets: the private key and the polling secret are sealed at rest with the salts of the site (PlatformCrypto); a state that cannot be opened (salts changed, copied row,
 * damage) fails closed as "unreadable" and is replaced only by reset(). No secret is returned, logged, put into a URL or an answer of this class.
 *
 * Concurrency: every write is based on a fresh read and wins only while the stored bytes are the ones read (STALE otherwise); a poll reserves its slot before it calls out and a renewal
 * holds a short lock in the state, so two tabs or two requests never both call the platform or overwrite a newer state.
 *
 * The broker port: broker_identity() and broker_sign() are the only way the key of the installation is used for the central Google broker, and they exist only on a service that was given a pinned
 * AuthorityContext AND a store made with that same context (PlatformServices::broker_authority() builds such a service and hands out nothing but the narrow BrokerAuthority around it). On any
 * other service (the memoized one of service(), whose store follows the ambient options table) both answer null. They never call the platform, write nothing, never ask the settings permission and
 * never return a key: the port answers an identity value or the signature of the one message of a BrokerSigningRequest. Every outside read or callback (the stored row, the home address, the salts, the
 * permission closure of the caller) is bracketed by the intended site frame, a permission that is asked again immediately before the key is used and once more after it was, the row is read a second
 * time after the last callback and must be the very bytes the identity was derived from (a callback can change the same site's state, which the frame cannot see; once more after the signature), and the
 * opened secret is wiped on every exit. See PlatformBrokerAuthority for who may ask, and the implementation note for what stays open.
 */
final class PlatformService {

	public const OK         = 'ok';
	public const FORBIDDEN  = 'forbidden';
	public const NO_CONFIG  = 'unconfigured';
	public const NO_SITE    = 'no_site';
	public const NO_SODIUM  = 'no_sodium';
	public const UNREADABLE = 'unreadable';
	public const STALE      = 'stale';
	public const FAILED     = 'failed';

	public const LOCK_SECONDS = 120;

	/**
	 * The longest address that opens the portal (the platform reads at most 2048 characters of a return address; the whole address is kept to the same bound).
	 */
	public const MAX_OPEN_URL = 2048;

	/**
	 * Who writes: a person (the settings permission is asked immediately before every write and every event change) or the cron event (a private system path that only renew_scheduled() takes;
	 * nothing a browser sends can select it).
	 */
	private const ACTOR_USER   = 'user';
	private const ACTOR_SYSTEM = 'system';

	/**
	 * The clock.
	 *
	 * @var Closure(): int
	 */
	private Closure $clock;

	/**
	 * Creates the service.
	 *
	 * @param PlatformConfig        $config  The configuration.
	 * @param PlatformState         $store   The stored state.
	 * @param PlatformClient        $client  The HTTP client.
	 * @param PlatformRenewal       $renewal The cron event.
	 * @param Closure               $can     function (): bool, whether the current person may manage the connection (the settings permission).
	 * @param Closure               $home    function (): string, home_url().
	 * @param Closure               $salt    function (): string, the secret salt of the site (wp_salt( 'auth' ) and wp_salt( 'secure_auth' ) joined).
	 * @param Closure               $user    function (): int, the id of the current person.
	 * @param Closure|null          $clock   function (): int, Unix time; time() when null.
	 * @param AuthorityContext|null $frame   The intended site of the broker port: the same pinned context the store was made with. None (the default) leaves the broker port closed; nothing else uses it.
	 */
	public function __construct(
		private readonly PlatformConfig $config,
		private readonly PlatformState $store,
		private readonly PlatformClient $client,
		private readonly PlatformRenewal $renewal,
		private readonly Closure $can,
		private readonly Closure $home,
		private readonly Closure $salt,
		private readonly Closure $user,
		?Closure $clock = null,
		private readonly ?AuthorityContext $frame = null
	) {
		$this->clock = $clock ?? static fn (): int => time();
	}

	/**
	 * Whether the operator configured the connection.
	 */
	public function configured(): bool {
		return $this->config->enabled();
	}

	/**
	 * The trusted pricing page; null when the connection is not configured.
	 */
	public function pricing_url(): ?string {
		return $this->config->enabled() ? $this->config->pricing_url() : null;
	}

	/**
	 * The trusted portal page a pairing is approved on, exactly as the configuration names it (no query of its own); null when the connection is not configured.
	 */
	public function portal_url(): ?string {
		return $this->config->enabled() ? $this->config->portal_url() : null;
	}

	// ---------------------------------------------------------------- status

	/**
	 * What the connection is now, judged locally (no network): nothing secret is in it.
	 *
	 * While a pairing waits for approval, portal_open_url is the portal address plus exactly three query arguments: pairing_id, code (the short code, the verification_uri_complete of the device flow) and,
	 * only when a return address is given and the platform would accept it, return. The platform accepts a return address only when it is absolute, http or https, at most 2048 characters, has no
	 * credentials and has the origin (scheme, host, port) of the site address this site sent when it started the pairing, so this method adds it only under the same conditions and otherwise leaves it out.
	 * The polling secret, the keys and the grant are never in the address.
	 *
	 * @param string $return_url Where the portal should send the person back to after approval (an admin screen of this site); empty for none.
	 * @return array{status: string, state: string, configured: bool, problem: string, readable: bool, premium: bool, decided: bool, plan: string|null, sites: int, used: int, expires_at: int, next_renew_at: int, failures: int, last: string, denied: string, user_code: string, pairing_id: string, portal_open_url: string, pairing_expires_at: int, retry_at: int, site_url: string, pricing_url: string}
	 */
	public function status( string $return_url = '' ): array {
		$view = array(
			'status'             => self::OK,
			'state'              => 'unconfigured',
			'configured'         => $this->config->enabled(),
			'problem'            => $this->config->problem(),
			'readable'           => true,
			'premium'            => false,
			'decided'            => false,
			'plan'               => null,
			'sites'              => 0,
			'used'               => 0,
			'expires_at'         => 0,
			'next_renew_at'      => 0,
			'failures'           => 0,
			'last'               => '',
			'denied'             => '',
			'user_code'          => '',
			'pairing_id'         => '',
			'portal_open_url'    => '',
			'pairing_expires_at' => 0,
			'retry_at'           => 0,
			'site_url'           => '',
			'pricing_url'        => $this->config->enabled() ? $this->config->pricing_url() : '',
		);

		// Without the permission nothing of the state is read or shown.
		if ( ! $this->can_now() ) {
			$view['status'] = self::FORBIDDEN;

			return $view;
		}

		if ( ! $this->config->enabled() ) {
			return $view;
		}

		$read = $this->store->read();

		if ( PlatformState::UNREADABLE === $read['state'] ) {
			return array_merge(
				$view,
				array(
					'state'    => 'unreadable',
					'readable' => false,
					'decided'  => true,
				)
			);
		}

		$doc  = $read['doc'];
		$now  = $this->now();
		$site = $this->site();

		$view['site_url']      = null === $site ? '' : $site;
		$view['next_renew_at'] = $doc['renew']['next_at'];
		$view['failures']      = $doc['renew']['failures'];
		$view['last']          = $doc['renew']['last'];
		$view['denied']        = $doc['denied'];

		if ( null !== $doc['key'] && null === $this->secret_key( $doc ) ) {
			// The salts of the site changed, the row was copied from another site, or it is damaged: nothing of it is used and only a reset replaces it.
			return array_merge(
				$view,
				array(
					'state'    => 'unreadable',
					'readable' => false,
					'decided'  => true,
				)
			);
		}

		if ( null === $doc['instance'] ) {
			$view['state'] = 'unpaired';

			return $view;
		}

		if ( null === $site || $doc['site'] !== $site || $doc['product'] !== $this->config->product() ) {
			$view['state']   = 'moved';
			$view['decided'] = true;

			return $view;
		}

		if ( null !== $doc['grant'] ) {
			$judged = $this->judge( $doc, $doc['grant']['token'], $now );

			$view['decided']    = true;
			$view['plan']       = $doc['grant']['plan'];
			$view['sites']      = $doc['grant']['sites'];
			$view['used']       = $doc['grant']['used'];
			$view['expires_at'] = $doc['grant']['expires_at'];

			if ( null !== $judged['grant'] ) {
				$view['state']      = 'connected';
				$view['premium']    = true;
				$view['plan']       = $judged['grant']['plan'];
				$view['sites']      = $judged['grant']['sites'];
				$view['used']       = $judged['grant']['used'];
				$view['expires_at'] = $judged['grant']['expires_at'];

				return $view;
			}

			$view['state'] = EntitlementResult::EXPIRED === $judged['code'] ? 'expired' : 'invalid';

			return $view;
		}

		if ( '' !== $doc['denied'] ) {
			$view['state']   = 'denied';
			$view['decided'] = true;

			return $view;
		}

		$pairing = $doc['pairing'];

		if ( null !== $pairing ) {
			$live                       = $pairing['expires_at'] > $now;
			$view['state']              = $live ? 'pending' : 'pairing_expired';
			$view['pairing_expires_at'] = $pairing['expires_at'];
			$view['retry_at']           = $pairing['next_poll_at'];

			if ( $live ) {
				$view['user_code']       = $pairing['user_code'];
				$view['pairing_id']      = $pairing['id'];
				$view['portal_open_url'] = self::open_url( $pairing['portal_url'], $pairing['id'], $pairing['user_code'], $site, $return_url );
			}

			return $view;
		}

		$view['state'] = 'unpaired';

		return $view;
	}

	// ---------------------------------------------------------------- actions

	/**
	 * Starts a pairing: makes the identity of this installation (once), asks the platform for a pairing and keeps it.
	 *
	 * @return array{status: string, code: string, retry: int}
	 */
	public function connect(): array {
		$guard = $this->guard( true );

		if ( null !== $guard ) {
			return $guard;
		}

		$read = $this->store->read();

		if ( ! $this->can_now() ) {
			return self::answer( self::FORBIDDEN );
		}

		if ( PlatformState::UNREADABLE === $read['state'] ) {
			return self::answer( self::UNREADABLE );
		}

		$doc  = $read['doc'];
		$now  = $this->now();
		$site = $this->site();

		if ( null === $site ) {
			return self::answer( self::NO_SITE );
		}

		if ( null !== $doc['instance'] && ( $doc['site'] !== $site || $doc['product'] !== $this->config->product() ) ) {
			return self::answer( self::OK, 'moved' );
		}

		if ( null !== $doc['grant'] && null !== $this->judge( $doc, $doc['grant']['token'], $now )['grant'] ) {
			return self::answer( self::OK, 'already_connected' );
		}

		if ( null !== $doc['pairing'] && $doc['pairing']['expires_at'] > $now ) {
			return self::answer( self::OK, 'pairing_pending' );
		}

		$salt     = $this->salt();
		$instance = $doc['instance'] ?? bin2hex( random_bytes( 16 ) );
		$key      = $doc['key'];

		if ( null === $key ) {
			$pair   = PlatformCrypto::new_signing_pair();
			$sealed = null === $pair ? null : PlatformCrypto::seal( $pair['secret'], 'signing', $salt, $instance );

			if ( null === $pair || null === $sealed ) {
				return self::answer( self::NO_SODIUM );
			}

			$key = array(
				'public' => PlatformCrypto::encode( $pair['public'] ),
				'sealed' => $sealed,
			);

			sodium_memzero( $pair['secret'] );
		}

		$next             = $doc;
		$next['instance'] = $instance;
		$next['site']     = $site;
		$next['product']  = $this->config->product();
		$next['key']      = $key;
		$next['pairing']  = null;
		$next['denied']   = '';

		if ( $next !== $doc ) {
			$saved = $this->put( self::ACTOR_USER, $next, $read['raw'] );

			if ( PlatformState::SAVED !== $saved ) {
				return self::answer( self::FORBIDDEN === $saved ? self::FORBIDDEN : ( PlatformState::STALE === $saved ? self::STALE : self::FAILED ) );
			}
		}

		$base       = PlatformState::raw_of( $next );
		$secret     = $this->secret_key( $next );
		$has_secret = null !== $secret;

		if ( null !== $secret && function_exists( 'sodium_memzero' ) ) {
			sodium_memzero( $secret );
		}

		if ( null === $base || ! $has_secret ) {
			return self::answer( self::UNREADABLE );
		}

		$reply = $this->client->start( $site, $instance, $key['public'] );

		if ( ! $this->can_now() ) {
			return self::answer( self::FORBIDDEN );
		}

		if ( PlatformClient::OK !== $reply['outcome'] ) {
			return self::answer( self::OK, $reply['outcome'], $reply['retry'] );
		}

		$pairing = $this->parse_start( $reply['data'], $site, $instance, $now, $salt );

		if ( null === $pairing ) {
			return self::answer( self::OK, 'invalid_response' );
		}

		// The answer is kept only if this very request started it: the state is still exactly the one that was written before the call.
		$again = $this->store->read();

		if ( ! $this->can_now() ) {
			return self::answer( self::FORBIDDEN );
		}

		if ( PlatformState::READ !== $again['state'] || $again['raw'] !== $base ) {
			return self::answer( self::STALE );
		}

		$next['pairing'] = $pairing;

		return $this->save( self::ACTOR_USER, $next, $base, 'started' );
	}

	/**
	 * Asks the platform once whether the pairing was approved (one manual poll).
	 *
	 * @return array{status: string, code: string, retry: int}
	 */
	public function check(): array {
		$guard = $this->guard( true );

		if ( null !== $guard ) {
			return $guard;
		}

		$read = $this->store->read();

		if ( ! $this->can_now() ) {
			return self::answer( self::FORBIDDEN );
		}

		if ( PlatformState::UNREADABLE === $read['state'] ) {
			return self::answer( self::UNREADABLE );
		}

		$doc     = $read['doc'];
		$now     = $this->now();
		$pairing = $doc['pairing'];

		if ( null === $pairing ) {
			return self::answer( self::OK, 'no_pairing' );
		}

		if ( $this->identity( $doc ) ) {
			return self::answer( self::OK, 'moved' );
		}

		if ( $pairing['expires_at'] <= $now ) {
			$doc['pairing'] = null;

			return $this->save( self::ACTOR_USER, $doc, $read['raw'], 'pairing_expired' );
		}

		if ( $pairing['next_poll_at'] > $now ) {
			return self::answer( self::OK, 'wait', $pairing['next_poll_at'] - $now );
		}

		$secret_key = $this->secret_key( $doc );
		$polling    = PlatformCrypto::open( $pairing['sealed_secret'], 'polling', $this->salt(), (string) $doc['instance'] );

		if ( null === $secret_key || null === $polling ) {
			return self::answer( self::UNREADABLE );
		}

		// The slot of this poll is taken before the call, so that another tab or request cannot poll at the same time.
		$doc['pairing']['next_poll_at'] = $now + $pairing['interval'];
		$reserved                       = PlatformState::raw_of( $doc );

		if ( null === $reserved ) {
			return self::answer( self::STALE );
		}

		$taken = $this->put( self::ACTOR_USER, $doc, $read['raw'] );

		if ( PlatformState::SAVED !== $taken ) {
			sodium_memzero( $secret_key );
			sodium_memzero( $polling );

			return self::answer( self::FORBIDDEN === $taken ? self::FORBIDDEN : self::STALE );
		}

		$reply = $this->client->exchange( $pairing['id'], $polling, $secret_key );

		sodium_memzero( $secret_key );
		sodium_memzero( $polling );

		$again = $this->store->read();

		if ( ! $this->can_now() ) {
			return self::answer( self::FORBIDDEN );
		}

		if ( PlatformState::READ !== $again['state'] || $again['raw'] !== $reserved ) {
			return self::answer( self::STALE );
		}

		$doc  = $again['doc'];
		$done = $this->now();

		switch ( $reply['outcome'] ) {
			case PlatformClient::OK:
				return $this->after_exchange( $doc, $reserved, $reply['data'], $done );
			case PlatformClient::RATE_LIMITED:
				$doc['pairing']['next_poll_at'] = $done + $reply['retry'];

				return $this->save( self::ACTOR_USER, $doc, $reserved, 'rate_limited', $reply['retry'] );
			case PlatformClient::GONE:
			case PlatformClient::NOT_FOUND:
				$doc['pairing'] = null;

				return $this->save( self::ACTOR_USER, $doc, $reserved, 'pairing_expired' );
			case PlatformClient::DENIED:
				$doc['pairing']   = null;
				$doc['denied']    = 'denied';
				$doc['denied_at'] = $done;

				return $this->save( self::ACTOR_USER, $doc, $reserved, 'denied' );
			default:
				return self::answer( self::OK, $reply['outcome'] );
		}
	}

	/**
	 * Renews the grant now (the owner pressed the button).
	 *
	 * @return array{status: string, code: string, retry: int}
	 */
	public function renew(): array {
		$guard = $this->guard( true );

		return null !== $guard ? $guard : $this->run_renew( self::ACTOR_USER );
	}

	/**
	 * The callback of the cron event: renews the grant when it is time, asking nobody and never throwing.
	 */
	public function renew_scheduled(): void {
		if ( ! $this->config->enabled() || ! PlatformCrypto::available() ) {
			$this->clear_event( self::ACTOR_SYSTEM );

			return;
		}

		try {
			$this->run_renew( self::ACTOR_SYSTEM );
		} catch ( Throwable ) {
			// Nothing of the failure is kept or shown; the lock of the state runs out by itself and the owner can renew by hand.
			return;
		}
	}

	/**
	 * Forgets the pairing and the grant on THIS site: the grant, the polling secret and the cron event are removed. The identity of the installation (its id and its key) is kept, so
	 * that connecting again is the same installation. A site that has a grant first asks the platform to free its seat (one signed POST, see release_seat()); the local state is cleared whatever the
	 * answer is, and the code says what happened: "disconnected_released" (the seat is free), "disconnected" (nothing was asked, or the platform does not have the route yet) or "disconnected_unreleased"
	 * (the request failed: the seat has to be freed in the panel).
	 *
	 * @return array{status: string, code: string, retry: int}
	 */
	public function disconnect(): array {
		if ( ! $this->can_now() ) {
			return self::answer( self::FORBIDDEN );
		}

		$read = $this->store->read();

		if ( ! $this->can_now() ) {
			return self::answer( self::FORBIDDEN );
		}

		if ( PlatformState::UNREADABLE === $read['state'] ) {
			return self::answer( self::UNREADABLE );
		}

		// First try to free the seat of the account (one signed request); whatever the answer is, even a network failure, the local state is cleared below.
		$released = $this->release_seat( $read['doc'] );

		if ( ! $this->can_now() ) {
			return self::answer( self::FORBIDDEN );
		}

		// The network took time: the state is read again and the local forgetting is based on what is stored now.
		$read = $this->store->read();

		if ( ! $this->can_now() ) {
			return self::answer( self::FORBIDDEN );
		}

		if ( PlatformState::UNREADABLE === $read['state'] ) {
			return self::answer( self::UNREADABLE );
		}

		$code = match ( $released ) {
			'released' => 'disconnected_released',
			'failed' => 'disconnected_unreleased',
			default => 'disconnected',
		};

		$doc            = $read['doc'];
		$doc['pairing'] = null;
		$doc['grant']   = null;
		$doc['denied']  = '';
		$doc['renew']   = PlatformState::blank()['renew'];

		$answer = $doc === $read['doc'] ? self::answer( self::OK, $code ) : $this->save( self::ACTOR_USER, $doc, $read['raw'], $code );

		if ( self::OK === $answer['status'] ) {
			$this->clear_event( self::ACTOR_USER );
		}

		return $answer;
	}

	/**
	 * Asks the platform to free the seat of the installation of the grant: one signed request. It never throws and never changes the state.
	 *
	 * 'none' when there was nothing to ask (no grant, a moved site, no usable configuration or key), 'released' when the seat is free (also when the platform says the installation is no longer active), 'unsupported'
	 * when the platform does not have the route yet (HTTP 404: nothing is said about it) and 'failed' for anything else (the network, a refusal, an answer that cannot be read): the caller then says that the seat
	 * has to be freed in the panel.
	 *
	 * @param array<string, mixed> $doc The stored document.
	 */
	private function release_seat( array $doc ): string {
		$grant = $doc['grant'];

		if ( ! is_array( $grant ) || ! $this->config->enabled() || ! PlatformCrypto::available() || $this->identity( $doc ) ) {
			return 'none';
		}

		$secret_key = $this->secret_key( $doc );

		if ( null === $secret_key ) {
			return 'failed';
		}

		try {
			$reply = $this->client->release( $grant['installation_id'], $secret_key );
		} catch ( Throwable ) {
			$reply = array( 'outcome' => PlatformClient::UNAVAILABLE );
		}

		sodium_memzero( $secret_key );

		return match ( $reply['outcome'] ) {
			PlatformClient::OK, PlatformClient::DENIED, PlatformClient::GONE => 'released',
			PlatformClient::NOT_FOUND => 'unsupported',
			default => 'failed',
		};
	}

	/**
	 * Replaces the whole state with an empty one (the only way out of an unreadable or moved state): the key, the installation id and everything else go. Nothing is sent.
	 *
	 * @return array{status: string, code: string, retry: int}
	 */
	public function reset(): array {
		if ( ! $this->can_now() ) {
			return self::answer( self::FORBIDDEN );
		}

		$read = $this->store->read();

		if ( ! $this->can_now() ) {
			return self::answer( self::FORBIDDEN );
		}

		if ( PlatformState::ABSENT === $read['state'] ) {
			$this->clear_event( self::ACTOR_USER );

			return self::answer( self::OK, 'reset' );
		}

		$answer = $this->save( self::ACTOR_USER, PlatformState::blank(), $read['raw'], 'reset' );

		if ( self::OK === $answer['status'] ) {
			$this->clear_event( self::ACTOR_USER );
		}

		return $answer;
	}

	/**
	 * The proof of this site for the platform: the signature of the saved challenge of the pending pairing of this site. Public, and for nothing else: whatever the request says
	 * (a challenge, a key, a body) is never read.
	 *
	 * @param string $pairing_id The pairing id from the query.
	 * @param string $authority  The Host header of the request.
	 * @return array{pairing_id: string, signature: string}|null Null for anything that is not exactly this site's own pending pairing, at its own address.
	 */
	public function proof( string $pairing_id, string $authority ): ?array {
		if ( ! $this->config->enabled() || ! PlatformCrypto::available() ) {
			return null;
		}

		$read = $this->store->read();
		$doc  = $read['doc'];
		$site = $this->site();

		if ( PlatformState::READ !== $read['state'] || null === $site || null === $doc['pairing'] || null === $doc['instance'] || $doc['site'] !== $site || $doc['product'] !== $this->config->product() ) {
			return null;
		}

		$pairing = $doc['pairing'];

		if ( $pairing['id'] !== $pairing_id || $pairing['expires_at'] <= $this->now() || ! self::same_authority( $site, $authority ) ) {
			return null;
		}

		$secret = $this->secret_key( $doc );

		if ( null === $secret ) {
			return null;
		}

		$signature = PlatformCrypto::sign( PlatformClient::proof_message( $pairing['id'], $this->config->product(), $doc['instance'], $site, $pairing['challenge'] ), $secret );

		sodium_memzero( $secret );

		return null === $signature ? null : array(
			'pairing_id' => $pairing['id'],
			'signature'  => $signature,
		);
	}

	// ---------------------------------------------------------------- broker port

	/**
	 * The identity of this installation as the central Google broker knows it, derived fresh from the stored state of the intended site; null whenever the installation cannot act now. No network, no write,
	 * no secret in the answer (the key is opened only to prove it is the pair of the stored public key, and wiped).
	 *
	 * Null unless: this service has the pinned frame (see the class comment), the configuration is usable, sodium is there, the state reads (READ), has an instance, a key and a grant (a grant row exists:
	 * an explicit disconnect, a denial or a reset removed it, and so removed the installation id), carries no explicit denied reason, was made for the canonical home address and the configured product
	 * of now (identity() is true for a MISMATCH, so it must be false), the grant token is a genuine signed one for this instance and site origin (judge(): signature, issuer, audience, instance and origin;
	 * a token that is past its signed end is accepted here and only here, see below), the sealed key opens with the salts of now and is the pair of the stored public key, and the row read again after the
	 * last callback (the permission) is still byte for byte the row everything was derived from. The fingerprint is the one of the public key just read, never an earlier value.
	 *
	 * An expired entitlement is NOT a remote verdict: the signed end only ends premium (status() says "expired" and no premium feature runs on it), it does not say the platform deactivated the installation, and
	 * the broker (whose own guard needs an active installation and no paid license) is the one that decides. So a retained, genuine, paired identity may ask the broker after its entitlement ran out; an explicit
	 * denial or disconnect, which removes the grant, may not. This is a decision, not a license check, and it does not make a free-account enrollment: pairing itself still needs an eligible license.
	 *
	 * @param Closure $permit function (): bool, asked by this class (see broker_stands()): whether the caller of this very moment may use the broker for the operation it was made for.
	 */
	public function broker_identity( Closure $permit ): ?BrokerInstallation {
		$secret = null;
		$base   = null;

		try {
			$installation = $this->broker_fresh( $permit, $secret, $base );

			return null === $secret ? null : $installation;
		} catch ( Throwable ) {
			return null;
		} finally {
			if ( is_string( $secret ) ) {
				sodium_memzero( $secret );
			}
		}
	}

	/**
	 * The base64url Ed25519 signature of exactly $request->message(), or null to refuse. It signs nothing else: the message is the fixed text of a BrokerSigningRequest (a route of the broker table for the
	 * pinned installation), never a text handed in some other way, and the secret key never leaves this method.
	 *
	 * The state is read fresh and every check of broker_identity() is repeated; the identity found must be the one pinned in the request, field by field (BrokerInstallation::same_as(): origin, blog, site,
	 * installation, key fingerprint). The last step of the fresh read is the permission and then a second read of the row that must be byte for byte the first (see broker_fresh()): nothing outside runs between
	 * that second read and the signature. After the signature the permission is asked again and the row is read once more and must still be the same bytes; a permission, a frame or a state that is gone
	 * or changed after the signature discards it (the permission callback is code outside of this class and may change the same site's state). The gap between the last check and the signature is not zero
	 * and the one between the signature and the effect at the broker is not closed by anything here; the transport asks the authority for the identity again after the answer.
	 *
	 * @param BrokerSigningRequest $request The one fixed request.
	 * @param Closure              $permit  function (): bool, as for broker_identity().
	 */
	public function broker_sign( BrokerSigningRequest $request, Closure $permit ): ?string {
		$secret = null;
		$base   = null;

		try {
			$installation = $this->broker_fresh( $permit, $secret, $base );

			if ( null === $installation || null === $secret || null === $base || ! $installation->same_as( $request->installation ) ) {
				return null;
			}

			$signature = PlatformCrypto::sign( $request->message(), $secret );

			return null !== $signature && $this->broker_stands( $permit ) && $this->broker_unchanged( $base ) ? $signature : null;
		} catch ( Throwable ) {
			return null;
		} finally {
			if ( is_string( $secret ) ) {
				sodium_memzero( $secret );
			}
		}
	}

	/**
	 * One fresh, complete derivation of the broker identity and the opened key, shared by both port methods. Every exit that returns null has wiped what it opened; on success the key is in $secret and the
	 * caller wipes it (the by-reference variable is the only holder of the string, so that the wipe really clears it).
	 *
	 * The frame proves only that the site is the same one; it does not see a change of the SAME site's state. The permission, the home address and the salts are callbacks outside of this class, and any of them
	 * can reset, disconnect or re-pair this very site and still answer true. So the row that was read first is the basis of everything derived from it, and after the last callback (the final permission) it is read
	 * once more and must be READ and byte for byte the first one; a changed row (also a legitimate lifecycle write, such as a renewal lock) fails closed, and the caller may simply ask again. The second read
	 * is the last outside step: nothing but pure code runs between it and the use of the key. One bounded re-read, no loop, no lock, no write.
	 *
	 * @param Closure     $permit function (): bool, the permission of the caller for the operation.
	 * @param string|null $secret Receives the raw secret key only when an identity is returned, null otherwise.
	 * @param string|null $base   Receives the raw text of the row the identity was derived from (the one the second read matched), null when no identity is returned.
	 */
	private function broker_fresh( Closure $permit, ?string &$secret, ?string &$base ): ?BrokerInstallation {
		$secret = null;
		$base   = null;

		if ( null === $this->frame || ! $this->config->enabled() || ! PlatformCrypto::available() || ! $this->broker_stands( $permit ) ) {
			return null;
		}

		$entered = $this->frame->enter();
		$read    = $this->store->read();

		// The read is code outside of this class (the option layer): a row read while the site was another one is not a fact of the intended site.
		if ( null === $entered || ! $this->frame->holds() || PlatformState::READ !== $read['state'] ) {
			return null;
		}

		$doc   = $read['doc'];
		$grant = $doc['grant'];

		if ( null === $grant || null === $doc['key'] || ! is_string( $doc['instance'] ) || ! is_string( $doc['site'] ) || '' !== $doc['denied'] ) {
			return null;
		}

		// True means MISMATCH: the home address (a filter) and the product are asked, and the frame is proven again after that outside call.
		if ( $this->identity( $doc ) || ! $this->frame->holds() ) {
			return null;
		}

		$judged = $this->judge( $doc, $grant['token'], $this->now() );

		if ( null === $judged['grant'] && EntitlementResult::EXPIRED !== $judged['code'] ) {
			return null;
		}

		$fingerprint  = BrokerInstallation::fingerprint_of( $doc['key']['public'] );
		$installation = null === $fingerprint ? null : BrokerInstallation::of( $this->config->api_origin(), $entered['blog'], $doc['site'], $grant['installation_id'], $fingerprint );

		if ( null === $installation ) {
			return null;
		}

		// The salts are code outside of this class too. The key is opened last and proven to be the pair of the stored public key (secret_key() wipes it when it is not).
		$secret = $this->secret_key( $doc );

		if ( null === $secret ) {
			return null;
		}

		// The last callback is the permission; the row is read again after it, and nothing outside runs after that read.
		if ( ! $this->broker_stands( $permit ) || null === $read['raw'] || ! $this->broker_unchanged( $read['raw'] ) ) {
			sodium_memzero( $secret );

			return null;
		}

		$base = $read['raw'];

		return $installation;
	}

	/**
	 * Whether the stored row is still exactly the text that was read first: a second read of the framed store that is READ, equal in bytes, with the intended site holding around it.
	 *
	 * @param string $base The raw text of the first read.
	 */
	private function broker_unchanged( string $base ): bool {
		try {
			$again = $this->store->read();

			return PlatformState::READ === $again['state'] && $base === $again['raw'] && null !== $this->frame && $this->frame->holds();
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Whether the intended site is still the current one, the caller still holds the permission for the operation, and the site is still the current one after the permission callback ran (it is code outside
	 * of this class and may switch a site). Anything that throws is "no". The result of the permission must be exactly true.
	 * It runs the permission and reads the live frame at every call, so it is impure: each check around an outside read is a new question.
	 *
	 * @phpstan-impure
	 *
	 * @param Closure $permit function (): bool.
	 */
	private function broker_stands( Closure $permit ): bool {
		try {
			return null !== $this->frame && $this->frame->holds() && true === $permit() && $this->frame->holds();
		} catch ( Throwable ) {
			return false;
		}
	}

	// ---------------------------------------------------------------- internals

	/**
	 * The common start of a person's action: the permission, the configuration, sodium.
	 *
	 * @param bool $needs_config Whether the configuration must be usable.
	 * @return array{status: string, code: string, retry: int}|null A refusal, null when the action may go on.
	 */
	private function guard( bool $needs_config ): ?array {
		if ( ! $this->can_now() ) {
			return self::answer( self::FORBIDDEN );
		}

		if ( $needs_config && ! $this->config->enabled() ) {
			return self::answer( self::NO_CONFIG );
		}

		return PlatformCrypto::available() ? null : self::answer( self::NO_SODIUM );
	}

	/**
	 * What the poll made of an approved or pending answer.
	 *
	 * @param array<string, mixed> $doc  The document as reserved.
	 * @param string               $base The raw text it is stored as.
	 * @param array<string, mixed> $data The data of the answer.
	 * @param int                  $now  Unix time.
	 * @return array{status: string, code: string, retry: int}
	 */
	private function after_exchange( array $doc, string $base, array $data, int $now ): array {
		if ( 'pending' === ( $data['status'] ?? null ) ) {
			$wait = $data['retry_after_seconds'] ?? null;
			$wait = is_int( $wait ) && $wait >= 1 && $wait <= 300 ? $wait : (int) $doc['pairing']['interval'];

			$doc['pairing']['next_poll_at'] = $now + max( $wait, (int) $doc['pairing']['interval'] );

			return $this->save( self::ACTOR_USER, $doc, $base, 'pending', $wait );
		}

		$installation = $data['installation_id'] ?? null;
		$token        = $data['entitlement'] ?? null;

		if ( 'approved' !== ( $data['status'] ?? null ) || ! is_string( $installation ) || 1 !== preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $installation ) || ! is_string( $token ) ) {
			return self::answer( self::OK, 'invalid_response' );
		}

		return $this->take_grant( self::ACTOR_USER, $doc, $base, $installation, $token, $now, 'connected' );
	}

	/**
	 * Verifies a token and stores it as the grant, then plans the renewal.
	 *
	 * @param string               $actor        ACTOR_USER or ACTOR_SYSTEM.
	 * @param array<string, mixed> $doc          The document the call was based on.
	 * @param string               $base         The raw text it is stored as.
	 * @param string               $installation The installation id of the answer.
	 * @param string               $token        The raw signed grant.
	 * @param int                  $now          Unix time.
	 * @param string               $code         The code of a success.
	 * @param int|null             $previous     The signed end of the grant this one replaces; null for the first grant.
	 * @return array{status: string, code: string, retry: int}
	 */
	private function take_grant( string $actor, array $doc, string $base, string $installation, string $token, int $now, string $code, ?int $previous = null ): array {
		$site = $this->site();

		// The site may have moved while the platform was asked; the grant is for the address that was paired, and only that.
		if ( null === $site || $doc['site'] !== $site ) {
			return self::answer( self::OK, 'moved' );
		}

		$judged = $this->judge( $doc, $token, $now );

		if ( null === $judged['grant'] ) {
			return self::answer( self::OK, 'invalid_response' );
		}

		// A renewal that ended no later than the grant it replaces (the paid term ends there) waits for that end; asking again sooner would only repeat the answer in a loop.
		$expires = $judged['grant']['expires_at'];
		$when    = $now + ( null === $previous || $expires > $previous ? $this->renewal->delay( $now, $expires, 0 ) : $this->renewal->after_term( $now, $expires ) );
		$renew   = PlatformState::blank()['renew'];

		$renew['next_at'] = $when;

		$doc['grant']   = array(
			'installation_id' => $installation,
			'token'           => $token,
		) + $judged['grant'] + array( 'verified_at' => $now );
		$doc['pairing'] = null;
		$doc['denied']  = '';
		$doc['renew']   = $renew;

		$answer = $this->save( $actor, $doc, $base, $code );

		if ( self::OK === $answer['status'] ) {
			$this->plan_event( $actor, $when );
		}

		return $answer;
	}

	/**
	 * One renewal attempt, by hand or by the cron event.
	 *
	 * @param string $actor ACTOR_USER (a person asked: the permission is asked again after every read and call and before every write) or ACTOR_SYSTEM (the cron event).
	 * @return array{status: string, code: string, retry: int}
	 */
	private function run_renew( string $actor ): array {
		$read = $this->store->read();

		if ( PlatformState::UNREADABLE === $read['state'] ) {
			return self::answer( self::UNREADABLE );
		}

		if ( ! $this->permitted( $actor ) ) {
			return self::answer( self::FORBIDDEN );
		}

		$doc   = $read['doc'];
		$grant = $doc['grant'];
		$now   = $this->now();

		if ( null === $grant ) {
			$this->clear_event( $actor );

			return self::answer( self::OK, 'no_grant' );
		}

		if ( $this->identity( $doc ) ) {
			$this->clear_event( $actor );

			return self::answer( self::OK, 'moved' );
		}

		// An event that fired early (or twice) does nothing but make sure the real one exists.
		if ( self::ACTOR_SYSTEM === $actor && $doc['renew']['next_at'] > $now + 60 ) {
			if ( 0 === $this->renewal->pending() ) {
				$this->plan_event( $actor, $doc['renew']['next_at'] );
			}

			return self::answer( self::OK, 'early' );
		}

		if ( '' !== $doc['renew']['lock'] && $doc['renew']['lock_until'] > $now ) {
			return self::answer( self::OK, 'busy' );
		}

		$secret_key = $this->secret_key( $doc );

		if ( null === $secret_key ) {
			return self::answer( self::UNREADABLE );
		}

		$doc['renew']['lock']       = bin2hex( random_bytes( 16 ) );
		$doc['renew']['lock_until'] = $now + self::LOCK_SECONDS;

		$locked = PlatformState::raw_of( $doc );

		if ( null === $locked ) {
			sodium_memzero( $secret_key );

			return self::answer( self::STALE );
		}

		$taken = $this->put( $actor, $doc, $read['raw'] );

		if ( PlatformState::SAVED !== $taken ) {
			sodium_memzero( $secret_key );

			return self::answer( self::FORBIDDEN === $taken ? self::FORBIDDEN : self::STALE );
		}

		$reply = $this->client->renew( $grant['installation_id'], $secret_key );

		sodium_memzero( $secret_key );

		$again = $this->store->read();

		if ( ! $this->permitted( $actor ) ) {
			return self::answer( self::FORBIDDEN );
		}

		// Anything that touched the state since the lock (a disconnect, a reset, a newer grant) wins: this attempt writes nothing.
		if ( PlatformState::READ !== $again['state'] || $again['raw'] !== $locked ) {
			return self::answer( self::STALE );
		}

		$doc  = $again['doc'];
		$done = $this->now();

		if ( PlatformClient::OK === $reply['outcome'] ) {
			$installation = $reply['data']['installation_id'] ?? null;
			$entitlement  = $reply['data']['entitlement'] ?? null;

			if ( $installation === $grant['installation_id'] && is_string( $entitlement ) ) {
				$answer = $this->take_grant( $actor, $doc, $locked, $grant['installation_id'], $entitlement, $done, 'renewed', $grant['expires_at'] );

				if ( 'invalid_response' !== $answer['code'] && 'moved' !== $answer['code'] ) {
					return $answer;
				}
			}

			return $this->renew_failed( $actor, $doc, $locked, 'invalid_response', 0, $done );
		}

		if ( PlatformClient::DENIED === $reply['outcome'] || PlatformClient::NOT_FOUND === $reply['outcome'] ) {
			// The platform says the installation has no entitlement (revoked, released, expired license): the grant goes, the core keeps working.
			$doc['grant']     = null;
			$doc['denied']    = 'denied';
			$doc['denied_at'] = $done;
			$doc['renew']     = PlatformState::blank()['renew'];

			$answer = $this->save( $actor, $doc, $locked, 'denied' );

			if ( self::OK === $answer['status'] ) {
				$this->clear_event( $actor );
			}

			return $answer;
		}

		return $this->renew_failed( $actor, $doc, $locked, PlatformClient::UNAUTHENTICATED === $reply['outcome'] ? 'unauthenticated' : $reply['outcome'], $reply['retry'], $done );
	}

	/**
	 * Records a failed renewal: the lock is released, the failure counted and, for the event itself, the next try planned with a growing delay (a failed manual try plans nothing).
	 *
	 * @param string               $actor  ACTOR_USER or ACTOR_SYSTEM.
	 * @param array<string, mixed> $doc    The document.
	 * @param string               $base   The raw text it is stored as.
	 * @param string               $code   What went wrong.
	 * @param int                  $retry  The seconds the platform asked to wait.
	 * @param int                  $now    Unix time.
	 * @return array{status: string, code: string, retry: int}
	 */
	private function renew_failed( string $actor, array $doc, string $base, string $code, int $retry, int $now ): array {
		$failures = min( 1000, $doc['renew']['failures'] + 1 );
		$when     = 0;

		if ( self::ACTOR_SYSTEM === $actor && $failures < PlatformRenewal::MAX_FAILURES ) {
			$when = $now + max( $retry, $this->renewal->delay( $now, (int) ( $doc['grant']['expires_at'] ?? 0 ), $failures ) );
		}

		$doc['renew'] = array(
			'next_at'    => $when,
			'failures'   => $failures,
			'lock'       => '',
			'lock_until' => 0,
			'last'       => 1 === preg_match( '/^[a-z_]{1,32}$/D', $code ) ? $code : 'failed',
		);

		$answer = $this->save( $actor, $doc, $base, $code, $retry );

		if ( self::OK === $answer['status'] ) {
			if ( $when > 0 ) {
				$this->plan_event( $actor, $when );
			} elseif ( self::ACTOR_SYSTEM === $actor ) {
				$this->clear_event( $actor );
			}
		}

		return $answer;
	}

	/**
	 * Writes a document and answers with the code of what it was written for.
	 *
	 * @param string               $actor ACTOR_USER or ACTOR_SYSTEM.
	 * @param array<string, mixed> $doc   The document.
	 * @param string|null          $base  The raw text it replaces.
	 * @param string               $code  The code of the success.
	 * @param int                  $retry Seconds to wait, for the answer.
	 * @return array{status: string, code: string, retry: int}
	 */
	private function save( string $actor, array $doc, ?string $base, string $code, int $retry = 0 ): array {
		return match ( $this->put( $actor, $doc, $base ) ) {
			PlatformState::SAVED => self::answer( self::OK, $code, $retry ),
			self::FORBIDDEN => self::answer( self::FORBIDDEN ),
			PlatformState::STALE => self::answer( self::STALE ),
			default => self::answer( self::FAILED ),
		};
	}

	/**
	 * Whether the actor may act now: a person holds the settings permission at this very moment; the cron event is the plugin's own system path (taken only by renew_scheduled(), never selectable by a
	 * request). This is a check in the service immediately before each write and each event change, not a lock in the storage: the compare-and-swap of the document and the identity checks stay the
	 * protection against a stale write, and a person who loses the permission between the check and the write of one statement is not excluded by anything below this class.
	 *
	 * It asks the permission callback again at every call (for a person), so it is impure like can_now(): a check after an outside call is never the answer of the check before it.
	 *
	 * @phpstan-impure
	 *
	 * @param string $actor ACTOR_USER or ACTOR_SYSTEM.
	 */
	private function permitted( string $actor ): bool {
		return self::ACTOR_SYSTEM === $actor || ( self::ACTOR_USER === $actor && $this->can_now() );
	}

	/**
	 * Asks the permission callback of the composition NOW, whatever it answered before. The callback reads the live current person and the live role state, and the client, the store and the cron
	 * callbacks that run between two asks can change both, so every ask is a new question and none may be dropped because an earlier one answered true. The answer keeps the truthiness the callers always
	 * used (a falsy answer refuses, any other allows); an exception of the callback is not caught here.
	 *
	 * @phpstan-impure
	 */
	private function can_now(): bool {
		return (bool) ( $this->can )();
	}

	/**
	 * The one place a document is written: the permission is asked immediately before the write.
	 *
	 * @param string               $actor ACTOR_USER or ACTOR_SYSTEM.
	 * @param array<string, mixed> $doc   The document.
	 * @param string|null          $base  The raw text it replaces.
	 * @return string PlatformState::SAVED, STALE, FAILED, or FORBIDDEN.
	 */
	private function put( string $actor, array $doc, ?string $base ): string {
		return $this->permitted( $actor ) ? $this->store->write( $doc, $base ) : self::FORBIDDEN;
	}

	/**
	 * Removes the pending renewal event, unless the person lost the permission meanwhile.
	 *
	 * @param string $actor ACTOR_USER or ACTOR_SYSTEM.
	 */
	private function clear_event( string $actor ): void {
		if ( $this->permitted( $actor ) ) {
			$this->renewal->clear();
		}
	}

	/**
	 * Replaces the pending renewal event, unless the person lost the permission meanwhile.
	 *
	 * @param string $actor ACTOR_USER or ACTOR_SYSTEM.
	 * @param int    $when  Unix time of the event.
	 */
	private function plan_event( string $actor, int $when ): void {
		if ( $this->permitted( $actor ) ) {
			$this->renewal->replace( $when );
		}
	}

	/**
	 * Whether the identity of this site is no longer the one the state was made for.
	 *
	 * @param array<string, mixed> $doc The document.
	 */
	private function identity( array $doc ): bool {
		$site = $this->site();

		return null === $site || $doc['site'] !== $site || $doc['product'] !== $this->config->product();
	}

	/**
	 * Judges a signed grant for this installation with the real verifier: the pinned keys, the issuer and audience of the configuration, the id of this installation and the host
	 * origin of the stored site address; then the quota must be whole. The signed expiry decides, never anything the API said next to it.
	 *
	 * @param array<string, mixed> $doc   The document (its instance and site are the expected ones).
	 * @param string               $token The raw signed grant.
	 * @param int                  $now   Unix time.
	 * @return array{code: string, grant: array<string, mixed>|null} grant is null for a refusal; code is then the verifier's reason (or "quota").
	 */
	private function judge( array $doc, string $token, int $now ): array {
		$origin = is_string( $doc['site'] ) ? PlatformSite::origin( $doc['site'] ) : null;

		if ( null === $origin || ! is_string( $doc['instance'] ) ) {
			return array(
				'code'  => EntitlementResult::CONFIGURATION_INVALID,
				'grant' => null,
			);
		}

		$result = ( new EntitlementVerifier( $this->config->keys(), $this->config->issuer(), $this->config->audience(), $doc['instance'], $origin ) )->verify( $token, $now );

		if ( ! $result->is_verified() ) {
			return array(
				'code'  => $result->code(),
				'grant' => null,
			);
		}

		$claims = $result->claims();
		$quota  = is_array( $claims['quota'] ?? null ) ? $claims['quota'] : array();
		$sites  = $quota['sites'] ?? null;
		$used   = $quota['site_used'] ?? null;

		if ( ! is_int( $sites ) || ! is_int( $used ) || $sites < 1 || $used < 0 || $used > $sites || ! is_int( $claims['expires_at'] ?? null ) || ! is_int( $claims['issued_at'] ?? null ) ) {
			return array(
				'code'  => 'quota',
				'grant' => null,
			);
		}

		return array(
			'code'  => '',
			'grant' => array(
				'license_id' => (string) $claims['license_id'],
				'plan'       => (string) $claims['plan'],
				'issued_at'  => $claims['issued_at'],
				'expires_at' => $claims['expires_at'],
				'sites'      => $sites,
				'used'       => $used,
			),
		);
	}

	/**
	 * Reads a pairing answer strictly: every field must be what was asked for (or what the configuration says), and the secret is sealed at once.
	 *
	 * @param array<string, mixed> $data     The data of the answer.
	 * @param string               $site     The canonical site address that was sent.
	 * @param string               $instance The installation id that was sent.
	 * @param int                  $now      Unix time.
	 * @param string               $salt     The secret salt of the site.
	 * @return array<string, mixed>|null The pairing member of the state; null for anything unexpected.
	 */
	private function parse_start( array $data, string $site, string $instance, int $now, string $salt ): ?array {
		$id      = $data['pairing_id'] ?? null;
		$secret  = $data['polling_secret'] ?? null;
		$code    = $data['user_code'] ?? null;
		$expires = self::iso_time( $data['expires_at'] ?? null );
		$every   = $data['poll_interval_seconds'] ?? null;

		if ( ! is_string( $id ) || 1 !== preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $id )
			|| ( $data['product'] ?? null ) !== $this->config->product() || ( $data['site_url'] ?? null ) !== $site || ( $data['instance_id'] ?? null ) !== $instance
			|| ! is_string( $data['challenge'] ?? null ) || null === PlatformCrypto::decode_exact( $data['challenge'], 32 )
			|| ! is_string( $secret ) || null === PlatformCrypto::decode_exact( $secret, 32 )
			|| ! is_string( $code ) || 1 !== preg_match( '/^[A-HJ-NP-Z2-9]{4}-[A-HJ-NP-Z2-9]{4}$/D', $code )
			|| ( $data['verification_url'] ?? null ) !== $this->config->portal_url()
			|| null === $expires || $expires <= $now || $expires > $now + 86400
			|| ! is_int( $every ) || $every < 1 || $every > 60 ) {
			return null;
		}

		$sealed = PlatformCrypto::seal( $secret, 'polling', $salt, $instance );

		return null === $sealed ? null : array(
			'id'            => $id,
			'challenge'     => $data['challenge'],
			'user_code'     => $code,
			'portal_url'    => $this->config->portal_url(),
			'expires_at'    => $expires,
			'interval'      => $every,
			'next_poll_at'  => $now,
			'created_at'    => $now,
			'by'            => max( 0, ( $this->user )() ),
			'sealed_secret' => $sealed,
		);
	}

	/**
	 * The raw secret key of this installation, only while it is whole; null otherwise (the caller wipes it after use).
	 *
	 * @param array<string, mixed> $doc The document.
	 */
	private function secret_key( array $doc ): ?string {
		$key = $doc['key'];

		if ( ! is_array( $key ) || ! is_string( $doc['instance'] ) ) {
			return null;
		}

		$secret = PlatformCrypto::open( $key['sealed'], 'signing', $this->salt(), $doc['instance'] );

		if ( null === $secret ) {
			return null;
		}

		$public = PlatformCrypto::decode_exact( $key['public'], 32 );

		if ( null === $public || ! PlatformCrypto::is_pair( $secret, $public ) ) {
			// An opened key that is not the pair of the stored public key is never handed out, and it is not left in memory either.
			sodium_memzero( $secret );

			return null;
		}

		return $secret;
	}

	/**
	 * Whether a Host header is the authority of the canonical site address (its default port may be written or left out).
	 *
	 * @param string $site      The canonical site address.
	 * @param string $authority The Host header.
	 */
	private static function same_authority( string $site, string $authority ): bool {
		$expected = PlatformSite::authority( $site );
		$host     = strtolower( trim( $authority ) );
		$default  = str_starts_with( $site, 'https://' ) ? ':443' : ':80';

		if ( null === $expected || '' === $host || strlen( $host ) > 260 ) {
			return false;
		}

		// The colons of a bracketed IPv6 host are not a port: only digits after the last colon (outside the brackets) are.
		return $host === $expected || ( ! PlatformSite::has_port( $expected ) && $host === $expected . $default );
	}

	/**
	 * A time of the ISO 8601 spelling the platform uses.
	 *
	 * @param mixed $text The value.
	 */
	private static function iso_time( mixed $text ): ?int {
		if ( ! is_string( $text ) || 1 !== preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]{1,6})?(?:Z|[+-][0-9]{2}:[0-9]{2})$/D', $text ) ) {
			return null;
		}

		$time = strtotime( $text );

		return false === $time ? null : $time;
	}

	/**
	 * The address that opens the portal for a pairing: the configured portal address, then pairing_id, code and (when the platform would accept it) return, in this order and nothing else.
	 *
	 * @param string $portal     The configured portal address (it has no query of its own).
	 * @param string $id         The pairing id.
	 * @param string $code       The short code of the pairing.
	 * @param string $site       The canonical site address the pairing was started with.
	 * @param string $return_url The address to come back to, empty for none.
	 */
	private static function open_url( string $portal, string $id, string $code, string $site, string $return_url ): string {
		$open = $portal . '?pairing_id=' . rawurlencode( $id ) . '&code=' . rawurlencode( $code );

		if ( '' === $return_url || ! self::return_allowed( $return_url, $site ) ) {
			return $open;
		}

		$with = $open . '&return=' . rawurlencode( $return_url );

		return strlen( $with ) <= self::MAX_OPEN_URL ? $with : $open;
	}

	/**
	 * Whether the platform would accept an address as the return address of a pairing: absolute, http or https, at most 2048 characters, no credentials, and the origin of the site address
	 * of the pairing (scheme, host and port; the default port of the scheme is the same as none).
	 *
	 * @param string $return_url The address.
	 * @param string $site       The canonical site address the pairing was started with.
	 */
	private static function return_allowed( string $return_url, string $site ): bool {
		if ( strlen( $return_url ) > PlatformSite::MAX_LENGTH || 1 !== preg_match( '/^[\x21-\x7E]+$/D', $return_url ) ) {
			return false;
		}

		$parts  = wp_parse_url( $return_url );
		$origin = PlatformSite::origin( $site );

		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || null === $origin ) {
			return false;
		}

		$scheme = strtolower( $parts['scheme'] );

		if ( 'https' !== $scheme && 'http' !== $scheme ) {
			return false;
		}

		$port    = $parts['port'] ?? null;
		$default = 'https' === $scheme ? 443 : 80;

		return $scheme . '://' . strtolower( $parts['host'] ) . ( null === $port || $default === $port ? '' : ':' . $port ) === $origin;
	}

	/**
	 * The canonical address of this site; null when it has none the platform accepts.
	 */
	private function site(): ?string {
		$home = ( $this->home )();

		return is_string( $home ) ? PlatformSite::canonical( $home, $this->config->allow_local() ) : null;
	}

	/**
	 * The secret salt of the site.
	 */
	private function salt(): string {
		$salt = ( $this->salt )();

		return is_string( $salt ) ? $salt : '';
	}

	/**
	 * The time.
	 */
	private function now(): int {
		return ( $this->clock )();
	}

	/**
	 * An answer.
	 *
	 * @param string $status The status.
	 * @param string $code   What happened; the status when empty.
	 * @param int    $retry  Seconds to wait before asking again.
	 * @return array{status: string, code: string, retry: int}
	 */
	private static function answer( string $status, string $code = '', int $retry = 0 ): array {
		return array(
			'status' => $status,
			'code'   => '' === $code ? $status : $code,
			'retry'  => max( 0, $retry ),
		);
	}
}
