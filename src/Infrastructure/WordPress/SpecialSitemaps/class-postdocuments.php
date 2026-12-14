<?php
/**
 * The storage of the special sitemap document of a post.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\SpecialSitemaps;

use Closure;
use MagneroSEO\Domain\SpecialSitemaps\Limits;
use MagneroSEO\Domain\SpecialSitemaps\PostDocument;
use MagneroSEO\Domain\SpecialSitemaps\Result;
use MagneroSEO\Infrastructure\WordPress\Analysis\MetaDocuments;
use MagneroSEO\Infrastructure\WordPress\Local\JsonOption;
use MagneroSEO\Infrastructure\WordPress\Rows;

/**
 * Reads and writes the one row of post meta that holds the special sitemap document of a post, as canonical JSON. The meta key is the caller's (the
 * register of owned data names it); a key that starts with an underscore is kept out of the custom fields box and out of the REST meta of the post.
 *
 * Two views, on purpose. cached() is the view of the meta API (one cache fill per post, for display and cheap early answers); the sources of the
 * sitemaps read the documents of a batch through the bounded scope of the sitemap (MetaRows and MetaScope, within a byte budget) and decode them with
 * decode(). fresh() reads the database row itself, found on bytes (Rows), and is the basis of a write: apply() decides on a fresh exact read, checks the
 * revision the caller read and replaces the row with a compare-and-swap on its exact stored text (MetaDocuments), so a cache that is behind or a second
 * writer can cost a refused write (STALE), never an overwrite of a newer document. The row is read back before a change is called OK.
 *
 * What is stored is a document only if decoding and re-encoding gives the same bytes (JsonOption::interpret()) and it is of this version or older; a
 * newer version is BLOCKED and anything else (damaged, over 64 KiB, two rows of the key) is CORRUPT, never used and never replaced. An empty document is
 * never stored: a change that leaves nothing removes the row. A change that would make the document larger than 64 KiB is refused (OVER_CAPACITY), never cut.
 *
 * Known limit: post meta has no unique index, so two requests that add the first row of a post at the same moment can both insert; MetaDocuments looks
 * again right after its insert and the one that sees two rows takes its own row back, so normally one document remains. A duplicate that still exists
 * is reported as damaged and never read as a document.
 */
final class PostDocuments {

	/**
	 * Creates the store.
	 *
	 * @param MetaDocuments $meta The exact-row writer of JSON documents in post meta.
	 * @param string        $key  The meta key of the document.
	 */
	public function __construct(
		private readonly MetaDocuments $meta,
		private readonly string $key,
	) {
	}

	/**
	 * The meta key of the document (the sources read exactly this key).
	 */
	public function key(): string {
		return $this->key;
	}

	/**
	 * The document of a post from the meta cache, and its state (PostDocument::ABSENT, CURRENT, BLOCKED or CORRUPT). A document that cannot be used is an
	 * empty one with the state that says why.
	 *
	 * @param int $post_id The post ID.
	 * @return array{state: string, document: PostDocument}
	 */
	public function cached( int $post_id ): array {
		$read = $this->meta->read( $post_id, $this->key );

		if ( 0 === $read['count'] ) {
			return self::decode( null );
		}

		return null === $read['value'] ? self::decode( false ) : self::decode( $read['value'] );
	}

	/**
	 * The document of a post from the database row itself, the basis of a write, with the exact stored text (null when there is no row, and when there
	 * are several: a damaged state that is never replaced).
	 *
	 * @param int $post_id The post ID.
	 * @return array{state: string, document: PostDocument, raw: string|null}
	 */
	public function fresh( int $post_id ): array {
		$rows = $post_id < 1 ? array() : Rows::meta_rows_of_object( 'post', $post_id, $this->key );

		if ( array() === $rows ) {
			return self::decode( null ) + array( 'raw' => null );
		}

		if ( count( $rows ) > 1 ) {
			return self::decode( false ) + array( 'raw' => null );
		}

		return self::decode( $rows[0]['meta_value'] ) + array( 'raw' => $rows[0]['meta_value'] );
	}

