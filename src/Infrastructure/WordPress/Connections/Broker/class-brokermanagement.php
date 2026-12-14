<?php
/**
 * The explicit management of the central Google backend of this site: the choice, the signed status synchronization and the pin.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

use Closure;
use MagneroSEO\Domain\Connections\Result;
use Throwable;

/**
 * A narrow service over the broker pieces that exist (BrokerAuthority, BrokerClient, BrokerStore) and two injected facts the caller owns: the LIVE right to manage the connections (never inferred from the right to read reports) and the clock. The
 * constructor only keeps them: it reads no row, asks no clock, calls nothing and writes nothing. The right defaults to CLOSED (none answers no); a closure that throws or answers anything but true is no. It takes no URL, token, credential, origin
 * or remote body from a caller, stores no secret, and has no route, screen, nonce, composition or hook: the CSRF check and the strict form reading are the future screen layer's.
 *
 * Operations (each one explicit, none implied by another):
 *
 *   snapshot()                                     local, read only
 *   select_backend( $backend, $epoch, $revision )  writes the explicit choice "direct" or "central"; central is never selected by anything else, and a status never changes it
 *   sync( $epoch, $revision )                      ONE signed status call, then the first pin or a refresh of the same identity
 *   replace_pin( $epoch, $revision )               ONE signed status call, then an explicit re-pair to whatever identity that status states
 *   reset_pin( $epoch, $revision )                 local forget of the saved pin only
 *
 * Every mutation names the epoch AND the revision of the state() read the decision was made on (null and 0 for a missing row) and is refused as STALE, with nothing written, when the row has another pair (BrokerStore). A lost race is reported as
 * such and is never presented as a written success: a result of "ok" means only that BrokerStore reported its write SAVED.
 *
 * Synchronization (sync() and replace_pin()). With the right held, a fresh local installation frame and the expected epoch and revision read from the row itself, ONE BrokerClient::status() is made for exactly that frame; there is never a second,
 * and no other call is made by this class. After the reply returns, the right, the local installation frame (compared field by field with the captured one, key fingerprint included) and the stored epoch and revision are checked again; the clock is
 * read once for the time of the status and the same three are checked again after that callback; only then is BrokerStore asked to write, with an authorization closure that, immediately before the write and after every earlier callback, asks for
 * the live right again and for a fresh local installation frame equal to the captured one. A status of another account, product, installation, key, origin, blog or site is NEVER taken for a refresh: with a saved pin sync() answers "pin_mismatch"
 * and writes nothing; only replace_pin() makes it the new pin. Nothing of the reply is kept but what BrokerStatus (read strictly by the client) and the store's allowlisted snapshot hold, and the provenance of a report or tool outcome is never a
 * source of a pin. The pin is the last saved synchronization: it is not proof that the account, a mapping or a property is current at the broker now, and the "observed" time of the pin is the time of the status that last changed it (the clock
 * read here), no freshness and no connection time. Nothing here invents either.
 *
 * Reset. reset_pin() forgets the saved pin locally with a new revision. It does not revoke a Google grant, release or revoke a license or an activation, touch the direct vault, the direct settings or any report, and it does not change the
 * backend choice (a central backend without a pin has no scope and fails closed; it never becomes direct by itself).
 *
 * The signed status needs the BrokerAuthority to sign it: that authority has its own policy (PlatformServices::broker_authority()). The composition that builds it has to let it permit the STATUS route for the right to manage the connections, and
 * only for that: a policy that is the union of the narrow rights (reports, connection management, tools) must not let one of them do another's work, and this class's own right is not handed to it. If the authority refuses, the answer is a fixed
 * code of the client's refusal, with nothing written.
 *
 * Limits. A check and the action it guards are two steps, not one atomic action: a status request that has left cannot be called back, and a change between the last check and a return is not seen. Results carry fixed Result codes and store words
 * only; no message, body or header is ever returned. Nothing here is wired, and nothing has been run.
 */
final class BrokerManagement {

	/**
	 * Creates the service; reads, asks, calls and writes nothing.
	 *
	 * @param BrokerAuthority $authority The local installation frame (no network).
	 * @param BrokerClient    $client    The fixed signed transport.
	 * @param BrokerStore     $store     The explicit backend and the saved pin.
	 * @param Closure|null    $permit    Whether the caller may manage the connections now; none is closed.
	 * @param Closure|null    $clock     Unix seconds now; the system clock when none is given.
	 */
	public function __construct(
		private readonly BrokerAuthority $authority,
		private readonly BrokerClient $client,
		private readonly BrokerStore $store,
		private readonly ?Closure $permit = null,
		private readonly ?Closure $clock = null,
	) {
	}

