<?php
/**
 * The tools of the portability family.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\MCP;

use Closure;
use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\MCP\Outcome;
use MagneroSEO\Domain\Portability\Capacity;
use MagneroSEO\Domain\Portability\Code;
use MagneroSEO\Domain\Portability\Item;
use MagneroSEO\Domain\Portability\Provider;
use MagneroSEO\Infrastructure\WordPress\Portability\BulkPlanner;
use MagneroSEO\Infrastructure\WordPress\Portability\ImportContinuation;
use MagneroSEO\Infrastructure\WordPress\Portability\RedirectCsv;
use MagneroSEO\Infrastructure\WordPress\Portability\Services as PortabilityServices;
use MagneroSEO\Infrastructure\WordPress\Redirects\RuleRows;

/**
 * A thin translation between a tool call and the facade of the family (Portability\Services), which is the same facade the Data screen calls, with the signed-in user
 * as the person every call is made for. The handler adds no rule: the Guard has already asked the switches, the user, the channel and the permission or capability of the
 * tool (and the right on the very object for the tools that name one), the Validator has already enforced the closed schema, and the facade and the engine ask the
 * rest (the kind of operation, the owner or administrator rule, the right on every object at the moment of its write).
 *
 * The facade is given as a closure that is called only here, the first time a call that passed the Guard needs it (never at boot, never for a refused caller). The
 * answer of the facade is a plain array; its words become the status of an Outcome: a refusal for a right is "forbidden", an operation, upload or revision that is not
 * there is "not_found", a confirmation of another or an outdated preview is "stale", a state that does not allow the call (wrong status, a full ledger, an expired
 * preview) is "blocked", a run in progress is "busy", an input that is not valid is "invalid_input", and what the engine could not finish is "failed". The word of the
 * facade is kept as the reason. Nothing here returns a path, an address, an option name or a secret, and the audit counts only how many objects a call wrote.
 */
final class PortabilityHandler implements Handler {

	/**
	 * The words of a refusal and the status each one is.
	 */
	private const FORBIDDEN = array( Code::NOT_PERMITTED, Code::FORBIDDEN );
	private const NOT_FOUND = array( Code::NOT_FOUND, Code::OBJECT_MISSING, Code::UPLOAD_GONE, Code::REVISION_NOT_FOUND, Code::PROVIDER_ABSENT );
	private const STALE     = array( Code::DIGEST_MISMATCH, Code::REVISION_MISMATCH, Code::STALE_FIELD, Code::REVISION_STALE );
	private const BUSY      = array( Code::BUSY, Code::CLAIM_TOO_RECENT );
	private const BLOCKED   = array( Code::WRONG_STATUS, Code::PREVIEW_EXPIRED, Code::LEDGER_FULL, Code::LEDGER_BLOCKED, Code::WRONG_BLOG, Code::BLOCKED_DOCUMENT, Code::FUTURE_DOCUMENT, Code::CORRUPT_DOCUMENT, Code::DUPLICATE_ROWS, Code::SCHEMA_UNAVAILABLE, Code::NOTHING_TO_DO, Code::CAPACITY, Code::SCAN_LIMIT, Code::SCHEMA_OVER, Code::REVISION_OMITTED );

	/**
	 * The most described rows a refused redirect rules file carries as issues.
	 */
	private const UPLOAD_ISSUES = 50;

	/**
	 * The closed list of the words a described row may carry: the header words of RedirectCsv and the row words of RedirectUploadStore::ERROR_COLUMNS.
	 */
	private const UPLOAD_WORDS = array( 'unknown_column', 'duplicate_column', 'required', 'invalid_value', 'too_long', 'unknown_key', 'invalid_type', 'invalid_status', 'invalid_match_type', 'invalid_query_mode', 'invalid_rule', 'invalid_schedule', 'self_redirect' );

	/**
	 * Creates the handler.
	 *
	 * @param Closure $resolve Answers the facade, or null while the family is not wired.
	 *
	 * @phpstan-param Closure(): ?PortabilityServices $resolve
	 */
	public function __construct( private readonly Closure $resolve ) {
	}

