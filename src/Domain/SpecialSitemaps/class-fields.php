<?php
/**
 * The strict value rules of the special sitemap fields.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\SpecialSitemaps;

use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\Schema\Timestamp;
use MagneroSEO\Domain\Sitemap\XmlWriter;
use MagneroSEO\Domain\Text;
use MagneroSEO\Domain\Url;

/**
 * One checker for every kind of value a news, video or podcast field can hold. A value is accepted exactly or refused with one fixed code; nothing is
 * repaired, guessed, converted to another form or cut to fit, and a value of another type is never turned into the right one ("12" is not 12, 1 is not
 * true). Pure and stateless: no clock, no setting, no global, no WordPress call.
 *
 * Every reader takes the raw value, the path of the field for an issue and a list of issues that it appends to, and answers the accepted value or
 * null. Null in, null out: a field that is not given is not an error here (a required one is the business of the caller, or of the "required" flag of
 * the readers that have it). An issue carries a fixed code and a fixed sentence and never the value.
 *
 * Kinds: text (a plain string that is already normal: valid UTF-8, characters XML 1.0 allows, no control characters or line breaks, no leading,
 * trailing or doubled spaces, no tag, at most "max" characters); url (Url::sanitize() exactly, and for a public one PublicUrl as well); flag (a real
 * boolean); whole (a real integer in a range); date (YYYY-MM-DD, or the strict date, time and zone of the schema Timestamp); choice (exactly one of a
 * list); languages (the ISO 639 code of a news publication, or the language tag of a feed); the list of post types.
 */
final class Fields {

	public const REQUIRED         = 'required';
	public const INVALID_TYPE     = 'invalid_type';
	public const INVALID_TEXT     = 'invalid_text';
	public const TOO_LONG         = 'too_long';
	public const INVALID_URL      = 'invalid_url';
	public const URL_NOT_PUBLIC   = 'url_not_public';
	public const INVALID_DATE     = 'invalid_date';
	public const INVALID_CHOICE   = 'invalid_choice';
	public const INVALID_LANGUAGE = 'invalid_language';
	public const INVALID_VALUE    = 'invalid_value';
	public const OUT_OF_RANGE     = 'out_of_range';
	public const UNKNOWN_FIELD    = 'unknown_field';
	public const TOO_MANY         = 'too_many';
	public const DUPLICATE        = 'duplicate';
	public const SAME_AS_PAGE     = 'same_as_page';
	public const NEEDS_MEDIA      = 'needs_media';
	public const IMMUTABLE        = 'immutable';
	public const NOT_ON_SITE      = 'not_on_site';
	public const NOT_AVAILABLE    = 'not_available';

	/**
	 * The fixed sentence of each code.
	 */
	private const MESSAGES = array(
		self::REQUIRED         => 'The field is required.',
		self::INVALID_TYPE     => 'The value is not of the type the field takes.',
		self::INVALID_TEXT     => 'The text must be plain: valid characters only, no line breaks, no tags, no leading, trailing or doubled spaces.',
		self::TOO_LONG         => 'The value is longer than the field allows.',
		self::INVALID_URL      => 'The value must be an absolute http or https address without credentials, spaces or control characters.',
		self::URL_NOT_PUBLIC   => 'The address is not a public one: a private, local or numeric host, or a port that is not valid.',
		self::INVALID_DATE     => 'The value must be a date (YYYY-MM-DD) or a date with time and zone (YYYY-MM-DDThh:mm:ss+00:00).',
		self::INVALID_CHOICE   => 'The value is not one of the choices of the field.',
		self::INVALID_LANGUAGE => 'The value is not a language code of the form the output takes.',
		self::INVALID_VALUE    => 'The value is not valid for the field.',
		self::OUT_OF_RANGE     => 'The number is outside the range of the field.',
		self::UNKNOWN_FIELD    => 'The field is not known.',
		self::TOO_MANY         => 'There are more items than the field allows.',
		self::DUPLICATE        => 'The value appears more than once.',
		self::SAME_AS_PAGE     => 'The address of the media or the player must not be the address of the page itself.',
		self::NEEDS_MEDIA      => 'A video needs the address of its file or the address of its player.',
		self::IMMUTABLE        => 'The value cannot be changed once it was made.',
		self::NOT_ON_SITE      => 'The address must be on this site.',
		self::NOT_AVAILABLE    => 'The value names something this site does not have or may not use.',
	);

