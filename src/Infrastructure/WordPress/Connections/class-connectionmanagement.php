<?php
/**
 * The one place that changes the connections.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections;

use Closure;
use MagneroSEO\Domain\Analytics\GoogleTools\CleanupJournal;
use MagneroSEO\Domain\Analytics\GoogleTools\Identity;
use MagneroSEO\Domain\Connections\Config;
use MagneroSEO\Domain\Connections\OAuthState;
use MagneroSEO\Domain\Connections\ReportBinding;
use MagneroSEO\Domain\Connections\Result;
use MagneroSEO\Domain\Connections\Secrets;
use MagneroSEO\Domain\Connections\Service;
use MagneroSEO\Domain\Connections\TokenGrant;
use MagneroSEO\Domain\Connections\Vault;
use MagneroSEO\Infrastructure\WordPress\Analytics\GoogleTools\CleanupStore;
use MagneroSEO\Infrastructure\WordPress\Analytics\GoogleTools\Lifecycle;
use MagneroSEO\Infrastructure\WordPress\Analytics\ReportCache;

/**
 * Save the Google client, connect and disconnect a service, choose its property, refresh the list of properties, discard a store that cannot be
 * opened and turn the module on or off, with no transport: an admin screen, a route or a tool use the same methods and rules. The caller is
 * authorized by a closure the transport gives (an administrator, manage_options, always: the secrets, the consent and the disconnect are never
 * delegated); every call asks it first (FORBIDDEN, nothing read or changed).
 *
 * - The module must be on before anything goes out or comes in (client, connect, callback, listing, property: DISABLED). Disconnecting works
 *   while it is off and then only removes what is stored here, without telling Google (the answer says "local_only").
 * - A change is made from a fresh read, only when the caller's revision is the stored one (STALE otherwise) and written by compare-and-swap.
 *   Whatever touches the configuration and the secret store together runs under the mutation lock (BUSY when it stays taken) and is ordered so that
 *   a failure between the two writes leaves a state that fails closed: a token is used only while the configuration names the same authorization.
 * - The consent callback is consumed atomically once, before the code is exchanged, by the person and on the site it was issued to; a state that
 *   is missing, used, late or someone else's changes nothing. The code, the tokens and the secrets are never in an answer, a notice or a log.
 * - A property can only be chosen from the list the account gave under the current authorization.
 * - A store that cannot be opened is never written; the only way past a key that is lost for good is the separate, confirmed discard.
 * - A disconnect, a discard and the replacement of an authorization by a newer consent are SEPARATE writes and never one atomic action: the configuration (the connection is unusable at once), the token
 *   (the secret store), the stored legacy reports and the data the Google tools derived from the connection (their queued work, their keyword history and their URL Inspection results) are written one after
 *   the other, each by the compare-and-swap of its own row. The identity of what is removed (the service, the site, the client, the authorization and the scope, and the properties the connection named)
 *   is taken from the one fresh reading the change is based on, BEFORE the configuration loses it, recorded durably BEFORE the change (the cleanup record: "prepared"), and the cleanup is made for exactly
 *   that identity and no other: a connection made later is another authorization and is never touched. The course of every one of the three changes is the same: capture, record (prepared), the change,
 *   the entry made "disconnected" (a change that failed drops the prepared entry, so the connection that is still current is never cleaned), the final check outside every compare-and-swap, each part, and
 *   what each part came to written into the entry (the entry goes when every part is "ok").
 *   The answer of a change that completed says, part by part and in fixed words (Result::CLEANUP_PARTS and CLEANUP_WORDS), what each part came to; a part that could not be finished is never "ok", a part
 *   that cannot be made on this site is "missing" (never left out), a row that is newer, damaged or unreadable is preserved and reported, and a token that was revoked or taken out of the store is never put
 *   back to look like an all-or-nothing change. A part that did not finish can be made again for exactly the recorded identity (retry_cleanup()), by an administrator, without naming the identity, without
 *   reconnecting and without touching a later connection, PageSpeed or the watched keywords; the record is bounded and refuses a new entry when it is full (never evicts one), and where it cannot be
 *   written the answer says so ("journal") and the part that did not finish has no retry. Entries of the Google tools that carry no provenance (older data) cannot be attributed and stay, counted:
 *   a cleanup that left them is never complete.
 *
 * @phpstan-import-type Entry from CleanupJournal as CleanupEntry
 */
final class ConnectionManagement {

	/**
	 * Creates the service.
	 *
	 * @param ConfigStore       $config    The stored configuration.
	 * @param Vault             $vault     The secret store.
	 * @param PrefsStore        $prefs     The switch of the module.
	 * @param GoogleClient      $client    The calls to Google.
	 * @param AccessTokens      $tokens    The access tokens.
	 * @param MutationLock      $lock      The lock around changes of the two rows.
	 * @param Context           $context   The request facts.
	 * @param Closure           $authorize Returns whether the caller may manage the connections.
	 * @param ReportCache|null  $cache     The stored reports, dropped when what they came from is gone.
	 * @param Lifecycle|null    $lifecycle What the Google tools remove of the data derived from a disconnected Search Console authorization (their queued work, keyword history and URL Inspection results); none when the tools are not on the site, and those parts of a cleanup are then "missing".
	 * @param CleanupStore|null $journal   The durable record of the disconnected identities whose cleanup is not finished; none when no row was registered for it, and the record is then "missing" and no cleanup can be repeated.
	 */
	public function __construct(
		private readonly ConfigStore $config,
		private readonly Vault $vault,
		private readonly PrefsStore $prefs,
		private readonly GoogleClient $client,
		private readonly AccessTokens $tokens,
		private readonly MutationLock $lock,
		private readonly Context $context,
		private readonly Closure $authorize,
		private readonly ?ReportCache $cache = null,
		private readonly ?Lifecycle $lifecycle = null,
		private readonly ?CleanupStore $journal = null,
	) {
	}

	/**
	 * What the connections screen may show, with no secret in it; null when the caller may not manage the connections.
	 *
	 * "cleanup" is what is still owed of the cleanup of disconnected connections, read from the record (nothing is written by showing it): its state ("ok", "missing" when no record is wired on the site, or
	 * "newer", "invalid", "unavailable" for a row that could not be used) and its entries, each only the service, the state ("prepared" or "disconnected"), the time it was recorded and the words of its parts.
	 * No identity, address, token or secret is in it.
	 *
	 * @return array{enabled: bool, prefs_readable: bool, state: string, revision: int, client_id: string, secret_stored: bool, vault: array{state: string, source: string, key_id: string, problem: string}, services: array<string, array{status: string, connected_at: int, scope: string, property: array{id: string, label: string}|null, candidates: list<array{id: string, label: string}>, listed_at: int, paired: bool|null}|null>, pending: bool, callback: string, callback_ok: bool, cleanup: array{state: string, entries: list<array{service: string, state: string, since: int, parts: array<string, string>}>}}|null
	 */
	public function snapshot(): ?array {
		if ( ! $this->allowed() ) {
			return null;
		}

		$stored   = $this->config->fresh();
		$config   = $stored['config'] ?? Config::empty();
		$vault    = $this->vault->read();
		$secrets  = $vault['secrets'];
		$services = array();

		foreach ( Service::ids() as $service ) {
			$slot = null === $stored['config'] ? null : $config->service( $service );
			$pair = null === $slot || null === $secrets ? null : ( $secrets->token( $service )['authorization'] ?? '' ) === $slot['authorization'];

			$services[ $service ] = null === $slot ? null : array(
				'status'       => $slot['status'],
				'connected_at' => $slot['connected_at'],
				'scope'        => $slot['scope'],
				'property'     => $slot['property'],
				'candidates'   => $slot['candidates'],
				'listed_at'    => $slot['listed_at'],
				'paired'       => $pair,
			);
		}

		$pending = $config->pending();
		$owed    = $this->journal?->pending();

		// A stored secret counts only for the client ID it was saved with; while the store is locked the plain flag is all there is to say.
		$paired = null === $secrets ? $config->has_secret() : self::paired_with( $secrets, $config->client_id() );

		return array(
			'enabled'        => $this->prefs->enabled(),
			'prefs_readable' => $this->prefs->readable(),
			'state'          => $stored['state'],
			'revision'       => $config->revision(),
			'client_id'      => $config->client_id(),
			'secret_stored'  => $config->has_secret() && $paired,
			'vault'          => array(
				'state'   => $vault['state'],
				'source'  => $this->vault->key_source(),
				'key_id'  => $this->vault->key_id(),
				'problem' => $this->vault->key_problem(),
			),
			'services'       => $services,
			'pending'        => null !== $pending && $pending['expires'] > $this->context->now(),
			'callback'       => $this->context->callback(),
			'callback_ok'    => OAuthState::is_redirect( $this->context->callback() ),
			'cleanup'        => array(
				'state'   => null === $owed ? 'missing' : $owed['state'],
				'entries' => null === $owed ? array() : $owed['journal']->summary(),
			),
		);
	}

