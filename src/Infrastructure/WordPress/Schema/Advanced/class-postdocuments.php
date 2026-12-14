<?php
/**
 * The storage of the schema document of a post.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Schema\Advanced;

use MagneroSEO\Domain\Schema\Advanced\Limits;
use MagneroSEO\Domain\Schema\Advanced\PostDocument;
use MagneroSEO\Infrastructure\WordPress\Local\JsonOption;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use MagneroSEO\Infrastructure\WordPress\Rows;

/**
 * Reads and writes the one row of post meta (Names::META_KEY) that holds the schema document of a post, as canonical JSON.
 *
 * Two views, on purpose. cached() is the view of the meta API: one cache fill per post (which the head output has already made for the SEO document of
 * the same post), for display and for the output of a page. fresh() reads the database row itself and is the basis of a write: a write replaces the
 * row with a compare-and-swap on its exact stored text (Rows), so a cache that is behind, or a second writer, can cost a refused write (STALE), never an
 * overwrite of a newer document. The row is found on bytes, so a look-alike key of the same post is never read, rewritten or deleted.
 *
 * What is stored is a document only if decoding and re-encoding it gives the same bytes (JsonOption::interpret()); anything else, two rows of the key,
 * a newer version, a damaged entry, is reported as BLOCKED or CORRUPT by PostDocument and never replaced. An empty document is never stored: writing one
 * removes the row. A document over Limits::POST_DOCUMENT_BYTES bytes is refused (OVER_CAPACITY), never cut.
 *
 * Known limit: post meta has no unique index, so two requests that add the first row of a post at the same moment can both insert. Each looks again right
 * after its insert; one that sees two rows takes its own row back and answers STALE, so normally one document remains.
 *
 * While save() runs, is_writing() is true (a counter, restored on every exit, even an exception): the insert goes through add_metadata(), which announces the new row
 * with the core action "added_post_meta" BEFORE the read back and BEFORE a duplicate is taken back, so a watcher of that action (the sitemap modification tracker) must
 * not treat it as a change; the product announces its own confirmed change once, after the write was read back (Names::EVENT, fired by PostManagement). The replace and
 * the removal are compare-and-swap statements that fire no core action at all. Reads are not affected.
 */
final class PostDocuments {

	public const SAVED         = 'saved';
	public const STALE         = 'stale';
	public const FAILED        = 'failed';
	public const OVER_CAPACITY = 'over_capacity';

	/**
	 * The state of observed() when the database did not prove an answer (the read failed, never ran, was rewritten, or the id is not a post ID): not absent, not damaged, unknown.
	 */
	public const UNAVAILABLE = 'unavailable';

	/**
	 * How many writes of this class are running right now (nested or not): more than zero while save() is on the stack.
	 *
	 * @var int
	 */
	private static int $writing = 0;

	/**
	 * Whether a write of this class is running: the core meta actions of the document row that fire now are the product's own and are announced by Names::EVENT
	 * after the write was confirmed, so a watcher of the core actions ignores them.
	 */
	public static function is_writing(): bool {
		return self::$writing > 0;
	}

	/**
	 * The document of a post from the meta cache, and its state (PostDocument::ABSENT, CURRENT, BLOCKED or CORRUPT). A document that cannot be used is an
	 * empty one with the state that says why.
	 *
	 * @param int $post_id The post ID.
	 * @return array{state: string, document: PostDocument}
	 */
	public function cached( int $post_id ): array {
		if ( $post_id < 1 ) {
			return self::absent();
		}

		$values = get_post_meta( $post_id, Names::META_KEY, false );
		$count  = is_array( $values ) ? count( $values ) : 0;

		if ( 0 === $count ) {
			return self::absent();
		}

		return 1 === $count ? self::decode( $values[0] ) : self::damaged();
	}

	/**
	 * The document of a post from the database row itself, the basis of a write, with the exact stored text (null when there is no row, and when there
	 * are several: a damaged state that is never replaced).
	 *
	 * @param int $post_id The post ID.
	 * @return array{state: string, document: PostDocument, raw: string|null}
	 */
	public function fresh( int $post_id ): array {
		$rows = $post_id < 1 ? array() : Rows::meta_rows_of_object( 'post', $post_id, Names::META_KEY );

		if ( array() === $rows ) {
			return self::absent() + array( 'raw' => null );
		}

		if ( count( $rows ) > 1 ) {
			return self::damaged() + array( 'raw' => null );
		}

		return self::decode( $rows[0]['meta_value'] ) + array( 'raw' => $rows[0]['meta_value'] );
	}

