<?php
/**
 * The one facade of the portability family: what the admin screens and the MCP tools call.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\AI\Applier;
use MagneroSEO\Infrastructure\WordPress\AI\BatchApprovals;
use MagneroSEO\Domain\Portability\Code;
use MagneroSEO\Domain\Portability\Item;
use MagneroSEO\Domain\Portability\MappingTable;
use MagneroSEO\Domain\Portability\Operation;
use MagneroSEO\Domain\Portability\Provider;
use MagneroSEO\Domain\Portability\TypedRevisionLog;

/**
 * Every operation of the portability family (provider imports, redirect imports, the settings file, CSV, the bulk editor, the field revisions, and the life of an
 * operation: preview, confirm, resume, cancel, rollback, release, history) is one method here, with the user as an explicit argument (the facade never asks
 * WordPress who is signed in, so the screens, the tools and the checks all call the same code with the person they act for).
 *
 * THE ANSWER. Every method answers a plain array: "status" ("ok", "partial", "refused", "failed", "continue" for a preview that looked at its share and found
 * nothing yet), "code" (a fixed word of Code, empty for none), "message" (the fixed sentence of that word), and the data of the method. Whatever is about an
 * operation is made by OperationView (the one projection that asks the right of the person on every object before a value is copied out); the raw journal of the
 * engine never leaves this class. "warnings" lists, as fixed words, what did not go as well as the result says: the short history that could not be recorded
 * (the operation itself is stored and can still be taken back), a write whose announcement to its listeners did not run to the end, and a revision that could
 * not be recorded for a change this call made (a missing revision is never presented as a recorded one). A read (providers, mapping, operations, history,
 * revisions, the bulk list, the status of an upload, the rollback preview, the export of a file) writes nothing.
 *
 * WHAT STAYS WITH THE CALLER. Whether a call may be made at all is asked here again and again, with the right of the person: the kind of operation first
 * (Rights::may_run: the permission of the role policy for an import and a settings file, the WordPress right to edit posts for CSV, bulk and restore), then
 * the owner or administrator rule on an existing operation, then the right on every object at the moment of its write. The screens and the tools add their
 * nonce, their switches and their audit; they add no second rule.
 */
final class Services {

	/**
	 * How many MORE shares one bulk "set" call may look at when the share it just looked at had nothing to write, more to scan and no refused object (each share is bounded by
	 * Capacity::SCAN_OBJECTS looked-at objects, so one call never looks at more than BulkPlanner::SCAN_SHARES of them).
	 */
	private const NEXT_HOPS = BulkPlanner::SCAN_SHARES - 1;

	/**
	 * The same bound for a source import, a redirect import and a CSV file: how many MORE shares one call may look at when the share it just looked at had nothing to write, more to look at and no
	 * refused object (ImportContinuation::SCAN_SHARES shares in all).
	 */
	private const IMPORT_HOPS = ImportContinuation::SCAN_SHARES - 1;

	/**
	 * Creates the facade.
	 *
	 * @param Engine                  $engine       The engine of the operations.
	 * @param HistoryStore            $history      The short history of finished operations.
	 * @param OperationView           $view         The projection of an operation for a person.
	 * @param Rights                  $rights       Who may write what.
	 * @param Sources                 $sources      The readers of the four sources.
	 * @param ImportPlanner           $imports      The planner of the posts and terms of a source.
	 * @param RedirectPlanner         $redirects    The planner of the redirect rules of a source.
	 * @param SettingsPlanner         $settings     The planner of the settings of a source.
	 * @param BundleService           $bundles      The settings file.
	 * @param CsvService              $csv          The CSV file.
	 * @param UploadStore             $uploads      The private store of the uploaded file.
	 * @param BulkLister              $lister       The page of eligible objects of the bulk editor.
	 * @param BulkPlanner             $bulk         The planner of a bulk edit.
	 * @param RevisionService         $revisions    The field revisions of the SEO document.
	 * @param TypedRevisionService    $typed        The typed revisions of the focus document and of the schema entries of a post.
	 * @param RevisionRecorder        $recorder     The recorder of the revisions (hooked by register()).
	 * @param WxrFilters              $wxr          The skip filters of the core export (hooked by register()).
	 * @param Applier|null            $ai_applier   The approved AI writer over this same engine, null when unavailable.
	 * @param BatchApprovals|null     $ai_batch     The approval of a reviewed AI draft batch over this same engine, planners, stores and rights, null when unavailable.
	 * @param RedirectCsvService|null $redirect_csv The redirect rule file (upload, previews of its parts, export) over this same engine, view and rights, null when unavailable (its methods and the next part of such a file then refuse with "unavailable").
	 */
	public function __construct(
		private readonly Engine $engine,
		private readonly HistoryStore $history,
		private readonly OperationView $view,
		private readonly Rights $rights,
		private readonly Sources $sources,
		private readonly ImportPlanner $imports,
		private readonly RedirectPlanner $redirects,
		private readonly SettingsPlanner $settings,
		private readonly BundleService $bundles,
		private readonly CsvService $csv,
		private readonly UploadStore $uploads,
		private readonly BulkLister $lister,
		private readonly BulkPlanner $bulk,
		private readonly RevisionService $revisions,
		private readonly TypedRevisionService $typed,
		private readonly RevisionRecorder $recorder,
		private readonly WxrFilters $wxr,
		public readonly ?Applier $ai_applier = null,
		public readonly ?BatchApprovals $ai_batch = null,
		private readonly ?RedirectCsvService $redirect_csv = null,
	) {
	}

	/**
	 * Hooks what has to listen: the recorder of the revisions (the action of the repository of the SEO document) and the skip filters of the core export. Nothing
	 * else of this family is hooked, nothing runs on a page view, and no schedule is made.
	 */
	public function register(): void {
		$this->recorder->register();
		$this->wxr->register();
	}

	/**
	 * Whether a person may run operations of a kind at all (what a screen asks to decide what to show).
	 *
	 * @param string $kind An Operation kind.
	 * @param int    $user The user.
	 */
	public function can( string $kind, int $user ): bool {
		return $this->rights->may_run( $kind, $user );
	}

	// ------------------------------------------------------------------ the sources.

	/**
	 * What each of the four sources has on this site (a cheap read of fixed names; nothing of a source is loaded).
	 *
	 * @param int $user The user who asks.
	 * @return array<string, mixed>
	 */
	public function providers( int $user ): array {
		if ( ! $this->rights->may_run( Operation::KIND_IMPORT, $user ) ) {
			return $this->refused( Code::NOT_PERMITTED );
		}

		return $this->ok(
			array(
				'providers' => $this->sources->detected(),
				'scopes'    => Provider::SCOPES,
				'modes'     => Provider::MODES,
				'targets'   => Provider::TARGETS,
			)
		);
	}

	/**
	 * The sources whose data this site holds and the product does not yet, for the "found SEO data" notice: empty for a person who may not run an import. A cheap, cached look (see ImportHintStore);
	 * nothing of a source is loaded and nothing is written but the one small record of the look.
	 *
	 * @param int $user The user who asks.
	 * @return list<array{provider: string, label: string, posts: int}>
	 */
	public function import_hint( int $user ): array {
		return $this->rights->may_run( Operation::KIND_IMPORT, $user ) ? ( new ImportHintStore( $this->sources ) )->visible( time() ) : array();
	}

	/**
	 * Dismisses the notice of one source for a person who may run an import. False when the person may not, the source is not one or the record could not be written.
	 *
	 * @param int    $user     The user who asks.
	 * @param string $provider A Provider identifier.
	 */
	public function dismiss_import_hint( int $user, string $provider ): bool {
		return $this->rights->may_run( Operation::KIND_IMPORT, $user ) && ( new ImportHintStore( $this->sources ) )->dismiss( $provider );
	}

	/**
	 * The documented mapping of one source: what each stored value becomes, and what is not imported.
	 *
	 * @param int    $user     The user who asks.
	 * @param string $provider A Provider identifier.
	 * @return array<string, mixed>
	 */
	public function mapping( int $user, string $provider ): array {
		if ( ! $this->rights->may_run( Operation::KIND_IMPORT, $user ) ) {
			return $this->refused( Code::NOT_PERMITTED );
		}

		if ( ! Provider::is_known( $provider ) ) {
			return $this->refused( Code::PROVIDER_UNKNOWN );
		}

		return $this->ok(
			array(
				'provider' => $provider,
				'label'    => Provider::label( $provider ),
				'rows'     => MappingTable::rows( $provider ),
			)
		);
	}

	// ------------------------------------------------------------------ previews: imports, the settings file, CSV, bulk, restore.

