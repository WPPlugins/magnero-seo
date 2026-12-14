<?php
/**
 * The redirect CSV file as a service of one person: upload, status, discard, preview of a part, the next part, the export of the rules, and the cleanup of a finished job.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\Portability\Capacity;
use MagneroSEO\Domain\Portability\Code;
use MagneroSEO\Domain\Portability\Csv;
use MagneroSEO\Domain\Portability\Item;
use MagneroSEO\Domain\Portability\Operation;
use MagneroSEO\Infrastructure\WordPress\Redirects\Management;
use MagneroSEO\Infrastructure\WordPress\Redirects\Repository;

/**
 * Every method takes the person as an explicit argument (nothing asks WordPress who is signed in) and answers a plain Services-shaped array: "status" ("ok", "refused", "failed"), "code" (a fixed
 * word of Code, empty for none), "message" (its fixed sentence) and the data of the method. Whatever is about an operation is made by OperationView; the raw operation, the raw request, the definitions
 * of the upload and its option name never leave this class.
 *
 * THE RIGHT. Every path asks Rights::may_run( KIND_REDIRECTS ) for the person (never KIND_CSV: the ordinary SEO CSV right does not grant a redirect import), first, again after every read, planning or
 * encoding that can run the hooks of other plugins (the answers that carry read data, metadata included, are preceded by such a check; the answers of the engine are projected by OperationView, which
 * asks it itself, and the cleanup projects again, see CLEANUP). A person who has lost it by then gets a plain refusal that carries nothing that was read. A write
 * that was already made (a stored upload, a deleted upload, a stored preview) is NOT undone by that refusal and nothing of it is claimed in the answer. The owner rule of an upload is the owner or
 * Rights::may_manage(); the store itself never lets anybody replace the CURRENT upload of another owner (that needs an explicit discard first, also for an administrator). The right on every rule is
 * the engine's and the rule target's, at the moment of the write, as for every other operation; this class writes no rule, no option and no row.
 *
 * UPLOAD. RedirectCsv::read() reads the bytes in memory; RedirectUploadStore::put() keeps what it made, with the entitlement asked again right before each of its writes. The answer of the store is typed
 * and mapped to existing words: only a stored result carries an identifier; a database that could not be read, a row changed by somebody else and a result that could not be read back are failures of the
 * call ("failed", no identifier); a file that cannot be read is a refusal that names the line and the word of the problem (no cell).
 *
 * STATUS and the rest of the reads write and drop nothing, not even an expired upload. A CURRENT upload of somebody else gives its owner no name, identifier, count, line or rule to anybody who is
 * not the owner or a manager; the person's own, or a manager's, expired upload gives only its opaque identifier and the time it expired, so that it can be discarded. A row that is newer, damaged,
 * unreadable or of another site is told as such, never as absent, and is never touched.
 *
 * PREVIEW AND NEXT. The upload is read with the proof of the store, judged for the identifier, the owner rule and the entitlement, and only then given (the internal document, never a client list) to
 * RedirectCsvPlanner, always at offset 0 for a preview. After the planning the upload is read again and must be exactly the same document, current, still the person's to use, and the entitlement must
 * still hold, before anything is stored. next() additionally finds the operation of the part before it through the engine, asks RedirectCsvContinuation (completed, a cursor, a request and a journal that
 * are exactly what a part writes), the supplied digest, a digest recomputed from the stored operation and the supplied revision, the acknowledgment of what stays unresolved (the part's skipped records
 * and its items that were not applied, counted once, numbers only), and that the CURRENT upload is the file of that part (same identifier, name, record count, error count and the physical lines of the
 * selected records); it then plans ONLY the offset the helper gives. After the planning the part before it is found again and must be the same revision, digest and status. These are separate reads
 * and writes, NOT one atomic step and NOT idempotent: two calls at the same time can both store a preview of the same part, and a change between a read and the admission is only caught by the checks
 * above. A changed, foreign, unreadable, expired or replaced source is never guessed into a success.
 *
 * ADMISSION. A part with items goes to Engine::create(); a part whose records were all left out with records after it goes to RedirectCsvContinuation::scan_plan() and Engine::create_import_scan()
 * (the engine admits it only once ImportContinuation delegates to the redirect helper: until then it refuses it and that refusal is projected as it is). The last part with nothing to write answers the
 * planner's nothing_to_do with a safe summary (numbers) and no operation. Every engine answer is projected through OperationView::result(); this class never says that something was confirmed and never
 * gives a "can.next" of its own.
 *
 * EXPORT. A bounded keyset page of the rules through Management::export_rows() (its closure asks the right of THIS person for KIND_REDIRECTS on every page), cells already guarded by RuleRows, bytes by
 * Csv::encode() (nothing is guarded twice). A file over Capacity::CSV_BYTES is made again from the SAME place with half the rows (at most MAX_CALLS calls, down to one row), never cut inside a row and
 * never with a cursor that skips a rule; one rule that does not fit alone is refused with Code::CAPACITY. Rules stored in a form this version cannot read are not exported and their identifiers are
 * listed under "damaged".
 *
 * CLEANUP. cleanup() runs only on the projected answer of a finished, completed job whose last part wrote rules: it discards exactly the upload that part names, with the owner and entitlement
 * callbacks of the store, and ADDS "cleanup" (the store's word and state) and, when the upload is not proven gone, the warning Code::UPLOAD_UNCONFIRMED. A cleanup that fails never changes the status
 * or the code of the engine's answer, and the warnings accumulated before (recorder, history) are kept. SECURITY EXCEPTION to "the answer is preserved": the cleanup can run hooks after the first
 * projection, so the SAME EngineResult is projected again through the SAME OperationView::result(); if that withholds, the fresh withheld projection is returned with no cleanup, no detail and none of
 * the old warnings, and otherwise the fresh operation projection replaces the first one (the right on each item may have changed). No write is rolled back or claimed undone. A failed, cancelled, partial, withheld or earlier part never cleans up, and a last part with nothing to write leaves the upload for an explicit discard.
 *
 * Honest limits. Nothing here is a lock: every check is a read followed by a decision, and the real guards are the store's conditional writes and the engine's digest, revision and lease checks. No
 * statement was run: this is source only.
 */
