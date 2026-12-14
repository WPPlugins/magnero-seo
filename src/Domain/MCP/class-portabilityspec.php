<?php
/**
 * The tools of the portability family: imports, the settings file, CSV, the bulk editor and the field revisions.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\MCP;

use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\MetaSchema;
use MagneroSEO\Domain\Portability\Capacity;
use MagneroSEO\Domain\Portability\Provider;

/**
 * Definitions only (see Tool). Every tool of this family is a call of the ONE facade of the family (Portability\Services), the same that the Data screen calls, so a
 * tool and a screen cannot disagree. The rules that follow from that:
 *
 *  - Nothing is changed in one call. A "preview" tool stores a preview of an operation (the plan, bounded, with every value it would change and every loss) and changes
 *    no content; the change itself is a second call, "portability-confirm", that must carry the identifier, the digest AND the revision of the preview it confirms (a
 *    different or an outdated preview is refused). Large jobs are parts, never one call: the first part is previewed from an explicit cursor, and the later parts of a bulk set, a source
 *    import, a redirect import and a CSV file are made by the server from the finished part before them (portability-bulk-next-preview, portability-import-next-preview: the identifier,
 *    the digest and the revision of that part, never a cursor, a source or a value), so a client can neither replay nor skip a part.
 *  - The right to call a tool is asked in three places, none of them replaced by another: the Guard (the switches of the server, who is signed in, the permission or the
 *    capability named below, and the right to edit the very object when the tool names one), the facade (the kind of operation, and, for an operation that exists, that the
 *    caller is its owner or an administrator), and the engine (the right on EVERY object, asked again right before it is written or taken back). An object the caller may
 *    not edit is never read, named or written.
 *  - Imports from another SEO plugin, the settings file and everything that changes the site's own settings need the security permission, which only an administrator holds
 *    and no role policy can delegate. CSV, the bulk editor, the revisions and the life of an operation need the WordPress right to edit posts, and each object is then judged
 *    by its own right.
 *
 * What no tool does: take or return a path, an address, an option name, a table name, a query or a secret; run a source plugin; remove or change anything of a source; accept a
 * value for a field that is not one of the closed list of the SEO document; or report a rollback of something it did not take back. A value that is "not set" is written as
 * null; a switch is a real boolean; every other field is a text. Rollback and release are destructive and need confirm:true: a rollback takes back only the fields that still
 * hold the value the operation wrote, and a release gives up the rollback on purpose and counts nothing as taken back.
 *
 * The revisions of a post cover three documents, told apart by "document": the SEO fields ("seo", scalar values, also for a term), the focus keyphrases and the cornerstone
 * mark ("focus": typed values, a list stays a list and a switch a boolean) and the typed schema entries with the choice of THAT post about the templates ("schema": an entry
 * by its identifier, never the site's template library). The SEO history and the typed history (focus and schema) number their entries independently of each other, so a restore names its document. The focus and the schema need the
 * content permission of the role policy besides the right to edit the post, asked inside the facade (a caller that lacks it still gets the SEO fields, and sees the other two
 * as "forbidden", with no entry, no count and no value). A value of a changed field that was too large to keep, or not known when the change was recorded, is named and never
 * restored. A restore of the focus or the schema acknowledges a field that was changed since by the HASH of the value it holds now, as the read answered it ("latest_hashes"),
 * never by a copy of a nested value.
 *
 * The five redirect rule file tools (portability-redirect-csv-upload, -status, -preview, -discard and -export) are the redirect counterpart of the CSV tools above, and
 * every one of them needs the security permission (the permission of the redirect rules), never the right to edit posts alone: the ordinary SEO CSV tools above cannot
 * touch a redirect rule. They are calls of the redirect_csv_* methods of the same facade, which asks the right again and judges the owner, and a file's rules are only
 * ever written by the ordinary confirmed, journalled and reversible operation that portability-import-next-preview, portability-confirm, portability-resume,
 * portability-cancel, portability-rollback and portability-release already serve; there is no second writer, no path, no address, no option, no table and no query.
 */
final class PortabilitySpec {

	/**
	 * The family of these tools (the same word as Tool::FAMILY_PORTABILITY, which the catalog adds).
	 */
	public const FAMILY = 'portability';

