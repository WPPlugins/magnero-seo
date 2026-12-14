<?php
/**
 * The narrow central session of ONE person for the Google tools (URL Inspection, keyword watch and their read-only observation) of the central Google broker.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

use Closure;
use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Infrastructure\WordPress\Connections\PrefsStore;
use MagneroSEO\Infrastructure\WordPress\Platform\PlatformConfig;
use MagneroSEO\Infrastructure\WordPress\Platform\PlatformServices;
use Throwable;

/**
 * Made for one fixed, positive actor by for_actor() and used by a TRUSTED composition (a later runner), never reachable from an HTTP or MCP argument: the actor is the person that really started the work (the current person of
 * an immediate call, the recorded person of a queued unit after its own lease check), captured once, and it is never replaced by get_current_user_id(). It holds a dedicated authority of its own
 * (PlatformServices::broker_authority( policy, fixed actor ): its own captured site frame and live key state, never the ambient PlatformService and never the authority of BrokerServices, whose policy keeps
 * the current-user rule of the screens), a BrokerClient over it, the BrokerStore, the module switch and three trusted closures: the role policy for a person (function ( int $user, string $permission ): bool), the
 * module switch (PrefsStore::enabled_now(), read from the row) and a guard. No raw client, authority, signature, request path or address leaves the class.
 *
 * Guard. function (): bool, supplied by the trusted caller, pure (reads only, writes nothing) and live: it is asked at every check below and must answer exactly true. None, a throw and any other answer are no, so the default is
 * CLOSED. It is where the caller proves what only it knows: for an immediate call that the same current person still owns the object and the settings; for a queued unit that the Permit, the fresh lease (Queue::authorizes), the
 * unit, the object and the schedule still hold. This class does not know a queue and does not judge any of that. The guard is a closure of the composition, a contract and not an unforgeable capability: nothing here stops code
 * that runs in the same process from making a session with a guard of its own.
 *
 * Policy (the only place that says what this authority may sign): STATUS, INSPECTION, WATCH and TOOL_READ, each only for exactly the captured actor holding the REPORTS permission now (asked of THAT person, never of the
 * current user), with the module on (read from the row), the stored backend "central" (read from the row) and the guard answering true. STATUS is allowed only because the authority asks it for the LOCAL identity
 * (the installation frame) before and after each signed call: this class never calls the status route, so allowing it means no request to the broker. REPORT_GSC, REPORT_GA4 and every unknown operation are closed, and the
 * connections (management) right is never consulted: a report user cannot manage the backend or the pin through this session. The policy is bound to the private holder of the frozen scope: once open() froze one, every operation (STATUS too) must also find the store exactly the frozen state
 * (BrokerStore::holds() with the frozen installation frame) AFTER the guard and rights callbacks; before that only STATUS (the local-identity bootstrap of open()) is allowed and INSPECTION, WATCH and TOOL_READ refuse.
 * The policy calls the store and the callbacks, never the authority (no recursion into installation() from inside the policy); the platform verifies the live key and frame itself. The holder is private wiring shared with
 * that closure only: there is no setter, and no raw scope, authority, client or signature leaves the class.
 *
 * Open. for_actor() reads no option and sends nothing (the dedicated authority factory only pins the site frame and loads the server-owned PlatformConfig, as in BrokerServices). open() is the one place that reads: the
 * rights, the module and the guard, the local installation frame (derived fresh from the key state) and the saved Search Console scope of the store (BrokerStore::scope(), read from the row), then the same gate again. It sends
 * no request, calls no status route, writes nothing and repairs nothing. What it froze is kept for the life of the object: the full BrokerBinding (installation frame with the key fingerprint, account, product, mapping,
 * connection and its revision, property), the store epoch, the store revision and the pin revision. A frozen scope is never replaced: a session whose scope moved keeps refusing and a new one is made; open() asked again while open only re-checks the gate.
 *
 * Gate, run before AND after every request (and by still_holds()), in this order: the rights, module, backend and guard (callbacks); then the authority's local installation, which must be the frozen frame field by field
 * (key fingerprint included); then BrokerStore::holds() read from the row (epoch, revision, pin revision and every part of the binding). The last two steps are stored and key state only, so a change made inside a callback
 * (a guard or a rights closure that edits the store, the pin or the key) is seen by them. A failed gate before the call sends nothing (REFUSED); a failed gate after the call discards the whole answer (MISMATCH) and nothing
 * of it is returned; the request that left cannot be called back.
 *
 * Operations (one request at most per call, never a loop, sleep, poll, retry, restart, cache, token or write): inspection() and watch() START a tool operation under the frozen binding; observe() only looks again at an
 * operation that was started (BrokerObservationRequest, made by the caller from the checked initial outcome): it must be the frozen Search Console binding, accept the provenance of that outcome and state the property of
 * the binding, or it is refused before anything is sent. The reply is the client's BrokerReply unchanged: the whole BrokerOutcome with pending, stale, ready and failed states, fetched_at, fresh_until, retry_after,
 * operation_id and the terminal expiry (REJECTED operation_expired) intact. A stale outcome is old data and says nothing about a refresh; a pending one is not a result. The cadence (BrokerOutcome::POLL_SECONDS), the
 * deadline from the first start (POLL_DEADLINE), the start that was lost, and what is stored or published are the CALLER's; nothing is published or stored here.
 *
 * Limits. The gate and the request are two steps, not one atomic action; the check after a call cannot unsend it, and a change between the last check and the return of this method is not seen. A scope that changed
 * while a request was in flight is discarded, not repaired. The local scope is the LAST SAVED snapshot of the store, no proof that the remote account, mapping or property is current. Nothing wires this class: no factory,
 * queue, runner, screen, MCP tool or route uses it and no tool route is enabled by it. Nothing has been run.
 */