final class RedirectCsvService {

	/**
	 * The most calls of one export: the full page and the halvings (100, 50, 25, 12, 6, 3, 1) with one to spare.
	 */
	private const MAX_CALLS = 8;

	/**
	 * The fixed base of the file name of an export (the cursor is appended, nothing else).
	 */
	private const FILE_BASE = 'magnero-seo-redirects';

	/**
	 * Creates the service.
	 *
	 * @param Engine              $engine     The engine of the operations.
	 * @param OperationView       $view       The projection of an operation for a person.
	 * @param Rights              $rights     Who may write what.
	 * @param RedirectUploadStore $uploads    The private store of the uploaded rule file.
	 * @param RedirectCsvPlanner  $planner    The planner of one part of a stored file.
	 * @param Repository          $repository The repository of the redirect rules of this site (only read here).
	 */
	public function __construct(
		private readonly Engine $engine,
		private readonly OperationView $view,
		private readonly Rights $rights,
		private readonly RedirectUploadStore $uploads,
		private readonly RedirectCsvPlanner $planner,
		private readonly Repository $repository,
	) {
	}

	/**
	 * Reads the bytes of a rule file the person sent and keeps what they hold for the previews of its parts.
	 *
	 * @param int    $user  The user who sent the file.
	 * @param string $bytes The bytes of the file (never a path or an address).
	 * @param string $name  The name the browser gave it (kept as plain characters only).
	 * @return array<string, mixed>
	 */
	public function upload( int $user, string $bytes, string $name ): array {
		if ( ! $this->entitled( $user ) ) {
			return $this->refused( Code::NOT_PERMITTED );
		}

		$table = RedirectCsv::read( $bytes );
		$data  = array(
			'columns'     => $table['columns'],
			'total'       => $table['total'],
			'error_count' => $table['error_count'],
			'errors'      => $table['errors'],
		);

		if ( ! $table['ok'] ) {
			return $this->entitled( $user ) ? $this->refused( $table['code'], $data ) : $this->refused( Code::NOT_PERMITTED );
		}

		// A file whose every record was left out has no rule to preview: nothing is stored for it.
		if ( array() === $table['rows'] ) {
			return $this->entitled( $user ) ? $this->refused( Code::NOTHING_TO_DO, $data ) : $this->refused( Code::NOT_PERMITTED );
		}

		// The store asks again right before every write and after its proven read of the row (a read that runs the hooks of other plugins stands between the first question and the write).
		$put = $this->uploads->put( $user, $name, $table, fn (): bool => $this->entitled( $user ) );

		// The read-back of the store runs hooks: the right is asked again BEFORE any answer that carries file metadata, the failures included.
		if ( ! $this->entitled( $user ) ) {
			return $this->refused( Code::NOT_PERMITTED );
		}

		if ( RedirectUploadStore::STORED !== $put['status'] ) {
			return $this->put_answer( $put['status'], $put['state'], $data );
		}

		return $this->ok(
			array(
				'upload'      => $put['id'],
				'columns'     => $table['columns'],
				'total'       => $table['total'],
				'rows'        => count( $table['rows'] ),
				'error_count' => $table['error_count'],
				'errors'      => $table['errors'],
			)
		);
	}

