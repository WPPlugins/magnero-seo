<?php
/**
 * The translation of an answer of the Portability facade into an answer of the command line.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\CLI;

use MagneroSEO\Domain\Portability\Code;
use MagneroSEO\Domain\Portability\Operation;

/**
 * The one place that decides what a facade answer means on the command line. The facade (Portability\Services) answers a plain array: a status (ok, partial, continue,
 * refused, failed), a code word, a fixed sentence, and the projection of the operation for the viewer. This class adds no rule and reads nothing but that array:
 *
 *  - a preview is "ok" only as a stored preview (the code says "preview_stored", the sentence says that nothing was written), never as an import;
 *  - a confirm or a resume that finishes is "ok" only when no object is uncertain, in conflict, blocked or failed; otherwise it is "completed_with_failures" (exit 11);
 *  - a run that stopped on its budget is "partial" (exit 10) with the way to resume it;
 *  - a rollback that left fields (a conflict, a partial undo, a failure) is "completed_with_failures" with the code "rollback_incomplete";
 *  - a refusal keeps the word of the facade and is sorted the way the MCP tools sort it: not allowed (denied), not found, stale, busy or blocked (refused), unavailable, and
 *    everything else is invalid input.
 *
 * What the operation shows is what the facade projected for this viewer (no raw operation is ever read here), and the identifiers, the counts and the cursor are copied from it.
 */
final class PortabilityAnswer {

	public const READ    = 'read';
	public const PREVIEW = 'preview';
	public const APPLY   = 'apply';
	public const UNDO    = 'undo';
	public const CANCEL  = 'cancel';
	public const RELEASE = 'release';
	public const STORE   = 'store';
	public const EXPORT  = 'export';

	private const FORBIDDEN = array( Code::NOT_PERMITTED, Code::FORBIDDEN );
	private const MISSING   = array( Code::NOT_FOUND, Code::OBJECT_MISSING, Code::UPLOAD_GONE, Code::REVISION_NOT_FOUND, Code::PROVIDER_ABSENT );
	private const STALE     = array( Code::DIGEST_MISMATCH, Code::REVISION_MISMATCH, Code::STALE_FIELD, Code::REVISION_STALE );
	private const BUSY      = array( Code::BUSY, Code::CLAIM_TOO_RECENT );
	private const BLOCKED   = array( Code::WRONG_STATUS, Code::PREVIEW_EXPIRED, Code::LEDGER_FULL, Code::LEDGER_BLOCKED, Code::WRONG_BLOG, Code::BLOCKED_DOCUMENT, Code::FUTURE_DOCUMENT, Code::CORRUPT_DOCUMENT, Code::DUPLICATE_ROWS, Code::SCHEMA_UNAVAILABLE, Code::NOTHING_TO_DO, Code::CAPACITY, Code::SCAN_LIMIT, Code::SCHEMA_OVER, Code::REVISION_OMITTED );

	/**
	 * The counts that make a finished run a run with failures.
	 */
	private const RUN_FAILURES  = array( 'uncertain', 'conflict', 'blocked', 'failed' );
	private const UNDO_FAILURES = array( 'undo_partial', 'undo_conflict', 'undo_failed' );