	/**
	 * Previews the import of one scope of a source (the posts, the terms, the settings or the redirects), part by part. The first part of a job is made from the cursor the caller gives
	 * ("after", an explicit initial preview); the following parts are made by the server (see import_next()). For the posts, the terms and the redirects a stretch of the source in which
	 * nothing needs a write and that has more to look at is stored as a SCAN-ONLY part (see import_part()), no longer an answer that asks for a cursor to be typed again; the settings are
	 * one part and are unchanged.
	 *
	 * @param int                  $user     The user who asks.
	 * @param string               $provider A Provider identifier.
	 * @param string               $scope    One of Provider::SCOPES.
	 * @param array<string, mixed> $params   targets, mode, accept_semantic, taxonomy (terms), after (the cursor).
	 * @return array<string, mixed>
	 */
	public function preview_import( int $user, string $provider, string $scope, array $params ): array {
		$kind = match ( $scope ) {
			Provider::SCOPE_SETTINGS => Operation::KIND_SETTINGS,
			Provider::SCOPE_REDIRECTS => Operation::KIND_REDIRECTS,
			default => Operation::KIND_IMPORT,
		};

		if ( ! in_array( $scope, Provider::SCOPES, true ) ) {
			return $this->refused( Code::INVALID_REQUEST );
		}

		if ( ! $this->rights->may_run( $kind, $user ) ) {
			return $this->refused( Code::NOT_PERMITTED );
		}

		if ( Provider::SCOPE_SETTINGS === $scope ) {
			return $this->create( $kind, $provider, $user, $this->settings->plan( $provider, $params, $user ) );
		}

		// A part of a source import or of a redirect import. A stretch of the source in which nothing needs a write and that has more to look at is not a refusal that asks for a cursor to
		// be typed again: it is journalled as a SCAN-ONLY part (import_part()) that is confirmed or cancelled like any preview and that the next call continues from (import_next()).
		$after = isset( $params['after'] ) && is_int( $params['after'] ) && $params['after'] > 0 ? $params['after'] : 0;

		return $this->import_finish( $user, $kind, $provider, $this->import_part( $user, $kind, $provider, array( 'scope' => $scope ) + $params, $after, '' ), '' );
	}

	/**
	 * Previews the import of a settings file of version 1 or 2 (the whole file is read first; the technical module, the link checker and the news, video and podcast outputs are
	 * merged into what is stored, see BundleService).
	 *
	 * @param int    $user The user who asks.
	 * @param string $json The text of the file.
	 * @param string $mode Provider::KEEP or Provider::OVERWRITE.
	 * @return array<string, mixed>
	 */
	public function preview_bundle( int $user, string $json, string $mode ): array {
		return $this->create( Operation::KIND_SETTINGS, '', $user, $this->bundles->plan_import( $json, $mode, $user ) );
	}

	/**
	 * Makes a settings file (version 1 while it holds nothing that version 2 added, else version 2). The right of the person is asked by the service first and after the last read,
	 * clock call and encoding, and once more here, as the last thing before the answer that carries the text: a person who lost it meanwhile gets the refusal and no text.
	 *
	 * @param int  $user            The user who asks.
	 * @param bool $documents       Whether the documents are included (a continuation file leaves them out).
	 * @param int  $redirects_after The ID the redirect rules continue after, 0 for the first file.
	 * @return array<string, mixed>
	 */
	public function export_bundle( int $user, bool $documents, int $redirects_after ): array {
		$made = $this->bundles->export( $user, $documents, $redirects_after );

		if ( ! $made['ok'] ) {
			return $this->refused( $made['code'], array( 'skipped' => $made['skipped'] ) );
		}

		// The last look: nothing hookable runs between this question and the return, and a refusal carries no text, no section and no value.
		if ( ! $this->bundles->may_export( $user ) ) {
			return $this->refused( Code::NOT_PERMITTED );
		}

		return $this->ok(
			array(
				'json'       => $made['json'],
				'part'       => $made['part'],
				'next_after' => $made['next_after'],
				'sections'   => $made['sections'],
				'skipped'    => $made['skipped'],
			)
		);
	}

	/**
	 * Makes a CSV file of the SEO fields of a part of the site.
	 *
	 * @param int    $user     The user who asks.
	 * @param string $type     post or term.
	 * @param string $taxonomy The taxonomy of the terms, empty for posts.
	 * @param int    $after    The ID the file continues after.
	 * @param int    $limit    The most rows.
	 * @return array<string, mixed>
	 */
	public function csv_export( int $user, string $type, string $taxonomy, int $after, int $limit ): array {
		$made = $this->csv->export( $user, $type, $taxonomy, $after, $limit );

		if ( ! $made['ok'] ) {
			return $this->refused( $made['code'], array( 'skipped' => $made['skipped'] ) );
		}

		return $this->ok(
			array(
				'csv'        => $made['csv'],
				'rows'       => $made['rows'],
				'next_after' => $made['next_after'],
				'skipped'    => $made['skipped'],
			)
		);
	}

	/**
	 * Keeps the rows of a CSV file the person sent in (the bytes, never a path or an address).
	 *
	 * @param int    $user  The user who sent the file.
	 * @param string $bytes The bytes of the file.
	 * @param string $name  The name the browser gave it.
	 * @return array<string, mixed>
	 */
	public function csv_upload( int $user, string $bytes, string $name ): array {
		$made = $this->csv->upload( $user, $bytes, $name );

		if ( ! $made['ok'] ) {
			$data = array(
				'columns'     => $made['columns'],
				'issues'      => $made['issues'],
				'total'       => $made['total'],
				'error_count' => $made['error_count'],
				'errors'      => $made['errors'],
			);

			// A result that the database could not prove (the row could not be read, the file may have been stored and could not be read back, the row was changed by somebody
			// else meanwhile) is a failure of the call, not a refusal of the file: the status says so, and no identifier is given.
			if ( in_array( $made['code'], array( Code::READ_FAILED, Code::UPLOAD_CHANGED, Code::UPLOAD_UNCONFIRMED ), true ) ) {
				return $this->failed( $made['code'] ) + $data;
			}

			return $this->refused( $made['code'], $data );
		}

		return $this->ok(
			array(
				'upload'      => $made['id'],
				'columns'     => $made['columns'],
				'ignored'     => $made['ignored'],
				'total'       => $made['total'],
				'rows'        => $made['rows'],
				'error_count' => $made['error_count'],
				'errors'      => $made['errors'],
			)
		);
	}

	/**
	 * What the waiting upload is (for its owner or an administrator), without any value of a row. A read: it drops nothing, not even an expired upload.
	 *
	 * "upload" keeps its meaning (the details of the waiting upload for the person who may see them, null for everybody else) and "state" is the additive word that says why:
	 * "current" (the upload is given), "expired" (the person's own, or a manager's, upload is no longer within its time: nothing of it is given except "expired_upload", its
	 * opaque identifier and the time it expired, so that it can be discarded), "foreign" (an upload of somebody else waits: nothing of it is given, not its name, not its
	 * counts), "absent" (the database proved that nothing waits, or an expired upload of somebody else), "newer", "corrupt" or "unavailable" (the row is there and is NOT read
	 * as empty: the status is a refusal or a failure with the word of the reason, and "upload" is null).
	 *
	 * @param int $user The user who asks.
	 * @return array<string, mixed>
	 */
	public function csv_status( int $user ): array {
		if ( ! $this->rights->may_run( Operation::KIND_CSV, $user ) ) {
			return $this->refused( Code::NOT_PERMITTED );
		}

		$snapshot = $this->uploads->inspect();

		// The right is asked again after the read (it runs the hooks of other plugins): a person who lost it meanwhile gets nothing of what was read, not even its state.
		if ( ! $this->rights->may_run( Operation::KIND_CSV, $user ) ) {
			return $this->refused( Code::NOT_PERMITTED );
		}

		$upload = $snapshot['doc'];

		switch ( $snapshot['state'] ) {
			case UploadStore::UNAVAILABLE:
				return $this->failed( Code::READ_FAILED ) + array(
					'upload' => null,
					'state'  => UploadStore::UNAVAILABLE,
				);

			case UploadStore::NEWER:
				return $this->refused(
					Code::FUTURE_DOCUMENT,
					array(
						'upload' => null,
						'state'  => UploadStore::NEWER,
					)
				);

			case UploadStore::CORRUPT:
				return $this->refused(
					Code::CORRUPT_DOCUMENT,
					array(
						'upload' => null,
						'state'  => UploadStore::CORRUPT,
					)
				);
		}

		if ( null === $upload ) {
			return $this->ok(
				array(
					'upload' => null,
					'state'  => UploadStore::ABSENT,
				)
			);
		}

		if ( $upload['owner'] !== $user && ! $this->rights->may_manage( $upload['owner'], $user ) ) {
			return $this->ok(
				array(
					'upload' => null,
					'state'  => UploadStore::CURRENT === $snapshot['state'] ? 'foreign' : UploadStore::ABSENT,
				)
			);
		}

		// The owner rule above can itself run hooks (may_manage): the entitlement is asked once more, as the last question before anything of the upload, or its opaque
		// identifier, is projected.
		if ( ! $this->rights->may_run( Operation::KIND_CSV, $user ) ) {
			return $this->refused( Code::NOT_PERMITTED );
		}

		// The person's own (or a manager's) expired upload: nothing of it is given (no name, no count, no row, no error) except its opaque identifier and the time it expired, so
		// that the person can discard it with the form that has its own nonce. Nothing is dropped by this read, and a foreign or unknown document has no identifier here.
		if ( UploadStore::CURRENT !== $snapshot['state'] ) {
			return $this->ok(
				array(
					'upload'         => null,
					'state'          => UploadStore::EXPIRED,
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
					'ignored'     => $upload['ignored'],
					'total'       => $upload['total'],
					'rows'        => count( $upload['rows'] ),
					'error_count' => $upload['error_count'],
					'errors'      => $upload['errors'],
				),
				'state'  => UploadStore::CURRENT,
			)
		);
	}