	/**
	 * Turns the module on or off.
	 *
	 * @param bool $enabled The switch.
	 */
	public function set_enabled( bool $enabled ): Result {
		return $this->allowed() ? new Result( $this->prefs->set( $enabled ) ) : new Result( Result::FORBIDDEN );
	}

	/**
	 * Stores the Google client: the ID in the configuration, the secret in the secret store. An empty secret keeps the stored one. The ID cannot
	 * change while a service is connected (its tokens belong to the old client).
	 *
	 * @param string $client_id     The client ID.
	 * @param string $client_secret The client secret, empty to keep the stored one.
	 * @param int    $revision      The revision of the configuration the caller based the change on.
	 */
	public function save_credentials( string $client_id, #[\SensitiveParameter] string $client_secret, int $revision ): Result {
		$gate = $this->gate();

		if ( null !== $gate ) {
			return $gate;
		}

		$client_id     = trim( $client_id );
		$client_secret = trim( $client_secret );

		if ( ! Config::is_client_id( $client_id ) ) {
			return new Result( Result::INVALID, 'client_id' );
		}

		if ( '' !== $client_secret && ( strlen( $client_secret ) < 8 || ! Secrets::plain( $client_secret, false ) ) ) {
			return new Result( Result::INVALID, 'client_secret' );
		}

		return $this->locked( fn (): Result => $this->save_credentials_locked( $client_id, $client_secret, $revision ) );
	}

	/**
	 * Starts the consent of a service: stores the state of the consent in progress and gives the address of the consent screen.
	 *
	 * @param string $service  The service id.
	 * @param int    $revision The revision of the configuration the caller based the change on.
	 * @param string $origin   Where the consent is started (OAuthState::ORIGIN_CONNECTIONS or ORIGIN_SETUP): kept in the single-use record, so that the callback
	 *                         returns the person there; never an address.
	 * @return array{result: Result, url: string|null}
	 */
	public function begin_authorization( string $service, int $revision, string $origin = OAuthState::ORIGIN_CONNECTIONS ): array {
		$gate = $this->gate();

		if ( null !== $gate ) {
			return $this->no_url( $gate );
		}

		if ( ! Service::is_known( $service ) ) {
			return $this->no_url( new Result( Result::INVALID, 'service' ) );
		}

		if ( ! OAuthState::is_origin( $origin ) ) {
			return $this->no_url( new Result( Result::INVALID, 'origin' ) );
		}

		$basis  = $this->config->fresh();
		$config = $basis['config'];

		if ( null === $config ) {
			return $this->no_url( new Result( Result::BLOCKED ) );
		}

		if ( $config->revision() !== $revision ) {
			return $this->no_url( new Result( Result::STALE ) );
		}

		$vault = $this->vault->read();

		if ( ! in_array( $vault['state'], array( Vault::EMPTY, Vault::OPEN ), true ) ) {
			return $this->no_url( new Result( Result::LOCKED, $vault['state'] ) );
		}

		if ( ! $config->has_client() || null === $vault['secrets'] || ! self::paired_with( $vault['secrets'], $config->client_id() ) ) {
			return $this->no_url( new Result( Result::NOT_CONFIGURED ) );
		}

		$redirect = $this->context->callback();

		if ( ! OAuthState::is_redirect( $redirect ) ) {
			return $this->no_url( new Result( Result::INSECURE ) );
		}

		if ( $this->context->user() < 1 || $this->context->site() < 1 ) {
			return $this->no_url( new Result( Result::FORBIDDEN ) );
		}

		$state   = $this->context->random( 24 );
		$pending = OAuthState::issue( $service, $this->context->user(), $this->context->site(), $redirect, $this->context->now(), $state, $origin );
		$next    = $config->with_pending( $pending );
		$code    = $this->config->write( $next, $basis );

		if ( Result::OK !== $code ) {
			return $this->no_url( new Result( $code ) );
		}

		$url = $this->client->authorization_url( $config->client_id(), $redirect, Service::scope( $service ), $state );

		return null === $url ? $this->no_url( new Result( Result::FAILED, 'address' ) ) : array(
			'result' => new Result( Result::OK, '', $next->revision() ),
			'url'    => $url,
		);
	}

	/**
	 * Finishes the consent: the callback of Google. The state is consumed first and once; then the code is exchanged, the tokens are stored with
	 * the configuration of the new authorization, and the list of properties is read.
	 *
	 * @param array<array-key, mixed> $query The query of the callback: state, and code or error.
	 */
	public function finish_authorization( #[\SensitiveParameter] array $query ): Result {
		return $this->finish_authorization_from( $query )['result'];
	}

	/**
	 * Finishes the consent like finish_authorization(), and also says where it was started: the origin and the service of the very record the callback
	 * consumed (OAuthState::origin_of()). A callback that consumed no record (refused before, or its state was not the one issued to this person on this
	 * site) has the Connections screen as its origin and no service: nothing the query carries chooses where the person is sent.
	 *
	 * @param array<array-key, mixed> $query The query of the callback: state, and code or error.
	 * @return array{result: Result, origin: string, service: string}
	 */
	public function finish_authorization_from( #[\SensitiveParameter] array $query ): array {
		$taken  = null;
		$result = $this->finish_consumed( $query, $taken );

		return array(
			'result'  => $result,
			'origin'  => null === $taken ? OAuthState::ORIGIN_CONNECTIONS : OAuthState::origin_of( $taken ),
			'service' => null === $taken ? '' : $taken['service'],
		);
	}

	/**
	 * The course of finish_authorization(); $taken is the record the callback consumed, null when it consumed none.
	 *
	 * @param array<array-key, mixed>                                                                                           $query The query of the callback.
	 * @param array{state: string, user: int, site: int, service: string, redirect: string, expires: int, origin?: string}|null $taken The consumed record, set here.
	 * @param-out array{state: string, user: int, site: int, service: string, redirect: string, expires: int, origin?: string}|null $taken
	 */
	private function finish_consumed( #[\SensitiveParameter] array $query, ?array &$taken ): Result {
		$gate = $this->gate();

		if ( null !== $gate ) {
			return $gate;
		}

		$state = is_string( $query['state'] ?? null ) ? $query['state'] : '';

		if ( ! OAuthState::is_state( $state ) ) {
			return new Result( Result::STATE, OAuthState::MISMATCH );
		}

		$taken = null;
		$why   = '';
		$user  = $this->context->user();
		$site  = $this->context->site();
		$now   = $this->context->now();
		$take  = $this->config->update(
			static function ( Config $config ) use ( $state, $user, $site, $now, &$taken, &$why ): Config|string {
				$why = OAuthState::verify( $config->pending(), $state, $user, $site, $now );

				if ( '' !== $why ) {
					return Result::STATE;
				}

				$taken = $config->pending();

				return $config->with_pending( null );
			}
		);

		if ( Result::STATE === $take['code'] ) {
			$taken = null;

			return new Result( Result::STATE, $why );
		}

		if ( Result::OK !== $take['code'] || null === $taken || null === $take['config'] ) {
			// Nothing was consumed, so no record speaks for this callback (nor for where it returns).
			$taken = null;

			return match ( $take['code'] ) {
				Result::STALE => new Result( Result::STATE, 'used' ),
				Result::BLOCKED => new Result( Result::BLOCKED ),
				default => new Result( Result::FAILED ),
			};
		}

		if ( isset( $query['error'] ) ) {
			return new Result( Result::DENIED, 'consent' );
		}

		$code = is_string( $query['code'] ?? null ) ? $query['code'] : '';

		if ( 1 !== preg_match( '/^[\x21-\x7e]{1,512}$/D', $code ) ) {
			return new Result( Result::INVALID, 'code' );
		}

		return $this->exchange_and_store( $take['config'], $taken, $code );
	}

