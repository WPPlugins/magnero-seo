<?php
/**
 * The explicit report backend of this site and its one saved status pin of the central Google broker.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

use Closure;
use MagneroSEO\Domain\Connections\Documents;
use MagneroSEO\Domain\Connections\Result;
use Throwable;

/**
 * One closed, versioned document over an injected Documents storage (the registered row OwnedData::OPTION_CONNECTIONS_BROKER, framed by the composition): {version, epoch, revision, backend, pin}. The constructor reads nothing and the store
 * has no fallback row, no name of its own, no transient, no table, no scheduler and no network. It holds no Google credential, customer token, installation key or raw provider body, and it never reads or writes the direct stores
 * (PrefsStore, ConfigStore, the vault, ReportCache) or the platform state.
 *
 * Backend. "direct", "central" or "codes" (no report source: the site verification codes are entered by hand), explicit. A missing document is the direct default (state DEFAULT, revision 0), exactly the behaviour before this store existed. A document that is damaged (INVALID), of a newer version (NEWER) or that the storage
 * could not read (UNAVAILABLE) fails CLOSED: backend() answers null, no scope is derived, nothing is written over it and nothing falls back to the direct backend. A failure of the central backend never selects direct either; only
 * select_backend() changes the choice, under an explicit authorization.
 *
 * Revision. "epoch" (16 random hexadecimal characters, made when the first document is written and kept for life of the row) and "revision" (starts at 1 and grows by exactly one with every change of the backend, the pin or its snapshot, never
 * reused and never lowered) together name one state of the document: backend A, then B, then A again is revision 3, not 1, and a row that was deleted and made again has another epoch, so a result or cache entry made under an earlier state is
 * never taken for the current one. Every mutator names the epoch AND the revision it was decided on (the pair of a state() read: null and 0 for a missing row) and writes only while the fresh read has exactly that pair, so a row that was deleted and made again (another epoch, even at the same revision) never accepts a decision made on its predecessor; a mismatch or a lost race answers STALE, writes nothing and is never retried or merged.
 *
 * Pin. At most one saved BrokerPin: the exact local installation frame (the fingerprint of the public key included), the account and the product, the own mappings of the last status and its time, with the revision at which it was saved. It
 * is made only from a checked BrokerStatus together with the installation frame derived fresh from local state (BrokerPin::of()), never from the provenance of a report. The initial pin (pin_status()) is the first trusted status. Later
 * statuses of the SAME identity may replace the snapshot (refresh_status(): the mappings changed, new pin revision, so old results and cache entries no longer match); a status of ANOTHER account, product, installation, key, origin, blog or site is
 * never taken for a refresh and answers MISMATCH. Only replace_pin() (explicit re-pair) and reset_pin() (explicit reset), which are separate methods, establish a new identity or none, and neither changes the backend choice.
 *
 * Authorization is not decided here: every mutator takes a closure that the CALLER defines (the live capability of the user who manages the backend or the pin) and that is asked after the fresh read and immediately before the write, so a right that was
 * revoked meanwhile stops the change. A closure that answers anything but true, or throws, is FORBIDDEN. The storage checks the site frame around each outside call, as supplied.
 *
 * Reading stored state is local: pinned(), scope() and holds() compare the saved frame with a frame the caller derived fresh from local state, call no HTTP, token, queue or repair, and write nothing. They validate the LOCAL state and the LAST SAVED
 * snapshot; they cannot say that the remote account, a mapping or a property is current now (that takes refresh_status() after an explicit signed synchronization).
 *
 * Nothing here is wired: no composition, screen, route, provider or cron uses it yet, and nothing has been run.
 */
final class BrokerStore {

	/**
	 * The version of the document.
	 */
	public const VERSION = 1;

	/**
	 * The backend of the saved credentials of the owner.
	 */
	public const DIRECT = 'direct';

	/**
	 * The central Google broker.
	 */
	public const CENTRAL = BrokerInstallation::BACKEND;

	/**
	 * No report source: the person chose to enter the site verification codes by hand and read no Google reports here. It is neither the direct nor the central backend: nothing is requested from Google or from the broker
	 * under it, and it never falls back to the direct backend. A missing document stays the direct default, and a document of the two older words is read exactly as before.
	 */
	public const CODES = 'codes';

	/**
	 * The most bytes of a stored document this store reads or writes (a closed document with one pin is a few KiB).
	 */
	public const MAX_BYTES = 32768;

	/**
	 * The highest revision; a document at it is not changed again.
	 */
	public const MAX_REVISION = 2147483647;

