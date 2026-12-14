<?php
/**
 * What taking one post back would do, decided without changing anything.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing;

use MagneroSEO\Domain\Analysis\LinkEditing\Code;
use MagneroSEO\Domain\Analysis\LinkEditing\Fingerprint;
use MagneroSEO\Domain\Analysis\LinkEditing\ObjectRow;
use MagneroSEO\Domain\Analysis\LinkEditing\Operation;
use MagneroSEO\Infrastructure\WordPress\Analysis\Gates;
use WP_Post;

/**
 * The one place that decides whether a post of an operation can be taken back, shared by the rollback batches (which then write) and by the dry run of a rollback (which only
 * reports), so that what the dry run promises is exactly what a batch would do: the right of the person on the post, a journal that can be read, the entry of THIS operation on
 * THIS site, a stored body that is still exactly the written one, a patch that reverts it, and a restored body that has exactly the fingerprint it had before the change. A post
 * whose entry is gone but whose body is already the one before the change is not written: it is recorded as taken back (RESTORED).
 *
 * It reads (the post with a fresh cache, the journal) and never writes. The caller runs it as the person the rollback is for.
 */
final class UndoCheck {

	public const READY    = 'ready';
	public const RESTORED = 'restored';
	public const REFUSED  = 'refused';

	/**
	 * Creates the check.
	 *
	 * @param Gates        $gates    Who may do what.
	 * @param JournalStore $journals The journals of the posts.
	 */
	public function __construct(
		private readonly Gates $gates,
		private readonly JournalStore $journals,
	) {
	}

	/**
	 * What taking the post of a row back would do.
	 *
	 * @param Operation $op  The operation.
	 * @param ObjectRow $row The row of the post.
	 * @return array{status: string, undo: string, code: string, content: string, restored: string} READY (the stored body, and the body the post is given back), RESTORED (nothing to write) or REFUSED, with the ObjectRow undo state and the Code word the row gets.
	 */
	public function assess( Operation $op, ObjectRow $row ): array {
		$post_id = $row->post;

		if ( ! $this->gates->can_work_on( $post_id ) ) {
			return $this->answer( self::REFUSED, ObjectRow::UNDO_FAILED, Code::UNDO_FORBIDDEN );
		}

		$journal = $this->journals->fresh( $post_id );

		if ( null === $journal ) {
			return $this->answer( self::REFUSED, ObjectRow::UNDO_FAILED, Code::JOURNAL_FAILED );
		}

		clean_post_cache( $post_id );

		$post = get_post( $post_id );

		if ( ! $post instanceof WP_Post ) {
			return $this->answer( self::REFUSED, ObjectRow::UNDO_FAILED, Code::NOT_FOUND );
		}

		$content = (string) $post->post_content;
		$entry   = $journal->entry( $op->id );

		if ( null === $entry ) {
			return Fingerprint::of( $content ) === $row->before ? $this->answer( self::RESTORED, ObjectRow::UNDO_DONE, '' ) : $this->answer( self::REFUSED, ObjectRow::UNDO_FAILED, Code::ENTRY_MISSING );
		}

		if ( 0 !== $entry['bl'] && get_current_blog_id() !== $entry['bl'] ) {
			return $this->answer( self::REFUSED, ObjectRow::UNDO_FAILED, Code::WRONG_SITE );
		}

		// Only a body that is still exactly the written one is taken back (the fingerprint of the whole current body, not only of the changed ranges); a later change of an
		// editor is never overwritten. The conditional statement of the writer then checks the very same bytes again at the moment of the write.
		if ( Fingerprint::of( $content ) !== $entry['a'] ) {
			return $this->answer( self::REFUSED, ObjectRow::UNDO_CONFLICT, Code::UNDO_CONFLICT );
		}

		$before = $entry['p']->revert( $content );

		if ( null === $before || Fingerprint::of( $before ) !== $entry['b'] ) {
			return $this->answer( self::REFUSED, ObjectRow::UNDO_FAILED, Code::UNDO_INVALID );
		}

		return $this->answer( self::READY, '', '', $content, $before );
	}

	/**
	 * The answer of an assessment.
	 *
	 * @param string $status   READY, RESTORED or REFUSED.
	 * @param string $undo     The undo state the row gets (empty for READY).
	 * @param string $code     The Code word the row gets (empty for none).
	 * @param string $content  The stored body (READY only).
	 * @param string $restored The body the post is given back (READY only).
	 * @return array{status: string, undo: string, code: string, content: string, restored: string}
	 */
	private function answer( string $status, string $undo, string $code, string $content = '', string $restored = '' ): array {
		return array(
			'status'   => $status,
			'undo'     => $undo,
			'code'     => $code,
			'content'  => $content,
			'restored' => $restored,
		);
	}
}