	/**
	 * The document of a post as one proven database observation, for a caller that must tell "no row" from "could not look". One bounded exact read (MetaRepository::exact_rows(), which proves
	 * that its statement ran and answered for exactly this object and key) and no cache: UNAVAILABLE when the answer is not proven (and for an id below one), PostDocument::ABSENT for a proven
	 * absence, PostDocument::CORRUPT for several rows, a row that is not a stored text (over Limits::POST_DOCUMENT_BYTES, SQL NULL) or text that does not decode, otherwise what decoding says.
	 * raw and meta_id are those of the one text row, null and 0 in every other state. This one read does not pin the site or fence the owner: a caller that needs that checks before and after.
	 *
	 * @param int $post_id The post ID.
	 * @return array{state: string, document: PostDocument, raw: string|null, meta_id: int}
	 */
	public function observed( int $post_id ): array {
		if ( $post_id < 1 ) {
			return self::unavailable();
		}

		$rows = MetaRepository::exact_rows( 'post', $post_id, Names::META_KEY, Limits::POST_DOCUMENT_BYTES );

		if ( null === $rows ) {
			return self::unavailable();
		}

		if ( array() === $rows ) {
			return self::absent() + array(
				'raw'     => null,
				'meta_id' => 0,
			);
		}

		if ( count( $rows ) > 1 || MetaRepository::ROW_TEXT !== $rows[0]['kind'] ) {
			return self::damaged() + array(
				'raw'     => null,
				'meta_id' => 0,
			);
		}

		return self::decode( $rows[0]['value'] ) + array(
			'raw'     => $rows[0]['value'],
			'meta_id' => $rows[0]['meta_id'],
		);
	}

	/**
	 * The digest of what the document of a post makes its page print (see PostDocument::digest()), an empty string when it makes the page print
	 * nothing or cannot be used. The sitemap modification tracker mixes it into the fingerprint of the post.
	 *
	 * @param int $post_id The post ID.
	 */
	public function digest( int $post_id ): string {
		$read = $this->cached( $post_id );

		return PostDocument::CURRENT === $read['state'] ? $read['document']->digest() : '';
	}

	/**
	 * Writes the document of a post: an empty one removes the row, any other replaces it, both only while the row still holds exactly the text the caller
	 * read (null when it found no row).
	 *
	 * @param int          $post_id      The post ID.
	 * @param PostDocument $document     The document to store.
	 * @param string|null  $expected_raw The exact stored text the change is based on, null when there was no row.
	 * @return string SAVED, STALE, FAILED or OVER_CAPACITY.
	 */
	public function save( int $post_id, PostDocument $document, ?string $expected_raw ): string {
		++self::$writing;

		try {
			return $this->write( $post_id, $document, $expected_raw );
		} finally {
			--self::$writing;
		}
	}

	/**
	 * The body of save(), run while is_writing() is true.
	 *
	 * @param int          $post_id      The post ID.
	 * @param PostDocument $document     The document to store.
	 * @param string|null  $expected_raw The exact stored text the change is based on, null when there was no row.
	 * @return string SAVED, STALE, FAILED or OVER_CAPACITY.
	 */
	private function write( int $post_id, PostDocument $document, ?string $expected_raw ): string {
		if ( $post_id < 1 ) {
			return self::FAILED;
		}

		if ( $document->is_empty() ) {
			return $this->remove( $post_id, $expected_raw );
		}

		$json = JsonOption::encode( $document->to_array() );

		if ( null === $json ) {
			return self::FAILED;
		}

		if ( strlen( $json ) > Limits::POST_DOCUMENT_BYTES ) {
			return self::OVER_CAPACITY;
		}

		// Nothing to change: still only saved while the row is what the caller read.
		if ( $json === $expected_raw ) {
			return $this->fresh( $post_id )['raw'] === $json ? self::SAVED : self::STALE;
		}

		$status = null === $expected_raw ? $this->insert( $post_id, $json ) : $this->replace( $post_id, $expected_raw, $json );

		if ( self::SAVED !== $status ) {
			return $status;
		}

		// Believe the stored bytes, not the statement that just ran.
		return $this->fresh( $post_id )['raw'] === $json ? self::SAVED : self::FAILED;
	}

