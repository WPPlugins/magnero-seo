<?php
/**
 * The report port over the central Google broker.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

use Closure;
use MagneroSEO\Domain\Analytics\Ga4Query;
use MagneroSEO\Domain\Analytics\Outcome;
use MagneroSEO\Domain\Analytics\Reports;
use MagneroSEO\Domain\Analytics\SearchQuery;
use MagneroSEO\Domain\Analytics\Table;
use MagneroSEO\Domain\Connections\Result;
use MagneroSEO\Domain\Connections\Service;
use Throwable;

/**
 * The Domain Analytics Reports port over the broker pieces that already exist: the BrokerAuthority (the local installation frame), the BrokerClient (one signed report call), the BrokerStore (explicit backend, epoch, revision and the saved
 * pin) and the BrokerReportCache (derived tables of exactly one scope), plus three injected facts the caller owns: the current report right, whether the module is on, and the clock. The constructor only keeps them: it reads no row, asks no
 * clock and sends nothing. The right and the module default to CLOSED (null answers no), and a closure that throws or answers anything but true is no. The right to read reports is not the right to manage the backend or the pin, and nothing here
 * can change either: no status synchronization, no pin write, no backend selection, no repair, no token, no queue, no cron, no sleep, no polling and no direct-backend fallback.
 *
 * Scope. A report is made only for the explicit "central" backend of a readable store whose saved pin is exactly the local installation frame (BrokerStore::scope()): backend direct, a missing pin, another frame, a damaged, newer or unreadable
 * row, a mapping that is not usable and a provider without one are refusals with a fixed Result code, never a fallback to direct and never a guess. The snapshot (the full BrokerBinding with the epoch, the revision and the pin revision) is taken
 * once at the start of an operation and must still be the stored one (BrokerStore::holds(), read from the row itself, with a local installation derived fresh) at every boundary: after the cache read and the clock, immediately before the
 * request leaves, after the reply returns, after the clock is read again following the reply (before pending, a failure, a stale table or a fresh one is answered), after the cache write and before a table is published. The right and the module are asked again at each of those boundaries too. A scope, right, module or installation that changed is a refusal
 * (STALE, FORBIDDEN, DISABLED, NOT_CONNECTED) and no table of any kind is returned for it, a stale fallback included. The check and the action it guards are two steps, not one atomic action: a request that has left cannot be called back, and
 * a change between the last check and a return is not seen.
 *
 * Fetch. search() and ga4() are the only calls that may start one: the typed query goes into a BrokerReportRequest unchanged (dates, dimensions in order, metrics in order, the filter with its own members, row limit and page; the local service
 * search_console is the provider "gsc", ga4 is "ga4"; Search Console sends no metrics). Exactly one BrokerClient::report() call is made per call of the port, handed the binding of the scope, and never a second one for a pending, stale or failed answer.
 * A fresh stored table of exactly this scope and query answers without a call unless $refresh is set; $refresh bypasses only that local table (the API has no force flag and none is invented, and the broker may answer from its own cache).
 * "attempted" is true from the moment the call is handed to the client and says no more than that. A pending answer is Outcome::pending(): no table, no fetched time, no key, no cache write, and no waiting; retrying is a new explicit call. A ready or
 * stale answer is checked again here (kind, provenance against the binding, the echo against the request), converted by BrokerReportConversion (all or nothing, nothing cut or defaulted), stored under its scope with the provider's own fetched_at and
 * fresh_until, and answered with them; "stale" is the broker's stale state or a freshness time that is already past by the clock read after the call. The cache write is reported as it was (stored or not_stored); a refused write never loses the table.
 *
 * Failure. Broker transport results and failure codes map to Result codes by two closed tables (reply_code(), failure_code()); no message, body or header is ever returned. Only a transient failure (UNAVAILABLE, BUSY, QUOTA: the broker or the
 * network could not answer, it is busy or it is rate limited) may be answered with the older table of the SAME scope and query, marked cached, stale and carrying the reason, and only after the boundary checks above passed again. A refusal,
 * an identity change, a provenance or query mismatch, a malformed reply, a rejected request, a denied or reconnect-needing answer and a conversion refusal never fall back to a table.
 *
 * Stored reads. search_stored(), ga4_stored(), stored() and status() are local reads: the options cache, the local installation frame and the clock; never the signed status call, a token, a request, a queue, a write or a repair, and they never answer
 * PENDING. stored( service, key ) takes the entry of exactly that key, or the newest of exactly this scope (BrokerReportCache::find()); another scope, another query or another namespace is never read. status() reports the LOCAL saved snapshot (the last
 * explicit synchronization), which is no proof that the account, a mapping or a property is current at the broker; connected_at is 0 because the snapshot states no connection time. status() is checked again from the row immediately before it is published (right, module, local installation frame, stored backend, epoch,
 * revision and pin revision): a state that changed or cannot be read answers null, never a stale ready or property.
 *
 * Nothing here is wired and nothing has been run.
 */
