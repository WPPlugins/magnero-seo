<?php
/**
 * A valid access token for one service, refreshed when it is due.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections;

use MagneroSEO\Domain\Connections\Config;
use MagneroSEO\Domain\Connections\ReportBinding;
use MagneroSEO\Domain\Connections\Result;
use MagneroSEO\Domain\Connections\Secrets;
use MagneroSEO\Domain\Connections\Service;
use MagneroSEO\Domain\Connections\Vault;

/**
 * Hands out the access token of a service for one report call. It asks nothing of Google while the stored token is still valid for another minute;
 * when it is due, one request refreshes it under the mutation lock (re-reading what is stored once it holds the lock, so a request that waited uses
 * the token another one just stored instead of refreshing again). Every step fails closed:
 *
 * - the module must be on (no refresh, no call of any kind from a module that is off: DISABLED);
 * - the service must be connected in the configuration and its token must be the one of that authorization: a token that belongs to another
 *   authorization (a save that reached only one of the two rows) is never used (BLOCKED, detail "mismatch");
 * - the secret store must open (otherwise LOCKED with its state) and is never written while it does not, and the client secret in it must belong
 *   to the client ID of the configuration (otherwise NOT_CONFIGURED: the client has to be saved again);
 * - Google saying that the refresh token is no longer valid marks the service "reauthorize" and answers AUTH; any other failure changes nothing.
 *
 * Two doors. token() asks for "the token of the service as it is connected now": it reads the configuration at the moment it is called, and whatever authorization is connected
 * then is the one it answers for. A caller that has already decided which connection it is working for (the target of a report: an authorization and a property chosen under it)
 * must not use it, because the connection can change between its decision and this call. token_for() is the door for that caller: it takes the identity the caller decided on (a
 * ReportBinding: service, site, client, authorization, scope and, when the caller names one, the property) and answers a token only when the configuration it reads now, in the same
 * reading as the pairing of the two rows, is that same identity. A different authorization, client, site, scope or property is refused (STALE, detail "binding"; BLOCKED, detail
 * "binding", when the identity of the stored connection cannot be made) and no token of any other connection is chosen instead ("the newest" is never a fallback); the same holds
 * under the lock, where the stored rows are read again before a refresh, so a refresh can never be made for another authorization than the one that was asked for. The answer carries
 * the identity of the grant the token belongs to (the authorization whose refresh token was used, not a re-reading), as non-secret data, so the caller can compare it again.
 * What a caller does after it holds the token (the request to Google that is already on its way cannot be called back) is the caller's boundary, not a guarantee of this class.
 *
 * A token is returned to the caller as a plain string for the one call and is never stored anywhere but in the secret store. Neither the token, the refresh token, the client
 * secret nor the client ID is part of the identity, of any answer other than the token itself, or of any message.
 */
final class AccessTokens {

	/**
	 * Seconds before its end at which an access token counts as expired.
	 */
	private const SKEW = 60;

	/**
	 * Creates the service.
	 *
	 * @param ConfigStore  $config  The stored configuration.
	 * @param Vault        $vault   The secret store.
	 * @param PrefsStore   $prefs   The switch of the module.
	 * @param GoogleClient $client  The calls to Google.
	 * @param MutationLock $lock    The lock around changes of the two rows.
	 * @param Context      $context The request facts.
	 */
	public function __construct(
		private readonly ConfigStore $config,
		private readonly Vault $vault,
		private readonly PrefsStore $prefs,
		private readonly GoogleClient $client,
		private readonly MutationLock $lock,
		private readonly Context $context,
	) {
	}

	/**
	 * The access token of a service, for the connection as it is now (the caller has not chosen one: see token_for()).
	 *
	 * @param string $service The service id.
	 * @return array{result: Result, token: string|null}
	 */
	public function token( string $service ): array {
		$got = $this->obtain( $service, null );

		return array(
			'result' => $got['result'],
			'token'  => $got['token'],
		);
	}

	/**
	 * The access token of the connection a caller has already chosen: only while the connection stored now is that very identity (the same service, site, client, authorization,
	 * scope and, when the identity names a property, the same property), and never the token of any other connection.
	 *
	 * @param ReportBinding $expected The identity the caller decided on.
	 * @return array{result: Result, token: string|null, grant: ReportBinding|null} The token with the identity of the grant it belongs to (the property of the connection at the time it was read); no token and no identity when the connection is another one (STALE, detail "binding") or any step failed closed.
	 */
	public function token_for( ReportBinding $expected ): array {
		return $this->obtain( $expected->service, $expected );
	}

