<?php
/**
 * The audit findings of posts in post meta.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis;

use MagneroSEO\Domain\Analysis\Audit\PostIssues;
use MagneroSEO\Domain\Analysis\Document;

/**
 * One PostIssues document per post: the rules it broke at the last audit. A post without findings has no row. A document of a newer
 * version is never replaced (save() answers BLOCKED); a damaged one is derived data and is replaced.
 */
final class AuditStore {

	public const SAVED   = 'saved';
	public const CLEARED = 'cleared';
	public const BLOCKED = 'blocked';
	public const FAILED  = 'failed';

	/**
	 * Creates the store.
	 *
	 * @param MetaDocuments $documents Meta document access.
	 * @param string        $key       Meta key of the audit document (from StorageNames).
	 */
	public function __construct( private readonly MetaDocuments $documents, private readonly string $key ) {
	}

	/**
	 * The stored findings of a post, null when there are none or the document is not one this build reads.
	 *
	 * @param int $post_id Post id.
	 */
	public function get( int $post_id ): ?PostIssues {
		$read = $this->documents->read( $post_id, $this->key );

		return null === $read['value'] ? null : PostIssues::from_document( $read['value'] );
	}

	/**
	 * Stores the findings of a post; no findings remove the row.
	 *
	 * @param int             $post_id Post id.
	 * @param PostIssues|null $issues  The findings, null or empty for none.
	 * @return string SAVED, CLEARED, BLOCKED or FAILED.
	 */
	public function save( int $post_id, ?PostIssues $issues ): string {
		$read = $this->documents->read( $post_id, $this->key );

		if ( Document::NEWER === PostIssues::inspect( $read['value'] ) ) {
			return self::BLOCKED;
		}

		if ( null === $issues || array() === $issues->rules ) {
			// The exact stored text decides (the read above is the cached view): a newer document is never removed.
			return $this->documents->delete( $post_id, $this->key, static fn ( string $current ): bool => Document::NEWER !== PostIssues::inspect( $current ) ) ? self::CLEARED : self::FAILED;
		}

		$text = $issues->to_document();

		if ( null === $text ) {
			return self::FAILED;
		}

		$status = $this->documents->update(
			$post_id,
			$this->key,
			static fn ( ?string $current ): string|false => Document::NEWER === PostIssues::inspect( $current ) ? false : $text
		);

		return match ( $status ) {
			MetaDocuments::WRITTEN, MetaDocuments::UNCHANGED => self::SAVED,
			MetaDocuments::REFUSED => self::BLOCKED,
			default => self::FAILED,
		};
	}
}
