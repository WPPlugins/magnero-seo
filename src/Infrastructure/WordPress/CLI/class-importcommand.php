<?php
/**
 * The import commands: sources, previews, and the life of an operation.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\CLI;

use Closure;
use MagneroSEO\Domain\CLI\Answer;
use MagneroSEO\Domain\CLI\Input;
use MagneroSEO\Domain\CLI\PortabilityAnswer;
use MagneroSEO\Domain\Portability\Capacity;
use MagneroSEO\Domain\Portability\Operation;
use MagneroSEO\Domain\Portability\Provider;
use MagneroSEO\Infrastructure\WordPress\Portability\Services;

/**
 * Every method is one call of the same facade the Data screen and the MCP tools call (Portability\Services), for the acting user, and nothing else:
 *
 *  - providers, mapping: what each source has, and what each of its values becomes (a read);
 *  - preview: a DURABLE, authorised preview of one part of a source (posts, terms or settings) is stored by the engine, with an identifier, a digest and a revision, and the field
 *    loss report of its items. It is never an import: nothing is written to the site, the answer says so, and only confirm writes. There is no validation-only dry run in the
 *    facade, so none is made up here: a preview is a stored record that expires, and it is the only way to see what a write would do;
 *  - step: the preview of the NEXT part of a large job, made by the SERVER from the stored operation of the part before it: the one call of the facade that the Data screen and the MCP
 *    tool make too (Services::import_next), with the identifier of that finished part and the digest and the revision of it that the caller read, and, when the part left entries
 *    unresolved, --acknowledge-unresolved. The command reads nothing of the operation and rebuilds nothing: no cursor, source, mode, document list, taxonomy or file is taken from the
 *    command line or from the public projection, so a part cannot be skipped or asked with other settings, and a part that was not confirmed and finished (a preview, a running,
 *    cancelled, rolled back or released one) is refused by the facade with a fixed reason, never continued. Each call that gets as far as the planner stores one more durable preview
 *    (not idempotent: nothing links two previews of the same part); a stretch with nothing to write is stored as a scan-only preview that is confirmed to go on;
 *  - csv-upload, csv-status, csv-preview, csv-discard, settings-preview: the file of the CSV family and the settings file, read from the standard input only (--input=-), after the
 *    right of the kind was proved, with the cap of the kind and one byte more; the facade's own readers parse and bound them;
 *  - confirm: writes exactly the preview whose digest and revision are given (a stale one is refused); resume continues a run that stopped; cancel stops an operation;
 *  - rollback-preview: what a rollback would do now (a read); rollback and release need --yes and fail without it, with no prompt, because a command that runs unattended
 *    never asks;
 *  - status, history: the operations the person may manage and the short history (reads).
 *
 * Whether it is the finished run or the stopped one, the clean one or the one with failures, is told by the status and the exit code (see PortabilityAnswer and ExitCode): a
 * preview is "ok" only as a stored preview, and a run with failed, conflicting, blocked or uncertain objects is never printed as a success.
 */
final class ImportCommand {

	/**
	 * Creates the command.
	 *
	 * @param Runner             $runner  The runner.
	 * @param PortabilityGateway $gateway The door to the facade.
	 */
	public function __construct( private readonly Runner $runner, private readonly PortabilityGateway $gateway ) {
	}

	/**
	 * Lists the sources the site has.
	 *
	 * @param array<mixed> $args  The positional arguments.
	 * @param array<mixed> $assoc The associative arguments.
	 */
	public function providers( array $args, array $assoc ): void {
		$this->runner->run(
			'import providers',
			$args,
			$assoc,
			array(),
			0,
			fn ( Input $in, int $user ): Closure => fn (): Answer => $this->rows(
				$this->gateway->call( 'import providers', PortabilityAnswer::READ, fn ( Services $services ): array => $services->providers( $user ) ),
				'providers',
				static fn ( mixed $given ): array => PortabilityAnswer::provider_rows( $given )
			)
		);
	}

