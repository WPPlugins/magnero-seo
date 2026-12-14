<?php
/**
 * Progress journal of the explicit migration.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Migration;

/**
 * Progress of the explicit migration: the stage and the cursor inside it, plus counters. This is all the
 * journal keeps: states, codes, counts and a cursor. Never stored content, URLs, passwords, tokens or nonces.
 */
final class Checkpoint {

	public const VERSION = 1;

	/**
	 * The stage value of a pass that walked every stage.
	 */
	public const DONE = 'done';

	/**
	 * Every key a v1 checkpoint has, and no other: a document with one more key was written by something that
	 * knows more than this class, and saving it back would silently drop that key.
	 */
	private const KEYS = array( 'v', 'stage', 'cursor', 'migrated', 'current', 'blocked', 'codes' );

	/**
	 * Creates a checkpoint; fresh(), at() and from_stored() are the public way in.
	 *
	 * @param string             $stage    Current stage name: empty when fresh, done when finished.
	 * @param int                $cursor   Position inside the stage.
	 * @param int                $migrated Documents converted so far.
	 * @param int                $current  Documents found already current.
	 * @param int                $blocked  Documents left untouched.
	 * @param array<string, int> $codes    Blocked documents per reason code.
	 */
	private function __construct(
		public readonly string $stage,
		public readonly int $cursor,
		public readonly int $migrated,
		public readonly int $current,
		public readonly int $blocked,
		public readonly array $codes,
	) {
	}

	/**
	 * Nothing walked yet (an empty stage).
	 */
	public static function fresh(): self {
		return new self( '', 0, 0, 0, 0, array() );
	}

	/**
	 * A checkpoint at a position, codes sorted.
	 *
	 * @param string             $stage    Current stage name.
	 * @param int                $cursor   Position inside the stage.
	 * @param int                $migrated Documents converted so far.
	 * @param int                $current  Documents found already current.
	 * @param int                $blocked  Documents left untouched.
	 * @param array<string, int> $codes    Blocked documents per reason code.
	 */
	public static function at( string $stage, int $cursor, int $migrated, int $current, int $blocked, array $codes ): self {
		ksort( $codes );

		return new self( $stage, $cursor, $migrated, $current, $blocked, $codes );
	}

	/**
	 * Nothing stored.
	 */
	public const STATE_ABSENT = 'absent';

	/**
	 * A well-formed checkpoint of this version.
	 */
	public const STATE_CURRENT = 'current';

	/**
	 * Stored by a newer version (its "v" is above this build's); it is not this build's to read or overwrite.
	 */
	public const STATE_NEWER = 'newer';

	/**
	 * Stored, but not a checkpoint of this version (unknown shape or extra keys, damaged values, not a document).
	 */
	public const STATE_INVALID = 'invalid';

	/**
	 * A data version that is older than the one this build writes (and is a plain whole number).
	 */
	public const STATE_OLDER = 'older';

	/**
	 * What a stored checkpoint value is. The migration refuses to run over anything that is not absent or
	 * current: from_stored() below turns every unrecognised value into a fresh checkpoint, which is fine for
	 * reading and exactly wrong for deciding whether it may be overwritten.
	 *
	 * @param mixed $raw Stored checkpoint value, null when absent.
	 * @return self::STATE_ABSENT|self::STATE_CURRENT|self::STATE_NEWER|self::STATE_INVALID
	 */
	public static function inspect( mixed $raw ): string {
		if ( null === $raw ) {
			return self::STATE_ABSENT;
		}

		if ( ! is_array( $raw ) ) {
			return self::STATE_INVALID;
		}

		$version = $raw['v'] ?? null;

		if ( is_int( $version ) && $version > self::VERSION ) {
			return self::STATE_NEWER;
		}

		return self::parse( $raw ) === null ? self::STATE_INVALID : self::STATE_CURRENT;
	}

