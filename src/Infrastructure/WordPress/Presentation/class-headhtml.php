<?php
/**
 * Writes the head tags of a projection as escaped HTML.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Presentation;

/**
 * Turns the plain values of a projection into head tags the way the head output prints them (HeadOutput), tag by tag and attribute by attribute, and returns them as text; it echoes
 * nothing and adds no hook. Every value is escaped for the place it goes: the text of the title tag with esc_html(), the content of a meta tag with esc_attr(), and an address (the
 * canonical link, the image of a social tag) with esc_url(), which also refuses an address with a scheme that is not allowed. A tag whose value is empty after escaping is not written
 * at all, a tag the writer does not know is not written, and an attribute it does not know makes its tag vanish: a stored text can never become markup, an attribute or a second tag, and
 * there is no passthrough of any raw HTML. The structured data script is not written here (JsonLd is the only writer of it).
 */
final class HeadHtml {

	/**
	 * The attributes a tag may carry.
	 */
	private const ATTRIBUTES = array( 'name', 'property', 'content', 'rel', 'href' );

	/**
	 * The title tag, empty for an empty title.
	 *
	 * @param string $title The plain title.
	 */
	public static function title( string $title ): string {
		$escaped = esc_html( $title );

		return '' === $escaped ? '' : '<title>' . $escaped . '</title>' . "\n";
	}

	/**
	 * The robots tag, empty for no directive.
	 *
	 * @param string $content The text of the directives (RobotsTag::content()).
	 */
	public static function robots( string $content ): string {
		$escaped = esc_attr( $content );

		return '' === $escaped ? '' : '<meta name="robots" content="' . $escaped . '" />' . "\n";
	}

	/**
	 * A list of tags, one after the other.
	 *
	 * @param array<int, array{tag: string, attrs: array<string, string>, url: string|null}> $tags Tag entries from the tag builder.
	 */
	public static function tags( array $tags ): string {
		$html = '';

		foreach ( $tags as $tag ) {
			$html .= self::tag( $tag );
		}

		return $html;
	}

	/**
	 * One tag entry as HTML, escaping every value; empty when the entry is not one this writer writes.
	 *
	 * @param array{tag: string, attrs: array<string, string>, url: string|null} $tag Tag entry from the tag builder.
	 */
	private static function tag( array $tag ): string {
		if ( ! in_array( $tag['tag'], array( 'meta', 'link' ), true ) ) {
			return '';
		}

		$html = '<' . $tag['tag'];

		foreach ( $tag['attrs'] as $name => $value ) {
			if ( ! in_array( $name, self::ATTRIBUTES, true ) ) {
				return '';
			}

			$escaped = $tag['url'] === $name ? esc_url( $value ) : esc_attr( $value );

			if ( '' === $escaped ) {
				return '';
			}

			$html .= ' ' . $name . '="' . $escaped . '"';
		}

		return $html . " />\n";
	}
}
