<?php
/**
 * The language of one operation together with the stored object it was asked for.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Multilingual;

use MagneroSEO\Domain\Multilingual\Snapshot;
use WP_Post;
use WP_Term;

/**
 * A pair made once, inside one operation (one head resolution): the Snapshot of the language, and the stored post or term the provider was asked about, read once through the WordPress cache. The
 * context of the page is made from this very object, so the language that keys the cache and sets the locale can never belong to another read of the store than the page that is described (a save, or
 * a change of the identifiers of a term, between two reads cannot split them). Nothing is kept between operations: whoever makes a frame owns it for the operation and drops it with it.
 *
 * The subject is the stored WP_Post or WP_Term of the page; null when the page has no object (an archive: only the request is asked) and false when the page is not described at all (a feed, an
 * object that is gone): then the context is not made from the frame. The frame never holds a permission and asks nothing.
 */
final class QueryFrame {

	/**
	 * Holds the pair.
	 *
	 * @param Snapshot                   $snapshot The language of the operation.
	 * @param WP_Post|WP_Term|null|false $subject  The stored object the language was asked for: null for none, false for a page that is not described.
	 */
	public function __construct( public readonly Snapshot $snapshot, public readonly WP_Post|WP_Term|null|false $subject ) {
	}
}