	/**
	 * Shows the documented mapping of a source.
	 *
	 * @param array<mixed> $args  The positional arguments.
	 * @param array<mixed> $assoc The associative arguments.
	 */
	public function mapping( array $args, array $assoc ): void {
		$this->runner->run(
			'import mapping',
			$args,
			$assoc,
			array( 'provider' ),
			0,
			function ( Input $in, int $user ): Closure {
				$provider = $in->word( 'provider', Provider::ALL, null, true );

				return fn (): Answer => $this->rows(
					$this->gateway->call( 'import mapping', PortabilityAnswer::READ, fn ( Services $services ): array => $services->mapping( $user, (string) $provider ) ),
					'rows',
					static fn ( mixed $given ): array => PortabilityAnswer::mapping_rows( $given )
				);
			}
		);
	}

	/**
	 * Stores a preview of one part of a source.
	 *
	 * @param array<mixed> $args  The positional arguments.
	 * @param array<mixed> $assoc The associative arguments.
	 */
	public function preview( array $args, array $assoc ): void {
		$this->runner->run(
			'import preview',
			$args,
			$assoc,
			array( 'provider', 'scope', 'mode', 'targets', 'accept-semantic', 'taxonomy', 'after' ),
			0,
			function ( Input $in, int $user ): Closure {
				$provider = $in->word( 'provider', Provider::ALL, null, true );
				$scope    = $in->word( 'scope', array( Provider::SCOPE_POSTS, Provider::SCOPE_TERMS, Provider::SCOPE_SETTINGS ), null, true );
				$mode     = $in->word( 'mode', Provider::MODES, Provider::KEEP );
				$targets  = $in->words( 'targets', Provider::TARGETS, array( Provider::TARGET_SEO, Provider::TARGET_FOCUS ) );
				$accept   = $in->flag( 'accept-semantic' );
				$taxonomy = $in->slug( 'taxonomy' );
				$after    = $in->int( 'after', 0, 2147483647, 0 );

				if ( Provider::SCOPE_TERMS === $scope && ! $in->has( 'taxonomy' ) ) {
					$in->issue( 'taxonomy', 'missing' );
				}

				if ( null !== $scope && Provider::SCOPE_TERMS !== $scope && $in->has( 'taxonomy' ) ) {
					$in->issue( 'taxonomy', 'not_for_scope' );
				}

				return fn (): Answer => $this->gateway->call(
					'import preview',
					PortabilityAnswer::PREVIEW,
					fn ( Services $services ): array => $services->preview_import(
						$user,
						(string) $provider,
						(string) $scope,
						array(
							'mode'            => $mode,
							'accept_semantic' => $accept,
							'targets'         => $targets,
							'taxonomy'        => $taxonomy ?? '',
							'after'           => $after,
						)
					)
				);
			}
		);
	}

	/**
	 * Stores a preview of the next part of a job, made by the server from the finished operation before it (its digest and its revision are the acknowledgment).
	 *
	 * @param array<mixed> $args  The positional arguments.
	 * @param array<mixed> $assoc The associative arguments.
	 */
	public function step( array $args, array $assoc ): void {
		$this->runner->run(
			'import step',
			$args,
			$assoc,
			array( 'digest', 'revision', 'acknowledge-unresolved' ),
			1,
			function ( Input $in, int $user ): Closure {
				$id     = $in->positional_hex( 0, 'operation', 32 );
				$digest = $in->hex( 'digest', 32, true );

				if ( ! $in->has( 'revision' ) ) {
					$in->issue( 'revision', 'missing' );
				}

				$revision = $in->int( 'revision', 1, 2147483647, 0 );
				$ack      = $in->flag( 'acknowledge-unresolved' );

				return fn (): Answer => $this->stepped( $user, (string) $id, (string) $digest, $revision, $ack );
			}
		);
	}

	/**
	 * Keeps the rows of a CSV file for a preview.
	 *
	 * @param array<mixed> $args  The positional arguments.
	 * @param array<mixed> $assoc The associative arguments.
	 */
	public function csv_upload( array $args, array $assoc ): void {
		$this->runner->run(
			'import csv-upload',
			$args,
			$assoc,
			array( 'input', 'name' ),
			0,
			function ( Input $in, int $user ): Closure {
				$in->word( 'input', array( '-' ), null, true );

				$name = (string) $in->text( 'name', '/^[A-Za-z0-9._\- ]{1,80}$/D', 'stdin.csv' );

				return fn (): Answer => $this->gateway->with_payload(
					'import csv-upload',
					PortabilityAnswer::STORE,
					Operation::KIND_CSV,
					$user,
					Capacity::CSV_BYTES,
					fn ( Services $services, string $bytes ): array => $services->csv_upload( $user, $bytes, $name )
				);
			}
		);
	}

