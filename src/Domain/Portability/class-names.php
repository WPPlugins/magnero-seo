<?php
/**
 * The exact names of everything the portability module stores, and of the hooks it listens to or fires.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Portability;

/**
 * One place for the stored names of the portability family (imports, exports, the bulk editor and the SEO field revisions). The
 * data register (Domain\OwnedData) is the product's list of what an uninstall deletes, by full key and never by prefix, so every name
 * here is a literal full key: the register can take the lists below as they are.
 *
 * What the module stores, and nowhere else:
 *
 *  - Twelve operation slots (options, non-autoloaded, one versioned JSON document each, at most 256 KiB). An operation (a preview, a run, a
 *    finished run that can still be taken back) lives in exactly one slot for its whole life; the first two hex digits of its identifier are
 *    the slot, so it is found by reading one row. A slot is created by an INSERT that fails when the row exists, so two requests can never
 *    take the same slot, and an operation that still promises a rollback is never dropped to make room (see SlotStore).
 *  - The history (one option): a short, bounded list of what finished, with counts only (no object, no value, no text of a post).
 *  - The upload (one option): the parsed rows of the last CSV file a person sent in, kept privately and only until it is used, discarded or old
 *    (see Capacity::UPLOAD_TTL). No file is ever written to the uploads folder or anywhere else.
 *  - The redirect upload (one option): the same kind of private, short-lived copy for a redirect rule CSV file, a row of its own (see OPTION_REDIRECT_UPLOAD), bound to the actor and to the site.
 *  - The field revisions: one post meta row and one term meta row per object (META_REVISIONS), holding the changed SEO fields of the last edits,
 *    bounded in count, bytes and age. They go with the object when WordPress deletes it.
 *  - The typed revisions: one post meta row per post (META_TYPED_REVISIONS), holding the last changes of the focus document (the keyphrases and the cornerstone
 *    mark) and of the typed schema entries of that post, with typed values (a list stays a list, a switch stays a switch, an entry stays an entry), bounded in
 *    count, bytes and age. It is a row of its own and NOT a new version of META_REVISIONS: the SEO history keeps its version 1, byte for byte, and a build that
 *    does not know the typed row never reads or replaces it. It goes with the post when WordPress deletes it.
 *
 * Nothing here creates a table, a cron event, a transient, a role, a capability, a file or a user meta row.
 */
final class Names {

	/**
	 * The operation slots, in order. The slot number is the position in this list.
	 */
	public const SLOT_OPTIONS = array(
		'magneroseo_portability_op_01',
		'magneroseo_portability_op_02',
		'magneroseo_portability_op_03',
		'magneroseo_portability_op_04',
		'magneroseo_portability_op_05',
		'magneroseo_portability_op_06',
		'magneroseo_portability_op_07',
		'magneroseo_portability_op_08',
		'magneroseo_portability_op_09',
		'magneroseo_portability_op_10',
		'magneroseo_portability_op_11',
		'magneroseo_portability_op_12',
	);

	/**
	 * The bounded history of finished operations (counts and words only), one non-autoloaded, versioned JSON text written only by compare and swap.
	 */
	public const OPTION_HISTORY = 'magneroseo_portability_history';

	/**
	 * The private, bounded and short-lived copy of the rows of the last CSV file that was sent in, one non-autoloaded, versioned JSON text.
	 */
	public const OPTION_UPLOAD = 'magneroseo_portability_upload';

	/**
	 * The private, bounded and short-lived copy of the rows of the last redirect rule CSV file that was sent in (the rule definitions and the described row problems, never the bytes of the
	 * file), one non-autoloaded, versioned JSON text of its own. It is a row of its own and NOT a new version of OPTION_UPLOAD: the SEO upload keeps its version 1, byte for byte, and neither
	 * store ever reads, replaces or removes the row of the other.
	 */
	public const OPTION_REDIRECT_UPLOAD = 'magneroseo_portability_redirect_upload';

	/**
	 * The record of the "found SEO data of another plugin" notice: what the last cheap look found, when, and the sources the person dismissed (see Domain\Portability\ImportHint). One non-autoloaded,
	 * versioned JSON text of at most 2 KiB, written by compare and swap; it holds counts and source names only and is a cache and a preference, never an operation.
	 */
	public const OPTION_IMPORT_HINT = 'magneroseo_portability_import_hint';

	/**
	 * The field revisions of one post or one term: the changed SEO fields of the last edits, one row, canonical JSON, written only by compare and swap.
	 */
	public const META_REVISIONS = '_magneroseo_revisions';

	/**
	 * The typed revisions of one post: the last changes of its focus document and of its typed schema entries, one row, canonical JSON, written only by compare
	 * and swap. A key of its own (posts only: a term has neither document), so that the SEO history of META_REVISIONS stays exactly as it is.
	 */
	public const META_TYPED_REVISIONS = '_magneroseo_typed_revisions';

	/**
	 * The action the SEO document repository fires after it changed the stored fields of a post or a term (object type, ID, document before, document after).
	 * The revision recorder listens to it; the engine of this module fires it too, for its own writes, with the same arguments.
	 */
	public const EVENT_META_WRITTEN = 'magneroseo_meta_written';

	/**
	 * The action that the focus store (document "focus") and the schema entries service (document "schema") fire after a change of the stored document of a post
	 * was really written and read back: the document name, the post ID, the normalised document before (null when the document that was there could not be read
	 * as one of this build, so that nothing is said about it) and the normalised document after. It is never fired inside the retry of a compare-and-swap, nor for
	 * a write that changed nothing, failed, was refused or was not proven. The engine of this module fires it too for the focus writes it makes itself (the schema
	 * writes it makes go through the service, which fires it). The literal is written out where it is fired (a plain string, as for EVENT_META_WRITTEN), so that
	 * the services do not depend on this class.
	 */
	public const EVENT_DOCUMENT_WRITTEN = 'magneroseo_document_written';

	/**
	 * The slot options, in order.
	 *
	 * @return list<string>
	 */
	public static function slots(): array {
		return self::SLOT_OPTIONS;
	}

	/**
	 * Every option name the module owns.
	 *
	 * @return list<string>
	 */
	public static function options(): array {
		return array( ...self::SLOT_OPTIONS, self::OPTION_HISTORY, self::OPTION_UPLOAD, self::OPTION_REDIRECT_UPLOAD, self::OPTION_IMPORT_HINT );
	}

	/**
	 * The option name of a slot, or null for a number that is no slot.
	 *
	 * @param int $slot The slot number, from 0.
	 */
	public static function slot_option( int $slot ): ?string {
		return self::SLOT_OPTIONS[ $slot ] ?? null;
	}
}
