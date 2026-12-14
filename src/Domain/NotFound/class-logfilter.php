<?php
/**
 * What may be asked of the 404 log besides its order: a search text, a smallest hit counter and a window of the last time an address was seen.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\NotFound;

use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\Redirects\SearchText;

/**
 * The filters of one page of the 404 log, judged strictly. A pure, immutable value: no WordPress function, no database, no clock. The log keeps, for
 * every address, a counter of how many times it was asked for since the first time (a cumulative number that never goes back) and the first and the last
 * time it was seen; nothing is kept per day. So the filters say only what those three facts can say:
 *  - search: a literal piece of the address (SearchText: at most 128 bytes, no control byte; a byte over 0x7E is written as a percent escape);
 *  - min_hits: only the addresses whose cumulative counter is at least that (a whole number from 1 to 1,000,000);
 *  - seen_within_days: only the addresses that were last seen within that many days (1 to 365), which is exactly the age the cleanup uses to decide what to
 *    keep. It is the number of addresses seen in the window, never a number of requests in it: a counter that counts since the first time cannot be cut into
 *    days, and no field here pretends to.
 * Input is read strictly: unknown fields, wrong types and out of range numbers are issues, and with any issue there is no filter. coerce() turns the text a
 * browser sends into the types parse() expects.
 */
final class LogFilter {

	/**
	 * The fields of an input.
	 */
	public const FIELDS = array( 'search', 'min_hits', 'seen_within_days' );

	/**
	 * The largest smallest-counter that can be asked for.
	 */
	public const MAX_MIN_HITS = 1000000;

	/**
	 * The widest window of the last time an address was seen, in days (the largest retention the monitor accepts).
	 */
	public const MAX_SEEN_DAYS = 365;

	/**
	 * Builds a filter from validated parts; use parse().
	 *
	 * @param string   $search           The search text in the form the addresses hold it, empty for none.
	 * @param int|null $min_hits         The smallest cumulative counter, null for none.
	 * @param int|null $seen_within_days The window of the last time seen, in days, null for none.
	 */
	private function __construct( public readonly string $search, public readonly ?int $min_hits, public readonly ?int $seen_within_days ) {
	}

	/**
	 * The filter that asks for everything.
	 */
	public static function none(): self {
		return new self( '', null, null );
	}

	/**
	 * Reads an input strictly. With any issue there is no filter.
	 *
	 * @param array<array-key, mixed> $input The fields of FIELDS; every one is optional.
	 * @return array{filter: self|null, issues: list<Issue>}
	 */
	public static function parse( array $input ): array {
		$issues = array();

		foreach ( array_keys( $input ) as $key ) {
			if ( ! is_string( $key ) || ! in_array( $key, self::FIELDS, true ) ) {
				$issues[] = new Issue( (string) $key, 'unknown_key', 'Unknown 404 log filter field.' );
			}
		}

		$search = SearchText::read( $input['search'] ?? null, $issues );
		$hits   = self::read_number( 'min_hits', $input['min_hits'] ?? null, self::MAX_MIN_HITS, $issues );
		$days   = self::read_number( 'seen_within_days', $input['seen_within_days'] ?? null, self::MAX_SEEN_DAYS, $issues );

		if ( array() !== $issues ) {
			return array(
				'filter' => null,
				'issues' => $issues,
			);
		}

		return array(
			'filter' => new self( $search, $hits, $days ),
			'issues' => array(),
		);
	}

	/**
	 * Turns the text a browser sends into the types parse() expects: the blanks around a text are ignored, a blank value is "not given", plain digits of a
	 * number become a whole number. What cannot be read exactly is handed back as it was sent, so that parse() refuses it. Only the fields of FIELDS are
	 * touched.
	 *
	 * @param array<array-key, mixed> $sent What the browser sent.
	 * @return array<array-key, mixed>
	 */
	public static function coerce( array $sent ): array {
		foreach ( self::FIELDS as $field ) {
			if ( ! array_key_exists( $field, $sent ) || ! is_string( $sent[ $field ] ) ) {
				continue;
			}

			$text = trim( $sent[ $field ], " \t" );

			if ( '' === $text ) {
				unset( $sent[ $field ] );
				continue;
			}

			$digits         = 'search' !== $field && strlen( $text ) <= 7 && strspn( $text, '0123456789' ) === strlen( $text ) && ( 1 === strlen( $text ) || '0' !== $text[0] );
			$sent[ $field ] = $digits ? (int) $text : $text;
		}

		return $sent;
	}

	/**
	 * Whether no filter is set.
	 */
	public function is_none(): bool {
		return '' === $this->search && null === $this->min_hits && null === $this->seen_within_days;
	}

	/**
	 * The filters as plain values, for a transport that echoes what it applied.
	 *
	 * @return array{search: string, min_hits: int|null, seen_within_days: int|null}
	 */
	public function to_array(): array {
		return array(
			'search'           => $this->search,
			'min_hits'         => $this->min_hits,
			'seen_within_days' => $this->seen_within_days,
		);
	}

	/**
	 * Reads a whole number filter.
	 *
	 * @param string  $field   The field name.
	 * @param mixed   $value   The value as given.
	 * @param int     $max     The largest value.
	 * @param Issue[] &$issues Issues of the whole input.
	 */
	private static function read_number( string $field, mixed $value, int $max, array &$issues ): ?int {
		if ( null === $value ) {
			return null;
		}

		if ( ! is_int( $value ) || $value < 1 || $value > $max ) {
			$issues[] = new Issue( $field, 'out_of_range', sprintf( 'The field "%1$s" is a whole number from 1 to %2$d.', $field, $max ) );

			return null;
		}

		return $value;
	}
}
