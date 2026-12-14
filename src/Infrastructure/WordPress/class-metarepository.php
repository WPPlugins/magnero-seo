<?php
/**
 * Per object SEO meta repository.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress;

use Closure;
use MagneroSEO\Domain\MetaSchema;
use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Domain\VersionDecision;
use MagneroSEO\Domain\Versioning;
use Throwable;

/**
 * Reads and writes the "_magneroseo_meta" row of a post or a term. The row holds one versioned document of
 * the fields that were explicitly set; an object without any set field has no row.
 *
 * Every write of the row is a partial patch (see MetaRegistration::merge_write for the meta API path),
 * and this class is the single place that performs the merge and the write. A row of a newer or unknown
 * version (or one that is not a document) is never written: patch() refuses it and the stored value stays
 * exactly as it is.
 *
 * The row is located and changed by its meta_id, found on bytes (Rows::meta_rows_of_object), never by "key and
 * object" through update_post_meta()/delete_post_meta(): on this database those compare the key without regard
 * to case or trailing spaces and would rewrite or delete a look-alike row of the same object (`_MAGNERO_SEO_META`,
 * `_magneroseo_meta `) together with the product's own, or never create the product's row because a look-alike
 * satisfied the lookup. Reading is exact already (the meta cache is keyed by the stored key). Only requests for
 * exactly this key are affected; the meta API of every other key behaves as WordPress made it.
 *
 * Every write of this class that succeeded and changed the normalised document (patch(), patch_from(), delete_owned()) is announced once,
 * after it, with the action "magneroseo_meta_written" (object type, ID, the document before, the document after), so that the
 * sitemap can tell a meaningful change of the SEO fields from a write that changed nothing. A refused, blocked or failed write
 * and a write that left the normalised document as it was announce nothing.
 *
 * Two ways to change the row, and both are the exact one. patch_from() is the writer: fresh() reads the row from the database (never the cache)
 * and hands out the exact bytes of it, and patch_from() merges the patch into THAT document and changes the row only while it still holds those
 * bytes (one conditional statement by meta_id, the exact key and the exact bytes), so a document that anybody changed in between costs a refused
 * write (WRITE_STALE), never an overwrite, whatever field the other writer changed. A caller that must not apply its change on top of a document
 * it did not read compares what it read first (the MCP tools and the sidebar of the editor do, each with the basis it was shown). patch() is the
 * writer of a caller that has no basis of its own to give (the own REST routes, the meta API of the core REST routes, the classic form): it reads
 * fresh() and applies the patch with patch_from(), and when the row is proven to have changed meanwhile (WRITE_STALE) it reads again and applies the
 * patch to the document as it is then, at most PATCH_ATTEMPTS times in all. A field it does not name is therefore never lost to another writer and a
 * document that is not writable (a newer version, a damaged one, several rows) is never written, however late it appears; a patch that is overtaken
 * every time is not written at all and answers null. What it does not do is stop two writers that name the SAME field: the one that writes last wins
 * that field, as any patch does. delete_owned() and the meta API path keep their old reads (Rows::meta_rows_of_object(), which answers a failed
 * statement as an empty list) and their cached readback; nothing of what follows applies to them.
 *
 * What a read proves (the exact way only). WordPress answers a statement that failed, and one that never ran (the connection is gone after
 * template_redirect, a "query" filter emptied the statement), with an empty list, so an empty list is never taken as "no row" and never as "the row is
 * gone". exact_rows() asks with a statement that answers at least one row whenever it ran (a LEFT JOIN from a one-row table): the object's rows, or one row
 * without a meta_id when there is none. An answer that is not exactly that, or any error text of the database, is "not proven": fresh() says
 * FRESH_UNAVAILABLE, and the readbacks of patch_from() claim nothing (WRITE_FAILED, nothing announced). The read is bounded before anything is decoded: at most
 * two rows (two is already "more than one") and a text only up to MAX_ROW_BYTES; a longer text and a SQL NULL are never decoded and never written. A stored
 * text is unserialized with no class allowed and a value that holds an object is refused as a damaged document, so no stored class is ever instantiated.
 */
final class MetaRepository {

	public const KEY = OwnedData::META_KEY;

	/**
	 * What fresh() finds: no row of the key on the object.
	 */
	public const FRESH_ABSENT = 'absent';

	/**
	 * What fresh() finds: exactly one row that this build can read and may write (a current document, an older one that converts without losing anything, or an empty value).
	 */
	public const FRESH_ROW = 'row';

	/**
	 * What fresh() finds: a row (or rows) that is never written: a document of a newer or unknown version, one that is damaged or not a document, one that holds fields this build
	 * would drop, or more than one row of the key.
	 */
	public const FRESH_BLOCKED = 'blocked';

	/**
	 * What fresh() finds: the database did not answer in a way that proves what the object holds (an error, no answer, an answer that is not the one asked for). Nothing is known and nothing may
	 * be written; this is never the same as FRESH_ABSENT.
	 */
	public const FRESH_UNAVAILABLE = 'unavailable';

	/**
	 * The most bytes of a row's text that are read, decoded and rewritten by the exact way. The longest document of this key is a few tens of kilobytes (every text field has a character limit);
	 * a longer text is a damaged row: it is reported as ROW_OVERSIZE, never transferred, never decoded and never written.
	 */
	public const MAX_ROW_BYTES = 65536;

	/**
	 * What exact_rows() reports for a row whose text was read in full (the text is in "value").
	 */
	public const ROW_TEXT = 'text';

	/**
	 * What exact_rows() reports for a row whose value is SQL NULL: there is no text to compare bytes with, so the row can not be the subject of a compare-and-swap.
	 */
	public const ROW_NULL = 'null';

	/**
	 * What exact_rows() reports for a row whose text is longer than the bound: its text is not transferred ("value" is empty).
	 */
	public const ROW_OVERSIZE = 'oversize';

	/**
	 * The deepest nesting a decoded stored value may have before it is refused (a document is one level of fields).
	 */
	private const DEPTH = 8;

	/**
	 * What patch_from() answers: the row was changed and read back as the merged document.
	 */
	public const WRITE_WRITTEN = 'written';

	/**
	 * What patch_from() answers: the patch changes nothing in the document; nothing was written.
	 */
	public const WRITE_UNCHANGED = 'unchanged';

	/**
	 * What patch_from() answers: the row is not what the basis says (somebody changed, removed or added it, or a competing insert won); nothing of this write remains.
	 */
	public const WRITE_STALE = 'stale';

	/**
	 * What patch_from() answers: the basis or the row now is one that is never written; nothing was written.
	 */
	public const WRITE_BLOCKED = 'blocked';

	/**
	 * What patch_permitted() answers when the patch changes an advanced robots directive that its permit did not allow: nothing was written.
	 */
	public const WRITE_FORBIDDEN = 'forbidden';

	/**
	 * What patch_from() answers: the write did not come to a state that can be called written. The row may or may not have changed: the note says what is known, and nothing is announced.
	 */
	public const WRITE_FAILED = 'failed';