	/**
	 * State: nothing is stored, which is the direct backend at revision 0.
	 */
	public const DEFAULT = 'default';

	/**
	 * State: a current document.
	 */
	public const PRESENT = 'present';

	/**
	 * State: something else is stored (damaged, another shape, over the bound); preserved and never replaced.
	 */
	public const INVALID = 'invalid';

	/**
	 * State: a document of a newer version; preserved and never replaced.
	 */
	public const NEWER = 'newer';

	/**
	 * State: the storage could not say what is stored.
	 */
	public const UNAVAILABLE = 'unavailable';

	/**
	 * Outcome: nothing needed to change, nothing was written.
	 */
	public const UNCHANGED = 'unchanged';

	/**
	 * Outcome: a pin exists already; the first pin is made once.
	 */
	public const PINNED = 'already_pinned';

	/**
	 * Outcome: there is no pin to refresh.
	 */
	public const NOT_PINNED = 'not_pinned';

	/**
	 * Outcome: the status names another identity than the pin.
	 */
	public const MISMATCH = 'pin_mismatch';

	/**
	 * Creates the store.
	 *
	 * @param Documents $docs The storage of the registered row, framed by the composition.
	 */
	public function __construct( private readonly Documents $docs ) {
	}

	/**
	 * What is stored, without the bytes: the state word, the backend (null when the state is not readable), the epoch (null until a document exists), the revision (0 until a document exists) and the saved pin.
	 *
	 * @param bool $fresh Whether to read the row itself (for a decision) instead of the options cache.
	 * @return array{status: string, backend: string|null, epoch: string|null, revision: int, pin: BrokerPin|null}
	 */
	public function state( bool $fresh = false ): array {
		$read = $this->load( $fresh );

		return array(
			'status'   => $read['status'],
			'backend'  => $read['backend'],
			'epoch'    => $read['epoch'],
			'revision' => $read['revision'],
			'pin'      => $read['pin'],
		);
	}

	/**
	 * The explicit backend: "direct" or "central"; direct when nothing is stored; null when what is stored cannot be read (fail closed: the caller must not use either backend on the strength of this answer).
	 *
	 * @param bool $fresh Whether to read the row itself.
	 */
	public function backend( bool $fresh = false ): ?string {
		return $this->load( $fresh )['backend'];
	}

	/**
	 * The saved pin when the document is current and the pin is exactly the frame the caller derived fresh from local state; null otherwise (no document, no pin, another frame, not readable).
	 *
	 * @param BrokerInstallation $local The installation frame derived fresh from local state (BrokerAuthority::installation()).
	 * @param bool               $fresh Whether to read the row itself.
	 */
	public function pinned( BrokerInstallation $local, bool $fresh = false ): ?BrokerPin {
		$read = $this->load( $fresh );

		return self::PRESENT === $read['status'] && null !== $read['pin'] && $read['pin']->is_local( $local ) ? $read['pin'] : null;
	}

	/**
	 * The identity of the saved state for one provider, from stored data and the fresh local frame only: the backend is central, the pin is exactly the local frame and its last saved status has a usable binding of the provider. The answer is the
	 * binding together with the epoch, the revision and the pin revision, which is what a result or a cache entry is made for. Null for everything else, and then the caller does not use the broker.
	 *
	 * @param BrokerInstallation $local    The installation frame derived fresh from local state.
	 * @param string             $provider The provider ("gsc" or "ga4").
	 * @param bool               $fresh    Whether to read the row itself.
	 * @return array{binding: BrokerBinding, epoch: string, revision: int, pin_revision: int}|null
	 */
	public function scope( BrokerInstallation $local, string $provider, bool $fresh = false ): ?array {
		$read = $this->load( $fresh );
		$pin  = $read['pin'];

		if ( self::PRESENT !== $read['status'] || self::CENTRAL !== $read['backend'] || null === $read['epoch'] || null === $pin || ! $pin->is_local( $local ) ) {
			return null;
		}

		$binding = $pin->binding( $provider );

		if ( null === $binding ) {
			return null;
		}

		return array(
			'binding'      => $binding,
			'epoch'        => $read['epoch'],
			'revision'     => $read['revision'],
			'pin_revision' => $pin->revision,
		);
	}