	/**
	 * Whether the caller may manage the connections now. It asks the injected closure, which reads the live role state, each time: a later question after an outside call can have another answer, so this is
	 * impure and the repeated checks around the callbacks of the broker are real checks.
	 *
	 * @phpstan-impure
	 */
	public function allowed(): bool {
		return self::yes( $this->permit );
	}

	/**
	 * The local, saved state without any secret, for a screen: null when the caller may not manage, or when the state changed or cannot be read while it was assembled. No request, token, queue, write or repair. The pin is the last saved
	 * synchronization, not proof of anything current at the broker; "observed_at" is the time that snapshot last changed.
	 *
	 * "installation_id" is the non-secret id of the LOCAL installation frame (null without one): it lets a screen build the portal link before the first pin exists, and it is compared as part of the frame at the final check below.
	 *
	 * @return array{status: string, backend: string|null, epoch: string|null, revision: int, installation: bool, installation_id: string|null, pin: array<string, mixed>|null}|null
	 */
	public function snapshot(): ?array {
		if ( ! $this->allowed() ) {
			return null;
		}

		$local = $this->authority->installation();
		$state = $this->store->state( true );
		$pin   = $state['pin'];
		$out   = array(
			'status'          => $state['status'],
			'backend'         => $state['backend'],
			'epoch'           => $state['epoch'],
			'revision'        => $state['revision'],
			'installation'    => null !== $local,
			'installation_id' => $local?->installation_id,
			'pin'             => null === $pin ? null : self::describe( $pin, $local ),
		);

		// The callbacks above can change what they answered: right, local frame and the stored pair are checked once more, from the row, right before the snapshot is published.
		$now   = $this->authority->installation();
		$again = $this->store->state( true );

		$same = $this->allowed()
			&& ( null === $local ? null === $now : null !== $now && $local->same_as( $now ) )
			&& $again['status'] === $state['status']
			&& $again['backend'] === $state['backend']
			&& $again['epoch'] === $state['epoch']
			&& $again['revision'] === $state['revision']
			&& $again['pin']?->revision === $pin?->revision;

		return $same ? $out : null;
	}

	/**
	 * Writes the explicit backend choice; pin and reports are untouched.
	 *
	 * @param string      $backend  "direct", "central" or "codes" (no report source: verification codes are entered by hand).
	 * @param string|null $epoch    The epoch of the snapshot() the decision was made on (null for no row).
	 * @param int         $revision The revision of the same snapshot (0 for no row).
	 * @return array{result: string, operation: string, attempted: bool, epoch: string|null, revision: int}
	 */
	public function select_backend( string $backend, ?string $epoch, int $revision ): array {
		if ( ! $this->allowed() ) {
			return $this->outcome( Result::FORBIDDEN, 'backend', false );
		}

		return $this->outcome( $this->store->select_backend( $backend, $epoch, $revision, $this->authorize( null ) ), 'backend', false );
	}

	/**
	 * Synchronizes the saved pin with ONE signed status call: the first pin when there is none, a refresh when the status is of the same identity, "pin_mismatch" (nothing written) when it is another one.
	 *
	 * @param string|null $epoch    The epoch of the snapshot() the decision was made on (null for no row).
	 * @param int         $revision The revision of the same snapshot (0 for no row).
	 * @return array{result: string, operation: string, attempted: bool, epoch: string|null, revision: int}
	 */
	public function sync( ?string $epoch, int $revision ): array {
		$got = $this->fetch( $epoch, $revision );

		if ( false === $got['ok'] ) {
			return $this->outcome( $got['result'], 'sync', $got['attempted'] );
		}

		$pin     = $got['pin'];
		$operate = null === $pin ? 'pin' : 'refresh';

		if ( null === $pin ) {
			$result = $this->store->pin_status( $got['status'], $got['local'], $got['observed_at'], $epoch, $revision, $this->authorize( $got['local'] ) );
		} elseif ( $pin->same_identity( $got['status'] ) ) {
			$result = $this->store->refresh_status( $got['status'], $got['local'], $got['observed_at'], $epoch, $revision, $this->authorize( $got['local'] ) );
		} else {
			$result = BrokerStore::MISMATCH;
		}

		return $this->outcome( $result, $operate, true );
	}

