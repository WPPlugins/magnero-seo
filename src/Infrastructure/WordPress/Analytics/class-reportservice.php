<?php
/**
 * The reports of Search Console and Analytics 4, from the API or from the last stored answer.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analytics;

use Closure;
use MagneroSEO\Domain\Analytics\Ga4Query;
use MagneroSEO\Domain\Analytics\Outcome;
use MagneroSEO\Domain\Analytics\Reports;
use MagneroSEO\Domain\Analytics\SearchQuery;
use MagneroSEO\Domain\Analytics\Table;
use MagneroSEO\Domain\Connections\Config;
use MagneroSEO\Domain\Connections\ReportBinding;
use MagneroSEO\Domain\Connections\Result;
use MagneroSEO\Domain\Connections\Service;
use MagneroSEO\Infrastructure\WordPress\Connections\AccessTokens;
use MagneroSEO\Infrastructure\WordPress\Connections\ConfigStore;
use MagneroSEO\Infrastructure\WordPress\Connections\Context;
use MagneroSEO\Infrastructure\WordPress\Connections\GoogleClient;
use MagneroSEO\Infrastructure\WordPress\Connections\PrefsStore;

/**
 * Report data for one connected service. It authorizes its caller itself (an injected closure; manage_options when none is given, so a delegated
 * "reports" permission can be handed in without reaching any secret or setting), needs the module to be on, and only ever asks for the property
 * that was chosen under the current authorization (the connection's own property, never a property named by the caller). A report is one bounded
 * call of the API; its table is stored under a key of the site, the service, the authorization, the property and the selection.
 *
 * - run(): the stored table is returned while it is fresh and nothing was forced; otherwise the API is asked. When the API cannot be asked or
 *   does not answer (the authorization has expired, the quota is used up, the account may not read it, the service is down, the answer is not
 *   readable), the older stored table is returned marked as stale together with the reason, or only the reason when there is none. Nothing is
 *   invented and nothing but a valid table is stored. A call that goes on to the token step (everything but a refusal before it and the answer of a fresh stored copy) says so in its
 *   Outcome (attempted: the logical operation handed to the token and fetch services, not the proof of a request), and what became of the table in the stored reports (cache_write:
 *   stored, not stored although the table is valid and answered, or nothing written). Nothing here counts requests or knows whether a token was refreshed.
 * - search_stored() and ga4_stored(): the stored copy of exactly this selection of the connected authorization and property, and nothing else. They never ask the token service, never
 *   fetch, never write or delete a stored report, never fall back to the newest report of another selection or to another account, and answer a stale copy as stale and a missing one as
 *   Result::NOT_FOUND. The target, the key, the scope check of the entry and the recheck (changed()) are the very ones of run().
 *
 * A report is bound, from the one reading of the configuration that gives its target, to an IDENTITY (ReportBinding: the service, the site, the client, the authorization, the scope and
 * the property) for its whole course, and that identity is checked, not assumed, at every boundary that this class owns:
 *
 *  1. the token is asked for by that identity (AccessTokens::token_for()): the connection the token comes from has to be the same one, and a refresh is made for that authorization or
 *     not at all; a token of another connection is never used, and "the newest" is never a fallback. The identity of the grant comes back with the token and is compared again;
 *  2. before the request to Google leaves, the target is read again (the right of the caller, the module, the connection, the authorization, the property) and has to be the same
 *     identity (the token may have needed a refresh, which is a request of its own and takes time);
 *  3. when the answer is back, before anything is stored or returned (the table, and also the older table of a failure), the target is read again and has to be the same identity: a caller
 *     who lost the right, a module that was switched off, a connection that was removed or made again, another account, another property each end the report with their own reason
 *     (FORBIDDEN, DISABLED, NOT_CONNECTED, AUTH) or STALE, and no table, never a stale-looking success;
 *  4. the table is stored, and the target is read once more before the answer is returned.
 * The stored entries are used the same way: an entry is taken for the current one only when its service, authorization and property are the target's, and the entry that is
 * about to be returned without any request (a fresh table of run(), the answer of stored()) is returned only after the cache has been read, the clock asked and the target read again
 * (changed()), so a table of another namespace is not returned because the target changed during the reads that led to it.
 *
 * What this does not and cannot do, stated: the request to Google that has already left cannot be called back, and what Google answers to it is outside of this class (a change of the
 * account's rights at Google, an answer that was computed for the token of the moment); the checks above are a reading before a step and a step, never one atomic action, so a change that
 * lands between a check and the next step is seen by the next boundary and not before (and a write to the stored reports that a change overtakes remains stored under the namespace of
 * its own authorization and property). That namespace is not reachable once it is not the current one: a lookup, the newest stored report and the stale fallback all name the
 * authorization and the property of the target now, and the entries of another authorization are neither listed, returned nor refreshed. They are not deleted by this class (there is no
 * wildcard delete, and the cache has none for it): they leave with the purge of the service that a disconnect makes, with the purge of all entries, or when twelve newer entries push them
 * out. No token, no refresh token, no client secret and no client ID is part of an identity, a key, an entry or an answer.
 * - stored(): never asks anybody anything: the stored table of the connected authorization and property, for a page view.
 * - status(): what the screen may say about each service without any secret: off, not connected, must connect again, no property, or ready.
 *
 * This is the direct implementation of the Reports port (the consumers type against the port; the composition still builds this class by default). It never answers a pending report: it fetches
 * in the course of the call, so its answer is a table or a failure.
 */