final class BrokerReports implements Reports {

	/**
	 * The failures that may be answered with an older table of the same scope.
	 */
	private const STALE_OK = array( Result::UNAVAILABLE, Result::BUSY, Result::QUOTA );

	/**
	 * Creates the port; reads, asks and sends nothing.
	 *
	 * @param BrokerAuthority   $authority The local installation frame (no network).
	 * @param BrokerClient      $client    The fixed signed transport.
	 * @param BrokerStore       $store     The explicit backend and the saved pin.
	 * @param BrokerReportCache $cache     The derived tables.
	 * @param Closure|null      $permit    Whether the caller may read reports now; none is closed.
	 * @param Closure|null      $module    Whether the connections module is on now; none is closed.
	 * @param Closure|null      $clock     Unix seconds now; the system clock when none is given.
	 */
	public function __construct(
		private readonly BrokerAuthority $authority,
		private readonly BrokerClient $client,
		private readonly BrokerStore $store,
		private readonly BrokerReportCache $cache,
		private readonly ?Closure $permit = null,
		private readonly ?Closure $module = null,
		private readonly ?Closure $clock = null,
	) {
	}

	/**
	 * Whether the caller may read reports now. It asks the injected closure, which reads the live role state, each time: a later question after an outside call can have another answer, so this is impure and
	 * the repeated checks around the callbacks of the broker are real checks.
	 *
	 * @phpstan-impure
	 */
	public function allowed(): bool {
		return self::yes( $this->permit );
	}

	/**
	 * What may be said about each service from the LOCAL saved snapshot, without any secret; null when the caller may not read reports. No request, token or write.
	 *
	 * @return array<string, array{state: string, property: string, connected_at: int}>|null
	 */
	public function status(): ?array {
		if ( ! $this->allowed() ) {
			return null;
		}

		$on    = self::yes( $this->module );
		$local = $on ? $this->authority->installation() : null;
		$state = null === $local ? null : $this->store->state();
		$pin   = null !== $state && ( BrokerStore::DEFAULT === $state['status'] || BrokerStore::PRESENT === $state['status'] ) && BrokerStore::CENTRAL === $state['backend'] ? $state['pin'] : null;
		$out   = array();

		foreach ( Service::ids() as $service ) {
			$provider = BrokerProvider::from_service( $service );
			$read     = null === $provider ? array( self::NOT_CONNECTED, '' ) : self::reading( $pin, $local, $provider );

			$out[ $service ] = array(
				'state'        => $on ? $read[0] : self::OFF,
				'property'     => $on ? $read[1] : '',
				'connected_at' => 0,
			);
		}

		// The module, authority and store callbacks above can change what they answered: the snapshot is checked once more, from the row, right before it is published.
		return $this->status_holds( $on, $local, $state ) ? $out : null;
	}

