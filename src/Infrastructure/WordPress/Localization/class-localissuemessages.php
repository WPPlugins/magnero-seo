<?php
/**
 * The words of the validation issues of a local business location and of the local module preferences, in the language of the person who sees them.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Localization;

use ArgumentCountError;
use DateTimeImmutable;
use DateTimeZone;
use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\Local\Fields;
use MagneroSEO\Domain\Local\Hours;
use MagneroSEO\Domain\Local\LocalPrefs;
use MagneroSEO\Domain\Local\Location;
use ValueError;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The presentation of the validation issues of Location::from_input() and LocalPrefs::from_input(), a whole batch at a time. Only a caller that has just run one of them on an input and got issues asks, and it hands over those
 * issues and the very input that was judged (for a location the input without any ID: the ID is not an argument of the issues). There is no WordPress I/O and no stored state is read or written here (no option, clock, cache, filter or
 * locale switch); the one WordPress state looked at is the global wp_locale that is already loaded, for the name of a weekday.
 *
 * An issue is known only when all of this agrees. (1) A second, pure parse of the same input, made ONCE for the whole batch (never once per issue), reports that very (path, code, message) tuple; the tuples are counted, so a
 * forged or repeated copy of a genuine issue is not known a second time, and every key is written after the length of its parts so any bytes (a dot, a NUL, invalid UTF-8) in a path or a message are safe. (2) The tuple is
 * either a fixed sentence of Fields::issue() (the ten codes of Fields and the fallback sentence of the code unknown_field, compared through the public factory AND against the English written down below), or one of the six
 * sentences that Hours::from_texts() builds itself, rebuilt here from TYPED evidence of the input alone: the day of a path (Hours::DAYS, Sunday followed by Monday), the position of a line in the original text split at
 * CRLF, CR and LF (blank lines counted) and the neighbouring calendar dates of a valid ISO date of a line (UTC arithmetic, the year boundaries and the leap day included, the neighbours of 2000-01-01 and 2100-12-31 included).
 * (3) The English sentence rebuilt from those arguments is, byte for byte, the message of the issue. The six sentences share codes and paths (invalid_hours and overlapping_hours name the same field for a day and for a line;
 * overlapping_hours names a day for the week and the exceptions for dates), so the code and the path alone never decide: the whole tuple does. A candidate is a place where a sentence COULD arise and never proves anything:
 * only the genuine parse does. Anything else (an issue of another family, of another input, a sentence that differs by one byte, a copy beyond the genuine count) comes back as the very object it was: nothing is guessed,
 * no pattern is run over a message, no date, day or line number is read out of a sentence, no private table of the Domain is read, and nothing is cached between calls.
 *
 * Each sentence has ONE literal text of the plugin domain with its placeholders, so the extractor and the catalog see it; field paths, dates, line numbers and the words closed and 24h are arguments or fixed words and are never
 * translated, and the weekday of the sentence of a night that runs into the next day is the name of the current wp_locale (Sunday is index 0, English day name where there is no locale), like the form of the hours. Only the five
 * sentences that are put through sprintf (a night into the next day, two dates, and the three about a line) fall back to English when a translation throws ArgumentCountError or ValueError (a placeholder too many, or a format
 * that is not one); a translation with fewer placeholders still fits and is used as it is. The ten fixed field sentences, the fallback and the sentence about a day have no placeholder and no sprintf: whatever the catalog gives for
 * them is shown, and nothing wider than this is claimed. A known issue comes back as a NEW Issue with the same path and code, or as the very object when its sentence did not change (English). The Domain, the codes, the paths and
 * the MCP transport are not changed by any of this.
 */
final class LocalIssueMessages {

	/**
	 * The fixed sentences of Fields::issue() for the codes of Fields, and the fallback sentence of the code unknown_field of Location and of LocalPrefs, by code.
	 */
	private const FIELDS = array(
		Fields::REQUIRED        => 'A value is required.',
		Fields::INVALID         => 'The value is not in the form this field takes.',
		Fields::INVALID_UTF8    => 'The text is not valid UTF-8 and was not changed.',
		Fields::TOO_LONG        => 'The value is longer than this field takes.',
		Fields::UNSTABLE        => 'The text would change when it is cleaned a second time, for example a doubled character reference such as &amp;amp;.',
		Fields::OUT_OF_RANGE    => 'The number is outside the range this field takes.',
		Fields::INCOMPLETE      => 'Latitude and longitude are given together or not at all.',
		Fields::UNKNOWN_CHOICE  => 'The value is not one of the accepted choices.',
		Fields::INVALID_URL     => 'The address must be an absolute http or https address without a user name or password.',
		Fields::TOO_MANY        => 'There are more entries than this field takes.',
		Location::UNKNOWN_FIELD => 'The value is not valid.',
	);