	/**
	 * Runs one tool.
	 *
	 * @param string               $tool The tool name.
	 * @param array<string, mixed> $args The validated input.
	 * @param bool                 $dry  Whether the call is a dry run (no tool of this family has one).
	 */
	public function call( string $tool, array $args, bool $dry ): Outcome {
		$services = ( $this->resolve )();

		if ( ! $services instanceof PortabilityServices ) {
			return Outcome::refused( Outcome::UNAVAILABLE );
		}

		$user      = get_current_user_id();
		$id        = isset( $args['operation_id'] ) && is_string( $args['operation_id'] ) ? $args['operation_id'] : '';
		$mode      = isset( $args['mode'] ) && is_string( $args['mode'] ) ? $args['mode'] : Provider::KEEP;
		$documents = false !== ( $args['documents'] ?? true );

		return match ( $tool ) {
			'portability-providers' => $this->read( $services->providers( $user ) ),
			'portability-mapping' => $this->read( $services->mapping( $user, (string) ( $args['provider'] ?? '' ) ) ),
			'portability-operations' => $this->read( $services->operations( $user ) ),
			'portability-operation' => $this->read( $services->operation( $user, $id ) ),
			'portability-history' => $this->read( $services->history( $user ) ),
			'portability-rollback-preview' => $this->read( $services->rollback_preview( $user, $id ) ),
			'portability-settings-export' => $this->read( $services->export_bundle( $user, $documents, (int) ( $args['redirects_after'] ?? 0 ) ) ),
			'portability-csv-export' => $this->read( $services->csv_export( $user, (string) ( $args['type'] ?? '' ), (string) ( $args['taxonomy'] ?? '' ), (int) ( $args['after_id'] ?? 0 ), (int) ( $args['limit'] ?? 25 ) ) ),
			'portability-bulk-list' => $this->read( $services->bulk_list( $user, (string) ( $args['type'] ?? '' ), (string) ( $args['subtype'] ?? '' ), (int) ( $args['after_id'] ?? 0 ), (int) ( $args['per_page'] ?? 20 ), (string) ( $args['missing'] ?? '' ) ) ),
			'portability-post-revisions' => $this->read( $services->revisions( $user, Item::OBJECT_POST, (int) ( $args['post_id'] ?? 0 ), '', isset( $args['document'] ) && is_string( $args['document'] ) ? $args['document'] : '' ) ),
			'portability-term-revisions' => $this->read( $services->revisions( $user, Item::OBJECT_TERM, (int) ( $args['term_id'] ?? 0 ), (string) ( $args['taxonomy'] ?? '' ) ) ),
			'portability-import-preview' => $this->next_part( $services->preview_import( $user, (string) ( $args['provider'] ?? '' ), (string) ( $args['scope'] ?? '' ), self::import_params( $args ) ), 'after_id', true ),
			'portability-settings-preview' => $this->written( $services->preview_bundle( $user, (string) ( $args['json'] ?? '' ), $mode ) ),
			'portability-csv-upload' => $this->written( $services->csv_upload( $user, (string) ( $args['csv'] ?? '' ), (string) ( $args['name'] ?? '' ) ), 'rows' ),
			'portability-csv-preview' => $this->next_part( $services->csv_preview( $user, (string) ( $args['upload_id'] ?? '' ), (int) ( $args['offset'] ?? 0 ), $mode ), 'offset', true ),
			'portability-csv-discard' => $this->written( $services->csv_discard( $user, (string) ( $args['upload_id'] ?? '' ) ), '' ),
			'portability-bulk-preview-edits' => $this->written( $services->bulk_preview_edits( $user, (string) ( $args['type'] ?? '' ), (string) ( $args['taxonomy'] ?? '' ), self::edits( $args ), $mode ) ),
			'portability-bulk-preview-set' => $this->next_part( $services->bulk_preview_set( $user, (string) ( $args['type'] ?? '' ), (string) ( $args['subtype'] ?? '' ), (string) ( $args['field'] ?? '' ), $args['value'] ?? null, $mode, (int) ( $args['after_id'] ?? 0 ) ), 'value' ),
			'portability-bulk-next-preview' => $this->next_part( $services->bulk_next( $user, $id, (string) ( $args['digest'] ?? '' ), (int) ( $args['revision'] ?? 0 ), true === ( $args['acknowledge_unresolved'] ?? false ) ) ),
			'portability-import-next-preview' => $this->next_part( $services->import_next( $user, $id, (string) ( $args['digest'] ?? '' ), (int) ( $args['revision'] ?? 0 ), true === ( $args['acknowledge_unresolved'] ?? false ) ), 'operation_id', true ),
			'portability-post-restore-preview' => $this->written( $services->restore_preview( $user, Item::OBJECT_POST, (int) ( $args['post_id'] ?? 0 ), '', (int) ( $args['revision'] ?? 0 ), self::names( $args['fields'] ?? array() ), self::values( $args['latest'] ?? array() ), isset( $args['document'] ) && is_string( $args['document'] ) ? $args['document'] : 'seo', self::hashes( $args['latest_hashes'] ?? array() ) ) ),
			'portability-term-restore-preview' => $this->written( $services->restore_preview( $user, Item::OBJECT_TERM, (int) ( $args['term_id'] ?? 0 ), (string) ( $args['taxonomy'] ?? '' ), (int) ( $args['revision'] ?? 0 ), self::names( $args['fields'] ?? array() ), self::values( $args['latest'] ?? array() ) ) ),
			'portability-confirm' => $this->written( $services->confirm( $user, $id, (string) ( $args['digest'] ?? '' ), (int) ( $args['revision'] ?? 0 ) ), 'applied' ),
			'portability-resume' => $this->written( $services->resume( $user, $id ), 'applied' ),
			'portability-cancel' => $this->written( $services->cancel( $user, $id ), '' ),
			'portability-rollback' => true === ( $args['confirm'] ?? false ) ? $this->written( $services->rollback( $user, $id ), 'undone' ) : Outcome::refused( Outcome::INVALID, array( new Issue( 'confirm', 'invalid', 'This field was refused.' ) ) ),
			'portability-release' => true === ( $args['confirm'] ?? false ) ? $this->written( $services->release( $user, $id ), 'released' ) : Outcome::refused( Outcome::INVALID, array( new Issue( 'confirm', 'invalid', 'This field was refused.' ) ) ),
			'portability-redirect-csv-upload' => $this->redirect_upload( $services->redirect_csv_upload( $user, (string) ( $args['csv'] ?? '' ), (string) ( $args['name'] ?? '' ) ) ),
			'portability-redirect-csv-status' => $this->read( $services->redirect_csv_status( $user ) ),
			'portability-redirect-csv-preview' => $this->next_part( $services->redirect_csv_preview( $user, (string) ( $args['upload_id'] ?? '' ) ), 'upload_id', true ),
			'portability-redirect-csv-discard' => true === ( $args['confirm'] ?? false ) ? $this->written( $services->redirect_csv_discard( $user, (string) ( $args['upload_id'] ?? '' ) ), '' ) : Outcome::refused( Outcome::INVALID, array( new Issue( 'confirm', 'invalid', 'This field was refused.' ) ) ),
			'portability-redirect-csv-export' => $this->read( $services->redirect_csv_export( $user, (int) ( $args['after_id'] ?? 0 ), (int) ( $args['limit'] ?? 100 ) ) ),
			default => Outcome::refused( Outcome::UNAVAILABLE ),
		};
	}

