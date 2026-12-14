<?php
/**
 * Judges the text alternatives of an image.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\Links;

use MagneroSEO\Domain\Analysis\ContentImage;
use MagneroSEO\Domain\Analysis\Fold;
use MagneroSEO\Domain\Analysis\Tokenizer;
use MagneroSEO\Domain\Text;

/**
 * IMG-01: a read-only inventory of what is missing or weak in the alt and title attributes of an image. Nothing is
 * changed and nothing is guessed: each finding is a code with a plain meaning.
 *
 * Alt codes: alt_missing (no alt attribute: an accessibility error), alt_empty (alt="": the image says it is decorative,
 * which is fine for a decoration and wrong for a picture that carries meaning), alt_short (under 3 characters),
 * alt_filename (the alt looks like a file name or equals the file name), alt_generic ("image", "resim", "foto"...),
 * alt_long (over 125 characters) and alt_repeated (one word four times or more).
 *
 * Title codes (the title attribute is optional and often unhelpful, so these are notes, never errors): title_missing,
 * title_short, title_filename and title_same_as_alt.
 */
final class ImageAudit {

	/**
	 * Longest alt text that is still a description, in characters.
	 */
	public const ALT_MAX = 125;

	/**
	 * Alt texts that describe nothing, as written; compared in loose ASCII form.
	 */
	private const GENERIC = array( 'image', 'img', 'picture', 'pic', 'photo', 'resim', 'görsel', 'foto', 'fotoğraf', 'banner', 'untitled', 'isimsiz', 'başlıksız', 'screenshot', 'ekran görüntüsü', 'thumbnail', 'placeholder', 'graphic' );

	/**
	 * The codes of an image that count as a weak or missing alternative text (decorative empty alt and the title notes do not).
	 */
	public const ALT_PROBLEMS = array( 'alt_missing', 'alt_short', 'alt_filename', 'alt_generic', 'alt_long', 'alt_repeated' );

	/**
	 * What is missing or weak about an image.
	 *
	 * @param ContentImage $image The image.
	 * @return list<string> Codes, in a fixed order; empty when nothing is wrong.
	 */
	public static function inspect( ContentImage $image ): array {
		$codes = array();
		$base  = self::basename_key( $image->src );

		if ( null === $image->alt ) {
			$codes[] = 'alt_missing';
		} elseif ( '' === $image->alt ) {
			$codes[] = 'alt_empty';
		} else {
			$codes = array_merge( $codes, self::alt_codes( $image->alt, $base ) );
		}

		if ( null === $image->title ) {
			$codes[] = 'title_missing';
		} elseif ( '' !== $image->title ) {
			if ( Text::length( $image->title ) < 3 ) {
				$codes[] = 'title_short';
			}

			if ( self::looks_like_filename( $image->title, $base ) ) {
				$codes[] = 'title_filename';
			}

			if ( null !== $image->alt && '' !== $image->alt && Fold::ascii( $image->alt ) === Fold::ascii( $image->title ) ) {
				$codes[] = 'title_same_as_alt';
			}
		}

		return $codes;
	}

	/**
	 * Whether a code is a weak or missing alt (as opposed to a decorative empty alt or a note about the title).
	 *
	 * @param string $code Code from inspect().
	 */
	public static function is_alt_problem( string $code ): bool {
		return in_array( $code, self::ALT_PROBLEMS, true );
	}

	/**
	 * The codes of a written, non-empty alt text.
	 *
	 * @param string $alt  The alt text.
	 * @param string $base The loose key of the file name of the image, without its extension.
	 * @return list<string>
	 */
	private static function alt_codes( string $alt, string $base ): array {
		$codes = array();

		if ( Text::length( $alt ) < 3 ) {
			$codes[] = 'alt_short';
		}

		if ( self::looks_like_filename( $alt, $base ) ) {
			$codes[] = 'alt_filename';
		}

		if ( in_array( implode( ' ', Tokenizer::loose( $alt ) ), array_map( array( Fold::class, 'ascii' ), self::GENERIC ), true ) ) {
			$codes[] = 'alt_generic';
		}

		if ( Text::length( $alt ) > self::ALT_MAX ) {
			$codes[] = 'alt_long';
		}

		$counts = array_count_values( array_filter( Tokenizer::loose( $alt ), static fn ( string $word ): bool => mb_strlen( $word, 'UTF-8' ) >= 3 ) );

		if ( array() !== $counts && max( $counts ) >= 4 ) {
			$codes[] = 'alt_repeated';
		}

		return $codes;
	}

	/**
	 * Whether a text looks like a file name: it ends in an image extension, it is the file name of this image, or it is
	 * one run of letters, digits, underscores and hyphens with a number of three digits or more in it (IMG_1234, DSC0001).
	 *
	 * @param string $text Alt or title text.
	 * @param string $base The loose key of the file name of the image, without its extension.
	 */
	private static function looks_like_filename( string $text, string $base ): bool {
		$text = Text::squash( $text );

		if ( 1 === preg_match( '/\.(?:jpe?g|png|gif|webp|avif|svg|bmp|tiff?)$/i', $text ) ) {
			return true;
		}

		if ( '' !== $base && Fold::ascii( str_replace( array( '-', '_' ), ' ', $text ) ) === $base ) {
			return true;
		}

		return 1 === preg_match( '/^[\p{L}\p{N}_\-]+$/u', $text ) && 1 === preg_match( '/[0-9]{3,}/', $text ) && 1 === preg_match( '/[_\-]|^[A-Za-z]+[0-9]+$/', $text );
	}

	/**
	 * The loose key of the file name of an image address, without directory, query and extension.
	 *
	 * @param string $src Image address.
	 */
	private static function basename_key( string $src ): string {
		$path = (string) preg_replace( '/[?#].*$/s', '', $src );
		$name = rawurldecode( (string) substr( $path, (int) strrpos( '/' . $path, '/' ) ) );
		$name = (string) preg_replace( '/\.[A-Za-z0-9]{2,5}$/', '', $name );
		$name = (string) preg_replace( '/-[0-9]+x[0-9]+$/', '', $name );

		return Fold::ascii( str_replace( array( '-', '_' ), ' ', $name ) );
	}
}
