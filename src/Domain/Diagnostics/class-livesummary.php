<?php
/**
 * Counts of the live (HTTP phase) rules over a number of observed objects.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Diagnostics;

use MagneroSEO\Domain\Analysis\Audit\AuditCatalog;

/**
 * For each live rule: how many observed objects ended in ATTENTION, INCONCLUSIVE, UNAVAILABLE or PASS (the worst status of the rule's findings for the object), with a few example
 * post IDs of the ones that need attention, how many objects were observed in all, how many findings were left out because an administrator ignored them, and how many objects
 * were left out of the observation (no longer public, not supported, no right: never observed, never counted as passed). Bounded: at most one entry per live rule and
 * Limits::SAMPLES ids per rule, whatever the size of the site. It is the HTTP counterpart of the counts of the stored audit (AuditSummary) and is kept apart from them on
 * purpose: a stored count and an observed count are different evidence.
 *
 * Stored as {"o":objects,"k":skipped,"g":ignored,"r":{"live_canonical":[attention,inconclusive,unavailable,pass]},"s":{"live_canonical":[12,40]}}.
 */
final class LiveSummary {

	private const MAX = 2000000000;

	/**
	 * Creates the summary; blank() and from_array() are the way in.
	 *
	 * @param int                            $objects Objects observed.
	 * @param int                            $skipped Objects left out.
	 * @param int                            $ignored Findings left out because they are ignored.
	 * @param array<string, array<int, int>> $rules   Counts by rule: attention, inconclusive, unavailable, pass.
	 * @param array<string, array<int, int>> $samples Example post IDs of the attention findings, by rule.
	 */
	private function __construct(
		public readonly int $objects,
		public readonly int $skipped,
		public readonly int $ignored,
		public readonly array $rules,
		public readonly array $samples,
	) {
	}

	/**
	 * A summary of nothing.
	 */
	public static function blank(): self {
		return new self( 0, 0, 0, array(), array() );
	}

	/**
	 * The same summary with one more observed object.
	 *
	 * @param int       $post_id  The post ID.
	 * @param Finding[] $findings Its findings (the ignored ones already left out).
	 * @param int       $ignored  How many of its findings were left out as ignored.
	 */
	public function with_object( int $post_id, array $findings, int $ignored = 0 ): self {
		$rules   = $this->rules;
		$samples = $this->samples;

		foreach ( Consistency::by_rule( $findings ) as $rule => $status ) {
			if ( AuditCatalog::PHASE_HTTP !== AuditCatalog::phase( $rule ) ) {
				continue;
			}

			$row = $rules[ $rule ] ?? array( 0, 0, 0, 0 );
			$at  = match ( $status ) {
				Status::ATTENTION => 0,
				Status::INCONCLUSIVE => 1,
				Status::UNAVAILABLE => 2,
				default => 3,
			};

			$row[ $at ]     = min( self::MAX, $row[ $at ] + 1 );
			$rules[ $rule ] = $row;

			if ( Status::ATTENTION === $status && count( $samples[ $rule ] ?? array() ) < Limits::SAMPLES ) {
				$samples[ $rule ][] = $post_id;
			}
		}

		return new self( min( self::MAX, $this->objects + 1 ), $this->skipped, min( self::MAX, $this->ignored + max( 0, $ignored ) ), $rules, $samples );
	}

	/**
	 * The same summary with one more object that was left out.
	 */
	public function with_skipped(): self {
		return new self( $this->objects, min( self::MAX, $this->skipped + 1 ), $this->ignored, $this->rules, $this->samples );
	}