	/**
	 * The common course of both doors.
	 *
	 * @param string             $service  The service id.
	 * @param ReportBinding|null $expected The identity the caller decided on, null for the connection as it is now.
	 * @return array{result: Result, token: string|null, grant: ReportBinding|null}
	 */
	private function obtain( string $service, ?ReportBinding $expected ): array {
		$state = $this->state( $service );

		if ( null === $state['paired'] ) {
			return $this->none( $state['result'] );
		}

		$refusal = self::refusal( $state['grant'], $expected );

		if ( null !== $refusal ) {
			return $this->none( $refusal );
		}

		if ( $this->valid( $state['paired'] ) ) {
			return $this->given( $state['paired']['access'], $state['grant'] );
		}

		$run = $this->lock->run( fn (): array => $this->refresh( $service, $expected ) );

		return $run['ran'] && null !== $run['value'] ? $run['value'] : $this->none( new Result( Result::BUSY ) );
	}

	/**
	 * Refreshes the token while the lock is held.
	 *
	 * @param string             $service  The service id.
	 * @param ReportBinding|null $expected The identity the caller decided on, null for the connection as it is now.
	 * @return array{result: Result, token: string|null, grant: ReportBinding|null}
	 */
	private function refresh( string $service, ?ReportBinding $expected ): array {
		$state = $this->state( $service );
		$now   = $this->context->now();

		if ( null === $state['paired'] ) {
			return $this->none( $state['result'] );
		}

		// The rows are read again under the lock: a refresh is made only for the authorization that was asked for, never for the one that happens to be connected now.
		$refusal = self::refusal( $state['grant'], $expected );

		if ( null !== $refusal ) {
			return $this->none( $refusal );
		}

		if ( $this->valid( $state['paired'] ) ) {
			return $this->given( $state['paired']['access'], $state['grant'] );
		}

		$client_id = $state['config']->client_id();
		$secret    = $state['secrets']->client_secret();

		if ( '' === $client_id || '' === $secret ) {
			return $this->none( new Result( Result::NOT_CONFIGURED ) );
		}

		$answer = $this->client->refresh( $client_id, $secret, $state['paired']['refresh'] );
		$grant  = $answer['grant'];

		if ( null === $grant ) {
			if ( Result::AUTH === $answer['result']->code ) {
				$this->mark_reauthorize( $service, $state['paired']['authorization'] );
			}

			return $this->none( $answer['result'] );
		}

		$stored = $state['secrets']->with_token( $service, $grant->refresh ?? $state['paired']['refresh'], $grant->access, $now + $grant->expires_in, $state['paired']['authorization'] );

		// The token is good for this call whether or not it could be stored; the next call refreshes again if it was not.
		$this->vault->save( $stored, $state['vault'] );

		// The identity answered is that of the refresh token that was used, which is the one the rows held when they were read: not a second reading made after the request to Google.
		return $this->given( $grant->access, $state['grant'] );
	}

