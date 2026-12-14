<?php
/**
 * The shortcode that prints a saved schema entry of a post.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Schema\Advanced;

use MagneroSEO\Domain\Schema\Advanced\Limits;
use MagneroSEO\Domain\Schema\Advanced\PostDocument;
use MagneroSEO\Infrastructure\WordPress\ObjectFacts;
use WP_Post;

/**
 * [magneroseo_schema id="e1"] prints the saved entry "e1" of the post it stands in, as the safe markup of EntryHtml. It is the real visibility of the
 * schema entries: the entry is written as structured data only when this shortcode is in the content of its post (see Visibility), and what the
 * shortcode prints is the saved entry itself, so the visible text and the structured data cannot differ.
 *
 * Rules that keep it from leaking anything: it reads the entries of the post that is being shown (get_post()), never of another post (there is no
 * attribute that names one); it prints nothing for a post that is not published or is protected by a password; it prints nothing for an entry that
 * is switched off, unknown or malformed, for a post whose stored document is newer or damaged, and for an identifier that is not of the shape of one.
 * It reads one meta row of the post (the cached one) and nothing else, and it writes nothing.
 *
 * It is registered only while the schema module is on (the module calls register()). Known limit: what a page builder, a reusable block or a theme
 * does with a shortcode that stands in its own field is not looked at here or by the visibility check.
 */
final class EntryShortcode {

	/**
	 * Creates the shortcode.
	 *
	 * @param PostDocuments $documents The storage of the schema documents of the posts.
	 */
	public function __construct( private readonly PostDocuments $documents ) {
	}

	/**
	 * Registers the shortcode. Registering it again changes nothing.
	 */
	public function register(): void {
		add_shortcode( Names::SHORTCODE, array( $this, 'render' ) );
	}

	/**
	 * The markup of the entry, or an empty string.
	 *
	 * @param mixed $atts The attributes of the shortcode: "id".
	 */
	public function render( mixed $atts = array() ): string {
		$post = get_post();

		if ( ! $post instanceof WP_Post || 'attachment' === $post->post_type || ! is_post_type_viewable( (string) $post->post_type ) || ObjectFacts::visibility( $post )['restricted'] ) {
			return '';
		}

		$attributes = shortcode_atts( array( 'id' => '' ), is_array( $atts ) ? $atts : array(), Names::SHORTCODE );
		$id         = $attributes['id'];

		if ( ! is_string( $id ) || 1 !== preg_match( Limits::ID_PATTERN, $id ) ) {
			return '';
		}

		$read = $this->documents->cached( (int) $post->ID );

		if ( PostDocument::CURRENT !== $read['state'] ) {
			return '';
		}

		$entry = $read['document']->entry( $id );

		return null === $entry || ! $entry->enabled ? '' : EntryHtml::render( $entry );
	}
}