	/**
	 * What the waiting upload is, for its owner or a manager, without any rule. A read: it writes and drops nothing, not even an expired upload.
	 *
	 * "state": "current" (the upload is given), "expired" (the person's own, or a manager's: only "expired_upload" with the opaque identifier and the time), "foreign" (the CURRENT upload of somebody
	 * else: nothing of it is given), "absent" (proved absent, or an expired upload of somebody else), "other_site", "newer", "corrupt" or "unavailable" (the row is there and is NOT read as empty:
	 * the answer is a refusal or a failure with the word of the reason, "upload" null).
	 *
	 * @param int $user The user who asks.
	 * @return array<string, mixed>
	 */
	public function status( int $user ): array {
		if ( ! $this->entitled( $user ) ) {
			return $this->refused( Code::NOT_PERMITTED );
		}

		$snapshot = $this->uploads->inspect();

		// The right is asked again after the read: a person who lost it meanwhile gets nothing of what was read, not even its state.
		if ( ! $this->entitled( $user ) ) {
			return $this->refused( Code::NOT_PERMITTED );
		}

		$unread = $this->unread( $snapshot['state'] );

		if ( null !== $unread ) {
			return $unread + array( 'upload' => null );
		}

		$upload = $snapshot['doc'];

		if ( null === $upload ) {
			return $this->ok(
				array(
					'upload' => null,
					'state'  => RedirectUploadStore::ABSENT,
				)
			);
		}

		$usable = $this->may_use( $upload['owner'], $user );

		// The owner rule can itself run hooks (may_manage, also when it answers no): the entitlement is asked BEFORE either branch, the hiding one and the one that gives the upload.
		if ( ! $this->entitled( $user ) ) {
			return $this->refused( Code::NOT_PERMITTED );
		}

		if ( ! $usable ) {
			return $this->ok(
				array(
					'upload' => null,
					'state'  => RedirectUploadStore::CURRENT === $snapshot['state'] ? 'foreign' : RedirectUploadStore::ABSENT,
				)
			);
		}

		if ( RedirectUploadStore::CURRENT !== $snapshot['state'] ) {
			return $this->ok(
				array(
					'upload'         => null,
					'state'          => RedirectUploadStore::EXPIRED,
					'expired_upload' => array(
						'id'      => $upload['id'],
						'expires' => $upload['expires'],
					),
				)
			);
		}

		return $this->ok(
			array(
				'upload' => array(
					'id'          => $upload['id'],
					'name'        => $upload['name'],
					'at'          => $upload['at'],
					'expires'     => $upload['expires'],
					'columns'     => $upload['columns'],
					'total'       => $upload['total'],
					'rows'        => count( $upload['rows'] ),
					'error_count' => $upload['error_count'],
					'errors'      => $upload['errors'],
				),
				'state'  => RedirectUploadStore::CURRENT,
			)
		);
	}

	/**
	 * Drops the waiting upload when it is the one with this identifier and the person may discard it (its owner, or a manager).
	 *
	 * @param int    $user The user who asks.
	 * @param string $id   The identifier the upload gave.
	 * @return array<string, mixed>
	 */
	public function discard( int $user, string $id ): array {
		if ( ! $this->entitled( $user ) ) {
			return $this->refused( Code::NOT_PERMITTED );
		}

		$done = $this->uploads->discard_checked(
			$id,
			fn ( int $owner ): bool => $this->may_use( $owner, $user ),
			fn (): bool => $this->entitled( $user )
		);

		// A delete that was made is not undone by a right that is gone at the end; nothing of it is claimed.
		if ( ! $this->entitled( $user ) ) {
			return $this->refused( Code::NOT_PERMITTED );
		}

		return match ( $done['status'] ) {
			RedirectUploadStore::DISCARDED, RedirectUploadStore::GONE => $this->ok( array( 'discarded' => true ) ),
			RedirectUploadStore::OTHER => $this->refused( Code::UPLOAD_GONE ),
			RedirectUploadStore::DENIED => $this->refused( Code::NOT_PERMITTED ),
			RedirectUploadStore::BLOCKED => $this->refused( RedirectUploadStore::NEWER === $done['state'] ? Code::FUTURE_DOCUMENT : ( RedirectUploadStore::FOREIGN === $done['state'] ? Code::UNAVAILABLE : Code::CORRUPT_DOCUMENT ) ),
			RedirectUploadStore::UNAVAILABLE => $this->failed( Code::READ_FAILED ),
			RedirectUploadStore::UNCONFIRMED => $this->failed( Code::UPLOAD_UNCONFIRMED ),
			default => $this->refused( Code::STORE_FAILED ),
		};
	}

