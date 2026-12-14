<?php
/**
 * The tools that manage the source (direct or central) of the Google reports and tools.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\MCP;

use MagneroSEO\Domain\Connections\Result;
use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\MCP\Outcome;
use MagneroSEO\Infrastructure\WordPress\Connections\Broker\BrokerManagement;
use MagneroSEO\Infrastructure\WordPress\Connections\Broker\BrokerServices;
use MagneroSEO\Infrastructure\WordPress\Connections\Broker\BrokerStore;
use MagneroSEO\Infrastructure\WordPress\Connections\Services as ConnectionServices;

/**
 * Five narrow tools over the broker parts of the SAME connections facade (BrokerServices::$management, the same caller policy and the same site frame): no second client, token, signer, store or address is made here, and no
 * address is taken from the caller. The guard of the server (HTTPS, authentication, the CONNECTIONS permission, the write switch, the audit) is unchanged and runs before this class.
 *
 *  - connections-source-status (READ): the LOCAL saved snapshot through an explicit allowlist: the backend, whether it is readable, the generation (epoch and revision: the pair that every change must carry back and that is
 *    deliberately returned), whether the local installation exists, whether the saved pin is this site, whether the central service was enabled at the last synchronization, the observed time of that snapshot and, per provider,
 *    the saved mapping state and the selected property. The account, product and installation ids, the key, its fingerprint and any exception text are never returned. It sends nothing and writes nothing.
 *  - select / sync / repair / reset (WRITE): the generation pair is required and checked FIRST, also for a dry run (a pair that is not the current one is stale and nothing is delegated). A dry run is a real preview branch:
 *    only local checks (the right, the readable source, the generation pair, the local installation, the confirm value) and a statement of what the call would do; it calls no mutating method, so nothing is sent, written, pinned,
 *    cached, queued or synchronized, and the remote service and any mapping are NOT checked (the answer says so). repair and reset also need confirm:true. The mutations are the BrokerManagement methods and nothing else.
 *
 * Audit and receipts. The audit records a call that reached a mutating method of the service: a successful local write is audited (select and reset make no signed request and say so in the data, but they write), a call that
 * reached the method and was refused or failed is audited as that, and only a dry run or a refusal made here before the method (right, shape, generation, local installation, readability) is not an attempt. The flag of
 * BrokerManagement ("attempted") is the signed status call and is reported as "remote_status_call", never as the audit flag. No receipt of "written: no" or "uncertain" is made up: nothing is claimed beyond the closed
 * result word the service gave (a refusal word such as "stale" is the store's own and says nothing more). Reset forgets the local pin only; it revokes no Google account and releases no license. Same current person and the
 * live right are checked before and after the delegated call; a change in between is answered as stale, audited, and says to read the status again.
 *
 * Limits. A check and the call it guards are two steps, not one atomic action; a status request that has left cannot be called back. Nothing here has been run.
 */
final class BrokerConnectionHandler {

	private const TOOLS = array(
		'connections-source-select' => 'select',
		'connections-source-sync'   => 'sync',
		'connections-source-repair' => 'repair',
		'connections-source-reset'  => 'reset',
	);

	private const SOURCES = array( 'direct', 'central' );

	/**
	 * Creates the handler.
	 *
	 * @param ConnectionServices $connections The connections facade (its broker parts).
	 */
	public function __construct( private readonly ConnectionServices $connections ) {
	}

	/**
	 * Runs one tool.
	 *
	 * @param string               $tool The tool name.
	 * @param array<string, mixed> $args The validated input.
	 * @param bool                 $dry  Whether the call is a dry run.
	 */
	public function call( string $tool, array $args, bool $dry ): Outcome {
		$broker = $this->connections->broker;

		if ( null === $broker ) {
			return Outcome::refused( Outcome::UNAVAILABLE );
		}

		if ( 'connections-source-status' === $tool ) {
			return $this->status( $broker );
		}

		return isset( self::TOOLS[ $tool ] ) ? $this->mutate( $broker, self::TOOLS[ $tool ], $args, $dry ) : Outcome::refused( Outcome::UNAVAILABLE );
	}