	/**
	 * The language tags of the formats other than the plain ISO code of the news sitemap.
	 */
	private const NEWS_SPECIAL_LANGUAGES = array( 'zh-cn', 'zh-tw' );

	/**
	 * The media types an enclosure of the feed may have.
	 */
	public const ENCLOSURE_TYPES = array( 'audio/mpeg', 'audio/mp4', 'audio/x-m4a', 'audio/aac', 'audio/ogg', 'audio/opus', 'audio/wav', 'audio/x-wav', 'audio/flac', 'video/mp4', 'video/x-m4v', 'video/quicktime' );

	/**
	 * An issue with the fixed sentence of its code.
	 *
	 * @param string $path The path of the field.
	 * @param string $code One of the codes of this class.
	 */
	public static function issue( string $path, string $code ): Issue {
		return new Issue( $path, $code, self::MESSAGES[ $code ] ?? self::MESSAGES[ self::INVALID_VALUE ] );
	}

	/**
	 * Appends an issue for every key of a list that is not among the allowed ones.
	 *
	 * @param array<array-key, mixed> $raw     The input object.
	 * @param string[]                $allowed The allowed keys.
	 * @param string                  $path    The path of the object, empty for the top.
	 * @param array<int, Issue>       $issues  The issues so far; this call appends to it.
	 */
	public static function only_keys( array $raw, array $allowed, string $path, array &$issues ): void {
		foreach ( array_keys( $raw ) as $key ) {
			if ( ! is_string( $key ) || ! in_array( $key, $allowed, true ) ) {
				// A key nobody listed is named only after it was reduced to plain characters and shortened, so an issue never carries what was typed.
				$name     = is_string( $key ) ? substr( (string) preg_replace( '/[^a-z0-9_]/', '', strtolower( $key ) ), 0, 32 ) : '';
				$issues[] = self::issue( self::join( $path, '' === $name ? '?' : $name ), self::UNKNOWN_FIELD );
			}
		}
	}

	/**
	 * A plain text.
	 *
	 * @param mixed             $raw      The candidate.
	 * @param string            $path     The path of the field.
	 * @param int               $max      The most characters.
	 * @param bool              $required Whether an absent or empty value is an issue.
	 * @param array<int, Issue> $issues   The issues so far; this call appends to it.
	 */
	public static function text( mixed $raw, string $path, int $max, bool $required, array &$issues ): ?string {
		if ( null === $raw || '' === $raw ) {
			if ( $required ) {
				$issues[] = self::issue( $path, self::REQUIRED );
			}

			return null;
		}

		if ( ! is_string( $raw ) ) {
			$issues[] = self::issue( $path, self::INVALID_TYPE );

			return null;
		}

		if ( ! self::is_plain( $raw ) ) {
			$issues[] = self::issue( $path, self::INVALID_TEXT );

			return null;
		}

		if ( mb_strlen( $raw, 'UTF-8' ) > $max ) {
			$issues[] = self::issue( $path, self::TOO_LONG );

			return null;
		}

		return $raw;
	}

	/**
	 * Whether a text is plain in the sense of text(): the text itself, nothing about its length.
	 *
	 * @param string $value The candidate.
	 */
	public static function is_plain( string $value ): bool {
		return XmlWriter::is_xml_text( $value ) && Text::squash( $value ) === $value && 1 !== preg_match( '/<[A-Za-z\/!?]/', $value );
	}

	/**
	 * An address.
	 *
	 * @param mixed             $raw      The candidate.
	 * @param string            $path     The path of the field.
	 * @param bool              $required Whether an absent or empty value is an issue.
	 * @param bool              $exposed  Whether the address has to be public in form as well (PublicUrl).
	 * @param array<int, Issue> $issues   The issues so far; this call appends to it.
	 */
	public static function url( mixed $raw, string $path, bool $required, bool $exposed, array &$issues ): ?string {
		if ( null === $raw || '' === $raw ) {
			if ( $required ) {
				$issues[] = self::issue( $path, self::REQUIRED );
			}

			return null;
		}

		if ( ! is_string( $raw ) ) {
			$issues[] = self::issue( $path, self::INVALID_TYPE );

			return null;
		}

		if ( Url::sanitize( $raw ) !== $raw || ! XmlWriter::is_xml_text( $raw ) ) {
			$issues[] = self::issue( $path, self::INVALID_URL );

			return null;
		}

		if ( $exposed && null !== PublicUrl::problem( $raw ) ) {
			$issues[] = self::issue( $path, self::URL_NOT_PUBLIC );

			return null;
		}

		return $raw;
	}

