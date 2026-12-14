<?php
/**
 * One automatic link rule: a phrase that may become a link to one eligible post.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\LinkEditing;

use MagneroSEO\Domain\Analysis\Document;
use MagneroSEO\Domain\MCP\Schema;

/**
 * "When this phrase is found as whole words in the text of a post, it may be linked to this post." The rule says how many times per post
 * (the first occurrence only, or up to a few) and whether case matters; the limits that hold for all rules together (links per target and per
 * page) belong to the rule set. A rule is data: it changes no content by itself. A rule is used in two ways, never mixed: as a preview of
 * stored changes that a person confirms (the same preview, journal and rollback as any other link change), and, only when the site owner
 * switched it on, as a transformation of the page that is sent to a visitor (nothing is stored then).
 */
final class Rule {

	public const CASE_INSENSITIVE = 'insensitive';
	public const CASE_SENSITIVE   = 'sensitive';

	public const MODE_FIRST = 'first';
	public const MODE_ALL   = 'all';

	/**
	 * Most links one rule may add to one post when it is not "first only".
	 */
	public const MAX_PER_POST = 5;

	/**
	 * Whether case matters: CASE_INSENSITIVE or CASE_SENSITIVE.
	 *
	 * @var string
	 */
	public readonly string $case;

	/**
	 * Creates the rule; from_input() and from_array() are the way in.
	 *
	 * @param string $id          Eight lower-case hex digits.
	 * @param string $phrase      The phrase, as returned by PhraseMatcher::clean().
	 * @param int    $target      The post the phrase links to.
	 * @param string $sensitivity CASE_INSENSITIVE or CASE_SENSITIVE (kept as the public property "case").
	 * @param string $mode        MODE_FIRST or MODE_ALL.
	 * @param int    $max         Most links per post when the mode is MODE_ALL, 1 to MAX_PER_POST.
	 * @param bool   $enabled     Whether the rule is used.
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $phrase,
		public readonly int $target,
		string $sensitivity,
		public readonly string $mode,
		public readonly int $max,
		public readonly bool $enabled,
	) {
		$this->case = $sensitivity;
	}

	/**
	 * Reads a rule from what a screen or a tool sent. Nothing is converted silently: a value that is not exactly acceptable is an error of
	 * its own field and no rule is made.
	 *
	 * @param mixed  $input The fields: phrase, post_id, case, mode, max, enabled.
	 * @param string $id    The id of the rule.
	 * @return array{rule: Rule|null, errors: array<string, string>}
	 */
	public static function from_input( mixed $input, string $id ): array {
		$errors = array();

		if ( ! is_array( $input ) ) {
			return array(
				'rule'   => null,
				'errors' => array( 'rule' => 'invalid' ),
			);
		}

		$raw    = $input['phrase'] ?? null;
		$phrase = is_string( $raw ) ? PhraseMatcher::clean( $raw ) : '';
		$length = mb_strlen( $phrase, 'UTF-8' );
		$target = self::whole( $input['post_id'] ?? null, 1, Schema::MAX_ID );
		$case   = $input['case'] ?? self::CASE_INSENSITIVE;
		$mode   = $input['mode'] ?? self::MODE_FIRST;
		$max    = self::whole( $input['max'] ?? 1, 1, self::MAX_PER_POST );
		$on     = self::flag( $input['enabled'] ?? true );

		if ( ! is_string( $raw ) || 0 === $length ) {
			$errors['phrase'] = 'required';
		} elseif ( $length < Capacity::PHRASE_MIN ) {
			$errors['phrase'] = 'too_short';
		} elseif ( $length > Capacity::PHRASE_MAX ) {
			$errors['phrase'] = 'too_long';
		} elseif ( 1 !== preg_match( '/[\p{L}\p{N}]/u', $phrase ) || 1 === preg_match( '/[<>]/', $phrase ) ) {
			$errors['phrase'] = 'invalid';
		}

		if ( null === $target ) {
			$errors['post_id'] = 'invalid';
		}

		if ( ! in_array( $case, array( self::CASE_INSENSITIVE, self::CASE_SENSITIVE ), true ) ) {
			$errors['case'] = 'invalid_choice';
		}

		if ( ! in_array( $mode, array( self::MODE_FIRST, self::MODE_ALL ), true ) ) {
			$errors['mode'] = 'invalid_choice';
		}

		if ( null === $max ) {
			$errors['max'] = 'out_of_range';
		}

		if ( null === $on ) {
			$errors['enabled'] = 'invalid_type';
		}

		if ( array() !== $errors || null === $target || null === $max || null === $on || ! is_string( $case ) || ! is_string( $mode ) ) {
			return array(
				'rule'   => null,
				'errors' => $errors,
			);
		}

		return array(
			'rule'   => new self( $id, $phrase, $target, $case, $mode, $max, $on ),
			'errors' => array(),
		);
	}

