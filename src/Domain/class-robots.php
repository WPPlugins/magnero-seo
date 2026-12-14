<?php
/**
 * Robots directive helpers.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain;

use MagneroSEO\Domain\Technical\Directives;

/**
 * Robots directive helpers working on the associative array WordPress passes through the "wp_robots"
 * filter (directive => true | string value).
 */
final class Robots {

	/**
	 * Adds Magnero SEO's restrictions on top of the directives WordPress and other code already set.
	 * Existing directives are kept; the only ones removed are the permissive "index" / "follow" keywords
	 * that would contradict a "noindex" / "nofollow" being added (core adds "follow" next to "noindex").
	 *
	 * @param array<string, mixed> $base     Directives WordPress or other code already set.
	 * @param bool                 $noindex  Whether to add noindex.
	 * @param bool                 $nofollow Whether to add nofollow.
	 * @return array<string, mixed>
	 */
	public static function merge( array $base, bool $noindex, bool $nofollow ): array {
		$merged = $base;

		if ( $noindex ) {
			unset( $merged['index'] );
			$merged['noindex'] = true;
		}

		if ( $nofollow ) {
			unset( $merged['follow'] );
			$merged['nofollow'] = true;
		}

		return $merged;
	}

	/**
	 * Adds the typed advanced directives (nosnippet, noimageindex, notranslate, noarchive, max-snippet, max-video-preview, max-image-preview, unavailable_after)
	 * on top of the directives WordPress and other code already set, with the RESTRICTIVE union of both: what another source has restricted stays restricted, and what
	 * is chosen here can only restrict further.
	 *
	 *  - a switch that is true is added; a switch that is false or not chosen adds nothing and removes nothing (a directive set by another source stays);
	 *  - nosnippet wins over the two limits that only mean something without it: when it is in effect (set here or already there) neither max-snippet nor
	 *    max-video-preview is added, and one that is already there is left as it is;
	 *  - max-snippet and max-video-preview take the smaller of the two numbers, -1 counting as "no limit" (the largest of all); with no number already there the number chosen
	 *    here is added, even -1, because that is an explicit "no limit" the owner asked for;
	 *  - max-image-preview takes the more restrictive word, none before standard before large;
	 *  - unavailable_after takes the earlier moment when the one that is already there reads as an exact date and time with its zone (the form this plugin writes); a
	 *    value that does not read that way is another source's and is left as it is, the choice made here is then not added (two values cannot stand in one tag);
	 *  - every directive this method does not know is returned untouched, noindex, nofollow and the permissive "index" and "follow" included, and nothing is removed.
	 *
	 * The numbers are written as text ("160", "-1"): the single wp_robots tag of WordPress writes a text value after the name and a true value alone.
	 *
	 * @param array<string, mixed> $base       Directives WordPress or other code already set.
	 * @param Directives           $directives The directives chosen here (the object over the site).
	 * @return array<string, mixed>
	 */
	public static function merge_directives( array $base, Directives $directives ): array {
		$merged = $base;

		foreach ( Directives::FLAGS as $name ) {
			if ( true === $directives->flag( $name ) && ! self::enabled( $merged, $name ) ) {
				$merged[ $name ] = true;
			}
		}

		if ( ! self::enabled( $merged, 'nosnippet' ) ) {
			if ( null !== $directives->max_snippet ) {
				$merged = self::with_limit( $merged, 'max-snippet', $directives->max_snippet );
			}

			if ( null !== $directives->max_video_preview ) {
				$merged = self::with_limit( $merged, 'max-video-preview', $directives->max_video_preview );
			}
		}

		if ( null !== $directives->max_image_preview ) {
			$merged = self::with_image_preview( $merged, $directives->max_image_preview );
		}

		if ( null !== $directives->unavailable_after ) {
			$merged = self::with_unavailable_after( $merged, $directives->unavailable_after );
		}

		return $merged;
	}