	/**
	 * A real boolean.
	 *
	 * @param mixed             $raw    The candidate.
	 * @param string            $path   The path of the field.
	 * @param array<int, Issue> $issues The issues so far; this call appends to it.
	 */
	public static function flag( mixed $raw, string $path, array &$issues ): ?bool {
		if ( null === $raw ) {
			return null;
		}

		if ( ! is_bool( $raw ) ) {
			$issues[] = self::issue( $path, self::INVALID_TYPE );

			return null;
		}

		return $raw;
	}

	/**
	 * A real integer in a range.
	 *
	 * @param mixed             $raw    The candidate.
	 * @param string            $path   The path of the field.
	 * @param int               $min    The smallest value.
	 * @param int               $max    The largest value.
	 * @param array<int, Issue> $issues The issues so far; this call appends to it.
	 */
	public static function whole( mixed $raw, string $path, int $min, int $max, array &$issues ): ?int {
		if ( null === $raw ) {
			return null;
		}

		if ( ! is_int( $raw ) ) {
			$issues[] = self::issue( $path, self::INVALID_TYPE );

			return null;
		}

		if ( $raw < $min || $raw > $max ) {
			$issues[] = self::issue( $path, self::OUT_OF_RANGE );

			return null;
		}

		return $raw;
	}

	/**
	 * A date (YYYY-MM-DD) or, when a time is not required, a date alone.
	 *
	 * @param mixed             $raw           The candidate.
	 * @param string            $path          The path of the field.
	 * @param bool              $time_required Whether the value must carry a time and a zone (a plain date is refused).
	 * @param array<int, Issue> $issues        The issues so far; this call appends to it.
	 */
	public static function date( mixed $raw, string $path, bool $time_required, array &$issues ): ?string {
		if ( null === $raw || '' === $raw ) {
			return null;
		}

		if ( ! is_string( $raw ) ) {
			$issues[] = self::issue( $path, self::INVALID_TYPE );

			return null;
		}

		if ( null !== Timestamp::accept( $raw ) || ( ! $time_required && self::is_plain_date( $raw ) ) ) {
			return $raw;
		}

		$issues[] = self::issue( $path, self::INVALID_DATE );

		return null;
	}

	/**
	 * Exactly one of the allowed words.
	 *
	 * @param mixed             $raw     The candidate.
	 * @param string            $path    The path of the field.
	 * @param string[]          $allowed The allowed words.
	 * @param array<int, Issue> $issues  The issues so far; this call appends to it.
	 */
	public static function choice( mixed $raw, string $path, array $allowed, array &$issues ): ?string {
		if ( null === $raw ) {
			return null;
		}

		if ( ! is_string( $raw ) ) {
			$issues[] = self::issue( $path, self::INVALID_TYPE );

			return null;
		}

		if ( ! in_array( $raw, $allowed, true ) ) {
			$issues[] = self::issue( $path, self::INVALID_CHOICE );

			return null;
		}

		return $raw;
	}

	/**
	 * The language of a news publication: the ISO 639 code of two or three lower case letters, or zh-cn or zh-tw. A locale such as en_US or en-US is
	 * refused, never converted.
	 *
	 * @param mixed             $raw      The candidate.
	 * @param string            $path     The path of the field.
	 * @param bool              $required Whether an absent or empty value is an issue.
	 * @param array<int, Issue> $issues   The issues so far; this call appends to it.
	 */
	public static function news_language( mixed $raw, string $path, bool $required, array &$issues ): ?string {
		if ( null === $raw || '' === $raw ) {
			if ( $required ) {
				$issues[] = self::issue( $path, self::REQUIRED );
			}

			return null;
		}

		if ( ! is_string( $raw ) ) {
			$issues[] = self::issue( $path, self::INVALID_TYPE );

			return null;
		}

		if ( 1 !== preg_match( '/\A[a-z]{2,3}\z/', $raw ) && ! in_array( $raw, self::NEWS_SPECIAL_LANGUAGES, true ) ) {
			$issues[] = self::issue( $path, self::INVALID_LANGUAGE );

			return null;
		}

		return $raw;
	}