	/**
	 * Shows what upload waits (without a value of any row).
	 *
	 * @param array<mixed> $args  The positional arguments.
	 * @param array<mixed> $assoc The associative arguments.
	 */
	public function csv_status( array $args, array $assoc ): void {
		$this->runner->run(
			'import csv-status',
			$args,
			$assoc,
			array(),
			0,
			fn ( Input $in, int $user ): Closure => fn (): Answer => $this->gateway->call( 'import csv-status', PortabilityAnswer::READ, fn ( Services $services ): array => $services->csv_status( $user ) )
		);
	}

	/**
	 * Stores a preview of a part of the waiting CSV file.
	 *
	 * @param array<mixed> $args  The positional arguments.
	 * @param array<mixed> $assoc The associative arguments.
	 */
	public function csv_preview( array $args, array $assoc ): void {
		$this->runner->run(
			'import csv-preview',
			$args,
			$assoc,
			array( 'upload', 'offset', 'mode' ),
			0,
			function ( Input $in, int $user ): Closure {
				$upload = $in->hex( 'upload', 32, true );
				$offset = $in->int( 'offset', 0, Capacity::CSV_ROWS, 0 );
				$mode   = $in->word( 'mode', Provider::MODES, Provider::KEEP );

				return fn (): Answer => $this->gateway->call(
					'import csv-preview',
					PortabilityAnswer::PREVIEW,
					fn ( Services $services ): array => $services->csv_preview( $user, (string) $upload, $offset, (string) $mode )
				);
			}
		);
	}

	/**
	 * Drops the waiting CSV upload.
	 *
	 * @param array<mixed> $args  The positional arguments.
	 * @param array<mixed> $assoc The associative arguments.
	 */
	public function csv_discard( array $args, array $assoc ): void {
		$this->runner->run(
			'import csv-discard',
			$args,
			$assoc,
			array( 'upload' ),
			0,
			function ( Input $in, int $user ): Closure {
				$upload = $in->hex( 'upload', 32, true );

				return fn (): Answer => $this->gateway->call( 'import csv-discard', PortabilityAnswer::READ, fn ( Services $services ): array => $services->csv_discard( $user, (string) $upload ) );
			}
		);
	}

	/**
	 * Stores a preview of a settings file.
	 *
	 * @param array<mixed> $args  The positional arguments.
	 * @param array<mixed> $assoc The associative arguments.
	 */
	public function settings_preview( array $args, array $assoc ): void {
		$this->runner->run(
			'import settings-preview',
			$args,
			$assoc,
			array( 'input', 'mode' ),
			0,
			function ( Input $in, int $user ): Closure {
				$in->word( 'input', array( '-' ), null, true );

				$mode = (string) $in->word( 'mode', Provider::MODES, Provider::KEEP );

				return fn (): Answer => $this->gateway->with_payload(
					'import settings-preview',
					PortabilityAnswer::PREVIEW,
					Operation::KIND_SETTINGS,
					$user,
					Capacity::BUNDLE_BYTES,
					fn ( Services $services, string $bytes ): array => $services->preview_bundle( $user, $bytes, $mode )
				);
			}
		);
	}

	/**
	 * Shows one operation, or the operations the person may manage.
	 *
	 * @param array<mixed> $args  The positional arguments.
	 * @param array<mixed> $assoc The associative arguments.
	 */
	public function status( array $args, array $assoc ): void {
		$this->runner->run(
			'import status',
			$args,
			$assoc,
			array(),
			1,
			function ( Input $in, int $user ): Closure {
				$id = $in->positional_hex( 0, 'operation', 32, false );

				if ( null === $id ) {
					return fn (): Answer => $this->rows(
						$this->gateway->call( 'import status', PortabilityAnswer::READ, fn ( Services $services ): array => $services->operations( $user ) ),
						'operations',
						static fn ( mixed $given ): array => PortabilityAnswer::operation_rows( $given )
					);
				}

				return fn (): Answer => $this->item_rows(
					$this->gateway->call( 'import status', PortabilityAnswer::READ, fn ( Services $services ): array => $services->operation( $user, $id ) )
				);
			}
		);
	}

