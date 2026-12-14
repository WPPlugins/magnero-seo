<?php
/**
 * The templates of the text that an image is given when its owner left it out.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Technical;

use MagneroSEO\Domain\Text;

/**
 * The text of the "alt" and "title" attributes that the technical module may give an image on the page, when the owner switched it on and the image has none. Two
 * placeholders exist and nothing else: {title} (the title of the attachment) and {filename} (the name of the file of the attachment, without its directory and its
 * extension, hyphens and underscores read as spaces). The result is plain text of at most ALT_CHARS (TITLE_CHARS) characters; it is escaped where it is written into the page
 * and it is never stored anywhere.
 *
 * What counts as "the image has none" is decided here, by the three functions below, from facts that were observed and not from a guess:
 *
 *  - the alt text that was STORED for the attachment: when a row of the alt text exists (even an empty one, which is the owner's explicit "decorative image") the
 *    owner decided and nothing is filled; only an attachment with no row at all is a candidate. An alt text that is empty in the attributes of a call is no proof that
 *    there is no row (the attributes are empty for both), so the row is always asked;
 *  - the attributes of a call: an empty alt in the MERGED attributes is not proof that the caller said nothing (a caller's own empty alt for a decorative image looks the same), so
 *    it is kept; only a call whose original attributes are known (the featured image) and hold no alt, or attributes that hold no alt key at all, are proof that the alt is missing;
 *  - an attribute that is in the markup: an "alt" attribute that is present, whatever its value (the empty one is the explicit "decorative image" of the author), is never
 *    changed; only a missing attribute is a candidate;
 *  - a "title" attribute that is present, empty or not, is never changed; only a missing one is a candidate.
 *
 * An image whose attachment cannot be found, or that is not an image, is not a candidate at all (an unknown source is never guessed). Pure.
 */
final class MediaText {

	/**
	 * The placeholders.
	 */
	public const TOKENS = array( 'title', 'filename' );

	/**
	 * The template that is used when none is given: the title of the attachment.
	 */
	public const DEFAULT_TEMPLATE = '{title}';

	/**
	 * Why a template is refused, as a fixed word, or null when it is acceptable: it is not empty, it is not longer than MEDIA_TEMPLATE_CHARS characters, it is valid UTF-8
	 * without control characters, its braces are well formed, it uses only the two placeholders and it uses at least one (a text that is the same for every image is no text
	 * of the image).
	 *
	 * @param string $template The template.
	 */
	public static function issue( string $template ): ?string {
		if ( '' === $template ) {
			return 'empty';
		}

		if ( ! mb_check_encoding( $template, 'UTF-8' ) ) {
			return 'invalid_utf8';
		}

		if ( 1 === preg_match( '/[\x00-\x1F\x7F]/', $template ) ) {
			return 'control_characters';
		}

		if ( Text::length( $template ) > Limits::MEDIA_TEMPLATE_CHARS ) {
			return 'too_long';
		}

		if ( array() !== Placeholders::unknown( $template, self::TOKENS ) ) {
			return 'unknown_token';
		}

		return array() === Placeholders::scan( $template )['names'] ? 'no_token' : null;
	}

	/**
	 * The text for one image from a template: the placeholders filled, the result plain text of at most $max characters. Empty when the template gives nothing (the title and the
	 * file name are both empty, for one), and an empty text is never written.
	 *
	 * @param string $template The template (accepted by issue()).
	 * @param string $title    The title of the attachment as plain text.
	 * @param string $filename The name of the file of the attachment as plain text (see filename_text()).
	 * @param int    $max      The most characters.
	 */
	public static function render( string $template, string $title, string $filename, int $max ): string {
		$text = Text::plain(
			Placeholders::fill(
				$template,
				array(
					'title'    => $title,
					'filename' => $filename,
				)
			)
		);

		if ( Text::length( $text ) > $max ) {
			$text = rtrim( mb_substr( $text, 0, $max, 'UTF-8' ) );
		}

		return $text;
	}