final class BrokerToolSession {

	/**
	 * The operations the dedicated authority may sign (and the status, which is only the local identity, never a request).
	 */
	private const SIGNED = array( BrokerRoute::STATUS, BrokerRoute::INSPECTION, BrokerRoute::WATCH, BrokerRoute::TOOL_READ );

	/**
	 * Creates the session; use for_actor(). Reads nothing and sends nothing.
	 *
	 * @param \stdClass       $frozen    The private holder of what open() froze ("local": BrokerInstallation|null, "scope": array{binding, epoch, revision, pin_revision}|null), shared with the policy closure of the authority and with nothing else.
	 * @param int             $actor     The captured person (a positive user id).
	 * @param BrokerAuthority $authority The dedicated authority made for this actor.
	 * @param BrokerClient    $client    The fixed signed transport over that authority.
	 * @param BrokerStore     $store     The explicit backend and the saved pin.
	 * @param PrefsStore      $prefs     The module switch.
	 * @param Closure         $allows    function ( int $user, string $permission ): bool.
	 * @param Closure|null    $guard     function (): bool, the trusted live guard; none is closed.
	 */
	private function __construct(
		private readonly \stdClass $frozen,
		private readonly int $actor,
		private readonly BrokerAuthority $authority,
		private readonly BrokerClient $client,
		private readonly BrokerStore $store,
		private readonly PrefsStore $prefs,
		private readonly Closure $allows,
		private readonly ?Closure $guard,
	) {
	}

	/**
	 * Makes the session of one person; null unless the actor is a positive user id. No owned row is read, nothing is sent, nothing is hooked, queued or written. The environment reads are the ones the dedicated authority
	 * factory and the client make by contract (site frame pinned, PlatformConfig loaded); a configuration that does not fit leaves a session that refuses every request.
	 *
	 * @param int          $actor  The person the work is done for (a positive user id), decided by the trusted caller, never by a request.
	 * @param BrokerStore  $store  The explicit backend and the saved pin.
	 * @param PrefsStore   $prefs  The module switch.
	 * @param Closure      $allows function ( int $user, string $permission ): bool, the role policy for a given person.
	 * @param Closure|null $guard  function (): bool, pure and live; none (the default) is closed.
	 */
	public static function for_actor( int $actor, BrokerStore $store, PrefsStore $prefs, Closure $allows, ?Closure $guard = null ): ?self {
		if ( $actor < 1 ) {
			return null;
		}

		$frozen        = new \stdClass();
		$frozen->local = null;
		$frozen->scope = null;
		$platform      = new PlatformServices( static fn (): bool => false );
		$authority     = $platform->broker_authority( self::policy( $frozen, $actor, $store, $prefs, $allows, $guard ), static fn (): int => $actor );

		return new self( $frozen, $actor, $authority, new BrokerClient( PlatformConfig::load(), $authority ), $store, $prefs, $allows, $guard );
	}

	/**
	 * Opens the session: the gate, the local installation and the saved Search Console scope of the central backend, frozen, then the gate again. Local reads only. True when the scope is frozen and the gate still holds;
	 * false for every other reason, and then the session stays closed. Asked again while open it freezes nothing new and answers whether the gate holds NOW (a stale "is open" is never answered); asked again while closed it
	 * tries a fresh open. A frozen scope is never replaced: a session whose scope moved stays refusing, make another.
	 */
	public function open(): bool {
		if ( null !== $this->frozen->scope ) {
			return null === $this->gate();
		}

		if ( ! $this->permitted() ) {
			return false;
		}

		$local = $this->current_local();

		if ( null === $local ) {
			return false;
		}

		$scope = $this->store->scope( $local, BrokerProvider::GSC, true );

		if ( null === $scope ) {
			return false;
		}

		$this->frozen->local = $local;
		$this->frozen->scope = $scope;

		if ( null !== $this->gate() ) {
			$this->frozen->local = null;
			$this->frozen->scope = null;

			return false;
		}

		return true;
	}