	/**
	 * Whether what status() read is still the current state, immediately before it is published: the right is still held, the module is still as it was, the local installation frame is still the same (or still none) and the stored
	 * backend, epoch, revision and pin revision, read from the row itself, are still the ones the answer was made from. Anything else, an unreadable store included, is no (status() then answers null; it never publishes a state or a
	 * property it cannot vouch for). Local reads only: no request, token, queue or write. The check and the return are two steps, not one atomic action.
	 *
	 * @param bool                      $on    Whether the module was on.
	 * @param BrokerInstallation|null   $local The local installation frame that was read, if any.
	 * @param array<string, mixed>|null $state The store state that was read, if any.
	 * @phpstan-param array{status: string, backend: string|null, epoch: string|null, revision: int, pin: BrokerPin|null}|null $state
	 */
	private function status_holds( bool $on, ?BrokerInstallation $local, ?array $state ): bool {
		if ( ! $this->allowed() || self::yes( $this->module ) !== $on ) {
			return false;
		}

		if ( ! $on ) {
			return true;
		}

		$now = $this->authority->installation();

		if ( null === $local || null === $state ) {
			return null === $now;
		}

		$fresh = $this->store->state( true );
		$same  = null !== $now && $local->same_as( $now )
			&& $fresh['status'] === $state['status']
			&& $fresh['backend'] === $state['backend']
			&& $fresh['epoch'] === $state['epoch']
			&& $fresh['revision'] === $state['revision']
			&& ( $fresh['pin']?->revision === $state['pin']?->revision );

		return $same && ( BrokerStore::DEFAULT === $fresh['status'] || BrokerStore::PRESENT === $fresh['status'] ) && $this->allowed();
	}

	/**
	 * Runs a Search Console query through the broker.
	 *
	 * @param SearchQuery $query   The query.
	 * @param bool        $refresh Whether to bypass the fresh local table.
	 */
	public function search( SearchQuery $query, bool $refresh = false ): Outcome {
		$request = BrokerReportRequest::of( BrokerProvider::GSC, $query->start, $query->end, $query->dimensions, array(), $query->filter, $query->limit, $query->page );

		return $this->run( BrokerProvider::GSC, $query->to_array(), $request, $refresh );
	}

	/**
	 * Runs an Analytics 4 report through the broker.
	 *
	 * @param Ga4Query $query   The query.
	 * @param bool     $refresh Whether to bypass the fresh local table.
	 */
	public function ga4( Ga4Query $query, bool $refresh = false ): Outcome {
		$request = BrokerReportRequest::of( BrokerProvider::GA4, $query->start, $query->end, $query->dimensions, $query->metrics, $query->filter, $query->limit, $query->page );

		return $this->run( BrokerProvider::GA4, $query->to_array(), $request, $refresh );
	}

	/**
	 * The stored copy of a Search Console query of the current scope, and nothing else.
	 *
	 * @param SearchQuery $query The query.
	 */
	public function search_stored( SearchQuery $query ): Outcome {
		return $this->lookup( BrokerProvider::GSC, $query->to_array() );
	}

	/**
	 * The stored copy of an Analytics 4 query of the current scope, and nothing else.
	 *
	 * @param Ga4Query $query The query.
	 */
	public function ga4_stored( Ga4Query $query ): Outcome {
		return $this->lookup( BrokerProvider::GA4, $query->to_array() );
	}

	/**
	 * The stored report of a service for the current scope: the entry with this key, or the newest. Null for every reason that none may be shown.
	 *
	 * @param string      $service The service id.
	 * @param string|null $key     The key of an entry, null for the newest.
	 * @return array{key: string, outcome: Outcome}|null
	 */
	public function stored( string $service, ?string $key = null ): ?array {
		$provider = Service::is_known( $service ) ? BrokerProvider::from_service( $service ) : null;
		$target   = null === $provider ? null : $this->target( $provider, false );

		if ( ! is_array( $target ) ) {
			return null;
		}

		$scope = $target['scope'];
		$entry = $this->cache->find( $scope, $key );
		$now   = $this->now();

		if ( null === $entry || null === $now || null !== $this->changed( $scope ) ) {
			return null;
		}

		return array(
			'key'     => $entry['key'],
			'outcome' => new Outcome( $entry['table'], $entry['fetched_at'], true, $now >= $entry['fresh_until'], '', $entry['query'], $entry['key'], false, Outcome::CACHE_NONE, $now ),
		);
	}