	/**
	 * The local, secret-free status.
	 *
	 * @param BrokerServices $broker The broker parts.
	 */
	private function status( BrokerServices $broker ): Outcome {
		$user = get_current_user_id();
		$snap = $user < 1 ? null : $broker->management->snapshot();

		if ( $user < 1 ) {
			return Outcome::refused( Outcome::FORBIDDEN );
		}

		if ( null === $snap ) {
			return $broker->management->allowed() ? Outcome::refused( Outcome::UNAVAILABLE, array(), false, 'state_changed' ) : Outcome::refused( Outcome::FORBIDDEN );
		}

		$pin   = $snap['pin'];
		$state = null === $pin ? null : array(
			'saved'           => true,
			'local'           => true === ( $pin['local'] ?? false ),
			'central_enabled' => true === ( $pin['google_enabled'] ?? false ),
			'observed_at'     => Views::time( (int) ( $pin['observed_at'] ?? 0 ) ),
			'mappings'        => array_map(
				static fn ( array $mapping ): array => array(
					'provider' => (string) $mapping['provider'],
					'state'    => (string) $mapping['state'],
					'property' => (string) $mapping['property_id'],
					'label'    => null === $mapping['property_label'] ? null : (string) $mapping['property_label'],
				),
				(array) ( $pin['mappings'] ?? array() )
			),
		);

		// The snapshot and the projection ran callbacks: nothing is returned unless the same current person still holds the management right.
		if ( get_current_user_id() !== $user || ! $broker->management->allowed() ) {
			return Outcome::refused( Outcome::FORBIDDEN );
		}

		return Outcome::read(
			array(
				'source' => array(
					'state'        => $snap['status'],
					'readable'     => self::readable( $snap['status'] ),
					'backend'      => $snap['backend'],
					'epoch'        => $snap['epoch'],
					'revision'     => $snap['revision'],
					'installation' => $snap['installation'],
					'pin'          => $state,
					'note'         => 'Local saved state only: nothing was requested from the central service, and the pin is the last saved synchronization, not proof that anything is current there now.',
				),
			)
		);
	}

	/**
	 * One mutation, or its dry-run preview.
	 *
	 * @param BrokerServices       $broker The broker parts.
	 * @param string               $op     "select", "sync", "repair" or "reset".
	 * @param array<string, mixed> $args   The validated input.
	 * @param bool                 $dry    Whether the call is a dry run.
	 */
	private function mutate( BrokerServices $broker, string $op, array $args, bool $dry ): Outcome {
		$management = $broker->management;
		$user       = get_current_user_id();
		$epoch      = $args['expected_epoch'] ?? null;
		$revision   = $args['expected_revision'] ?? null;
		$source     = (string) ( $args['source'] ?? '' );

		// The shape (the generation pair is not the revision of the direct configuration; both parts are required, also for a dry run).
		if ( ( null !== $epoch && ( ! is_string( $epoch ) || 1 !== preg_match( '/^[0-9a-f]{16}$/D', $epoch ) ) ) || ! is_int( $revision ) || $revision < 0 || $revision > 2147483647 ) {
			return Outcome::refused( Outcome::INVALID, array( new Issue( 'expected_epoch', 'invalid', 'The generation pair of the source is required: its epoch (or null) and its revision.' ) ) );
		}

		if ( 'select' === $op && ! in_array( $source, self::SOURCES, true ) ) {
			return Outcome::refused( Outcome::INVALID, array( new Issue( 'source', 'invalid', 'The source is direct or central.' ) ) );
		}

		if ( in_array( $op, array( 'repair', 'reset' ), true ) && true !== ( $args['confirm'] ?? false ) ) {
			return Outcome::refused( Outcome::INVALID, array( new Issue( 'confirm', 'invalid', 'This call needs confirm:true.' ) ) );
		}

		if ( $user < 1 || ! $management->allowed() ) {
			return Outcome::refused( Outcome::FORBIDDEN );
		}

		$look = $this->local( $management, $op, $source, $epoch, $revision );

		if ( $look instanceof Outcome ) {
			return $look;
		}

		// local() ran callbacks (the snapshot reads the local installation and the row): the same positive current person with the live management right is required AGAIN before BOTH the preview and the
		// delegation. A refusal here is made before any mutating method and is not an attempt.
		if ( get_current_user_id() !== $user || ! $management->allowed() ) {
			return Outcome::refused( Outcome::STALE, array(), false, 'context_changed' );
		}

		if ( $dry ) {
			return Outcome::preview( self::preview( $op, $source, $look, $epoch, $revision ) );
		}

		$res = match ( $op ) {
			'select' => $management->select_backend( $source, $epoch, $revision ),
			'sync' => $management->sync( $epoch, $revision ),
			'repair' => $management->replace_pin( $epoch, $revision ),
			default => $management->reset_pin( $epoch, $revision ),
		};

		// The same person and the live right, after the delegated call: a change in between is not trusted.
		if ( get_current_user_id() !== $user || ! $management->allowed() ) {
			return Outcome::refused( Outcome::STALE, array(), true, 'context_changed' );
		}

		return self::answer( $op, $res );
	}

