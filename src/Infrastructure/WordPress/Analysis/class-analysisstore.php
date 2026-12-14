<?php
/**
 * The stored analysis result of posts.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis;

use MagneroSEO\Domain\Analysis\AnalysisResult;
use MagneroSEO\Domain\Analysis\Document;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;

/**
 * One analysis document per post (AnalysisResult), in post meta. A result is derived data and can always be recomputed, so a
 * damaged one is replaced; one written by a later version of the rules or of the format is not this build's to replace
 * (save() answers BLOCKED), and a post with several rows of the key is left alone (CORRUPT).
 */
final class AnalysisStore {

	public const SAVED     = 'saved';
	public const UNCHANGED = 'unchanged';
	public const BLOCKED   = 'blocked';
	public const FAILED    = 'failed';

	/**
	 * Creates the store.
	 *
	 * @param MetaDocuments $documents Meta document access.
	 * @param string        $key       Meta key of the analysis document (from StorageNames).
	 */
	public function __construct( private readonly MetaDocuments $documents, private readonly string $key ) {
	}

	/**
	 * The stored result of a post, null when there is none or it is not one this build reads.
	 *
	 * @param int $post_id Post id.
	 */
	public function get( int $post_id ): ?AnalysisResult {
		$read = $this->documents->read( $post_id, $this->key );

		return null === $read['value'] ? null : AnalysisResult::from_document( $read['value'] );
	}

	/**
	 * The state of the stored document (a Document constant); several rows count as invalid.
	 *
	 * @param int $post_id Post id.
	 */
	public function state( int $post_id ): string {
		$read = $this->documents->read( $post_id, $this->key );

		return $read['count'] > 1 ? Document::INVALID : AnalysisResult::state( $read['value'] );
	}

	/**
	 * The stored text of a post's result and its state, read by the exact, bounded read of the row (at most two rows are looked at, a text of at most MetaDocuments::MAX_ROW_BYTES
	 * is taken) without filling the meta cache of the post: for the background run and the explicit analysis of one post, where a post with a megabyte of builder meta must not be
	 * loaded to read one document. "proven" is false when the database did not answer provably; the state is then INVALID and nothing may be decided on it (not even "absent").
	 * get()/state() are the cached views for screens and lists.
	 *
	 * @param int $post_id Post id.
	 * @return array{state: string, value: string|null, proven: bool}
	 */
	public function read_exact( int $post_id ): array {
		$rows = $post_id > 0 ? MetaRepository::exact_rows( 'post', $post_id, $this->key, MetaDocuments::MAX_ROW_BYTES ) : null;

		if ( null === $rows ) {
			return array(
				'state'  => Document::INVALID,
				'value'  => null,
				'proven' => false,
			);
		}

		if ( array() === $rows ) {
			return array(
				'state'  => Document::ABSENT,
				'value'  => null,
				'proven' => true,
			);
		}

		if ( count( $rows ) > 1 || MetaRepository::ROW_TEXT !== $rows[0]['kind'] ) {
			return array(
				'state'  => Document::INVALID,
				'value'  => null,
				'proven' => true,
			);
		}

		return array(
			'state'  => AnalysisResult::state( $rows[0]['value'] ),
			'value'  => $rows[0]['value'],
			'proven' => true,
		);
	}

	/**
	 * Stores a result.
	 *
	 * @param int            $post_id Post id.
	 * @param AnalysisResult $result  The result.
	 * @return string SAVED, UNCHANGED, BLOCKED or FAILED.
	 */
	public function save( int $post_id, AnalysisResult $result ): string {
		$read = $this->read_exact( $post_id );

		if ( ! $read['proven'] ) {
			return self::FAILED;
		}

		if ( Document::NEWER === $read['state'] ) {
			return self::BLOCKED;
		}

		$document = $result->to_document();

		if ( null === $document ) {
			return self::FAILED;
		}

		// The cached view above is only an early answer: the exact stored text decides, so a cache that is behind never lets a newer document be replaced.
		$status = $this->documents->update(
			$post_id,
			$this->key,
			static fn ( ?string $current ): string|false => Document::NEWER === AnalysisResult::state( $current ) ? false : $document
		);

		return match ( $status ) {
			MetaDocuments::UNCHANGED => self::UNCHANGED,
			MetaDocuments::WRITTEN => self::SAVED,
			MetaDocuments::REFUSED => self::BLOCKED,
			default => self::FAILED,
		};
	}

	/**
	 * Removes the stored result of a post.
	 *
	 * @param int $post_id Post id.
	 */
	public function forget( int $post_id ): bool {
		return Document::NEWER !== $this->state( $post_id ) && $this->documents->delete( $post_id, $this->key, static fn ( string $current ): bool => Document::NEWER !== AnalysisResult::state( $current ) );
	}
}