	/**
	 * Whether the saved state is still exactly the one a scope was made from, read from the row itself: the check a result passes after outside work and before it is published or shown as current. The same epoch, revision, pin
	 * revision and binding (every part of it) and the same local frame; anything else, an unreadable row included, is false.
	 *
	 * @param array<string, mixed> $scope The scope that was made earlier (the answer of scope()).
	 * @param BrokerInstallation   $local The installation frame derived fresh from local state now.
	 * @phpstan-param array{binding: BrokerBinding, epoch: string, revision: int, pin_revision: int} $scope
	 */
	public function holds( array $scope, BrokerInstallation $local ): bool {
		$now = $this->scope( $local, $scope['binding']->provider, true );

		return null !== $now
			&& $now['epoch'] === $scope['epoch']
			&& $now['revision'] === $scope['revision']
			&& $now['pin_revision'] === $scope['pin_revision']
			&& $now['binding']->same_target( $scope['binding'] );
	}

	/**
	 * Chooses the backend. Writes a new revision (also the first, explicit "direct"); the pin is kept as it is. Nothing is written when the document already holds that backend.
	 *
	 * @param string      $backend           "direct", "central" or "codes".
	 * @param string|null $expected_epoch    The epoch of the state() read the decision was made on (null when nothing is stored).
	 * @param int         $expected_revision The revision of the same read (0 when nothing is stored).
	 * @param Closure     $authorize         The caller's live check that the user may manage the backend; true to go on.
	 * @return string A Result code (OK, INVALID, BLOCKED, STALE, FORBIDDEN, FAILED) or UNCHANGED.
	 */
	public function select_backend( string $backend, ?string $expected_epoch, int $expected_revision, Closure $authorize ): string {
		if ( self::DIRECT !== $backend && self::CENTRAL !== $backend && self::CODES !== $backend ) {
			return Result::INVALID;
		}

		return $this->commit(
			$expected_epoch,
			$expected_revision,
			$authorize,
			static function ( array $read, int $revision ) use ( $backend ): array|string {
				if ( self::PRESENT === $read['status'] && $backend === $read['backend'] ) {
					return self::UNCHANGED;
				}

				return array(
					'backend' => $backend,
					'pin'     => $read['pin'],
				);
			}
		);
	}

	/**
	 * Saves the FIRST pin from a checked status: the status must have been read under exactly the local frame. Keeps the backend choice (a missing document stays direct). A pin that exists is never replaced here.
	 *
	 * @param BrokerStatus       $status            The checked status.
	 * @param BrokerInstallation $local             The installation frame derived fresh from local state.
	 * @param int                $observed_at       The Unix time the status was read.
	 * @param string|null        $expected_epoch    The epoch of the state() read the decision was made on (null when nothing is stored).
	 * @param int                $expected_revision The revision of the same read.
	 * @param Closure            $authorize         The caller's live check that the user may manage the pin; true to go on.
	 * @return string A Result code (OK, INVALID, BLOCKED, STALE, FORBIDDEN, FAILED) or PINNED.
	 */
	public function pin_status( BrokerStatus $status, BrokerInstallation $local, int $observed_at, ?string $expected_epoch, int $expected_revision, Closure $authorize ): string {
		return $this->commit(
			$expected_epoch,
			$expected_revision,
			$authorize,
			static function ( array $read, int $revision ) use ( $status, $local, $observed_at ): array|string {
				if ( null !== $read['pin'] ) {
					return self::PINNED;
				}

				$pin = BrokerPin::of( $status, $local, $observed_at, $revision );

				return null === $pin ? Result::INVALID : array(
					'backend' => (string) $read['backend'],
					'pin'     => $pin,
				);
			}
		);
	}

	/**
	 * Replaces the snapshot of the pin by a newer status of the SAME identity (the same frame, account and product): the way an explicit synchronization saves changed mappings. The pin gets a new revision, so every result and cache entry made under
	 * the old snapshot stops matching. A status of another identity answers MISMATCH and changes nothing; so does a missing pin (NOT_PINNED). A status that says exactly what is saved changes nothing (UNCHANGED, the saved time stays).
	 *
	 * @param BrokerStatus       $status            The checked status.
	 * @param BrokerInstallation $local             The installation frame derived fresh from local state.
	 * @param int                $observed_at       The Unix time the status was read.
	 * @param string|null        $expected_epoch    The epoch of the state() read the decision was made on.
	 * @param int                $expected_revision The revision of the same read.
	 * @param Closure            $authorize         The caller's live check that the user may synchronize the broker; true to go on.
	 * @return string A Result code (OK, INVALID, BLOCKED, STALE, FORBIDDEN, FAILED), MISMATCH, NOT_PINNED or UNCHANGED.
	 */
	public function refresh_status( BrokerStatus $status, BrokerInstallation $local, int $observed_at, ?string $expected_epoch, int $expected_revision, Closure $authorize ): string {
		return $this->commit(
			$expected_epoch,
			$expected_revision,
			$authorize,
			static function ( array $read, int $revision ) use ( $status, $local, $observed_at ): array|string {
				$saved = $read['pin'];

				if ( null === $saved ) {
					return self::NOT_PINNED;
				}

				if ( ! $saved->same_identity( $status ) ) {
					return self::MISMATCH;
				}

				if ( BrokerShape::same( $saved->status->to_array(), $status->to_array() ) ) {
					return self::UNCHANGED;
				}

				$pin = BrokerPin::of( $status, $local, $observed_at, $revision );

				return null === $pin ? Result::INVALID : array(
					'backend' => (string) $read['backend'],
					'pin'     => $pin,
				);
			}
		);
	}