	/**
	 * The two summaries added together; the example ids of this one come first.
	 *
	 * @param self $other The summary to add.
	 */
	public function merge( self $other ): self {
		$rules   = $this->rules;
		$samples = $this->samples;

		foreach ( $other->rules as $rule => $row ) {
			$mine = $rules[ $rule ] ?? array( 0, 0, 0, 0 );

			foreach ( array( 0, 1, 2, 3 ) as $at ) {
				$mine[ $at ] = min( self::MAX, $mine[ $at ] + $row[ $at ] );
			}

			$rules[ $rule ] = $mine;
		}

		foreach ( $other->samples as $rule => $ids ) {
			$samples[ $rule ] = array_slice( array_values( array_unique( array_merge( $samples[ $rule ] ?? array(), $ids ) ) ), 0, Limits::SAMPLES );
		}

		return new self( min( self::MAX, $this->objects + $other->objects ), min( self::MAX, $this->skipped + $other->skipped ), min( self::MAX, $this->ignored + $other->ignored ), $rules, $samples );
	}

	/**
	 * How many objects ended in a status for a rule (0 for a rule nothing was observed for).
	 *
	 * @param string $rule   A live rule id.
	 * @param string $status A Status word.
	 */
	public function count_of( string $rule, string $status ): int {
		$row = $this->rules[ $rule ] ?? array( 0, 0, 0, 0 );

		return match ( $status ) {
			Status::ATTENTION => $row[0],
			Status::INCONCLUSIVE => $row[1],
			Status::UNAVAILABLE => $row[2],
			Status::PASS => $row[3],
			default => 0,
		};
	}

	/**
	 * The total of a status over every rule (an object with two rules in attention counts twice).
	 *
	 * @param string $status A Status word.
	 */
	public function total_of( string $status ): int {
		$sum = 0;

		foreach ( array_keys( $this->rules ) as $rule ) {
			$sum += $this->count_of( (string) $rule, $status );
		}

		return $sum;
	}

	/**
	 * The stored form.
	 *
	 * @return array{o: int, k: int, g: int, r: array<string, array<int, int>>, s: array<string, array<int, int>>}
	 */
	public function to_array(): array {
		return array(
			'o' => $this->objects,
			'k' => $this->skipped,
			'g' => $this->ignored,
			'r' => $this->rules,
			's' => $this->samples,
		);
	}

	/**
	 * A summary read from its stored form, or null when the value is not exactly that form.
	 *
	 * @param mixed $raw The decoded value.
	 */
	public static function from_array( mixed $raw ): ?self {
		if ( ! is_array( $raw ) || array( 'o', 'k', 'g', 'r', 's' ) !== array_keys( $raw ) || ! self::whole( $raw['o'] ) || ! self::whole( $raw['k'] ) || ! self::whole( $raw['g'] ) || ! is_array( $raw['r'] ) || ! is_array( $raw['s'] ) ) {
			return null;
		}

		if ( count( $raw['r'] ) > AuditCatalog::MAX_RULES || count( $raw['s'] ) > AuditCatalog::MAX_RULES ) {
			return null;
		}

		$rules = array();

		foreach ( $raw['r'] as $rule => $row ) {
			if ( ! is_string( $rule ) || AuditCatalog::PHASE_HTTP !== AuditCatalog::phase( $rule ) || ! is_array( $row ) || ! array_is_list( $row ) || 4 !== count( $row ) ) {
				return null;
			}

			foreach ( $row as $value ) {
				if ( ! self::whole( $value ) ) {
					return null;
				}
			}

			$rules[ $rule ] = $row;
		}

		$samples = array();

		foreach ( $raw['s'] as $rule => $ids ) {
			if ( ! is_string( $rule ) || ! isset( $rules[ $rule ] ) || ! is_array( $ids ) || ! array_is_list( $ids ) || count( $ids ) > Limits::SAMPLES ) {
				return null;
			}

			foreach ( $ids as $id ) {
				if ( ! is_int( $id ) || $id < 1 || $id > self::MAX ) {
					return null;
				}
			}

			$samples[ $rule ] = $ids;
		}

		return new self( $raw['o'], $raw['k'], $raw['g'], $rules, $samples );
	}

	/**
	 * Whether a value is a whole number from 0 to the largest count.
	 *
	 * @param mixed $value The value.
	 */
	private static function whole( mixed $value ): bool {
		return is_int( $value ) && $value >= 0 && $value <= self::MAX;
	}
}