	/**
	 * Explicit re-pair: ONE signed status call, then the pin is replaced with the identity that status states (a new account, product, installation, key, origin, blog or site included). Nothing replaces a pin otherwise.
	 *
	 * @param string|null $epoch    The epoch of the snapshot() the decision was made on (null for no row).
	 * @param int         $revision The revision of the same snapshot (0 for no row).
	 * @return array{result: string, operation: string, attempted: bool, epoch: string|null, revision: int}
	 */
	public function replace_pin( ?string $epoch, int $revision ): array {
		$got = $this->fetch( $epoch, $revision );

		if ( false === $got['ok'] ) {
			return $this->outcome( $got['result'], 'replace', $got['attempted'] );
		}

		return $this->outcome( $this->store->replace_pin( $got['status'], $got['local'], $got['observed_at'], $epoch, $revision, $this->authorize( $got['local'] ) ), 'replace', true );
	}

	/**
	 * Forgets the saved pin locally (new revision); the backend choice, the Google grant, the license and the direct credentials are untouched. Nothing is sent.
	 *
	 * @param string|null $epoch    The epoch of the snapshot() the decision was made on.
	 * @param int         $revision The revision of the same snapshot.
	 * @return array{result: string, operation: string, attempted: bool, epoch: string|null, revision: int}
	 */
	public function reset_pin( ?string $epoch, int $revision ): array {
		if ( ! $this->allowed() ) {
			return $this->outcome( Result::FORBIDDEN, 'reset', false );
		}

		return $this->outcome( $this->store->reset_pin( $epoch, $revision, $this->authorize( null ) ), 'reset', false );
	}

	/**
	 * The shared first part of sync() and replace_pin(): the right, a fresh local frame, the expected pair read from the row, ONE signed status call, and every check around it. The answer is the checked status with the frame it was read under, the
	 * time of the status and the pin that was saved when the pair was captured, or a refusal. The answer is a closed, tagged result: "ok" is true exactly for the success shape and false exactly for the refusal shape (refused()), so a caller
	 * branches on that one member and never reads a status, frame or pin from a refusal.
	 *
	 * @param string|null $epoch    The expected epoch.
	 * @param int         $revision The expected revision.
	 * @return array{ok: true, status: BrokerStatus, local: BrokerInstallation, observed_at: int, pin: BrokerPin|null}|array{ok: false, result: string, attempted: bool}
	 */
	private function fetch( ?string $epoch, int $revision ): array {
		if ( ! $this->allowed() ) {
			return self::refused( Result::FORBIDDEN, false );
		}

		$local = $this->authority->installation();

		if ( null === $local ) {
			return self::refused( Result::NOT_CONNECTED, false );
		}

		$state = $this->store->state( true );

		if ( BrokerStore::DEFAULT !== $state['status'] && BrokerStore::PRESENT !== $state['status'] ) {
			return self::refused( Result::BLOCKED, false );
		}

		if ( $state['epoch'] !== $epoch || $state['revision'] !== $revision ) {
			return self::refused( Result::STALE, false );
		}

		// The last check before the request leaves: the installation frame may have moved while the store was read.
		$gone = $this->moved( $local, $epoch, $revision );

		if ( null !== $gone ) {
			return self::refused( $gone, false );
		}

		// The one status call; from here the operation counts as attempted.
		$reply = $this->client->status( $local );
		$gone  = $this->moved( $local, $epoch, $revision );

		if ( null !== $gone ) {
			return self::refused( $gone, true );
		}

		$status = $reply->status_data();

		if ( ! $reply->is_ok() || null === $status || ! $status->installation->same_as( $local ) ) {
			return self::refused( $reply->is_ok() ? Result::MALFORMED : self::reply_code( $reply ), true );
		}

		// The clock is a callback and can change the state while it answers: checked again after it.
		$observed = $this->now();
		$gone     = $this->moved( $local, $epoch, $revision );

		if ( null !== $gone ) {
			return self::refused( $gone, true );
		}

		if ( null === $observed ) {
			return self::refused( Result::FAILED, true );
		}

		return array(
			'ok'          => true,
			'status'      => $status,
			'local'       => $local,
			'observed_at' => $observed,
			'pin'         => $state['pin'],
		);
	}