	/**
	 * Previews the FIRST part of the waiting file (the offset is never a client's value).
	 *
	 * @param int    $user      The user who asks.
	 * @param string $upload_id The identifier the upload gave.
	 * @return array<string, mixed>
	 */
	public function preview( int $user, string $upload_id ): array {
		if ( ! $this->entitled( $user ) ) {
			return $this->refused( Code::NOT_PERMITTED );
		}

		$loaded = $this->load( $user, $upload_id );

		if ( null !== $loaded['answer'] || null === $loaded['doc'] ) {
			return $loaded['answer'] ?? $this->refused( Code::UPLOAD_GONE );
		}

		$plan = $this->planner->plan( $loaded['doc'], 0 );

		// The same document, still current, still the person's, and the right still held, before anything is stored.
		$again = $this->load( $user, $upload_id );

		if ( null !== $again['answer'] || $again['doc'] !== $loaded['doc'] ) {
			return $again['answer'] ?? $this->changed();
		}

		return $this->admit( $user, $plan, '' );
	}

	/**
	 * Previews the part that follows a finished part of a file. Everything but the person, the operation, its digest and revision and the acknowledgment comes from the server.
	 *
	 * @param int    $user        The user who asks.
	 * @param string $id          The operation id of the part to continue from.
	 * @param string $digest      The digest of that operation, as it was read.
	 * @param int    $revision    The revision of that operation, as it was read.
	 * @param bool   $acknowledge Whether the caller acknowledges that the records of that part which were skipped, and its items that were not applied, stay unresolved.
	 * @return array<string, mixed>
	 */
	public function next( int $user, string $id, string $digest, int $revision, bool $acknowledge ): array {
		if ( 1 !== preg_match( '/^[0-9a-f]{32}$/D', $digest ) || $revision < 1 ) {
			return $this->refused( Code::INVALID_REQUEST );
		}

		if ( ! $this->entitled( $user ) ) {
			return $this->refused( Code::NOT_PERMITTED );
		}

		$found = $this->engine->find( $id, $user );
		$op    = $found->operation;

		if ( ! $found->is_ok() || null === $op ) {
			return $this->refused( '' === $found->code ? Code::NOT_FOUND : $found->code );
		}

		$part = RedirectCsvContinuation::continuation( $op );

		// The kind and the status are asked before the acknowledgment of the digest and the revision.
		if ( in_array( $part['reason'], array( 'not_continuable', 'not_completed' ), true ) ) {
			return $this->reason_refused( $part['reason'] );
		}

		if ( ! hash_equals( $op->digest, $digest ) ) {
			return $this->refused( Code::DIGEST_MISMATCH );
		}

		if ( Operation::digest_of( $op->kind, $op->provider, $op->request, $op->items ) !== $op->digest ) {
			return $this->refused( Code::LEDGER_BLOCKED );
		}

		if ( $revision !== $op->revision ) {
			return $this->refused( Code::REVISION_MISMATCH );
		}

		if ( ! $part['ok'] ) {
			return $this->reason_refused( $part['reason'] );
		}

		if ( self::unresolved( $op ) > 0 && ! $acknowledge ) {
			$counts = $this->unresolved_counts( $op, $user );

			return null === $counts ? $this->refused( Code::NOT_PERMITTED ) : $this->reason_refused( 'unresolved_rows', array( 'unresolved' => $counts ) );
		}

		if ( ! $this->entitled( $user ) ) {
			return $this->refused( Code::NOT_PERMITTED );
		}

		$upload_id = (string) ( $part['params']['upload'] ?? '' );
		$loaded    = $this->load( $user, $upload_id );

		if ( null !== $loaded['answer'] || null === $loaded['doc'] ) {
			return $loaded['answer'] ?? $this->refused( Code::UPLOAD_GONE );
		}

		// The upload that waits must be the file of that part: its name, its counts and the physical lines of the records the part selected.
		if ( ! self::is_file_of( $loaded['doc'], $op ) ) {
			return $this->changed();
		}

		$plan = $this->planner->plan( $loaded['doc'], $part['after'] );

		// The last look at the part it continues from and at the upload, right before anything is stored.
		$again = $this->engine->find( $id, $user );

		if ( ! $again->is_ok() || null === $again->operation ) {
			return $this->refused( '' === $again->code ? Code::NOT_PERMITTED : $again->code );
		}

		$last = $again->operation;

		if ( $last->revision !== $op->revision || Operation::COMPLETED !== $last->status || ! hash_equals( $last->digest, $op->digest ) ) {
			return $this->reason_refused( 'changed_meanwhile' );
		}

		$reloaded = $this->load( $user, $upload_id );

		if ( null !== $reloaded['answer'] || $reloaded['doc'] !== $loaded['doc'] ) {
			return $reloaded['answer'] ?? $this->changed();
		}

		return $this->admit( $user, $plan, $id );
	}