final class ReportService implements Reports {

	/**
	 * The module is off (the same word as Reports::OFF; kept for direct callers).
	 */
	public const OFF = Reports::OFF;

	/**
	 * The service is not connected (the same word as Reports::NOT_CONNECTED; kept for direct callers).
	 */
	public const NOT_CONNECTED = Reports::NOT_CONNECTED;

	/**
	 * The authorization has to be given again (the same word as Reports::REAUTHORIZE; kept for direct callers).
	 */
	public const REAUTHORIZE = Reports::REAUTHORIZE;

	/**
	 * Connected, but no property is chosen (the same word as Reports::NO_PROPERTY; kept for direct callers).
	 */
	public const NO_PROPERTY = Reports::NO_PROPERTY;

	/**
	 * Connected with a property: a report can be run (the same word as Reports::READY; kept for direct callers).
	 */
	public const READY = Reports::READY;

	/**
	 * Creates the service.
	 *
	 * @param ConfigStore  $config    The stored configuration.
	 * @param PrefsStore   $prefs     The switch of the module.
	 * @param AccessTokens $tokens    The access tokens.
	 * @param GoogleClient $client    The calls to Google.
	 * @param ReportCache  $cache     The stored reports.
	 * @param Context      $context   The request facts.
	 * @param Closure|null $authorize Returns whether the caller may read reports; manage_options when none is given.
	 */
	public function __construct(
		private readonly ConfigStore $config,
		private readonly PrefsStore $prefs,
		private readonly AccessTokens $tokens,
		private readonly GoogleClient $client,
		private readonly ReportCache $cache,
		private readonly Context $context,
		private readonly ?Closure $authorize = null,
	) {
	}

	/**
	 * Whether the caller may read reports.
	 */
	public function allowed(): bool {
		return null === $this->authorize ? current_user_can( 'manage_options' ) : true === ( $this->authorize )();
	}

	/**
	 * What may be said about each service, without any secret; null when the caller may not read reports.
	 *
	 * @return array<string, array{state: string, property: string, connected_at: int}>|null
	 */
	public function status(): ?array {
		if ( ! $this->allowed() ) {
			return null;
		}

		$config = $this->config->cached()['config'];
		$out    = array();

		foreach ( Service::ids() as $service ) {
			$slot  = null === $config ? null : $config->service( $service );
			$state = match ( true ) {
				! $this->prefs->enabled() => self::OFF,
				null === $slot => self::NOT_CONNECTED,
				Config::CONNECTED !== $slot['status'] => self::REAUTHORIZE,
				null === $config->property( $service ) => self::NO_PROPERTY,
				default => self::READY,
			};

			$out[ $service ] = array(
				'state'        => $state,
				'property'     => null === $config ? '' : ( $config->property( $service )['label'] ?? '' ),
				'connected_at' => $slot['connected_at'] ?? 0,
			);
		}

		return $out;
	}

