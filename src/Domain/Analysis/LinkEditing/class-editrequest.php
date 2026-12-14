<?php
/**
 * What a person asked to change: the kind of change, the posts and the addresses or phrase involved.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\LinkEditing;

use MagneroSEO\Domain\Analysis\Document;
use MagneroSEO\Domain\MCP\Schema;

/**
 * The validated shape of a request for a link change, the same for the screen and for the tools. It says nothing about whether the posts exist, the
 * addresses belong to this site or the target is eligible: that is decided against WordPress when the preview is built.
 *
 *  - replace: the links that point at an old address (a post of this site, or an address typed in) point at a new one (a post that may be linked to, or
 *    an absolute http or https address typed in) in the chosen posts;
 *  - insert: the first (or up to a few) occurrences of a phrase become a link to one post that may be linked to, in the chosen posts;
 *  - rules: the saved automatic link rules (all enabled ones, or the chosen ones) are applied to the chosen posts as stored changes.
 *
 * The posts are named one by one (at most Capacity::OBJECTS), or found: the posts that link to the old address (from the stored link facts), or the
 * posts whose text contains the old address or the phrase (a bounded, paged search). A found page is a list that the preview then checks one by one.
 */
final class EditRequest {

	public const REPLACE = 'replace';
	public const INSERT  = 'insert';
	public const RULES   = 'rules';
	public const KINDS   = array( self::REPLACE, self::INSERT, self::RULES );

	public const SOURCES_IDS     = 'ids';
	public const SOURCES_LINKING = 'linking_old';
	public const SOURCES_SEARCH  = 'search';
	public const SOURCE_MODES    = array( self::SOURCES_IDS, self::SOURCES_LINKING, self::SOURCES_SEARCH );

	public const REF_POST = 'post';
	public const REF_URL  = 'url';

	/**
	 * The new address: a post, or an address that UrlCheck accepted.
	 *
	 * @var array{type: string, value: int|string}|null
	 */
	public readonly ?array $new;

	/**
	 * Rule::CASE_INSENSITIVE or Rule::CASE_SENSITIVE.
	 *
	 * @var string
	 */
	public readonly string $case;

	/**
	 * Creates the request; from_input() and from_summary() are the way in.
	 *
	 * @param string                                      $kind          One of KINDS.
	 * @param string                                      $source_mode   One of SOURCE_MODES.
	 * @param array<int, int>                             $sources       The posts named, for SOURCES_IDS.
	 * @param int                                         $page          The page of found posts, from 1, for the two finding modes.
	 * @param array{type: string, value: int|string}|null $old           The old address: a post (REF_POST, its ID) or an address (REF_URL, as typed).
	 * @param array{type: string, value: int|string}|null $new_reference The new address: a post, or an address that UrlCheck accepted.
	 * @param string                                      $phrase        The phrase of an insertion, cleaned.
	 * @param string                                      $case_mode     Rule::CASE_INSENSITIVE or Rule::CASE_SENSITIVE.
	 * @param int                                         $max           Most links per post of an insertion.
	 * @param array<int, string>                          $rule_ids      The rules to apply, empty for every enabled one.
	 */
	public function __construct(
		public readonly string $kind,
		public readonly string $source_mode,
		public readonly array $sources,
		public readonly int $page,
		public readonly ?array $old,
		?array $new_reference,
		public readonly string $phrase,
		string $case_mode,
		public readonly int $max,
		public readonly array $rule_ids,
	) {
		$this->new  = $new_reference;
		$this->case = $case_mode;
	}