	/**
	 * Adds the first row of the key and checks that it is the only one.
	 *
	 * @param int    $post_id The post ID.
	 * @param string $json    The canonical JSON of the document.
	 */
	private function insert( int $post_id, string $json ): string {
		// add_metadata() unslashes what it receives, so slash first to keep the backslashes of the JSON. Unique is off on purpose: the exact lookup below is
		// the check, and the meta API's own one would also see look-alike keys.
		$meta_id = add_metadata( 'post', $post_id, Names::META_KEY, wp_slash( $json ), false );

		if ( ! is_int( $meta_id ) ) {
			return self::FAILED;
		}

		if ( count( Rows::meta_rows_of_object( 'post', $post_id, Names::META_KEY ) ) > 1 ) {
			Rows::delete_meta( 'post', $meta_id, $post_id, Names::META_KEY, $json );

			return self::STALE;
		}

		return self::SAVED;
	}

	/**
	 * Replaces the one row of the key, only while it still holds exactly the expected text.
	 *
	 * @param int    $post_id  The post ID.
	 * @param string $expected The exact text the change is based on.
	 * @param string $json     The canonical JSON of the new document.
	 */
	private function replace( int $post_id, string $expected, string $json ): string {
		$rows = Rows::meta_rows_of_object( 'post', $post_id, Names::META_KEY );

		if ( 1 !== count( $rows ) ) {
			return self::STALE;
		}

		return Rows::replace_meta( 'post', $rows[0]['meta_id'], $post_id, Names::META_KEY, $expected, $json ) ? self::SAVED : self::STALE;
	}

	/**
	 * Removes the one row of the key, only while it still holds exactly the expected text. When the caller found no row there is nothing to remove, and
	 * the answer is SAVED only if the database still has no row of the key at this moment; a row that appeared since (a first document written by another
	 * request, or a damaged state) is STALE. That last check is a fresh look, not a lock: nothing is written, so nothing is claimed to be atomic.
	 *
	 * @param int         $post_id  The post ID.
	 * @param string|null $expected The exact text the change is based on, null when there was no row.
	 */
	private function remove( int $post_id, ?string $expected ): string {
		$rows = Rows::meta_rows_of_object( 'post', $post_id, Names::META_KEY );

		if ( null === $expected ) {
			return array() === $rows ? self::SAVED : self::STALE;
		}

		if ( 1 !== count( $rows ) ) {
			return self::STALE;
		}

		return Rows::delete_meta( 'post', $rows[0]['meta_id'], $post_id, Names::META_KEY, $expected ) ? self::SAVED : self::STALE;
	}

	/**
	 * Reads one stored text.
	 *
	 * @param mixed $raw The stored value.
	 * @return array{state: string, document: PostDocument}
	 */
	private static function decode( mixed $raw ): array {
		$read = JsonOption::interpret( $raw );

		if ( JsonOption::PRESENT !== $read['status'] || null === $read['document'] ) {
			return self::damaged();
		}

		return PostDocument::from_array( $read['document'] );
	}

	/**
	 * The answer for a post without a document.
	 *
	 * @return array{state: string, document: PostDocument}
	 */
	private static function absent(): array {
		return array(
			'state'    => PostDocument::ABSENT,
			'document' => PostDocument::empty(),
		);
	}

	/**
	 * The answer of observed() when nothing was proven.
	 *
	 * @return array{state: string, document: PostDocument, raw: string|null, meta_id: int}
	 */
	private static function unavailable(): array {
		return array(
			'state'    => self::UNAVAILABLE,
			'document' => PostDocument::empty(),
			'raw'      => null,
			'meta_id'  => 0,
		);
	}

	/**
	 * The answer for a stored value that cannot be used.
	 *
	 * @return array{state: string, document: PostDocument}
	 */
	private static function damaged(): array {
		return array(
			'state'    => PostDocument::CORRUPT,
			'document' => PostDocument::empty(),
		);
	}
}