	/**
	 * Runs a Search Console query.
	 *
	 * @param SearchQuery $query   The query.
	 * @param bool        $refresh Whether to ask the API even when the stored table is fresh.
	 */
	public function search( SearchQuery $query, bool $refresh = false ): Outcome {
		return $this->run(
			Service::SEARCH_CONSOLE,
			$query->to_array(),
			$refresh,
			fn ( string $access, string $property ): array => $this->client->search_report( $access, $property, $query )
		);
	}

	/**
	 * Runs an Analytics 4 report.
	 *
	 * @param Ga4Query $query   The query.
	 * @param bool     $refresh Whether to ask the API even when the stored table is fresh.
	 */
	public function ga4( Ga4Query $query, bool $refresh = false ): Outcome {
		return $this->run(
			Service::GA4,
			$query->to_array(),
			$refresh,
			fn ( string $access, string $property ): array => $this->client->ga4_report( $access, $property, $query )
		);
	}

	/**
	 * The stored copy of a Search Console query, and nothing else: no token, no request, no write. See lookup().
	 *
	 * @param SearchQuery $query The query.
	 */
	public function search_stored( SearchQuery $query ): Outcome {
		return $this->lookup( Service::SEARCH_CONSOLE, $query->to_array() );
	}

	/**
	 * The stored copy of an Analytics 4 query, and nothing else: no token, no request, no write. See lookup().
	 *
	 * @param Ga4Query $query The query.
	 */
	public function ga4_stored( Ga4Query $query ): Outcome {
		return $this->lookup( Service::GA4, $query->to_array() );
	}

	/**
	 * The stored report of a service for the connected authorization and property: the one with this key, or the newest. Nothing is fetched. The entry is returned only
	 * while it belongs to the target and the target is still the one it was looked up under: the cache is read (a read of an option, which filters and drop-ins can hook) and the clock is
	 * asked first, and only then are the rights of the caller, the module and the target read again (changed()); a caller who lost the right, a module that was switched off, a
	 * connection that was removed or made again or another property in the meantime gives null, never the table of the namespace that is not current. The nullable answer is the
	 * contract of this method: every reason that no stored report may be shown is the same null. Nothing is written or deleted here, and the recheck is a step after a step, not one atomic action.
	 *
	 * @param string      $service The service id.
	 * @param string|null $key     The key of an entry, null for the newest.
	 * @return array{key: string, outcome: Outcome}|null
	 */
	public function stored( string $service, ?string $key = null ): ?array {
		$target = $this->target( $service );

		if ( ! is_array( $target ) ) {
			return null;
		}

		if ( null === $key ) {
			$entry = $this->cache->latest( $service, $target['authorization'], $target['property'] );
			$key   = null === $entry ? '' : $entry['key'];
		} else {
			$entry = $this->cache->get( $key );
		}

		if ( null === $entry || $entry['service'] !== $service || $entry['authorization'] !== $target['authorization'] || $entry['property'] !== $target['property'] ) {
			return null;
		}

		// The clock is asked before the last look at the target, so that nothing that can be hooked stands between that look and the answer.
		$stale = $this->context->now() - $entry['at'] >= Service::ttl( $service );

		if ( null !== $this->changed( $service, $target['binding'] ) ) {
			return null;
		}

		return array(
			'key'     => $key,
			'outcome' => new Outcome( $entry['table'], $entry['at'], true, $stale, '', $entry['query'], $key ),
		);
	}

	/**
	 * The authorization and the property a report may be asked for, or the reason there is none, from ONE reading of the configuration: with them the identity (the site, the
	 * client, the authorization, the scope and the property) that the report is bound to for the rest of its course.
	 *
	 * @param string $service The service id.
	 * @return array{authorization: string, property: string, binding: ReportBinding}|Result
	 */
	private function target( string $service ): array|Result {
		if ( ! $this->allowed() ) {
			return new Result( Result::FORBIDDEN );
		}

		if ( ! Service::is_known( $service ) ) {
			return new Result( Result::INVALID, 'service' );
		}

		if ( ! $this->prefs->enabled() ) {
			return new Result( Result::DISABLED );
		}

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

		$property = $config->property( $service );

		if ( null === $property ) {
			return new Result( Result::NOT_CONNECTED, 'property' );
		}

		// A connection whose identity cannot be made (a client or a scope of another shape than a saved connection has) is not one a report is asked under.
		$binding = ReportBinding::of( $service, $this->context->site(), $slot['authorization'], $config->client_id(), $slot['scope'], $property['id'] );

		return null === $binding ? new Result( Result::BLOCKED, 'binding' ) : array(
			'authorization' => $slot['authorization'],
			'property'      => $property['id'],
			'binding'       => $binding,
		);
	}