	/**
	 * Reads the list of properties of a connected service again. The connection is read ONCE, in one configuration basis at the revision the caller was shown, and the identity of
	 * that connection (the site, the client, the authorization and the scope: a ReportBinding, no secret) is what the token is asked for (AccessTokens::token_for()), what the call
	 * to Google is made under and what the stored list is compared with: the list of an account is never stored under a connection that the token did not belong to. A connection
	 * that changed on the way (another authorization, client or scope, a disconnect, the module switched off, the caller no longer allowed) gives STALE, or its own reason (DISABLED,
	 * FORBIDDEN, NOT_CONNECTED, AUTH, BLOCKED), and nothing is stored. Each check is a reading before a step, not one atomic action: see list_properties() for what the request that has
	 * already left means.
	 *
	 * @param string $service  The service id.
	 * @param int    $revision The revision of the configuration the caller based the change on.
	 */
	public function refresh_properties( string $service, int $revision ): Result {
		$gate = $this->gate();

		if ( null !== $gate ) {
			return $gate;
		}

		$basis = $this->config->fresh();
		$slot  = $this->connected_slot( $basis['config'], $service, $revision );

		if ( $slot instanceof Result || null === $basis['config'] ) {
			return $slot instanceof Result ? $slot : new Result( Result::BLOCKED );
		}

		// The identity of the connection that this call works for, from the same reading that checked the revision and the slot.
		$expected = self::connection_of( $basis['config'], $service, $this->context->site() );

		if ( null === $expected ) {
			return new Result( Result::BLOCKED, 'binding' );
		}

		$token = $this->tokens->token_for( $expected );

		if ( null === $token['token'] ) {
			return $token['result'];
		}

		// A token whose grant is not the connection that was asked for is never used, even though the door should have refused it already.
		if ( null === $token['grant'] || ! $token['grant']->same_grant( $expected ) ) {
			return new Result( Result::STALE, 'binding' );
		}

		return $this->list_properties( $service, $expected, $token['token'] );
	}

	/**
	 * Chooses the property of a service from the list the account gave.
	 *
	 * @param string $service  The service id.
	 * @param string $property The property id; it must be one of the listed ones, exactly.
	 * @param int    $revision The revision of the configuration the caller based the change on.
	 */
	public function select_property( string $service, string $property, int $revision ): Result {
		$gate = $this->gate();

		if ( null !== $gate ) {
			return $gate;
		}

		$basis = $this->config->fresh();
		$slot  = $this->connected_slot( $basis['config'], $service, $revision );

		if ( $slot instanceof Result || null === $basis['config'] ) {
			return $slot instanceof Result ? $slot : new Result( Result::BLOCKED );
		}

		$chosen = null;

		foreach ( $slot['candidates'] as $candidate ) {
			if ( $candidate['id'] === $property ) {
				$chosen = $candidate;
			}
		}

		if ( null === $chosen ) {
			return new Result( Result::INVALID, 'property' );
		}

		$next = $basis['config']->with_service( $service, Config::slot( $slot['status'], $slot['authorization'], $slot['scope'], $slot['connected_at'], $chosen, $slot['candidates'], $slot['listed_at'] ) );
		$code = $this->config->write( $next, $basis );

		if ( Result::OK === $code && Service::SEARCH_CONSOLE === $service && ( $slot['property']['id'] ?? null ) !== $chosen['id'] && function_exists( 'do_action' ) ) {
			do_action( 'magneroseo_search_console_changed' );
		}

		return new Result( $code, '', $next->revision() );
	}

	/**
	 * Disconnects a service: the token is revoked at Google (only while the module is on), the service is removed from the configuration and the
	 * token from the secret store, and the data that was derived from that connection is removed. The answer's detail says what happened to the token:
	 * "revoked", "revoke_failed", "local_only" (the module is off, Google was not asked), "locked" (the store cannot be opened, so the token is
	 * still in it and Google was not asked) or "vault_left" (the token could not be taken out of the store; it is no longer used: it is NOT a complete
	 * removal, and the answer's cleanup says so).
	 *
	 * The answer is OK once the configuration lost the connection (that change is complete whatever follows), and its cleanup says, part by part, what
	 * each later write came to (Result::CLEANUP_PARTS): "token" (the secret store), "cache" (the stored legacy reports of that authorization), and for Search Console
	 * "queue", "history" and "results" (the Google tools), and "journal" (the durable record of the identity that lets the cleanup be repeated, see retry_cleanup()). Each is "ok" only when it is
	 * proven: a part that cannot be made on this site is "missing", a row that is newer, damaged or unreadable is preserved and reported, a write that lost its race or failed is reported, and entries that
	 * cannot be attributed to the connection stay and are counted, never claimed to be gone. Nothing is made to look atomic and nothing is put back after a part failed. A disconnect of one service touches
	 * nothing of the other service and nothing of the independent PageSpeed key, its results and its jobs, nor the watched keywords themselves. A service that has no connection has no identity to clean for:
	 * nothing of the legacy reports or of the Google tools is removed for it (no service-wide purge), and the parts say "unidentified".
	 *
	 * @param string $service  The service id.
	 * @param int    $revision The revision of the configuration the caller based the change on.
	 */
	public function disconnect( string $service, int $revision ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		if ( ! Service::is_known( $service ) ) {
			return new Result( Result::INVALID, 'service' );
		}

		return $this->locked( fn (): Result => $this->disconnect_locked( $service, $revision ) );
	}

	/**
	 * Throws away a secret store that cannot be opened (the key is lost for good): the row is deleted only while it holds the exact bytes that
	 * were read, the configuration forgets the secret and every authorization, and then the data that was derived from each of those authorizations is
	 * removed (the stored legacy reports and, for Search Console, the queued work, keyword history and URL Inspection results of the Google tools), for
	 * exactly the identities that the very reading of the configuration named. The independent PageSpeed key, its results and jobs, and the watched
	 * keywords themselves are not touched. The client ID stays. Never for a store that opens, and never for one a newer version wrote.
	 *
	 * The store and the configuration are two writes: when the store was removed and the configuration could not be written, the answer carries the
	 * detail "vault_removed" (the store is gone, the configuration still names the old connections, and nothing was rolled back or cleaned). When both
	 * were written, the answer's cleanup says what each part came to (see disconnect()).
	 *
	 * @param int  $revision  The revision of the configuration the caller based the change on.
	 * @param bool $confirmed Whether the person confirmed it.
	 */
	public function discard_vault( int $revision, bool $confirmed ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		if ( ! $confirmed ) {
			return new Result( Result::INVALID, 'confirm' );
		}

		return $this->locked( fn (): Result => $this->discard_locked( $revision ) );
	}

	/**
	 * Repeats the cleanup of the disconnected connections whose cleanup did not finish, for exactly the identities that the cleanup record holds, and for no other. The caller names no identity and no row: the
	 * identities are the ones that were captured BEFORE the change that took them away, so a person, a tool or a client cannot point this at a connection that is still in use, at a later authorization, at
	 * PageSpeed or at the watched keywords. It needs the administrator, the confirmation and the revision of the configuration the screen was read at (STALE otherwise), runs under the mutation lock, makes
	 * no request to Google and no change to the configuration, and it is bounded by the record (Limits::CLEANUP_ENTRIES).
	 *
	 * For each entry: a PREPARED entry is first settled by the configuration read fresh. When the configuration still names its authorization, the change that was to take it away was never made (it failed, or
	 * the process stopped): the entry is dropped and nothing is cleaned. When it no longer names it, the authorization was taken away and the entry is disconnected. A disconnected entry is then cleaned part by part,
	 * only for the parts a repeat can still improve (the token that is still in the secret store for exactly that authorization, the legacy reports of that authorization, the queue, the history and the results of
	 * exactly that grant), after the final check outside every compare-and-swap (the caller is still allowed and the configuration read again can be read and does not name the authorization), and what each part came
	 * to is written into the entry; the entry goes when every part is "ok". The answer carries, per part, the first word that is not "ok" of any entry, and "journal" says whether the record could be written. The
	 * detail is "none" when nothing was owed and "retried" otherwise. A record that is newer, damaged or unreadable is never replaced and gives BLOCKED with the detail "journal"; a site with no record gives
	 * NOT_CONFIGURED with the same detail. Nothing is made to look atomic, and the answer is no proof that a result that was still on its way was refused (the history and the results are fenced by their publication epoch; the
	 * legacy report cache is not).
	 *
	 * @param int  $revision  The revision of the configuration the caller based the change on.
	 * @param bool $confirmed Whether the person confirmed it.
	 */
	public function retry_cleanup( int $revision, bool $confirmed ): Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		if ( ! $confirmed ) {
			return new Result( Result::INVALID, 'confirm' );
		}