	/**
	 * The local checks before anything is delegated: the right, the readable source, the generation pair (the same pair the service compares again), and what the operation needs locally. Local reads only.
	 *
	 * @param BrokerManagement $management The management.
	 * @param string           $op         The operation.
	 * @param string           $source     The source of a select.
	 * @param string|null      $epoch      The expected epoch.
	 * @param int              $revision   The expected revision.
	 * @return array{backend: string|null, would_change: bool|null, pin: bool}|Outcome The facts, or the refusal (never an attempt).
	 */
	private function local( BrokerManagement $management, string $op, string $source, ?string $epoch, int $revision ): array|Outcome {
		$snap = $management->snapshot();

		if ( null === $snap ) {
			return $management->allowed() ? Outcome::refused( Outcome::UNAVAILABLE, array(), false, 'state_changed' ) : Outcome::refused( Outcome::FORBIDDEN );
		}

		if ( ! self::readable( $snap['status'] ) ) {
			return Outcome::refused( Outcome::BLOCKED, array(), false, 'source_unreadable' );
		}

		if ( $snap['epoch'] !== $epoch || $snap['revision'] !== $revision ) {
			return Outcome::refused( Outcome::STALE, array(), false, 'generation' );
		}

		if ( in_array( $op, array( 'sync', 'repair' ), true ) && true !== $snap['installation'] ) {
			return Outcome::refused( Outcome::UNAVAILABLE, array(), false, 'not_connected' );
		}

		return array(
			'backend'      => $snap['backend'],
			'would_change' => match ( $op ) {
				'select' => $snap['backend'] !== $source,
				'reset' => null !== $snap['pin'],
				default => null,
			},
			'pin'          => null !== $snap['pin'],
		);
	}

