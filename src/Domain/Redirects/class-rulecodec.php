<?php
/**
 * Reads and writes a match rule as the scalar fields of a row of the redirect table.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Redirects;

use InvalidArgumentException;

/**
 * Turns a MatchRule into the scalar fields a row of the redirect table keeps (encode), computes the identity of a rule (identity)
 * and turns an untrusted row back into a MatchRule (decode). It is pure: static functions over their arguments, no WordPress
 * function, no database, no network and no global state. It knows the names of the columns of the rule, not the table: the id,
 * the schedule, the counters and the timestamps of a row are none of its business and are ignored when a row is decoded.
 *
 * Encoded fields (the columns of the table, schema version 2): match_type, source (the canonical source path or fragment, or the
 * regex pattern as written), source_hash (the identity), target, status_code (int), enabled (0 or 1), source_query (the configured
 * query exactly as it was given, empty for the modes that take none), query_mode and ignore_case (0 or 1).
 *
 * Identity, which is the stored source_hash and, with match_type, the unique key of the table ("one rule per identity"):
 *  - Legacy recipe, for the default configuration (no configured query, query mode "exact", case-sensitive): the lower case hex
 *    SHA-256 of the source bytes (the canonical source, or the raw regex pattern). That is exactly what a version 1 row holds, so
 *    a row written before the match configuration existed keeps its hash and is never rehashed.
 *  - Versioned recipe v2, for every other configuration: the lower case hex SHA-256 of a binary-safe payload. The payload starts
 *    with the tag "magneroseo.redirect.rule", NUL, "v2", NUL (a legacy source can never contain a NUL byte, so no payload equals a
 *    legacy input), followed by fields written as "<decimal byte length>:<bytes>," in this order: match_type, query_mode,
 *    ignore_case ("0" or "1"), the identity source, the number of query pairs, then name and value of every pair. The length prefix
 *    makes the encoding unambiguous, and decoded query bytes (NUL, bytes that are not UTF-8) are safe in it; no JSON is involved.
 *  - Identity source: the source as stored; for a literal type (exact, contains, starts_with, ends_with) with ignore_case the
 *    ASCII lower case of it, the folding the matcher uses (strtolower), so two spellings that match the same paths are one rule.
 *    A regex pattern is never folded and its equivalence is not computed: two patterns that happen to match the same paths are two
 *    rules, and ignore_case is only part of the hash.
 *  - Query pairs: the query semantics of RuleMatcher, nothing else. The modes ignore and ignore_and_pass have no configured query,
 *    so no pair. For exact, the configured query is split at "&", empty segments are dropped, each segment is cut at its first
 *    "=" and both halves are decoded as application/x-www-form-urlencoded ("+" is a space, escapes are decoded). For
 *    ignore_except_utm only the pairs whose decoded name starts with "utm_" (the four bytes compared without ASCII case) count;
 *    names and values are compared as they are. The pairs are a multiset: sorted by name and then by value as bytes, duplicates
 *    kept, so the order, the "+" or percent spelling of a pair and "a" against "a=" do not change the identity, and a repeated
 *    pair does.
 *
 * Decoding is strict. A row has to carry match_type, source, source_hash, target, status_code and enabled, and either all of
 * source_query, query_mode and ignore_case or none of them (a version 1 row, which reads as the defaults: no configured query,
 * "exact", case-sensitive). One or two of the three is a corrupt row. Strings have to be strings of at most 2048 bytes; the
 * numeric fields are an int or a canonical decimal string (digits only, no sign, no space, no leading zero, at most five digits),
 * the flags are exactly 0 or 1, the status is one of Rule::STATUSES, the match type and the query mode are exactly one of their
 * words. The rule is then built with MatchRule::create(), so every rule of the model holds (the stored source has to be the
 * canonical one, not merely a valid spelling), and the stored source_hash has to be the identity computed for that rule. A value
 * that is not valid, a rule that does not validate and a hash that does not match are corrupt data: nothing is coerced, nothing
 * falls back to "exact", and the stored hash is never replaced by the computed one here. The refusal is an
 * InvalidArgumentException whose fixed message names the field and never carries a stored value.
 *
 * @phpstan-type Fields array{match_type: string, source: string, source_hash: string, target: string, status_code: int, enabled: int, source_query: string, query_mode: string, ignore_case: int}
 */
final class RuleCodec {

	/**
	 * The start of every versioned identity payload: a product tag, NUL, the recipe version, NUL.
	 */
	public const IDENTITY_TAG = "magneroseo.redirect.rule\0v2\0";

	/**
	 * The three fields that schema version 2 added; a row has all of them or none.
	 */
	public const QUERY_FIELDS = array( 'source_query', 'query_mode', 'ignore_case' );

	/**
	 * The most bytes a stored text field has (the width of the URL columns of the table).
	 */
	private const MAX_BYTES = Rule::MAX_LENGTH;

	/**
	 * The fields of a row that every row has.
	 */
	private const REQUIRED_FIELDS = array( 'match_type', 'source', 'source_hash', 'target', 'status_code', 'enabled' );