	/**
	 * The actor of the session.
	 */
	public function actor(): int {
		return $this->actor;
	}

	/**
	 * What the session froze, for a caller that stores, queues or compares results: the actor, the epoch, the revision and the pin revision of the store, the namespace of the binding and the binding itself (an immutable value
	 * with no secret: the key is present only as the fingerprint of its public half). Null while the session is not open. It is the frozen snapshot and no live proof: still_holds() is the check.
	 *
	 * @return array{actor: int, epoch: string, revision: int, pin_revision: int, namespace_id: string, binding: BrokerBinding}|null
	 */
	public function snapshot(): ?array {
		$scope = $this->frozen->scope;

		if ( null === $scope ) {
			return null;
		}

		return array(
			'actor'        => $this->actor,
			'epoch'        => $scope['epoch'],
			'revision'     => $scope['revision'],
			'pin_revision' => $scope['pin_revision'],
			'namespace_id' => $scope['binding']->namespace_id(),
			'binding'      => $scope['binding'],
		);
	}

	/**
	 * Whether the session is open and everything it froze still holds right now (rights, module, backend, guard, local installation, epoch, revision, pin revision and binding). A caller asks this immediately before it
	 * publishes or stores anything made under the session; the check and the use are two steps, not one atomic action.
	 */
	public function still_holds(): bool {
		return null === $this->gate();
	}

	/**
	 * Starts (or, for the same address, asks the broker for) one URL Inspection under the frozen binding. One request at most.
	 *
	 * @param BrokerInspectionRequest $request The typed request.
	 */
	public function inspection( BrokerInspectionRequest $request ): BrokerReply {
		return $this->run(
			BrokerOutcome::INSPECTION,
			fn ( BrokerBinding $binding ): BrokerReply => $this->client->inspection( $binding, $request )
		);
	}

	/**
	 * Starts one keyword watch read under the frozen binding. One request at most.
	 *
	 * @param BrokerWatchRequest $request The typed request.
	 */
	public function watch( BrokerWatchRequest $request ): BrokerReply {
		return $this->run(
			BrokerOutcome::WATCH,
			fn ( BrokerBinding $binding ): BrokerReply => $this->client->watch( $binding, $request )
		);
	}

	/**
	 * Looks once at an operation that was started under this very binding (read-only on the broker, never a start). The request must be of the frozen Search Console binding: its provenance accepted by the binding and its frozen
	 * property the binding's, else nothing is sent. One request at most, no cadence or deadline here.
	 *
	 * @param BrokerObservationRequest $request The typed request, made from the checked initial outcome.
	 */
	public function observe( BrokerObservationRequest $request ): BrokerReply {
		$binding = $this->frozen->scope['binding'] ?? null;

		if ( null !== $binding && ( ! $binding->accepts( $request->provenance ) || ( $request->echo['property_id'] ?? null ) !== $binding->property ) ) {
			return BrokerReply::failure( BrokerReply::REFUSED, 'binding_mismatch' );
		}

		return $this->run(
			$request->kind,
			fn ( BrokerBinding $frozen ): BrokerReply => $this->client->observe( $frozen, $request )
		);
	}

	/**
	 * The common course of one request: the gate, exactly one client call with the frozen binding, the gate again, and only then the reply. A reply whose outcome is not of the kind that was asked, or whose provenance the
	 * frozen binding does not accept, is discarded too.
	 *
	 * @param string  $kind BrokerOutcome::INSPECTION or WATCH.
	 * @param Closure $send function ( BrokerBinding $binding ): BrokerReply, the one client call.
	 */
	private function run( string $kind, Closure $send ): BrokerReply {
		$scope = $this->frozen->scope;
		$gone  = $this->gate();

		if ( null === $scope || null !== $gone ) {
			return BrokerReply::failure( BrokerReply::REFUSED, $gone ?? 'not_open' );
		}

		try {
			$reply = $send( $scope['binding'] );
		} catch ( Throwable ) {
			return BrokerReply::failure( BrokerReply::UNAVAILABLE, 'session_failed' );
		}

		$gone = $this->gate();

		if ( null !== $gone ) {
			return BrokerReply::failure( BrokerReply::MISMATCH, $gone, 0, $reply->status );
		}

		$outcome = $reply->outcome();

		if ( null !== $outcome && ( $outcome->kind !== $kind || ! $scope['binding']->accepts( $outcome->provenance ) ) ) {
			return BrokerReply::failure( BrokerReply::MISMATCH, 'outcome_mismatch', 0, $reply->status );
		}

		return $reply;
	}