	/**
	 * Drops the waiting upload when it is the one with this identifier and the person may discard it (its owner, or an administrator).
	 *
	 * The decision and the delete are made by the store on ONE snapshot of the row: the identifier, the owner rule and the exact bytes that the delete is conditioned on are all of
	 * that snapshot, and the result is read back. "Gone" is only said for a row that is proven absent or no longer holds the bytes that were read. A different valid upload is "not this
	 * upload" (the word of an upload that is no longer stored; nothing of it is told), a newer, damaged or unreadable row is never deleted and never called gone, and an upload of
	 * somebody else that the person may not discard is refused.
	 *
	 * @param int    $user The user who asks.
	 * @param string $id   The identifier the upload gave.
	 * @return array<string, mixed>
	 */
	public function csv_discard( int $user, string $id ): array {
		if ( ! $this->rights->may_run( Operation::KIND_CSV, $user ) ) {
			return $this->refused( Code::NOT_PERMITTED );
		}

		$done = $this->uploads->discard_checked(
			$id,
			fn ( int $owner ): bool => $owner === $user || $this->rights->may_manage( $owner, $user ),
			fn (): bool => $this->rights->may_run( Operation::KIND_CSV, $user )
		);

		return match ( $done['status'] ) {
			UploadStore::DISCARDED, UploadStore::GONE => $this->ok( array( 'discarded' => true ) ),
			UploadStore::OTHER => $this->refused( Code::UPLOAD_GONE ),
			UploadStore::DENIED => $this->refused( Code::NOT_PERMITTED ),
			UploadStore::BLOCKED => $this->refused( UploadStore::NEWER === $done['state'] ? Code::FUTURE_DOCUMENT : Code::CORRUPT_DOCUMENT ),
			UploadStore::UNAVAILABLE => $this->failed( Code::READ_FAILED ),
			UploadStore::UNCONFIRMED => $this->failed( Code::UPLOAD_UNCONFIRMED ),
			default => $this->refused( Code::STORE_FAILED ),
		};
	}

	/**
	 * Previews one part of the rows of the waiting upload.
	 *
	 * @param int    $user      The user who asks.
	 * @param string $upload_id The identifier the upload gave.
	 * @param int    $offset    The position in the rows the part starts at.
	 * @param string $mode      Provider::OVERWRITE or Provider::KEEP.
	 * @return array<string, mixed>
	 */
	public function csv_preview( int $user, string $upload_id, int $offset, string $mode ): array {
		// The preview of a part of the waiting file. A stretch of rows in which nothing needs a write and that has more to look at is journalled as a SCAN-ONLY part (import_part()), as for a
		// source import; a row of the upload that the database could not provably give is still a failure of the call (import_finish()), never an empty scan.
		return $this->import_finish(
			$user,
			Operation::KIND_CSV,
			'',
			$this->import_part(
				$user,
				Operation::KIND_CSV,
				'',
				array(
					'upload' => $upload_id,
					'mode'   => $mode,
				),
				$offset,
				''
			),
			''
		);
	}

	/**
	 * One page of the list of the bulk editor: eligible objects of one post type or taxonomy, with their SEO fields. A read.
	 *
	 * @param int    $user     The user who asks.
	 * @param string $type     post or term.
	 * @param string $subtype  The post type, or the taxonomy.
	 * @param int    $after    The ID the page continues after.
	 * @param int    $per_page How many objects.
	 * @param string $missing  A field: only objects that do not set it; empty for none.
	 * @return array<string, mixed>
	 */
	public function bulk_list( int $user, string $type, string $subtype, int $after, int $per_page, string $missing ): array {
		if ( ! $this->rights->may_run( Operation::KIND_BULK, $user ) ) {
			return $this->refused( Code::NOT_PERMITTED );
		}

		$page = $this->lister->page( $user, $type, $subtype, $after, $per_page, $missing );

		if ( 'ok' !== $page['status'] ) {
			return $this->refused( $page['code'] );
		}

		return $this->ok(
			array(
				'rows'       => $page['rows'],
				'next'       => $page['next'],
				'forbidden'  => $page['forbidden'],
				'unreadable' => $page['unreadable'],
			)
		);
	}

	/**
	 * The rows of a named selection of posts of one post type (the posts picked on the post list screen), in the order they were named. A read: it writes nothing and records nothing. A selection that is
	 * not a non-empty list of distinct positive integers, or a post type that is not supported, is refused whole (INVALID_REQUEST) and never repaired; a post that is missing, of another type or that the
	 * person may not edit is not a row and is only counted.
	 *
	 * @param int          $user      The user who asks.
	 * @param string       $post_type The post type.
	 * @param array<mixed> $ids       The post IDs, as named.
	 * @return array<string, mixed>
	 */
	public function bulk_selection( int $user, string $post_type, array $ids ): array {
		if ( ! $this->rights->may_run( Operation::KIND_BULK, $user ) ) {
			return $this->refused( Code::NOT_PERMITTED );
		}

		$page = $this->lister->for_posts( $user, $post_type, $ids );

		if ( 'ok' !== $page['status'] ) {
			return $this->refused( $page['code'] );
		}

		return $this->ok(
			array(
				'rows'       => $page['rows'],
				'next'       => null,
				'forbidden'  => $page['forbidden'],
				'unreadable' => $page['unreadable'],
			)
		);
	}

	/**
	 * Previews explicit edits of listed objects.
	 *
	 * @param int                                                                        $user     The user who asks.
	 * @param string                                                                     $type     post or term.
	 * @param string                                                                     $taxonomy The taxonomy of the terms.
	 * @param list<array{id: int, set: array<string, mixed>, saw: array<string, mixed>}> $edits    The objects, the values to set and the values the editor saw.
	 * @param string                                                                     $mode     Provider::KEEP or Provider::OVERWRITE.
	 * @return array<string, mixed>
	 */
	public function bulk_preview_edits( int $user, string $type, string $taxonomy, array $edits, string $mode ): array {
		return $this->create( Operation::KIND_BULK, '', $user, $this->bulk->plan_edits( $user, $type, $taxonomy, $edits, $mode ) );
	}

	/**
	 * Previews one part of "set this field to this value on every matching object", from the ID the person gives (the first part of a job; the following parts are made by the server,
	 * see bulk_next()). A part with something to write is stored as an ordinary preview, as it always was. A part in which nothing needs writing and that has more to scan is no longer
	 * refused: it is stored as a SCAN-ONLY part (an operation with no item, with the counts of what was looked at, journalled by Engine::create_scan() when BulkPlanner::scan_plan()
	 * makes a plan of it) that is confirmed or cancelled like any preview, and that the next part continues from; nothing in it is written. Shares in which nothing needed a decision
	 * are covered by it (at most BulkPlanner::SCAN_SHARES in all), a share with a refused object ends it. A part with nothing to write and nothing more to scan is refused
	 * (nothing_to_do) as before; a value that a private request cannot keep (too large) leaves the old refusal (scan_limit, reason value_not_stored) because a part that cannot
	 * keep its value cannot be continued.
	 *
	 * @param int    $user    The user who asks.
	 * @param string $type    post or term.
	 * @param string $subtype The post type, or the taxonomy.
	 * @param string $field   A field of the SEO document.
	 * @param mixed  $value   The value (typed; null unsets).
	 * @param string $mode    Provider::KEEP or Provider::OVERWRITE.
	 * @param int    $after   The ID the part continues after.
	 * @return array<string, mixed>
	 */
	public function bulk_preview_set( int $user, string $type, string $subtype, string $field, mixed $value, string $mode, int $after ): array {
		return $this->bulk_finish( $user, $this->bulk_part( $user, $type, $subtype, $field, $value, $mode, $after, '' ), '' );
	}