	/**
	 * The answer of the command line for an answer of the facade.
	 *
	 * @param string               $command The command, for example "import confirm".
	 * @param array<string, mixed> $facade  What the facade answered.
	 * @param string               $intent  What the command meant to do: one of the constants of this class.
	 */
	public static function from( string $command, array $facade, string $intent ): Answer {
		$status  = is_string( $facade['status'] ?? null ) ? $facade['status'] : '';
		$code    = is_string( $facade['code'] ?? null ) ? $facade['code'] : '';
		$message = is_string( $facade['message'] ?? null ) ? $facade['message'] : '';
		$parts   = self::parts( $facade );

		if ( 'ok' === $status ) {
			return self::succeeded( $command, $facade, $intent, $parts );
		}

		if ( 'continue' === $status ) {
			return Answer::of( $command, Answer::MORE, $code, '' === $message ? 'Nothing was stored in this part, and there is more to look at.' : $message, $parts );
		}

		if ( 'partial' === $status ) {
			return Answer::of( $command, Answer::PARTIAL, '' === $code ? 'run_stopped' : $code, '' === $message ? 'The run stopped on purpose. Resume it to continue.' : $message, $parts );
		}

		if ( 'failed' === $status ) {
			return Answer::of( $command, Answer::FAILED, $code, '' === $message ? 'The service could not finish or prove the result.' : $message, $parts );
		}

		if ( 'refused' !== $status ) {
			return Answer::of( $command, Answer::FAILED, 'unexpected_answer', 'The service gave an answer this command does not know. Nothing is claimed.', $parts );
		}

		$said = '' === $message ? Code::message( $code ) : $message;

		return Answer::of( $command, self::refusal( $code ), $code, '' === $said ? 'The request was refused.' : $said, $parts );
	}

	/**
	 * The answer of an export: the file the facade made is the payload of the answer (and only of it), and the place the next file continues after is the cursor.
	 *
	 * @param string               $command The command, for example "export settings".
	 * @param array<string, mixed> $facade  What the facade answered.
	 * @param string               $key     The key of the file in the answer ("json" for the settings file, "csv" for the CSV file).
	 * @param string               $cursor  The name of the cursor in the answer, the name of the flag that takes it (without the dashes, with underscores).
	 */
	public static function exported( string $command, array $facade, string $key, string $cursor ): Answer {
		$payload = is_string( $facade[ $key ] ?? null ) ? $facade[ $key ] : '';
		$next    = $facade['next_after'] ?? null;

		unset( $facade[ $key ], $facade['next_after'] );

		$answer = self::from( $command, $facade, self::EXPORT );

		if ( ! $answer->succeeded() ) {
			return $answer;
		}

		if ( '' === $payload ) {
			return Answer::of( $command, Answer::FAILED, 'no_content', 'The service answered without a file. Nothing is claimed.' );
		}

		$answer = $answer->with_payload( $payload );

		return is_int( $next ) && $next > 0 ? $answer->with_next( array( $cursor => $next ) ) : $answer;
	}

	/**
	 * The rows of the list of the operations the viewer may manage.
	 *
	 * @param mixed $operations The "operations" of the facade answer (projections).
	 * @return array{columns: list<string>, rows: list<array<string, mixed>>}
	 */
	public static function operation_rows( mixed $operations ): array {
		$rows = array();

		foreach ( is_array( $operations ) ? $operations : array() as $operation ) {
			if ( ! is_array( $operation ) ) {
				continue;
			}

			$counts = is_array( $operation['counts'] ?? null ) ? $operation['counts'] : array();
			$rows[] = array(
				'id'        => $operation['id'] ?? '',
				'kind'      => $operation['kind'] ?? '',
				'status'    => $operation['status'] ?? '',
				'provider'  => $operation['provider'] ?? '',
				'mine'      => $operation['mine'] ?? false,
				'created'   => $operation['created'] ?? '',
				'updated'   => $operation['updated'] ?? '',
				'objects'   => $counts['objects'] ?? 0,
				'applied'   => $counts['applied'] ?? 0,
				'uncertain' => $counts['uncertain'] ?? 0,
				'conflict'  => $counts['conflict'] ?? 0,
				'blocked'   => $counts['blocked'] ?? 0,
				'failed'    => $counts['failed'] ?? 0,
				'code'      => $operation['code'] ?? '',
			);
		}

		return array(
			'columns' => array( 'id', 'kind', 'status', 'provider', 'mine', 'created', 'updated', 'objects', 'applied', 'uncertain', 'conflict', 'blocked', 'failed', 'code' ),
			'rows'    => $rows,
		);
	}

