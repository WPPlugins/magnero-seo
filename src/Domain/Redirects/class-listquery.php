<?php
/**
 * The question of one page of the redirect rules: filters, an order and the keyset cursor, judged strictly.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Redirects;

use MagneroSEO\Domain\Issue;

/**
 * What a transport (the admin screen, REST, MCP, the command line) may ask of the list of the redirect rules besides "the next rules by id": a search
 * text, a status, a match type, a state, a usage, a time window for the last hit, one of six orders and the cursor of the page before. A pure,
 * immutable value: no WordPress function, no database, no clock and no global. It only says what is asked; the repository turns it into one bounded
 * statement and never reads more than one page of rows (no COUNT, no query without LIMIT).
 *
 * Filters (every one optional, all of them together):
 *  - search: at most 128 bytes, no control byte, the blanks around it (spaces and tabs) ignored. It is looked for as a literal piece of the source or of
 *    the target. Rules only ever hold ASCII, so a byte over 0x7E is written as the percent escape the rules use for it ("café" is searched as
 *    "caf%C3%A9"); the text is never cut, lower-cased or repaired. The wildcards of LIKE are literal characters, the repository escapes them.
 *  - status: one of the statuses of a rule (301, 302, 307, 308, 410).
 *  - match_type: one of the match types of a rule.
 *  - state: active, scheduled, expired or disabled, with the meaning the management view gives them at the moment of the read.
 *  - usage: any (no filter), never (not one hit counted) or hit (at least one).
 *  - hit_within_days: 1 to 365, only the rules whose last hit is that recent. A rule that was never hit does not qualify.
 * Hits are cumulative counters with the time of the last one; nothing here, and nothing in the list, turns them into "hits per day".
 *
 * Orders (the sort value, then the id, both in the direction of the order, which makes the order total):
 *  - id_asc, the default and the one the cursor-by-id list always had: oldest rule first;
 *  - id_desc: newest rule first;
 *  - hits: most hits first; last_hit: most recently hit first, the rules never hit last; created: newest first; updated: changed most recently first.
 *
 * Cursor: the page after a page is asked with the cursor that page gave, "<order>~<sort>~<id>" (the sort value is the one of the last row of the page:
 * "0" for the id orders, the hit counter for hits, and fourteen digits "YYYYMMDDhhmmss" for a time). It carries exactly what the next statement
 * compares with (a keyset, never an offset) and nothing else; it is not a signature and grants nothing. A cursor that does not read exactly, or that
 * was made for another order, is refused, never repaired.
 *
 * Input is read strictly: unknown fields, wrong types and out of range numbers are issues, and with any issue there is no query. coerce() turns the text a
 * browser sends (query string or form) into the types parse() expects, in the way the management service does for a rule form.
 */
final class ListQuery {

	public const ORDER_ID_ASC   = 'id_asc';
	public const ORDER_ID_DESC  = 'id_desc';
	public const ORDER_HITS     = 'hits';
	public const ORDER_LAST_HIT = 'last_hit';
	public const ORDER_CREATED  = 'created';
	public const ORDER_UPDATED  = 'updated';

	/**
	 * The orders of a list.
	 */
	public const ORDERS = array( self::ORDER_ID_ASC, self::ORDER_ID_DESC, self::ORDER_HITS, self::ORDER_LAST_HIT, self::ORDER_CREATED, self::ORDER_UPDATED );

	public const STATE_ACTIVE    = 'active';
	public const STATE_SCHEDULED = 'scheduled';
	public const STATE_EXPIRED   = 'expired';
	public const STATE_DISABLED  = 'disabled';

	/**
	 * The states a rule has at a moment (the words of the management view).
	 */
	public const STATES = array( self::STATE_ACTIVE, self::STATE_SCHEDULED, self::STATE_EXPIRED, self::STATE_DISABLED );

	public const USAGE_ANY   = 'any';
	public const USAGE_NEVER = 'never';
	public const USAGE_HIT   = 'hit';

	/**
	 * The usage filters.
	 */
	public const USAGES = array( self::USAGE_ANY, self::USAGE_NEVER, self::USAGE_HIT );