	/**
	 * One file of the redirect rules, from a place, as bytes of CSV (the same columns the import reads).
	 *
	 * @param int $user  The user who asks.
	 * @param int $after The rule ID the file continues after (0 for the beginning).
	 * @param int $limit The most rules (1 to Repository::MAX_PAGE).
	 * @return array<string, mixed>
	 */
	public function export( int $user, int $after, int $limit ): array {
		if ( ! $this->entitled( $user ) ) {
			return $this->refused( Code::NOT_PERMITTED );
		}

		if ( $after < 0 || $limit < 1 || $limit > Repository::MAX_PAGE ) {
			return $this->refused( Code::INVALID_REQUEST );
		}

		// The rule service asks the right of THIS person for the redirects on every page it reads.
		$rules = new Management( $this->repository, fn (): bool => $this->entitled( $user ) );
		$size  = $limit;

		for ( $call = 0; $call < self::MAX_CALLS; ++$call ) {
			$page = $rules->export_rows( $after, $size );

			if ( Management::OK !== $page['status'] ) {
				return Management::FORBIDDEN === $page['status'] ? $this->refused( Code::NOT_PERMITTED ) : ( Repository::SCHEMA === $page['status'] ? $this->refused( Code::SCHEMA_UNAVAILABLE ) : $this->failed( Code::READ_FAILED ) );
			}

			$cells = array_merge( array( $page['header'] ), $page['rows'] );
			$bytes = Csv::encode( $cells );

			// The same place again with half the rows: never a cut inside a row, never a cursor that skips a rule.
			if ( strlen( $bytes ) > Capacity::CSV_BYTES ) {
				if ( $size > 1 ) {
					$size = intdiv( $size, 2 );

					continue;
				}

				return $this->entitled( $user ) ? $this->refused( Code::CAPACITY ) : $this->refused( Code::NOT_PERMITTED );
			}

			// The last question after all reads and the encoding.
			if ( ! $this->entitled( $user ) ) {
				return $this->refused( Code::NOT_PERMITTED );
			}

			if ( array() === $page['rows'] && array() === $page['damaged'] && null === $page['next_after'] ) {
				return $this->refused( Code::NOTHING_TO_DO );
			}

			return $this->ok(
				array(
					'csv'        => $bytes,
					'rows'       => count( $page['rows'] ),
					'damaged'    => $page['damaged'],
					'next_after' => $page['next_after'],
					'filename'   => self::FILE_BASE . ( $after > 0 ? '-after-' . $after : '' ) . '.csv',
				)
			);
		}

		// Unreachable for a page of at most 100 rules (seven halvings reach one); no input ends the loop without an answer.
		return $this->refused( Code::CAPACITY );
	}

	/**
	 * Drops the upload of a file whose last part wrote its rules, and tells what happened next to the answer it is given. The answer of the engine is preserved: nothing but "cleanup" and, when
	 * the upload is not proven gone, a warning is added.
	 *
	 * @param EngineResult         $result The answer of the engine (the raw operation).
	 * @param int                  $user   The user who made the call.
	 * @param array<string, mixed> $out    The projected answer (OperationView::result()).
	 * @return array<string, mixed>
	 */
	public function cleanup( EngineResult $result, int $user, array $out ): array {
		$op = $result->operation;

		if ( ! $result->is_ok() || null === $op || EngineResult::OK !== ( $out['status'] ?? null ) || null === ( $out['operation'] ?? null ) || true === ( $out['withheld'] ?? false ) ) {
			return $out;
		}

		// An ordinary, finished, last part with a valid request and summary (so with items): the one case that qualifies. A scan-only part, a part with a cursor and anything the helper does not read
		// as exactly a part of a file never does.
		if ( ! RedirectCsvContinuation::handles( $op ) || Operation::COMPLETED !== $op->status || null !== $op->next || array() === $op->items || null === RedirectCsvContinuation::summary_of( $op ) ) {
			return $out;
		}

		$upload = $op->request['upload'] ?? null;

		if ( ! is_string( $upload ) || 1 !== preg_match( '/^[0-9a-f]{32}$/D', $upload ) ) {
			return $out;
		}

		$done = $this->uploads->discard_checked(
			$upload,
			fn ( int $owner ): bool => $this->may_use( $owner, $user ),
			fn (): bool => $this->entitled( $user )
		);

		// The cleanup ran hooks after the first projection: the SAME engine result goes through the SAME projection again. A person who lost the right on the operation gets the fresh withheld
		// answer and nothing else (no cleanup, no detail, none of the old warnings); otherwise the fresh operation replaces the stale one (the right on each item may have changed).
		$fresh = $this->view->result( $result, $user );

		if ( EngineResult::OK !== ( $fresh['status'] ?? null ) || null === ( $fresh['operation'] ?? null ) || true === ( $fresh['withheld'] ?? false ) ) {
			return true === ( $fresh['withheld'] ?? false ) ? $fresh : $out;
		}

		// The engine outcome (status, code) and the warnings accumulated so far (recorder, history) are kept as they were; only the operation is the fresh one.
		$out['operation'] = $fresh['operation'];
		$out['cleanup']   = array(
			'upload' => $done['status'],
			'state'  => $done['state'],
		);

		if ( ! in_array( $done['status'], array( RedirectUploadStore::DISCARDED, RedirectUploadStore::GONE, RedirectUploadStore::OTHER ), true ) ) {
			$warnings = is_array( $out['warnings'] ?? null ) ? $out['warnings'] : array();

			$warnings[]      = array(
				'code'    => Code::UPLOAD_UNCONFIRMED,
				'message' => Code::message( Code::UPLOAD_UNCONFIRMED ),
			);
			$out['warnings'] = $warnings;
		}

		return $out;
	}