	/**
	 * The most times patch() reads the row and applies its patch to it: the first attempt and the ones after a write that was proven to have been overtaken by another writer.
	 */
	public const PATCH_ATTEMPTS = 3;

	/**
	 * Depth of the writes this class is performing right now.
	 *
	 * @var int
	 */
	private static int $writing = 0;

	/**
	 * Creates a repository for one object type.
	 *
	 * @param string $object_type Object type: post or term.
	 */
	private function __construct( private readonly string $object_type ) {
	}

	/**
	 * The repository of post meta.
	 */
	public static function for_posts(): self {
		return new self( 'post' );
	}

	/**
	 * The repository of term meta.
	 */
	public static function for_terms(): self {
		return new self( 'term' );
	}

	/**
	 * True while this class itself writes the row, so the meta API merge filter lets that write through.
	 */
	public static function is_writing(): bool {
		return self::$writing > 0;
	}

	/**
	 * The stored document of an object, only the fields that are set.
	 *
	 * @param int $id Post or term ID.
	 * @return array<string, string|bool> Only the fields that are set.
	 */
	public function get( int $id ): array {
		if ( $id < 1 ) {
			return array();
		}

		$raw = 'post' === $this->object_type
			? get_post_meta( $id, self::KEY, true )
			: get_term_meta( $id, self::KEY, true );

		return MetaSchema::from_stored( $raw );
	}

	/**
	 * Whether the object has any row of the key at all (an empty one included).
	 *
	 * @param int $id Post or term ID.
	 */
	public function has_row( int $id ): bool {
		if ( $id < 1 ) {
			return false;
		}

		$values = 'post' === $this->object_type
			? get_post_meta( $id, self::KEY, false )
			: get_term_meta( $id, self::KEY, false );

		return is_array( $values ) && array() !== $values;
	}

	/**
	 * What a write finds in the stored row of this object: absent, current, convertible or blocked (a newer,
	 * unknown or damaged one, or a v1 one that a read-merge-write would alter).
	 *
	 * @param int $id Post or term ID.
	 */
	public function decision( int $id ): VersionDecision {
		if ( $id < 1 ) {
			return VersionDecision::absent();
		}

		$values = 'post' === $this->object_type
			? get_post_meta( $id, self::KEY, false )
			: get_term_meta( $id, self::KEY, false );

		if ( ! is_array( $values ) || array() === $values ) {
			return VersionDecision::absent();
		}

		// One document per object: several rows of the key are not something a merge can safely pick from.
		if ( count( $values ) > 1 ) {
			return VersionDecision::blocked( VersionDecision::CORRUPT_DOCUMENT );
		}

		return Versioning::meta( reset( $values ), true );
	}

	/**
	 * The decision that blocks every write to this object's row, or null when writes are allowed.
	 *
	 * @param int $id Post or term ID.
	 */
	public function blocker( int $id ): ?VersionDecision {
		$decision = $this->decision( $id );

		return $decision->is_blocked() ? $decision : null;
	}

	/**
	 * Applies a normalised patch (see MetaSchema::normalize_patch) to the stored document. Fields that the patch does not mention keep their value; null unsets.
	 *
	 * The document the patch is applied to is the one the database holds when the write happens: one fresh read (fresh()), one conditional write on its exact bytes (patch_from()). A row that
	 * is proven to have changed since that read (WRITE_STALE) is read again and the patch is applied to what is there now, at most PATCH_ATTEMPTS times, so a field another writer added or
	 * changed in between is kept. Anything else ends the call at once and nothing is retried: a row that is not writable (a newer or unknown version, a damaged document, more than one row,
	 * a text that is too long), a database that did not answer provably, a write that failed or whose outcome is not known. A row that turns into one of those while the patch is being written
	 * is therefore left exactly as it is.
	 *
	 * @param int                             $id    Post or term ID.
	 * @param array<string, string|bool|null> $patch Normalised patch; null unsets a field.
	 * @return array<string, string|bool>|null The stored document, or null when it could not be persisted (including a blocked stored document, which stays unchanged, and a patch that was overtaken at every attempt).
	 */
	public function patch( int $id, array $patch ): ?array {
		$result = $this->patch_permitted( $id, $patch, static fn (): bool => true );

		return self::WRITE_WRITTEN === $result['status'] || self::WRITE_UNCHANGED === $result['status'] ? $result['document'] : null;
	}

	/**
	 * Applies a patch for a caller that acts for a person and must not change an advanced robots directive without the right to: the same read, merge and conditional write as patch(), and, on every
	 * attempt and on the very document that attempt is based on, the permit is asked about the directives that CHANGE in it (see directives_changed()). A patch that changes none (the base fields only, or a
	 * directive named with the value it already has) is never asked about; a patch that does is written only when the permit says yes, and otherwise nothing is written at all, the other fields of
	 * the patch included (WRITE_FORBIDDEN). Asking again on the new document after a refused write is what keeps the right from being decided on a document that is no longer the one written over.
	 * A permit that throws says no.
	 *
	 * @param int                             $id     Post or term ID.
	 * @param array<string, string|bool|null> $patch  Normalised patch; null unsets a field.
	 * @param Closure                         $permit Receives the names of the directives that change and answers whether the change is allowed.
	 * @return array{status: string, document: array<string, string|bool>} WRITE_WRITTEN or WRITE_UNCHANGED with the document, WRITE_FORBIDDEN (nothing written), WRITE_BLOCKED (a row that is never written), WRITE_STALE (overtaken at every attempt), or WRITE_FAILED (the database did not answer provably, or a write failed or is not known to have happened).
	 *
	 * @phpstan-param Closure(list<string>): bool $permit
	 */
	public function patch_permitted( int $id, array $patch, Closure $permit ): array {
		if ( $id < 1 ) {
			return self::outcome( self::WRITE_FAILED, array() );
		}

		for ( $attempt = 1; $attempt <= self::PATCH_ATTEMPTS; ++$attempt ) {
			$basis = $this->fresh( $id );

			if ( self::FRESH_BLOCKED === $basis['state'] ) {
				return self::outcome( self::WRITE_BLOCKED, array() );
			}

			if ( self::FRESH_ROW !== $basis['state'] && self::FRESH_ABSENT !== $basis['state'] ) {
				return self::outcome( self::WRITE_FAILED, array() );
			}

			$changed = self::directives_changed( $basis['document'], MetaSchema::merge( $basis['document'], $patch ) );

			if ( array() !== $changed && ! self::permitted( $permit, $changed ) ) {
				return self::outcome( self::WRITE_FORBIDDEN, $basis['document'] );
			}

			$written = $this->patch_from( $id, $basis, $patch );

			if ( self::WRITE_STALE === $written['status'] ) {
				continue;
			}

			return self::outcome( $written['status'], $written['document'] );
		}

		return self::outcome( self::WRITE_STALE, array() );
	}

