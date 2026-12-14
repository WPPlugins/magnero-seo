<?php
/**
 * The bounded diagnostics of one build.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\SpecialSitemaps;

/**
 * What a source says about the posts it looked at and did not list: a fixed word for each reason (never a message, a value or an address), counted, with
 * the first few cases as samples (the code, the post ID and the field when there is one). It is bounded on purpose: it counts every case but keeps at
 * most Limits::DIAGNOSTIC_SAMPLES samples and at most 64 different words, so a site with a million posts that all miss the same field cannot make
 * a big answer. Mutable: one report belongs to one build.
 */
final class Report {

	/**
	 * Most different words counted.
	 */
	private const MAX_WORDS = 64;

	/**
	 * The word of a case that was counted after the table of words was full.
	 */
	public const OTHER = 'other';

	/**
	 * How many times each word was seen.
	 *
	 * @var array<string, int>
	 */
	private array $counts = array();

	/**
	 * The first cases.
	 *
	 * @var array<int, array{code: string, post_id: int, field: string}>
	 */
	private array $samples = array();

	/**
	 * How many cases were added.
	 *
	 * @var int
	 */
	private int $total = 0;

	/**
	 * Adds one case.
	 *
	 * @param string $code    A fixed word of lower case letters, digits and underscores, at most 40 characters.
	 * @param int    $post_id The post, 0 for a case that is not about one post.
	 * @param string $field   The field the case is about, empty for none.
	 */
	public function add( string $code, int $post_id = 0, string $field = '' ): void {
		if ( 1 !== preg_match( '/\A[a-z0-9_]{1,40}\z/', $code ) ) {
			$code = self::OTHER;
		}

		if ( ! isset( $this->counts[ $code ] ) && count( $this->counts ) >= self::MAX_WORDS ) {
			$code = self::OTHER;
		}

		$this->counts[ $code ] = ( $this->counts[ $code ] ?? 0 ) + 1;
		++$this->total;

		if ( count( $this->samples ) < Limits::DIAGNOSTIC_SAMPLES ) {
			$this->samples[] = array(
				'code'    => $code,
				'post_id' => max( 0, $post_id ),
				'field'   => 1 === preg_match( '/\A[a-z0-9_.]{0,60}\z/', $field ) ? $field : '',
			);
		}
	}

	/**
	 * How many cases were added.
	 */
	public function total(): int {
		return $this->total;
	}

	/**
	 * How many times each word was seen.
	 *
	 * @return array<string, int>
	 */
	public function counts(): array {
		return $this->counts;
	}

	/**
	 * The first cases.
	 *
	 * @return array<int, array{code: string, post_id: int, field: string}>
	 */
	public function samples(): array {
		return $this->samples;
	}

	/**
	 * The report as plain data.
	 *
	 * @return array{total: int, counts: array<string, int>, samples: array<int, array{code: string, post_id: int, field: string}>}
	 */
	public function to_array(): array {
		return array(
			'total'   => $this->total,
			'counts'  => $this->counts,
			'samples' => $this->samples,
		);
	}
}