	/**
	 * Reads a request from what a screen or a tool sent. Nothing is converted silently; every field that is not exactly acceptable is named.
	 *
	 * @param mixed $input The fields: kind, source_mode, source_ids, page, old_post_id, old_url, new_post_id, new_url, phrase, case, max, rule_ids.
	 * @return array{request: EditRequest|null, errors: array<string, string>}
	 */
	public static function from_input( mixed $input ): array {
		if ( ! is_array( $input ) ) {
			return self::refused( array( 'request' => 'invalid' ) );
		}

		$errors = array();
		$kind   = $input['kind'] ?? null;
		$mode   = $input['source_mode'] ?? self::SOURCES_IDS;
		$page   = Rule::whole( $input['page'] ?? 1, 1, Capacity::DISCOVERY_PAGES );

		if ( ! in_array( $kind, self::KINDS, true ) ) {
			return self::refused( array( 'kind' => 'invalid_choice' ) );
		}

		if ( ! in_array( $mode, self::SOURCE_MODES, true ) ) {
			return self::refused( array( 'source_mode' => 'invalid_choice' ) );
		}

		if ( null === $page ) {
			$errors['page'] = 'out_of_range';
		}

		$old  = self::reference( $input, 'old', false, $errors );
		$new  = self::reference( $input, 'new', true, $errors );
		$ids  = self::ids( $input['source_ids'] ?? array(), $errors );
		$text = self::phrase( $input['phrase'] ?? '', self::INSERT === $kind, $errors );
		$case = $input['case'] ?? Rule::CASE_INSENSITIVE;
		$max  = Rule::whole( $input['max'] ?? 1, 1, Rule::MAX_PER_POST );
		$rule = self::rule_ids( $input['rule_ids'] ?? array(), $errors );

		if ( ! in_array( $case, array( Rule::CASE_INSENSITIVE, Rule::CASE_SENSITIVE ), true ) ) {
			$errors['case'] = 'invalid_choice';
			$case           = Rule::CASE_INSENSITIVE;
		}

		if ( null === $max ) {
			$errors['max'] = 'out_of_range';
			$max           = 1;
		}

		self::check_kind( $kind, $mode, $old, $new, $ids, $errors );

		if ( array() !== $errors ) {
			return self::refused( $errors );
		}

		return array(
			'request' => new self(
				$kind,
				$mode,
				self::SOURCES_IDS === $mode ? $ids : array(),
				$page ?? 1,
				self::REPLACE === $kind ? $old : null,
				self::REPLACE === $kind || self::INSERT === $kind ? $new : null,
				self::INSERT === $kind ? $text : '',
				$case,
				self::INSERT === $kind ? $max : 1,
				self::RULES === $kind ? $rule : array()
			),
			'errors'  => array(),
		);
	}

	/**
	 * The stored summary of the request: small, with fixed short keys.
	 *
	 * @return array<string, mixed>
	 */
	public function summary(): array {
		return array(
			'k'  => $this->kind,
			'sm' => $this->source_mode,
			'pg' => $this->page,
			'a'  => null === $this->old ? null : array( $this->old['type'], $this->old['value'] ),
			'b'  => null === $this->new ? null : array( $this->new['type'], $this->new['value'] ),
			'ph' => $this->phrase,
			'cs' => Rule::CASE_SENSITIVE === $this->case ? 's' : 'i',
			'mx' => $this->max,
			'ri' => $this->rule_ids,
		);
	}

	/**
	 * A request read from its stored summary (the posts are in the rows of the operation, so none are named), or null when the value is not exactly that form.
	 *
	 * @param mixed $raw Decoded value.
	 */
	public static function from_summary( mixed $raw ): ?self {
		if ( ! is_array( $raw ) || array_is_list( $raw ) ) {
			return null;
		}

		$kind   = $raw['k'] ?? null;
		$mode   = $raw['sm'] ?? null;
		$page   = Document::int( $raw['pg'] ?? null, 1, Capacity::DISCOVERY_PAGES );
		$old    = self::stored_reference( $raw['a'] ?? null );
		$new    = self::stored_reference( $raw['b'] ?? null );
		$phrase = Document::text( $raw['ph'] ?? null, Capacity::PHRASE_MAX );
		$case   = $raw['cs'] ?? null;
		$max    = Document::int( $raw['mx'] ?? null, 1, Rule::MAX_PER_POST );
		$rules  = $raw['ri'] ?? null;

		if ( ! in_array( $kind, self::KINDS, true ) || ! in_array( $mode, self::SOURCE_MODES, true ) || null === $page || null === $phrase || null === $max ) {
			return null;
		}

		if ( ! in_array( $case, array( 's', 'i' ), true ) || ! is_array( $rules ) || ! array_is_list( $rules ) || count( $rules ) > 20 ) {
			return null;
		}

		foreach ( $rules as $id ) {
			if ( ! is_string( $id ) || 1 !== preg_match( '/^[0-9a-f]{8}$/D', $id ) ) {
				return null;
			}
		}

		if ( ( null !== ( $raw['a'] ?? null ) && null === $old ) || ( null !== ( $raw['b'] ?? null ) && null === $new ) ) {
			return null;
		}

		return new self( $kind, $mode, array(), $page, $old, $new, $phrase, 's' === $case ? Rule::CASE_SENSITIVE : Rule::CASE_INSENSITIVE, $max, $rules );
	}