	/**
	 * Previews the NEXT part of a bulk "set", made by the server from the stored operation of the part before it. The caller names that operation, the digest and the revision of
	 * it that they saw (the acknowledgment that they know what they continue from) and, when some of its objects were not written or were refused when it was planned, acknowledges that those stay unresolved. They
	 * send no value, no field, no type, no mode and no cursor: all of that is what the operation stored (BulkPlanner::continuation(), the one strict reader of it), so a client can
	 * neither replay a cursor nor read or change the value. The value is never in the answer.
	 *
	 * The order of the questions, each one a fixed refusal word (and a fixed "reason" word of BulkPlanner::REASONS where the code alone is too general): the permission of the
	 * kind; the form of the digest and the revision; the AUTHORIZED read of the raw operation (Engine::find(): this site, owner or administrator, the kind right: not_found,
	 * not_permitted, wrong_site, ledger_blocked for a slot that is damaged or of a newer version); whether it is a bulk "set" that is COMPLETED (invalid_request, wrong_status: a
	 * preview, a running, cancelled, rolled back or released part never advances); the digest, which must be the stored one and must still be the digest of the stored plan, and the
	 * revision (digest_mismatch, revision_mismatch, ledger_blocked); whether there is a cursor (nothing_to_do: it was the last part); whether the stored continuation is adequate
	 * (unavailable, with the reason: a request or a journal that is not what a "set" stores, a value that was not kept or is not valid any more, a scan marker or a summary of the
	 * counts of the objects looked at that is not exactly what the planner writes: a summary that is missing or does not add up is never read as "nothing refused"); and whether every
	 * object of the part was written and none was refused (wrong_status, "unresolved_rows", unless the caller acknowledged: a conflict, a block, a failure, an uncertain write, a skipped
	 * object, and an object that was looked at and refused when the part was planned, which is never an item and which the next part never looks at again, are never skipped silently; the
	 * two numbers are added ONCE, BulkPlanner::unresolved(), the objects that were left as they were are not unresolved). Only then is the part planned, by BulkPlanner::plan_set() as for any preview: the permission of the kind again, the supported type NOW, the value judged by its
	 * field's module again, the right on EVERY object now, the document read fresh. The operation is read once more right before the new preview is stored: if its revision or its
	 * status changed meanwhile (somebody rolled it back, cancelled or released it), nothing is stored (revision_mismatch).
	 *
	 * The new preview is a NEW operation (owned by the caller, with its own digest and revision, confirmed, resumed, cancelled, taken back and released on its own, bounded like
	 * every other) that can itself have a next part; the stored operation it continues from is not changed in any way. THE ACTION IS NOT IDEMPOTENT: every call that gets this far
	 * stores one more preview in a free place (and can fill the ledger), nothing links two previews of the same part, and two of them confirmed one after the other write the part
	 * once (the second finds the fields already holding the value, or changed since).
	 *
	 * A part with nothing to write is not lost and is not a dead end: the engine stores no operation without an item, so the part is journalled as a SCAN-ONLY part (BulkPlanner::
	 * scan_plan(), Engine::create_scan()): an operation of the kind "bulk" with no item and the strict scan marker (the counts of the objects looked at, left as they were and refused,
	 * the identifier of this part as its lineage, the same private value and a cursor that advances), with its own identifier, digest, revision and expiry, which the person confirms
	 * (writing nothing) or cancels, and which the next call continues from exactly like from any finished part. While the shares looked at had nothing to write, more to scan and no
	 * refused object, one call covers them in one scan-only part (at most BulkPlanner::SCAN_SHARES shares, the counts folded into the marker); a share with a refused object ENDS the
	 * scan-only part (it is never passed over silently): the refused objects are counted in it and are "unresolved", so the next call needs the acknowledgment, exactly as for a
	 * conflict. A part with items found after shares that needed no decision is an ordinary preview, and the answer says what was passed over ("passed": counts only). The last
	 * share with nothing to write and nothing more to scan answers nothing_to_do ("reason" no_next), with the counts of its request, and scans nothing beyond its bound.
	 *
	 * @param int    $user        The user who asks.
	 * @param string $id          The operation id of the part to continue from.
	 * @param string $digest      The digest of that operation, as it was read.
	 * @param int    $revision    The revision of that operation, as it was read.
	 * @param bool   $acknowledge Whether the caller acknowledges that the objects of that part which were not written, or were refused when it was planned, stay unresolved.
	 * @return array<string, mixed>
	 */
	public function bulk_next( int $user, string $id, string $digest, int $revision, bool $acknowledge ): array {
		if ( ! $this->rights->may_run( Operation::KIND_BULK, $user ) ) {
			return $this->refused( Code::NOT_PERMITTED );
		}

		if ( 1 !== preg_match( '/^[0-9a-f]{32}$/D', $digest ) || $revision < 1 ) {
			return $this->refused( Code::INVALID_REQUEST );
		}

		$found = $this->engine->find( $id, $user );
		$op    = $found->operation;

		if ( ! $found->is_ok() || null === $op ) {
			return $this->refused( '' === $found->code ? Code::NOT_FOUND : $found->code );
		}

		$part = BulkPlanner::continuation( $op );

		// Only a bulk "set" that was confirmed and finished is looked at any further: the kind and the status are asked before the acknowledgment of the digest and the revision.
		if ( in_array( $part['reason'], array( 'not_bulk_set', 'not_completed' ), true ) ) {
			return $this->next_refused( $part['reason'] );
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
			return $this->next_refused( $part['reason'] );
		}

		if ( BulkPlanner::unresolved( $op ) > 0 && ! $acknowledge ) {
			$counts = $this->unresolved_counts( $op, $user );

			return null === $counts ? $this->refused( Code::NOT_PERMITTED ) : $this->next_refused( 'unresolved_rows', array( 'unresolved' => $counts ) );
		}

		$made = $this->bulk_part( $user, $part['type'], $part['subtype'], $part['field'], $part['value'], $part['mode'], $part['after'], $id );

		// The last look at the operation it continues from, right before anything is stored: still there, still finished, still this revision, still the caller's to manage.
		$again = $this->engine->find( $id, $user );

		if ( ! $again->is_ok() || null === $again->operation ) {
			return $this->refused( '' === $again->code ? Code::NOT_PERMITTED : $again->code );
		}

		if ( $again->operation->revision !== $op->revision || Operation::COMPLETED !== $again->operation->status ) {
			return $this->next_refused( 'changed_meanwhile' );
		}

		return $this->bulk_finish( $user, $made, $id );
	}

	/**
	 * Previews the NEXT part of a source import, a redirect import or a CSV file, made by the server from the stored operation of the part before it: the one facade that the Data screen, the
	 * command line and the MCP tool all call, so that no transport has a rule of its own. The caller names that operation, the digest and the revision of it that they saw (the
	 * acknowledgment that they know what they continue from) and, when some of its objects were not written or were refused when it was planned, acknowledges that those stay unresolved.
	 * They send no provider, no scope, no mode, no list of documents, no taxonomy, no file identifier and no cursor: all of that is what the operation stored (ImportContinuation::
	 * continuation(), the one strict reader of it), so a client can neither replay or skip a cursor nor change what the job is. Nothing of the stored request is in the answer.
	 *
	 * The order of the questions, each one a fixed refusal word (and a fixed "reason" word of ImportContinuation::REASONS where the code alone is too general): the form of the digest and the
	 * revision (invalid_request); the AUTHORIZED read of the raw operation (Engine::find(): this site, owner or administrator, the right to run the kind of the operation: not_found,
	 * not_permitted, wrong_site, ledger_blocked for a slot that is damaged or of a newer version); whether it is an operation of a job that is made in parts (invalid_request, reason
	 * not_continuable: a settings file, a bulk edit with its own tool, a restore) and whether it is COMPLETED (wrong_status, reason not_completed: a preview, a running, cancelled, rolled back or
	 * released part never advances, so a cursor can no longer move ahead of a part that was not applied); the digest, which must be the stored one and must still be the digest of the stored
	 * plan, and the revision (digest_mismatch, revision_mismatch, ledger_blocked); whether the stored continuation is adequate (nothing_to_do, reason no_next: it was the last part; unavailable,
	 * with the reason: a request, a cursor, a provider, a journal or a summary that is not exactly what the planner of the family writes); and whether every object of the part was written and
	 * none was refused (wrong_status, "unresolved_rows", unless the caller acknowledged: an item that was not written and a source object that was looked at and refused, which is never an item
	 * and which the next part never looks at again, are never skipped silently; the two numbers are added ONCE, ImportContinuation::unresolved(); objects that were left as they were are not
	 * unresolved). Only then is the part planned, by the planner of the family as for any preview: the permission of the kind again, the source and its readability NOW, the right on EVERY object
	 * now, the identity, the owner and the expiry of an uploaded file. The operation is read once more right before the new preview is stored: if its revision or its status changed
	 * meanwhile (somebody rolled it back, cancelled or released it), nothing is stored (revision_mismatch).
	 *
	 * The new preview is a NEW operation (owned by the caller, with its own digest and revision, confirmed, resumed, cancelled, taken back and released on its own, bounded like every other) that
	 * can itself have a next part; the stored operation it continues from is not changed in any way. THE CHECKS AND THE WRITE OF THE PREVIEW ARE SEPARATE OPERATIONS: the last look and the
	 * store are two questions asked one after the other, not one atomic step, so a change between them can still be missed (and nothing here proves a call is made only once). THE ACTION IS NOT
	 * IDEMPOTENT: every call that gets this far stores one more preview in a free place (and can fill the ledger), nothing links two previews of the same part, and two of them confirmed one
	 * after the other write the part once (the second finds the objects already holding the value, a rule that exists, or fields changed since).
	 *
	 * A stretch with nothing to write is not lost and is not a dead end: it is journalled as a SCAN-ONLY part (ImportContinuation::scan_plan(), Engine::create_import_scan()), an operation of the
	 * same kind with no item, the strict marker and the counts of the objects looked at, left as they were and refused, which the person confirms (writing nothing) or cancels and which the next
	 * call continues from like from any finished part. While the shares looked at had nothing to write, more to look at and no refused object, one call covers them in one scan-only part (at most
	 * ImportContinuation::SCAN_SHARES shares); a share with a refused object ENDS it and is counted in it, so the next call needs the acknowledgment. A part with items found after shares that
	 * needed no decision is an ordinary preview, and the answer says what was passed over ("passed": counts only). The last stretch with nothing to write and nothing more to look at answers
	 * nothing_to_do ("reason" no_next). A source that cannot be read (absent, unreadable, too large, a page that the database could not give, an upload that is gone, expired or not the caller's)
	 * is the planner's refusal, never an empty scan.
	 *
	 * @param int    $user        The user who asks.
	 * @param string $id          The operation id of the part to continue from.
	 * @param string $digest      The digest of that operation, as it was read.
	 * @param int    $revision    The revision of that operation, as it was read.
	 * @param bool   $acknowledge Whether the caller acknowledges that the objects of that part which were not written, or were refused when it was planned, stay unresolved.
	 * @return array<string, mixed>
	 */
	public function import_next( int $user, string $id, string $digest, int $revision, bool $acknowledge ): array {
		if ( 1 !== preg_match( '/^[0-9a-f]{32}$/D', $digest ) || $revision < 1 ) {
			return $this->refused( Code::INVALID_REQUEST );
		}

		$found = $this->engine->find( $id, $user );
		$op    = $found->operation;

		if ( ! $found->is_ok() || null === $op ) {
			return $this->refused( '' === $found->code ? Code::NOT_FOUND : $found->code );
		}

		// A part of a redirect rule file is NEVER read by the generic reader below (it has no provider and its planner is the file service's): the child makes the part and asks every question again
		// (the digest and the revision were only checked in their form above).
		if ( RedirectCsvContinuation::handles( $op ) ) {
			return null === $this->redirect_csv ? $this->refused( Code::UNAVAILABLE ) : $this->redirect_csv->next( $user, $id, $digest, $revision, $acknowledge );
		}

		$part = ImportContinuation::continuation( $op );

		// Only an operation of a job that is made in parts and that was confirmed and finished is looked at any further: the kind and the status are asked before the acknowledgment of the digest
		// and the revision.
		if ( in_array( $part['reason'], array( 'not_continuable', 'not_completed' ), true ) ) {
			return $this->import_refused( $part['reason'] );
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
			return $this->import_refused( $part['reason'] );
		}

		if ( ImportContinuation::unresolved( $op ) > 0 && ! $acknowledge ) {
			$counts = $this->unresolved_counts( $op, $user );

			return null === $counts ? $this->refused( Code::NOT_PERMITTED ) : $this->import_refused( 'unresolved_rows', array( 'unresolved' => $counts ) );
		}

		// The permission of the kind is asked again right before the source is read (the planners of a source import and of the redirects do not ask it themselves).
		if ( ! $this->rights->may_run( $op->kind, $user ) ) {
			return $this->refused( Code::NOT_PERMITTED );
		}

		$made = $this->import_part( $user, $op->kind, $op->provider, $part['params'], $part['after'], $id );

		// The last look at the operation it continues from, right before anything is stored: still there, still finished, still this revision, still the caller's to manage.
		$again = $this->engine->find( $id, $user );

		if ( ! $again->is_ok() || null === $again->operation ) {
			return $this->refused( '' === $again->code ? Code::NOT_PERMITTED : $again->code );
		}

		if ( $again->operation->revision !== $op->revision || Operation::COMPLETED !== $again->operation->status ) {
			return $this->import_refused( 'changed_meanwhile' );
		}

		return $this->import_finish( $user, $op->kind, $op->provider, $made, $id );
	}