	/**
	 * The fields of a rule as a row keeps them.
	 *
	 * @param MatchRule $rule A rule.
	 * @return Fields
	 */
	public static function encode( MatchRule $rule ): array {
		return array(
			'match_type'   => $rule->match_type,
			'source'       => $rule->source_path,
			'source_hash'  => self::identity( $rule ),
			'target'       => $rule->target,
			'status_code'  => $rule->status,
			'enabled'      => $rule->enabled ? 1 : 0,
			'source_query' => $rule->source_query,
			'query_mode'   => $rule->query_mode,
			'ignore_case'  => $rule->ignore_case ? 1 : 0,
		);
	}

	/**
	 * The identity of a rule: 64 lower case hex characters, the legacy hash of the source for the default configuration and the
	 * versioned hash of the whole configuration otherwise (see the class comment). This is the value of the source_hash column.
	 *
	 * @param MatchRule $rule A rule.
	 */
	public static function identity( MatchRule $rule ): string {
		if ( '' === $rule->source_query && MatchRule::QUERY_EXACT === $rule->query_mode && ! $rule->ignore_case ) {
			return hash( 'sha256', $rule->source_path );
		}

		$source = $rule->ignore_case && MatchRule::REGEX !== $rule->match_type ? strtolower( $rule->source_path ) : $rule->source_path;
		$pairs  = self::semantic_pairs( $rule );
		$bytes  = self::IDENTITY_TAG . self::field( $rule->match_type ) . self::field( $rule->query_mode ) . self::field( $rule->ignore_case ? '1' : '0' ) . self::field( $source ) . self::field( (string) count( $pairs ) );

		foreach ( $pairs as $pair ) {
			$bytes .= self::field( $pair[0] ) . self::field( $pair[1] );
		}

		return hash( 'sha256', $bytes );
	}

	/**
	 * Builds the rule a stored row holds, or refuses a row that is not valid.
	 *
	 * @param array<array-key, mixed> $row A row of the redirect table as the database gave it (strings or ints); other columns are ignored.
	 * @throws InvalidArgumentException When a field is missing, not valid, or the stored hash is not the identity of the rule; the message is fixed.
	 */
	public static function decode( array $row ): MatchRule {
		foreach ( self::REQUIRED_FIELDS as $field ) {
			if ( ! array_key_exists( $field, $row ) ) {
				self::corrupt( 'row' );
			}
		}

		$present = 0;

		foreach ( self::QUERY_FIELDS as $field ) {
			$present += array_key_exists( $field, $row ) ? 1 : 0;
		}

		if ( 0 !== $present && count( self::QUERY_FIELDS ) !== $present ) {
			self::corrupt( 'row' );
		}

		// A version 1 row has none of the three fields and reads as the defaults; a version 2 row has all of them, valid.
		$legacy       = 0 === $present;
		$match_type   = self::word( $row['match_type'], MatchRule::MATCH_TYPES, 'match_type' );
		$source       = self::text( $row['source'], 'source' );
		$stored_hash  = self::stored_hash( $row['source_hash'] );
		$target       = self::text( $row['target'], 'target' );
		$status       = self::number( $row['status_code'], Rule::STATUSES, 'status_code' );
		$enabled      = self::flag( $row['enabled'], 'enabled' );
		$source_query = $legacy ? '' : self::text( $row['source_query'] ?? null, 'source_query' );
		$query_mode   = $legacy ? MatchRule::QUERY_EXACT : self::word( $row['query_mode'] ?? null, MatchRule::QUERY_MODES, 'query_mode' );
		$ignore_case  = $legacy ? false : self::flag( $row['ignore_case'] ?? null, 'ignore_case' );

		try {
			$rule = MatchRule::create( $source, $target, $status, $match_type, $source_query, $query_mode, $enabled, $ignore_case );
		} catch ( InvalidArgumentException ) {
			self::corrupt( 'rule' );
		}

		// The source of a row is already the canonical one: a spelling that only becomes canonical here is not read as it is.
		if ( $rule->source_path !== $source ) {
			self::corrupt( 'source' );
		}

		if ( ! hash_equals( self::identity( $rule ), $stored_hash ) ) {
			self::corrupt( 'source_hash' );
		}

		return $rule;
	}

	/**
	 * The query pairs a rule is compared by, as a multiset in a fixed order: decoded name and value, sorted as bytes.
	 *
	 * @param MatchRule $rule A rule.
	 * @return array<int, array{0: string, 1: string}>
	 */
	private static function semantic_pairs( MatchRule $rule ): array {
		if ( in_array( $rule->query_mode, array( MatchRule::QUERY_IGNORE, MatchRule::QUERY_IGNORE_AND_PASS ), true ) ) {
			return array();
		}

		$pairs = array();

		foreach ( explode( '&', $rule->source_query ) as $segment ) {
			if ( '' === $segment ) {
				continue;
			}

			$equals = strpos( $segment, '=' );
			$name   = urldecode( false === $equals ? $segment : substr( $segment, 0, $equals ) );
			$value  = urldecode( false === $equals ? '' : substr( $segment, $equals + 1 ) );

			if ( MatchRule::QUERY_IGNORE_EXCEPT_UTM === $rule->query_mode && 0 !== strncasecmp( $name, 'utm_', 4 ) ) {
				continue;
			}

			$pairs[] = array( $name, $value );
		}

		usort(
			$pairs,
			static function ( array $first, array $second ): int {
				$by_name = strcmp( $first[0], $second[0] );

				return 0 !== $by_name ? $by_name : strcmp( $first[1], $second[1] );
			}
		);

		return $pairs;
	}

