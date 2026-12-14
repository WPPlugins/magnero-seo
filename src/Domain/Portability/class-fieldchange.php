<?php
/**
 * One field of one object: the value it has, the value it gets, where it came from, and what happened when it was taken back.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Portability;

/**
 * The journal entry of one field. "before" is the exact value the target held when the preview was made (null: the field was not set, which is
 * how the SEO document tells "not set" from every value), "after" is the value that is written, and the hash of "after" is stored next to it, so that a
 * journal that was edited by hand does not read as valid. "source key" and "source state" say where the value came from: the key of the source field
 * and one letter for what the source held (m missing, n null, b boolean, e empty text, s text, i number, a list or array, x not applicable), which is
 * what keeps "missing", "null", "false" and "empty" apart in every report.
 *
 * The result of a rollback is kept on the field too: "" while nothing was done, "restored", "conflict" (the field no longer holds what this operation
 * wrote, so it was left alone) or "missing" (the object or the document is gone).
 *
 * Stored form, in this order: f field, b before, a after, h hash of after, sk source key, ss source state, ur undo result.
 */
final class FieldChange {

	public const UNDO_NONE     = '';
	public const UNDO_RESTORED = 'restored';
	public const UNDO_CONFLICT = 'conflict';
	public const UNDO_MISSING  = 'missing';

	/**
	 * The words of the undo result.
	 */
	public const UNDO_RESULTS = array( self::UNDO_NONE, self::UNDO_RESTORED, self::UNDO_CONFLICT, self::UNDO_MISSING );

	/**
	 * The letters of the source state.
	 */
	public const SOURCE_STATES = array( 'm', 'n', 'b', 'e', 's', 'i', 'a', 'x' );

	/**
	 * Creates a field change.
	 *
	 * @param string $field        The field name (a field of the SEO document, a focus field, or a pseudo field such as "doc" or "rule").
	 * @param mixed  $before       The value before, null when the field was not set.
	 * @param mixed  $after        The value that is written, null to unset the field.
	 * @param string $source_key   The key of the source field, empty for none.
	 * @param string $source_state One letter of SOURCE_STATES.
	 * @param string $undo         One of UNDO_RESULTS.
	 */
	public function __construct(
		public readonly string $field,
		public readonly mixed $before,
		public readonly mixed $after,
		public readonly string $source_key = '',
		public readonly string $source_state = 'x',
		public readonly string $undo = self::UNDO_NONE,
	) {
	}

	/**
	 * A copy with the result of a rollback.
	 *
	 * @param string $undo One of UNDO_RESULTS.
	 */
	public function with_undo( string $undo ): self {
		return new self( $this->field, $this->before, $this->after, $this->source_key, $this->source_state, $undo );
	}

	/**
	 * Whether the change does anything: the value after is not the value before.
	 */
	public function changes(): bool {
		return ! Canon::same( $this->before, $this->after );
	}

	/**
	 * The one letter that tells what a source value is.
	 *
	 * @param bool  $present Whether the source has the key at all.
	 * @param mixed $value   The source value.
	 */
	public static function state_of( bool $present, mixed $value ): string {
		if ( ! $present ) {
			return 'm';
		}

		return match ( true ) {
			null === $value => 'n',
			is_bool( $value ) => 'b',
			is_string( $value ) && '' === $value => 'e',
			is_string( $value ) => 's',
			is_int( $value ) || is_float( $value ) => 'i',
			is_array( $value ) => 'a',
			default => 'x',
		};
	}

	/**
	 * The stored form.
	 *
	 * @return array{f: string, b: mixed, a: mixed, h: string, sk: string, ss: string, ur: string}
	 */
	public function to_array(): array {
		return array(
			'f'  => $this->field,
			'b'  => $this->before,
			'a'  => $this->after,
			'h'  => Canon::hash( $this->after ),
			'sk' => $this->source_key,
			'ss' => $this->source_state,
			'ur' => $this->undo,
		);
	}

	/**
	 * A field change read from its stored form, or null when it is not exactly that form (the hash of the value after has to be the stored one).
	 *
	 * @param mixed $raw The decoded value.
	 */
	public static function from_array( mixed $raw ): ?self {
		if ( ! is_array( $raw ) || array_is_list( $raw ) || ! array_key_exists( 'b', $raw ) || ! array_key_exists( 'a', $raw ) ) {
			return null;
		}

		$field = $raw['f'] ?? null;
		$key   = $raw['sk'] ?? null;
		$state = $raw['ss'] ?? null;
		$undo  = $raw['ur'] ?? null;
		$hash  = $raw['h'] ?? null;

		if ( ! is_string( $field ) || 1 !== preg_match( '/^[a-z][a-z0-9_]{0,31}$/D', $field ) || ! is_string( $key ) || strlen( $key ) > 96 || ! is_string( $state ) || ! in_array( $state, self::SOURCE_STATES, true ) || ! is_string( $undo ) || ! in_array( $undo, self::UNDO_RESULTS, true ) ) {
			return null;
		}

		if ( ! Canon::is_hash( $hash ) || Canon::hash( $raw['a'] ) !== $hash ) {
			return null;
		}

		return new self( $field, $raw['b'], $raw['a'], $key, $state, $undo );
	}
}