	/**
	 * Whether the directives forbid indexing (noindex or none).
	 *
	 * @param array<string, mixed> $robots Directive map as passed through the wp_robots filter.
	 */
	public static function is_noindex( array $robots ): bool {
		return self::enabled( $robots, 'noindex' ) || self::enabled( $robots, 'none' );
	}

	/**
	 * Whether the directives forbid following links (nofollow or none).
	 *
	 * @param array<string, mixed> $robots Directive map as passed through the wp_robots filter.
	 */
	public static function is_nofollow( array $robots ): bool {
		return self::enabled( $robots, 'nofollow' ) || self::enabled( $robots, 'none' );
	}

	/**
	 * Puts a limit (max-snippet or max-video-preview) into the directives with the smaller of the number that is already there and the one chosen, -1 being no limit. A
	 * value that is already there and is not exactly a number is another source's and is left as it is.
	 *
	 * @param array<string, mixed> $robots Directive map.
	 * @param string               $name   max-snippet or max-video-preview.
	 * @param int                  $limit  The number chosen: -1 or a whole number.
	 * @return array<string, mixed>
	 */
	private static function with_limit( array $robots, string $name, int $limit ): array {
		if ( ! array_key_exists( $name, $robots ) || null === $robots[ $name ] || false === $robots[ $name ] || '' === $robots[ $name ] ) {
			$robots[ $name ] = (string) $limit;

			return $robots;
		}

		$there = Directives::number( $robots[ $name ] );

		if ( null === $there ) {
			return $robots;
		}

		$tighter = -1 === $there ? $limit : ( -1 === $limit ? $there : min( $there, $limit ) );

		$robots[ $name ] = (string) $tighter;

		return $robots;
	}

	/**
	 * Puts the largest image preview into the directives with the more restrictive of the word that is already there and the one chosen (none, standard, large). A value that
	 * is already there and is not one of the three words is another source's and is left as it is.
	 *
	 * @param array<string, mixed> $robots  Directive map.
	 * @param string               $preview The word chosen.
	 * @return array<string, mixed>
	 */
	private static function with_image_preview( array $robots, string $preview ): array {
		$name = 'max-image-preview';

		if ( ! array_key_exists( $name, $robots ) || null === $robots[ $name ] || false === $robots[ $name ] || '' === $robots[ $name ] ) {
			$robots[ $name ] = $preview;

			return $robots;
		}

		$there = Directives::preview( $robots[ $name ] );

		if ( null === $there ) {
			return $robots;
		}

		$rank = array_flip( Directives::IMAGE_PREVIEWS );

		$robots[ $name ] = $rank[ $preview ] < $rank[ $there ] ? $preview : $there;

		return $robots;
	}

	/**
	 * Puts the moment after which a page should not be shown into the directives: the earlier of the one that is already there and the one chosen, when the one that is
	 * already there is an exact date and time with its zone; any other value is another source's and stays, and then nothing is added.
	 *
	 * @param array<string, mixed> $robots Directive map.
	 * @param int                  $when   The moment chosen, Unix seconds.
	 * @return array<string, mixed>
	 */
	private static function with_unavailable_after( array $robots, int $when ): array {
		$name = 'unavailable_after';

		if ( ! array_key_exists( $name, $robots ) || null === $robots[ $name ] || false === $robots[ $name ] || '' === $robots[ $name ] ) {
			$robots[ $name ] = Directives::format_moment( $when );

			return $robots;
		}

		$there = Directives::moment( $robots[ $name ] );

		if ( null === $there ) {
			return $robots;
		}

		$robots[ $name ] = Directives::format_moment( min( $there, $when ) );

		return $robots;
	}

	/**
	 * Whether one directive is set to a non-empty value.
	 *
	 * @param array<string, mixed> $robots    Directive map as passed through the wp_robots filter.
	 * @param string               $directive Directive name.
	 */
	private static function enabled( array $robots, string $directive ): bool {
		if ( ! array_key_exists( $directive, $robots ) ) {
			return false;
		}

		$value = $robots[ $directive ];

		return is_string( $value ) ? '' !== $value : (bool) $value;
	}
}