	/**
	 * The advanced robots directives whose value differs between two documents (set, changed or removed), in the order of the schema: what a write of the second over the first changes of them.
	 *
	 * @param array<string, string|bool> $before The document before.
	 * @param array<string, string|bool> $after  The document after.
	 * @return list<string>
	 */
	public static function directives_changed( array $before, array $after ): array {
		$changed = array();

		foreach ( MetaSchema::ROBOTS_FIELDS as $field ) {
			if ( ( $before[ $field ] ?? null ) !== ( $after[ $field ] ?? null ) ) {
				$changed[] = $field;
			}
		}

		return $changed;
	}

	/**
	 * Whether a permit allows a change of directives; a permit that throws, or that answers anything but true, says no.
	 *
	 * @param Closure            $permit  The permit.
	 * @param array<int, string> $changed The directives that change.
	 *
	 * @phpstan-param Closure(list<string>): bool $permit
	 * @phpstan-param list<string> $changed
	 */
	private static function permitted( Closure $permit, array $changed ): bool {
		try {
			return true === $permit( $changed );
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * The answer of patch_permitted().
	 *
	 * @param string                     $status   One of the WRITE_ constants.
	 * @param array<string, string|bool> $document The document (empty when none is known).
	 * @return array{status: string, document: array<string, string|bool>}
	 */
	private static function outcome( string $status, array $document ): array {
		return array(
			'status'   => $status,
			'document' => $document,
		);
	}

	/**
	 * Reads the row of this object from the database (never from the meta cache) and says what a write may do with it: the exact bytes that are stored, the row's meta_id and the normalised
	 * document, so that patch_from() can change the row only while it still holds those bytes. One bounded statement (exact_rows()), by the exact key of the object (byte for byte, so a look-alike
	 * key is not the row).
	 *
	 *  - FRESH_ABSENT: the database answered and there is no row of the key; the document is empty.
	 *  - FRESH_ROW: exactly one row that this build may write: a current document, an older one that converts without dropping a field or changing a value (the same decision a write
	 *    takes), or an empty value. The document is what the row says, normalised; raw is the exact stored text.
	 *  - FRESH_BLOCKED: nothing is ever written to it: more than one row of the key, a SQL NULL value, a text longer than MAX_ROW_BYTES (neither is decoded), a document of a newer or unknown
	 *    version, a value that is not a document or is a serialized text that does not read back or holds an object (no class is instantiated), an older document with a field this build does
	 *    not know or a value it would change. The blocker says which. The document and the bytes are empty then, and the stored bytes are left exactly as they are.
	 *  - FRESH_UNAVAILABLE: the database did not answer provably (see exact_rows()). Not absent: nothing is known about the object and nothing may be written.
	 *
	 * @param int $id Post or term ID.
	 * @return array{state: string, blocker: VersionDecision|null, meta_id: int, raw: string|null, document: array<string, string|bool>}
	 */
	public function fresh( int $id ): array {
		if ( $id < 1 ) {
			// Not an object: nothing can be written to it.
			return self::basis( self::FRESH_BLOCKED, VersionDecision::blocked( VersionDecision::CORRUPT_DOCUMENT ), 0, null, array() );
		}

		$rows = self::exact_rows( $this->object_type, $id, self::KEY, self::MAX_ROW_BYTES );

		if ( null === $rows ) {
			return self::basis( self::FRESH_UNAVAILABLE, null, 0, null, array() );
		}

		if ( array() === $rows ) {
			return self::basis( self::FRESH_ABSENT, null, 0, null, array() );
		}

		// One document per object: several rows of exactly this key are a damaged state, not something a write picks from.
		if ( count( $rows ) > 1 ) {
			return self::basis( self::FRESH_BLOCKED, VersionDecision::blocked( VersionDecision::CORRUPT_DOCUMENT ), 0, null, array() );
		}

		// A SQL NULL has no bytes a compare-and-swap could hold, and a text beyond the bound is not a document of this key: neither is decoded or written.
		if ( self::ROW_TEXT !== $rows[0]['kind'] ) {
			return self::basis( self::FRESH_BLOCKED, VersionDecision::blocked( VersionDecision::CORRUPT_DOCUMENT ), 0, null, array() );
		}

		$read = self::interpreted( $rows[0]['value'] );

		if ( $read['decision']->is_blocked() ) {
			return self::basis( self::FRESH_BLOCKED, $read['decision'], 0, null, array() );
		}

		return self::basis( self::FRESH_ROW, null, $rows[0]['meta_id'], $rows[0]['value'], MetaSchema::from_stored( $read['value'] ) );
	}

	/**
	 * The rows of exactly this key of one object, read from the database by one bounded statement that proves it ran. At most two rows are read (two is already "more than one"), and the text of a
	 * row only when it is at most $max_bytes long: a longer text is not transferred (ROW_OVERSIZE) and a SQL NULL has none (ROW_NULL), so nothing is decoded or compared that was not bounded first.
	 * The key is matched on its bytes next to the collation aware match (so a look-alike key is not a row), the order is the meta_id's.
	 *
	 * The statement is a LEFT JOIN from a one-row table: whenever it ran it answers at least one row, either the rows of the object or one row without a meta_id when there is none. WordPress answers
	 * a failed statement, and one that never ran (the connection is gone after template_redirect, a "query" filter emptied it), with an empty list and sometimes an empty error text, so an empty list
	 * is never taken as "no row" here. An answer that is not exactly the one asked for (an error text, no row, a row of another object or key, a text that is not as long as it says, more than two
	 * rows) is not proven and is null. A "query" filter that rewrites this statement therefore makes every exact read not proven (fails closed). The statement is prepared once into a nonempty text before
	 * anything is cleared; the result of the statement before is then cleared (wpdb::flush()), so a statement that never ran can not be answered with the rows of an earlier one, and after the read
	 * wpdb::$last_query must be exactly that text (a rewritten statement with the same answer shape is not proven). The list must be a list of rows that have exactly the five columns of the statement
	 * (meta_id, object_id, row_key, value_bytes, row_text, in any order) before a row is read; the "no row" proof is one row whose five cells are all null.
	 *
	 * Only the first two rows are read, so a row that is behind two others is not among them: whether ONE row is still there is asked with its number ($meta_id), which adds the number to the
	 * conditions (object, exact key and meta_id) and so is bounded to at most one row and proves the presence or the absence of exactly that row, however many rows the key has. A list that does not
	 * hold a row is never proof that the row is gone unless it is shorter than two; a read by number is.
	 *
	 * Additive API of the exact way: shared with the exact-row writer of the analysis documents (Analysis\MetaDocuments), which reads the same way. It writes nothing.
	 *
	 * @param string $type      Object type: post or term.
	 * @param int    $object_id Post or term ID.
	 * @param string $key       Exact meta key.
	 * @param int    $max_bytes The longest text that is read.
	 * @param int    $meta_id   Only the row with this number (0: the first two rows of the key).
	 * @return list<array{meta_id: int, object_id: int, kind: string, value: string}>|null The rows (an empty list: the database answered and there is no row); null when the answer is not a proven one.
	 */
	public static function exact_rows( string $type, int $object_id, string $key, int $max_bytes, int $meta_id = 0 ): ?array {
		global $wpdb;

		if ( $object_id < 1 || '' === $key || $max_bytes < 1 || $meta_id < 0 ) {
			return null;
		}

		$table  = 'term' === $type ? $wpdb->termmeta : $wpdb->postmeta;
		$column = 'term' === $type ? 'term_id' : 'post_id';

		// The statement is built once, before anything is cleared, and it is the one that is run and the one that is compared with wpdb::$last_query afterwards.
		$statement = $wpdb->prepare( 'SELECT m.meta_id AS meta_id, m.%i AS object_id, m.meta_key AS row_key, LENGTH(m.meta_value) AS value_bytes, IF(LENGTH(m.meta_value) <= %d, m.meta_value, NULL) AS row_text FROM (SELECT 1 AS probe) AS p LEFT JOIN %i AS m ON m.%i = %d AND m.meta_key = %s AND m.meta_key = CAST(%s AS BINARY) AND ( %d = 0 OR m.meta_id = %d ) ORDER BY m.meta_id ASC LIMIT 2', $column, $max_bytes, $table, $column, $object_id, $key, $key, $meta_id, $meta_id );

		if ( ! is_string( $statement ) || '' === $statement ) {
			return null;
		}

		// A statement that never runs (the database is not ready, a "query" filter emptied it) returns before wpdb clears its result, and get_results() would then hand out the rows of the statement before it. Clearing first
		// leaves such a statement with an empty answer, which is "not proven" here.
		$wpdb->flush();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- A write is conditioned on, and checked against, what the table holds now: the meta API and its cache can not say what a statement left, and the key must be matched on bytes (the meta API also finds look-alike keys). Bounded: two rows, a text only up to the bound. $statement is the string $wpdb->prepare() returned a few lines above (checked non-empty), kept in a variable only to be compared with wpdb::$last_query afterwards.
		$found = $wpdb->get_results( $statement, ARRAY_A );

		// A "query" filter that changed the statement leaves another text in last_query: what was run is then not what was asked, whatever shape its answer has.
		if ( $wpdb->last_query !== $statement || '' !== $wpdb->last_error || ! is_array( $found ) || array() === $found || count( $found ) > 2 || ! array_is_list( $found ) ) {
			return null;
		}

		$columns = array( 'meta_id', 'object_id', 'row_key', 'value_bytes', 'row_text' );
		$rows    = array();

		foreach ( $found as $row ) {
			// Exactly the five columns of the statement, in whatever order, before any cell is read.
			if ( ! is_array( $row ) || count( $row ) !== count( $columns ) ) {
				return null;
			}

			foreach ( $columns as $name ) {
				if ( ! array_key_exists( $name, $row ) ) {
					return null;
				}
			}

			// The proof row of a statement that ran and found nothing: the only row, and all five cells null (a foreign cell next to a null meta_id is not absence).
			if ( null === $row['meta_id'] ) {
				if ( 1 !== count( $found ) || null !== $row['object_id'] || null !== $row['row_key'] || null !== $row['value_bytes'] || null !== $row['row_text'] ) {
					return null;
				}

				return array();
			}

			$number = self::whole( $row['meta_id'] );
			$owner  = self::whole( $row['object_id'] ?? null );
			$cell   = $row['value_bytes'] ?? null;
			$bytes  = null === $cell ? null : self::whole( $cell );
			$text   = $row['row_text'] ?? null;

			if ( null === $number || $number < 1 || ( $meta_id > 0 && $number !== $meta_id ) || $owner !== $object_id || ( $row['row_key'] ?? null ) !== $key || ( null !== $cell && null === $bytes ) ) {
				return null;
			}

			if ( null === $bytes ) {
				$kind  = self::ROW_NULL;
				$value = '';
			} elseif ( $bytes > $max_bytes ) {
				$kind  = self::ROW_OVERSIZE;
				$value = '';
			} elseif ( is_string( $text ) && strlen( $text ) === $bytes ) {
				$kind  = self::ROW_TEXT;
				$value = $text;
			} else {
				return null;
			}

			$rows[] = array(
				'meta_id'   => $number,
				'object_id' => $owner,
				'kind'      => $kind,
				'value'     => $value,
			);
		}

		return $rows;
	}

	/**
	 * A whole number from a result cell (an integer, or a text of digits only), or null.
	 *
	 * @param mixed $cell The cell.
	 */
	private static function whole( mixed $cell ): ?int {
		if ( is_int( $cell ) ) {
			return $cell >= 0 ? $cell : null;
		}

		return is_string( $cell ) && 1 === preg_match( '/\A[0-9]{1,18}\z/', $cell ) ? (int) $cell : null;
	}

	/**
	 * What this build makes of the exact stored text of the row: the decision a live write takes (Versioning::meta()) and the value that was read. A text longer than the bound, one that is a
	 * serialized text that does not read back or holds an object, is a damaged document.
	 *
	 * @param string $raw The exact stored text.
	 * @return array{decision: VersionDecision, value: mixed}
	 */
	private static function interpreted( string $raw ): array {
		$read = strlen( $raw ) > self::MAX_ROW_BYTES ? null : self::decoded( $raw );

		if ( null === $read || ! $read['ok'] ) {
			return array(
				'decision' => VersionDecision::blocked( VersionDecision::CORRUPT_DOCUMENT ),
				'value'    => null,
			);
		}

		return array(
			'decision' => Versioning::meta( $read['value'], true ),
			'value'    => $read['value'],
		);
	}

	/**
	 * Decodes the exact stored text the way the meta API does (a serialized text is unserialized, any other text is the value), but with no class allowed: nothing is instantiated and no magic
	 * method of a stored class can run. A serialized text that does not read back (the only text that reads as false is a serialized false) or that holds an object, a resource or too deep a nesting
	 * is not ok.
	 *
	 * @param string $raw The exact stored text.
	 * @return array{ok: bool, value: mixed}
	 */
	private static function decoded( string $raw ): array {
		if ( ! is_serialized( $raw ) ) {
			return array(
				'ok'    => true,
				'value' => $raw,
			);
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Swallows the E_WARNING PHP raises for a stored text that does not unserialize, for the length of one call and restored in finally: the warning would put stored text into a log.
		set_error_handler( static fn (): bool => true );

		try {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- The stored text of the product's own row is read as it is, with no class allowed (so nothing can be instantiated) and a decoder depth cap, and the result is checked for anything that is not plain data.
			$value = unserialize(
				trim( $raw ),
				array(
					'allowed_classes' => false,
					'max_depth'       => self::DEPTH + 1,
				)
			);
		} finally {
			restore_error_handler();
		}

		if ( ( false === $value && 'b:0;' !== trim( $raw ) ) || ! self::plain( $value, 0 ) ) {
			return array(
				'ok'    => false,
				'value' => null,
			);
		}

		return array(
			'ok'    => true,
			'value' => $value,
		);
	}

	/**
	 * Whether a decoded value is plain data at every depth (scalars, null and arrays of those, not too deep): an object, even an incomplete one, a resource or a closure is not.
	 *
	 * @param mixed $value The value.
	 * @param int   $depth The depth so far.
	 */
	private static function plain( mixed $value, int $depth ): bool {
		if ( is_array( $value ) ) {
			if ( $depth >= self::DEPTH ) {
				return false;
			}

			foreach ( $value as $item ) {
				if ( ! self::plain( $item, $depth + 1 ) ) {
					return false;
				}
			}

			return true;
		}

		return null === $value || is_scalar( $value );
	}

	/**
	 * The answer of fresh().
	 *
	 * @param string                     $state    One of the FRESH_ constants.
	 * @param VersionDecision|null       $blocker  The decision that blocks the writes, null for none.
	 * @param int                        $meta_id  The meta_id of the row, 0 for none.
	 * @param string|null                $raw      The exact stored text, null for none.
	 * @param array<string, string|bool> $document The normalised document.
	 * @return array{state: string, blocker: VersionDecision|null, meta_id: int, raw: string|null, document: array<string, string|bool>}
	 */
	private static function basis( string $state, ?VersionDecision $blocker, int $meta_id, ?string $raw, array $document ): array {
		return array(
			'state'    => $state,
			'blocker'  => $blocker,
			'meta_id'  => $meta_id,
			'raw'      => $raw,
			'document' => $document,
		);
	}

	/**
	 * Applies a normalised patch to the document that fresh() read, and changes the row only while it still is exactly what fresh() read: the exact way to write the document.
	 *
	 * The merge is MetaSchema::merge() on the basis (fields the patch does not mention keep their value, null unsets), and the merged document has to read back as itself. Then, in
	 * one conditional statement and nothing else:
	 *
	 *  - a row that was read: it is replaced (or deleted, when the document became empty) by its meta_id and its exact key, only while its stored text still is the exact text that was read;
	 *  - no row: the first row is added (the table has no unique index on the key, so a competing insert is looked for right after, and this attempt's row, never the other, is taken back; see below).
	 *
	 * The write is then read back from the database (exact_rows(): bounded and proven): it is WRITTEN only when the one row of the object is the one that was written, with the bytes that were written and
	 * for this object. A statement that changed nothing is told apart by looking again: the row changed, vanished or was added to (WRITE_STALE), a row that is not writable has appeared (WRITE_BLOCKED), the
	 * row is exactly as it was read and the database refused (WRITE_FAILED, database_refused), or the row holds the very bytes this write meant to store although the statement did not say it did
	 * (WRITE_FAILED, outcome_ambiguous: it may be this write or somebody's identical one, so it is not claimed and not announced). A readback that is not proven (the database did not answer, see
	 * exact_rows()) is never read as "vanished", "gone" or "unchanged": it is WRITE_FAILED (readback_unavailable) because whether the statement changed the row is not known. Nothing is retried here and
	 * nothing is ever written over a document that differs from the basis; the caller decides whether to read again.
	 *
	 * Inserting the first row. A second row that appeared at the same moment (a competing insert) is found by reading the rows of the key (the first two, so this attempt's row may be behind them: its
	 * presence or absence is then asked by its own number, which is bounded and proven however many rows the key has). This attempt's row is then deleted, and only while it holds exactly the bytes THIS
	 * attempt inserted (never a row of anybody else, never a row that an editor changed since: that one is kept), and the row is asked for again by its number. Proven gone: the answer is WRITE_STALE
	 * (nothing of this write remains; the other row stands and is what the next read finds). Still there, or not proven either way (the row holds other bytes, the delete was refused, the delete said it worked
	 * but the row is still read, or the read failed): the answer is WRITE_FAILED (duplicate_remains, take_back_unverified): this write may remain beside the other row, no clean take-back is claimed, nothing is
	 * announced, nothing is written again, and the object is blocked (two rows) for every later write until somebody repairs it. A readback of the insert that is not proven is WRITE_FAILED
	 * (readback_unavailable) for the same reason: the row may be there. A listener that throws after the insert, or an insert that gave no row number, is WRITE_FAILED as well and is never retried: the row
	 * may exist and can not be named. Known limits: there is no unique index, so a competing insert that lands after the readback of this write is not seen by this write; and a registered filter that
	 * rewrites the stored text of the first row makes a take-back refuse (the bytes read are not the bytes inserted), which is the safe side.
	 *
	 * The row is written with the exact statements of Rows (the table row is not touched by the meta API, so its filters do not run), with the cache of the object cleared by them, and with the
	 * writing counter of this class raised while it happens, so the meta API merge filter and the observers that skip the product's own writes treat it as the product's. Afterwards the core
	 * actions the meta API fires when a row was updated or deleted are fired with the same arguments (the sitemap's object cache listens to them), then the action
	 * "magneroseo_meta_written" once, with the document before and the document read back, only when the write is WRITTEN and changed the normalised document. A listener that throws does not undo
	 * the write: events is false in the answer then (the answer of the core actions and the one of the product's action are both folded into it). The meta API's own checks and before-actions
	 * (update_post_meta and the like, the registered sanitiser and authorisation of the key, the "update_{type}_metadata" filters) are not run for a changed row; a first row goes through add_metadata()
	 * and so through all of them.
	 *
	 * Basis. The array is the one fresh() answered for this same object. A forged or stale one is checked again here (a row's text must be within the bound, decode without an object and read back as the
	 * document the basis states) and, whatever it says, only ever fails the condition on the exact bytes in the table. The meta_id, the exact key and the exact bytes are the condition; the object is
	 * checked on the read that follows the statement (the statement of Rows does not carry the object).
	 *
	 * @param int                             $id    Post or term ID.
	 * @param array<string, mixed>            $basis What fresh() answered for this object.
	 * @param array<string, string|bool|null> $patch Normalised patch; null unsets a field.
	 * @return array{status: string, document: array<string, string|bool>, note: string, events: bool} The status (WRITE_*); the document read back for WRITE_WRITTEN and the basis document for every other status; a fixed word that says what is known when the status is not WRITTEN or UNCHANGED (empty otherwise); whether every listener ran.
	 *
	 * @phpstan-param array{state: string, blocker: VersionDecision|null, meta_id: int, raw: string|null, document: array<string, string|bool>} $basis
	 */
	public function patch_from( int $id, array $basis, array $patch ): array {
		$before = $basis['document'];

		if ( $id < 1 || self::FRESH_BLOCKED === $basis['state'] ) {
			return self::answer( self::WRITE_BLOCKED, $before, 'blocked_basis' );
		}

		// Nothing is known about the row: nothing is written.
		if ( self::FRESH_UNAVAILABLE === $basis['state'] ) {
			return self::answer( self::WRITE_FAILED, $before, 'unavailable_basis' );
		}

		if ( ! self::sound_basis( $basis ) ) {
			return self::answer( self::WRITE_FAILED, $before, 'invalid_basis' );
		}

		$merged = MetaSchema::merge( $before, $patch );

		if ( $merged === $before ) {
			return self::answer( self::WRITE_UNCHANGED, $before, '' );
		}

		$stored = MetaSchema::to_stored( $merged );

		// The document must read back as itself: a value the schema would change on its way in is never written.
		if ( MetaSchema::from_stored( $stored ) !== $merged ) {
			return self::answer( self::WRITE_FAILED, $before, 'not_storable' );
		}

		$new_raw = array() === $stored ? null : maybe_serialize( $stored );

		if ( null === $new_raw && self::FRESH_ABSENT === $basis['state'] ) {
			return self::answer( self::WRITE_UNCHANGED, $before, '' );
		}

		++self::$writing;

		try {
			$result = self::FRESH_ABSENT === $basis['state']
				? $this->insert_row( $id, $stored, $merged, $before )
				: $this->change_row( $id, $basis['meta_id'], (string) $basis['raw'], $stored, $new_raw, $before );
		} finally {
			--self::$writing;
		}

		if ( self::WRITE_WRITTEN === $result['status'] ) {
			$announced        = $this->announced( $id, $before, $result['document'] );
			$result['events'] = $announced && $result['events'];
		}

		return $result;
	}

	/**
	 * Whether a basis is one fresh() could have answered for a row that may be written: absent (no row, no document), or one row whose meta_id is positive and whose text is within the bound, decodes
	 * without an object, is not blocked by the decision a live write takes and reads back as the document the basis states. The state of the basis is ABSENT or ROW here (BLOCKED and UNAVAILABLE are answered before).
	 *
	 * @param array<string, mixed> $basis What fresh() answered.
	 *
	 * @phpstan-param array{state: string, blocker: VersionDecision|null, meta_id: int, raw: string|null, document: array<string, string|bool>} $basis
	 */
	private static function sound_basis( array $basis ): bool {
		if ( self::FRESH_ABSENT === $basis['state'] ) {
			return array() === $basis['document'] && null === $basis['raw'] && 0 === $basis['meta_id'];
		}

		if ( self::FRESH_ROW !== $basis['state'] || $basis['meta_id'] < 1 || ! is_string( $basis['raw'] ) ) {
			return false;
		}

		$read = self::interpreted( $basis['raw'] );

		return ! $read['decision']->is_blocked() && MetaSchema::from_stored( $read['value'] ) === $basis['document'];
	}

	/**
	 * Adds the first row of the key, reads the rows of the key back, and takes this attempt's row back when a competing insert made a second one (see patch_from()).
	 *
	 * @param int                            $id     Post or term ID.
	 * @param array<string, string|bool|int> $stored The value to store (version first, the fields in schema order).
	 * @param array<string, string|bool>     $merged The normalised document that is to be stored.
	 * @param array<string, string|bool>     $before The normalised document before (empty).
	 * @return array{status: string, document: array<string, string|bool>, note: string, events: bool}
	 */
	private function insert_row( int $id, array $stored, array $merged, array $before ): array {
		// A plain insert. add_metadata() unslashes what it receives, so slash first to keep backslashes in titles intact. Unique is off on purpose: the exact lookup below is the check, and the
		// meta API's own one would also see look-alike keys. add_metadata() answers false before it inserted anything.
		try {
			$added = add_metadata( $this->object_type, $id, self::KEY, wp_slash( $stored ), false );
		} catch ( Throwable ) {
			// A listener threw after the insert may have happened: the row number is lost, so the row can not be looked for or taken back, and it is not retried.
			return self::answer( self::WRITE_FAILED, $before, 'insert_interrupted' );
		}

		if ( ! is_int( $added ) ) {
			return self::answer( self::WRITE_FAILED, $before, 'database_refused' );
		}

		// A row that was added without a row number to find it by can not be looked for or taken back: it is not retried.
		if ( $added < 1 ) {
			return self::answer( self::WRITE_FAILED, $before, 'insert_id_unknown' );
		}

		$rows = self::exact_rows( $this->object_type, $id, self::KEY, self::MAX_ROW_BYTES );

		// The rows can not be read back provably: this attempt's row may be there, so nothing is claimed (not "vanished", not "written") and nothing is announced.
		if ( null === $rows ) {
			return self::answer( self::WRITE_FAILED, $before, 'readback_unavailable' );
		}

		$own = self::row_of( $rows, $added );

		if ( null === $own ) {
			// Fewer than two rows were read, so the list is all there is, and this attempt's row is not in it: somebody removed it between the insert and this read, and nothing of this write remains.
			// What other rows stand is what the next read finds.
			if ( count( $rows ) < 2 ) {
				return self::answer( self::WRITE_STALE, $before, 'row_vanished' );
			}

			// Two other rows were read and the list stops there: this attempt's row may be behind them. Its absence is proven by its own number, never by the list.
			$mine = self::exact_rows( $this->object_type, $id, self::KEY, self::MAX_ROW_BYTES, $added );

			if ( null === $mine ) {
				return self::answer( self::WRITE_FAILED, $before, 'readback_unavailable' );
			}

			if ( array() === $mine ) {
				return self::answer( self::WRITE_STALE, $before, 'row_vanished' );
			}

			// Behind two others: at least three rows of the key.
			return $this->take_back( $id, $mine[0], maybe_serialize( $stored ), $before );
		}

		if ( count( $rows ) > 1 ) {
			return $this->take_back( $id, $own, maybe_serialize( $stored ), $before );
		}

		$read = self::ROW_TEXT === $own['kind'] ? self::decoded( $own['value'] ) : null;

		if ( null === $read || ! $read['ok'] || MetaSchema::from_stored( $read['value'] ) !== $merged ) {
			return self::answer( self::WRITE_FAILED, $before, 'readback_differs' );
		}

		return self::answer( self::WRITE_WRITTEN, MetaSchema::from_stored( $read['value'] ), '' );
	}

	/**
	 * Takes this attempt's inserted row back after a competing insert and asks, by the row's own number (exact_rows() with a meta_id: bounded, proven, whatever the number of rows), whether it is gone: what
	 * is read decides, not the answer of the delete, and a read that is not proven decides nothing.
	 *
	 * The delete is conditioned on the bytes THIS ATTEMPT inserted ($inserted), never on the bytes that were just read: a row that holds other bytes was changed since (by an editor, or rewritten by a
	 * filter) and is not this attempt's to take back, so it is not deleted and the answer is WRITE_FAILED (duplicate_remains). A clean take-back (WRITE_STALE, duplicate_taken_back) is therefore claimed
	 * only when the row had exactly the inserted bytes, the conditional delete took exactly one row, and the read by number then proves the number gone.
	 *
	 * @param int                        $id       Post or term ID.
	 * @param array<string, mixed>       $own      This attempt's row as it was read (meta_id, object_id, kind, value).
	 * @param string                     $inserted The exact text this attempt inserted.
	 * @param array<string, string|bool> $before   The normalised document before.
	 * @return array{status: string, document: array<string, string|bool>, note: string, events: bool}
	 *
	 * @phpstan-param array{meta_id: int, object_id: int, kind: string, value: string} $own
	 */
	private function take_back( int $id, array $own, string $inserted, array $before ): array {
		$removed = self::ROW_TEXT === $own['kind'] && $own['value'] === $inserted && Rows::delete_meta( $this->object_type, $own['meta_id'], $id, self::KEY, $inserted );
		$mine    = self::exact_rows( $this->object_type, $id, self::KEY, self::MAX_ROW_BYTES, $own['meta_id'] );

		// Whether the row is gone is not known: no clean take-back is claimed.
		if ( null === $mine ) {
			return self::answer( self::WRITE_FAILED, $before, 'take_back_unverified' );
		}

		if ( array() === $mine ) {
			return self::answer( self::WRITE_STALE, $before, $removed ? 'duplicate_taken_back' : 'row_vanished' );
		}

		// Still there: the delete was refused, or the row was changed after it was read, or the answers contradict each other. This write may remain next to the other row; nothing is claimed.
		return self::answer( self::WRITE_FAILED, $before, $removed ? 'take_back_unverified' : 'duplicate_remains' );
	}

	/**
	 * Replaces the row that was read with the new bytes (or deletes it, when the document became empty), only while it holds the exact bytes that were read, and reads the rows back.
	 *
	 * @param int                            $id      Post or term ID.
	 * @param int                            $meta_id The meta_id of the row that was read.
	 * @param string                         $raw     The exact stored text that was read.
	 * @param array<string, string|bool|int> $stored  The value to store.
	 * @param string|null                    $new_raw The exact new text, null to delete the row.
	 * @param array<string, string|bool>     $before  The normalised document before.
	 * @return array{status: string, document: array<string, string|bool>, note: string, events: bool}
	 */
	private function change_row( int $id, int $meta_id, string $raw, array $stored, ?string $new_raw, array $before ): array {
		$done = null === $new_raw
			? Rows::delete_meta( $this->object_type, $meta_id, $id, self::KEY, $raw )
			: Rows::replace_meta( $this->object_type, $meta_id, $id, self::KEY, $raw, $new_raw );

		$rows = self::exact_rows( $this->object_type, $id, self::KEY, self::MAX_ROW_BYTES );

		// What the row holds now can not be read provably: whether the statement changed it is not known, so nothing is claimed ("stale", "gone", "written") and nothing is announced.
		if ( null === $rows ) {
			return self::answer( self::WRITE_FAILED, $before, 'readback_unavailable' );
		}

		if ( ! $done ) {
			return self::refusal( $rows, $meta_id, $raw, $new_raw, $before );
		}

		if ( null === $new_raw ) {
			// Deleted: no row of the key may be there now (one that is, was added right after the delete, and what the object holds is not known).
			if ( array() !== $rows ) {
				return self::answer( self::WRITE_FAILED, $before, 'row_present_after_delete' );
			}

			return self::answer( self::WRITE_WRITTEN, array(), '', $this->fired( true, $meta_id, $id, self::decoded( $raw )['value'] ) );
		}

		$own = 1 === count( $rows ) ? $rows[0] : null;

		if ( null === $own || $own['meta_id'] !== $meta_id || self::ROW_TEXT !== $own['kind'] || $own['value'] !== $new_raw ) {
			return self::answer( self::WRITE_FAILED, $before, count( $rows ) > 1 ? 'duplicate_present' : 'readback_differs' );
		}

		return self::answer( self::WRITE_WRITTEN, MetaSchema::from_stored( self::decoded( $own['value'] )['value'] ), '', $this->fired( false, $meta_id, $id, $stored ) );
	}

	/**
	 * What a statement that changed nothing means, from the rows read (provably) after it: a second row (a document that is not writable now), no row or another row or other bytes (the row changed
	 * under the statement: stale), the row exactly as it was read (the database refused), or the row holding the bytes this write meant to store (the outcome is ambiguous: not claimed).
	 *
	 * @param array<int, array{meta_id: int, object_id: int, kind: string, value: string}> $rows    The rows of the key of the object, read after the statement.
	 * @param int                                                                          $meta_id The meta_id of the row that was read.
	 * @param string                                                                       $raw     The exact stored text that was read.
	 * @param string|null                                                                  $new_raw The exact new text, null for a delete.
	 * @param array<string, string|bool>                                                   $before  The normalised document before.
	 * @return array{status: string, document: array<string, string|bool>, note: string, events: bool}
	 */
	private static function refusal( array $rows, int $meta_id, string $raw, ?string $new_raw, array $before ): array {
		if ( count( $rows ) > 1 ) {
			return self::answer( self::WRITE_BLOCKED, $before, 'duplicate_appeared' );
		}

		if ( 1 === count( $rows ) && $rows[0]['meta_id'] === $meta_id && self::ROW_TEXT === $rows[0]['kind'] ) {
			if ( $rows[0]['value'] === $raw ) {
				return self::answer( self::WRITE_FAILED, $before, 'database_refused' );
			}

			// The statement said it changed nothing, yet the row holds the bytes this write meant to store: it may be this write, or somebody's identical one. Not claimed, not announced.
			if ( $rows[0]['value'] === $new_raw ) {
				return self::answer( self::WRITE_FAILED, $before, 'outcome_ambiguous' );
			}
		}

		return self::answer( self::WRITE_STALE, $before, array() === $rows ? 'row_vanished' : 'changed_meanwhile' );
	}

	/**
	 * The row with this meta_id among the rows that were read, or null.
	 *
	 * @param array<int, array{meta_id: int, object_id: int, kind: string, value: string}> $rows    The rows.
	 * @param int                                                                          $meta_id The meta_id.
	 * @return array{meta_id: int, object_id: int, kind: string, value: string}|null
	 */
	private static function row_of( array $rows, int $meta_id ): ?array {
		foreach ( $rows as $row ) {
			if ( $row['meta_id'] === $meta_id ) {
				return $row;
			}
		}

		return null;
	}

	/**
	 * The answer of patch_from().
	 *
	 * @param string                     $status   One of the WRITE_ constants.
	 * @param array<string, string|bool> $document The document.
	 * @param string                     $note     A fixed word, empty for none.
	 * @param bool                       $events   Whether every listener of the core actions that were fired ran without an error (true when none was fired).
	 * @return array{status: string, document: array<string, string|bool>, note: string, events: bool}
	 */
	private static function answer( string $status, array $document, string $note, bool $events = true ): array {
		return array(
			'status'   => $status,
			'document' => $document,
			'note'     => $note,
			'events'   => $events,
		);
	}

	/**
	 * Fires the core actions the meta API fires after a row of an object was updated or deleted (the sitemap's object cache and other listeners of the meta actions move on them), inside the
	 * writing counter, with the arguments the meta API gives them (the row or its list, the object, the key, the value). The before-actions are not fired. A listener that throws is caught: the
	 * row is written whatever it does.
	 *
	 * @param bool  $deleted Whether the row was deleted (else it was updated).
	 * @param int   $meta_id The meta_id of the row.
	 * @param int   $id      Post or term ID.
	 * @param mixed $value   The value: the new one for an update, the one that was deleted for a delete.
	 * @return bool Whether every listener ran without an error.
	 */
	private function fired( bool $deleted, int $meta_id, int $id, mixed $value ): bool {
		try {
			// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- These are the core actions that the meta API fires after a row was updated or deleted, fired for the same event with the same arguments, so their names must not be prefixed.
			if ( 'post' === $this->object_type ) {
				if ( $deleted ) {
					do_action( 'deleted_post_meta', array( $meta_id ), $id, self::KEY, $value );
				} else {
					do_action( 'updated_post_meta', $meta_id, $id, self::KEY, $value );
				}
			} elseif ( $deleted ) {
				do_action( 'deleted_term_meta', array( $meta_id ), $id, self::KEY, $value );
			} else {
				do_action( 'updated_term_meta', $meta_id, $id, self::KEY, $value );
			}
			// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		} catch ( Throwable ) {
			return false;
		}

		return true;
	}

	/**
	 * Announces a change (see announce()) and catches a listener that throws: the row is written whatever a listener does.
	 *
	 * @param int                        $id     Post or term ID.
	 * @param array<string, string|bool> $before The normalised document before the write.
	 * @param array<string, string|bool> $after  The normalised document after the write.
	 * @return bool Whether every listener ran without an error.
	 */
	private function announced( int $id, array $before, array $after ): bool {
		try {
			$this->announce( $id, $before, $after );
		} catch ( Throwable ) {
			return false;
		}

		return true;
	}

	/**
	 * Deletes the row(s) of exactly this key of one object (by meta_id), and nothing else: a look-alike key of
	 * the same object keeps its row and its cache. Used for the native delete_*_meta() of this key. Refuses
	 * nothing by itself; callers ask blocker() first.
	 *
	 * With a permit the delete is a request of a person, and removing the document removes every advanced robots directive it holds: a row that holds any is deleted only when the permit says yes
	 * (it is asked about the directives the row holds, as for a patch that removes them), and the row is then deleted by one conditional statement on the exact bytes that were judged (a row that changed
	 * since is left as it is). A row that does not read as a document is never deleted by a permit-bound request. Without a permit the delete is what it always was.
	 *
	 * @param int          $id           Post or term ID.
	 * @param mixed        $value_filter Only rows holding exactly this value (as the meta API compares it), when given.
	 * @param Closure|null $permit       Receives the names of the directives the document holds and answers whether removing them is allowed; null for none.
	 * @return bool Whether at least one row was deleted.
	 *
	 * @phpstan-param (Closure(list<string>): bool)|null $permit
	 */
	public function delete_owned( int $id, mixed $value_filter = '', ?Closure $permit = null ): bool {
		if ( $id < 1 ) {
			return false;
		}

		$wanted  = ( '' === $value_filter || null === $value_filter || false === $value_filter ) ? null : maybe_serialize( $value_filter );
		$before  = $this->get( $id );
		$deleted = false;

		++self::$writing;

		try {
			foreach ( Rows::meta_rows_of_object( $this->object_type, $id, self::KEY ) as $row ) {
				if ( null !== $wanted && $row['meta_value'] !== $wanted ) {
					continue;
				}

				$deleted = ( null === $permit ? delete_metadata_by_mid( $this->object_type, $row['meta_id'] ) : $this->delete_permitted( $id, $row, $permit ) ) || $deleted;
			}
		} finally {
			--self::$writing;
		}

		if ( $deleted ) {
			$this->announce( $id, $before, $this->get( $id ) );
		}

		return $deleted;
	}

	/**
	 * Deletes one row of the key for a permit-bound request (see delete_owned()): judged on the bytes of the row, deleted only while it still holds exactly them.
	 *
	 * @param int                  $id     Post or term ID.
	 * @param array<string, mixed> $row    The row as it was read (meta_id, object_id, meta_key and meta_value).
	 * @param Closure              $permit Receives the directives the row holds and answers whether removing them is allowed.
	 *
	 * @phpstan-param array{meta_id: int, object_id: int, meta_key: string, meta_value: string} $row
	 * @phpstan-param Closure(list<string>): bool $permit
	 */
	private function delete_permitted( int $id, array $row, Closure $permit ): bool {
		$read = self::decoded( $row['meta_value'] );

		if ( ! $read['ok'] ) {
			return false;
		}

		$held = array_values( array_intersect( MetaSchema::ROBOTS_FIELDS, array_keys( MetaSchema::from_stored( $read['value'] ) ) ) );

		if ( array() !== $held && ! self::permitted( $permit, $held ) ) {
			return false;
		}

		if ( ! Rows::delete_meta( $this->object_type, $row['meta_id'], $id, self::KEY, $row['meta_value'] ) ) {
			return false;
		}

		$this->fired( true, $row['meta_id'], $id, $read['value'] );

		return true;
	}

	/**
	 * Tells everyone who listens that the stored document of an object really changed, after the write was read back (or the row
	 * was deleted), and only when the normalised document differs from the one before: a write that left the document as it was
	 * (the same fields in another order, a stored text of another form, an empty patch) announces nothing. Nothing is announced
	 * for a write that was refused, blocked or failed, because this method is only reached after one that succeeded. The action
	 * is for observers (the sitemap modification tracker); it changes nothing here and what a listener does cannot undo the write.
	 *
	 * @param int                        $id     Post or term ID.
	 * @param array<string, string|bool> $before The normalised document before the write (empty when there was none).
	 * @param array<string, string|bool> $after  The normalised document after the write (empty when there is none).
	 */
	private function announce( int $id, array $before, array $after ): void {
		if ( $before === $after ) {
			return;
		}

		/**
		 * Fires after the stored SEO document of a post or a term was changed by the product and read back: the object type ("post" or
		 * "term"), its ID, the normalised document before and the normalised document after (an empty array for none). Never fires for
		 * a write that did not happen or did not change the normalised document.
		 *
		 * @param string                     $object_type Object type: post or term.
		 * @param int                        $id          Post or term ID.
		 * @param array<string, string|bool> $before      The normalised document before.
		 * @param array<string, string|bool> $after       The normalised document after.
		 */
		do_action( 'magneroseo_meta_written', $this->object_type, $id, $before, $after );
	}

	/**
	 * The meta_id of this object's row of exactly this key, or 0.
	 *
	 * @param int $id Post or term ID.
	 */
	public function owned_meta_id( int $id ): int {
		$rows = $id < 1 ? array() : Rows::meta_rows_of_object( $this->object_type, $id, self::KEY );

		return array() === $rows ? 0 : $rows[0]['meta_id'];
	}
}