	/**
	 * Why the report may no longer be published or returned: the target of the service is read again, through the same checks as at the start (the rights of the caller, the module,
	 * the connection, the authorization, the property), and has to be the very identity the report was bound to. A target that cannot be had any more answers with its own reason
	 * (FORBIDDEN, DISABLED, NOT_CONNECTED, AUTH, BLOCKED), and one that is another connection, authorization, client, site, scope or property answers STALE; null when it is the same.
	 *
	 * @param string        $service The service id.
	 * @param ReportBinding $bound   The identity the report was bound to.
	 */
	private function changed( string $service, ReportBinding $bound ): ?Result {
		$now = $this->target( $service );

		if ( $now instanceof Result ) {
			return $now;
		}

		return $now['binding']->same_target( $bound ) ? null : new Result( Result::STALE, 'target' );
	}

	/**
	 * The stored entry, only when it belongs to the target now: the same service, authorization and property (the key says so already; the entry says it again, and an entry of
	 * another namespace is never taken for the current one, whatever its key).
	 *
	 * @param array<string, mixed>|null $entry   The entry, null for none.
	 * @param string                    $service The service id.
	 * @param array<string, mixed>      $target  The target.
	 * @return array<string, mixed>|null
	 *
	 * @phpstan-param array{service: string, authorization: string, property: string, at: int, query: array<string, mixed>, table: Table}|null $entry
	 * @phpstan-param array{authorization: string, property: string, binding: ReportBinding} $target
	 * @phpstan-return array{service: string, authorization: string, property: string, at: int, query: array<string, mixed>, table: Table}|null
	 */
	private static function scoped( ?array $entry, string $service, array $target ): ?array {
		return null !== $entry && $entry['service'] === $service && $entry['authorization'] === $target['authorization'] && $entry['property'] === $target['property'] ? $entry : null;
	}

	/**
	 * The course of a stored copy: the same target (one reading of the configuration, the identity the answer is bound to), the same key of the very selection and the same scope check of
	 * the entry as run() has, and none of its steps that reach out. It never asks the token service (so no refresh and no write of the secret store), never fetches, never writes or deletes
	 * a stored report, and never takes another entry for the one asked: the entry has to be the one under the key of this selection and of the authorization and the property of the target
	 * now, however new another entry is. The cache is read and the clock is asked first (both can be hooked), the age is judged with that reading of the clock, and only then are the
	 * rights of the caller, the module and the target read again (changed()), exactly as stored() does, so what is answered is the copy of the target that is still the current one. A copy
	 * that is older than the service keeps a report fresh is answered as stale, not refused and not refreshed. A missing copy answers Result::NOT_FOUND (after the same recheck); any other
	 * reason there is no answer is the reason of the target. Nothing is attempted: the answer never says that a token or a fetch step was handed to a service. A step after a step, not one
	 * atomic action.
	 *
	 * @param string               $service The service id.
	 * @param array<string, mixed> $query   The selection (the to_array() of the query).
	 */
	private function lookup( string $service, array $query ): Outcome {
		$target = $this->target( $service );

		if ( $target instanceof Result ) {
			return Outcome::failed( $target->code );
		}

		$bound = $target['binding'];
		$key   = ReportCache::key( $this->context->site(), $service, $target['authorization'], $target['property'], $query );
		$entry = self::scoped( $this->cache->get( $key ), $service, $target );
		$now   = $this->context->now();
		$stale = null !== $entry && $now - $entry['at'] >= Service::ttl( $service );
		$gone  = $this->changed( $service, $bound );

		if ( null !== $gone ) {
			return Outcome::failed( $gone->code );
		}

		if ( null === $entry ) {
			return Outcome::failed( Result::NOT_FOUND );
		}

		return new Outcome( $entry['table'], $entry['at'], true, $stale, '', $query, $key, false, Outcome::CACHE_NONE, $now );
	}