	/**
	 * The outcome of a read.
	 *
	 * @param array<string, mixed> $answer What the facade answered.
	 */
	private function read( array $answer ): Outcome {
		return 'ok' === ( $answer['status'] ?? '' ) ? Outcome::read( self::data( $answer ) ) : self::refusal( $answer, false );
	}

	/**
	 * The outcome of a call that stores or changes something. "partial" is a success (a run that saved its place), "continue" is a preview that found nothing to store in its
	 * share (nothing was attempted), and everything else is a refusal or a failure with its word.
	 *
	 * @param array<string, mixed> $answer What the facade answered.
	 * @param string               $count  What the audit counts: "applied", "undone", "released" (the objects of that kind in the operation), "rows" (the rows of an upload) or "" (one record).
	 */
	private function written( array $answer, string $count = '' ): Outcome {
		$status = (string) ( $answer['status'] ?? '' );

		if ( 'continue' === $status ) {
			return Outcome::preview( self::data( $answer ) );
		}

		if ( 'ok' === $status || 'partial' === $status ) {
			return Outcome::done( self::data( $answer ), self::count_of( $answer, $count ) );
		}

		return self::refusal( $answer, true );
	}

	/**
	 * The outcome of a part of a bulk set, of a source import, of a redirect import or of a CSV file (the first part, which may be a scan-only preview, and the next part): as every call that
	 * stores a preview, except that a refusal that carries a "reason" word of its own (a word of BulkPlanner::REASONS for a bulk set, a word of ImportContinuation::REASONS for the other
	 * three: why the part cannot continue, or why a stretch could not be recorded) says it as an issue on the operation, the fixed word and its fixed sentence, so a caller can tell why. The
	 * two families have their own words and their own sentences, chosen by the caller and never guessed from the word, because several words are shared and are explained differently. A
	 * word that the family does not have is not carried. The answer never holds the value, the type, the subtype, the field, the source, the mode, the file, the taxonomy or the cursor of the
	 * stored part.
	 *
	 * @param array<string, mixed> $answer What the facade answered.
	 * @param string               $path   The input a reason is about: "operation_id" (the part that was continued from), "value" (the first part of a bulk job whose value is too large to keep), or "after_id" or "offset" (the place the explicit first part of an import or a CSV file started from).
	 * @param bool                 $import Whether the answer is one of a source import, a redirect import or a CSV file (the words of ImportContinuation), not of a bulk set (the words of BulkPlanner).
	 */
	private function next_part( array $answer, string $path = 'operation_id', bool $import = false ): Outcome {
		$reason = $answer['reason'] ?? null;
		$words  = $import ? ImportContinuation::REASONS : BulkPlanner::REASONS;

		if ( 'refused' !== ( $answer['status'] ?? '' ) || ! is_string( $reason ) || ! in_array( $reason, $words, true ) ) {
			return $this->written( $answer );
		}

		$issues = array( new Issue( $path, $reason, $import ? ImportContinuation::reason_message( $reason ) : BulkPlanner::reason_message( $reason ) ) );

		// A stored part that cannot continue is a state that does not allow the call (blocked), not a part of the server that is missing.
		if ( Code::UNAVAILABLE === ( $answer['code'] ?? '' ) ) {
			return Outcome::refused( Outcome::BLOCKED, $issues, false, Code::UNAVAILABLE );
		}

		return self::refusal( $answer, true, $issues );
	}