	/**
	 * The fields of an input.
	 */
	public const FIELDS = array( 'search', 'status', 'match_type', 'state', 'usage', 'hit_within_days', 'order', 'after' );

	/**
	 * The most bytes of a search text.
	 */
	public const MAX_SEARCH_BYTES = SearchText::MAX_BYTES;

	/**
	 * The widest time window of the last-hit filter, in days.
	 */
	public const MAX_HIT_DAYS = 365;

	/**
	 * The sort time of a rule that was never hit (the smallest date the table can hold), so that "never" sorts after every real hit.
	 */
	public const NEVER_HIT_TIME = '1000-01-01 00:00:00';

	/**
	 * The most bytes of a cursor: the order word, two marks, 20 digits and 19 digits fit well inside.
	 */
	private const MAX_CURSOR_BYTES = 64;

	/**
	 * The largest id a cursor carries: PHP_INT_MAX, as text.
	 */
	private const MAX_ID = '9223372036854775807';

	/**
	 * The largest hit counter: the largest unsigned BIGINT, as text.
	 */
	private const MAX_HITS = '18446744073709551615';

	/**
	 * Builds a query from validated parts; use parse().
	 *
	 * @param string      $search          The search text in the form the rules hold it, empty for none.
	 * @param int|null    $status          A status of Rule::STATUSES, or null for any.
	 * @param string|null $match_type      One of MatchRule::MATCH_TYPES, or null for any.
	 * @param string|null $state           One of STATES, or null for any.
	 * @param string      $usage           One of USAGES.
	 * @param int|null    $hit_within_days 1 to MAX_HIT_DAYS, or null for no window.
	 * @param string      $order           One of ORDERS.
	 * @param string|null $after_sort      The sort value of the cursor in the form the statement compares with, null without a cursor.
	 * @param int|null    $after_id        The id of the cursor, null without a cursor.
	 */
	private function __construct(
		public readonly string $search,
		public readonly ?int $status,
		public readonly ?string $match_type,
		public readonly ?string $state,
		public readonly string $usage,
		public readonly ?int $hit_within_days,
		public readonly string $order,
		public readonly ?string $after_sort,
		public readonly ?int $after_id
	) {
	}

	/**
	 * The query of the first page of the plain list: no filter, oldest rule first.
	 */
	public static function plain(): self {
		return new self( '', null, null, null, self::USAGE_ANY, null, self::ORDER_ID_ASC, null, null );
	}

	/**
	 * Reads an input strictly. With any issue there is no query.
	 *
	 * @param array<array-key, mixed> $input The fields of FIELDS; every one is optional.
	 * @return array{query: self|null, issues: list<Issue>}
	 */
	public static function parse( array $input ): array {
		$issues = array();

		foreach ( array_keys( $input ) as $key ) {
			if ( ! is_string( $key ) || ! in_array( $key, self::FIELDS, true ) ) {
				$issues[] = new Issue( (string) $key, 'unknown_key', 'Unknown redirect list field.' );
			}
		}

		$search = SearchText::read( $input['search'] ?? null, $issues );
		$status = self::read_status( $input['status'] ?? null, $issues );
		$type   = self::read_word( 'match_type', $input['match_type'] ?? null, MatchRule::MATCH_TYPES, $issues );
		$state  = self::read_word( 'state', $input['state'] ?? null, self::STATES, $issues );
		$usage  = self::read_word( 'usage', $input['usage'] ?? null, self::USAGES, $issues );
		$days   = self::read_days( $input['hit_within_days'] ?? null, $issues );
		$order  = self::read_word( 'order', $input['order'] ?? null, self::ORDERS, $issues );

		$order_word = $order ?? self::ORDER_ID_ASC;
		$cursor     = self::read_cursor( $input['after'] ?? null, $order_word, $issues );

		if ( array() !== $issues ) {
			return array(
				'query'  => null,
				'issues' => $issues,
			);
		}

		return array(
			'query'  => new self( $search, $status, $type, $state, $usage ?? self::USAGE_ANY, $days, $order_word, $cursor['sort'] ?? null, $cursor['id'] ?? null ),
			'issues' => array(),
		);
	}

