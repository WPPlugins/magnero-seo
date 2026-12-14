<?php
/**
 * The fixed reason codes of link editing.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\LinkEditing;

/**
 * Every reason a post is not edited, a write stopped or an operation was refused, as a short lower-case word. A code is the only thing that
 * is stored, logged or sent to a client about a failure: never a value, an address, a piece of a body, a query or the message of an exception.
 * The words people read are in the messages of the screen (LinkEditMessages); the codes here are what the tools and the journal carry.
 */
final class Code {

	// A post that was not planned.
	public const FORBIDDEN        = 'forbidden';
	public const NOT_FOUND        = 'not_found';
	public const UNSUPPORTED      = 'unsupported_type';
	public const BAD_STATUS       = 'bad_status';
	public const TOO_LARGE        = 'too_large';
	public const INVALID_UTF8     = 'invalid_utf8';
	public const UNREADABLE       = 'unreadable_html';
	public const NO_MATCH         = 'no_match';
	public const EDIT_CAPACITY    = 'edit_capacity';
	public const SOURCE_IS_TARGET = 'source_is_target';
	public const DUPLICATE        = 'duplicate_source';
	public const NO_ENGINE        = 'html_api_missing';
	public const MATCH_BUDGET     = 'match_budget';

	// A post that was planned but not written.
	public const CONTENT_CHANGED     = 'content_changed';
	public const PLAN_CHANGED        = 'plan_changed';
	public const TARGET_NOT_ELIGIBLE = 'target_not_eligible';
	public const JOURNAL_FAILED      = 'journal_failed';
	public const JOURNAL_FULL        = 'journal_full';
	public const WRITE_FAILED        = 'write_failed';
	public const DB_ERROR            = 'db_error';
	public const OWNER_GONE          = 'owner_gone';
	public const FORBIDDEN_NOW       = 'forbidden_now';
	public const EXCEPTION           = 'exception';
	public const CANCELLED           = 'cancelled';
	public const RETRY_LIMIT         = 'retry_limit';
	public const SAVE_FAILED         = 'ledger_save_failed';

	// A post that was written, with a remark.
	public const EVENTS_FAILED = 'events_failed';
	public const RECOVERED     = 'recovered';

	// A rollback of one post that did not happen.
	public const UNDO_CONFLICT  = 'undo_conflict';
	public const ENTRY_MISSING  = 'entry_missing';
	public const UNDO_FAILED    = 'undo_failed';
	public const UNDO_FORBIDDEN = 'undo_forbidden';
	public const UNDO_INVALID   = 'undo_patch_invalid';
	public const IN_FLIGHT      = 'in_flight';

	// An operation or a request that was refused.
	public const JOURNAL_CAPACITY = 'journal_capacity';
	public const LEDGER_FULL      = 'ledger_full';
	public const LEDGER_BLOCKED   = 'ledger_blocked';
	public const STORE_FAILED     = 'store_failed';
	public const WRONG_SITE       = 'wrong_site';
	public const BUSY             = 'busy';
	public const STALE            = 'stale';
	public const EXPIRED          = 'expired';
	public const UNKNOWN          = 'operation_not_found';
	public const BAD_STATE        = 'bad_state';
	public const BAD_DIGEST       = 'digest_mismatch';
	public const BAD_REVISION     = 'revision_mismatch';
	public const QUEUE_BUSY       = 'another_edit_running';
	public const QUEUE_BLOCKED    = 'queue_blocked';
	public const QUEUE_FAILED     = 'queue_failed';
	public const NOT_WIRED        = 'not_wired';
	public const INVALID          = 'invalid_request';
	public const NO_OBJECTS       = 'nothing_to_edit';
	public const TARGET_INVALID   = 'target_invalid';
	public const OLD_INVALID      = 'old_invalid';
	public const RULES_BLOCKED    = 'rules_blocked';
	public const RULES_FULL       = 'rules_full';
	public const RULE_UNKNOWN     = 'rule_not_found';
	public const RULE_DUPLICATE   = 'rule_duplicate';
	public const DISABLED         = 'render_disabled';

	/**
	 * Whether a value is a code (the shape every stored code has).
	 *
	 * @param mixed $value Any value.
	 */
	public static function is_valid( mixed $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/^[a-z0-9_]{0,24}$/D', $value );
	}
}