	/**
	 * The name of a file as words: the last part of the path, without the extension, with hyphens and underscores read as spaces. A directory is never part of it.
	 *
	 * @param string $file The stored path or name of the file.
	 */
	public static function filename_text( string $file ): string {
		$name = substr( $file, (int) strrpos( '/' . str_replace( '\\', '/', $file ), '/' ) );
		$dot  = strrpos( $name, '.' );

		if ( false !== $dot && $dot > 0 ) {
			$name = substr( $name, 0, $dot );
		}

		return Text::plain( str_replace( array( '-', '_' ), ' ', $name ) );
	}

	/**
	 * Whether the alt text of an image that is built from the MERGED attributes of a call (the filter "wp_get_attachment_image_attributes") may be given by the template: the owner
	 * switched it on, the attachment has NO stored alt text row at all, and the attributes hold NO alt key at all. An alt that is there and empty is NOT proof that nothing was said:
	 * WordPress puts an empty alt there itself when no text is stored, and a caller that passes its own empty alt for a decorative image gives exactly the same attributes, so the filter
	 * can not tell the two apart and the empty alt is kept (see fills_alt_of_thumbnail() for the call that can be told apart).
	 *
	 * @param bool $enabled           Whether the owner switched the alt text on.
	 * @param bool $has_stored_alt    Whether a row of the alt text exists for the attachment (even an empty one).
	 * @param bool $attribute_present Whether the attributes hold an alt key at all.
	 */
	public static function fills_alt_of_attributes( bool $enabled, bool $has_stored_alt, bool $attribute_present ): bool {
		return $enabled && ! $has_stored_alt && ! $attribute_present;
	}

	/**
	 * Whether the alt text of the featured image of a post (the filter "post_thumbnail_html", which carries the ORIGINAL attributes the caller passed, unlike the filter of the merged
	 * attributes) may be given by the template: the owner switched it on, the attachment has no stored alt text row at all, the caller passed NO alt of its own (so an empty alt in
	 * the markup is WordPress's own, from the missing row) and the markup holds an empty alt or none. A caller that passed an alt, empty or not, is the author's own decision and is kept.
	 *
	 * @param bool  $enabled         Whether the owner switched the alt text on.
	 * @param bool  $has_stored_alt  Whether a row of the alt text exists for the attachment (even an empty one).
	 * @param bool  $caller_gave_alt Whether the original attributes of the call hold an alt key.
	 * @param mixed $markup          The alt attribute of the tag that was made: null when there is none, true for an attribute without a value, else its text.
	 */
	public static function fills_alt_of_thumbnail( bool $enabled, bool $has_stored_alt, bool $caller_gave_alt, mixed $markup ): bool {
		return $enabled && ! $has_stored_alt && ! $caller_gave_alt && ( null === $markup || '' === $markup );
	}

	/**
	 * Whether the alt text of an image that stands in markup may be given by the template: the owner switched it on, the attachment has no stored alt text row at all and the
	 * image has NO alt attribute (an attribute that is there, empty or not, is the author's own decision).
	 *
	 * @param bool  $enabled        Whether the owner switched the alt text on.
	 * @param bool  $has_stored_alt Whether a row of the alt text exists for the attachment (even an empty one).
	 * @param mixed $attribute      The alt attribute of the tag: null when the tag has none, true for an attribute without a value, else its text.
	 */
	public static function fills_alt_of_markup( bool $enabled, bool $has_stored_alt, mixed $attribute ): bool {
		return $enabled && ! $has_stored_alt && null === $attribute;
	}

	/**
	 * Whether the title of an image may be given by the template: the owner switched it on and the image has NO title attribute (one that is there, empty or not, is never
	 * changed).
	 *
	 * @param bool  $enabled   Whether the owner switched the title on.
	 * @param mixed $attribute The title attribute: null when there is none, else its value.
	 */
	public static function fills_title( bool $enabled, mixed $attribute ): bool {
		return $enabled && null === $attribute;
	}
}
