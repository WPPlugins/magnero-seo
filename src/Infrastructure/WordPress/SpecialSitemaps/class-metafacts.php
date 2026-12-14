<?php
/**
 * What the stored meta of one post says, for the special outputs.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\SpecialSitemaps;

use MagneroSEO\Domain\SpecialSitemaps\PostDocument;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use MagneroSEO\Infrastructure\WordPress\Sitemap\OperationGuard;
use RuntimeException;
use WP_Post;

/**
 * The few stored values a special output needs to judge one post, read once and handed on together: the stored SEO document (as get_post_meta() answers it,
 * for the shared indexing policy), whether the post has more than one row of that key, the special document of the post with its state, the stored schema
 * document (only when the video sitemap is allowed to read it) and whether that key has more than one row.
 *
 * Duplicate rows are a damaged state that the bounded meta reader of the sitemap cannot show: a single read of a key answers the FIRST row and says nothing of
 * the others (the meta API of WordPress does the same). So the sources ask Candidates::duplicated() for the whole batch and give the answer to read():
 *  - two rows of the special document key: the document is CORRUPT (unreadable, nothing is used from either row, nothing is ever rewritten);
 *  - two rows of the SEO document key: the shared indexing policy cannot be applied with certainty (one row may say "index" and the other "noindex"), so
 *    the post is left out of every special output (seo_doc_duplicate), which is the fail-closed side;
 *  - two rows of the schema document key: no video of the schema document is used for the post (schema_doc_duplicate).
 *
 * Called while a bounded scope of the sitemap is open (Reader::scan()) the reads are answered from the measured rows; called alone (the preview of one post)
 * they are the ordinary meta reads of one post. Immutable.
 */
final class MetaFacts {

	/**
	 * Creates the facts.
	 *
	 * @param mixed        $seo               The stored SEO document as get_post_meta() answers it.
	 * @param bool         $seo_duplicated    Whether the SEO document key has more than one row.
	 * @param PostDocument $document          The special document (the empty one when there is none or it cannot be used).
	 * @param string       $state             The state of that document (PostDocument::ABSENT, CURRENT, BLOCKED or CORRUPT).
	 * @param mixed        $schema_raw        The stored schema document as get_post_meta() answers it, null when it is not asked for or has more than one row.
	 * @param bool         $schema_duplicated Whether the schema document key has more than one row.
	 */
	public function __construct(
		public readonly mixed $seo,
		public readonly bool $seo_duplicated,
		public readonly PostDocument $document,
		public readonly string $state,
		public readonly mixed $schema_raw = null,
		public readonly bool $schema_duplicated = false,
	) {
	}

	/**
	 * Reads the facts of one post.
	 *
	 * @param WP_Post             $post       The post.
	 * @param string              $doc_key    The meta key of the special document.
	 * @param string|null         $schema_key The meta key of the schema document, null when it is not asked for.
	 * @param array<string, bool> $duplicated The exact meta keys of this post that have more than one row (Candidates::duplicated()).
	 * @param OperationGuard|null $guard      The proof of a routed operation, null for none: the facts are then read exactly as before. With a guard the operation is proved before the first key, around each get_post_meta() of
	 *                                        the special document, the SEO document and the schema document separately (a key that is not read is never asked) and once more before the facts are handed on; a refusal is the fixed
	 *                                        RuntimeException of the guard and no facts. What happens inside one get_post_meta() is one opaque call.
	 * @throws RuntimeException With the fixed text of the guard when a proof fails.
	 */
	public static function read( WP_Post $post, string $doc_key, ?string $schema_key, array $duplicated, ?OperationGuard $guard = null ): self {
		if ( null !== $guard ) {
			$guard->check();
		}

		$post_id = (int) $post->ID;
		$stored  = isset( $duplicated[ $doc_key ] )
			? array(
				'state'    => PostDocument::CORRUPT,
				'document' => PostDocument::empty(),
			)
			: PostDocuments::decode( self::stored( $post_id, $doc_key, $guard ) );
		$schema  = null !== $schema_key && isset( $duplicated[ $schema_key ] );
		$seo     = self::stored( $post_id, MetaRepository::KEY, $guard );
		$raw     = null === $schema_key || $schema ? null : self::stored( $post_id, $schema_key, $guard );

		if ( null !== $guard ) {
			$guard->check();
		}

		return new self(
			$seo,
			isset( $duplicated[ MetaRepository::KEY ] ),
			$stored['document'],
			$stored['state'],
			$raw,
			$schema
		);
	}

	/**
	 * One stored value of one key of the post, as get_post_meta() answers it; between the two proofs of the guard when there is one.
	 *
	 * @param int                 $post_id The post.
	 * @param string              $key     The exact meta key.
	 * @param OperationGuard|null $guard   The proof of the operation, null for none.
	 * @throws RuntimeException With the fixed text of the guard when a proof fails.
	 *
	 * @phpstan-impure
	 */
	private static function stored( int $post_id, string $key, ?OperationGuard $guard ): mixed {
		if ( null === $guard ) {
			return get_post_meta( $post_id, $key, true );
		}

		return $guard->run( static fn (): mixed => get_post_meta( $post_id, $key, true ) );
	}
}