	/**
	 * The stored-only answer for one query: the exact entry of the scope, judged by the clock, after the boundary checks. A missing entry is NOT_FOUND.
	 *
	 * @param string               $provider The provider.
	 * @param array<string, mixed> $query    The to_array() of the typed query.
	 */
	private function lookup( string $provider, array $query ): Outcome {
		$target = $this->target( $provider, false );

		if ( is_string( $target ) ) {
			return Outcome::failed( $target );
		}

		$scope = $target['scope'];
		$key   = BrokerReportCache::key( $scope, $query );
		$entry = null === $key ? null : $this->cache->get( $scope, $query );
		$now   = $this->now();
		$gone  = $this->changed( $scope );

		return match ( true ) {
			null === $key => Outcome::failed( Result::INVALID ),
			null === $now => Outcome::failed( Result::FAILED ),
			null !== $gone => Outcome::failed( $gone ),
			null === $entry => Outcome::failed( Result::NOT_FOUND ),
			default => new Outcome( $entry['table'], $entry['fetched_at'], true, $now >= $entry['fresh_until'], '', $query, $key, false, Outcome::CACHE_NONE, $now ),
		};
	}

	/**
	 * The common course of a fetch: snapshot, fresh local table, last boundary, one client call, boundary, then settle().
	 *
	 * @param string                   $provider The provider.
	 * @param array<string, mixed>     $query    The to_array() of the typed query.
	 * @param BrokerReportRequest|null $request  The request made from that query, null when the broker would refuse its shape.
	 * @param bool                     $refresh  Whether to bypass the fresh local table.
	 */
	private function run( string $provider, array $query, ?BrokerReportRequest $request, bool $refresh ): Outcome {
		$target = $this->target( $provider, true );

		if ( is_string( $target ) ) {
			return Outcome::failed( $target );
		}

		$scope = $target['scope'];
		$key   = BrokerReportCache::key( $scope, $query );

		if ( null === $request || null === $key ) {
			return Outcome::failed( Result::INVALID );
		}

		$entry = $this->cache->get( $scope, $query );
		$now   = $this->now();

		if ( null === $now ) {
			return Outcome::failed( Result::FAILED );
		}

		$gone = $this->changed( $scope );

		if ( null !== $gone ) {
			return Outcome::failed( $gone );
		}

		if ( null !== $entry && ! $refresh && $now < $entry['fresh_until'] ) {
			return new Outcome( $entry['table'], $entry['fetched_at'], true, false, '', $query, $key, false, Outcome::CACHE_NONE, $now );
		}

		// The one call: handed to the client with the binding of the snapshot. From here on the operation counts as attempted.
		$reply = $this->client->report( $scope['binding'], $request );
		$gone  = $this->changed( $scope );

		return null !== $gone ? Outcome::failed( $gone, true ) : $this->settle( $provider, $scope, $query, $key, $request, $entry, $reply );
	}

	/**
	 * What is done with the reply, after the boundary check that followed the call.
	 *
	 * @param string               $provider The provider.
	 * @param array<string, mixed> $scope    The snapshot.
	 * @param array<string, mixed> $query    The typed query.
	 * @param string               $key      The key of the entry of this scope and query.
	 * @param BrokerReportRequest  $request  The request that was sent.
	 * @param array<string, mixed> $entry    The older table of the same scope and query, if any.
	 * @param BrokerReply          $reply    The reply.
	 * @phpstan-param array{binding: BrokerBinding, epoch: string, revision: int, pin_revision: int} $scope
	 * @phpstan-param array{fetched_at: int, fresh_until: int, query: array<string, mixed>, table: Table}|null $entry
	 */
	private function settle( string $provider, array $scope, array $query, string $key, BrokerReportRequest $request, ?array $entry, BrokerReply $reply ): Outcome {
		$now = $this->now();

		// The clock is a callback and can change the state while it answers: the snapshot is checked again after it and before ANY answer that carries the reply (pending, a failure, a stale table or a fresh one) is made.
		// Nothing of the reply is used when it changed; the call still counts as attempted.
		$gone = $this->changed( $scope );

		if ( null !== $gone ) {
			return Outcome::failed( $gone, true );
		}

		if ( null === $now ) {
			return Outcome::failed( Result::FAILED, true );
		}

		$outcome = $reply->outcome();

		if ( ! $reply->is_ok() || null === $outcome ) {
			return $this->fall_back( $reply->is_ok() ? Result::MALFORMED : self::reply_code( $reply ), $query, $key, $entry, $now );
		}

		$same = BrokerOutcome::REPORT === $outcome->kind
			&& $scope['binding']->accepts( $outcome->provenance )
			&& BrokerShape::same( $outcome->echo, $request->expected() );

		if ( ! $same ) {
			return Outcome::failed( Result::MALFORMED, true );
		}

		if ( $outcome->is_pending() ) {
			return Outcome::pending( $query, true );
		}

		if ( $outcome->is_failed() ) {
			return $this->fall_back( self::failure_code( $outcome->failure ), $query, $key, $entry, $now );
		}

		$fetched = $outcome->fetched_at;
		$until   = $outcome->fresh_until;
		$table   = null === $fetched || null === $until ? null : BrokerReportConversion::table( $outcome, $provider, $query );

		if ( null === $table || null === $fetched || null === $until ) {
			return Outcome::failed( Result::MALFORMED, true );
		}

		$written = $this->cache->put( $scope, $query, $table, $fetched, $until, fn (): bool => null === $this->changed( $scope ) );
		$gone    = $this->changed( $scope );

		if ( null !== $gone ) {
			return Outcome::failed( $gone, true, $written['cache_write'] );
		}

		$stale = BrokerOutcome::STALE === $outcome->state || $now >= $until;

		return new Outcome( $table, $fetched, false, $stale, '', $query, Outcome::CACHE_STORED === $written['cache_write'] ? $key : '', true, $written['cache_write'], $now );
	}