	/**
	 * The gate: null while everything holds, else a stable code. The callbacks first (rights, module, backend, guard), then the local installation against the frozen one, and LAST the saved scope read from the row, so that a
	 * change a callback made is seen by the steps that follow it. Local reads only.
	 */
	private function gate(): ?string {
		$frozen = $this->frozen->scope;
		$local  = $this->frozen->local;

		if ( null === $frozen || null === $local ) {
			return 'not_open';
		}

		if ( ! $this->permitted() ) {
			return 'forbidden';
		}

		$now = $this->current_local();

		if ( null === $now ) {
			return 'identity_unavailable';
		}

		if ( ! $now->same_as( $local ) ) {
			return 'identity_changed';
		}

		return $this->store->holds( $frozen, $now ) ? null : 'scope_changed';
	}

	/**
	 * The local installation frame as the dedicated authority derives it now; null when it cannot act.
	 */
	private function current_local(): ?BrokerInstallation {
		try {
			return $this->authority->installation();
		} catch ( Throwable ) {
			return null;
		}
	}

	/**
	 * Whether the captured actor holds the report right, the module is on, the stored backend is central and the guard says yes, right now.
	 */
	private function permitted(): bool {
		return self::allowed( $this->actor, $this->store, $this->prefs, $this->allows, $this->guard );
	}

	/**
	 * The trusted policy of the dedicated authority: which operation may be signed, and only for exactly the captured actor.
	 *
	 * Bound to the private holder of what open() froze. Once a scope is frozen EVERY operation, STATUS included, must also find the stored state exactly the frozen one (BrokerStore::holds(), read from the row, with the
	 * FROZEN installation frame, never by asking the authority: the platform verifies the live key and frame on its own), and that check comes AFTER the rights, module, backend and guard callbacks, so a callback that changes
	 * the saved pin, the epoch or the revision refuses the signature before any old-target request can leave. Before a scope is frozen only STATUS (the bootstrap of the local identity that open() needs) is allowed; INSPECTION,
	 * WATCH and TOOL_READ refuse until open() succeeded.
	 *
	 * @param \stdClass    $frozen The private holder ("local", "scope"), filled by open().
	 * @param int          $actor  The captured person.
	 * @param BrokerStore  $store  The explicit backend.
	 * @param PrefsStore   $prefs  The module switch.
	 * @param Closure      $allows function ( int $user, string $permission ): bool.
	 * @param Closure|null $guard  The trusted guard.
	 * @return Closure function ( string $operation, int $asked ): bool
	 */
	private static function policy( \stdClass $frozen, int $actor, BrokerStore $store, PrefsStore $prefs, Closure $allows, ?Closure $guard ): Closure {
		return static function ( string $operation, int $asked ) use ( $frozen, $actor, $store, $prefs, $allows, $guard ): bool {
			if ( $asked !== $actor || ! in_array( $operation, self::SIGNED, true ) || ! self::allowed( $actor, $store, $prefs, $allows, $guard ) ) {
				return false;
			}

			$scope = $frozen->scope;
			$local = $frozen->local;

			if ( null === $scope || null === $local ) {
				return BrokerRoute::STATUS === $operation;
			}

			return $store->holds( $scope, $local );
		};
	}

	/**
	 * The one decision of the policy and of the gate: REPORTS of that person (never the connections right), the module read from the row, the explicit central backend read from the row, and the guard. Anything but exactly true
	 * from a closure, and a throw, is no. The guard is asked last.
	 *
	 * @param int          $actor  The captured person.
	 * @param BrokerStore  $store  The explicit backend.
	 * @param PrefsStore   $prefs  The module switch.
	 * @param Closure      $allows The role policy.
	 * @param Closure|null $guard  The trusted guard.
	 */
	private static function allowed( int $actor, BrokerStore $store, PrefsStore $prefs, Closure $allows, ?Closure $guard ): bool {
		try {
			return $actor > 0
				&& true === $allows( $actor, Permission::REPORTS )
				&& $prefs->enabled_now()
				&& BrokerStore::CENTRAL === $store->backend( true )
				&& null !== $guard && true === $guard();
		} catch ( Throwable ) {
			return false;
		}
	}
}