	/**
	 * The outcome of a redirect rules file upload. A stored file is a write like any other (the count is its rules). A file the service REFUSED may still carry the description of the
	 * rows it left out; the refusal of an Outcome has no data, so those descriptions are carried as issues (upload_issues()) and nothing else of the file is. A failure carries none, and no
	 * success is made up to carry a diagnostic.
	 *
	 * @param array<string, mixed> $answer What the facade answered.
	 */
	private function redirect_upload( array $answer ): Outcome {
		if ( 'refused' !== ( $answer['status'] ?? '' ) ) {
			return $this->written( $answer, 'rows' );
		}

		return self::refusal( $answer, true, self::upload_issues( $answer ) );
	}

	/**
	 * The issues of a refused rules file: at most UPLOAD_ISSUES described rows, each only from a closed line, a column of the rule columns (or none) and a word of the CLOSED list UPLOAD_WORDS,
	 * with a fixed sentence chosen by the word, and one more issue (csv.more) when rows are described that are not carried. No cell, message, name, file text or definition is read from the answer
	 * or returned. The "errors" value must be a list of at most RedirectCsv::MAX_ERRORS entries, checked BEFORE the loop (anything else gives no issue), and an entry must have exactly the keys line,
	 * column and code; an entry of any other shape or with a word outside the list is dropped, never repaired.
	 *
	 * @param array<string, mixed> $answer What the facade answered.
	 * @return Issue[]
	 */
	private static function upload_issues( array $answer ): array {
		$errors = $answer['errors'] ?? null;

		if ( ! is_array( $errors ) || ! array_is_list( $errors ) || count( $errors ) > RedirectCsv::MAX_ERRORS ) {
			return array();
		}

		$issues = array();

		foreach ( $errors as $error ) {
			if ( count( $issues ) >= self::UPLOAD_ISSUES ) {
				break;
			}

			if ( ! is_array( $error ) || 3 !== count( $error ) || ! array_key_exists( 'line', $error ) || ! array_key_exists( 'column', $error ) || ! array_key_exists( 'code', $error ) ) {
				continue;
			}

			$line   = $error['line'];
			$column = $error['column'];
			$word   = $error['code'];

			if ( ! is_int( $line ) || $line < 1 || $line > Capacity::CSV_BYTES + 1 || ! is_string( $column ) || ! is_string( $word ) || ! in_array( $word, self::UPLOAD_WORDS, true ) ) {
				continue;
			}

			if ( '' !== $column && ! in_array( $column, RuleRows::COLUMNS, true ) ) {
				continue;
			}

			$issues[] = new Issue( 'line_' . $line . ( '' === $column ? '' : '.' . $column ), $word, self::upload_sentence( $word ) );
		}

		$count = $answer['error_count'] ?? null;
		$total = is_int( $count ) && $count >= 0 && $count <= Capacity::CSV_ROWS ? $count : count( $errors );

		if ( array() !== $issues && $total > count( $issues ) ) {
			$issues[] = new Issue( 'csv.more', 'more_errors', 'More rows were left out than are listed here.' );
		}

		return $issues;
	}

