<?php
/**
 * Publication and modification dates of an article, from the UTC columns WordPress stores.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Schema;

/**
 * Turns the two stored UTC datetimes of a post ("post_date_gmt" and "post_modified_gmt") into the two schema dates of an
 * article, or into nothing.
 *
 * What it is: a pure, stateless function of the two values it is given. It reads no clock, setting, request, environment,
 * PHP default timezone or global, parses nothing with a date parser, computes no Unix timestamp and calls no method of what
 * it receives. Nothing is repaired: no trimming, no fraction or offset, no number or other type turned into text, no zero
 * date turned into "now", no local column used instead of a missing or invalid GMT one, no modification clamped up to the
 * publication.
 *
 * The contract is narrow on purpose: both inputs are the stored UTC form, exactly 19 ASCII bytes "YYYY-MM-DD HH:MM:SS".
 * The only conversion is to replace the one space by "T" and to add "Z"; Timestamp::accept() then proves that the date is a
 * real day of the Gregorian calendar (year 0001 to 9999, so a date before 1970 and the epoch itself are fine) and the clock
 * is real. What comes back is the stored UTC time spelled with a "Z", nothing else.
 *
 * The rules of the pair:
 *  - A missing, zero ("0000-00-00 00:00:00") or invalid publication gives no dates at all: a modification without a
 *    publication is not described.
 *  - A valid publication is kept. An invalid or zero modification, and a modification that is chronologically before the
 *    publication, is left out (null) and never repaired. A modification equal to the publication is valid.
 *  - Both values have the same canonical shape once validated, so comparing the two strings byte by byte is a comparison in
 *    time (every field has a fixed width and the same "Z"); no parsing is needed for the order.
 *
 * Limits, not hidden: a valid date in the future is not judged here and is passed on; no current time rule is invented, and
 * whether a scheduled or wrongly dated post should appear is the decision of the caller. The values are what was stored: the
 * time of the first publication of the post and of its last save. A last save is not a promise that the content changed in a
 * way a reader would call significant, and the stored GMT column of a post that was imported or edited through the database
 * is only as true as whoever wrote it.
 */
final class ArticleDates {

	/**
	 * The exact length of a stored datetime in bytes.
	 */
	private const STORED_BYTES = 19;

	/**
	 * The shape of a stored datetime, before Timestamp::accept() judges the calendar and the clock. "\z" ends the value, so a
	 * trailing newline does not match.
	 */
	private const PATTERN = '/\A[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\z/';

	/**
	 * The two dates of an article.
	 *
	 * @param mixed $published_gmt The stored "post_date_gmt", any type.
	 * @param mixed $modified_gmt  The stored "post_modified_gmt", any type.
	 * @return array{published: string|null, modified: string|null} The dates in UTC as "YYYY-MM-DDTHH:MM:SSZ", null for each one that is absent or refused; both are null when the publication is.
	 */
	public static function from_stored( mixed $published_gmt, mixed $modified_gmt ): array {
		$published = self::convert( $published_gmt );

		if ( null === $published ) {
			return array(
				'published' => null,
				'modified'  => null,
			);
		}

		$modified = self::convert( $modified_gmt );

		return array(
			'published' => $published,
			'modified'  => null !== $modified && strcmp( $modified, $published ) >= 0 ? $modified : null,
		);
	}

	/**
	 * One stored datetime as a schema timestamp in UTC.
	 *
	 * @param mixed $stored The stored value, any type.
	 * @return string|null The timestamp, null for anything that is not exactly 19 ASCII bytes of a real date and time.
	 */
	private static function convert( mixed $stored ): ?string {
		if ( ! is_string( $stored ) || self::STORED_BYTES !== strlen( $stored ) || 1 !== preg_match( self::PATTERN, $stored ) ) {
			return null;
		}

		return Timestamp::accept( substr( $stored, 0, 10 ) . 'T' . substr( $stored, 11 ) . 'Z' );
	}
}