	/**
	 * The refusal of a request.
	 *
	 * @param array<string, string> $errors The refused fields and a fixed word each.
	 * @return array{request: null, errors: array<string, string>}
	 */
	private static function refused( array $errors ): array {
		return array(
			'request' => null,
			'errors'  => $errors,
		);
	}

	/**
	 * Checks what only some kinds need.
	 *
	 * @param string                                      $kind   The kind.
	 * @param string                                      $mode   The way the posts are chosen.
	 * @param array{type: string, value: int|string}|null $old    The old reference.
	 * @param array{type: string, value: int|string}|null $added  The new reference.
	 * @param array<int, int>                             $ids    The posts named.
	 * @param array<string, string>                       $errors The errors so far, extended in place.
	 */
	private static function check_kind( string $kind, string $mode, ?array $old, ?array $added, array $ids, array &$errors ): void {
		if ( self::REPLACE === $kind ) {
			if ( null === $old && ! isset( $errors['old_post_id'] ) && ! isset( $errors['old_url'] ) ) {
				$errors['old_url'] = 'required';
			}

			if ( null === $added && ! isset( $errors['new_post_id'] ) && ! isset( $errors['new_url'] ) ) {
				$errors['new_url'] = 'required';
			}

			if ( null !== $old && null !== $added && $old['type'] === $added['type'] && $old['value'] === $added['value'] ) {
				$errors['new_url'] = 'same_as_old';
			}
		}

		if ( self::INSERT === $kind ) {
			if ( null !== $added && self::REF_URL === $added['type'] ) {
				$errors['new_url'] = 'not_accepted';
			} elseif ( null === $added && ! isset( $errors['new_post_id'] ) && ! isset( $errors['new_url'] ) ) {
				$errors['new_post_id'] = 'required';
			}
		}

		if ( self::SOURCES_IDS === $mode && array() === $ids && ! isset( $errors['source_ids'] ) ) {
			$errors['source_ids'] = 'required';
		}

		if ( self::SOURCES_LINKING === $mode && ( self::REPLACE !== $kind || null === $old ) ) {
			$errors['source_mode'] = 'not_accepted';
		}

		if ( self::SOURCES_SEARCH === $mode && self::RULES === $kind ) {
			$errors['source_mode'] = 'not_accepted';
		}
	}

	/**
	 * The old or the new reference of the input: a post or an address, never both.
	 *
	 * @param array<array-key, mixed> $input  The input.
	 * @param string                  $side   "old" or "new".
	 * @param bool                    $strict Whether an address must be one that may be written into a link (UrlCheck).
	 * @param array<string, string>   $errors The errors so far, extended in place.
	 * @return array{type: string, value: int|string}|null
	 */
	private static function reference( array $input, string $side, bool $strict, array &$errors ): ?array {
		$id_key  = $side . '_post_id';
		$url_key = $side . '_url';
		$has_id  = array_key_exists( $id_key, $input ) && null !== $input[ $id_key ];
		$has_url = array_key_exists( $url_key, $input ) && null !== $input[ $url_key ] && '' !== $input[ $url_key ];

		if ( $has_id && $has_url ) {
			$errors[ $url_key ] = 'conflict';

			return null;
		}

		if ( $has_id ) {
			$id = Rule::whole( $input[ $id_key ], 1, Schema::MAX_ID );

			if ( null === $id ) {
				$errors[ $id_key ] = 'invalid';

				return null;
			}

			return array(
				'type'  => self::REF_POST,
				'value' => $id,
			);
		}

		if ( ! $has_url ) {
			return null;
		}

		$value = $input[ $url_key ];

		if ( $strict ) {
			$url = UrlCheck::external( $value );

			if ( null === $url ) {
				$errors[ $url_key ] = 'invalid';

				return null;
			}

			return array(
				'type'  => self::REF_URL,
				'value' => $url,
			);
		}

		$text = is_string( $value ) ? trim( $value ) : '';

		if ( '' === $text || strlen( $text ) > Capacity::URL_BYTES || ! mb_check_encoding( $text, 'UTF-8' ) || 1 === preg_match( '/[\x00-\x20\x7F<>"\\\\`]/', $text ) || 1 !== preg_match( '#^(?:https?://|/)#i', $text ) || UrlCheck::has_entity( $text ) ) {
			$errors[ $url_key ] = 'invalid';

			return null;
		}

		return array(
			'type'  => self::REF_URL,
			'value' => $text,
		);
	}