	/**
	 * One field of an identity payload: its byte length in decimal, a colon, the bytes and a comma.
	 *
	 * @param string $bytes The field.
	 */
	private static function field( string $bytes ): string {
		return strlen( $bytes ) . ':' . $bytes . ',';
	}

	/**
	 * A stored text field: a string of at most 2048 bytes.
	 *
	 * @param mixed  $value The stored value.
	 * @param string $field The field word for a refusal.
	 */
	private static function text( mixed $value, string $field ): string {
		if ( ! is_string( $value ) || strlen( $value ) > self::MAX_BYTES ) {
			self::corrupt( $field );
		}

		return $value;
	}

	/**
	 * A stored word: exactly one of the given words.
	 *
	 * @param mixed         $value The stored value.
	 * @param array<string> $words The words that exist.
	 * @param string        $field The field word for a refusal.
	 */
	private static function word( mixed $value, array $words, string $field ): string {
		if ( ! is_string( $value ) || ! in_array( $value, $words, true ) ) {
			self::corrupt( $field );
		}

		return $value;
	}

	/**
	 * The stored hash: 64 lower case hex characters.
	 *
	 * @param mixed $value The stored value.
	 */
	private static function stored_hash( mixed $value ): string {
		if ( ! is_string( $value ) || 64 !== strlen( $value ) || 64 !== strspn( $value, '0123456789abcdef' ) ) {
			self::corrupt( 'source_hash' );
		}

		return $value;
	}

	/**
	 * A stored whole number: an int, or a canonical decimal string (digits only, no sign, no space, no leading zero, at most five
	 * digits), and one of the given numbers.
	 *
	 * @param mixed      $value   The stored value.
	 * @param array<int> $allowed The numbers that exist.
	 * @param string     $field   The field word for a refusal.
	 */
	private static function number( mixed $value, array $allowed, string $field ): int {
		$number = null;

		if ( is_int( $value ) ) {
			$number = $value;
		} elseif ( is_string( $value ) && '' !== $value && strlen( $value ) <= 5 && strspn( $value, '0123456789' ) === strlen( $value ) && ( 1 === strlen( $value ) || '0' !== $value[0] ) ) {
			$number = (int) $value;
		}

		if ( null === $number || ! in_array( $number, $allowed, true ) ) {
			self::corrupt( $field );
		}

		return $number;
	}

	/**
	 * A stored flag: 0 or 1, as a whole number or a canonical decimal string.
	 *
	 * @param mixed  $value The stored value.
	 * @param string $field The field word for a refusal.
	 */
	private static function flag( mixed $value, string $field ): bool {
		return 1 === self::number( $value, array( 0, 1 ), $field );
	}

	/**
	 * Refuses a row for one field, with a fixed message.
	 *
	 * @param string $field row (a field is missing, or only some of the three version 2 fields are there), match_type, source,
	 *                      source_hash, target, status_code, enabled, source_query, query_mode, ignore_case or rule.
	 * @throws InvalidArgumentException Always; the message names the field and nothing of the stored data.
	 */
	private static function corrupt( string $field ): never {
		throw match ( $field ) {
			'row'          => new InvalidArgumentException( 'A stored redirect rule is corrupt: a field of the row is missing, or only some of the match configuration fields are there.' ),
			'match_type'   => new InvalidArgumentException( 'A stored redirect rule is corrupt: the field match_type is not valid.' ),
			'source'       => new InvalidArgumentException( 'A stored redirect rule is corrupt: the field source is not valid.' ),
			'source_hash'  => new InvalidArgumentException( 'A stored redirect rule is corrupt: the field source_hash is not valid or is not the identity of the rule.' ),
			'target'       => new InvalidArgumentException( 'A stored redirect rule is corrupt: the field target is not valid.' ),
			'status_code'  => new InvalidArgumentException( 'A stored redirect rule is corrupt: the field status_code is not valid.' ),
			'enabled'      => new InvalidArgumentException( 'A stored redirect rule is corrupt: the field enabled is not valid.' ),
			'source_query' => new InvalidArgumentException( 'A stored redirect rule is corrupt: the field source_query is not valid.' ),
			'query_mode'   => new InvalidArgumentException( 'A stored redirect rule is corrupt: the field query_mode is not valid.' ),
			'ignore_case'  => new InvalidArgumentException( 'A stored redirect rule is corrupt: the field ignore_case is not valid.' ),
			default        => new InvalidArgumentException( 'A stored redirect rule is corrupt: the fields do not make a valid rule.' ),
		};
	}
}