	/**
	 * What a stored data version marker is, as WordPress hands it back: options come back as strings, so an
	 * integer and its plain decimal text ("1", "77") are the same marker, while anything else (a decimal, a
	 * sign, a space, a leading zero, text, an array, a boolean) is not a version at all.
	 *
	 * @param mixed $raw       Stored data version value, null when absent.
	 * @param int   $supported The data version this build reads and writes.
	 * @return self::STATE_ABSENT|self::STATE_CURRENT|self::STATE_OLDER|self::STATE_NEWER|self::STATE_INVALID
	 */
	public static function inspect_data_version( mixed $raw, int $supported ): string {
		if ( null === $raw ) {
			return self::STATE_ABSENT;
		}

		if ( is_string( $raw ) && preg_match( '/^(?:0|[1-9][0-9]{0,8})$/D', $raw ) === 1 ) {
			$raw = (int) $raw;
		}

		if ( ! is_int( $raw ) || $raw < 0 ) {
			return self::STATE_INVALID;
		}

		if ( $raw === $supported ) {
			return self::STATE_CURRENT;
		}

		return $raw < $supported ? self::STATE_OLDER : self::STATE_NEWER;
	}

	/**
	 * Reads a saved value for display or resuming. Anything that is not exactly a checkpoint of this version
	 * reads as a fresh one; use inspect() to tell "nothing there" from "something this build must not touch".
	 *
	 * @param mixed $raw Stored checkpoint value, any type.
	 */
	public static function from_stored( mixed $raw ): self {
		return is_array( $raw ) ? ( self::parse( $raw ) ?? self::fresh() ) : self::fresh();
	}

	/**
	 * Reads a stored value as a strict v1 checkpoint; null when it is anything else.
	 *
	 * @param array<array-key, mixed> $raw Stored checkpoint document.
	 */
	private static function parse( array $raw ): ?self {
		if ( ( $raw['v'] ?? null ) !== self::VERSION || array_diff_key( $raw, array_flip( self::KEYS ) ) !== array() ) {
			return null;
		}

		$stage = $raw['stage'] ?? null;
		$codes = $raw['codes'] ?? null;

		if ( ! is_string( $stage ) || preg_match( '/^[a-z_]{0,16}$/', $stage ) !== 1 || ! is_array( $codes ) ) {
			return null;
		}

		foreach ( array( 'cursor', 'migrated', 'current', 'blocked' ) as $counter ) {
			if ( ! is_int( $raw[ $counter ] ?? null ) || $raw[ $counter ] < 0 ) {
				return null;
			}
		}

		$clean = array();

		foreach ( $codes as $code => $count ) {
			if ( ! is_string( $code ) || preg_match( '/^[a-z_]{1,32}$/', $code ) !== 1 || ! is_int( $count ) || $count < 0 ) {
				return null;
			}

			$clean[ $code ] = $count;
		}

		return self::at( $stage, $raw['cursor'], $raw['migrated'], $raw['current'], $raw['blocked'], $clean );
	}

	/**
	 * The checkpoint as the array that is stored.
	 *
	 * @return array{v: int, stage: string, cursor: int, migrated: int, current: int, blocked: int, codes: array<string, int>}
	 */
	public function to_array(): array {
		return array(
			'v'        => self::VERSION,
			'stage'    => $this->stage,
			'cursor'   => $this->cursor,
			'migrated' => $this->migrated,
			'current'  => $this->current,
			'blocked'  => $this->blocked,
			'codes'    => $this->codes,
		);
	}

	/**
	 * Whether a pass has started.
	 */
	public function is_started(): bool {
		return '' !== $this->stage;
	}

	/**
	 * Whether the last pass walked every stage.
	 */
	public function is_done(): bool {
		return self::DONE === $this->stage;
	}

	/**
	 * A pass in progress (not fresh, not finished) at a stage that is not one of the given names. Fresh and
	 * finished are the two valid resting states and are never "unknown".
	 *
	 * @param string[] $names The stage names of the migration that would resume it.
	 */
	public function names_unknown_stage( array $names ): bool {
		return $this->is_started() && ! $this->is_done() && ! in_array( $this->stage, $names, true );
	}
}