	/**
	 * The refusal shape of fetch(): the Result code and whether the signed status call had been handed to the client when it stopped. It carries nothing else.
	 *
	 * @param string $result    The Result code.
	 * @param bool   $attempted Whether the status call was handed to the client.
	 * @return array{ok: false, result: string, attempted: bool}
	 */
	private static function refused( string $result, bool $attempted ): array {
		return array(
			'ok'        => false,
			'result'    => $result,
			'attempted' => $attempted,
		);
	}

	/**
	 * Whether the right, the local installation frame and the stored pair are still what the operation captured; null when they are, else the Result code.
	 *
	 * @param BrokerInstallation $local    The captured local frame.
	 * @param string|null        $epoch    The captured epoch.
	 * @param int                $revision The captured revision.
	 */
	private function moved( BrokerInstallation $local, ?string $epoch, int $revision ): ?string {
		if ( ! $this->allowed() ) {
			return Result::FORBIDDEN;
		}

		$now = $this->authority->installation();

		if ( null === $now || ! $local->same_as( $now ) ) {
			return Result::NOT_CONNECTED;
		}

		$state = $this->store->state( true );

		return ( BrokerStore::DEFAULT === $state['status'] || BrokerStore::PRESENT === $state['status'] ) && $state['epoch'] === $epoch && $state['revision'] === $revision ? null : Result::STALE;
	}

	/**
	 * The authorization closure the store asks immediately before it writes: the live right, and, when a frame was captured, a fresh local installation frame equal to it.
	 *
	 * @param BrokerInstallation|null $local The captured local frame, null for a change that needs none.
	 */
	private function authorize( ?BrokerInstallation $local ): Closure {
		return function () use ( $local ): bool {
			if ( ! $this->allowed() ) {
				return false;
			}

			if ( null === $local ) {
				return true;
			}

			$now = $this->authority->installation();

			return null !== $now && $local->same_as( $now );
		};
	}

	/**
	 * The bounded, non-secret answer of an operation: a Result code or a store word (never a message), the operation, whether the status call was handed to the client, and the epoch and revision as the row has them now (read only when the
	 * right is held; informational, not a proof of the write: the result alone says whether it was saved).
	 *
	 * @param string $result    The code or word.
	 * @param string $operation "backend", "sync", "pin", "refresh", "replace" or "reset".
	 * @param bool   $attempted Whether the signed status call was handed to the client.
	 * @return array{result: string, operation: string, attempted: bool, epoch: string|null, revision: int}
	 */
	private function outcome( string $result, string $operation, bool $attempted ): array {
		$state = $this->allowed() ? $this->store->state( true ) : null;

		return array(
			'result'    => $result,
			'operation' => $operation,
			'attempted' => $attempted,
			'epoch'     => null === $state ? null : $state['epoch'],
			'revision'  => null === $state ? 0 : $state['revision'],
		);
	}

	/**
	 * A pin as plain, non-secret data for a screen: the revision, the time that snapshot last changed, whether it is exactly the local frame, the account, product and installation, whether the broker was enabled and the mappings.
	 *
	 * @param BrokerPin               $pin   The saved pin.
	 * @param BrokerInstallation|null $local The local installation frame, if any.
	 * @return array<string, mixed>
	 */
	private static function describe( BrokerPin $pin, ?BrokerInstallation $local ): array {
		return array(
			'revision'        => $pin->revision,
			'observed_at'     => $pin->observed_at,
			'local'           => null !== $local && $pin->is_local( $local ),
			'installation_id' => $pin->installation->installation_id,
			'account_id'      => $pin->status->account_id,
			'product_id'      => $pin->status->product_id,
			'google_enabled'  => $pin->status->google_enabled,
			'account_label'   => $pin->status->account_label,
			'services'        => $pin->status->services,
			'mappings'        => array_map(
				static fn ( BrokerMapping $mapping ): array => array(
					'provider'       => $mapping->provider,
					'state'          => $mapping->state,
					'property_id'    => $mapping->property,
					'property_label' => $mapping->label,
				),
				$pin->status->mappings
			),
		);
	}

	/**
	 * The Result code of a transport or protocol result of the client: a closed table, no message of the broker.
	 *
	 * @param BrokerReply $reply The reply.
	 */
	private static function reply_code( BrokerReply $reply ): string {
		return match ( $reply->result ) {
			BrokerReply::RATE_LIMITED => Result::QUOTA,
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
	 * Unix seconds now from the injected clock (the system clock when none is given); null for anything that is not a plausible time (2000 or later), and then the operation fails.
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
