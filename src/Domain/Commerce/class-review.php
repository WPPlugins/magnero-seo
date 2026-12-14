<?php
/**
 * One written customer review of a product, with its rating.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Commerce;

use MagneroSEO\Domain\Text;

/**
 * One immutable written customer review: a whole-number rating 1 to 5, a plain public author name (1 to 100 characters, no "@"), a real
 * Y-m-d date and the text when it is at most 2000 characters (left out, never cut, otherwise). create() returns null for anything else,
 * so a written review always has a real rating and a real author. Pure and stateless.
 */
final class Review {

	/**
	 * Longest author name, in characters.
	 */
	public const MAX_AUTHOR = 100;

	/**
	 * Longest review text, in characters.
	 */
	public const MAX_BODY = 2000;

	/**
	 * Creates the review from values the factory already accepted.
	 *
	 * @param string $author The public name of the author.
	 * @param int    $rating The rating, 1 to 5.
	 * @param string $body   The text of the review, or an empty string.
	 * @param string $date   The date it was written, Y-m-d.
	 */
	private function __construct(
		public readonly string $author,
		public readonly int $rating,
		public readonly string $body,
		public readonly string $date,
	) {
	}

	/**
	 * The review of four values, or null when it is not a valid review.
	 *
	 * @param mixed $author The public name of the author.
	 * @param mixed $rating The rating: an integer or a text of one digit, 1 to 5.
	 * @param mixed $body   The text of the review; null or text.
	 * @param mixed $date   The date it was written, written Y-m-d.
	 */
	public static function create( mixed $author, mixed $rating, mixed $body, mixed $date ): ?self {
		$stars = self::stars( $rating );
		$name  = self::author( $author );

		if ( null === $stars || null === $name || ! is_string( $date ) || preg_match( '/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $date, $found ) !== 1 || ! checkdate( (int) $found[2], (int) $found[3], (int) $found[1] ) ) {
			return null;
		}

		return new self( $name, $stars, self::body( $body ), $date );
	}

	/**
	 * The rating: 1 to 5 as an integer or a text of one digit.
	 *
	 * @param mixed $rating Candidate, any type.
	 */
	private static function stars( mixed $rating ): ?int {
		if ( is_int( $rating ) && $rating >= 1 && $rating <= 5 ) {
			return $rating;
		}

		return is_string( $rating ) && preg_match( '/\A[1-5]\z/', $rating ) === 1 ? (int) $rating : null;
	}

	/**
	 * The author: a plain public name that is not an address.
	 *
	 * @param mixed $author Candidate, any type.
	 */
	private static function author( mixed $author ): ?string {
		if ( ! is_string( $author ) || strlen( $author ) > self::MAX_AUTHOR * 4 || ! mb_check_encoding( $author, 'UTF-8' ) ) {
			return null;
		}

		$name = Text::from_html( $author );

		if ( '' === $name || Text::from_html( $name ) !== $name || Text::length( $name ) > self::MAX_AUTHOR || str_contains( $name, '@' ) ) {
			return null;
		}

		return $name;
	}

	/**
	 * The text of the review, or an empty string when there is none or it is too long or not clean.
	 *
	 * @param mixed $body Candidate, any type.
	 */
	private static function body( mixed $body ): string {
		if ( ! is_string( $body ) || strlen( $body ) > self::MAX_BODY * 4 || ! mb_check_encoding( $body, 'UTF-8' ) ) {
			return '';
		}

		$text = Text::from_html( $body );

		return Text::length( $text ) <= self::MAX_BODY && Text::from_html( $text ) === $text ? $text : '';
	}
}
