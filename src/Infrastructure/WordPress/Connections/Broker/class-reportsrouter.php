<?php
/**
 * The report port that routes every call to the direct or the central implementation chosen in the store.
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
use MagneroSEO\Domain\Connections\Result;
use Throwable;

/**
 * A Reports port over two injected Reports (the direct one and the central one, both typed and trusted: their own policy closures are expected to be pure reads of the current right), the BrokerStore and ONE live report permission of its own.
 * The constructor only keeps them: it reads no row, asks nothing and calls nothing. The permission defaults to CLOSED (none answers no); a closure that throws or answers anything but true is no. allowed() is exactly that permission: it asks no
 * delegate, the store or the network and writes nothing.
 *
 * Selection. Every method that reads data first captures the selection from the row itself (BrokerStore::state( true )): a missing document is the direct backend (the behaviour before the store existed), "direct" and "central" are explicit, and
 * a document that is damaged, of a newer version or cannot be read is NO selection and fails closed for both implementations (the call answers a refusal and neither delegate is called); nothing ever falls back to direct. The selection is
 * the backend with the epoch and the revision of the document, so a change from A to B and back to A, or from a missing document to an explicit "direct", is another selection (the revision grows with every change and a recreated row has another
 * epoch) even though the backend word is the same.
 *
 * Delegation. The call goes to EXACTLY ONE implementation, the selected one, once; there is no retry, no second delegate and no loop. An exception of the delegate is not caught: nothing is published (the call throws) and the other
 * implementation is never asked in its place, so an error of the central one is never an invitation to the direct one. After the delegate returns, the same selection (backend, epoch and revision, read from the row again), a readable store and the
 * live permission are checked again; on any difference nothing the delegate produced is published:
 *
 *  - search(), ga4(), search_stored() and ga4_stored() answer Outcome::failed( STALE | BLOCKED | FORBIDDEN ) that keeps only the truth of what the delegate DID (its attempted flag and its cache_write) and drops the table, the key, the query, the fetched
 *    time, the stale flag, the observed time and a pending state;
 *  - stored() answers null;
 *  - status() answers null.
 * When the selection is unchanged the delegate's result is returned as it is, untouched, so the direct behaviour is preserved bit for bit.
 *
 * The stored-only methods (search_stored, ga4_stored, stored, status) call only the matching stored-only method of the selected delegate and read only the local store: this class calls no fetch, client, token, queue, write or repair. What a
 * delegate itself does in those methods is its own contract (the Reports interface forbids network, token, queue, write and repair there).
 *
 * Limits. A check and the action it guards are two steps, not one atomic action: a delegate's request that has left cannot be called back, a change between the last check and the return is not seen, and the checks here do not replace the delegates'
 * own. A delegate that runs a fetch under the old selection and writes to its own cache before the guard fails has done that effect (the answer says so through cache_write). The router changes no option, adds no option name and is not wired:
 * no facade, composition, bootstrap, screen, management, GoogleTools or MCP code uses it, and nothing has been run.
 */
final class ReportsRouter implements Reports {

	/**
	 * Creates the router; reads, asks and calls nothing.
	 *
	 * @param Reports      $direct  The direct implementation.
	 * @param Reports      $central The central (broker) implementation.
	 * @param BrokerStore  $store   The explicit backend and its revision.
	 * @param Closure|null $permit  Whether the caller may read reports now; none is closed.
	 */
	public function __construct(
		private readonly Reports $direct,
		private readonly Reports $central,
		private readonly BrokerStore $store,
		private readonly ?Closure $permit = null,
	) {
	}

	/**
	 * Whether the caller may read reports now: the router's own live permission, nothing else.
	 */
	public function allowed(): bool {
		return self::yes( $this->permit );
	}

	/**
	 * What the selected implementation says about each service; null when forbidden, when the selection is unreadable or changed meanwhile, or when it says null.
	 *
	 * @return array<string, array{state: string, property: string, connected_at: int}>|null
	 */
	public function status(): ?array {
		$selection = $this->capture();

		if ( ! is_array( $selection ) ) {
			return null;
		}

		$status = $this->delegate( $selection )->status();

		return null === $status || null !== $this->changed( $selection ) ? null : $status;
	}

	/**
	 * Runs a Search Console query on the selected implementation.
	 *
	 * @param SearchQuery $query   The query.
	 * @param bool        $refresh Whether to bypass a fresh stored table.
	 */
	public function search( SearchQuery $query, bool $refresh = false ): Outcome {
		$selection = $this->capture();

		if ( is_string( $selection ) ) {
			return Outcome::failed( $selection );
		}

		return $this->guard( $selection, $this->delegate( $selection )->search( $query, $refresh ) );
	}