	/**
	 * Explicit re-pair: replaces the pin (or makes it) from a checked status of whatever identity, with a new revision. This is the one way to a different account, product, installation, key or origin, and it is only as authorized as the
	 * closure the caller supplies for it. The backend choice is not changed.
	 *
	 * @param BrokerStatus       $status            The checked status.
	 * @param BrokerInstallation $local             The installation frame derived fresh from local state.
	 * @param int                $observed_at       The Unix time the status was read.
	 * @param string|null        $expected_epoch    The epoch of the state() read the decision was made on (null when nothing is stored).
	 * @param int                $expected_revision The revision of the same read.
	 * @param Closure            $authorize         The caller's live check that the user may re-pair the site; true to go on.
	 * @return string A Result code (OK, INVALID, BLOCKED, STALE, FORBIDDEN, FAILED).
	 */
	public function replace_pin( BrokerStatus $status, BrokerInstallation $local, int $observed_at, ?string $expected_epoch, int $expected_revision, Closure $authorize ): string {
		return $this->commit(
			$expected_epoch,
			$expected_revision,
			$authorize,
			static function ( array $read, int $revision ) use ( $status, $local, $observed_at ): array|string {
				$pin = BrokerPin::of( $status, $local, $observed_at, $revision );

				return null === $pin ? Result::INVALID : array(
					'backend' => (string) $read['backend'],
					'pin'     => $pin,
				);
			}
		);
	}

	/**
	 * Explicit reset: forgets the pin with a new revision. The backend choice is not changed (a central backend without a pin has no scope and fails closed; it never becomes direct by itself). Nothing is written when there is no pin.
	 *
	 * @param string|null $expected_epoch    The epoch of the state() read the decision was made on.
	 * @param int         $expected_revision The revision of the same read.
	 * @param Closure     $authorize         The caller's live check that the user may reset the pin; true to go on.
	 * @return string A Result code (OK, BLOCKED, STALE, FORBIDDEN, FAILED) or UNCHANGED.
	 */
	public function reset_pin( ?string $expected_epoch, int $expected_revision, Closure $authorize ): string {
		return $this->commit(
			$expected_epoch,
			$expected_revision,
			$authorize,
			static function ( array $read, int $revision ): array|string {
				if ( null === $read['pin'] ) {
					return self::UNCHANGED;
				}

				return array(
					'backend' => (string) $read['backend'],
					'pin'     => null,
				);
			}
		);
	}

	/**
	 * The one write path: a fresh read, the revision the caller decided on, the caller's authorization, the pure decision, and one compare and swap on the exact bytes that were read. No retry: a lost race is STALE.
	 *
	 * @param string|null $expected_epoch    The epoch the caller decided on (null for no row).
	 * @param int         $expected_revision The revision the caller decided on (0 for no row).
	 * @param Closure     $authorize         The caller's live authorization.
	 * @param Closure     $decide            Takes the read and the next revision; returns the new backend and pin, or the outcome word of a change that is not made.
	 * @phpstan-param Closure(array{status: string, backend: string|null, epoch: string|null, revision: int, pin: BrokerPin|null, raw: string|null}, int): (array{backend: string, pin: BrokerPin|null}|string) $decide
	 * @return string The outcome.
	 */
	private function commit( ?string $expected_epoch, int $expected_revision, Closure $authorize, Closure $decide ): string {
		$read = $this->load( true );

		if ( self::DEFAULT !== $read['status'] && self::PRESENT !== $read['status'] ) {
			return Result::BLOCKED;
		}

		if ( $read['epoch'] !== $expected_epoch || $read['revision'] !== $expected_revision ) {
			return Result::STALE;
		}

		if ( $read['revision'] >= self::MAX_REVISION ) {
			return Result::BLOCKED;
		}

		if ( ! self::allowed( $authorize ) ) {
			return Result::FORBIDDEN;
		}

		$revision = $read['revision'] + 1;
		$next     = $decide( $read, $revision );

		if ( is_string( $next ) ) {
			return $next;
		}

		$epoch = $read['epoch'] ?? self::new_epoch();

		if ( null === $epoch ) {
			return Result::FAILED;
		}

		$written = $this->docs->write(
			array(
				'version'  => self::VERSION,
				'epoch'    => $epoch,
				'revision' => $revision,
				'backend'  => $next['backend'],
				'pin'      => null === $next['pin'] ? null : $next['pin']->to_array(),
			),
			$read['raw']
		);

		return match ( $written ) {
			Documents::SAVED => Result::OK,
			Documents::STALE => Result::STALE,
			default => Result::FAILED,
		};
	}

