<?php
/**
 * Rules about the length and structure of the body.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis;

/**
 * ANA-02 (content part) and ANA-05: how much there is, and how it is divided. The length rule asks more of a cornerstone
 * (a pillar page that is meant to be the most complete page of its subject). Rules that need the structure of the markup
 * (headings, images) stay silent when the markup could not be read.
 */
final class ContentRules {

	public const WORDS_GOOD        = 300;
	public const WORDS_WARN        = 150;
	public const WORDS_GOOD_CORNER = 900;
	public const WORDS_WARN_CORNER = 600;

	/**
	 * Words of text that one subheading is expected to cover.
	 */
	public const WORDS_PER_HEADING = 350;

	/**
	 * Runs the rules.
	 *
	 * @param Digest $digest The digest of the subject.
	 * @return list<Finding>
	 */
	public static function evaluate( Digest $digest ): array {
		$subject  = $digest->subject;
		$content  = $subject->content;
		$words    = $digest->words();
		$findings = array();

		$corner = $subject->is_cornerstone();
		$good   = $corner ? self::WORDS_GOOD_CORNER : self::WORDS_GOOD;
		$warn   = $corner ? self::WORDS_WARN_CORNER : self::WORDS_WARN;

		$findings[] = RuleCatalog::finding(
			'content_length',
			$words >= $good ? Finding::GOOD : ( $words >= $warn ? Finding::WARNING : Finding::PROBLEM ),
			array(
				'words'       => $words,
				'min'         => $good,
				'cornerstone' => $corner,
			)
		);

		if ( ! $content->parsed ) {
			return $findings;
		}

		$subheadings = count( array_filter( $content->headings, static fn ( array $heading ): bool => $heading['level'] >= 2 ) );

		if ( $words >= self::WORDS_GOOD ) {
			$needed = max( 1, intdiv( $words, self::WORDS_PER_HEADING ) );

			$findings[] = RuleCatalog::finding(
				'subheadings',
				$subheadings >= $needed ? Finding::GOOD : ( $subheadings >= 1 ? Finding::WARNING : Finding::PROBLEM ),
				array(
					'subheadings' => $subheadings,
					'needed'      => $needed,
					'words'       => $words,
				)
			);
		}

		if ( count( $content->headings ) >= 1 ) {
			$jumps = self::level_jumps( $content->headings );

			$findings[] = RuleCatalog::finding( 'heading_order', 0 === $jumps ? Finding::GOOD : Finding::WARNING, array( 'jumps' => $jumps ) );

			$empty = count( array_filter( $content->headings, static fn ( array $heading ): bool => '' === $heading['text'] ) );

			$findings[] = RuleCatalog::finding( 'empty_headings', 0 === $empty ? Finding::GOOD : Finding::WARNING, array( 'empty' => $empty ) );
		}

		$h1 = count( array_filter( $content->headings, static fn ( array $heading ): bool => 1 === $heading['level'] ) );

		$findings[] = RuleCatalog::finding( 'h1_in_content', 0 === $h1 ? Finding::GOOD : Finding::WARNING, array( 'count' => $h1 ) );

		if ( $words >= self::WORDS_GOOD ) {
			$images = count( $content->images ) + ( null === $subject->featured_alt ? 0 : 1 );

			$findings[] = RuleCatalog::finding( 'images_present', $images >= 1 ? Finding::GOOD : Finding::WARNING, array( 'images' => $images ) );
		}

		return $findings;
	}

	/**
	 * How many times the heading level goes down by more than one step (h2 to h4). The page title is the h1, so the first
	 * heading is compared with level 1.
	 *
	 * @param array<int, array{level: int, text: string}> $headings The headings, in order.
	 */
	public static function level_jumps( array $headings ): int {
		$previous = 1;
		$jumps    = 0;

		foreach ( $headings as $heading ) {
			if ( $heading['level'] > $previous + 1 ) {
				++$jumps;
			}

			$previous = $heading['level'];
		}

		return $jumps;
	}
}
