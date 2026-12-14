<?php
/**
 * The rolling window of the news sitemap.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\SpecialSitemaps;

/**
 * The time rule of the news sitemap as pure functions of an injected clock (Unix seconds, UTC): an article is in the file while it is younger than two
 * days and not in the future, counted from the date of its FIRST publication. Nothing here reads a clock, and nothing makes up a date: a post whose
 * publication date is not a real date (the zero date of an unpublished post or of a careless import) has no date at all and is not news.
 *
 * The first publication is the GMT publication date WordPress stores with the post (post_date_gmt), as it was when the post was published. The date of
 * the last modification is never used: an old article that was edited is not new, and an article is not made newer by being saved again.
 *
 * Age-out: an article leaves the window at the second its age reaches the window length, so a copy of a file that was made at a moment can only be
 * correct until expires_at() of its oldest article. A cache has to end there, and also when anything that can change the file changes.
 */
final class NewsWindow {

	/**
	 * Whether a publication moment is inside the window at a moment: younger than the window and not later than the moment itself.
	 *
	 * @param int $published The publication moment, Unix seconds UTC.
	 * @param int $now       The moment the file is made for, Unix seconds UTC.
	 */
	public static function contains( int $published, int $now ): bool {
		return $published <= $now && $now - $published < Limits::NEWS_WINDOW_SECONDS;
	}

	/**
	 * The first moment at which an article published at a moment is no longer inside the window.
	 *
	 * @param int $published The publication moment, Unix seconds UTC.
	 */
	public static function expires_at( int $published ): int {
		return $published + Limits::NEWS_WINDOW_SECONDS;
	}

	/**
	 * The earliest age-out of a list of publication moments, null for an empty list: the moment a copy of the file stops being correct.
	 *
	 * @param array<int, int> $published The publication moments.
	 */
	public static function earliest_expiry( array $published ): ?int {
		return array() === $published ? null : self::expires_at( min( $published ) );
	}

	/**
	 * The oldest moment that can still be inside the window at a moment, as an exclusive bound: an article published at or before it is out.
	 *
	 * @param int $now The moment the file is made for, Unix seconds UTC.
	 */
	public static function floor( int $now ): int {
		return $now - Limits::NEWS_WINDOW_SECONDS;
	}

	/**
	 * Reads a stored GMT date (YYYY-MM-DD HH:MM:SS, the form of the posts table) as Unix seconds. Null for anything that is not a real date and time:
	 * the zero date, a wrong calendar day, an hour or minute out of range, a different shape.
	 *
	 * @param string $value The stored text.
	 */
	public static function parse_gmt( string $value ): ?int {
		$parts = array();

		if ( 1 !== preg_match( '/\A([0-9]{4})-([0-9]{2})-([0-9]{2}) ([0-9]{2}):([0-9]{2}):([0-9]{2})\z/', $value, $parts ) ) {
			return null;
		}

		if ( (int) $parts[1] < 1 || ! checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) || (int) $parts[4] > 23 || (int) $parts[5] > 59 || (int) $parts[6] > 59 ) {
			return null;
		}

		$at = gmmktime( (int) $parts[4], (int) $parts[5], (int) $parts[6], (int) $parts[2], (int) $parts[3], (int) $parts[1] );

		return false === $at ? null : $at;
	}

	/**
	 * Writes Unix seconds as the GMT date of the posts table (YYYY-MM-DD HH:MM:SS).
	 *
	 * @param int $at Unix seconds UTC.
	 */
	public static function format_gmt( int $at ): string {
		return gmdate( 'Y-m-d H:i:s', $at );
	}
}