	/**
	 * Keeps the rules file a person sent (the redirect CSV file) for the previews of its parts. A thin door to the file service: the user is explicit, the permission to import redirects, the
	 * limits and every refusal are the service's, and there is no fallback when it is not there.
	 *
	 * @param int    $user  The user who sent the file.
	 * @param string $bytes The bytes of the file (never a path or an address).
	 * @param string $name  The name the browser gave it.
	 * @return array<string, mixed> The answer of the file service, or a refusal "unavailable" without it.
	 */
	public function redirect_csv_upload( int $user, string $bytes, string $name ): array {
		return null === $this->redirect_csv ? $this->refused( Code::UNAVAILABLE ) : $this->redirect_csv->upload( $user, $bytes, $name );
	}

	/**
	 * What the file service says about the stored rules file of the caller (a read).
	 *
	 * @param int $user The user who asks.
	 * @return array<string, mixed> The answer of the file service, or a refusal "unavailable" without it.
	 */
	public function redirect_csv_status( int $user ): array {
		return null === $this->redirect_csv ? $this->refused( Code::UNAVAILABLE ) : $this->redirect_csv->status( $user );
	}

	/**
	 * Discards one stored rules file, by its identifier, through the file service's checked discard.
	 *
	 * @param int    $user The user who asks.
	 * @param string $id   The identifier of the upload.
	 * @return array<string, mixed> The answer of the file service, or a refusal "unavailable" without it.
	 */
	public function redirect_csv_discard( int $user, string $id ): array {
		return null === $this->redirect_csv ? $this->refused( Code::UNAVAILABLE ) : $this->redirect_csv->discard( $user, $id );
	}

	/**
	 * Previews the first part of a stored rules file (the next parts are made by import_next()).
	 *
	 * @param int    $user      The user who asks.
	 * @param string $upload_id The identifier of the upload.
	 * @return array<string, mixed> The answer of the file service, or a refusal "unavailable" without it.
	 */
	public function redirect_csv_preview( int $user, string $upload_id ): array {
		return null === $this->redirect_csv ? $this->refused( Code::UNAVAILABLE ) : $this->redirect_csv->preview( $user, $upload_id );
	}

	/**
	 * One page of the redirect rules as a CSV file (a read; the server rule export is a different feature).
	 *
	 * @param int $user  The user who asks.
	 * @param int $after The rule ID the page starts after.
	 * @param int $limit How many rules the page holds at most.
	 * @return array<string, mixed> The answer of the file service, or a refusal "unavailable" without it.
	 */
	public function redirect_csv_export( int $user, int $after, int $limit ): array {
		return null === $this->redirect_csv ? $this->refused( Code::UNAVAILABLE ) : $this->redirect_csv->export( $user, $after, $limit );
	}

	/**
	 * The revisions of one object. A read. The SEO fields of a post or a term (document "seo", version 1 of the history) and, for a post, the focus keyphrases (document
	 * "focus") and the typed schema entries with the choice of the post about the templates (document "schema"), each entry told apart by its document and its number
	 * (the SEO history and the typed history number their entries independently), newest first. The focus and the schema need the content permission besides the right to edit the post: for a
	 * person who does not hold it the document is "forbidden" (no entry, no count, no value of it) and the SEO history is still answered. A document whose history
	 * cannot be read says why under "documents" and never shows an empty history in its place.
	 *
	 * @param int    $user     The user who asks.
	 * @param string $type     post or term.
	 * @param int    $id       The post or term ID.
	 * @param string $taxonomy The taxonomy of a term.
	 * @param string $document One of "seo", "focus", "schema", or an empty text for every document the object has (a term only has "seo").
	 * @return array<string, mixed>
	 */
	public function revisions( int $user, string $type, int $id, string $taxonomy, string $document = '' ): array {
		if ( '' !== $document && 'seo' !== $document && ( ! in_array( $document, TypedRevisionLog::DOCUMENTS, true ) || Item::OBJECT_POST !== $type ) ) {
			return $this->refused( Code::INVALID_REQUEST );
		}

		// The SEO history is always asked first, whatever document is wanted: it asks the right on the object, and a person who may not edit it learns nothing of it.
		$read = $this->revisions->revisions( $user, $type, $id, $taxonomy );

		if ( 'ok' !== $read['status'] ) {
			return 'failed' === $read['status'] ? $this->failed( $read['code'] ) : $this->refused( $read['code'] );
		}

		$entries   = '' === $document || 'seo' === $document ? $read['entries'] : array();
		$documents = array();

		if ( Item::OBJECT_POST === $type && 'seo' !== $document ) {
			$typed     = $this->typed->revisions( $user, $id, $document );
			$entries   = self::newest_first( array_merge( $entries, $typed['entries'] ) );
			$documents = $typed['documents'];
		}

		return $this->ok(
			array(
				'revisions'     => $entries,
				'current'       => $read['current'],
				'current_state' => $read['current_state'],
				'current_code'  => $read['current_code'],
				'documents'     => $documents,
			)
		);
	}

	/**
	 * Previews the restore of one revision of one object.
	 *
	 * @param int                  $user     The user who asks.
	 * @param string               $type     post or term.
	 * @param int                  $id       The post or term ID.
	 * @param string               $taxonomy The taxonomy of a term.
	 * @param int                  $number   The number of the revision (of its document).
	 * @param array<int, string>   $fields   The fields to restore; empty for every field of that revision.
	 * @param array<string, mixed> $latest   For a field of the SEO document changed since: the value it holds now, named by the person.
	 * @param string               $document "seo" (the default), "focus" or "schema" (posts only).
	 * @param array<string, mixed> $hashes   For a field of the focus or the schema changed since: the hash of the value it holds now, as the read answered it.
	 * @return array<string, mixed>
	 *
	 * @phpstan-param list<string> $fields
	 */
	public function restore_preview( int $user, string $type, int $id, string $taxonomy, int $number, array $fields, array $latest, string $document = 'seo', array $hashes = array() ): array {
		if ( 'seo' === $document ) {
			return $this->create( Operation::KIND_RESTORE, '', $user, $this->revisions->plan_restore( $user, $type, $id, $taxonomy, $number, $fields, $latest ) );
		}

		if ( Item::OBJECT_POST !== $type || ! in_array( $document, TypedRevisionLog::DOCUMENTS, true ) ) {
			return $this->refused( Code::INVALID_REQUEST );
		}

		$acks = array();

		foreach ( $hashes as $field => $hash ) {
			if ( is_string( $field ) && is_string( $hash ) && 1 === preg_match( '/^[0-9a-f]{32}$/D', $hash ) ) {
				$acks[ $field ] = $hash;
			}
		}

		return $this->create( Operation::KIND_RESTORE, '', $user, $this->typed->plan_restore( $user, $id, $document, $number, $fields, $acks ) );
	}