	/**
	 * The six sentences that Hours::from_texts() builds itself, with their placeholders, by rule.
	 */
	private const HOURS = array(
		'day_hours'      => 'The hours of this day are not "closed", "24h" or intervals such as 09:00-12:00, 13:00-18:00 or 18:00-03:00 (closing the next day) (24-hour clock, at most four, not overlapping).',
		'week_overlap'   => 'The hours of this day run past midnight into %s, which opens before they end.',
		'date_overlap'   => 'The hours of %1$s run past midnight and overlap the hours of %2$s.',
		'line_duplicate' => 'Line %d: this date is already in the list.',
		'line_date'      => 'Line %d: the date is not a real date written Y-m-d (2000 to 2100).',
		'line_state'     => 'Line %d: the state is not "closed", "24h" or intervals such as 09:00-13:00 or 18:00-03:00 (closing the next day) (24-hour clock, not overlapping).',
	);

	/**
	 * The codes of the sentences that name a line of the exceptions, by rule.
	 */
	private const LINE_CODES = array(
		'line_duplicate' => array( Hours::DUPLICATE_DATE ),
		'line_date'      => array( Hours::INVALID_DATE ),
		'line_state'     => array( Hours::INVALID_HOURS, Hours::OVERLAPPING_HOURS ),
	);