	/**
	 * What is stored now for a service, checked from the module switch to the pairing of the two rows.
	 *
	 * @param string $service The service id.
	 * @return array{result: Result, paired: array{refresh: string, access: string, expires: int, authorization: string}|null, config: Config, secrets: Secrets, vault: array{state: string, secrets: Secrets|null, raw: string|null, rev: int}, grant: ReportBinding|null}
	 */
	private function state( string $service ): array {
		$fail = static fn ( Result $result ): array => array(
			'result'  => $result,
			'paired'  => null,
			'config'  => Config::empty(),
			'secrets' => Secrets::empty(),
			'vault'   => array(
				'state'   => '',
				'secrets' => null,
				'raw'     => null,
				'rev'     => 0,
			),
			'grant'   => null,
		);

		if ( ! Service::is_known( $service ) ) {
			return $fail( new Result( Result::INVALID, 'service' ) );
		}

		if ( ! $this->prefs->enabled() ) {
			return $fail( new Result( Result::DISABLED ) );
		}

		$stored = $this->config->fresh();
		$config = $stored['config'];

		if ( null === $config ) {
			return $fail( new Result( Result::BLOCKED ) );
		}

		$slot = $config->service( $service );

		if ( null === $slot ) {
			return $fail( new Result( Result::NOT_CONNECTED ) );
		}

		if ( Config::CONNECTED !== $slot['status'] ) {
			return $fail( new Result( Result::AUTH ) );
		}

		$vault   = $this->vault->read();
		$secrets = $vault['secrets'];

		if ( Vault::OPEN !== $vault['state'] || null === $secrets ) {
			return $fail( new Result( Result::LOCKED, $vault['state'] ) );
		}

		// A client secret is used only with the client ID it was saved with: a save that reached only one of the two rows fails closed.
		if ( ! $config->has_client() || $secrets->client_id() !== $config->client_id() || ! $secrets->has_client_secret() ) {
			return $fail( new Result( Result::NOT_CONFIGURED ) );
		}

		$token = $secrets->token( $service );

		if ( null === $token || $token['authorization'] !== $slot['authorization'] ) {
			return $fail( new Result( Result::BLOCKED, 'mismatch' ) );
		}

		$property = $config->property( $service );

		// "grant" is the identity of the connection that was just read and paired, from the same reading: the site, the client, the authorization, the scope and the property.
		return array(
			'result'  => new Result( Result::OK ),
			'paired'  => $token,
			'config'  => $config,
			'secrets' => $secrets,
			'vault'   => $vault,
			'grant'   => ReportBinding::of( $service, $this->context->site(), $slot['authorization'], $config->client_id(), $slot['scope'], null === $property ? '' : $property['id'] ),
		);
	}

	/**
	 * Why the connection that was read is not the one the caller decided on, null when it is (or when the caller decided on none). The property is compared only when the caller's
	 * identity names one.
	 *
	 * @param ReportBinding|null $grant    The identity of the connection that was read, null when it cannot be made.
	 * @param ReportBinding|null $expected The identity the caller decided on, null for the connection as it is now.
	 */
	private static function refusal( ?ReportBinding $grant, ?ReportBinding $expected ): ?Result {
		if ( null === $expected ) {
			return null;
		}

		if ( null === $grant ) {
			return new Result( Result::BLOCKED, 'binding' );
		}

		return ( '' === $expected->property ? $grant->same_grant( $expected ) : $grant->same_target( $expected ) ) ? null : new Result( Result::STALE, 'binding' );
	}

	/**
	 * Whether a stored access token is still good for more than the skew.
	 *
	 * @param array{refresh: string, access: string, expires: int, authorization: string} $token The stored tokens.
	 */
	private function valid( array $token ): bool {
		return '' !== $token['access'] && $token['expires'] > $this->context->now() + self::SKEW;
	}

	/**
	 * Marks a service as needing a new consent, only while it is still the authorization the refresh used.
	 *
	 * @param string $service       The service id.
	 * @param string $authorization The authorization the failed refresh belonged to.
	 */
	private function mark_reauthorize( string $service, string $authorization ): void {
		$this->config->update(
			static function ( Config $config ) use ( $service, $authorization ): Config|string {
				$slot = $config->service( $service );

				if ( null === $slot || $slot['authorization'] !== $authorization ) {
					return Result::STALE;
				}

				return $config->with_service( $service, Config::slot( Config::REAUTHORIZE, $slot['authorization'], $slot['scope'], $slot['connected_at'], $slot['property'], $slot['candidates'], $slot['listed_at'] ) );
			}
		);
	}

	/**
	 * A token.
	 *
	 * @param string             $token The access token.
	 * @param ReportBinding|null $grant The identity of the grant it belongs to.
	 * @return array{result: Result, token: string|null, grant: ReportBinding|null}
	 */
	private function given( #[\SensitiveParameter] string $token, ?ReportBinding $grant ): array {
		return array(
			'result' => new Result( Result::OK ),
			'token'  => $token,
			'grant'  => $grant,
		);
	}

	/**
	 * No token.
	 *
	 * @param Result $result Why.
	 * @return array{result: Result, token: null, grant: null}
	 */
	private function none( Result $result ): array {
		return array(
			'result' => $result,
			'token'  => null,
			'grant'  => null,
		);
	}
}
