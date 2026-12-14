<?php
/**
 * The evidence that the content of an entry is on the page.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Schema\Advanced;

/**
 * What the adapter can tell about the visible content of one post, so that the domain can refuse an entry whose content nobody can see. It is the only
 * door from the domain to the content of a post, and it answers three plain questions; it never gives the content itself.
 *
 *  - shortcode(): whether the content of the post itself holds the dedicated shortcode of the entry (the shortcode prints the saved entry, so the
 *    visible text and the structured data come from the same source). A shortcode inside another post, a widget, a reusable block or a page builder
 *    field is not looked at.
 *  - contains(): whether the plain text of the post (its content without the shortcodes, tags and entities, in lower case with single spaces) holds a
 *    text, after the same normalisation of the text. Text that a theme, a page builder or a dynamic field prints from somewhere else is not seen: this
 *    comparison is conservative and says nothing about it.
 *  - verifiable(): whether the comparison could be made at all (the content can be read and is not larger than Limits::VISIBLE_CONTENT_BYTES).
 */
interface VisibleEvidence {

	/**
	 * Whether the content of the post holds the shortcode of the entry.
	 *
	 * @param string $entry_id The identifier of the entry.
	 */
	public function shortcode( string $entry_id ): bool;

	/**
	 * Whether the plain text of the post holds the text.
	 *
	 * @param string $text The text of the entry.
	 */
	public function contains( string $text ): bool;

	/**
	 * Whether the comparison with the content of the post can be made.
	 */
	public function verifiable(): bool;
}