	/**
	 * The fixed sentence of the word of a described row (never the text of the parser).
	 *
	 * @param string $word The fixed word.
	 */
	private static function upload_sentence( string $word ): string {
		return match ( $word ) {
			'unknown_column' => 'The first row has a column that is not a column of a redirect rule.',
			'duplicate_column' => 'The first row names this column more than once.',
			'required' => 'A required column (source or status) is missing from the first row, or a required cell of this row is empty.',
			Code::INVALID_VALUE => 'This row has the wrong number of cells or a value that is not valid, and was left out.',
			Code::TOO_LONG => 'This cell is too long, and the row was left out.',
			'unknown_key' => 'This row names a rule field that does not exist, and was left out.',
			'invalid_type' => 'A cell of this row has the wrong kind of value, and the row was left out.',
			'invalid_status' => 'The status of this row is not one a redirect can have, and the row was left out.',
			'invalid_match_type' => 'The match type of this row is not valid, and the row was left out.',
			'invalid_query_mode' => 'The query mode of this row is not valid, and the row was left out.',
			'invalid_rule' => 'This row is not a valid redirect rule, and was left out.',
			'invalid_schedule' => 'The schedule of this row is not valid, and the row was left out.',
			'self_redirect' => 'The target of this row sends the source to itself, and the row was left out.',
			default => 'This row was left out.',
		};
	}

	/**
	 * The refusal an answer stands for.
	 *
	 * @param array<string, mixed> $answer    What the facade answered.
	 * @param bool                 $attempted Whether a service was asked to write.
	 * @param Issue[]              $issues    The issues to carry (none for most refusals: the word of the facade is the reason).
	 */
	private static function refusal( array $answer, bool $attempted, array $issues = array() ): Outcome {
		$code   = (string) ( $answer['code'] ?? '' );
		$status = (string) ( $answer['status'] ?? '' );

		if ( 'failed' === $status ) {
			return Outcome::refused( Outcome::FAILED, $issues, $attempted, $code );
		}

		return match ( true ) {
			in_array( $code, self::FORBIDDEN, true ) => Outcome::refused( Outcome::FORBIDDEN, $issues, false, $code ),
			in_array( $code, self::NOT_FOUND, true ) => Outcome::refused( Outcome::NOT_FOUND, $issues, false, $code ),
			in_array( $code, self::STALE, true ) => Outcome::refused( Outcome::STALE, $issues, $attempted, $code ),
			in_array( $code, self::BUSY, true ) => Outcome::refused( Outcome::BUSY, $issues, $attempted, $code ),
			in_array( $code, self::BLOCKED, true ) => Outcome::refused( Outcome::BLOCKED, $issues, $attempted, $code ),
			Code::UNAVAILABLE === $code => Outcome::refused( Outcome::UNAVAILABLE, $issues, false, $code ),
			default => Outcome::refused( Outcome::INVALID, $issues, false, $code ),
		};
	}

