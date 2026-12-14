<?php
/**
 * What is known about one topic, and how sure it is.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Notifications;

/**
 * The measured facts of one topic, as plain data, with the three things a reader of a number must be told:
 *
 *  - the state: CURRENT (measured from a source that is not older than the topic allows), STALE (measured, but the source is older than the topic allows: the numbers are exact for the time they were
 *    taken and say nothing about now) or UNKNOWN (nothing could be measured: the source is off, was never run, or could not be read). An unknown topic has no numbers, and it is never shown as zero;
 *  - the exact numbers (whole numbers, counted from the stored data, never estimated and never rounded) and the fixed codes (words of a closed list, never a text of a page, a path or an address);
 *  - the time of the source (when the audit finished, when a 404 was last seen: 0 when there is none) and the time of the measurement, and whether the source says it looked at everything (complete) or that
 *    something was not available to it.
 *
 * The reference is an opaque text that identifies the source event (the audit run) for the "already alerted" mark; it is never shown.
 */
final class TopicFacts {

	public const CURRENT = 'current';
	public const STALE   = 'stale';
	public const UNKNOWN = 'unknown';

	/**
	 * Creates the facts; make() and unknown() are the way in.
	 *
	 * @param string             $topic       The topic.
	 * @param string             $state       CURRENT, STALE or UNKNOWN.
	 * @param int                $source_at   The time of the source, 0 for none.
	 * @param int                $measured_at The time of the measurement.
	 * @param array<string, int> $numbers     The exact numbers by name.
	 * @param array<int, string> $codes       The fixed codes.
	 * @param bool               $complete    Whether the source says it looked at everything.
	 * @param string             $note        A fixed word that says why the state is what it is (empty for none).
	 * @param string             $ref         The opaque reference of the source event.
	 *
	 * @phpstan-param list<string> $codes
	 */
	private function __construct(
		public readonly string $topic,
		public readonly string $state,
		public readonly int $source_at,
		public readonly int $measured_at,
		public readonly array $numbers,
		public readonly array $codes,
		public readonly bool $complete,
		public readonly string $note,
		public readonly string $ref,
	) {
	}

	/**
	 * Facts that could not be measured.
	 *
	 * @param string $topic The topic.
	 * @param string $note  The fixed word that says why (a plain lower case word).
	 * @param int    $now   The time.
	 */
	public static function unknown( string $topic, string $note, int $now ): self {
		return new self( $topic, self::UNKNOWN, 0, max( 0, $now ), array(), array(), false, Shape::token( $note ) ? $note : 'unavailable', '' );
	}

	/**
	 * Facts that were measured. The state is CURRENT unless the source is older than $stale_after seconds (0: the topic never goes stale).
	 *
	 * @param string             $topic       The topic.
	 * @param int                $source_at   The time of the source, 0 for none.
	 * @param int                $measured_at The time of the measurement.
	 * @param array<string, int> $numbers     The exact numbers by name (names that are not plain words and negative numbers are left out).
	 * @param array<int, string> $codes       The fixed codes (anything that is not a plain word is left out).
	 * @param bool               $complete    Whether the source says it looked at everything.
	 * @param int                $stale_after Seconds after which the source is stale, 0 for never.
	 * @param string             $ref         The opaque reference of the source event.
	 *
	 * @phpstan-param list<string> $codes
	 */
	public static function make( string $topic, int $source_at, int $measured_at, array $numbers, array $codes, bool $complete, int $stale_after = 0, string $ref = '' ): self {
		$clean = array();

		foreach ( $numbers as $name => $value ) {
			if ( Shape::token( $name, Limits::WORD_CHARS ) && is_int( $value ) && $value >= 0 ) {
				$clean[ $name ] = $value;
			}
		}

		$words = array();

		foreach ( $codes as $code ) {
			if ( Shape::token( $code, Limits::WORD_CHARS ) && ! in_array( $code, $words, true ) ) {
				$words[] = $code;
			}
		}

		$state = $stale_after > 0 && $source_at > 0 && $measured_at - $source_at > $stale_after ? self::STALE : self::CURRENT;

		return new self( $topic, $state, max( 0, $source_at ), max( 0, $measured_at ), $clean, $words, $complete, '', substr( $ref, 0, 64 ) );
	}

	/**
	 * One number, null when it was not measured.
	 *
	 * @param string $name The name.
	 */
	public function number( string $name ): ?int {
		return $this->numbers[ $name ] ?? null;
	}

	/**
	 * Whether a code is among the codes.
	 *
	 * @param string $code The code.
	 */
	public function has_code( string $code ): bool {
		return in_array( $code, $this->codes, true );
	}

	/**
	 * Sixteen hexadecimal characters that identify these facts for the "already alerted" mark: the topic, the reference of the source event, the numbers and the codes, never the times.
	 */
	public function fingerprint(): string {
		$numbers = $this->numbers;
		$codes   = $this->codes;

		ksort( $numbers );
		sort( $codes );

		return substr( hash( 'sha256', $this->topic . "\0" . $this->ref . "\0" . implode( ',', array_map( static fn ( string $name, int $value ): string => $name . '=' . $value, array_keys( $numbers ), $numbers ) ) . "\0" . implode( ',', $codes ) ), 0, 16 );
	}

	/**
	 * The facts as plain data for a screen or a tool: nothing that is not a number, a code, a state or a time.
	 *
	 * @return array{topic: string, state: string, source_at: int, measured_at: int, numbers: array<string, int>, codes: list<string>, complete: bool, note: string}
	 */
	public function to_array(): array {
		return array(
			'topic'       => $this->topic,
			'state'       => $this->state,
			'source_at'   => $this->source_at,
			'measured_at' => $this->measured_at,
			'numbers'     => $this->numbers,
			'codes'       => $this->codes,
			'complete'    => $this->complete,
			'note'        => $this->note,
		);
	}
}