	/**
	 * Whether the person may run redirect operations right now (asked live: the readers of other plugins run while it is read).
	 *
	 * Rights::may_run() is declared impure (capabilities and hooks can change between two calls), so this wrapper is impure as well: a repeated call after a read or a write is a new live
	 * answer, never a memoised one of the first call.
	 *
	 * @param int $user The user.
	 *
	 * @phpstan-impure
	 */
	private function entitled( int $user ): bool {
		return $user >= 1 && $this->rights->may_run( Operation::KIND_REDIRECTS, $user );
	}

	/**
	 * Whether the person may use an upload of this owner: the owner, or a manager.
	 *
	 * @param int $owner The owner of the upload.
	 * @param int $user  The person.
	 */
	private function may_use( int $owner, int $user ): bool {
		return $owner === $user || $this->rights->may_manage( $owner, $user );
	}

	/**
	 * The CURRENT upload with an identifier, for a person who may use it, with the right asked again after the read; otherwise the answer to give. Nothing is written.
	 *
	 * @param int    $user The user.
	 * @param string $id   The identifier.
	 * @return array{doc: array<string, mixed>|null, answer: array<string, mixed>|null}
	 */
	private function load( int $user, string $id ): array {
		$snapshot = $this->uploads->inspect();

		if ( ! $this->entitled( $user ) ) {
			return array(
				'doc'    => null,
				'answer' => $this->refused( Code::NOT_PERMITTED ),
			);
		}

		$unread = $this->unread( $snapshot['state'] );

		if ( null !== $unread ) {
			return array(
				'doc'    => null,
				'answer' => $unread,
			);
		}

		$doc = $snapshot['doc'];

		// Absent, expired (no longer within its time), another identifier, or the upload of somebody else that the person may not use: the same word, so that nothing of an upload that is not
		// theirs is told.
		if ( RedirectUploadStore::CURRENT !== $snapshot['state'] || null === $doc || ! hash_equals( $doc['id'], $id ) || ! $this->may_use( $doc['owner'], $user ) ) {
			return array(
				'doc'    => null,
				'answer' => $this->entitled( $user ) ? $this->refused( Code::UPLOAD_GONE ) : $this->refused( Code::NOT_PERMITTED ),
			);
		}

		if ( ! $this->entitled( $user ) ) {
			return array(
				'doc'    => null,
				'answer' => $this->refused( Code::NOT_PERMITTED ),
			);
		}

		return array(
			'doc'    => $doc,
			'answer' => null,
		);
	}

	/**
	 * The answer for a row that is there and cannot be read as an upload (null for the states a caller goes on with).
	 *
	 * @param string $state A state of RedirectUploadStore::inspect().
	 * @return array<string, mixed>|null
	 */
	private function unread( string $state ): ?array {
		return match ( $state ) {
			RedirectUploadStore::UNAVAILABLE => $this->failed( Code::READ_FAILED ) + array( 'state' => RedirectUploadStore::UNAVAILABLE ),
			RedirectUploadStore::NEWER => $this->refused( Code::FUTURE_DOCUMENT, array( 'state' => RedirectUploadStore::NEWER ) ),
			RedirectUploadStore::CORRUPT => $this->refused( Code::CORRUPT_DOCUMENT, array( 'state' => RedirectUploadStore::CORRUPT ) ),
			RedirectUploadStore::FOREIGN => $this->refused( Code::UNAVAILABLE, array( 'state' => 'other_site' ) ),
			default => null,
		};
	}

	/**
	 * The answer for an upload that was read twice and is not the same, or is not the file of the part: a typed failure of the call, no detail.
	 *
	 * @return array<string, mixed>
	 */
	private function changed(): array {
		return $this->failed( Code::UPLOAD_CHANGED );
	}