	/**
	 * The language tag of a feed: two or three lower case letters, then up to three groups of two to eight lower case letters or digits (en, en-us).
	 *
	 * @param mixed             $raw      The candidate.
	 * @param string            $path     The path of the field.
	 * @param bool              $required Whether an absent or empty value is an issue.
	 * @param array<int, Issue> $issues   The issues so far; this call appends to it.
	 */
	public static function language_tag( mixed $raw, string $path, bool $required, array &$issues ): ?string {
		if ( null === $raw || '' === $raw ) {
			if ( $required ) {
				$issues[] = self::issue( $path, self::REQUIRED );
			}

			return null;
		}

		if ( ! is_string( $raw ) ) {
			$issues[] = self::issue( $path, self::INVALID_TYPE );

			return null;
		}

		if ( strlen( $raw ) > Limits::LANGUAGE_CHARS || 1 !== preg_match( '/\A[a-z]{2,3}(?:-[a-z0-9]{2,8}){0,3}\z/', $raw ) ) {
			$issues[] = self::issue( $path, self::INVALID_LANGUAGE );

			return null;
		}

		return $raw;
	}

	/**
	 * A list of post type keys: each one a lower case key of 1 to 32 letters, digits, underscores and hyphens, none twice, at most Limits::POST_TYPES. The
	 * list may be empty. Whether a key names a registered type is not known here.
	 *
	 * @param mixed             $raw    The candidate.
	 * @param string            $path   The path of the field.
	 * @param array<int, Issue> $issues The issues so far; this call appends to it.
	 * @return list<string>|null The keys, null when the value is not accepted.
	 */
	public static function post_types( mixed $raw, string $path, array &$issues ): ?array {
		if ( ! is_array( $raw ) || ! array_is_list( $raw ) ) {
			$issues[] = self::issue( $path, self::INVALID_TYPE );

			return null;
		}

		if ( count( $raw ) > Limits::POST_TYPES ) {
			$issues[] = self::issue( $path, self::TOO_MANY );

			return null;
		}

		$types = array();
		$seen  = array();

		foreach ( $raw as $index => $type ) {
			if ( ! is_string( $type ) || 1 !== preg_match( '/\A[a-z0-9_-]{1,32}\z/', $type ) ) {
				$issues[] = self::issue( $path . '.' . $index, self::INVALID_VALUE );

				return null;
			}

			if ( isset( $seen[ $type ] ) ) {
				$issues[] = self::issue( $path . '.' . $index, self::DUPLICATE );

				return null;
			}

			$seen[ $type ] = true;
			$types[]       = $type;
		}

		return $types;
	}

	/**
	 * The seconds since the Unix epoch (UTC) of a stored date: midnight UTC for a plain date, the instant of a date with time and zone. Null for a text
	 * that is neither.
	 *
	 * @param string $value A value that date() accepted.
	 */
	public static function seconds( string $value ): ?int {
		$parts = array();

		if ( 1 === preg_match( '/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $value, $parts ) ) {
			$day = gmmktime( 0, 0, 0, (int) $parts[2], (int) $parts[3], (int) $parts[1] );

			return false === $day ? null : $day;
		}

		if ( 1 !== preg_match( '/\A([0-9]{4})-([0-9]{2})-([0-9]{2})T([0-9]{2}):([0-9]{2}):([0-9]{2})(?:\.[0-9]{1,6})?(Z|[+-][0-9]{2}:[0-9]{2})\z/', $value, $parts ) ) {
			return null;
		}

		$base = gmmktime( (int) $parts[4], (int) $parts[5], (int) $parts[6], (int) $parts[2], (int) $parts[3], (int) $parts[1] );

		if ( false === $base ) {
			return null;
		}

		$offset = 0;

		if ( 'Z' !== $parts[7] ) {
			$sign   = '-' === $parts[7][0] ? -1 : 1;
			$offset = $sign * ( ( (int) substr( $parts[7], 1, 2 ) * 3600 ) + ( (int) substr( $parts[7], 4, 2 ) * 60 ) );
		}

		return $base - $offset;
	}

	/**
	 * Whether a text is a real calendar day, YYYY-MM-DD.
	 *
	 * @param string $value The candidate.
	 */
	private static function is_plain_date( string $value ): bool {
		$parts = array();

		return 1 === preg_match( '/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $value, $parts ) && (int) $parts[1] >= 1 && checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] );
	}

	/**
	 * Joins a path and a name.
	 *
	 * @param string $path The path of the parent, empty for none.
	 * @param string $name The name of the child.
	 */
	private static function join( string $path, string $name ): string {
		return '' === $path ? $name : $path . '.' . $name;
	}
}