	/**
	 * The days of the week as WordPress counts them: Sunday is 0.
	 */
	private const SUNDAY_FIRST = array( 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday' );

	/**
	 * The issues of a Location::from_input() with their sentences in the language of the moment, or as they were when they are not known issues of that parse.
	 *
	 * Keys and order are those of $issues. A caller asks only for the issues of a parse that refused something, with the input of THAT parse.
	 *
	 * @param array<array-key, Issue> $issues The issues that Location::from_input() returned for the input below.
	 * @param array<array-key, mixed> $input  The input that was parsed, without any ID.
	 * @return array<array-key, Issue>
	 */
	public static function location( array $issues, array $input ): array {
		if ( array() === $issues ) {
			return $issues;
		}

		$genuine = Location::from_input( $input )['issues'];

		return self::project( $issues, $genuine, $input );
	}

	/**
	 * The issues of a LocalPrefs::from_input() with their sentences in the language of the moment, or as they were when they are not known issues of that parse.
	 *
	 * Keys and order are those of $issues. A caller asks only for the issues of a parse that refused something, with the input of THAT parse (for a merged change, the merged choices).
	 *
	 * @param array<array-key, Issue> $issues The issues that LocalPrefs::from_input() returned for the input below.
	 * @param array<array-key, mixed> $input  The input that was parsed.
	 * @return array<array-key, Issue>
	 */
	public static function preferences( array $issues, array $input ): array {
		if ( array() === $issues ) {
			return $issues;
		}

		$genuine = LocalPrefs::from_input( $input )['issues'];

		return self::project( $issues, $genuine, null );
	}

	/**
	 * The batch: counts the genuine tuples once, builds the typed places once, then presents each issue in order.
	 *
	 * @param array<array-key, Issue>      $issues  The issues to show.
	 * @param Issue[]                      $genuine The issues of the one genuine parse.
	 * @param array<array-key, mixed>|null $input   The input of a location, null for the preferences (they have no sentence of Hours).
	 * @return array<array-key, Issue>
	 */
	private static function project( array $issues, array $genuine, ?array $input ): array {
		if ( array() === $genuine ) {
			return $issues;
		}

		$tally  = array();
		$wanted = array();

		foreach ( $genuine as $issue ) {
			$report = self::key( $issue->path, $issue->code, $issue->message );

			$tally[ $report ] = ( $tally[ $report ] ?? 0 ) + 1;

			$wanted[ self::key( $issue->path, $issue->code ) ] = true;
		}

		$sites = null === $input ? array() : self::sites( $input, $wanted );
		$shown = array();

		foreach ( $issues as $position => $issue ) {
			$shown[ $position ] = self::present( $issue, $tally, $sites ) ?? $issue;
		}

		return $shown;
	}

	/**
	 * The presented copy of one issue, or null when it is not a known issue of the genuine parse.
	 *
	 * @param Issue                                                      $issue The issue.
	 * @param array<string, int>                                         $tally The genuine tuples not yet used, by their key.
	 * @param array<string, array{rule: string, args: list<int|string>}> $sites The typed places of the input, by the key of the whole tuple they would write.
	 */
	private static function present( Issue $issue, array &$tally, array $sites ): ?Issue {
		$report = self::key( $issue->path, $issue->code, $issue->message );

		if ( ( $tally[ $report ] ?? 0 ) < 1 ) {
			return null;
		}

		$known = $sites[ $report ] ?? self::field( $issue );

		if ( null === $known ) {
			return null;
		}

		// A genuine report is used up once the issue is known, even when the translation then fails: the next copy of the tuple must not ask gettext again.
		--$tally[ $report ];

		$text = self::translated( $known['rule'], $known['args'] );

		if ( null === $text ) {
			return null;
		}

		return $text === $issue->message ? $issue : new Issue( $issue->path, $issue->code, $text );
	}

	/**
	 * The rule of a fixed sentence of the factory of the fields, or null when the issue is not one: the code is one of the closed list and the sentence is the one of Fields::issue() and the one written down here.
	 *
	 * @param Issue $issue The issue.
	 * @return array{rule: string, args: list<int|string>}|null
	 */
	private static function field( Issue $issue ): ?array {
		$english = self::FIELDS[ $issue->code ] ?? null;

		if ( null === $english || $issue->message !== $english || Fields::issue( $issue->path, $issue->code )->message !== $english ) {
			return null;
		}

		return array(
			'rule' => $issue->code,
			'args' => array(),
		);
	}

	/**
	 * One key for a list of texts, in which no text can run into its neighbour: every part is written after its own length, so any bytes are safe.
	 *
	 * @param string ...$parts The texts.
	 */
	private static function key( string ...$parts ): string {
		$key = '';

		foreach ( $parts as $part ) {
			$key .= strlen( $part ) . ':' . $part;
		}

		return $key;
	}

	/**
	 * Notes one place where Hours can write a sentence, with the rule and the arguments of that sentence.
	 *
	 * @param array<string, array{rule: string, args: list<int|string>}> $sites   The places so far.
	 * @param string                                                     $path    The path of the issue.
	 * @param string                                                     $code    The code of the issue.
	 * @param string                                                     $message The English sentence rebuilt from the arguments.
	 * @param string                                                     $rule    The rule of the sentence.
	 * @param list<int|string>                                           $args    The arguments of the sentence, in the order of its placeholders.
	 */
	private static function add( array &$sites, string $path, string $code, string $message, string $rule, array $args ): void {
		$sites[ self::key( $path, $code, $message ) ] = array(
			'rule' => $rule,
			'args' => $args,
		);
	}

	/**
	 * The typed places of the six sentences of Hours for this input, only for the paths and codes the genuine parse reported.
	 *
	 * @param array<array-key, mixed> $input  The input.
	 * @param array<string, true>     $wanted The (path, code) pairs of the genuine parse, by their key.
	 * @return array<string, array{rule: string, args: list<int|string>}>
	 */
	private static function sites( array $input, array $wanted ): array {
		$sites = array();

		foreach ( Hours::DAYS as $index => $day ) {
			$path = 'hours_' . $day;
			$next = Hours::DAYS[ ( $index + 1 ) % 7 ];

			if ( ! is_string( $input[ $path ] ?? null ) ) {
				continue;
			}

			foreach ( array( Hours::INVALID_HOURS, Hours::OVERLAPPING_HOURS ) as $code ) {
				if ( isset( $wanted[ self::key( $path, $code ) ] ) ) {
					self::add( $sites, $path, $code, self::HOURS['day_hours'], 'day_hours', array() );
				}
			}

			if ( isset( $wanted[ self::key( $path, Hours::OVERLAPPING_HOURS ) ] ) && is_string( $input[ 'hours_' . $next ] ?? null ) ) {
				self::add( $sites, $path, Hours::OVERLAPPING_HOURS, sprintf( self::HOURS['week_overlap'], ucfirst( $next ) ), 'week_overlap', array( $next ) );
			}
		}

		self::exception_sites( $sites, $input['hours_exceptions'] ?? null, $wanted );

		return $sites;
	}

	/**
	 * The typed places of the sentences about the exceptions: one pass over the lines of the text, and nothing at all unless the text is one Hours reads line by line (a string within its byte bound and valid UTF-8) and the
	 * genuine parse reported one of their codes. The work is bounded by that byte bound: at most one candidate per rule and line, and two neighbouring pairs per valid date.
	 *
	 * @param array<string, array{rule: string, args: list<int|string>}> $sites  The places so far.
	 * @param mixed                                                      $text   The text of the exceptions, any type.
	 * @param array<string, true>                                        $wanted The (path, code) pairs of the genuine parse, by their key.
	 */
	private static function exception_sites( array &$sites, mixed $text, array $wanted ): void {
		$path   = Hours::EXCEPTIONS_PATH;
		$dated  = isset( $wanted[ self::key( $path, Hours::OVERLAPPING_HOURS ) ] );
		$linked = false;

		foreach ( self::LINE_CODES as $codes ) {
			foreach ( $codes as $code ) {
				$linked = $linked || isset( $wanted[ self::key( $path, $code ) ] );
			}
		}

		if ( ! ( $dated || $linked ) || ! is_string( $text ) || strlen( $text ) > Hours::MAX_EXCEPTIONS_BYTES || ! mb_check_encoding( $text, 'UTF-8' ) ) {
			return;
		}

		$lines = preg_split( '/\r\n|\r|\n/', $text );
		$seen  = array();
		$count = 0;

		foreach ( false === $lines ? array() : $lines as $line ) {
			++$count;

			if ( '' === trim( $line ) ) {
				continue;
			}

			foreach ( self::LINE_CODES as $rule => $codes ) {
				foreach ( $codes as $code ) {
					if ( isset( $wanted[ self::key( $path, $code ) ] ) ) {
						self::add( $sites, $path, $code, sprintf( self::HOURS[ $rule ], $count ), $rule, array( $count ) );
					}
				}
			}

			$date = $dated ? self::date_of( $line ) : null;

			if ( null === $date || isset( $seen[ $date ] ) ) {
				continue;
			}

			$seen[ $date ] = true;
			$around        = self::neighbours( $date );

			if ( null === $around ) {
				continue;
			}

			foreach ( array( array( $around[0], $date ), array( $date, $around[1] ) ) as $pair ) {
				self::add( $sites, $path, Hours::OVERLAPPING_HOURS, sprintf( self::HOURS['date_overlap'], $pair[0], $pair[1] ), 'date_overlap', $pair );
			}
		}
	}

	/**
	 * The date a line of the exceptions starts with, when it is a real calendar date written Y-m-d (the year bound of Hours is not repeated: a candidate proves nothing), or null.
	 *
	 * @param string $line A line of the text of the exceptions.
	 */
	private static function date_of( string $line ): ?string {
		$field = trim( explode( '|', $line, 2 )[0] );

		if ( preg_match( '/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $field, $found ) !== 1 || ! checkdate( (int) $found[2], (int) $found[3], (int) $found[1] ) ) {
			return null;
		}

		return $field;
	}

	/**
	 * The calendar dates before and after a date, by UTC arithmetic (no clock, no time zone of the site).
	 *
	 * @param string $date A real date written Y-m-d.
	 * @return array{0: string, 1: string}|null
	 */
	private static function neighbours( string $date ): ?array {
		$moment = DateTimeImmutable::createFromFormat( '!Y-m-d', $date, new DateTimeZone( 'UTC' ) );

		if ( false === $moment ) {
			return null;
		}

		return array( $moment->modify( '-1 day' )->format( 'Y-m-d' ), $moment->modify( '+1 day' )->format( 'Y-m-d' ) );
	}

	/**
	 * The name of a day in the language of the site: the name of the current wp_locale (Sunday is index 0), the English name where there is none. The same rule as the hours of the form.
	 *
	 * @param string $day A day name from Hours::DAYS.
	 */
	private static function weekday( string $day ): string {
		global $wp_locale;

		$index = array_search( $day, self::SUNDAY_FIRST, true );

		if ( false === $index || ! is_object( $wp_locale ) || ! method_exists( $wp_locale, 'get_weekday' ) ) {
			return ucfirst( $day );
		}

		return (string) $wp_locale->get_weekday( $index );
	}

	/**
	 * The sentence of a rule through gettext: one literal text per rule, the arguments are never translated. For the five rules that use sprintf, a translation that throws ArgumentCountError or ValueError (a placeholder more than
	 * the arguments, or a format that is not one) gives null and the issue stays as it was; a translation with fewer placeholders is used as it is. The rules without a placeholder (the fixed field sentences, the fallback and the
	 * sentence about a day) have no sprintf, so no check: the text of the catalog is shown.
	 *
	 * @param string           $rule The rule: a code of Fields (or unknown_field) or one of the six rules of Hours.
	 * @param list<int|string> $args The arguments of the sentence, in the order of its placeholders.
	 */
	private static function translated( string $rule, array $args ): ?string {
		try {
			return match ( $rule ) {
				Fields::REQUIRED => __( 'A value is required.', 'magnero-seo' ),
				Fields::INVALID => __( 'The value is not in the form this field takes.', 'magnero-seo' ),
				Fields::INVALID_UTF8 => __( 'The text is not valid UTF-8 and was not changed.', 'magnero-seo' ),
				Fields::TOO_LONG => __( 'The value is longer than this field takes.', 'magnero-seo' ),
				/* translators: "&amp;amp;" is an example of a doubled character reference and stays as it is */
				Fields::UNSTABLE => __( 'The text would change when it is cleaned a second time, for example a doubled character reference such as &amp;amp;.', 'magnero-seo' ),
				Fields::OUT_OF_RANGE => __( 'The number is outside the range this field takes.', 'magnero-seo' ),
				Fields::INCOMPLETE => __( 'Latitude and longitude are given together or not at all.', 'magnero-seo' ),
				Fields::UNKNOWN_CHOICE => __( 'The value is not one of the accepted choices.', 'magnero-seo' ),
				/* translators: http and https are the names of the schemes and stay as they are */
				Fields::INVALID_URL => __( 'The address must be an absolute http or https address without a user name or password.', 'magnero-seo' ),
				Fields::TOO_MANY => __( 'There are more entries than this field takes.', 'magnero-seo' ),
				Location::UNKNOWN_FIELD => __( 'The value is not valid.', 'magnero-seo' ),
				/* translators: "closed" and "24h" are the words written in the field and stay as they are; the times are examples on a 24-hour clock */
				'day_hours' => __( 'The hours of this day are not "closed", "24h" or intervals such as 09:00-12:00, 13:00-18:00 or 18:00-03:00 (closing the next day) (24-hour clock, at most four, not overlapping).', 'magnero-seo' ),
				'week_overlap' => sprintf(
					/* translators: %s: the name of the next day of the week, in the language of the site */
					__( 'The hours of this day run past midnight into %s, which opens before they end.', 'magnero-seo' ),
					self::weekday( (string) ( $args[0] ?? '' ) )
				),
				'date_overlap' => sprintf(
					/* translators: 1: the date whose hours run past midnight, written Y-m-d, 2: the next date, written Y-m-d; both stay as they are */
					__( 'The hours of %1$s run past midnight and overlap the hours of %2$s.', 'magnero-seo' ),
					(string) ( $args[0] ?? '' ),
					(string) ( $args[1] ?? '' )
				),
				'line_duplicate' => sprintf(
					/* translators: %d: the number of the line of the list of exceptions, counted from one */
					__( 'Line %d: this date is already in the list.', 'magnero-seo' ),
					(int) ( $args[0] ?? 0 )
				),
				'line_date' => sprintf(
					/* translators: %d: the number of the line of the list of exceptions, counted from one; Y-m-d is the written form of a date (year, month, day) and stays as it is */
					__( 'Line %d: the date is not a real date written Y-m-d (2000 to 2100).', 'magnero-seo' ),
					(int) ( $args[0] ?? 0 )
				),
				'line_state' => sprintf(
					/* translators: %d: the number of the line of the list of exceptions, counted from one; "closed" and "24h" are the words written in the line and stay as they are */
					__( 'Line %d: the state is not "closed", "24h" or intervals such as 09:00-13:00 or 18:00-03:00 (closing the next day) (24-hour clock, not overlapping).', 'magnero-seo' ),
					(int) ( $args[0] ?? 0 )
				),
				default => null,
			};
		} catch ( ArgumentCountError | ValueError ) {
			return null;
		}
	}
}