	/**
	 * Turns the text a browser sends into the types parse() expects: the blanks around a text are ignored, a blank value is "not given", plain digits of
	 * the status and the window become whole numbers. What cannot be read exactly is handed back as it was sent, so that parse() refuses it. Only the
	 * fields of FIELDS are touched.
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

			$sent[ $field ] = ( 'status' === $field || 'hit_within_days' === $field ) && self::is_plain_number( $text ) ? (int) $text : $text;
		}

		return $sent;
	}

	/**
	 * The cursor of the page after a page whose last row has this sort value and id.
	 *
	 * @param string $order The order of the list, one of ORDERS.
	 * @param string $sort  The sort value of the last row in the form of the statement: "0" for the id orders, the counter for hits, the UTC time "Y-m-d H:i:s" for a time.
	 * @param int    $id    The id of the last row.
	 * @return string|null The cursor, or null when a part is not valid (nothing is guessed).
	 */
	public static function cursor( string $order, string $sort, int $id ): ?string {
		if ( ! in_array( $order, self::ORDERS, true ) || $id < 1 ) {
			return null;
		}

		if ( self::ORDER_ID_ASC === $order || self::ORDER_ID_DESC === $order ) {
			return $order . '~0~' . $id;
		}

		if ( self::ORDER_HITS === $order ) {
			return null === self::counter( $sort ) ? null : $order . '~' . $sort . '~' . $id;
		}

		return Schedule::is_timestamp( $sort ) ? $order . '~' . substr( $sort, 0, 4 ) . substr( $sort, 5, 2 ) . substr( $sort, 8, 2 ) . substr( $sort, 11, 2 ) . substr( $sort, 14, 2 ) . substr( $sort, 17, 2 ) . '~' . $id : null;
	}

	/**
	 * Whether the query asks for anything but the plain list (a filter, another order or a cursor is set).
	 */
	public function is_plain(): bool {
		return '' === $this->search && null === $this->status && null === $this->match_type && null === $this->state && self::USAGE_ANY === $this->usage && null === $this->hit_within_days && self::ORDER_ID_ASC === $this->order && null === $this->after_id;
	}

	/**
	 * The filters and the order as plain values (never the cursor), for a transport that echoes what it applied.
	 *
	 * @return array{search: string, status: int|null, match_type: string|null, state: string|null, usage: string, hit_within_days: int|null, order: string}
	 */
	public function to_array(): array {
		return array(
			'search'          => $this->search,
			'status'          => $this->status,
			'match_type'      => $this->match_type,
			'state'           => $this->state,
			'usage'           => $this->usage,
			'hit_within_days' => $this->hit_within_days,
			'order'           => $this->order,
		);
	}

	/**
	 * Reads the status filter.
	 *
	 * @param mixed   $value   The value as given.
	 * @param Issue[] &$issues Issues of the whole input.
	 */
	private static function read_status( mixed $value, array &$issues ): ?int {
		if ( null === $value ) {
			return null;
		}

		if ( ! is_int( $value ) || ! in_array( $value, Rule::STATUSES, true ) ) {
			$issues[] = new Issue( 'status', 'invalid_status', 'The status is 301, 302, 307, 308 or 410.' );

			return null;
		}

		return $value;
	}

	/**
	 * Reads a filter that is one word of a closed list.
	 *
	 * @param string        $field   The field name.
	 * @param mixed         $value   The value as given.
	 * @param array<string> $words   The words that exist.
	 * @param Issue[]       &$issues Issues of the whole input.
	 */
	private static function read_word( string $field, mixed $value, array $words, array &$issues ): ?string {
		if ( null === $value ) {
			return null;
		}

		if ( ! is_string( $value ) || ! in_array( $value, $words, true ) ) {
			$issues[] = new Issue( $field, 'invalid_entry', sprintf( 'The field "%1$s" is one of: %2$s.', $field, implode( ', ', $words ) ) );

			return null;
		}

		return $value;
	}