	/**
	 * Shows the short history of finished operations.
	 *
	 * @param array<mixed> $args  The positional arguments.
	 * @param array<mixed> $assoc The associative arguments.
	 */
	public function history( array $args, array $assoc ): void {
		$this->runner->run(
			'import history',
			$args,
			$assoc,
			array(),
			0,
			fn ( Input $in, int $user ): Closure => fn (): Answer => $this->rows(
				$this->gateway->call( 'import history', PortabilityAnswer::READ, fn ( Services $services ): array => $services->history( $user ) ),
				'history',
				static fn ( mixed $given ): array => PortabilityAnswer::history_rows( $given )
			)
		);
	}

	/**
	 * Confirms exactly one stored preview and runs it.
	 *
	 * @param array<mixed> $args  The positional arguments.
	 * @param array<mixed> $assoc The associative arguments.
	 */
	public function confirm( array $args, array $assoc ): void {
		$this->runner->run(
			'import confirm',
			$args,
			$assoc,
			array( 'digest', 'revision' ),
			1,
			function ( Input $in, int $user ): Closure {
				$id     = $in->positional_hex( 0, 'operation', 32 );
				$digest = $in->hex( 'digest', 32, true );

				if ( ! $in->has( 'revision' ) ) {
					$in->issue( 'revision', 'missing' );
				}

				$revision = $in->int( 'revision', 0, 2147483647, 0 );

				return fn (): Answer => $this->gateway->call(
					'import confirm',
					PortabilityAnswer::APPLY,
					fn ( Services $services ): array => $services->confirm( $user, (string) $id, (string) $digest, $revision )
				);
			}
		);
	}

	/**
	 * Continues a run that stopped.
	 *
	 * @param array<mixed> $args  The positional arguments.
	 * @param array<mixed> $assoc The associative arguments.
	 */
	public function resume( array $args, array $assoc ): void {
		$this->lifecycle( 'import resume', $args, $assoc, PortabilityAnswer::APPLY, false, static fn ( Services $services, int $user, string $id ): array => $services->resume( $user, $id ) );
	}

	/**
	 * Stops an operation.
	 *
	 * @param array<mixed> $args  The positional arguments.
	 * @param array<mixed> $assoc The associative arguments.
	 */
	public function cancel( array $args, array $assoc ): void {
		$this->lifecycle( 'import cancel', $args, $assoc, PortabilityAnswer::CANCEL, false, static fn ( Services $services, int $user, string $id ): array => $services->cancel( $user, $id ) );
	}

	/**
	 * Shows what a rollback would do now.
	 *
	 * @param array<mixed> $args  The positional arguments.
	 * @param array<mixed> $assoc The associative arguments.
	 */
	public function rollback_preview( array $args, array $assoc ): void {
		$this->lifecycle( 'import rollback-preview', $args, $assoc, PortabilityAnswer::READ, false, static fn ( Services $services, int $user, string $id ): array => $services->rollback_preview( $user, $id ) );
	}

	/**
	 * Takes back what an operation wrote.
	 *
	 * @param array<mixed> $args  The positional arguments.
	 * @param array<mixed> $assoc The associative arguments.
	 */
	public function rollback( array $args, array $assoc ): void {
		$this->lifecycle( 'import rollback', $args, $assoc, PortabilityAnswer::UNDO, true, static fn ( Services $services, int $user, string $id ): array => $services->rollback( $user, $id ) );
	}

	/**
	 * Gives up the rollback of an operation on purpose.
	 *
	 * @param array<mixed> $args  The positional arguments.
	 * @param array<mixed> $assoc The associative arguments.
	 */
	public function release( array $args, array $assoc ): void {
		$this->lifecycle( 'import release', $args, $assoc, PortabilityAnswer::RELEASE, true, static fn ( Services $services, int $user, string $id ): array => $services->release( $user, $id ) );
	}

	/**
	 * A command that names one operation and asks one call of the facade about it.
	 *
	 * @param string       $command   The command.
	 * @param array<mixed> $args      The positional arguments.
	 * @param array<mixed> $assoc     The associative arguments.
	 * @param string       $intent    The intent of PortabilityAnswer.
	 * @param bool         $needs_yes Whether the command is destructive and fails without --yes.
	 * @param Closure      $call      Asks the facade.
	 *
	 * @phpstan-param Closure(Services, int, string): array<string, mixed> $call
	 */
	private function lifecycle( string $command, array $args, array $assoc, string $intent, bool $needs_yes, Closure $call ): void {
		$this->runner->run(
			$command,
			$args,
			$assoc,
			$needs_yes ? array( 'yes' ) : array(),
			1,
			function ( Input $in, int $user ) use ( $command, $intent, $needs_yes, $call ): Closure {
				$id = $in->positional_hex( 0, 'operation', 32 );

				if ( $needs_yes && ! $in->flag( 'yes' ) ) {
					$in->issue( 'yes', 'confirmation_required' );
				}

				return fn (): Answer => $this->gateway->call( $command, $intent, fn ( Services $services ): array => $call( $services, $user, (string) $id ) );
			}
		);
	}

