<?php
/**
 * One result of one rule: status, weight and the evidence behind it.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis;

/**
 * What one rule found about one object. A finding carries the rule id, a status, the weight the rule has in the score
 * and the evidence the status rests on (numbers and short words, never a text excerpt of the content). The wording shown
 * to a person is not here: it is made from the id, the status and the evidence where it is displayed.
 *
 * Statuses: good, warning, problem. INFO is a hint that does not count towards the score (a rule that does not apply is
 * simply not reported). Evidence values are whole numbers, decimals, short words, booleans or short lists of whole
 * numbers, so a stored finding is small and cannot hold content.
 */
final class Finding {

	public const GOOD    = 'good';
	public const WARNING = 'warning';
	public const PROBLEM = 'problem';
	public const INFO    = 'info';

	/**
	 * The one-letter codes of the statuses in a stored document.
	 */
	private const CODES = array(
		self::GOOD    => 'g',
		self::WARNING => 'w',
		self::PROBLEM => 'p',
		self::INFO    => 'i',
	);

	/**
	 * Most evidence entries of a finding.
	 */
	private const MAX_EVIDENCE = 8;

	/**
	 * Creates a finding.
	 *
	 * @param string                                               $id       Rule id, lower-case words joined by underscores.
	 * @param string                                               $status   One of the status constants.
	 * @param int                                                  $weight   Weight of the rule in the score, 0 for none.
	 * @param array<string, int|float|string|bool|array<int, int>> $evidence The facts the status rests on.
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $status,
		public readonly int $weight = 0,
		public readonly array $evidence = array(),
	) {
	}

	/**
	 * The share of its weight a finding earns: good all of it, warning half, problem none. Info is not scored.
	 */
	public function factor(): float {
		return match ( $this->status ) {
			self::GOOD    => 1.0,
			self::WARNING => 0.5,
			default       => 0.0,
		};
	}

	/**
	 * Whether the finding counts towards the score.
	 */
	public function is_scored(): bool {
		return self::INFO !== $this->status && $this->weight > 0;
	}

	/**
	 * The stored form: {"i": id, "s": status code, "w": weight, "e": evidence}. Empty evidence is left out.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		$data = array(
			'i' => $this->id,
			's' => self::CODES[ $this->status ] ?? 'i',
			'w' => $this->weight,
		);

		if ( array() !== $this->evidence ) {
			$data['e'] = $this->evidence;
		}

		return $data;
	}

	/**
	 * A finding read back from its stored form, or null when the value is not exactly that form.
	 *
	 * @param mixed $raw Decoded value.
	 */
	public static function from_array( mixed $raw ): ?self {
		if ( ! is_array( $raw ) ) {
			return null;
		}

		$id     = $raw['i'] ?? null;
		$code   = $raw['s'] ?? null;
		$weight = Document::int( $raw['w'] ?? null, 0, 100 );

		if ( ! is_string( $id ) || 1 !== preg_match( '/^[a-z][a-z0-9_]{0,39}$/D', $id ) || ! is_string( $code ) || null === $weight ) {
			return null;
		}

		$status = array_search( $code, self::CODES, true );

		if ( ! is_string( $status ) ) {
			return null;
		}

		$evidence = self::evidence( $raw['e'] ?? array() );

		return null === $evidence ? null : new self( $id, $status, $weight, $evidence );
	}

	/**
	 * Validates stored evidence: at most 8 entries, short lower-case names, and only whole numbers, decimals, booleans,
	 * short texts or short lists of whole numbers as values.
	 *
	 * @param mixed $raw Decoded value.
	 * @return array<string, int|float|string|bool|list<int>>|null
	 */
	private static function evidence( mixed $raw ): ?array {
		if ( ! is_array( $raw ) || count( $raw ) > self::MAX_EVIDENCE ) {
			return null;
		}

		$evidence = array();

		foreach ( $raw as $name => $value ) {
			if ( ! is_string( $name ) || 1 !== preg_match( '/^[a-z][a-z0-9_]{0,23}$/D', $name ) ) {
				return null;
			}

			if ( is_int( $value ) || is_float( $value ) || is_bool( $value ) ) {
				$evidence[ $name ] = $value;
			} elseif ( is_string( $value ) && null !== Document::text( $value, 80 ) ) {
				$evidence[ $name ] = $value;
			} elseif ( is_array( $value ) && array_is_list( $value ) && count( $value ) <= 10 && array() === array_filter( $value, static fn ( mixed $item ): bool => ! is_int( $item ) ) ) {
				$evidence[ $name ] = $value;
			} else {
				return null;
			}
		}

		return $evidence;
	}
}