	/**
	 * Reads the window of the last hit, in days.
	 *
	 * @param mixed   $value   The value as given.
	 * @param Issue[] &$issues Issues of the whole input.
	 */
	private static function read_days( mixed $value, array &$issues ): ?int {
		if ( null === $value ) {
			return null;
		}

		if ( ! is_int( $value ) || $value < 1 || $value > self::MAX_HIT_DAYS ) {
			$issues[] = new Issue( 'hit_within_days', 'out_of_range', 'The window of the last hit is a whole number of days from 1 to 365.' );

			return null;
		}

		return $value;
	}

	/**
	 * Reads the cursor: exactly "<order>~<sort>~<id>" of the order that is asked for.
	 *
	 * @param mixed   $value   The value as given.
	 * @param string  $order   The order that is asked for.
	 * @param Issue[] &$issues Issues of the whole input.
	 * @return array{sort: string, id: int}|null
	 */
	private static function read_cursor( mixed $value, string $order, array &$issues ): ?array {
		if ( null === $value ) {
			return null;
		}

		$read = is_string( $value ) && strlen( $value ) <= self::MAX_CURSOR_BYTES ? self::decode( $value, $order ) : null;

		if ( null === $read ) {
			$issues[] = new Issue( 'after', 'invalid_cursor', 'The cursor is not one this list gave for this order.' );
		}

		return $read;
	}

	/**
	 * Decodes a cursor of an order, or gives null when any part is not exactly what that order writes.
	 *
	 * @param string $text  The cursor.
	 * @param string $order The order it has to be for.
	 * @return array{sort: string, id: int}|null
	 */
	private static function decode( string $text, string $order ): ?array {
		$parts = explode( '~', $text );

		if ( 3 !== count( $parts ) || $parts[0] !== $order ) {
			return null;
		}

		$id = self::identifier( $parts[2] );

		if ( null === $id ) {
			return null;
		}

		if ( self::ORDER_ID_ASC === $order || self::ORDER_ID_DESC === $order ) {
			return '0' === $parts[1] ? array(
				'sort' => '0',
				'id'   => $id,
			) : null;
		}

		if ( self::ORDER_HITS === $order ) {
			$counter = self::counter( $parts[1] );

			return null === $counter ? null : array(
				'sort' => $counter,
				'id'   => $id,
			);
		}

		$digits = $parts[1];

		if ( 14 !== strlen( $digits ) || 14 !== strspn( $digits, '0123456789' ) ) {
			return null;
		}

		$time = substr( $digits, 0, 4 ) . '-' . substr( $digits, 4, 2 ) . '-' . substr( $digits, 6, 2 ) . ' ' . substr( $digits, 8, 2 ) . ':' . substr( $digits, 10, 2 ) . ':' . substr( $digits, 12, 2 );

		return Schedule::is_timestamp( $time ) ? array(
			'sort' => $time,
			'id'   => $id,
		) : null;
	}

	/**
	 * A positive whole number within PHP_INT_MAX written as canonical decimal text (digits only, no sign, no leading zero), as an int.
	 *
	 * @param string $text The text.
	 */
	private static function identifier( string $text ): ?int {
		$length = strlen( $text );

		if ( $length < 1 || $length > 19 || strspn( $text, '0123456789' ) !== $length || '0' === $text[0] ) {
			return null;
		}

		return 19 === $length && strcmp( $text, self::MAX_ID ) > 0 ? null : (int) $text;
	}

	/**
	 * An unsigned counter as canonical decimal text: digits only, no leading zero (except "0" itself), not above the largest unsigned BIGINT.
	 *
	 * @param string $text The text.
	 */
	private static function counter( string $text ): ?string {
		$length = strlen( $text );

		if ( $length < 1 || $length > 20 || strspn( $text, '0123456789' ) !== $length || ( $length > 1 && '0' === $text[0] ) ) {
			return null;
		}

		return 20 === $length && strcmp( $text, self::MAX_HITS ) > 0 ? null : $text;
	}

	/**
	 * Whether a text is plain digits of a small whole number (no sign, no leading zero, at most six digits).
	 *
	 * @param string $text The text.
	 */
	private static function is_plain_number( string $text ): bool {
		$length = strlen( $text );

		return $length >= 1 && $length <= 6 && strspn( $text, '0123456789' ) === $length && ( 1 === $length || '0' !== $text[0] );
	}
}