	// ------------------------------------------------------------------ the life of an operation.

	/**
	 * Confirms exactly one preview and runs it.
	 *
	 * @param int    $user     The user who confirms.
	 * @param string $id       The operation id.
	 * @param string $digest   The digest of the preview the person saw.
	 * @param int    $revision The revision of the preview the person saw.
	 * @return array<string, mixed>
	 */
	public function confirm( int $user, string $id, string $digest, int $revision ): array {
		$before = RevisionRecorder::failures();
		$result = $this->engine->confirm( $id, $digest, $revision, $user );

		return $this->settle( $result, $user, $before );
	}

	/**
	 * Continues a run that stopped.
	 *
	 * @param int    $user The user who resumes.
	 * @param string $id   The operation id.
	 * @return array<string, mixed>
	 */
	public function resume( int $user, string $id ): array {
		$before = RevisionRecorder::failures();

		return $this->settle( $this->engine->resume( $id, $user ), $user, $before );
	}

	/**
	 * Stops an operation (a preview is dropped; a run is stopped and what it wrote can be taken back).
	 *
	 * @param int    $user The user who cancels.
	 * @param string $id   The operation id.
	 * @return array<string, mixed>
	 */
	public function cancel( int $user, string $id ): array {
		return $this->settle( $this->engine->cancel( $id, $user ), $user, RevisionRecorder::failures() );
	}

	/**
	 * Takes back what an operation wrote, field by field (a field that was changed since is left).
	 *
	 * @param int    $user The user who rolls back.
	 * @param string $id   The operation id.
	 * @return array<string, mixed>
	 */
	public function rollback( int $user, string $id ): array {
		$before = RevisionRecorder::failures();

		return $this->settle( $this->engine->rollback( $id, $user ), $user, $before );
	}

	/**
	 * What a rollback would do right now. A read: nothing is changed, and no object the person may not edit is read or named.
	 *
	 * @param int    $user The user who asks.
	 * @param string $id   The operation id.
	 * @return array<string, mixed>
	 */
	public function rollback_preview( int $user, string $id ): array {
		return $this->view->rollback_preview( $this->engine->rollback_preview( $id, $user ), $user );
	}

	/**
	 * Gives up the rollback of a finished or cancelled operation on purpose.
	 *
	 * @param int    $user The user who releases.
	 * @param string $id   The operation id.
	 * @return array<string, mixed>
	 */
	public function release( int $user, string $id ): array {
		return $this->settle( $this->engine->release( $id, $user ), $user, RevisionRecorder::failures() );
	}

	/**
	 * One operation as the person may see it. A read.
	 *
	 * @param int    $user The user who asks.
	 * @param string $id   The operation id.
	 * @return array<string, mixed>
	 */
	public function operation( int $user, string $id ): array {
		return $this->view->result( $this->engine->find( $id, $user ), $user );
	}

	/**
	 * The operations the person may manage (their own; an administrator sees all), newest first, without their items. A read.
	 *
	 * @param int $user The user who asks.
	 * @return array<string, mixed>
	 */
	public function operations( int $user ): array {
		$list = array();

		foreach ( $this->engine->operations( $user ) as $operation ) {
			$row = $this->view->of( $operation, $user, false );

			// The projection is the final authority for every row: a row whose operation the person has lost the right on by now is the empty projection of the view (it has
			// no id), and it is left out of the list altogether, never counted or listed, so that no empty row reaches a screen or a tool.
			if ( true === ( $row['denied'] ?? false ) || '' === ( $row['id'] ?? '' ) ) {
				continue;
			}

			$list[] = $row;
		}

		return $this->ok( array( 'operations' => $list ) );
	}

	/**
	 * The short history of finished operations (counts and words only): the person's own, or all for an administrator. A read.
	 *
	 * @param int $user The user who asks.
	 * @return array<string, mixed>
	 */
	public function history( int $user ): array {
		if ( $user < 1 ) {
			return $this->refused( Code::NOT_PERMITTED );
		}

		$history = $this->history->read();

		if ( null === $history ) {
			return $this->failed( Code::LEDGER_BLOCKED );
		}

		$rows = array();

		foreach ( $history->entries() as $entry ) {
			if ( $this->rights->may_manage( $entry['a'], $user ) && $this->rights->may_run( $entry['k'], $user ) ) {
				$rows[] = $entry;
			}
		}

		return $this->ok( array( 'history' => $rows ) );
	}

	// ------------------------------------------------------------------ internals.

	/**
	 * Makes an operation of a plan (a preview), or reports why not.
	 *
	 * @param string $kind     An Operation kind.
	 * @param string $provider A Provider identifier, empty for none.
	 * @param int    $user     The user who asks.
	 * @param Plan   $plan     The plan.
	 * @return array<string, mixed>
	 */
	private function create( string $kind, string $provider, int $user, Plan $plan ): array {
		// A plan that is refused, and a plan that has nothing to store but a place to continue from, are not operations: nothing is stored for them and they have no id, digest or
		// revision. What they carry (the summary of the request and the cursor) is NEVER the plan's own request: it is made by the one projection of the family (OperationView::plan),
		// for this kind, this provider, this person and the items of the plan, with the right to run the kind asked before and after. A person who no longer holds it gets a plain
		// refusal that carries neither. The word of the refusal is the planner's own (a read that failed stays Code::READ_FAILED, never an empty or a successful answer).
		if ( ! $plan->is_ok() ) {
			$shown = $this->view->plan( $kind, $provider, $user, $plan );

			if ( null === $shown ) {
				return $this->refused( Code::NOT_PERMITTED );
			}

			return $this->refused(
				$plan->code,
				array(
					'request' => $shown['request'],
					'next'    => $shown['next'],
				)
			);
		}

		// A part in which nothing changes but that has more to look at: nothing is stored, and the cursor is given (the projected one).
		if ( array() === $plan->items ) {
			$shown = $this->view->plan( $kind, $provider, $user, $plan );

			if ( null === $shown ) {
				return $this->refused( Code::NOT_PERMITTED );
			}

			return array(
				'status'  => 'continue',
				'code'    => Code::SCAN_LIMIT,
				'message' => Code::message( Code::SCAN_LIMIT ),
				'request' => $shown['request'],
				'next'    => $shown['next'],
			);
		}

		return $this->settle( $this->engine->create( $kind, $provider, $user, $plan->items, $plan->request, $plan->next ), $user, RevisionRecorder::failures() );
	}

	/**
	 * Plans the part of a bulk "set" that starts after a place. When the share that was looked at has nothing to write, more to scan and NO refused object, the part goes on to the next
	 * share itself (a cursor the planner made, never one that a client sent), at most NEXT_HOPS more times; a share in which an object was refused ends it, so that a refusal is never
	 * passed over without a decision. When the share that ended it is an empty share with more to scan, the part is a SCAN-ONLY part: "scan" is the plan that BulkPlanner::scan_plan()
	 * makes of it (the counts of every share it covered, this part's lineage, the same private value and the cursor it reached), null when it does not qualify (the value is not kept).
	 * In every other case "plan" is the plan as plan_set() made it (items, nothing to scan any more, or a refusal) and "passed" counts the shares that were passed over before it.
	 *
	 * @param int    $user    The user the part is made for.
	 * @param string $type    post or term.
	 * @param string $subtype The post type, or the taxonomy.
	 * @param string $field   A field of the SEO document.
	 * @param mixed  $value   The value (typed; null unsets).
	 * @param string $mode    Provider::KEEP or Provider::OVERWRITE.
	 * @param int    $after   The ID the part continues after.
	 * @param string $from    The identifier of the operation the part continues from, empty for the first part of a job.
	 * @return array{plan: Plan, scan: Plan|null, passed: array{parts: int, looked_at: int, unchanged: int, refused: int}}
	 */
	private function bulk_part( int $user, string $type, string $subtype, string $field, mixed $value, string $mode, int $after, string $from ): array {
		$plan   = $this->bulk->plan_set( $user, $type, $subtype, $field, $value, $mode, $after );
		$passed = array(
			'parts'     => 0,
			'looked_at' => 0,
			'unchanged' => 0,
			'refused'   => 0,
		);
		$place  = $after;
		$hops   = 0;

		while ( true ) {
			$cursor = self::passed_to( $plan, $place );

			if ( null === $cursor ) {
				return array(
					'plan'   => $plan,
					'scan'   => null,
					'passed' => $passed,
				);
			}

			if ( self::share_stats( $plan )['refused'] > 0 || $hops >= self::NEXT_HOPS ) {
				return array(
					'plan'   => $plan,
					'scan'   => BulkPlanner::scan_plan( $plan, $after, $passed, $from ),
					'passed' => $passed,
				);
			}

			++$hops;

			$passed = self::add_passed( $passed, $plan );
			$place  = $cursor;
			$plan   = $this->bulk->plan_set( $user, $type, $subtype, $field, $value, $mode, $place );
		}
	}