	/**
	 * How many links the rule may add to one post.
	 */
	public function limit(): int {
		return self::MODE_FIRST === $this->mode ? 1 : $this->max;
	}

	/**
	 * Whether case matters for this rule.
	 */
	public function is_sensitive(): bool {
		return self::CASE_SENSITIVE === $this->case;
	}

	/**
	 * The stored form.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'id' => $this->id,
			'p'  => $this->phrase,
			't'  => $this->target,
			'c'  => self::CASE_SENSITIVE === $this->case ? 's' : 'i',
			'm'  => self::MODE_ALL === $this->mode ? 'a' : 'f',
			'x'  => $this->max,
			'e'  => $this->enabled,
		);
	}

	/**
	 * A rule read from its stored form, or null when the value is not exactly that form.
	 *
	 * @param mixed $raw Decoded value.
	 */
	public static function from_array( mixed $raw ): ?self {
		if ( ! is_array( $raw ) || array_is_list( $raw ) ) {
			return null;
		}

		$id     = $raw['id'] ?? null;
		$phrase = Document::text( $raw['p'] ?? null, Capacity::PHRASE_MAX );
		$target = Document::int( $raw['t'] ?? null, 1, Schema::MAX_ID );
		$case   = $raw['c'] ?? null;
		$mode   = $raw['m'] ?? null;
		$max    = Document::int( $raw['x'] ?? null, 1, self::MAX_PER_POST );

		if ( ! is_string( $id ) || 1 !== preg_match( '/^[0-9a-f]{8}$/D', $id ) || null === $phrase || '' === $phrase || null === $target || null === $max ) {
			return null;
		}

		if ( ! in_array( $case, array( 's', 'i' ), true ) || ! in_array( $mode, array( 'a', 'f' ), true ) || ! is_bool( $raw['e'] ?? null ) ) {
			return null;
		}

		return new self( $id, $phrase, $target, 's' === $case ? self::CASE_SENSITIVE : self::CASE_INSENSITIVE, 'a' === $mode ? self::MODE_ALL : self::MODE_FIRST, $max, $raw['e'] );
	}

	/**
	 * A whole number out of an input: an integer, or a string of plain digits (what a form sends).
	 *
	 * @param mixed $value Input value.
	 * @param int   $min   Smallest accepted value.
	 * @param int   $max   Largest accepted value.
	 */
	public static function whole( mixed $value, int $min, int $max ): ?int {
		if ( is_string( $value ) && 1 === preg_match( '/^(?:0|[1-9][0-9]{0,15})$/D', $value ) ) {
			$value = (int) $value;
		}

		return is_int( $value ) && $value >= $min && $value <= $max ? $value : null;
	}

	/**
	 * A flag out of an input: a real boolean, or "1" and "0" (what a form sends); null for anything else.
	 *
	 * @param mixed $value Input value.
	 */
	public static function flag( mixed $value ): ?bool {
		if ( is_bool( $value ) ) {
			return $value;
		}

		if ( '1' === $value ) {
			return true;
		}

		return '0' === $value ? false : null;
	}
}