	/**
	 * Previews the next part of a job: the one call of the facade that makes it from the stored operation of the part before it (Services::import_next), and nothing else. The facade reads
	 * that operation with the rights of the acting user and judges, in this order, its kind and its status (only a part that was confirmed and finished continues), the digest and the
	 * revision the caller read, what it stored (the source, the mode, the documents, the taxonomy, the file, the place the part ended at and the counts of what it looked at: all of it
	 * strictly, never repaired) and the acknowledgment of what stays unresolved. Nothing of that is read, rebuilt or decided here, and no value of the request, no cursor and no file
	 * identifier is sent. What the answer says is what PortabilityAnswer makes of the facade's: a stored preview ("preview_stored"; a scan-only part, which holds no object, writes nothing and
	 * is confirmed only to go on, is told apart in a warning), or a refusal with the fixed word of the facade ("reason") and, for entries left unresolved, their counts ("unresolved":
	 * numbers only) in the data. The check of the operation and the store of the new preview are separate questions asked one after the other: a change between them can be missed
	 * and nothing here proves that a call is made only once.
	 *
	 * @param int    $user        The acting user.
	 * @param string $id          The finished operation whose next part is asked for.
	 * @param string $digest      Its digest, as it was read.
	 * @param int    $revision    Its revision, as it was read.
	 * @param bool   $acknowledge Whether the caller acknowledges that what it left unresolved stays so.
	 */
	private function stepped( int $user, string $id, string $digest, int $revision, bool $acknowledge ): Answer {
		$answer = $this->gateway->call(
			'import step',
			PortabilityAnswer::PREVIEW,
			fn ( Services $services ): array => $services->import_next( $user, $id, $digest, $revision, $acknowledge )
		);

		if ( ! $answer->succeeded() ) {
			return $answer;
		}

		$warnings  = array(
			array(
				'code'    => 'continues_operation',
				'message' => 'This is the next part of an earlier operation. Each part has its own preview, digest and revision, and is confirmed on its own; calling this again stores another preview.',
			),
		);
		$operation = is_array( $answer->data['operation'] ?? null ) ? $answer->data['operation'] : array();
		$proceed   = is_array( $operation['proceed'] ?? null ) ? $operation['proceed'] : array();

		if ( true === ( $proceed['scan'] ?? false ) ) {
			$warnings[] = array(
				'code'    => 'scan_only_part',
				'message' => 'Nothing in this stretch needed a write, so the stored preview is a scan-only part: it holds no object, writes nothing and is confirmed (with its digest and revision) only to go on. Read its counts before you confirm it.',
			);
		}

		return $answer->with_warnings( $warnings );
	}

	/**
	 * An answer with the rows of a list of the facade answer.
	 *
	 * @param Answer  $answer The answer.
	 * @param string  $key    The key of the list in the data of the answer.
	 * @param Closure $rows   Makes the table of the list.
	 *
	 * @phpstan-param Closure(mixed): array{columns: list<string>, rows: list<array<string, mixed>>} $rows
	 */
	private function rows( Answer $answer, string $key, Closure $rows ): Answer {
		if ( ! $answer->succeeded() ) {
			return $answer;
		}

		$table = $rows( $answer->data[ $key ] ?? array() );

		return $answer->with_rows( $table['columns'], $table['rows'] );
	}

	/**
	 * An answer with the rows of the items of the operation it shows.
	 *
	 * @param Answer $answer The answer.
	 */
	private function item_rows( Answer $answer ): Answer {
		if ( ! $answer->succeeded() ) {
			return $answer;
		}

		$table = PortabilityAnswer::item_rows( $answer->data['operation'] ?? array() );

		return $answer->with_rows( $table['columns'], $table['rows'] );
	}
}