	/**
	 * The preview of a dry run: what the call would do, from the local checks only.
	 *
	 * @param string                                                          $op       The operation.
	 * @param string                                                          $source   The source of a select.
	 * @param array{backend: string|null, would_change: bool|null, pin: bool} $look     The local facts.
	 * @param string|null                                                     $epoch    The epoch.
	 * @param int                                                             $revision The revision.
	 * @return array<string, mixed>
	 */
	private static function preview( string $op, string $source, array $look, ?string $epoch, int $revision ): array {
		$would = match ( $op ) {
			'select' => 'Would choose the ' . $source . ' source; the saved pin and the direct credentials are not touched.',
			'sync' => 'Would make ONE signed status request to the central service and then save the first pin, or refresh the pin when the status is of the same identity.',
			'repair' => 'Would make ONE signed status request to the central service and then replace the saved pin with the identity that status states.',
			default => 'Would forget the saved central pin locally; nothing would be sent, and no Google account or license would be removed.',
		};

		return array(
			'dry_run'       => true,
			'operation'     => $op,
			'checked'       => 'local',
			'remote_checks' => 'not_done',
			'generation'    => array(
				'epoch'    => $epoch,
				'revision' => $revision,
			),
			'backend'       => $look['backend'],
			'would'         => $would,
			'would_change'  => $look['would_change'],
			'note'          => 'Only local checks were made (the right, the generation pair, the confirm value and the local installation): nothing was sent, written, pinned, cached, queued or synchronized, and the central service and any mapping were not checked.',
		);
	}

	/**
	 * The outcome of a delegated call, from the closed word of the service and nothing more. A successful write is done (audited); a call that changed nothing is a read (or, when a signed status request was made, a done of count 0); a
	 * call that reached the service and was refused or failed is a refusal that is an attempt. No "written" receipt is made up.
	 *
	 * @param string                                                                                       $op  The operation.
	 * @param array{result: string, operation: string, attempted: bool, epoch: string|null, revision: int} $res What BrokerManagement answered.
	 */
	private static function answer( string $op, array $res ): Outcome {
		$code = $res['result'];
		$data = array(
			'operation'          => $op,
			'epoch'              => $res['epoch'],
			'revision'           => $res['revision'],
			'remote_status_call' => $res['attempted'],
			'note'               => self::note( $op ),
		);

		if ( Result::OK === $code ) {
			return Outcome::done( $data + array( 'result' => 'saved' ), 1 );
		}

		if ( BrokerStore::UNCHANGED === $code ) {
			$data += array(
				'result'  => 'unchanged',
				'changed' => false,
			);

			return $res['attempted'] ? Outcome::done( $data, 0 ) : Outcome::read( $data );
		}

		$status = match ( $code ) {
			Result::FORBIDDEN => Outcome::FORBIDDEN,
			Result::INVALID => Outcome::INVALID,
			Result::STALE => Outcome::STALE,
			Result::BUSY, Result::QUOTA => Outcome::BUSY,
			Result::DISABLED, Result::NOT_CONFIGURED, Result::NOT_CONNECTED => Outcome::UNAVAILABLE,
			Result::BLOCKED, Result::LOCKED, Result::INSECURE, Result::AUTH, Result::PERMISSION, BrokerStore::MISMATCH, BrokerStore::PINNED, BrokerStore::NOT_PINNED => Outcome::BLOCKED,
			default => Outcome::FAILED,
		};

		return Outcome::INVALID === $status
			? Outcome::refused( $status, array( new Issue( $code, 'invalid', 'This value was refused.' ) ), true )
			: Outcome::refused( $status, array(), true, $code );
	}

	/**
	 * What an operation did and did not do, in fixed words.
	 *
	 * @param string $op The operation.
	 */
	private static function note( string $op ): string {
		return match ( $op ) {
			'select' => 'Only the source choice changed; the saved pin, the direct credentials and the reports were not touched.',
			'sync' => 'One signed status request was made and the saved pin is the last saved synchronization, not proof that anything is current at the central service now.',
			'repair' => 'The saved pin was replaced by an explicit decision with the identity the status stated; results and queued work made under the old pin stop matching.',
			default => 'Only the saved pin was forgotten locally; no Google account or license was removed, nothing was sent, and the backend choice is unchanged.',
		};
	}

	/**
	 * Whether a store state word is a readable one.
	 *
	 * @param string $status The state word of the store.
	 */
	private static function readable( string $status ): bool {
		return BrokerStore::DEFAULT === $status || BrokerStore::PRESENT === $status;
	}
}