	/**
	 * Reads one stored value: null or an empty text is "no document", anything that is not a canonical document of this build is CORRUPT or BLOCKED.
	 *
	 * @param mixed $raw The stored value as the meta API or the database gave it, null when there is no row, false for a damaged state.
	 * @return array{state: string, document: PostDocument}
	 */
	public static function decode( mixed $raw ): array {
		if ( null === $raw || '' === $raw ) {
			return array(
				'state'    => PostDocument::ABSENT,
				'document' => PostDocument::empty(),
			);
		}

		if ( ! is_string( $raw ) || strlen( $raw ) > Limits::POST_DOCUMENT_BYTES ) {
			return array(
				'state'    => PostDocument::CORRUPT,
				'document' => PostDocument::empty(),
			);
		}

		$read = JsonOption::interpret( $raw );

		if ( JsonOption::PRESENT !== $read['status'] || null === $read['document'] ) {
			return array(
				'state'    => PostDocument::CORRUPT,
				'document' => PostDocument::empty(),
			);
		}

		return PostDocument::from_array( $read['document'] );
	}

	/**
	 * Changes the document of a post with a compare-and-swap. The callback receives the document that is stored now (read fresh, and only after the
	 * revision was found to be the one the caller read) and answers the new document, or null to refuse the change (the caller keeps the issues). The
	 * callback may run more than once when another writer changed the row meanwhile, so it must have no effect of its own.
	 *
	 * @param int     $post_id  The post ID.
	 * @param string  $expected The revision of the document the caller read.
	 * @param Closure $make     Makes the new document from the stored one.
	 * @return array{status: string, document: PostDocument|null, revision: string, before: PostDocument|null} The status is OK (the row was written or removed and read back), UNCHANGED, STALE (the revision is the stored one's, returned), BLOCKED, INVALID (the callback refused), OVER_CAPACITY or FAILED.
	 *
	 * @phpstan-param Closure(PostDocument): ?PostDocument $make
	 */
	public function apply( int $post_id, string $expected, Closure $make ): array {
		$seen = array(
			'stale'    => false,
			'blocked'  => false,
			'invalid'  => false,
			'over'     => false,
			'failed'   => false,
			'delete'   => false,
			'json'     => null,
			'revision' => '',
			'before'   => null,
			'after'    => null,
		);

		$change = static function ( ?string $current ) use ( &$seen, $expected, $make ): string|null|false {
			$read = self::decode( $current );

			if ( PostDocument::BLOCKED === $read['state'] || PostDocument::CORRUPT === $read['state'] ) {
				$seen['blocked'] = true;

				return false;
			}

			$before         = $read['document'];
			$seen['before'] = $before;

			if ( ! hash_equals( $before->revision(), $expected ) ) {
				$seen['stale']    = true;
				$seen['revision'] = $before->revision();

				return false;
			}

			$after = $make( $before );

			if ( null === $after ) {
				$seen['invalid'] = true;

				return false;
			}

			$seen['after'] = $after;

			if ( $after->is_empty() ) {
				$seen['delete'] = null !== $current;

				return null;
			}

			$json = JsonOption::encode( $after->to_array() );

			if ( null === $json ) {
				$seen['failed'] = true;

				return false;
			}

			if ( strlen( $json ) > Limits::POST_DOCUMENT_BYTES ) {
				$seen['over'] = true;

				return false;
			}

			$seen['json'] = $json;

			return $json;
		};

		$status = $post_id < 1 ? MetaDocuments::FAILED : $this->meta->update( $post_id, $this->key, $change );

		return $this->settled( $post_id, $expected, $status, $seen );
	}