	/**
	 * The rows of the items of one operation (no value of a field: the values are in the JSON document, as the facade projected them for the viewer).
	 *
	 * @param mixed $operation The "operation" of the facade answer (a projection).
	 * @return array{columns: list<string>, rows: list<array<string, mixed>>}
	 */
	public static function item_rows( mixed $operation ): array {
		$rows = array();

		foreach ( is_array( $operation ) && is_array( $operation['items'] ?? null ) ? $operation['items'] : array() as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$rows[] = array(
				'index'       => $item['index'] ?? 0,
				'target'      => $item['target'] ?? '',
				'object_type' => $item['object_type'] ?? '',
				'object_id'   => $item['object_id'] ?? 0,
				'key'         => $item['key'] ?? '',
				'state'       => $item['state'] ?? '',
				'undo'        => $item['undo'] ?? '',
				'code'        => $item['code'] ?? '',
				'visible'     => $item['visible'] ?? '',
			);
		}

		return array(
			'columns' => array( 'index', 'target', 'object_type', 'object_id', 'key', 'state', 'undo', 'code', 'visible' ),
			'rows'    => $rows,
		);
	}

	/**
	 * The rows of the sources the site has.
	 *
	 * @param mixed $providers The "providers" of the facade answer.
	 * @return array{columns: list<string>, rows: list<array<string, mixed>>}
	 */
	public static function provider_rows( mixed $providers ): array {
		$rows = array();

		foreach ( is_array( $providers ) ? $providers : array() as $provider ) {
			if ( ! is_array( $provider ) ) {
				continue;
			}

			$rows[] = array(
				'provider'  => $provider['provider'] ?? '',
				'label'     => $provider['label'] ?? '',
				'posts'     => $provider['posts'] ?? false,
				'terms'     => $provider['terms'] ?? false,
				'settings'  => $provider['settings'] ?? false,
				'redirects' => $provider['redirects'] ?? false,
			);
		}

		return array(
			'columns' => array( 'provider', 'label', 'posts', 'terms', 'settings', 'redirects' ),
			'rows'    => $rows,
		);
	}

	/**
	 * The rows of the documented mapping of a source.
	 *
	 * @param mixed $mapping The "rows" of the facade answer.
	 * @return array{columns: list<string>, rows: list<array<string, mixed>>}
	 */
	public static function mapping_rows( mixed $mapping ): array {
		$rows = array();

		foreach ( is_array( $mapping ) ? $mapping : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$rows[] = array(
				'scope'  => $row['scope'] ?? '',
				'source' => $row['source'] ?? '',
				'target' => $row['target'] ?? '',
				'kind'   => $row['kind'] ?? '',
				'note'   => $row['note'] ?? '',
			);
		}

		return array(
			'columns' => array( 'scope', 'source', 'target', 'kind', 'note' ),
			'rows'    => $rows,
		);
	}

	/**
	 * The rows of the short history of finished operations.
	 *
	 * @param mixed $history The "history" of the facade answer (entries with short keys).
	 * @return array{columns: list<string>, rows: list<array<string, mixed>>}
	 */
	public static function history_rows( mixed $history ): array {
		$rows = array();

		foreach ( is_array( $history ) ? $history : array() as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}

			$time   = $entry['t'] ?? null;
			$rows[] = array(
				'id'        => $entry['id'] ?? '',
				'kind'      => $entry['k'] ?? '',
				'provider'  => $entry['p'] ?? '',
				'status'    => $entry['s'] ?? '',
				'finished'  => is_int( $time ) && $time > 0 ? gmdate( 'Y-m-d\TH:i:s\Z', $time ) : '',
				'objects'   => $entry['n'] ?? 0,
				'applied'   => $entry['w'] ?? 0,
				'uncertain' => $entry['x'] ?? 0,
				'conflict'  => $entry['c'] ?? 0,
				'failed'    => $entry['f'] ?? 0,
				'undone'    => $entry['u'] ?? 0,
				'released'  => $entry['r'] ?? 0,
				'losses'    => $entry['l'] ?? 0,
			);
		}