	/**
	 * The posts named: a list of positive whole numbers, no repeats, at most Capacity::OBJECTS.
	 *
	 * @param mixed                 $value  The input.
	 * @param array<string, string> $errors The errors so far, extended in place.
	 * @return array<int, int>
	 */
	private static function ids( mixed $value, array &$errors ): array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			$errors['source_ids'] = 'invalid_type';

			return array();
		}

		if ( count( $value ) > Capacity::OBJECTS ) {
			$errors['source_ids'] = 'too_many';

			return array();
		}

		$ids = array();

		foreach ( $value as $entry ) {
			$id = Rule::whole( $entry, 1, Schema::MAX_ID );

			if ( null === $id ) {
				$errors['source_ids'] = 'invalid';

				return array();
			}

			if ( in_array( $id, $ids, true ) ) {
				$errors['source_ids'] = 'duplicate';

				return array();
			}

			$ids[] = $id;
		}

		return $ids;
	}

	/**
	 * The phrase of an insertion.
	 *
	 * @param mixed                 $value    The input.
	 * @param bool                  $required Whether the kind needs a phrase.
	 * @param array<string, string> $errors   The errors so far, extended in place.
	 */
	private static function phrase( mixed $value, bool $required, array &$errors ): string {
		if ( ! $required && ( null === $value || '' === $value ) ) {
			return '';
		}

		$phrase = is_string( $value ) ? PhraseMatcher::clean( $value ) : '';
		$length = mb_strlen( $phrase, 'UTF-8' );

		if ( ! $required ) {
			return '';
		}

		if ( 0 === $length ) {
			$errors['phrase'] = 'required';
		} elseif ( $length < Capacity::PHRASE_MIN ) {
			$errors['phrase'] = 'too_short';
		} elseif ( $length > Capacity::PHRASE_MAX ) {
			$errors['phrase'] = 'too_long';
		} elseif ( 1 !== preg_match( '/[\p{L}\p{N}]/u', $phrase ) || 1 === preg_match( '/[<>]/', $phrase ) ) {
			$errors['phrase'] = 'invalid';
		}

		return $phrase;
	}

	/**
	 * The rules to apply: a list of rule ids, no repeats (a repeated id is refused, never merged), at most twenty; empty means every enabled rule.
	 *
	 * @param mixed                 $value  The input.
	 * @param array<string, string> $errors The errors so far, extended in place.
	 * @return array<int, string>
	 */
	private static function rule_ids( mixed $value, array &$errors ): array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) > 20 ) {
			$errors['rule_ids'] = is_array( $value ) && count( $value ) > 20 ? 'too_many' : 'invalid_type';

			return array();
		}

		foreach ( $value as $id ) {
			if ( ! is_string( $id ) || 1 !== preg_match( '/^[0-9a-f]{8}$/D', $id ) ) {
				$errors['rule_ids'] = 'invalid';

				return array();
			}
		}

		if ( count( array_unique( $value ) ) !== count( $value ) ) {
			$errors['rule_ids'] = 'duplicate';

			return array();
		}

		return $value;
	}

	/**
	 * A reference read from its stored form [type, value], or null.
	 *
	 * @param mixed $raw Decoded value.
	 * @return array{type: string, value: int|string}|null
	 */
	private static function stored_reference( mixed $raw ): ?array {
		if ( ! is_array( $raw ) || ! array_is_list( $raw ) || 2 !== count( $raw ) ) {
			return null;
		}

		if ( self::REF_POST === $raw[0] && is_int( $raw[1] ) && $raw[1] > 0 ) {
			return array(
				'type'  => self::REF_POST,
				'value' => $raw[1],
			);
		}

		if ( self::REF_URL === $raw[0] && is_string( $raw[1] ) && '' !== $raw[1] && strlen( $raw[1] ) <= Capacity::URL_BYTES ) {
			return array(
				'type'  => self::REF_URL,
				'value' => $raw[1],
			);
		}

		return null;
	}
}