	/**
	 * The tools of the family.
	 *
	 * @return list<Tool>
	 */
	public static function tools(): array {
		$security = Permission::SECURITY;
		$cap      = 'edit_posts';
		$fields   = MetaSchema::FIELDS;

		$operation = array(
			'type'        => 'string',
			'pattern'     => '^[0-9a-f]{32}$',
			'description' => 'The identifier of an operation (32 lower case hexadecimal digits), as a preview or a list returned it.',
		);
		$upload    = array(
			'type'        => 'string',
			'pattern'     => '^[0-9a-f]{32}$',
			'description' => 'The identifier an upload gave (32 lower case hexadecimal digits).',
		);
		$value     = array(
			'type'        => array( 'string', 'boolean', 'null' ),
			'maxLength'   => 2000,
			'description' => 'The value of one field: a text, a real boolean for a switch, or null for "not set".',
		);
		$set       = Schema::object( array_fill_keys( $fields, $value ), array(), 'The values to set, by field of the SEO document (only the fields listed here are changed).' );
		$saw       = Schema::object( array_fill_keys( $fields, $value ), array(), 'The values the editor SAW for those fields. A field that holds anything else now is a stale conflict and is not written.' );
		$mode      = Schema::choice( Provider::MODES, 'keep leaves a field that already has a value as it is (and reports it), overwrite replaces it.' );
		$kind      = Schema::choice( array( 'post', 'term' ), 'The kind of object: post or term.' );
		$after     = Schema::whole( 0, Schema::MAX_ID, 'The ID the walk continues after; 0 (the default) for the beginning.' );
		$confirm   = array( 'confirm' => Schema::confirm( 'Confirms the call.' ) );
		$documents = array( 'seo', 'focus', 'schema' );
		$hash      = array(
			'type'        => 'string',
			'pattern'     => '^[0-9a-f]{32}$',
			'description' => 'The hash of the value a field holds now, as portability-post-revisions returned it under "documents".',
		);

		return array(
			new Tool( 'portability-providers', self::FAMILY, Tool::MODE_READ, 'Read the sources that can be imported', 'Lists the four sources (Yoast SEO, Rank Math, SEOPress, All in One SEO) with what each of them has on this site (posts, terms, settings, redirects). It reads fixed names with bounded statements and never runs, loads or changes anything of a source. Administrators only.', Schema::object(), $security ),
			new Tool( 'portability-mapping', self::FAMILY, Tool::MODE_READ, 'Read what a source becomes', 'Returns the documented mapping of one source: for every stored value the name it has in the source, what it becomes here, and whether it is exact, converted (and how), conditional or not imported at all (a loss every preview reports). Administrators only.', Schema::object( array( 'provider' => Schema::choice( Provider::ALL, 'The source.' ) ), array( 'provider' ), 'The source to describe.' ), $security ),
			new Tool( 'portability-operations', self::FAMILY, Tool::MODE_READ, 'List the operations', 'Lists the operations the caller may manage (their own; an administrator sees all), newest first, without their objects: the kind, the status, the counts, whether a preview can be confirmed, resumed, cancelled, taken back or released. Counts only cover the objects the caller may edit; the rest are counted as hidden and never named.', Schema::object(), null, $cap ),
			new Tool( 'portability-operation', self::FAMILY, Tool::MODE_READ, 'Read one operation', 'Reads one operation as the caller may see it: its status and counts, the summary of what was asked for and found, the digest and the revision a confirmation must carry, and the objects the caller may edit with the value before and after of every field, the losses and the result of a rollback. An object the caller may not edit is not shown and not named; it is only counted as hidden.', Schema::object( array( 'operation_id' => $operation ), array( 'operation_id' ) ), null, $cap ),
			new Tool( 'portability-history', self::FAMILY, Tool::MODE_READ, 'Read the history of finished operations', 'Reads the short history of finished operations (the caller\'s own; all for an administrator): the kind, the source, the final status and the counts (written, uncertain, left as they were, failed, taken back, given up). Counts and words only: no value, no title, no address. Recording the history is best effort and a failure of it is reported, never hidden.', Schema::object(), null, $cap ),
			new Tool( 'portability-rollback-preview', self::FAMILY, Tool::MODE_READ, 'Check what a rollback would do', 'Shows, for every object of an operation that still promises a rollback and that the caller may edit, which fields would go back, which already hold the value before and which were changed since (and would be left alone). Reads the stored values now; changes nothing. Objects the caller may not edit are not read and not named.', Schema::object( array( 'operation_id' => $operation ), array( 'operation_id' ) ), null, $cap ),
			new Tool(
				'portability-settings-export',
				self::FAMILY,
				Tool::MODE_READ,
				'Make a settings file',
				'Makes the versioned settings file (the settings, the 404 monitor, the Local SEO and shop SEO preferences, the template library of the advanced schema and the redirect rules, at most 90 rules per file with the cursor of the next file, and, when they are stored, the portable choices of the technical module, of the link checker (the gap between two requests to one site) and of the news, video and podcast outputs). It never holds a secret, a token, a password, the connections, the identity of the site, the settings that only mean something on the site they were made on, the switch of any module, a verification code, the publisher or podcast channel details or the state of the link checker. The file says version 1 while it holds nothing that version 2 added (then it is exactly the file earlier releases made) and version 2 when it holds the choices of those three modules. A document that is of a newer version or damaged is not exported and is named (future_document, corrupt_document, read_failed). The right of the caller (the security permission and the settings entitlement) is asked again right before the file is returned: a caller who lost it gets a refusal and no text. Administrators only.',
				Schema::object(
					array(
						'documents'       => Schema::flag( 'Whether the settings documents are included (default true); a continuation file that only carries the next redirect rules sets it to false.' ),
						'redirects_after' => Schema::whole( 0, Schema::MAX_ID, 'The ID of the redirect rule the file continues after; 0 for the first file.' ),
					)
				),
				$security
			),
			new Tool(
				'portability-csv-export',
				self::FAMILY,
				Tool::MODE_READ,
				'Make a CSV of the SEO fields',
				'Makes a CSV text (UTF-8 with a byte order mark; each object named by its type and ID; cells that a spreadsheet could read as a formula start with one apostrophe, which the import takes away) of a part of the posts or the terms the caller may edit, from a cursor, at most 100 rows. The answer gives the cursor of the next part. Objects the caller may not edit are not in it and only counted; objects whose stored data cannot be read are not in it and counted too.',
				Schema::object(
					array(
						'type'     => $kind,
						'taxonomy' => Schema::text( 32, 'The taxonomy of the terms (required for terms).' ),
						'after_id' => $after,
						'limit'    => Schema::whole( 1, 100, 'The most rows (default 25).' ),
					),
					array( 'type' )
				),
				null,
				$cap
			),
			new Tool(
				'portability-bulk-list',
				self::FAMILY,
				Tool::MODE_READ,
				'List objects for the bulk editor',
				'Lists one page (10 to 100) of the posts of one post type, or the terms of one taxonomy, that the caller may edit, from a cursor, with the stored SEO fields; with "missing" only objects that do not set that field. Never counts or loads the whole site. Returns the cursor of the next page.',
				Schema::object(
					array(
						'type'     => $kind,
						'subtype'  => Schema::text( 64, 'The post type of the posts, or the taxonomy of the terms.', 1 ),
						'after_id' => $after,
						'per_page' => Schema::whole( 10, 100, 'The most objects on the page (default 20).' ),
						'missing'  => Schema::choice( $fields, 'Only objects that do not set this field.' ),
					),
					array( 'type', 'subtype' )
				),
				null,
				$cap
			),
			new Tool(
				'portability-post-revisions',
				self::FAMILY,
				Tool::MODE_READ,
				'Read the field revisions of a post',
				'Reads what the last edits of one post changed, newest first, each entry told apart by its document and its number: its SEO fields ("seo"), its focus keyphrases and cornerstone mark ("focus": typed values) and its structured data entries together with the choice of the post about the templates ("schema": an entry by its identifier, an entry added, removed or changed). For every changed field the value before and after (typed), what was too large to keep or not known, who made the change, when and where from, and what the post holds now (for the focus and the schema with the hash of every value, which a restore acknowledges). Needs the right to edit that post; the focus and the schema also need the content permission, and a document the caller may not read is "forbidden" with no entry, no count and no value, while the SEO fields are still answered. A history that cannot be read says why under "documents" and is never shown as empty. Recording needs the recorder of the family to be registered at boot.',
				Schema::object(
					array(
						'post_id'  => Schema::id( 'The ID of the post.' ),
						'document' => Schema::choice( $documents, 'Only the revisions of this document (default: every document of the post).' ),
					),
					array( 'post_id' )
				),
				null,
				null,
				Tool::OBJECT_POST
			),
			new Tool(
				'portability-term-revisions',
				self::FAMILY,
				Tool::MODE_READ,
				'Read the field revisions of a term',
				'Reads what the last edits of one term changed in its SEO fields, newest first, and what the term holds now. Needs the right to edit that term.',
				Schema::object(
					array(
						'term_id'  => Schema::id( 'The ID of the term.' ),
						'taxonomy' => Schema::text( 32, 'The taxonomy of the term.', 1 ),
					),
					array( 'term_id', 'taxonomy' )
				),
				null,
				null,
				Tool::OBJECT_TERM
			),
			new Tool(
				'portability-import-preview',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Preview an import from another SEO plugin',
				'Stores the preview of one part of an import: the posts, the terms, the settings or the redirects of Yoast SEO, Rank Math, SEOPress or All in One SEO, from the stored values only. The preview lists, object by object, the fields that would change, the values before and after, and every loss (a field without an equivalent, a template variable that is not the same, a value that is not valid here); a field with a loss is left out and never written wrong. A job larger than one part (100 objects or 256 KiB) is made in parts: this tool is the explicit first part (after_id chooses the place), and once a part is confirmed and finished portability-import-next-preview makes the next one from it, so no cursor is sent again. A stretch of the source in which nothing needs a change and that has more to look at is not a refusal: for the posts, the terms and the redirects it is stored as a SCAN-ONLY preview (an operation with no object, whose counts are in proceed with scan true, which writes nothing and is confirmed with portability-confirm or cancelled); a stretch that cannot be recorded as one is refused (scan_limit_reached, reason scan_unavailable) and a source that cannot be read is the refusal of the planner, never an empty scan. Changes no content: confirm it with portability-confirm. Administrators only.',
				Schema::object(
					array(
						'provider'        => Schema::choice( Provider::ALL, 'The source.' ),
						'scope'           => Schema::choice( Provider::SCOPES, 'What to import.' ),
						'mode'            => $mode,
						'targets'         => Schema::array_of( Schema::choice( Provider::TARGETS, 'A document: seo, focus (keyphrases and the cornerstone mark) or schema (FAQ and How-to entries).' ), 3, 'The documents of a post that may be written (default seo and focus); terms only have seo.', 1, true ),
						'accept_semantic' => Schema::flag( 'Whether a template variable whose output is close but not identical (the excerpt, the page number) may be converted; without it such a field is left as it is.' ),
						'taxonomy'        => Schema::text( 32, 'The taxonomy of the terms (required for scope terms).' ),
						'after_id'        => $after,
					),
					array( 'provider', 'scope' )
				),
				$security,
				null,
				null,
				false,
				false
			),
			new Tool(
				'portability-settings-preview',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Preview the import of a settings file',
				'Reads a whole settings file (version 1 or 2) first and refuses ALL of it when anything is not valid (an unknown section or setting, a value outside its range, a version this release does not read, a version 1 file that carries a section of version 2, or anything that looks like a secret), then stores a preview that lists every setting that would change, what is kept, and what the file carried that is never copied (the identity of the site, the choice to delete the data, the lists of IDs, the default social image, the allowed redirect hosts, and, in the sections of the technical module, the link checker and the news, video and podcast outputs, the switch of a module, the verification codes, the publisher and podcast channel details and the state of the link checker). The choices of those three modules are merged into what is stored now, never replaced: a document of a newer version or a damaged one refuses the whole file, a post type this site does not have is left out and reported, and a module that is switched on here keeps its post types. Changes no setting: confirm it with portability-confirm. Administrators only.',
				Schema::object(
					array(
						'json' => Schema::text( Capacity::BUNDLE_BYTES, 'The text of the settings file.', 2 ),
						'mode' => $mode,
					),
					array( 'json' )
				),
				$security,
				null,
				null,
				false,
				false
			),
			new Tool(
				'portability-csv-upload',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Send in a CSV file',
				'Reads the text of a CSV file (never a path or an address; at most ' . Capacity::CSV_ROWS . ' rows and ' . Capacity::CSV_BYTES . ' bytes) and keeps its valid rows privately for a limited time. A file with a structural problem (an unknown column, too many rows, a text that is not UTF-8) is refused as a whole; a row with a problem is described by its line, a fixed word and the column, and left out. Returns the identifier to preview the rows with, and only for an upload that was read back as stored. One file waits at a time: a new upload replaces the waiting one (a valid one, current or expired, whoever owns it), and a person who was working on the replaced file is told that it is gone. A waiting row that a newer version stored, that carries data this version does not know, or that cannot be read as an upload (corrupt) is NEVER replaced: the call is refused as blocked (future_document or corrupt_document) and the row is kept exactly as it is. A row that could not be read provably, an upload that was replaced by somebody else\'s at the moment of the write (upload_changed) and a write whose result could not be read back (upload_not_confirmed) answer as a failure and return no identifier. No content is changed.',
				Schema::object(
					array(
						'csv'  => Schema::text( Capacity::CSV_BYTES, 'The text of the CSV file.', 2 ),
						'name' => Schema::text( 80, 'The name of the file (kept as plain characters only).' ),
					),
					array( 'csv' )
				),
				null,
				$cap,
				null,
				false,
				false
			),
			new Tool(
				'portability-csv-preview',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Preview the rows of an uploaded CSV file',
				'Stores the preview of one part (at most 100 objects) of the rows of the waiting upload, from a position: for each row the object is looked up, the caller\'s right on it is asked, the stored fields are read and only the fields that really change are planned. A row whose object is missing, not allowed or unreadable is reported and left out, never coerced. This tool is the explicit first part (offset chooses the row); once a part is confirmed and finished portability-import-next-preview makes the next one from it. A stretch of rows in which nothing needs a change and that has more to look at is not a refusal: it is stored as a SCAN-ONLY preview (an operation with no object, whose counts are in proceed with scan true, which writes nothing and is confirmed with portability-confirm or cancelled); a row of the upload that the database could not provably give is a failure, never an empty scan. Changes no content: confirm it with portability-confirm.',
				Schema::object(
					array(
						'upload_id' => $upload,
						'offset'    => Schema::whole( 0, Capacity::CSV_ROWS, 'The position in the rows of the file the part starts at (default 0).' ),
						'mode'      => $mode,
					),
					array( 'upload_id' )
				),
				null,
				$cap,
				null,
				false,
				false
			),
			new Tool( 'portability-csv-discard', self::FAMILY, Tool::MODE_WRITE, 'Discard the waiting CSV upload', 'Drops the private copy of the rows of the waiting upload that has this identifier, only when it is theirs to discard (its owner, or an administrator), and only a document that is exactly an upload of this version. Nothing drops an upload by its age on its own and no read drops one: an expired upload stays until it is replaced, discarded here by its identifier, or the last part of its job completes. The identifier of an upload that is not the one waiting answers as not stored (upload_gone: not this upload, and nothing of the upload that waits is told); an upload of somebody else answers not permitted; a waiting row of a newer version, with data this version does not know, or that cannot be read is never deleted and never called gone (blocked: future_document or corrupt_document); a row that could not be read, or a delete that could not be confirmed, answers as a failure. The removal is read back before it is reported.', Schema::object( array( 'upload_id' => $upload ), array( 'upload_id' ) ), null, $cap ),
			new Tool(
				'portability-bulk-preview-edits',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Preview edits of listed objects',
				'Stores the preview of explicit edits of up to 100 listed posts or terms: for each object the values to set and, optionally, the values the editor saw. An object whose field holds something else now is a stale conflict and is refused with the field named; an object the caller may not edit is refused. Changes no content: confirm it with portability-confirm.',
				Schema::object(
					array(
						'type'     => $kind,
						'taxonomy' => Schema::text( 32, 'The taxonomy of the terms (required for terms).' ),
						'edits'    => Schema::array_of(
							Schema::object(
								array(
									'id'  => Schema::id( 'The ID of the post or term.' ),
									'set' => $set,
									'saw' => $saw,
								),
								array( 'id', 'set' )
							),
							Capacity::OBJECTS,
							'The objects to edit.',
							1
						),
						'mode'     => $mode,
					),
					array( 'type', 'edits' )
				),
				null,
				$cap,
				null,
				false,
				false
			),
			new Tool(
				'portability-bulk-preview-set',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Preview one field set on every matching object',
				'Stores the preview of one part (at most 100 objects) of "set this field to this value" over the posts of one post type or the terms of one taxonomy that the caller may edit, from a cursor. In keep mode (the default) only objects that do not have the field set are changed. The later parts are made by the server with portability-bulk-next-preview (the value is kept privately by the operation, so it is never sent again). When nothing in the stretch that was looked at needs a change and there is more to scan, the answer is not a refusal: it is a SCAN-ONLY preview, an operation with no object whose counts (looked at, left as they were, refused) are in proceed (scan true), which writes nothing and is confirmed with portability-confirm (or cancelled) so that the next part can go on from it; a part with nothing to change and nothing more to scan is refused (nothing_to_do). Changes no content: confirm it with portability-confirm.',
				Schema::object(
					array(
						'type'     => $kind,
						'subtype'  => Schema::text( 64, 'The post type of the posts, or the taxonomy of the terms.', 1 ),
						'field'    => Schema::choice( $fields, 'The field of the SEO document.' ),
						'value'    => $value,
						'mode'     => $mode,
						'after_id' => $after,
					),
					array( 'type', 'subtype', 'field', 'value' )
				),
				null,
				$cap,
				null,
				false,
				false
			),
			new Tool(
				'portability-bulk-next-preview',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Preview the next part of a bulk set',
				'Previews the NEXT part (at most 100 objects) of a bulk set from the finished part before it. The server makes it from what that operation stored: the type, the subtype, the field, the mode, the value and the place to continue after are never sent and never returned, so a client can neither replay a cursor nor read the value. It needs the identifier, the digest and the revision of that finished part exactly as portability-operation returned them (its "proceed" says whether the part can continue and, if not, the fixed reason). Only a part that was confirmed and finished (status completed) and has a cursor can continue: a preview, a running, cancelled, rolled back or released part is refused (wrong_status), the last part has nothing left (nothing_to_do), a part of another kind or scope is invalid_request, and a part that did not keep its value (made by an earlier release, or the value was too large to keep), whose request or journal is not what a set stores, or whose value is not valid any more is refused as blocked (unavailable) with a fixed reason. A wrong digest or revision is stale. The finished part can be an ordinary one or a scan-only one (proceed.scan true: it had no object to write and recorded the counts of the objects it looked at, which a person confirmed). When objects of that part were not written (a conflict, a block, a failure, an uncertain write or a skipped object) or were looked at and refused when the part was planned (an ordinary part that also has objects to write can have them, and a scan-only part has them), the call is refused (wrong_status, reason unresolved_rows) until acknowledge_unresolved is true; the two numbers are in proceed of portability-operation (items, refused, and unresolved, their sum: counts only, no object is named, each object counted once; objects that were left as they were are not unresolved) and they stay unresolved and are not retried or revisited by the next part. A scan whose recorded counts, place or value do not agree with each other is refused as blocked (unavailable, reason scan_invalid), and so is a part whose recorded counts of the objects it looked at (planned, left as they were, refused) are missing or do not add up (unavailable, reason summary_invalid): they are never read as zero. The permission of the kind, the supported type, the value and the right of the caller on every object are judged again now, as for portability-bulk-preview-set: objects the caller may not edit are only counted, never named. It stores the preview of the next part as a NEW operation with its own identifier, digest and revision, which is confirmed with portability-confirm, resumed, cancelled, taken back and released on its own and can have a next part itself; the operation it continues from is not changed. Repeating the call is NOT idempotent: every call stores another preview and can fill the ledger. A part with nothing to change is not lost: if the next stretch of the list needs no change the call journals a SCAN-ONLY part instead (an operation with no object, with the counts of what it looked at, with its own identifier, digest, revision and expiry, which writes nothing and is confirmed with portability-confirm or cancelled, and which the next call then continues from, like from any finished part); shares in which nothing needed a decision are covered by one scan (at most three shares), and a share with a refused object ends it and is counted in it, so a refusal is never passed over without the acknowledgment above. If the last stretch has nothing to change and nothing more to scan the call is refused (nothing_to_do, reason no_next). Changes no content.',
				Schema::object(
					array(
						'operation_id'           => $operation,
						'digest'                 => array(
							'type'        => 'string',
							'pattern'     => '^[0-9a-f]{32}$',
							'description' => 'The digest of the finished part, as portability-operation returned it.',
						),
						'revision'               => Schema::counter( 'The revision of the finished part, as portability-operation returned it.' ),
						'acknowledge_unresolved' => Schema::flag( 'Acknowledges that the objects of that part which were not written, or were looked at and refused when it was planned, stay unresolved and are not retried by the next part (needed only when proceed.unresolved of that part is above zero; default false).' ),
					),
					array( 'operation_id', 'digest', 'revision' )
				),
				null,
				$cap,
				null,
				false,
				false
			),
			new Tool(
				'portability-import-next-preview',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Preview the next part of an import or a CSV file',
				'Previews the NEXT part (at most 100 items) of a source import (the posts or the terms of Yoast SEO, Rank Math, SEOPress or All in One SEO), of a redirect import or of an uploaded CSV file, from the finished part before it. The server makes it from what that operation stored: the source, the scope, the mode, the documents, the taxonomy, the uploaded file and the place to continue after are never sent and never returned, so a client can neither replay or skip a cursor nor read or change what the job is. It needs the identifier, the digest and the revision of that finished part exactly as portability-operation returned them (its "proceed" says whether the part can continue and, if not, the fixed reason). Only a part that was confirmed and finished (status completed) and has a cursor can continue: a preview, a running, cancelled, rolled back or released part is refused (wrong_status, reason not_completed), the last part has nothing left (nothing_to_do, reason no_next), an operation that is not such a part (a settings file, a bulk edit, a restore) is invalid_request (reason not_continuable), and a part whose request, source, place, journal or recorded counts are not exactly what its planner writes is refused as blocked (unavailable) with a fixed reason (request_invalid, cursor_invalid, items_disagree, scan_invalid or summary_invalid), never repaired and never read as zero. A wrong digest or revision is stale. When items of that part were not written (a conflict, a block, a failure, an uncertain write or a skipped item) or entries were looked at and refused when it was planned (a source object that could not be imported, a redirect record or rule that was skipped, a row of the file that was refused: they are never items, and the next part never looks at them again), the call is refused (wrong_status, reason unresolved_rows) until acknowledge_unresolved is true. The two numbers are in proceed of portability-operation (items, refused and unresolved, their sum: counts only, nothing is named, each entry counted once; entries that were left as they were are not unresolved), and for these three kinds "looked_at" is in the unit of the family (objects walked for a source import, records converted into rules for the redirects, rows of the file for a CSV file) and is not the sum of the others: for the redirects, "refused" also counts raw entries that the reader dropped, so it can be larger than "looked_at", and an entry of a page that the next part reads again can be counted twice, which only asks for the acknowledgment and never hides one. The permission of the kind, the source and its readability, the uploaded file (its identifier, its owner and its expiry) and the right of the caller on every object are judged again now, by the same planners as for the first part. It stores the preview of the next part as a NEW operation with its own identifier, digest and revision, which is confirmed with portability-confirm, resumed, cancelled, taken back and released on its own and can have a next part itself; the operation it continues from is not changed. The check of that operation and the store of the new preview are separate steps, so a change between them can be missed; repeating the call is NOT idempotent: every call stores another preview and can fill the ledger. A stretch in which nothing needs a write is not lost: the call journals a SCAN-ONLY part (an operation with no item, with the counts of what it looked at, with its own identifier, digest, revision and expiry, which writes nothing and is confirmed with portability-confirm or cancelled, and which the next call then continues from like from any finished part); shares in which nothing needed a decision are covered by one scan (at most three shares) and a share with a refused entry ends it and is counted in it, so a refusal is never passed over without the acknowledgment above. A stretch that has nothing to write and more to look at but cannot be recorded as a scan is refused (scan_limit_reached, reason scan_unavailable). If the last stretch has nothing to write and nothing more to look at the call is refused (nothing_to_do, reason no_next). A source that cannot be read (absent, unreadable, too large), an upload that is gone, expired or not the caller\'s and a page that the database could not give are the planner\'s own refusal or failure, never an empty scan. Changes no content.',
				Schema::object(
					array(
						'operation_id'           => $operation,
						'digest'                 => array(
							'type'        => 'string',
							'pattern'     => '^[0-9a-f]{32}$',
							'description' => 'The digest of the finished part, as portability-operation returned it.',
						),
						'revision'               => Schema::counter( 'The revision of the finished part, as portability-operation returned it.' ),
						'acknowledge_unresolved' => Schema::flag( 'Acknowledges that the items of that part which were not written, and the entries that were looked at and refused when it was planned, stay unresolved and are not retried or revisited by the next part (needed only when proceed.unresolved of that part is above zero; default false).' ),
					),
					array( 'operation_id', 'digest', 'revision' )
				),
				null,
				$cap,
				null,
				false,
				false
			),
			new Tool(
				'portability-post-restore-preview',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Preview the restore of a revision of a post',
				'Stores the preview of putting the fields that one revision of one document changed back to the value they had before it: a SEO field, a focus field (primary, extra, cornerstone), or, for the structured data, an entry by its identifier ("entry_<id>": an entry that was changed or removed comes back as it was, an entry that was added is removed again) or the choice of the post about the templates ("templates"). Only what the revision touched is written: the other entries and fields of the post are kept, nothing is created for a post that no longer exists, and the site\'s template library is never touched. A field is restored only while it still holds the value that revision wrote (compared exactly, again right before the write); a field that was changed since is not restored unless its current value is acknowledged ("latest" for a SEO field, "latest_hashes" for a focus or schema field), and a field whose value was too large to keep, or not known when it was recorded, cannot be restored. The restore is a new, journalled change that can be taken back and that makes its own revision (source restore). Needs the right to edit the post, and the content permission for the focus and the schema. Changes no content: confirm it with portability-confirm.',
				Schema::object(
					array(
						'post_id'       => Schema::id( 'The ID of the post.' ),
						'document'      => Schema::choice( $documents, 'The document the revision belongs to (default seo); the SEO history and the typed history number their entries independently.' ),
						'revision'      => Schema::counter( 'The number of the revision, as portability-post-revisions returned it.' ),
						'fields'        => Schema::array_of( Schema::text( 32, 'A field of that revision: a field of the SEO document, primary, extra or cornerstone, templates, or entry_<id>.', 1 ), Capacity::TYPED_CHANGES_PER_ENTRY, 'The fields to restore; omit for every field that revision changed.', 0, true ),
						'latest'        => $saw,
						'latest_hashes' => Schema::keyed( $hash, 'For the focus and the schema: for a field that was changed since, the hash of the value it holds now.' ),
					),
					array( 'post_id', 'revision' )
				),
				null,
				null,
				Tool::OBJECT_POST,
				false,
				false
			),
			new Tool(
				'portability-term-restore-preview',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Preview the restore of a revision of a term',
				'The same as portability-post-restore-preview for one term. Needs the right to edit the term.',
				Schema::object(
					array(
						'term_id'  => Schema::id( 'The ID of the term.' ),
						'taxonomy' => Schema::text( 32, 'The taxonomy of the term.', 1 ),
						'revision' => Schema::counter( 'The number of the revision, as portability-term-revisions returned it.' ),
						'fields'   => Schema::array_of( Schema::choice( $fields, 'A field of that revision.' ), count( $fields ), 'The fields to restore; omit for every field that revision changed.', 0, true ),
						'latest'   => $saw,
					),
					array( 'term_id', 'taxonomy', 'revision' )
				),
				null,
				null,
				Tool::OBJECT_TERM,
				false,
				false
			),
			new Tool(
				'portability-confirm',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Confirm a preview and run it',
				'Confirms exactly one preview and runs it, in batches of ten objects: every value is validated against its target first, the intent is journalled before the first write, every write is a compare-and-swap on the exact stored value, the right of the caller on each object is asked again right before its write, and a run that was cancelled or taken over writes nothing. The identifier, the digest and the revision must be the ones of the preview that was read; any other is refused. A run that uses up its time says so (status partial) and is continued with portability-resume. The answer names every object that was not written and why.',
				Schema::object(
					array(
						'operation_id' => $operation,
						'digest'       => array(
							'type'        => 'string',
							'pattern'     => '^[0-9a-f]{32}$',
							'description' => 'The digest the preview returned.',
						),
						'revision'     => Schema::counter( 'The revision the preview returned.' ),
					),
					array( 'operation_id', 'digest', 'revision' )
				),
				null,
				$cap,
				null,
				false,
				false
			),
			new Tool( 'portability-resume', self::FAMILY, Tool::MODE_WRITE, 'Resume an operation', 'Continues an operation whose run stopped (it used up its time, it was interrupted, or its lease is over). An object that was claimed and never settled is judged from the stored values alone: written, not written, or kept as UNCERTAIN (a mix of old and new values, or a document that cannot be read now), which is never counted as written, never written again, and keeps its rollback. Refused while another run holds the operation.', Schema::object( array( 'operation_id' => $operation ), array( 'operation_id' ) ), null, $cap, null, false, false ),
			new Tool( 'portability-cancel', self::FAMILY, Tool::MODE_WRITE, 'Cancel an operation', 'Drops a preview, or stops a running operation (no write is made after the stop is observed; what was written stays written and can be taken back; objects not yet started are skipped; objects that were claimed stay claimed so that a rollback or a recovery can judge them). Cancelling never gives up a rollback.', Schema::object( array( 'operation_id' => $operation ), array( 'operation_id' ) ), null, $cap ),
			new Tool( 'portability-rollback', self::FAMILY, Tool::MODE_WRITE, 'Take back what an operation wrote', 'Takes back, object by object, exactly the fields that still hold the value the operation wrote; a field that was changed since (by an editor, an import, another restore) is left as it is and reported, so a later change is never overwritten. The right of the caller on each object is asked again right before it is taken back. Objects kept as uncertain are handled field by field from the values read at that time. Needs confirm:true.', Schema::object( array( 'operation_id' => $operation ) + $confirm, array( 'operation_id', 'confirm' ) ), null, $cap, null, true, false ),
			new Tool( 'portability-release', self::FAMILY, Tool::MODE_WRITE, 'Give up the rollback of an operation', 'Gives up the rollback of a finished or cancelled operation on purpose, with one compare-and-swap, only while no run holds it and no claim is younger than three minutes. What the operation wrote stays as it is and is NOT counted as taken back; an object that may have been written and was never judged ends as uncertain. Frees the place of the operation. Needs confirm:true.', Schema::object( array( 'operation_id' => $operation ) + $confirm, array( 'operation_id', 'confirm' ) ), null, $cap, null, true, false ),
			new Tool(
				'portability-redirect-csv-upload',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Send in a redirect rules file',
				'Stores CSV text of redirect rules (the columns of the redirect rule screen; never a path or URL; at most ' . Capacity::CSV_ROWS . ' rows and ' . Capacity::CSV_BYTES . ' bytes) as a private upload for the preview tool. It writes no rule and is separate from portability-csv-upload. Needs the security permission. A structural problem refuses the whole file; a bad row is left out and a refusal lists the first 50 (line, column, fixed word, plus csv.more), never cell text; a file with no valid row stores nothing (nothing_to_do). One file waits: another person\'s current file is never replaced, even by an administrator, until it is discarded; your own or an expired file is replaced; newer, unknown, other-site or corrupt rows are kept and refused as blocked. read_failed, upload_changed and upload_not_confirmed return no id. Not a dry run, not idempotent, not atomic.',
				Schema::object(
					array(
						'csv'  => Schema::text( Capacity::CSV_BYTES, 'The text of the CSV file (at most ' . Capacity::CSV_BYTES . ' bytes, checked by the server).', 2 ),
						'name' => Schema::text( 80, 'The name of the file (kept as plain characters only).' ),
					),
					array( 'csv' )
				),
				$security,
				null,
				null,
				false,
				false
			),
			new Tool( 'portability-redirect-csv-status', self::FAMILY, Tool::MODE_READ, 'Read the waiting redirect rules file', 'Reads the waiting redirect rules file for its owner or an administrator: id, name, times, columns, rules kept, rows left out (total and up to 200 as line, column, fixed word; never cell text) and a state: current, expired (id and expiry only, to discard), foreign (another person\'s current file; nothing of it is told) or absent. A newer, unknown, other-site, corrupt or unreadable row is a refusal or failure, never absent. Changes and drops nothing, not even an expired file. Needs the security permission.', Schema::object(), $security ),
			new Tool(
				'portability-redirect-csv-preview',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Preview the first part of a redirect rules file',
				'Stores a preview of the FIRST part (at most 100 valid rules, from the start) of the waiting redirect rules file, by upload id alone: no offset, mode, provider or rule is accepted. The same rule validator and duplicate, loop and chain checks as the redirect screen apply; no rule is written. The preview is a new journalled operation with its own id, digest and revision, confirmed with portability-confirm and taken back or released like any operation. For a larger file, portability-import-next-preview makes each next part from a finished one (id, digest, revision; the server chooses the place, so no cursor or file name is sent); parser-excluded rows are counted apart from a part\'s skipped rules. A part with nothing to write but more to read is a scan-only preview that still needs confirmation; the last empty stretch is nothing_to_do. Needs the security permission and that the file is yours (or you are an administrator). Not a dry run, not idempotent, not atomic; a file replaced or discarded meanwhile is refused.',
				Schema::object(
					array(
						'upload_id' => $upload,
					),
					array( 'upload_id' )
				),
				$security,
				null,
				null,
				false,
				false
			),
			new Tool(
				'portability-redirect-csv-discard',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Discard the waiting redirect rules file',
				'Deletes the private waiting redirect rules file with this upload id. Needs the security permission and confirm:true; the file must be yours (or you are an administrator) and exactly a redirect rules file of this version. It touches no redirect rule and no operation already previewed from it. Nothing else deletes a file by age or read. Another id answers upload_gone and tells nothing of the waiting file; another person\'s file is not permitted; a newer, unknown, other-site or corrupt row is never deleted (blocked); an unreadable row or an unconfirmed delete is a failure. The delete is read back before it is reported.',
				Schema::object( array( 'upload_id' => $upload ) + $confirm, array( 'upload_id', 'confirm' ) ),
				$security,
				null,
				null,
				true,
				true
			),
			new Tool(
				'portability-redirect-csv-export',
				self::FAMILY,
				Tool::MODE_READ,
				'Make a CSV of the redirect rules',
				'Reads one keyset page (1 to 100 rules, default 100, from after_id) of the redirect rules as CSV text in the columns portability-redirect-csv-upload reads. Cells a spreadsheet could read as a formula are guarded by the shared reversible guard, which the import undoes, so a file sent in again keeps the exact rule. Returns the csv, the rule count, the ids of damaged stored rules (never silently dropped) and next_after (null at the end). A page over ' . Capacity::CSV_BYTES . ' bytes is made again with fewer rules from the same place, never cut or skipped; one rule that cannot fit is refused (capacity). Not the Apache or nginx server file. The right is checked again before the text is returned. Needs the security permission.',
				Schema::object(
					array(
						'after_id' => $after,
						'limit'    => Schema::whole( 1, 100, 'The most rules (default 100).' ),
					)
				),
				$security
			),
		);
	}
}