	/**
	 * What a caller may read of an answer: everything but the status word (the Outcome has its own).
	 *
	 * @param array<string, mixed> $answer What the facade answered.
	 * @return array<string, mixed>
	 */
	private static function data( array $answer ): array {
		unset( $answer['status'] );

		return $answer;
	}

	/**
	 * The number of records a call touched, for the audit.
	 *
	 * @param array<string, mixed> $answer What the facade answered.
	 * @param string               $count  See written().
	 */
	private static function count_of( array $answer, string $count ): int {
		$operation = $answer['operation'] ?? null;
		$counts    = is_array( $operation ) && is_array( $operation['counts'] ?? null ) ? $operation['counts'] : array();

		return match ( $count ) {
			'applied' => (int) ( $counts['applied'] ?? 0 ),
			'undone' => (int) ( $counts['undone'] ?? 0 ) + (int) ( $counts['undo_partial'] ?? 0 ),
			'released' => (int) ( $counts['released'] ?? 0 ),
			'rows' => (int) ( $answer['rows'] ?? 0 ),
			default => 1,
		};
	}

	/**
	 * The parameters of an import preview.
	 *
	 * @param array<string, mixed> $args The validated input.
	 * @return array<string, mixed>
	 */
	private static function import_params( array $args ): array {
		return array(
			'mode'            => isset( $args['mode'] ) && is_string( $args['mode'] ) ? $args['mode'] : Provider::KEEP,
			'accept_semantic' => true === ( $args['accept_semantic'] ?? false ),
			'targets'         => self::names( $args['targets'] ?? array( Provider::TARGET_SEO, Provider::TARGET_FOCUS ) ),
			'taxonomy'        => isset( $args['taxonomy'] ) && is_string( $args['taxonomy'] ) ? $args['taxonomy'] : '',
			'after'           => (int) ( $args['after_id'] ?? 0 ),
		);
	}

	/**
	 * The edits of a bulk preview.
	 *
	 * @param array<string, mixed> $args The validated input.
	 * @return list<array{id: int, set: array<string, mixed>, saw: array<string, mixed>}>
	 */
	private static function edits( array $args ): array {
		$edits = array();

		foreach ( is_array( $args['edits'] ?? null ) ? $args['edits'] : array() as $edit ) {
			if ( ! is_array( $edit ) || ! is_int( $edit['id'] ?? null ) ) {
				continue;
			}

			$edits[] = array(
				'id'  => $edit['id'],
				'set' => self::values( $edit['set'] ?? array() ),
				'saw' => self::values( $edit['saw'] ?? array() ),
			);
		}

		return $edits;
	}

	/**
	 * A list of words (strings only).
	 *
	 * @param mixed $given The list.
	 * @return list<string>
	 */
	private static function names( mixed $given ): array {
		$out = array();

		foreach ( is_array( $given ) ? $given : array() as $name ) {
			if ( is_string( $name ) ) {
				$out[] = $name;
			}
		}

		return $out;
	}

	/**
	 * The hashes of an object of fields (a text each: the hash of the value a field holds now, as the read of the revisions answered it).
	 *
	 * @param mixed $hashes The object.
	 * @return array<string, string>
	 */
	private static function hashes( mixed $hashes ): array {
		$out = array();

		foreach ( is_array( $hashes ) ? $hashes : array() as $field => $hash ) {
			if ( is_string( $field ) && is_string( $hash ) ) {
				$out[ $field ] = $hash;
			}
		}

		return $out;
	}

	/**
	 * The values of an object of fields (a text, a boolean or null each; the keys are the closed list of the schema).
	 *
	 * @param mixed $values The object.
	 * @return array<string, mixed>
	 */
	private static function values( mixed $values ): array {
		$out = array();

		foreach ( is_array( $values ) ? $values : array() as $field => $value ) {
			if ( is_string( $field ) && ( null === $value || is_string( $value ) || is_bool( $value ) ) ) {
				$out[ $field ] = $value;
			}
		}

		return $out;
	}
}
