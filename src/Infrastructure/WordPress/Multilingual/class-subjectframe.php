<?php
/**
 * The located object of one explicit page together with the language of one operation.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Multilingual;

use MagneroSEO\Domain\Multilingual\Snapshot;
use MagneroSEO\Domain\Presentation\Subject;
use WP_Post;
use WP_Post_Type;
use WP_Term;
use WP_User;

/**
 * Made once, inside one operation (one projection of one page): the stored object that the explicit page names, as it was found and judged by the gates of the page (a copy of the object, never the
 * one a hook could still hold), the Snapshot of its language when one was asked, and the scope it was made for (the Subject and whether it is a preview). The context, the SEO row, the cache key and
 * the structured data of that operation are all made from this one value, so the language that keys the cache and sets the locale can never belong to another read of the store than the page that is
 * described. Nothing is kept between operations; whoever makes a frame owns it for the operation and drops it with it.
 *
 * The snapshot is null when no language was asked: the layer was not active, or the page has no object a language is asked for (the posts index, an archive of a type, an author, a date), or the post
 * is not public (a preview of a post that is not public is described as what it is, with the locale of the site). A frame is not a permission: it asks nothing, grants nothing and proves no right to
 * edit; whoever holds one still needs the page to be judged by the gates (that is what made it) for the scope it was made for.
 */
final class SubjectFrame {

	/**
	 * Holds the values.
	 *
	 * @param WP_Post|WP_Term|WP_User|WP_Post_Type|null $located  The located object (a copy), null for a page that has none.
	 * @param Snapshot|null                             $snapshot The language of the operation, null when none was asked.
	 * @param Subject                                   $subject  The page the frame was made for.
	 * @param bool                                      $preview  Whether the frame was made for the preview mode.
	 */
	public function __construct(
		public readonly WP_Post|WP_Term|WP_User|WP_Post_Type|null $located,
		public readonly ?Snapshot $snapshot,
		public readonly Subject $subject,
		public readonly bool $preview,
	) {
	}

	/**
	 * Whether the frame was made for this page in this mode.
	 *
	 * @param Subject $subject The page.
	 * @param bool    $preview Whether the mode is the preview.
	 */
	public function is_for( Subject $subject, bool $preview ): bool {
		return $this->preview === $preview && $this->subject->key() === $subject->key();
	}
}
