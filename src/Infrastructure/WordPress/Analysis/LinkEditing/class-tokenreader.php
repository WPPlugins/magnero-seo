<?php
/**
 * The HTML tokenizer of WordPress, asked for the byte position of the token it stands on.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing;

use WP_HTML_Span;
use WP_HTML_Tag_Processor;

/**
 * Link editing reads a body with the tokenizer of WordPress itself (WP_HTML_Tag_Processor), so that what counts as a tag, a comment, a text or the content of a
 * script is what a browser makes of it, and never changes a body through that class: its own way of writing a changed attribute re-escapes the address with the
 * URL filters of the site (esc_url) and would make the preview differ from what is written. This subclass only adds the one thing the class keeps to itself: where
 * the current token starts and how long it is, in bytes of the original text. Every change is then made by the caller, byte range by byte range (Patch).
 */
final class TokenReader extends WP_HTML_Tag_Processor {

	/**
	 * The name of the bookmark that holds the position (a bookmark is the way the class remembers a span of the document).
	 */
	private const SPAN = 'span';

	/**
	 * The start and the length of the current token in bytes, null when the reader does not stand on a token.
	 *
	 * @return array{0: int, 1: int}|null
	 */
	public function current_span(): ?array {
		if ( ! $this->set_bookmark( self::SPAN ) ) {
			return null;
		}

		$span = $this->bookmarks[ self::SPAN ] ?? null;

		return $span instanceof WP_HTML_Span ? array( (int) $span->start, (int) $span->length ) : null;
	}
}
