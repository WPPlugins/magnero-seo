<?php
/**
 * Counts of the audit rules over a number of posts.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\Audit;

use MagneroSEO\Domain\Analysis\Document;

/**
 * How many posts broke each per-post rule, with a few example post ids per rule, how many posts were clean, how many findings were
 * ignored, and how many posts lacked an input a rule needs (a content analysis, a link scan, a complete link graph). Bounded: at
 * most one entry per rule and MAX_SAMPLES ids per rule, whatever the size of the site. Stored as
 * {"p":posts,"c":clean,"g":ignored,"r":{"rule":[count,[ids]]},"u":{"analysis":n,"links":n,"graph":n}}.
 */
final class AuditSummary {

	public const MAX_SAMPLES = 5;

	private const UNAVAILABLE = array( 'analysis', 'links', 'graph' );

	/**
	 * Creates the summary; blank() and from_array() are the way in.
	 *
	 * @param int                                                        $posts       Posts audited.
	 * @param int                                                        $clean       Posts that broke no rule.
	 * @param int                                                        $ignored     Findings that were left out because they are ignored.
	 * @param array<string, array{count: int, samples: array<int, int>}> $rules      Posts per rule, with example ids.
	 * @param array<string, int>                                         $unavailable Posts lacking an input, by name.
	 */
	private function __construct(
		public readonly int $posts,
		public readonly int $clean,
		public readonly int $ignored,
		public readonly array $rules,
		public readonly array $unavailable,
	) {
	}

	/**
	 * A summary of no posts.
	 */
	public static function blank(): self {
		return new self( 0, 0, 0, array(), array() );
	}

	/**
	 * The same summary with one more post.
	 *
	 * @param int      $post_id     Post id.
	 * @param string[] $rules       The per-post rules it breaks (ignored ones already left out).
	 * @param string[] $unavailable The inputs it lacks (see PostAudit::unavailable()).
	 * @param int      $ignored     How many of its findings were left out as ignored.
	 */
	public function with_post( int $post_id, array $rules, array $unavailable, int $ignored = 0 ): self {
		$counted = $this->rules;

		foreach ( array_unique( $rules ) as $rule ) {
			if ( ! AuditCatalog::has( $rule ) || AuditCatalog::SCOPE_POST !== AuditCatalog::scope( $rule ) ) {
				continue;
			}

			$entry = $counted[ $rule ] ?? array(
				'count'   => 0,
				'samples' => array(),
			);

			++$entry['count'];

			if ( count( $entry['samples'] ) < self::MAX_SAMPLES ) {
				$entry['samples'][] = $post_id;
			}

			$counted[ $rule ] = $entry;
		}

		$missing = $this->unavailable;

		foreach ( array_unique( $unavailable ) as $name ) {
			if ( in_array( $name, self::UNAVAILABLE, true ) ) {
				$missing[ $name ] = ( $missing[ $name ] ?? 0 ) + 1;
			}
		}

		return new self( $this->posts + 1, $this->clean + ( array() === $rules ? 1 : 0 ), $this->ignored + max( 0, $ignored ), $counted, $missing );
	}

	/**
	 * The two summaries added together; example ids of this one come first.
	 *
	 * @param self $other The summary to add.
	 */
	public function merge( self $other ): self {
		$rules = $this->rules;

		foreach ( $other->rules as $rule => $entry ) {
			$mine = $rules[ $rule ] ?? array(
				'count'   => 0,
				'samples' => array(),
			);

			$rules[ $rule ] = array(
				'count'   => $mine['count'] + $entry['count'],
				'samples' => array_slice( array_values( array_unique( array_merge( $mine['samples'], $entry['samples'] ) ) ), 0, self::MAX_SAMPLES ),
			);
		}

		$missing = $this->unavailable;

		foreach ( $other->unavailable as $name => $count ) {
			$missing[ $name ] = ( $missing[ $name ] ?? 0 ) + $count;
		}

		return new self( $this->posts + $other->posts, $this->clean + $other->clean, $this->ignored + $other->ignored, $rules, $missing );
	}

	/**
	 * How many posts broke a rule.
	 *
	 * @param string $rule Rule id.
	 */
	public function count_of( string $rule ): int {
		return $this->rules[ $rule ]['count'] ?? 0;
	}

	/**
	 * The number of findings by severity (a post with two warnings counts twice).
	 *
	 * @return array{critical: int, warning: int, info: int}
	 */
	public function severity_totals(): array {
		$totals = array(
			AuditCatalog::CRITICAL => 0,
			AuditCatalog::WARNING  => 0,
			AuditCatalog::INFO     => 0,
		);

		foreach ( $this->rules as $rule => $entry ) {
			$totals[ AuditCatalog::severity( $rule ) ] += $entry['count'];
		}

		return $totals;
	}

	/**
	 * The stored form.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		$rules = array();

		foreach ( $this->rules as $rule => $entry ) {
			$rules[ $rule ] = array( $entry['count'], $entry['samples'] );
		}

		return array(
			'p' => $this->posts,
			'c' => $this->clean,
			'g' => $this->ignored,
			'r' => (object) $rules,
			'u' => (object) $this->unavailable,
		);
	}

	/**
	 * A summary read from its stored form, or null when the value is not exactly that form.
	 *
	 * @param mixed $raw Decoded value.
	 */
	public static function from_array( mixed $raw ): ?self {
		if ( ! is_array( $raw ) ) {
			return null;
		}

		$posts   = Document::int( $raw['p'] ?? null, 0, 2000000000 );
		$clean   = Document::int( $raw['c'] ?? null, 0, 2000000000 );
		$ignored = Document::int( $raw['g'] ?? null, 0, 2000000000 );
		$stored  = $raw['r'] ?? null;
		$missing = $raw['u'] ?? null;

		if ( null === $posts || null === $clean || null === $ignored || ! is_array( $stored ) || ! is_array( $missing ) || count( $stored ) > AuditCatalog::MAX_RULES ) {
			return null;
		}

		$rules = array();

		foreach ( $stored as $rule => $entry ) {
			if ( ! is_string( $rule ) || ! AuditCatalog::has( $rule ) || AuditCatalog::SCOPE_POST !== AuditCatalog::scope( $rule ) || ! is_array( $entry ) || 2 !== count( $entry ) ) {
				return null;
			}

			$count   = Document::int( $entry[0] ?? null, 1, 2000000000 );
			$samples = $entry[1] ?? null;

			if ( null === $count || ! is_array( $samples ) || ! array_is_list( $samples ) || count( $samples ) > self::MAX_SAMPLES || array() !== array_filter( $samples, static fn ( mixed $id ): bool => null === Document::int( $id, 1, 2000000000 ) ) ) {
				return null;
			}

			$rules[ $rule ] = array(
				'count'   => $count,
				'samples' => $samples,
			);
		}

		$unavailable = array();

		foreach ( $missing as $name => $count ) {
			if ( ! in_array( $name, self::UNAVAILABLE, true ) || null === Document::int( $count, 1, 2000000000 ) ) {
				return null;
			}

			$unavailable[ (string) $name ] = $count;
		}

		return new self( $posts, $clean, $ignored, $rules, $unavailable );
	}
}