		return $this->locked( fn (): Result => $this->retry_locked( $revision ) );
	}

	/**
	 * The slot of a connected service of a configuration read now, at the caller's revision, or the reason there is none.
	 *
	 * @param Config|null $config   The configuration that was read, null when the stored one cannot be read.
	 * @param string      $service  The service id.
	 * @param int         $revision The revision the caller based the change on.
	 * @return array{status: string, authorization: string, scope: string, connected_at: int, property: array{id: string, label: string}|null, candidates: list<array{id: string, label: string}>, listed_at: int}|Result
	 */
	private function connected_slot( ?Config $config, string $service, int $revision ): array|Result {
		if ( ! Service::is_known( $service ) ) {
			return new Result( Result::INVALID, 'service' );
		}

		if ( null === $config ) {
			return new Result( Result::BLOCKED );
		}

		if ( $config->revision() !== $revision ) {
			return new Result( Result::STALE );
		}

		$slot = $config->service( $service );

		return null === $slot || Config::CONNECTED !== $slot['status'] ? new Result( Result::NOT_CONNECTED ) : $slot;
	}

	/**
	 * The checks every call that reaches Google or stores a consent makes first: the caller and the module switch.
	 */
	private function gate(): ?Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		return $this->prefs->enabled() ? null : new Result( Result::DISABLED );
	}

	/**
	 * Whether the caller may manage the connections.
	 */
	private function allowed(): bool {
		return true === ( $this->authorize )();
	}

	/**
	 * Runs work under the mutation lock.
	 *
	 * @param Closure $work The work: takes nothing and returns a Result.
	 * @phpstan-param Closure(): Result $work
	 */
	private function locked( Closure $work ): Result {
		$run = $this->lock->run( $work );

		return $run['ran'] && $run['value'] instanceof Result ? $run['value'] : new Result( Result::BUSY );
	}

	/**
	 * An answer without an address.
	 *
	 * @param Result $result The reason.
	 * @return array{result: Result, url: null}
	 */
	private function no_url( Result $result ): array {
		return array(
			'result' => $result,
			'url'    => null,
		);
	}

	/**
	 * Saves the client while the lock is held. The secret is stored together with the client ID it belongs to, and a secret that is kept (none typed)
	 * is kept only for that same ID, so no failure between the two writes can leave the ID of one client with the secret of another: when the second
	 * write fails the first is put back (only while the store still holds what this call wrote), and when that fails as well the stored secret names
	 * another client than the configuration and is never used.
	 *
	 * @param string $client_id     The client ID.
	 * @param string $client_secret The client secret, empty to keep the stored one.
	 * @param int    $revision      The revision the caller based the change on.
	 */
	private function save_credentials_locked( string $client_id, #[\SensitiveParameter] string $client_secret, int $revision ): Result {
		$basis  = $this->config->fresh();
		$config = $basis['config'];

		if ( null === $config ) {
			return new Result( Result::BLOCKED );
		}

		if ( $config->revision() !== $revision ) {
			return new Result( Result::STALE );
		}

		$connected = false;

		foreach ( Service::ids() as $service ) {
			$connected = $connected || null !== $config->service( $service );
		}

		if ( $connected && '' !== $config->client_id() && $config->client_id() !== $client_id ) {
			return new Result( Result::INVALID, 'client_id_connected' );
		}

		$vault = $this->vault->read();

		if ( ! in_array( $vault['state'], array( Vault::EMPTY, Vault::OPEN ), true ) || null === $vault['secrets'] ) {
			return new Result( Result::LOCKED, $vault['state'] );
		}

		$before = $vault['secrets'];
		$keep   = '' === $client_secret;

		// A secret belongs to the client ID it was saved with: nothing typed keeps it only for that ID, and a new ID needs its own secret.
		if ( $keep && ! self::paired_with( $before, $client_id ) ) {
			return new Result( Result::INVALID, 'client_secret' );
		}

		$written = null;

		if ( ! $keep ) {
			$saved = $this->vault->save_tracked( $before->with_client( $client_id, $client_secret ), $vault );

			if ( Vault::SAVED !== $saved['outcome'] ) {
				return $this->vault_result( $saved['outcome'] );
			}

			$written = $saved['basis'];
		}

		$next = $config->with_client( $client_id, true );
		$code = $this->config->write( $next, $basis );

		if ( Result::OK === $code ) {
			return new Result( Result::OK, '', $next->revision() );
		}

		// The configuration did not change, so the secret that was saved for it is taken back when that can be done without erasing anything: the
		// answer is the failure of the configuration write either way, and the detail says when the new secret had to be left in the store.
		return new Result( $code, $keep || $this->restore_secrets( $before, $written ) ? '' : 'vault_left' );
	}

	/**
	 * Puts the secrets that were stored before back after the configuration write that belonged to a saved secret failed. It is a compare-and-swap on
	 * the exact bytes this operation wrote (the basis that the save gave back), so it succeeds only while the store still holds that very write: a
	 * newer write, whatever it is (a token that another request stored, the same secret saved again, a damaged or newer value), makes it lose, and
	 * nothing that came after the write is rolled back. When it loses, the secret that was saved stays, and a secret that belongs to another client
	 * than the configuration is never used (the pairing is checked wherever the secret is used).
	 *
	 * @param Secrets                                                                      $before  The secrets before the save.
	 * @param array{state: string, secrets: Secrets|null, raw: string|null, rev: int}|null $written The basis of the write this operation made, null when it could not be confirmed.
	 * @return bool Whether the secrets of before are stored again.
	 */
	private function restore_secrets( Secrets $before, ?array $written ): bool {
		return null !== $written && Vault::SAVED === $this->vault->save( $before, $written );
	}

	/**
	 * Whether the stored client secret is the one of a client ID.
	 *
	 * @param Secrets $secrets   The opened secrets.
	 * @param string  $client_id The client ID.
	 */
	private static function paired_with( Secrets $secrets, string $client_id ): bool {
		return $secrets->has_client_secret() && '' !== $client_id && $secrets->client_id() === $client_id;
	}

	/**
	 * Exchanges the code, stores the tokens and the new authorization, and lists the properties.
	 *
	 * @param Config                                                                                                       $config The configuration after the state was consumed.
	 * @param array{state: string, user: int, site: int, service: string, redirect: string, expires: int, origin?: string} $taken  The consent that was consumed.
	 * @param string                                                                                                       $code   The code of the callback.
	 */
	private function exchange_and_store( Config $config, array $taken, #[\SensitiveParameter] string $code ): Result {
		$service = $taken['service'];
		$vault   = $this->vault->read();
		$secrets = $vault['secrets'];

		if ( ! in_array( $vault['state'], array( Vault::EMPTY, Vault::OPEN ), true ) ) {
			return new Result( Result::LOCKED, $vault['state'] );
		}

		if ( ! $config->has_client() || null === $secrets || ! self::paired_with( $secrets, $config->client_id() ) ) {
			return new Result( Result::NOT_CONFIGURED );
		}

		// What the answer is based on: the revision of the configuration after the state was consumed (every change of the configuration raises it,
		// also a change back to the same values), and the client, its secret and the authorization the service has now. The exchange waits for
		// another server, and nothing is stored from it unless the rows still say exactly this once the lock is held.
		$expect = array(
			'client_id' => $config->client_id(),
			'secret'    => $secrets->client_secret(),
			'slot'      => $config->service( $service )['authorization'] ?? '',
			'revision'  => $config->revision(),
		);

		$answer = $this->client->exchange( $config->client_id(), $secrets->client_secret(), $code, $taken['redirect'] );
		$grant  = $answer['grant'];

		if ( null === $grant ) {
			return $answer['result'];
		}

		if ( null === $grant->refresh || ! $grant->granted( Service::scope( $service ) ) ) {
			$this->client->revoke( $grant->refresh ?? $grant->access );

			return new Result( Result::DENIED, null === $grant->refresh ? 'refresh' : 'scope' );
		}

		$authorization = $this->context->random( 8 );
		$stored        = $this->locked( fn (): Result => $this->store_authorization( $service, $grant, $authorization, $expect ) );

		if ( ! $stored->ok() ) {
			// The grant is not kept, so it is revoked, except when the module was switched off meanwhile: nothing more goes out then.
			if ( Result::DISABLED !== $stored->code ) {
				$this->client->revoke( $grant->refresh );
			}

			return $stored;
		}

		// The list of properties is read after the lock is given back, and is kept only while the configuration still names the connection this token belongs to. The identity is the one that
		// was just stored for it (the new authorization, the client the code was exchanged with, the scope that was stored, this site), never one read again from the configuration as it is now:
		// another authorization or client that has been connected since must not receive the list of this account. The answer of the consent stays what it was (a failed listing is not
		// reported as a list and is not stored; the slot then has no list yet).
		$connection = ReportBinding::of( $service, $this->context->site(), $authorization, $expect['client_id'], Service::scope( $service ) );

		if ( null !== $connection ) {
			$this->list_properties( $service, $connection, $grant->access );
		}

		// What the cleanup of the authorization that this consent replaced came to travels with the answer (empty when there was none to replace).
		return new Result( Result::OK, $service, 0, $stored->cleanup );
	}

	/**
	 * Stores the tokens, then names the authorization in the configuration, while the lock is held. When the second write fails, the first is taken
	 * back; when that fails too, the stored token names an authorization the configuration does not have and is never used.
	 *
	 * Before anything is stored the rows are read again from the database under the lock and must still say what the callback was based on: the
	 * module is on, the configuration still has the revision it had when the state was consumed (so nothing at all was changed meanwhile, not even
	 * back to the values it had: a client changed from A to B and back to A is a change), and the client ID, its secret and the authorization of the
	 * service are the ones the code was exchanged with. A callback that was overtaken stores nothing (STALE; the answer is retryable by connecting
	 * again), so it can neither bring back a disconnected service nor pair a grant with another client. The configuration is then written by
	 * compare-and-swap on exactly the bytes that were just read, never by a retry against a newer revision: when somebody changed it in between,
	 * the tokens that were stored a moment ago are taken back again.
	 *
	 * The authorization that the service had before (a slot of its own, connected or waiting for a new consent) is the one this consent REPLACES: its identity is captured from the same reading and recorded
	 * (prepared) before any write, the record is dropped when the writes fail (the old connection is then still the configuration's), and once the configuration names the new authorization it is made
	 * "disconnected" and cleaned for exactly that identity (the legacy reports of the old authorization and, for Search Console, the queue, the history and the results of the old grant, with the publication
	 * fence), by the same course as a disconnect. The new connection, its token and everything that carries its authorization are never touched, and the old token is not put back (the write above replaced it). What
	 * the cleanup came to is the "cleanup" of the answer. There is no service-wide purge of the legacy reports any more.
	 *
	 * @param string                                                                $service       The service id.
	 * @param TokenGrant                                                            $grant         The grant.
	 * @param string                                                                $authorization The 16 hexadecimal characters that name the new authorization.
	 * @param array{client_id: string, secret: string, slot: string, revision: int} $expect     What the callback was based on.
	 */
	private function store_authorization( string $service, TokenGrant $grant, string $authorization, #[\SensitiveParameter] array $expect ): Result {
		if ( ! $this->prefs->enabled_now() ) {
			return new Result( Result::DISABLED );
		}

		$stored  = $this->config->fresh();
		$current = $stored['config'];

		if ( null === $current ) {
			return new Result( Result::BLOCKED );
		}

		$vault = $this->vault->read();

		if ( ! in_array( $vault['state'], array( Vault::EMPTY, Vault::OPEN ), true ) || null === $vault['secrets'] || null === $grant->refresh ) {
			return new Result( Result::LOCKED, $vault['state'] );
		}

		$overtaken = $current->revision() !== $expect['revision']
			|| ! $current->has_client()
			|| $current->client_id() !== $expect['client_id']
			|| ! self::paired_with( $vault['secrets'], $expect['client_id'] )
			|| ! hash_equals( $expect['secret'], $vault['secrets']->client_secret() )
			|| ( $current->service( $service )['authorization'] ?? '' ) !== $expect['slot'];

		if ( $overtaken ) {
			return new Result( Result::STALE );
		}

		// The connection this consent replaces (the old authorization of the service, if it has one), taken from the very reading the change is based on and recorded BEFORE any write: it is lost
		// from the configuration by this change, and what came from it is cleaned for exactly that identity, never for the one that is stored now.
		$replaced = $this->captured( $current, $service );
		$journal  = $this->prepare( null === $replaced ? array() : array( $replaced ) );

		$old   = $vault['secrets']->token( $service );
		$added = $vault['secrets']->with_token( $service, $grant->refresh, $grant->access, $this->context->now() + $grant->expires_in, $authorization );
		$saved = $this->vault->save( $added, $vault );

		if ( Vault::SAVED !== $saved ) {
			$this->abandon( $journal );

			return $this->vault_result( $saved );
		}

		$now  = $this->context->now();
		$slot = Config::slot( Config::CONNECTED, $authorization, Service::scope( $service ), $now, null, array(), 0 );
		$code = $this->config->write( $current->with_service( $service, $slot ), $stored );

		if ( Result::OK !== $code ) {
			$this->take_back( $service, $authorization );
			$this->abandon( $journal );

			return new Result( in_array( $code, array( Result::BLOCKED, Result::STALE ), true ) ? $code : Result::FAILED );
		}

		// The old authorization is no longer the connection's: the record says so, and what came from it is cleaned. The token of the old authorization was replaced in the secret store by the write above,
		// so it counts as removed; the new connection and its token are never touched (the cleanup is made for the old authorization only).
		$this->mark( $journal );

		$cleanup = null === $replaced ? array() : $this->cleanup( array( $replaced ), $journal, array() );

		// A token that this consent replaced stays valid at Google until it is revoked; it is not needed any more.
		if ( null !== $old && $old['refresh'] !== $grant->refresh ) {
			$this->client->revoke( $old['refresh'] );
		}

		return new Result( Result::OK, '', 0, $cleanup );
	}

	/**
	 * Removes the token of an authorization from the secret store, only while it is still that authorization's token.
	 *
	 * @param string $service       The service id.
	 * @param string $authorization The authorization.
	 */
	private function take_back( string $service, string $authorization ): void {
		$vault = $this->vault->read();

		if ( Vault::OPEN === $vault['state'] && null !== $vault['secrets'] && ( $vault['secrets']->token( $service )['authorization'] ?? '' ) === $authorization ) {
			$this->vault->save( $vault['secrets']->without_token( $service ), $vault );
		}
	}

	/**
	 * Reads the properties of a service under a connection and stores them in its slot, only while the stored configuration still names THAT connection: the same service, site, client,
	 * authorization and scope as the identity the token was selected for (the caller's, or, after a consent, the one that was stored for the new token), and a connection that Google still
	 * accepts. The course, and what each step does and does not guarantee:
	 *
	 *  1. before the request leaves: the caller's right and the module are checked again (gate()), and the configuration is read again (one fresh reading) and has to name the same
	 *     connection; a token refresh can have taken time. A mismatch answers STALE (or the reason: DISABLED, FORBIDDEN, NOT_CONNECTED, AUTH, BLOCKED) and no request is made;
	 *  2. the request. A request that has left cannot be called back: if the connection is removed or changed after this point the request is still answered by Google, and what is decided
	 *     locally is only what is done with the answer (the account's list is not stored, and nothing of it is returned);
	 *  3. when the answer is back: the right and the module are checked again before anything is stored; a failed listing is returned as the failure it is and is not stored;
	 *  4. the list is stored by the compare-and-swap of the configuration (ConfigStore::update(), at most three attempts). The change is a PURE function of the configuration it is given:
	 *     in every attempt it reads the slot of THAT configuration, compares the connection of that slot with the identity, keeps the other slots, the client and the consent as they are in
	 *     it, and keeps the property that is chosen in THAT slot (when it is in the new list; otherwise none), so a property that somebody chose while the request was out is kept
	 *     and an older choice is never put back. It has no effect outside the configuration it returns. A change that is overtaken between its reading and its write loses the
	 *     compare-and-swap and is tried again on what is stored then (STALE after the attempts).
	 * The stored configuration and the secret store are two rows: nothing here claims one atomic action over both. The token is the one of the identity (see AccessTokens::token_for()).
	 *
	 * @param string        $service  The service id.
	 * @param ReportBinding $expected The identity of the connection the token belongs to (no property).
	 * @param string        $access   The access token.
	 */
	private function list_properties( string $service, ReportBinding $expected, #[\SensitiveParameter] string $access ): Result {
		$gate = $this->gate();

		if ( null !== $gate ) {
			return $gate;
		}

		$current = $this->current_connection( $service );

		if ( $current instanceof Result ) {
			return $current;
		}

		if ( ! $current->same_grant( $expected ) ) {
			return new Result( Result::STALE, 'binding' );
		}

		$listing = Service::SEARCH_CONSOLE === $service ? $this->client->search_properties( $access ) : $this->client->ga4_properties( $access );

		if ( ! $listing['result']->ok() ) {
			return $listing['result'];
		}

		// What is done with the answer is decided here: the right of the caller and the module are looked at once more before the list goes anywhere.
		$gate = $this->gate();

		if ( null !== $gate ) {
			return $gate;
		}

		$candidates = Config::candidates( $service, $listing['properties'] );
		$now        = $this->context->now();
		$site       = $this->context->site();
		$set        = $this->config->update(
			static function ( Config $config ) use ( $service, $expected, $candidates, $now, $site ): Config|string {
				$slot = $config->service( $service );
				$own  = self::connection_of( $config, $service, $site );

				// Judged on the configuration of THIS attempt: the slot has to be a connected one of the identity the list was read under.
				if ( null === $slot || null === $own || ! $own->same_grant( $expected ) ) {
					return Result::STALE;
				}

				$property = null;

				foreach ( $candidates as $candidate ) {
					if ( null !== $slot['property'] && $candidate['id'] === $slot['property']['id'] ) {
						$property = $candidate;
					}
				}

				return $config->with_service( $service, Config::slot( $slot['status'], $slot['authorization'], $slot['scope'], $slot['connected_at'], $property, $candidates, $now ) );
			}
		);

		return new Result( $set['code'], '', null === $set['config'] ? 0 : $set['config']->revision() );
	}

	/**
	 * The identity of the connection of a service in a configuration: the site, the client, the authorization and the scope of its slot (no property), only for a slot that is
	 * connected with an authorization Google still accepts; null for no slot, a slot that has to be connected again, or an identity that cannot be made. Pure.
	 *
	 * @param Config $config  The configuration.
	 * @param string $service The service id.
	 * @param int    $site    The ID of the site.
	 */
	private static function connection_of( Config $config, string $service, int $site ): ?ReportBinding {
		$slot = $config->service( $service );

		if ( null === $slot || Config::CONNECTED !== $slot['status'] ) {
			return null;
		}

		return ReportBinding::of( $service, $site, $slot['authorization'], $config->client_id(), $slot['scope'] );
	}

	/**
	 * The identity of the connection of a service as the stored configuration says now, from one fresh reading, or the reason there is none.
	 *
	 * @param string $service The service id.
	 */
	private function current_connection( string $service ): ReportBinding|Result {
		$config = $this->config->fresh()['config'];

		if ( null === $config ) {
			return new Result( Result::BLOCKED );
		}

		$slot = $config->service( $service );

		if ( null === $slot ) {
			return new Result( Result::NOT_CONNECTED );
		}

		if ( Config::CONNECTED !== $slot['status'] ) {
			return new Result( Result::AUTH );
		}

		return self::connection_of( $config, $service, $this->context->site() ) ?? new Result( Result::BLOCKED, 'binding' );
	}

	/**
	 * Disconnects a service while the lock is held. The configuration is changed first, so the service is unusable at once; the token is taken out of
	 * the secret store after that.
	 *
	 * @param string $service  The service id.
	 * @param int    $revision The revision the caller based the change on.
	 */
	private function disconnect_locked( string $service, int $revision ): Result {
		$basis  = $this->config->fresh();
		$config = $basis['config'];

		if ( null === $config ) {
			return new Result( Result::BLOCKED );
		}

		if ( $config->revision() !== $revision ) {
			return new Result( Result::STALE );
		}

		// What this disconnect is about to lose, taken from the very reading the change is based on, before the configuration forgets it, and recorded durably BEFORE anything is changed (revoked,
		// written or removed): from here on the identity can be cleaned for later, whatever happens to this request. A record that could not be written does not stop the disconnect (the authorization
		// is taken away all the same); the answer says so, and what did not finish then has no retry.
		$captured = $this->captured( $config, $service );
		$journal  = $this->prepare( null === $captured ? array() : array( $captured ) );

		$vault   = $this->vault->read();
		$open    = Vault::OPEN === $vault['state'] && null !== $vault['secrets'];
		$token   = $open && null !== $vault['secrets'] ? $vault['secrets']->token( $service ) : null;
		$detail  = $open || Vault::EMPTY === $vault['state'] ? 'local_only' : 'locked';
		$outward = $this->prefs->enabled();
		$stored  = $open || Vault::EMPTY === $vault['state'] ? 'ok' : 'locked';

		if ( null !== $token && $outward ) {
			$detail = $this->client->revoke( $token['refresh'] )->ok() ? 'revoked' : 'revoke_failed';
		}

		$next = $config;

		if ( null !== $config->service( $service ) ) {
			$next = $config->with_service( $service, null );
			$code = $this->config->write( $next, $basis );

			// The configuration still names the connection: the change was not made, so the prepared entry is dropped and nothing is ever cleaned for it.
			if ( Result::OK !== $code ) {
				$this->abandon( $journal );

				return new Result( $code );
			}
		}

		// The configuration lost the connection: the record says it is disconnected (a record that could not say it keeps the entry "prepared", and a retry settles it by the configuration).
		$this->mark( $journal );

		if ( null !== $token && null !== $vault['secrets'] && Vault::SAVED !== $this->vault->save( $vault['secrets']->without_token( $service ), $vault ) ) {
			$detail = 'vault_left';
			$stored = 'left';
		}

		// A service that had no connection has no identity to clean for. Nothing is removed for it (no service-wide purge of the legacy reports or of the data of the Google tools: that would be an
		// unchecked removal that could not be told from a cleanup of a connection), and the parts say that nothing could be identified.
		$parts = null === $captured ? $this->no_connection( $service, $stored ) : $this->cleanup( array( $captured ), $journal, array( $service => $stored ) );

		if ( Service::SEARCH_CONSOLE === $service && function_exists( 'do_action' ) ) {
			do_action( 'magneroseo_search_console_changed' );
		}

		return new Result( Result::OK, $detail, $next->revision(), $parts );
	}

	/**
	 * Discards the secret store while the lock is held.
	 *
	 * @param int $revision The revision the caller based the change on.
	 */
	private function discard_locked( int $revision ): Result {
		$basis  = $this->config->fresh();
		$config = $basis['config'];

		if ( null === $config ) {
			return new Result( Result::BLOCKED );
		}

		if ( $config->revision() !== $revision ) {
			return new Result( Result::STALE );
		}

		$vault = $this->vault->read();

		if ( in_array( $vault['state'], array( Vault::OPEN, Vault::EMPTY ), true ) ) {
			return new Result( Result::INVALID, 'not_locked' );
		}

		// Every connection that this discard removes, taken from the very reading the change is based on, before the configuration forgets them.
		$captured = array();

		foreach ( Service::ids() as $service ) {
			$one = $this->captured( $config, $service );

			if ( null !== $one ) {
				$captured[] = $one;
			}
		}

		// Recorded durably BEFORE the secret store is touched (all of them in one write, or none: a full record refuses them all and the discard goes on without a record, the answer saying so).
		$journal = $this->prepare( $captured );

		$done = $this->vault->discard( $vault );

		if ( Vault::SAVED !== $done ) {
			$this->abandon( $journal );

			return $this->vault_result( $done );
		}

		$next = $config->with_pending( null )->with_client( $config->client_id(), false );

		foreach ( Service::ids() as $service ) {
			$next = $next->with_service( $service, null );
		}

		$code = $this->config->write( $next, $basis );

		// The secret store is gone and that is not put back: when the configuration could not be written, it still names the old connections, and the answer says that the store was removed (the
		// two are separate writes). Nothing derived from those connections is removed then: they are still the configuration's, nothing proves they are gone, and the prepared entries are dropped so
		// that nothing is ever cleaned for them.
		if ( Result::OK !== $code ) {
			$this->abandon( $journal );

			return new Result( $code, 'vault_removed' );
		}

		if ( function_exists( 'do_action' ) ) {
			do_action( 'magneroseo_search_console_changed' );
		}

		$this->mark( $journal );

		return new Result( Result::OK, '', $next->revision(), array( 'token' => 'ok' ) + $this->cleanup( $captured, $journal, array() ) );
	}

	/**
	 * What a change is about to lose, from a configuration that was read: the service, the authorization, the identity of the connection (a report binding with no property, null when it cannot be made
	 * from what is stored), the properties the connection names (the one that was chosen and the ones its list offered) and the entry of the cleanup record that is made from them (the identity as plain
	 * parts, and for Search Console the target identities the grant makes for those properties; null when the identity cannot be made). Null when the service has no connection. No secret is in it, and the
	 * properties themselves are not kept in the entry, only their target identities. Pure but for the ID of the site and the time.
	 *
	 * @param Config $config  The configuration that was read.
	 * @param string $service The service id.
	 * @return array{service: string, authorization: string, grant: ReportBinding|null, properties: list<string>, entry: array<string, mixed>|null}|null
	 *
	 * @phpstan-return array{service: string, authorization: string, grant: ReportBinding|null, properties: list<string>, entry: CleanupEntry|null}|null
	 */
	private function captured( Config $config, string $service ): ?array {
		$slot = $config->service( $service );

		if ( null === $slot ) {
			return null;
		}

		$properties = array();

		if ( null !== $slot['property'] ) {
			$properties[] = $slot['property']['id'];
		}

		foreach ( $slot['candidates'] as $candidate ) {
			$properties[] = $candidate['id'];
		}

		$properties = array_values( array_unique( $properties ) );
		$grant      = ReportBinding::of( $service, $this->context->site(), $slot['authorization'], $config->client_id(), $slot['scope'] );
		$entry      = null;

		if ( null !== $grant ) {
			$parts = array(
				'service'       => $grant->service,
				'site'          => $grant->site,
				'client'        => $grant->client,
				'authorization' => $grant->authorization,
				'scope'         => $grant->scope,
			);
			$entry = CleanupJournal::entry( $parts, Identity::targets( $parts, $properties ), $this->context->now() );
		}

		return array(
			'service'       => $service,
			'authorization' => $slot['authorization'],
			'grant'         => $grant,
			'properties'    => $properties,
			'entry'         => $entry,
		);
	}

	/**
	 * Records the identities that a change is about to take away, BEFORE the change (the cleanup record, "prepared"): all of them in one write or none. Nothing captured has nothing to record. An identity
	 * that could not be made has no entry (it says "unidentified"); a site with no record says "missing"; a record that is full, newer, damaged, unreadable or that lost its race says so, and none of them
	 * stops the change that follows (the authorization is taken away all the same): the answer then names the word, and what did not finish has no retry.
	 *
	 * @param list<array{service: string, authorization: string, grant: ReportBinding|null, properties: list<string>, entry: array<string, mixed>|null}> $captured The connections that are about to be removed.
	 * @return array{word: string, ids: list<string>} The word of the record ("ok" or a word of Result::CLEANUP_WORDS) and the identities that are recorded as prepared (empty unless the word is "ok").
	 *
	 * @phpstan-param list<array{service: string, authorization: string, grant: ReportBinding|null, properties: list<string>, entry: CleanupEntry|null}> $captured
	 */
	private function prepare( array $captured ): array {
		$entries = array();

		foreach ( $captured as $one ) {
			if ( null !== $one['entry'] ) {
				$entries[] = $one['entry'];
			}
		}

		if ( array() === $captured ) {
			return array(
				'word' => 'ok',
				'ids'  => array(),
			);
		}

		if ( array() === $entries ) {
			return array(
				'word' => 'unidentified',
				'ids'  => array(),
			);
		}

		if ( null === $this->journal ) {
			return array(
				'word' => 'missing',
				'ids'  => array(),
			);
		}

		$word = $this->journal->prepare( $entries, $this->context->now() );

		return array(
			'word' => $word,
			'ids'  => 'ok' === $word ? array_values( array_column( $entries, 'id' ) ) : array(),
		);
	}

	/**
	 * Drops the prepared entries of a change that was not made: the connection is still the configuration's and nothing is to be cleaned for it. A record that cannot drop them leaves them prepared, and a
	 * retry settles them by the configuration (it names the authorization still, so they are dropped then, never cleaned).
	 *
	 * @param array{word: string, ids: list<string>} $journal What prepare() answered.
	 */
	private function abandon( array $journal ): void {
		if ( array() !== $journal['ids'] ) {
			$this->journal?->abandon( $journal['ids'] );
		}
	}

	/**
	 * Marks the prepared entries "disconnected": the change that took the authorization away was made. A record that cannot say it keeps them "prepared"; the cleanup that follows writes what it came to
	 * and the state with it, and a retry settles them by the configuration.
	 *
	 * @param array{word: string, ids: list<string>} $journal What prepare() answered.
	 */
	private function mark( array $journal ): void {
		if ( array() !== $journal['ids'] ) {
			$this->journal?->disconnected( $journal['ids'] );
		}
	}

	/**
	 * Removes what came from the connections that were taken away, for exactly those identities, and says what each part came to. It is made after the configuration lost them, while the lock is held (so
	 * no consent can interleave), and never asks Google or a clock for anything but the time.
	 *
	 * For each connection: the parts (clean_parts(): the final check outside every compare-and-swap, then the stored legacy reports of that authorization, ReportCache::forget_authorization(), a checked
	 * cleanup, and for Search Console the data of the Google tools by the plain parts of the identity, Lifecycle::release_parts(), which raises the publication fence of the history and of the results), then what
	 * each part came to is written into the entry of the record, which goes when every part is "ok" (a record that cannot be written says so in "journal"). A connection whose identity could not be made is
	 * cleaned only where an authorization can still be named (the legacy reports of that very authorization) and says "unidentified" for the rest. When more than one connection is removed (a discard), each
	 * part is the first word that was not "ok" of any of them, or "ok". A part that cannot be made on this site is "missing". The parts are separate writes and the answer is no proof of atomicity.
	 *
	 * @param list<array{service: string, authorization: string, grant: ReportBinding|null, properties: list<string>, entry: array<string, mixed>|null}> $captured The connections that were removed.
	 * @param array{word: string, ids: list<string>}                                                                                                     $journal  What prepare() answered for them.
	 * @param array<string, string>                                                                                                                      $tokens   The word of the token of each service (the token that was taken out of the secret store, or left in it); "ok" for a service that is not named.
	 * @return array<string, string> The parts of Result::CLEANUP_PARTS that were made, by word of Result::CLEANUP_WORDS, in their order.
	 *
	 * @phpstan-param list<array{service: string, authorization: string, grant: ReportBinding|null, properties: list<string>, entry: CleanupEntry|null}> $captured
	 */
	private function cleanup( array $captured, array $journal, array $tokens ): array {
		$parts = array();

		foreach ( $captured as $one ) {
			$entry = $one['entry'];
			$words = array( 'token' => self::known( $tokens[ $one['service'] ] ?? 'ok' ) );

			if ( null === $entry ) {
				$words += $this->unidentified( $one );

				$words['journal'] = 'unidentified';
			} else {
				$words += $this->clean_parts( self::identity_of( $entry ), array_values( array_diff( CleanupJournal::parts_of( $one['service'] ), array( 'token' ) ) ) );

				// What each part came to is written into the entry that was recorded before the change. A record that could not take the entry (the word of prepare()) has nothing to write into.
				$made             = $words;
				$words['journal'] = $journal['word'];

				if ( 'ok' === $journal['word'] && in_array( $entry['id'], $journal['ids'], true ) ) {
					$words['journal'] = null === $this->journal ? 'missing' : $this->journal->record( $entry['id'], $made, $this->context->now() );
				}
			}

			foreach ( $words as $part => $word ) {
				if ( ! isset( $parts[ $part ] ) || 'ok' === $parts[ $part ] ) {
					$parts[ $part ] = self::known( $word );
				}
			}
		}

		return self::ordered( $parts );
	}

	/**
	 * The parts of a connection whose identity could not be made (no entry): nothing can be recorded and nothing of the Google tools can be named. The legacy reports of that very authorization can still
	 * be removed while it is an authorization that this plugin made (sixteen hexadecimal characters); everything else says "unidentified" (or "missing" where the part is not wired).
	 *
	 * @param array{service: string, authorization: string, grant: ReportBinding|null, properties: list<string>, entry: array<string, mixed>|null} $one The connection.
	 * @return array<string, string>
	 */
	private function unidentified( array $one ): array {
		$words = array();

		if ( null === $this->cache ) {
			$words['cache'] = 'missing';
		} elseif ( 1 !== preg_match( '/^[0-9a-f]{16}$/D', $one['authorization'] ) ) {
			$words['cache'] = 'unidentified';
		} else {
			$words += $this->clean_parts(
				array(
					'service'       => $one['service'],
					'authorization' => $one['authorization'],
					'site'          => 0,
					'client'        => '',
					'scope'         => '',
					'targets'       => array(),
				),
				array( 'cache' )
			);
		}

		if ( Service::SEARCH_CONSOLE === $one['service'] ) {
			foreach ( Lifecycle::PARTS as $part ) {
				$words[ $part ] = null === $this->lifecycle ? 'missing' : 'unidentified';
			}
		}

		return $words;
	}

	/**
	 * The parts of a disconnect of a service that has no connection: the token (what the secret store did) and, for the parts that could hold data of a connection, "unidentified" (nothing is removed for
	 * a connection that does not exist: no service-wide purge) or "missing" where the part is not wired. Only Search Console has the parts of the Google tools. There is no record to write, so there is no
	 * "journal" part.
	 *
	 * @param string $service The service id.
	 * @param string $token   The word of the token.
	 * @return array<string, string>
	 */
	private function no_connection( string $service, string $token ): array {
		$words = array( 'cache' => null === $this->cache ? 'missing' : 'unidentified' );

		if ( Service::SEARCH_CONSOLE === $service ) {
			foreach ( Lifecycle::PARTS as $part ) {
				$words[ $part ] = null === $this->lifecycle ? 'missing' : 'unidentified';
			}
		}

		return array( 'token' => self::known( $token ) ) + self::ordered( $words );
	}

	/**
	 * Makes the parts of one identity that are asked for (the legacy reports, the queue, the history and the results), for exactly that identity: the part that is not wired is "missing", the others are
	 * made only after the final check outside every compare-and-swap (the caller is still allowed, and the configuration read again can be read and does not name that authorization for that service any
	 * more: a connection that is back under it, or a configuration that cannot be read, proves nothing and removes nothing, "skipped"). It reads nothing but the configuration, and the same call can be
	 * repeated for the same identity at any later time: it is what the cleanup after a change and the retry both make.
	 *
	 * @param array{service: string, authorization: string, site: int, client: string, scope: string, targets: list<string>} $identity The identity as plain parts and the target identities of its properties.
	 * @param array<int, string>                                                                                             $run      The parts to make (of "cache", "queue", "history", "results").
	 * @return array<string, string> The word of each part that was asked for.
	 *
	 * @phpstan-param list<string> $run
	 */
	private function clean_parts( array $identity, array $run ): array {
		$words = array();
		$todo  = array();

		foreach ( $run as $part ) {
			if ( ( 'cache' === $part && null === $this->cache ) || ( 'cache' !== $part && null === $this->lifecycle ) ) {
				$words[ $part ] = 'missing';

				continue;
			}

			$todo[] = $part;
		}

		if ( array() === $todo ) {
			return $words;
		}

		if ( ! $this->cleanup_holds( $identity['service'], $identity['authorization'] ) ) {
			foreach ( $todo as $part ) {
				$words[ $part ] = 'skipped';
			}

			return $words;
		}

		if ( in_array( 'cache', $todo, true ) && null !== $this->cache ) {
			$words['cache'] = 1 === preg_match( '/^[0-9a-f]{16}$/D', $identity['authorization'] ) ? $this->cache->forget_authorization( $identity['service'], $identity['authorization'] )['state'] : 'unidentified';
		}

		$tools = array_values( array_intersect( Lifecycle::PARTS, $todo ) );

		if ( array() !== $tools && null !== $this->lifecycle ) {
			$grant  = array(
				'service'       => $identity['service'],
				'site'          => $identity['site'],
				'client'        => $identity['client'],
				'authorization' => $identity['authorization'],
				'scope'         => $identity['scope'],
			);
			$words += $this->lifecycle->release_parts( $grant, $identity['targets'], $this->context->now(), $tools );
		}

		return $words;
	}

	/**
	 * The identity of an entry of the cleanup record as plain parts.
	 *
	 * @param array<string, mixed> $entry The entry (CleanupJournal).
	 * @return array{service: string, authorization: string, site: int, client: string, scope: string, targets: list<string>}
	 *
	 * @phpstan-param CleanupEntry $entry
	 */
	private static function identity_of( array $entry ): array {
		return array(
			'service'       => $entry['s'],
			'authorization' => $entry['a'],
			'site'          => $entry['n'],
			'client'        => $entry['c'],
			'scope'         => $entry['x'],
			'targets'       => $entry['tg'],
		);
	}

	/**
	 * A word of a cleanup as it may be said: a word of the closed list, or "failed" for anything else.
	 *
	 * @param string $word The word.
	 */
	private static function known( string $word ): string {
		return in_array( $word, Result::CLEANUP_WORDS, true ) ? $word : 'failed';
	}

	/**
	 * The parts that were made, in the order of Result::CLEANUP_PARTS.
	 *
	 * @param array<string, string> $parts The parts and their words.
	 * @return array<string, string>
	 */
	private static function ordered( array $parts ): array {
		$ordered = array();

		foreach ( Result::CLEANUP_PARTS as $part ) {
			if ( isset( $parts[ $part ] ) ) {
				$ordered[ $part ] = $parts[ $part ];
			}
		}

		return $ordered;
	}

	/**
	 * The final check before what came from a removed connection is touched, made outside every compare-and-swap of the cleanup: the caller is still the one who may manage the connections, and the
	 * configuration, read again from the row itself, can be read and does not name the captured authorization for that service. A configuration that cannot be read, or a connection that is back
	 * under that very authorization, is "no": nothing is removed on a guess.
	 *
	 * @param string $service       The service id.
	 * @param string $authorization The authorization of the connection that was removed.
	 */
	private function cleanup_holds( string $service, string $authorization ): bool {
		if ( ! $this->allowed() ) {
			return false;
		}

		$config = $this->config->fresh()['config'];

		if ( null === $config ) {
			return false;
		}

		$slot = $config->service( $service );

		return null === $slot || $slot['authorization'] !== $authorization;
	}

	/**
	 * Takes the token of one removed authorization out of the secret store, only while it still is that authorization's token: another authorization's token (a connection made later) is never touched, a
	 * store that is empty has nothing to remove, a store that cannot be opened still holds it ("locked"), and a store that cannot be written still holds it ("left"). The token is never used again whatever
	 * this says (a token is used only while the configuration names its authorization). No request is made: the revocation at Google was the disconnect's own step and is not repeated here.
	 *
	 * @param string $service       The service id.
	 * @param string $authorization The authorization (sixteen hexadecimal characters).
	 */
	private function remove_token( string $service, string $authorization ): string {
		$vault = $this->vault->read();

		if ( Vault::EMPTY === $vault['state'] ) {
			return 'ok';
		}

		if ( Vault::OPEN !== $vault['state'] || null === $vault['secrets'] ) {
			return 'locked';
		}

		$token = $vault['secrets']->token( $service );

		if ( null === $token || $token['authorization'] !== $authorization ) {
			return 'ok';
		}

		return Vault::SAVED === $this->vault->save( $vault['secrets']->without_token( $service ), $vault ) ? 'ok' : 'left';
	}

	/**
	 * Repeats the cleanup while the lock is held (see retry_cleanup()).
	 *
	 * @param int $revision The revision the caller based the change on.
	 */
	private function retry_locked( int $revision ): Result {
		if ( null === $this->journal ) {
			return new Result( Result::NOT_CONFIGURED, 'journal' );
		}

		$config = $this->config->fresh()['config'];

		if ( null === $config ) {
			return new Result( Result::BLOCKED );
		}

		if ( $config->revision() !== $revision ) {
			return new Result( Result::STALE );
		}

		$owed = $this->journal->pending();

		// A record that is newer, damaged or unreadable is preserved as it is: it is never replaced and never taken for an empty one.
		if ( 'ok' !== $owed['state'] ) {
			return new Result( Result::BLOCKED, 'journal' );
		}

		$entries = $owed['journal']->entries();
		$parts   = array();

		foreach ( $entries as $entry ) {
			foreach ( $this->repeat( $entry, $config ) as $part => $word ) {
				if ( ! isset( $parts[ $part ] ) || 'ok' === $parts[ $part ] ) {
					$parts[ $part ] = self::known( $word );
				}
			}
		}

		return new Result( Result::OK, array() === $entries ? 'none' : 'retried', $config->revision(), self::ordered( $parts ) );
	}

	/**
	 * Repeats the cleanup of ONE entry of the record, for the identity it holds and no other (see retry_cleanup()), and writes what it came to into the entry.
	 *
	 * @param array<string, mixed> $entry  The entry (CleanupJournal).
	 * @param Config               $config The configuration, read fresh for this retry.
	 * @return array<string, string> The words of the parts of the entry after the repeat, and "journal"; empty for an entry that was dropped because its change was never made.
	 *
	 * @phpstan-param CleanupEntry $entry
	 */
	private function repeat( array $entry, Config $config ): array {
		$slot = $config->service( $entry['s'] );

		// A prepared entry says nothing yet about the change it was recorded for: the configuration decides. It still names the authorization: the change was not made, the connection is in use, and the entry is
		// dropped without a thing cleaned. It no longer names it: the authorization was taken away (by the change, or by another), and the entry is disconnected.
		if ( CleanupJournal::PREPARED === $entry['st'] ) {
			if ( null !== $slot && $slot['authorization'] === $entry['a'] ) {
				$this->journal?->abandon( array( $entry['id'] ) );

				return array();
			}

			$this->journal?->disconnected( array( $entry['id'] ) );
		}

		$words = array();

		if ( CleanupJournal::retriable( $entry['ps']['token'] ?? 'ok' ) ) {
			$words['token'] = $this->cleanup_holds( $entry['s'], $entry['a'] ) ? $this->remove_token( $entry['s'], $entry['a'] ) : 'skipped';
		}

		$run = array();

		foreach ( array( 'cache', 'queue', 'history', 'results' ) as $part ) {
			if ( isset( $entry['ps'][ $part ] ) && CleanupJournal::retriable( $entry['ps'][ $part ] ) ) {
				$run[] = $part;
			}
		}

		$words += $this->clean_parts( self::identity_of( $entry ), $run );

		$final            = array_merge( $entry['ps'], $words );
		$final['journal'] = null === $this->journal ? 'missing' : $this->journal->record( $entry['id'], $words, $this->context->now() );

		return self::ordered( array_map( 'strval', $final ) );
	}

	/**
	 * The answer for a secret store write that did not end with SAVED.
	 *
	 * @param string $outcome A Vault word: STALE, BLOCKED or FAILED.
	 */
	private function vault_result( string $outcome ): Result {
		return match ( $outcome ) {
			Vault::STALE => new Result( Result::STALE ),
			Vault::BLOCKED => new Result( Result::LOCKED, 'blocked' ),
			default => new Result( Result::FAILED, 'vault' ),
		};
	}
}