	/**
	 * Reads the row and interprets it strictly.
	 *
	 * @param bool $fresh Whether to read the row itself.
	 * @return array{status: string, backend: string|null, epoch: string|null, revision: int, pin: BrokerPin|null, raw: string|null}
	 */
	private function load( bool $fresh ): array {
		$read = $fresh ? $this->docs->fresh() : $this->docs->cached();

		if ( Documents::ABSENT === $read['status'] ) {
			return self::state_of( self::DEFAULT, self::DIRECT, null, 0, null, null );
		}

		if ( Documents::UNAVAILABLE === $read['status'] ) {
			return self::state_of( self::UNAVAILABLE, null, null, 0, null, null );
		}

		$document = $read['document'];

		if ( Documents::PRESENT !== $read['status'] || null === $document || null === $read['raw'] || strlen( $read['raw'] ) > self::MAX_BYTES ) {
			return self::state_of( self::INVALID, null, null, 0, null, null );
		}

		if ( is_int( $document['version'] ?? null ) && $document['version'] > self::VERSION ) {
			return self::state_of( self::NEWER, null, null, 0, null, null );
		}

		$epoch    = $document['epoch'] ?? null;
		$revision = BrokerShape::positive( $document['revision'] ?? null, self::MAX_REVISION );
		$backend  = $document['backend'] ?? null;
		$stored   = $document['pin'] ?? null;
		$pin      = null === $stored ? null : BrokerPin::from_array( $stored );

		$valid = BrokerShape::has_exactly( $document, array( 'version', 'epoch', 'revision', 'backend', 'pin' ) )
			&& self::VERSION === $document['version']
			&& is_string( $epoch ) && 1 === preg_match( '/^[0-9a-f]{16}$/D', $epoch )
			&& null !== $revision
			&& ( self::DIRECT === $backend || self::CENTRAL === $backend || self::CODES === $backend )
			&& ( null === $stored || ( null !== $pin && $pin->revision <= $revision ) );

		if ( ! $valid ) {
			return self::state_of( self::INVALID, null, null, 0, null, null );
		}

		return self::state_of( self::PRESENT, (string) $backend, (string) $epoch, (int) $revision, $pin, $read['raw'] );
	}

	/**
	 * The shape of a read.
	 *
	 * @param string         $status   The state word.
	 * @param string|null    $backend  The backend.
	 * @param string|null    $epoch    The epoch.
	 * @param int            $revision The revision.
	 * @param BrokerPin|null $pin      The pin.
	 * @param string|null    $raw      The stored bytes.
	 * @return array{status: string, backend: string|null, epoch: string|null, revision: int, pin: BrokerPin|null, raw: string|null}
	 */
	private static function state_of( string $status, ?string $backend, ?string $epoch, int $revision, ?BrokerPin $pin, ?string $raw ): array {
		return array(
			'status'   => $status,
			'backend'  => $backend,
			'epoch'    => $epoch,
			'revision' => $revision,
			'pin'      => $pin,
			'raw'      => $raw,
		);
	}

	/**
	 * Whether the caller's closure says yes; a closure that throws or answers anything but true says no.
	 *
	 * @param Closure $authorize The caller's check.
	 */
	private static function allowed( Closure $authorize ): bool {
		try {
			return true === $authorize();
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * A new epoch: 16 random lowercase hexadecimal characters; null when no randomness is available.
	 */
	private static function new_epoch(): ?string {
		try {
			return bin2hex( random_bytes( 8 ) );
		} catch ( Throwable ) {
			return null;
		}
	}
}