	/**
	 * Whether the upload is the file the stored part came from: the identifier, the name, the number of records and of left-out records, and the physical lines of the selected records.
	 *
	 * @param array<string, mixed> $upload The CURRENT upload.
	 * @param Operation            $op     The part (already accepted by RedirectCsvContinuation::continuation()).
	 */
	private static function is_file_of( array $upload, Operation $op ): bool {
		$request = $op->request;
		$rows    = $upload['rows'];
		$offset  = $request['offset'];
		$end     = $request['next_row'];

		if ( ! is_array( $rows ) || ! is_int( $offset ) || ! is_int( $end ) || $upload['id'] !== $request['upload'] || $upload['name'] !== $request['file'] ) {
			return false;
		}

		if ( count( $rows ) !== $request['file_rows'] || $upload['error_count'] !== $request['file_errors'] || $end > count( $rows ) ) {
			return false;
		}

		return array_column( array_slice( $rows, $offset, $end - $offset ), 'line' ) === $request['lines'];
	}

	/**
	 * Admits a plan: stores a part with items, journals a scan-only part, or answers the last stretch with nothing to write. Every engine answer goes through the projection.
	 *
	 * @param int    $user The user.
	 * @param Plan   $plan The plan of RedirectCsvPlanner.
	 * @param string $from The identifier of the operation it continues from, empty for the first part.
	 * @return array<string, mixed>
	 */
	private function admit( int $user, Plan $plan, string $from ): array {
		if ( ! $plan->is_ok() ) {
			if ( Code::READ_FAILED === $plan->code ) {
				return $this->entitled( $user ) ? $this->failed( Code::READ_FAILED ) : $this->refused( Code::NOT_PERMITTED );
			}

			// What a refused plan carries is never its own request: the projection makes the request and the cursor, and the one summary the last stretch answers is made from numbers only.
			$shown = $this->view->plan( Operation::KIND_REDIRECTS, '', $user, $plan );

			if ( null === $shown ) {
				return $this->refused( Code::NOT_PERMITTED );
			}

			$answer = $this->refused(
				$plan->code,
				array(
					'request' => $shown['request'],
					'next'    => $shown['next'],
				)
			);

			if ( Code::NOTHING_TO_DO === $plan->code ) {
				$answer['summary'] = self::summary_of_plan( $plan );
			}

			return $this->continued( $answer, $from );
		}

		if ( array() === $plan->items ) {
			$scan = RedirectCsvContinuation::scan_plan( $plan, $from );

			if ( null === $scan ) {
				return $this->reason_refused( 'scan_unavailable' );
			}

			return $this->continued( $this->view->result( $this->engine->create_import_scan( $user, Operation::KIND_REDIRECTS, '', $scan ), $user ), $from );
		}

		return $this->continued( $this->view->result( $this->engine->create( Operation::KIND_REDIRECTS, '', $user, $plan->items, $plan->request, $plan->next ), $user ), $from );
	}

	/**
	 * Says which part the answer continues from, and that the last stretch had nothing to write.
	 *
	 * @param array<string, mixed> $answer The answer.
	 * @param string               $from   The identifier of the operation it continues from, empty for none.
	 * @return array<string, mixed>
	 */
	private function continued( array $answer, string $from ): array {
		if ( '' === $from ) {
			return $answer;
		}

		$answer['continued_from'] = $from;

		if ( 'refused' === ( $answer['status'] ?? '' ) && Code::NOTHING_TO_DO === ( $answer['code'] ?? '' ) ) {
			$answer['reason'] = 'no_next';
		}

		return $answer;
	}

	/**
	 * The numbers a last stretch with nothing to write says (whole numbers, zero for anything missing): no rule, no line, no file name.
	 *
	 * @param Plan $plan The refused plan with the summary of the request.
	 * @return array<string, int>
	 */
	private static function summary_of_plan( Plan $plan ): array {
		$stats = is_array( $plan->request['stats'] ?? null ) ? $plan->request['stats'] : array();

		return array(
			'offset'      => self::whole( $plan->request, 'offset' ),
			'next_row'    => self::whole( $plan->request, 'next_row' ),
			'file_rows'   => self::whole( $plan->request, 'file_rows' ),
			'file_errors' => self::whole( $plan->request, 'file_errors' ),
			'looked_at'   => self::whole( $stats, 'rules' ),
			'unchanged'   => self::whole( $stats, 'unchanged' ),
			'refused'     => self::whole( $stats, 'skipped' ),
		);
	}

	/**
	 * A counter: a whole number, zero for anything else.
	 *
	 * @param array<array-key, mixed> $values The values.
	 * @param string                  $key    The key.
	 */
	private static function whole( array $values, string $key ): int {
		$value = $values[ $key ] ?? null;

		return is_int( $value ) && $value > 0 ? $value : 0;
	}