	/**
	 * Runs an Analytics 4 report on the selected implementation.
	 *
	 * @param Ga4Query $query   The query.
	 * @param bool     $refresh Whether to bypass a fresh stored table.
	 */
	public function ga4( Ga4Query $query, bool $refresh = false ): Outcome {
		$selection = $this->capture();

		if ( is_string( $selection ) ) {
			return Outcome::failed( $selection );
		}

		return $this->guard( $selection, $this->delegate( $selection )->ga4( $query, $refresh ) );
	}

	/**
	 * The stored copy of a Search Console query from the selected implementation, and nothing else.
	 *
	 * @param SearchQuery $query The query.
	 */
	public function search_stored( SearchQuery $query ): Outcome {
		$selection = $this->capture();

		if ( is_string( $selection ) ) {
			return Outcome::failed( $selection );
		}

		return $this->guard( $selection, $this->delegate( $selection )->search_stored( $query ) );
	}

	/**
	 * The stored copy of an Analytics 4 query from the selected implementation, and nothing else.
	 *
	 * @param Ga4Query $query The query.
	 */
	public function ga4_stored( Ga4Query $query ): Outcome {
		$selection = $this->capture();

		if ( is_string( $selection ) ) {
			return Outcome::failed( $selection );
		}

		return $this->guard( $selection, $this->delegate( $selection )->ga4_stored( $query ) );
	}

	/**
	 * The stored report of a service from the selected implementation: the entry with this key, or the newest. Null for every reason that none may be shown, a changed selection included.
	 *
	 * @param string      $service The service id.
	 * @param string|null $key     The key of an entry, null for the newest.
	 * @return array{key: string, outcome: Outcome}|null
	 */
	public function stored( string $service, ?string $key = null ): ?array {
		$selection = $this->capture();

		if ( ! is_array( $selection ) ) {
			return null;
		}

		$stored = $this->delegate( $selection )->stored( $service, $key );

		return null === $stored || null !== $this->changed( $selection ) ? null : $stored;
	}

	/**
	 * The selection of this call from the row itself, or the Result code of the refusal: FORBIDDEN without the permission (the store is not read), BLOCKED when the document is damaged, newer or unreadable.
	 *
	 * @return array{backend: string, epoch: string|null, revision: int}|string
	 */
	private function capture(): array|string {
		if ( ! $this->allowed() ) {
			return Result::FORBIDDEN;
		}

		$state = $this->store->state( true );

		if ( ( BrokerStore::DEFAULT !== $state['status'] && BrokerStore::PRESENT !== $state['status'] ) || ( BrokerStore::DIRECT !== $state['backend'] && BrokerStore::CENTRAL !== $state['backend'] ) ) {
			return Result::BLOCKED;
		}

		return array(
			'backend'  => $state['backend'],
			'epoch'    => $state['epoch'],
			'revision' => $state['revision'],
		);
	}

	/**
	 * Whether the permission, the readability of the store and the selection (backend, epoch and revision, read from the row again) are still what the call captured; null when they are, else the Result code.
	 *
	 * @param array{backend: string, epoch: string|null, revision: int} $selection The captured selection.
	 */
	private function changed( array $selection ): ?string {
		if ( ! $this->allowed() ) {
			return Result::FORBIDDEN;
		}

		$state = $this->store->state( true );

		if ( BrokerStore::DEFAULT !== $state['status'] && BrokerStore::PRESENT !== $state['status'] ) {
			return Result::BLOCKED;
		}

		$same = $state['backend'] === $selection['backend'] && $state['epoch'] === $selection['epoch'] && $state['revision'] === $selection['revision'];

		return $same ? null : Result::STALE;
	}

	/**
	 * The result of a data method after the selection check: unchanged, the delegate's own result; changed, a failure that keeps only what the delegate did (attempted, cache_write).
	 *
	 * @param array{backend: string, epoch: string|null, revision: int} $selection The captured selection.
	 * @param Outcome                                                   $outcome   What the delegate answered.
	 */
	private function guard( array $selection, Outcome $outcome ): Outcome {
		$gone = $this->changed( $selection );

		return null === $gone ? $outcome : Outcome::failed( $gone, $outcome->attempted, $outcome->cache_write );
	}

	/**
	 * The one implementation a selection names.
	 *
	 * @param array{backend: string, epoch: string|null, revision: int} $selection The captured selection.
	 */
	private function delegate( array $selection ): Reports {
		return BrokerStore::CENTRAL === $selection['backend'] ? $this->central : $this->direct;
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
}