	/**
	 * Turns what the writer said into the answer: removes the row of an emptied document, reads the row back and maps the status.
	 *
	 * @param int                  $post_id  The post ID.
	 * @param string               $expected The revision the caller read.
	 * @param string               $status   The status of MetaDocuments::update().
	 * @param array<string, mixed> $seen     What the callback noted.
	 * @return array{status: string, document: PostDocument|null, revision: string, before: PostDocument|null}
	 */
	private function settled( int $post_id, string $expected, string $status, array $seen ): array {
		$before = $seen['before'] instanceof PostDocument ? $seen['before'] : null;
		$after  = $seen['after'] instanceof PostDocument ? $seen['after'] : null;

		if ( true === $seen['blocked'] || MetaDocuments::CORRUPT === $status ) {
			return self::answer( Result::BLOCKED, null, '', $before );
		}

		if ( true === $seen['stale'] ) {
			return self::answer( Result::STALE, null, is_string( $seen['revision'] ) ? $seen['revision'] : '', $before );
		}

		if ( true === $seen['invalid'] ) {
			return self::answer( Result::INVALID, null, '', $before );
		}

		if ( true === $seen['over'] ) {
			return self::answer( Result::OVER_CAPACITY, null, '', $before );
		}

		if ( true === $seen['failed'] || MetaDocuments::FAILED === $status ) {
			return self::answer( Result::FAILED, null, '', $before );
		}

		if ( MetaDocuments::CONFLICT === $status ) {
			return self::answer( Result::STALE, null, $this->fresh( $post_id )['document']->revision(), $before );
		}

		if ( true === $seen['delete'] ) {
			return $this->removed( $post_id, $expected, $before, $after );
		}

		if ( MetaDocuments::UNCHANGED === $status ) {
			return self::answer( Result::UNCHANGED, $after, null === $after ? '' : $after->revision(), $before );
		}

		// Believe the stored bytes, not the statement that just ran.
		$stored = $this->fresh( $post_id );

		if ( MetaDocuments::WRITTEN !== $status || ! is_string( $seen['json'] ) || $stored['raw'] !== $seen['json'] ) {
			return self::answer( Result::FAILED, null, '', $before );
		}

		return self::answer( Result::OK, $after, null === $after ? '' : $after->revision(), $before );
	}

	/**
	 * Removes the row of a document that a change emptied, only while it still holds the document the caller read, and checks that no row is left.
	 *
	 * @param int               $post_id  The post ID.
	 * @param string            $expected The revision the caller read.
	 * @param PostDocument|null $before   The document that was stored.
	 * @param PostDocument|null $after    The empty document.
	 * @return array{status: string, document: PostDocument|null, revision: string, before: PostDocument|null}
	 */
	private function removed( int $post_id, string $expected, ?PostDocument $before, ?PostDocument $after ): array {
		$gone = $this->meta->delete(
			$post_id,
			$this->key,
			static fn ( string $text ): bool => hash_equals( self::decode( $text )['document']->revision(), $expected ) && PostDocument::CURRENT === self::decode( $text )['state']
		);

		if ( ! $gone || array() !== Rows::meta_rows_of_object( 'post', $post_id, $this->key ) ) {
			return self::answer( Result::STALE, null, $this->fresh( $post_id )['document']->revision(), $before );
		}

		return self::answer( Result::OK, $after, null === $after ? '' : $after->revision(), $before );
	}

	/**
	 * The answer of apply().
	 *
	 * @param string            $status   The status.
	 * @param PostDocument|null $document The document that is stored now (after OK or UNCHANGED).
	 * @param string            $revision The revision to report.
	 * @param PostDocument|null $before   The document the change was based on.
	 * @return array{status: string, document: PostDocument|null, revision: string, before: PostDocument|null}
	 */
	private static function answer( string $status, ?PostDocument $document, string $revision, ?PostDocument $before ): array {
		return array(
			'status'   => $status,
			'document' => $document,
			'revision' => $revision,
			'before'   => $before,
		);
	}
}