	/**
	 * The common course of a report. From the moment the token service is asked the call counts as attempted in whatever it ends with (see Outcome); before that (a refusal of the target, the
	 * answer of a fresh stored copy) it does not.
	 *
	 * @param string                                                            $service The service id.
	 * @param array<string, mixed>                                              $query   The selection.
	 * @param bool                                                              $refresh Whether to ask the API even when the stored table is fresh.
	 * @param Closure(string, string): array{result: Result, table: Table|null} $fetch   Asks the API for the table: takes the access token and the property.
	 */
	private function run( string $service, array $query, bool $refresh, Closure $fetch ): Outcome {
		$target = $this->target( $service );

		if ( $target instanceof Result ) {
			return Outcome::failed( $target->code );
		}

		$bound = $target['binding'];
		$key   = ReportCache::key( $this->context->site(), $service, $target['authorization'], $target['property'], $query );
		$entry = self::scoped( $this->cache->get( $key ), $service, $target );
		$now   = $this->context->now();

		if ( null !== $entry && ! $refresh && $now - $entry['at'] < Service::ttl( $service ) ) {
			// The cache was read and the clock asked above (both can be hooked): the rights of the caller, the module and the target are read again before the fresh table is returned.
			// A target that changed meanwhile answers with its reason and no table, never with the table of the namespace that is not current. A step after a step, not one atomic action.
			$gone = $this->changed( $service, $bound );

			return null === $gone ? new Outcome( $entry['table'], $entry['at'], true, false, '', $query, $key, false, Outcome::CACHE_NONE, $now ) : Outcome::failed( $gone->code );
		}

		// The token of the connection the report was bound to, and of no other: the identity goes in, and the identity of the grant the token belongs to comes back. From here on every
		// outcome says that the token service was asked (attempted): a refusal of it, a refresh that failed, a request that failed and a target that changed while the call was out all
		// count, and that is all it says (the token service may have refused before any refresh or request).
		$token  = $this->tokens->token_for( $bound );
		$answer = array(
			'result' => $token['result'],
			'table'  => null,
		);

		if ( null !== $token['token'] ) {
			// A grant that is not the one that was asked for is refused even though the door should have refused it already: no token of another connection is ever used.
			$gone = null !== $token['grant'] && $token['grant']->same_target( $bound ) ? $this->changed( $service, $bound ) : new Result( Result::STALE, 'binding' );

			// The last boundary before the request leaves: the caller still has the right, the module is still on, and the connection, the authorization and the property are still
			// the ones the report was asked under (the token may have taken a refresh, which is a request of its own). A request that has left cannot be called back; from here on it
			// is only what is done with its answer that is decided locally.
			$answer = null === $gone ? $fetch( $token['token'], $target['property'] ) : array(
				'result' => $gone,
				'table'  => null,
			);
		}

		// Nothing was fetched: the older table is returned (marked stale, with the reason) only while the target is still the one it was stored for. A table of a connection that is
		// gone, of another account or property, or of a caller who no longer has the right, is never returned in place of a failure.
		if ( null === $answer['table'] ) {
			if ( null === $entry ) {
				return Outcome::failed( $answer['result']->code, true );
			}

			$gone = $this->changed( $service, $bound );

			return null === $gone ? new Outcome( $entry['table'], $entry['at'], true, true, $answer['result']->code, $query, $key, true, Outcome::CACHE_NONE, $now ) : Outcome::failed( $gone->code, true );
		}

		// The answer is local from here: it is stored and returned only while the right, the module and the target are still the ones the report was asked under.
		$gone = $this->changed( $service, $bound );

		if ( null !== $gone ) {
			return Outcome::failed( $gone->code, true );
		}

		$kept  = $this->cache->put( $key, $service, $target['authorization'], $target['property'], $query, $answer['table'], $now );
		$cache = $kept ? Outcome::CACHE_STORED : Outcome::CACHE_NOT_STORED;

		// The target is read again once the entry is written: a check before a write and a write are two steps, not one, and nothing here makes them atomic. A target that changed in
		// between is not answered with the table (the entry that was just stored stays under its own namespace, which is not current any more and is not reachable: see the class comment).
		// A valid table whose write did not succeed is still answered, and says so (cache_write), and is never labelled as stored.
		$gone = $this->changed( $service, $bound );

		return null === $gone ? new Outcome( $answer['table'], $now, false, false, '', $query, $kept ? $key : '', true, $cache, $now ) : Outcome::failed( $gone->code, true, $cache );
	}
}
