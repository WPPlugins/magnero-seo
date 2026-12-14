<?php
/**
 * The link documents of posts in post meta.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis;

use MagneroSEO\Domain\Analysis\Document;
use MagneroSEO\Domain\Analysis\Links\LinksDocument;
use MagneroSEO\Domain\Analysis\Links\LinkStore;

/**
 * LinkStore on post meta. Reads come from the meta cache; every change is a compare-and-swap on the exact stored row (see
 * MetaDocuments::update()). A document of a newer version is never changed (BLOCKED), and neither is a damaged one (DAMAGED): text this
 * build does not read, or more than one row of the key. Such a row is not "none", because the link graph keeps its fences (the claim of a scan
 * that is still running, the journal of the entries it may have left behind) in these documents; replacing a document that could not be read
 * would hand the next writer a record that starts from nothing, and a writer that stalled could then pass checks that it must fail. The
 * damaged bytes stay exactly as they are until somebody who can judge them removes or restores them.
 */
final class WpLinkStore implements LinkStore {

	/**
	 * Creates the store.
	 *
	 * @param MetaDocuments $documents Meta document access.
	 * @param string        $key       Meta key of the link document (from StorageNames).
	 */
	public function __construct( private readonly MetaDocuments $documents, private readonly string $key ) {
	}

	/**
	 * The stored document of a post.
	 *
	 * @param int $post_id Post id.
	 */
	public function get( int $post_id ): ?LinksDocument {
		$read = $this->documents->read( $post_id, $this->key );

		return null === $read['value'] ? null : LinksDocument::from_document( $read['value'] );
	}

	/**
	 * What is stored for a post, as the meta cache says.
	 *
	 * @param int $post_id Post id.
	 * @return string A Document constant: ABSENT, CURRENT, NEWER or INVALID.
	 */
	public function state( int $post_id ): string {
		$read = $this->documents->read( $post_id, $this->key );

		if ( $read['count'] > 1 ) {
			return Document::INVALID;
		}

		if ( 0 === $read['count'] ) {
			return Document::ABSENT;
		}

		return null === $read['value'] ? Document::INVALID : LinksDocument::state( $read['value'] );
	}

	/**
	 * Changes the document of a post.
	 *
	 * @param int      $post_id Post id.
	 * @param callable $change  Receives ?LinksDocument, returns ?LinksDocument.
	 * @return string UPDATED, UNCHANGED, BLOCKED, DAMAGED or FAILED.
	 */
	public function update( int $post_id, callable $change ): string {
		$unencodable = false;
		$damaged     = false;

		$status = $this->documents->update(
			$post_id,
			$this->key,
			static function ( ?string $raw ) use ( $change, &$unencodable, &$damaged ): string|false|null {
				$damaged = false;

				if ( null !== $raw ) {
					$state = LinksDocument::state( $raw );

					// A later version's document, and one that is not exactly what this class writes, are both left as they are; only the second is damage.
					if ( Document::NEWER === $state ) {
						return false;
					}

					if ( Document::INVALID === $state ) {
						$damaged = true;

						return false;
					}
				}

				$next = $change( null === $raw ? null : LinksDocument::from_document( $raw ) );

				if ( null === $next ) {
					return null;
				}

				$text = $next->to_document();

				$unencodable = null === $text;

				return $text;
			}
		);

		if ( $unencodable ) {
			return self::FAILED;
		}

		if ( MetaDocuments::CORRUPT === $status || ( $damaged && MetaDocuments::REFUSED === $status ) ) {
			return self::DAMAGED;
		}

		return match ( $status ) {
			MetaDocuments::WRITTEN => self::UPDATED,
			MetaDocuments::UNCHANGED => self::UNCHANGED,
			MetaDocuments::REFUSED => self::BLOCKED,
			default => self::FAILED,
		};
	}
}