		return array(
			'columns' => array( 'id', 'kind', 'provider', 'status', 'finished', 'objects', 'applied', 'uncertain', 'conflict', 'failed', 'undone', 'released', 'losses' ),
			'rows'    => $rows,
		);
	}

	/**
	 * The status a refusal stands for.
	 *
	 * @param string $code The code word of the facade.
	 */
	private static function refusal( string $code ): string {
		return match ( true ) {
			in_array( $code, self::FORBIDDEN, true ) => Answer::DENIED,
			in_array( $code, self::MISSING, true ), in_array( $code, self::STALE, true ), in_array( $code, self::BUSY, true ), in_array( $code, self::BLOCKED, true ) => Answer::REFUSED,
			Code::UNAVAILABLE === $code => Answer::UNAVAILABLE,
			default => Answer::INVALID,
		};
	}

	/**
	 * The answer of a facade answer that is "ok".
	 *
	 * @param string               $command The command.
	 * @param array<string, mixed> $facade  What the facade answered.
	 * @param string               $intent  What the command meant to do.
	 * @param array<string, mixed> $parts   The parts of the answer.
	 */
	private static function succeeded( string $command, array $facade, string $intent, array $parts ): Answer {
		$operation = is_array( $facade['operation'] ?? null ) ? $facade['operation'] : null;
		$state     = is_array( $operation ) && is_string( $operation['status'] ?? null ) ? $operation['status'] : '';
		$counts    = is_array( $operation ) && is_array( $operation['counts'] ?? null ) ? $operation['counts'] : array();

		switch ( $intent ) {
			case self::PREVIEW:
				if ( Operation::PREVIEW === $state ) {
					return Answer::of( $command, Answer::OK, 'preview_stored', 'A preview was stored. Nothing was written. Confirm it with its digest and revision to apply it.', $parts );
				}

				return Answer::of( $command, Answer::FAILED, 'no_preview', 'The service answered without a stored preview. Nothing is claimed.', $parts );

			case self::APPLY:
				return self::applied( $command, $state, $counts, $parts );

			case self::UNDO:
				return self::undone( $command, $state, $counts, $parts );

			case self::CANCEL:
				return Answer::of( $command, Answer::OK, 'cancelled', 'The operation was stopped. What it had written can still be taken back (rollback), or given up (release).', $parts );

			case self::RELEASE:
				return Answer::of( $command, Answer::OK, 'released', 'The rollback of the operation was given up on purpose.', $parts );

			case self::STORE:
				return Answer::of( $command, Answer::OK, 'stored', 'The file was checked and kept for a preview. Nothing was written to the site.', $parts );

			case self::EXPORT:
				return Answer::of( $command, Answer::OK, 'exported', 'The file was made. Nothing on the site was changed.', $parts );

			default:
				$said = is_string( $facade['message'] ?? null ) ? $facade['message'] : '';

				return Answer::of( $command, Answer::OK, Answer::NO_CODE, '' === $said ? 'Done.' : $said, $parts );
		}
	}

	/**
	 * The answer of a confirm or a resume.
	 *
	 * @param string               $command The command.
	 * @param string               $state   The status of the operation.
	 * @param array<string, mixed> $counts  The counts of the operation.
	 * @param array<string, mixed> $parts   The parts of the answer.
	 */
	private static function applied( string $command, string $state, array $counts, array $parts ): Answer {
		if ( Operation::APPLYING === $state ) {
			return Answer::of( $command, Answer::PARTIAL, 'run_stopped', 'The run stopped on purpose before it was over. Resume it to continue; what was written is not written twice.', $parts );
		}

		if ( Operation::COMPLETED !== $state ) {
			return Answer::of( $command, Answer::REFUSED, Code::WRONG_STATUS, Code::message( Code::WRONG_STATUS ), $parts );
		}

		$bad = self::total( $counts, self::RUN_FAILURES );

		if ( $bad > 0 ) {
			return Answer::of( $command, Answer::FAILURES, 'completed_with_failures', 'The run is over, but ' . $bad . ' object(s) were not written, are uncertain, conflict or failed. See the counts and the items.', $parts );
		}

		return Answer::of( $command, Answer::OK, 'completed', 'The run is over and every object was handled.', $parts );
	}

	/**
	 * The answer of a rollback.
	 *
	 * @param string               $command The command.
	 * @param string               $state   The status of the operation.
	 * @param array<string, mixed> $counts  The counts of the operation.
	 * @param array<string, mixed> $parts   The parts of the answer.
	 */
	private static function undone( string $command, string $state, array $counts, array $parts ): Answer {
		if ( Operation::ROLLING_BACK === $state ) {
			return Answer::of( $command, Answer::PARTIAL, 'rollback_stopped', 'The rollback stopped on purpose before it was over. Run it again to continue.', $parts );
		}

		if ( Operation::ROLLED_BACK !== $state ) {
			return Answer::of( $command, Answer::REFUSED, Code::WRONG_STATUS, Code::message( Code::WRONG_STATUS ), $parts );
		}

		$bad = self::total( $counts, self::UNDO_FAILURES );

		if ( $bad > 0 ) {
			return Answer::of( $command, Answer::FAILURES, 'rollback_incomplete', 'The rollback is over, but ' . $bad . ' object(s) were only partly taken back, conflict or failed. A field that was changed since is left as it is.', $parts );
		}

		return Answer::of( $command, Answer::OK, 'rolled_back', 'The rollback is over and every field was taken back.', $parts );
	}

	/**
	 * The sum of some counts.
	 *
	 * @param array<string, mixed> $counts The counts.
	 * @param array<int, string>   $names  The names to add.
	 *
	 * @phpstan-param list<string> $names
	 */
	private static function total( array $counts, array $names ): int {
		$sum = 0;

		foreach ( $names as $name ) {
			$value = $counts[ $name ] ?? 0;
			$sum  += is_int( $value ) && $value > 0 ? $value : 0;
		}

		return $sum;
	}

	/**
	 * The parts of an answer, taken from the answer of the facade: the identifiers and the progress of the operation, the cursor, the warnings, and the rest as data.
	 *
	 * @param array<string, mixed> $facade What the facade answered.
	 * @return array<string, mixed>
	 */
	private static function parts( array $facade ): array {
		$operation = is_array( $facade['operation'] ?? null ) ? $facade['operation'] : array();
		$counts    = is_array( $operation['counts'] ?? null ) ? $operation['counts'] : array();
		$ids       = array();

		foreach ( array(
			'operation' => $operation['id'] ?? null,
			'digest'    => $operation['digest'] ?? null,
			'revision'  => $operation['revision'] ?? null,
			'upload'    => $facade['upload'] ?? null,
		) as $name => $value ) {
			if ( ( is_string( $value ) && '' !== $value ) || is_int( $value ) ) {
				$ids[ $name ] = $value;
			}
		}

		$progress = array_filter(
			array_merge(
				array(
					'status'  => $operation['status'] ?? null,
					'running' => $operation['running'] ?? null,
				),
				$counts
			),
			static fn ( mixed $value ): bool => null !== $value
		);

		$next = $operation['next'] ?? $facade['next'] ?? null;
		$data = $facade;

		unset( $data['status'], $data['code'], $data['message'], $data['warnings'], $data['next'], $data['payload'] );

		return array(
			'ids'      => $ids,
			'progress' => $progress,
			'next'     => is_array( $next ) ? $next : null,
			'warnings' => is_array( $facade['warnings'] ?? null ) ? $facade['warnings'] : array(),
			'data'     => $data,
		);
	}
}