	/**
	 * How many records of a part are NOT written: the records the planner skipped (the validated summary) once, plus the items in every state but "applied". The records the file lost when it was
	 * uploaded are the upload's and never counted here. Asked only of a part the helper accepted, so a part with no valid summary never reaches it as zero.
	 *
	 * @param Operation $op The stored operation.
	 */
	private static function unresolved( Operation $op ): int {
		$count = RedirectCsvContinuation::summary_of( $op )['refused'] ?? 0;

		foreach ( $op->items as $item ) {
			if ( Item::APPLIED !== $item->state ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * What the person may see of the records of a part that were not written, as numbers: the items they may see by state, the skipped records (counted once, from the validated summary), their
	 * sum and the items they may not see. Null when the person has lost the right on the operation.
	 *
	 * @param Operation $op   The stored operation.
	 * @param int       $user The user who asks.
	 * @return array<string, int>|null
	 */
	private function unresolved_counts( Operation $op, int $user ): ?array {
		$shown = $this->view->of( $op, $user, false );

		if ( true === ( $shown['denied'] ?? false ) ) {
			return null;
		}

		$counts = is_array( $shown['counts'] ?? null ) ? $shown['counts'] : array();
		$out    = array();
		$items  = 0;

		foreach ( array( 'conflict', 'blocked', 'failed', 'uncertain', 'skipped', 'pending', 'claimed' ) as $state ) {
			$out[ $state ] = self::whole( $counts, $state );
			$items        += $out[ $state ];
		}

		$refused = RedirectCsvContinuation::summary_of( $op )['refused'] ?? 0;

		$out['items']   = $items;
		$out['refused'] = $refused;
		$out['total']   = $items + $refused;
		$out['hidden']  = self::whole( $shown, 'hidden' );

		return $out;
	}

	/**
	 * The refusal of the next part: the code that goes with the word of ImportContinuation::REASONS, the word ("reason") and its fixed sentence.
	 *
	 * @param string               $reason A word of ImportContinuation::REASONS.
	 * @param array<string, mixed> $data   More data of the answer.
	 * @return array<string, mixed>
	 */
	private function reason_refused( string $reason, array $data = array() ): array {
		$code = match ( $reason ) {
			'not_continuable' => Code::INVALID_REQUEST,
			'not_completed', 'unresolved_rows' => Code::WRONG_STATUS,
			'no_next' => Code::NOTHING_TO_DO,
			'changed_meanwhile' => Code::REVISION_MISMATCH,
			'scan_unavailable' => Code::SCAN_LIMIT,
			default => Code::UNAVAILABLE,
		};

		return array_replace( $this->refused( $code, array( 'reason' => $reason ) + $data ), array( 'message' => ImportContinuation::reason_message( $reason ) ) );
	}

	/**
	 * The answer for what the store said to a put that did not store (no identifier).
	 *
	 * @param string               $status The status of RedirectUploadStore::put().
	 * @param string               $state  The state that blocked it, empty for none.
	 * @param array<string, mixed> $data   The description of the file.
	 * @return array<string, mixed>
	 */
	private function put_answer( string $status, string $state, array $data ): array {
		return match ( $status ) {
			RedirectUploadStore::TOO_BIG => $this->refused( Code::UPLOAD_TOO_LARGE, $data ),
			RedirectUploadStore::BLOCKED => $this->refused( RedirectUploadStore::NEWER === $state ? Code::FUTURE_DOCUMENT : ( RedirectUploadStore::FOREIGN === $state ? Code::UNAVAILABLE : Code::CORRUPT_DOCUMENT ), $data ),
			RedirectUploadStore::OTHER => $this->refused( Code::NOT_PERMITTED, array( 'state' => 'foreign' ) ),
			RedirectUploadStore::DENIED => $this->refused( Code::NOT_PERMITTED ),
			RedirectUploadStore::UNAVAILABLE => $this->failed( Code::READ_FAILED ) + $data,
			RedirectUploadStore::CONFLICT => $this->failed( Code::UPLOAD_CHANGED ) + $data,
			RedirectUploadStore::UNCONFIRMED => $this->failed( Code::UPLOAD_UNCONFIRMED ) + $data,
			default => $this->refused( Code::STORE_FAILED, $data ),
		};
	}

	/**
	 * A plain success.
	 *
	 * @param array<string, mixed> $data The data.
	 * @return array<string, mixed>
	 */
	private function ok( array $data ): array {
		return array(
			'status'  => 'ok',
			'code'    => '',
			'message' => '',
		) + $data;
	}

	/**
	 * A refusal: nothing was changed by it.
	 *
	 * @param string               $code A Code word.
	 * @param array<string, mixed> $data The data.
	 * @return array<string, mixed>
	 */
	private function refused( string $code, array $data = array() ): array {
		return array(
			'status'  => 'refused',
			'code'    => $code,
			'message' => Code::message( $code ),
		) + $data;
	}

	/**
	 * A failure of a read or of a write that could not be proven.
	 *
	 * @param string $code A Code word.
	 * @return array<string, mixed>
	 */
	private function failed( string $code ): array {
		return array(
			'status'  => 'failed',
			'code'    => $code,
			'message' => Code::message( $code ),
		);
	}
}