	/**
	 * A failure, answered with the older table of the same scope and query only when the failure is one of the transient ones; the boundary check after the call has passed already.
	 *
	 * @param string               $code  The Result code.
	 * @param array<string, mixed> $query The typed query.
	 * @param string               $key   The key of the entry.
	 * @param array<string, mixed> $entry The older table.
	 * @param int                  $now   Unix seconds now.
	 * @phpstan-param array{fetched_at: int, fresh_until: int, query: array<string, mixed>, table: Table}|null $entry
	 */
	private function fall_back( string $code, array $query, string $key, ?array $entry, int $now ): Outcome {
		if ( null === $entry || ! in_array( $code, self::STALE_OK, true ) ) {
			return Outcome::failed( $code, true );
		}

		return new Outcome( $entry['table'], $entry['fetched_at'], true, true, $code, $query, $key, true, Outcome::CACHE_NONE, $now );
	}

	/**
	 * The snapshot of an operation, or the Result code of the reason there is none: the right, the module, the local installation, a readable store with the explicit central backend, and a saved pin that is exactly the local frame with a
	 * usable mapping of the provider.
	 *
	 * @param string $provider The provider.
	 * @param bool   $fresh    Whether the store is read from its row (a fetch) or from the options cache (a stored read).
	 * @return array{local: BrokerInstallation, scope: array{binding: BrokerBinding, epoch: string, revision: int, pin_revision: int}}|string
	 */
	private function target( string $provider, bool $fresh ): array|string {
		if ( ! $this->allowed() ) {
			return Result::FORBIDDEN;
		}

		if ( ! self::yes( $this->module ) ) {
			return Result::DISABLED;
		}

		$local = $this->authority->installation();

		if ( null === $local ) {
			return Result::NOT_CONNECTED;
		}

		$state = $this->store->state( $fresh );

		if ( BrokerStore::DEFAULT !== $state['status'] && BrokerStore::PRESENT !== $state['status'] ) {
			return Result::BLOCKED;
		}

		if ( BrokerStore::CENTRAL !== $state['backend'] ) {
			return Result::NOT_CONFIGURED;
		}

		$scope = $this->store->scope( $local, $provider, $fresh );

		if ( null !== $scope ) {
			return array(
				'local' => $local,
				'scope' => $scope,
			);
		}

		return match ( self::reading( $state['pin'], $local, $provider )[0] ) {
			self::NOT_CONNECTED => Result::NOT_CONNECTED,
			self::REAUTHORIZE => Result::AUTH,
			self::NO_PROPERTY => Result::NOT_CONFIGURED,
			default => Result::STALE,
		};
	}