	/**
	 * Makes the answer of a part of a bulk "set": a SCAN-ONLY part is journalled by the engine (Engine::create_scan(), the same answer as any preview: the projection, the warnings,
	 * LEDGER_FULL when there is no room); any other plan goes the way it always went (create()). The answer of a part that continues from another says so ("continued_from"), the
	 * counts of the shares that were passed over before a part with items ("passed", counts only) and, when the last share had nothing to write and nothing more to scan, the reason
	 * "no_next"; a share with more to scan that could not be journalled because its value is not kept says "value_not_stored".
	 *
	 * @param int    $user The user who asks.
	 * @param array  $part The part, made by bulk_part().
	 * @param string $from The identifier of the operation it continues from, empty for none.
	 * @return array<string, mixed>
	 *
	 * @phpstan-param array{plan: Plan, scan: Plan|null, passed: array{parts: int, looked_at: int, unchanged: int, refused: int}} $part
	 */
	private function bulk_finish( int $user, array $part, string $from ): array {
		if ( null !== $part['scan'] ) {
			$answer = $this->settle( $this->engine->create_scan( $user, $part['scan'] ), $user, RevisionRecorder::failures() );
		} else {
			$answer = $this->create( Operation::KIND_BULK, '', $user, $part['plan'] );

			if ( $part['passed']['parts'] > 0 ) {
				$answer['passed'] = $part['passed'];
			}

			if ( 'refused' === ( $answer['status'] ?? '' ) && Code::SCAN_LIMIT === ( $answer['code'] ?? '' ) ) {
				$answer = array_replace(
					$answer,
					array(
						'reason'  => 'value_not_stored',
						'message' => BulkPlanner::reason_message( 'value_not_stored' ),
					)
				);
			}
		}

		if ( '' !== $from ) {
			$answer['continued_from'] = $from;

			if ( 'refused' === ( $answer['status'] ?? '' ) && Code::NOTHING_TO_DO === ( $answer['code'] ?? '' ) ) {
				$answer['reason'] = 'no_next';
			}
		}

		return $answer;
	}

	/**
	 * Plans one share of a source import, a redirect import or a CSV file: one call of the planner of the family, from a place, with the parameters of the job. The planner asks the source
	 * (its readers, the page of IDs, the file of the upload) and the rights of the person on every object itself; nothing is stored and nothing is read from a client but what the caller of this
	 * facade method gave.
	 *
	 * @param int                  $user     The user the part is made for.
	 * @param string               $kind     Operation::KIND_IMPORT, Operation::KIND_REDIRECTS or Operation::KIND_CSV.
	 * @param string               $provider A Provider identifier, empty for a CSV file.
	 * @param array<string, mixed> $params   The parameters of the job: for a source import scope, targets, mode, accept_semantic and taxonomy; for a CSV file upload and mode.
	 * @param int                  $at       The place the share starts from (an object or rule ID, or a row of the file).
	 */
	private function import_share( int $user, string $kind, string $provider, array $params, int $at ): Plan {
		return match ( $kind ) {
			Operation::KIND_REDIRECTS => $this->redirects->plan( $provider, array( 'after' => $at ) ),
			Operation::KIND_CSV => $this->csv->plan( (string) ( $params['upload'] ?? '' ), $at, (string) ( $params['mode'] ?? Provider::OVERWRITE ), $user ),
			default => $this->imports->plan( $provider, (string) ( $params['scope'] ?? '' ), array( 'after' => $at ) + $params, $user ),
		};
	}

	/**
	 * Plans the part of a source import, a redirect import or a CSV file that starts after a place. When the share that was looked at has nothing to write, more to look at and NO refused
	 * object, the part goes on to the next share itself (a cursor the planner made, never one that a client sent), at most IMPORT_HOPS more times; a share in which an object was refused ends
	 * it, so that a refusal is never passed over without a decision. When the share that ended it is an empty share with more to look at, the part is a SCAN-ONLY part: "scan" is the plan that
	 * ImportContinuation::scan_plan() makes of every share it covered (this part's lineage, the counts added up, the cursor it reached); "stuck" is true when such a share could not be made a
	 * scan (the place does not move forward, or what was counted does not add up), and "scan" is then null. In every other case "plan" is the plan the planner made (items, the end of the
	 * source, or a refusal: a source that cannot be read is the planner's refusal and is never an empty scan) and "passed" counts the shares that were passed over before it.
	 *
	 * @param int                  $user     The user the part is made for.
	 * @param string               $kind     Operation::KIND_IMPORT, Operation::KIND_REDIRECTS or Operation::KIND_CSV.
	 * @param string               $provider A Provider identifier, empty for a CSV file.
	 * @param array<string, mixed> $params   The parameters of the job (see import_share()).
	 * @param int                  $start    The place the part starts from.
	 * @param string               $from     The identifier of the operation the part continues from, empty for the first part of a job.
	 * @return array{plan: Plan, scan: Plan|null, stuck: bool, passed: array{parts: int, looked_at: int, unchanged: int, refused: int}}
	 */
	private function import_part( int $user, string $kind, string $provider, array $params, int $start, string $from ): array {
		$plan   = $this->import_share( $user, $kind, $provider, $params, $start );
		$shares = array();
		$passed = array(
			'parts'     => 0,
			'looked_at' => 0,
			'unchanged' => 0,
			'refused'   => 0,
		);
		$place  = $start;
		$hops   = 0;

		while ( true ) {
			$cursor = ImportContinuation::cursor_of( $kind, $plan, $place );

			if ( null === $cursor ) {
				return array(
					'plan'   => $plan,
					'scan'   => null,
					'stuck'  => ImportContinuation::is_empty_share( $kind, $plan ),
					'passed' => $passed,
				);
			}

			$shares[] = $plan;
			$scan     = ImportContinuation::scan_plan( $kind, $provider, $shares, $start, $from );
			$counts   = null === $scan ? null : ImportContinuation::scan_request( $kind, $provider, $scan->request, $scan->next );

			// A stretch that cannot be recorded as a scan is never passed over: it is reported.
			if ( null === $scan || null === $counts ) {
				return array(
					'plan'   => $plan,
					'scan'   => null,
					'stuck'  => true,
					'passed' => $passed,
				);
			}

			if ( $counts['refused'] > 0 || $hops >= self::IMPORT_HOPS ) {
				return array(
					'plan'   => $plan,
					'scan'   => $scan,
					'stuck'  => false,
					'passed' => $passed,
				);
			}

			++$hops;

			$passed = array(
				'parts'     => count( $shares ),
				'looked_at' => $counts['looked_at'],
				'unchanged' => $counts['unchanged'],
				'refused'   => $counts['refused'],
			);
			$place  = $cursor;
			$plan   = $this->import_share( $user, $kind, $provider, $params, $place );
		}
	}

	/**
	 * Makes the answer of a part of a source import, a redirect import or a CSV file: a SCAN-ONLY part is journalled by the engine (Engine::create_import_scan(), the same answer as any preview: the
	 * projection, the warnings, LEDGER_FULL when there is no room); a stretch that could not be recorded as a scan is refused (scan_limit, reason scan_unavailable, no cursor is given: nothing is
	 * left to type); a part with a page of an upload that the database could not give is a failure of the call; any other plan goes the way it always went (create()). The answer of a part that
	 * continues from another says so ("continued_from") and, when the last stretch had nothing to write and nothing more to look at, the reason "no_next"; the counts of the shares passed over
	 * before a part are in "passed" (counts only).
	 *
	 * @param int    $user     The user who asks.
	 * @param string $kind     Operation::KIND_IMPORT, Operation::KIND_REDIRECTS or Operation::KIND_CSV.
	 * @param string $provider A Provider identifier, empty for a CSV file.
	 * @param array  $part     The part, made by import_part().
	 * @param string $from     The identifier of the operation it continues from, empty for none.
	 * @return array<string, mixed>
	 *
	 * @phpstan-param array{plan: Plan, scan: Plan|null, stuck: bool, passed: array{parts: int, looked_at: int, unchanged: int, refused: int}} $part
	 */
	private function import_finish( int $user, string $kind, string $provider, array $part, string $from ): array {
		$plan = $part['plan'];

		if ( null !== $part['scan'] ) {
			// The counts of every share the scan covers are in the scan itself: nothing is said twice.
			$answer = $this->settle( $this->engine->create_import_scan( $user, $kind, $provider, $part['scan'] ), $user, RevisionRecorder::failures() );
		} else {
			if ( $part['stuck'] ) {
				$answer = $this->import_refused( 'scan_unavailable' );
			} elseif ( Operation::KIND_CSV === $kind && ! $plan->is_ok() && Code::READ_FAILED === $plan->code ) {
				// A row of the upload that the database could not provably give is a failure of the call, not a refusal of the request.
				$answer = $this->failed( Code::READ_FAILED );
			} else {
				$answer = $this->create( $kind, $provider, $user, $plan );
			}

			if ( $part['passed']['parts'] > 0 ) {
				$answer['passed'] = $part['passed'];
			}
		}

		if ( '' !== $from ) {
			$answer['continued_from'] = $from;

			if ( 'refused' === ( $answer['status'] ?? '' ) && Code::NOTHING_TO_DO === ( $answer['code'] ?? '' ) ) {
				$answer['reason'] = 'no_next';
			}
		}

		return $answer;
	}