	/**
	 * Whether the snapshot, the right, the module and the local installation are still what the operation started under; null when they are, else the Result code. The store is read from its row and compared with a local frame derived now.
	 *
	 * @param array{binding: BrokerBinding, epoch: string, revision: int, pin_revision: int} $scope The snapshot.
	 */
	private function changed( array $scope ): ?string {
		if ( ! $this->allowed() ) {
			return Result::FORBIDDEN;
		}

		if ( ! self::yes( $this->module ) ) {
			return Result::DISABLED;
		}

		$local = $this->authority->installation();

		if ( null === $local ) {
			return Result::NOT_CONNECTED;
		}

		return $this->store->holds( $scope, $local ) ? null : Result::STALE;
	}

	/**
	 * What the saved pin says about one provider, as a state word of Reports and the property label: from the snapshot only, and only while the pin is exactly the local frame.
	 *
	 * @param BrokerPin|null          $pin      The saved pin of an explicit central backend, null otherwise.
	 * @param BrokerInstallation|null $local    The local installation frame.
	 * @param string                  $provider The provider.
	 * @return array{0: string, 1: string}
	 */
	private static function reading( ?BrokerPin $pin, ?BrokerInstallation $local, string $provider ): array {
		if ( null === $pin || null === $local || ! $pin->is_local( $local ) || ! $pin->status->google_enabled ) {
			return array( self::NOT_CONNECTED, '' );
		}

		$mapping = $pin->status->mapping( $provider );

		if ( null === $mapping ) {
			return array( self::NO_PROPERTY, '' );
		}

		$label = $mapping->label ?? '';

		return match ( true ) {
			null !== $pin->binding( $provider ) => array( self::READY, $label ),
			BrokerMapping::USABLE === $mapping->state => array( self::NO_PROPERTY, $label ),
			'not_connected' === $mapping->state => array( self::NOT_CONNECTED, $label ),
			default => array( self::REAUTHORIZE, $label ),
		};
	}

	/**
	 * The Result code of a transport or protocol result of the client: a closed table, no message of the broker.
	 *
	 * @param BrokerReply $reply The reply.
	 */
	private static function reply_code( BrokerReply $reply ): string {
		return match ( $reply->result ) {
			BrokerReply::RATE_LIMITED => BrokerReader::KEYWORD_LIMIT === $reply->code ? Result::KEYWORD_LIMIT : Result::QUOTA,
			BrokerReply::UNAVAILABLE => Result::UNAVAILABLE,
			BrokerReply::UNAUTHENTICATED, BrokerReply::CONFLICT => Result::AUTH,
			BrokerReply::DENIED => Result::PERMISSION,
			BrokerReply::UPGRADE => Result::UPGRADE,
			BrokerReply::NOT_FOUND => Result::NOT_CONNECTED,
			BrokerReply::REJECTED => Result::INVALID,
			BrokerReply::MALFORMED => Result::MALFORMED,
			BrokerReply::MISMATCH => Result::STALE,
			BrokerReply::REFUSED => Result::BLOCKED,
			default => Result::FAILED,
		};
	}

	/**
	 * The Result code of a failure code the broker gave for a report: a closed table; an unknown code is FAILED.
	 *
	 * @param string $failure The safe failure code.
	 */
	private static function failure_code( string $failure ): string {
		return match ( $failure ) {
			'provider_unavailable', 'transport_error', 'token_rejected' => Result::UNAVAILABLE,
			'refresh_busy' => Result::BUSY,
			'quota_exceeded', 'budget_exhausted' => Result::QUOTA,
			'google_needs_reconnect', 'google_connection_unusable', 'invalid_grant' => Result::AUTH,
			'property_access_removed', 'access_denied' => Result::PERMISSION,
			default => Result::FAILED,
		};
	}

	/**
	 * Whether an injected closure answers exactly true; none, a throw and any other answer are no.
	 *
	 * @param Closure|null $check The closure.
	 */
	private static function yes( ?Closure $check ): bool {
		try {
			return null !== $check && true === $check();
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Unix seconds now from the injected clock (the system clock when none is given); null when it answers anything that is not a plausible time (2000 or later), and then the caller refuses.
	 */
	private function now(): ?int {
		try {
			$now = null === $this->clock ? time() : ( $this->clock )();
		} catch ( Throwable ) {
			return null;
		}

		return is_int( $now ) && $now >= 946684800 ? $now : null;
	}
}