	/**
	 * The refusal of the next part of a source import, a redirect import or a CSV file: the code that goes with the word, the word ("reason") and its fixed sentence.
	 *
	 * @param string               $reason A word of ImportContinuation::REASONS.
	 * @param array<string, mixed> $data   More data of the answer.
	 * @return array<string, mixed>
	 */
	private function import_refused( string $reason, array $data = array() ): array {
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
	 * The counters of the share that a plan made (looked at, left as they were, refused): whole numbers, zero for anything else.
	 *
	 * @param Plan $plan The plan of a share.
	 * @return array<string, int>
	 */
	private static function share_stats( Plan $plan ): array {
		$stats = is_array( $plan->request['stats'] ?? null ) ? $plan->request['stats'] : array();

		return array(
			'looked_at' => self::whole( $stats, 'looked_at' ),
			'unchanged' => self::whole( $stats, 'unchanged' ),
			'refused'   => self::whole( $stats, 'refused' ),
		);
	}

	/**
	 * The cursor that a part with nothing to write and more to scan reached, when it lies beyond the place the part started from; null for any other plan.
	 *
	 * @param Plan $plan The plan of a part.
	 * @param int  $from The place the part started from.
	 */
	private static function passed_to( Plan $plan, int $from ): ?int {
		$next   = $plan->request['next'] ?? null;
		$cursor = is_array( $next ) ? ( $next['after'] ?? null ) : null;

		return ! $plan->is_ok() && Code::SCAN_LIMIT === $plan->code && is_int( $cursor ) && $cursor > $from ? $cursor : null;
	}

	/**
	 * The counts of a part that was passed over, added to the counts so far (counts only: no ID, no value).
	 *
	 * @param array{parts: int, looked_at: int, unchanged: int, refused: int} $passed The counts so far.
	 * @param Plan                                                            $plan   The plan of the part that was passed over.
	 * @return array{parts: int, looked_at: int, unchanged: int, refused: int}
	 */
	private static function add_passed( array $passed, Plan $plan ): array {
		$stats = self::share_stats( $plan );

		return array(
			'parts'     => $passed['parts'] + 1,
			'looked_at' => $passed['looked_at'] + $stats['looked_at'],
			'unchanged' => $passed['unchanged'] + $stats['unchanged'],
			'refused'   => $passed['refused'] + $stats['refused'],
		);
	}

	/**
	 * A counter of a summary: a whole number, zero for anything else.
	 *
	 * @param array<array-key, mixed> $stats The counters.
	 * @param string                  $key   The counter.
	 */
	private static function whole( array $stats, string $key ): int {
		$value = $stats[ $key ] ?? null;

		return is_int( $value ) && $value > 0 ? $value : 0;
	}

	/**
	 * The refusal of the next part: the code that goes with the word, the word ("reason") and its fixed sentence.
	 *
	 * @param string               $reason A word of BulkPlanner::REASONS.
	 * @param array<string, mixed> $data   More data of the answer.
	 * @return array<string, mixed>
	 */
	private function next_refused( string $reason, array $data = array() ): array {
		$code = match ( $reason ) {
			'not_bulk_set' => Code::INVALID_REQUEST,
			'not_completed', 'unresolved_rows' => Code::WRONG_STATUS,
			'no_next' => Code::NOTHING_TO_DO,
			'changed_meanwhile' => Code::REVISION_MISMATCH,
			default => Code::UNAVAILABLE,
		};

		return array_replace( $this->refused( $code, array( 'reason' => $reason ) + $data ), array( 'message' => BulkPlanner::reason_message( $reason ) ) );
	}

	/**
	 * What the person may see of the objects of a part that were not written: the counts by state of the items they may see (the same projection every answer goes through), the sum
	 * of those ("items"), the objects that were looked at and refused when the part was planned ("refused": they are never items, so they are in no state and are added once, from the
	 * validated summary of BulkPlanner::summary_of(), or of ImportContinuation::summary_of() for a part of a source import, a redirect import or a CSV file, the same number the projection gives in "proceed.refused"), "total" (items plus refused: what the acknowledgment covers, besides the
	 * items the person may not see) and how many items they may not see ("hidden"). Numbers only: no object, no value. Null when the person has lost the right on the operation (nothing
	 * of it is told).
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

		// The objects that were looked at and refused when the part was planned (an ordinary part and a SCAN-ONLY one alike) are not items: they are counted once, from the validated
		// summary (numbers only, none is named), beside the items and never inside them.
		$refused = ( ImportContinuation::handles( $op ) ? ImportContinuation::summary_of( $op ) : BulkPlanner::summary_of( $op ) )['refused'] ?? 0;

		$out['items']   = $items;
		$out['refused'] = $refused;
		$out['total']   = $items + $refused;
		$out['hidden']  = self::whole( $shown, 'hidden' );

		return $out;
	}

	/**
	 * The answer for what the engine did: the projection, the warnings, and the housekeeping that follows the last part of a CSV job.
	 *
	 * @param EngineResult $result The answer of the engine (it carries the raw operation).
	 * @param int          $user   The user who asked.
	 * @param int          $before The number of revisions that failed to record before the call.
	 * @return array<string, mixed>
	 */
	private function settle( EngineResult $result, int $user, int $before ): array {
		$out = $this->view->result( $result, $user );

		if ( RevisionRecorder::failures() > $before ) {
			$out['warnings'][] = array(
				'code'    => Code::REVISION_LOST,
				'message' => Code::message( Code::REVISION_LOST ),
			);
		}

		$op = $result->operation;

		// The last part of a CSV job is finished: the private copy of the file is no longer needed. It is dropped by the CHECKED discard only: the person who made this call
		// has to be the owner of that upload (or an administrator) and to hold the CSV entitlement right now (both asked again on the snapshot the delete is conditioned
		// on), and only a document of this version with exactly that identifier is deleted. Nothing about the operation changes with the outcome of the cleanup: the status,
		// the code and the operation of the answer are the ones of the engine. What the cleanup did is told next to them, in "cleanup" (the word of the store: discarded,
		// gone, other, denied, blocked, unavailable, unconfirmed, failed; and the state of a blocked row), and anything that does not prove that the upload is no longer stored
		// (an upload that is somebody else's, newer, damaged, unreadable, or whose delete could not be confirmed) is also a warning; it is never reported as a successful
		// deletion, and it says nothing about whether the operation's own writes stand. An answer that the projection withheld (the person lost the right on the operation) carries no cleanup.
		if ( $result->is_ok() && null !== $op && null !== ( $out['operation'] ?? null ) && Operation::KIND_CSV === $op->kind && Operation::COMPLETED === $op->status && null === $op->next && is_string( $op->request['upload'] ?? null ) ) {
			$cleanup = $this->uploads->discard_checked(
				$op->request['upload'],
				fn ( int $owner ): bool => $owner === $user || $this->rights->may_manage( $owner, $user ),
				fn (): bool => $this->rights->may_run( Operation::KIND_CSV, $user )
			);

			$out['cleanup'] = array(
				'upload' => $cleanup['status'],
				'state'  => $cleanup['state'],
			);

			if ( ! in_array( $cleanup['status'], array( UploadStore::DISCARDED, UploadStore::GONE, UploadStore::OTHER ), true ) ) {
				$out['warnings'][] = array(
					'code'    => Code::UPLOAD_UNCONFIRMED,
					'message' => Code::message( Code::UPLOAD_UNCONFIRMED ),
				);
			}
		}

		// The redirect rule file child recognizes only its own valid final operation. After its checked discard it projects the SAME EngineResult again: if the person lost a permission meanwhile it
		// withholds the stale operation and every detail of it, otherwise it shows a fresh per-item projection. Either way the status, the code and the recorder warnings of the engine are kept and
		// "cleanup" (and, when the upload is not proven gone, a warning) is added: a failed cleanup alone never changes the engine's outcome, while a lost permission can withhold the projection
		// (that does not undo anything that was written). Nothing above is skipped for it.
		if ( null !== $this->redirect_csv ) {
			$out = $this->redirect_csv->cleanup( $result, $user, $out );
		}

		return $out;
	}

	/**
	 * The entries of every document in one list, newest first: by time, then by document (the SEO fields, the focus, the schema), then by number.
	 *
	 * @param list<array<string, mixed>> $entries The entries.
	 * @return list<array<string, mixed>>
	 */
	private static function newest_first( array $entries ): array {
		$rank = array(
			'seo'    => 0,
			'focus'  => 1,
			'schema' => 2,
		);

		usort(
			$entries,
			static fn ( array $left, array $right ): int => array( $right['time'], $rank[ $left['document'] ] ?? 3, $right['id'] ) <=> array( $left['time'], $rank[ $right['document'] ] ?? 3, $left['id'] )
		);

		return $entries;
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
	 * A refusal: nothing was changed.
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
	 * A failure of a read.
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
