<?php
/**
 * Rules about the focus keyphrase: where it is, how often, and whether another page uses it.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis;

/**
 * ANA-01 and ANA-08. Every rule here needs a focus keyphrase; without one only a hint (`keyphrase_set`) is reported and no
 * keyword rule counts towards the score.
 *
 * What counts as the keyphrase being "in" a text: every word of the phrase, in order, next to each other, matched by
 * KeywordMatcher (the letter I in all its Turkish forms, the case, and for Turkish content a suffix behind the stem). Density
 * is the share of the words of the body that the occurrences take up. These are heuristics: they say whether the usual
 * places carry the phrase, not whether the page is good or will rank.
 */
final class KeywordRules {

	public const DENSITY_MIN_WORDS  = 50;
	public const DENSITY_LOW        = 0.5;
	public const DENSITY_HIGH       = 2.5;
	public const DENSITY_STUFFING   = 3.5;
	public const INTRO_WORDS        = 100;
	public const INTRO_MIN_WORDS    = 30;
	public const SEGMENTS           = 5;
	public const SEGMENTS_MIN_WORDS = 300;

	/**
	 * Runs the rules.
	 *
	 * @param Digest $digest The digest of the subject.
	 * @return list<Finding>
	 */
	public static function evaluate( Digest $digest ): array {
		$subject = $digest->subject;
		$primary = $subject->focus?->primary;

		if ( null === $primary ) {
			return array( RuleCatalog::finding( 'keyphrase_set', Finding::INFO, array( 'set' => false ) ) );
		}

		$turkish  = $digest->turkish;
		$findings = array( RuleCatalog::finding( 'keyphrase_set', Finding::INFO, array( 'set' => true ) ) );

		$in_seo  = KeywordMatcher::contains( $subject->seo_title, $primary, $turkish );
		$in_post = KeywordMatcher::contains( $subject->title, $primary, $turkish );

		$findings[] = RuleCatalog::finding(
			'keyword_in_title',
			$in_seo ? Finding::GOOD : ( $in_post ? Finding::WARNING : Finding::PROBLEM ),
			array(
				'in_seo_title'  => $in_seo,
				'in_post_title' => $in_post,
			)
		);

		$findings[] = RuleCatalog::finding(
			'keyword_in_description',
			KeywordMatcher::contains( $subject->description, $primary, $turkish ) ? Finding::GOOD : Finding::WARNING,
			array( 'description_empty' => '' === $subject->description )
		);

		$slug = self::slug_match( $subject->slug, $primary );

		if ( '' !== $subject->slug ) {
			$findings[] = RuleCatalog::finding(
				'keyword_in_slug',
				$slug['matched'] === $slug['words'] ? Finding::GOOD : ( $slug['matched'] > 0 ? Finding::WARNING : Finding::PROBLEM ),
				$slug
			);
		}

		$words = $digest->words();

		if ( $words >= self::INTRO_MIN_WORDS ) {
			$intro = array_slice( $digest->keys, 0, self::INTRO_WORDS );

			$findings[] = RuleCatalog::finding(
				'keyword_in_intro',
				array() !== KeywordMatcher::find( $intro, $primary, $turkish ) ? Finding::GOOD : Finding::WARNING,
				array( 'intro_words' => count( $intro ) )
			);
		}

		$found = KeywordMatcher::find( $digest->keys, $primary, $turkish );

		if ( $words >= self::DENSITY_MIN_WORDS ) {
			$findings[] = self::density( $found, $primary, $words );
		}

		if ( $words >= self::SEGMENTS_MIN_WORDS ) {
			$findings[] = self::distribution( $found, $words );
		}

		return array_merge( $findings, self::placements( $digest, $primary ), self::secondary( $digest ), self::reuse( $subject ) );
	}

	/**
	 * The density finding.
	 *
	 * @param array<int, array{position: int, kind: string}> $found   Occurrences of the focus keyphrase.
	 * @param Keyphrase                                      $primary The focus keyphrase.
	 * @param int                                            $words   Words of the body.
	 */
	private static function density( array $found, Keyphrase $primary, int $words ): Finding {
		$count   = count( $found );
		$exact   = count( array_filter( $found, static fn ( array $hit ): bool => 'exact' === $hit['kind'] ) );
		$density = round( $count * $primary->size() / max( 1, $words ) * 100, 1 );

		if ( 0 === $count ) {
			$status = Finding::PROBLEM;
		} elseif ( $density < self::DENSITY_LOW ) {
			$status = Finding::WARNING;
		} elseif ( $density <= self::DENSITY_HIGH ) {
			$status = Finding::GOOD;
		} elseif ( $density <= self::DENSITY_STUFFING ) {
			$status = Finding::WARNING;
		} else {
			$status = Finding::PROBLEM;
		}

		return RuleCatalog::finding(
			'keyword_density',
			$status,
			array(
				'count'     => $count,
				'exact'     => $exact,
				'inflected' => $count - $exact,
				'density'   => $density,
			)
		);
	}

	/**
	 * The distribution finding: how many of five equal parts of the body carry the phrase.
	 *
	 * @param array<int, array{position: int, kind: string}> $found Occurrences of the focus keyphrase.
	 * @param int                                            $words Words of the body.
	 */
	private static function distribution( array $found, int $words ): Finding {
		$hit = array();

		foreach ( $found as $occurrence ) {
			$hit[ intdiv( $occurrence['position'] * self::SEGMENTS, max( 1, $words ) ) ] = true;
		}

		$segments = count( $hit );

		return RuleCatalog::finding(
			'keyword_distribution',
			$segments >= 3 ? Finding::GOOD : ( 2 === $segments ? Finding::WARNING : Finding::PROBLEM ),
			array(
				'segments_with' => $segments,
				'segments'      => self::SEGMENTS,
			)
		);
	}

	/**
	 * The findings about headings and image alt texts.
	 *
	 * @param Digest    $digest  The digest of the subject.
	 * @param Keyphrase $primary The focus keyphrase.
	 * @return list<Finding>
	 */
	private static function placements( Digest $digest, Keyphrase $primary ): array {
		$content  = $digest->subject->content;
		$findings = array();

		if ( ! $content->parsed ) {
			return $findings;
		}

		$headings = array_filter( $content->headings, static fn ( array $heading ): bool => $heading['level'] >= 2 );

		if ( array() !== $headings ) {
			$with = count( array_filter( $headings, fn ( array $heading ): bool => KeywordMatcher::contains( $heading['text'], $primary, $digest->turkish ) ) );

			$findings[] = RuleCatalog::finding(
				'keyword_in_headings',
				$with > 0 ? Finding::GOOD : Finding::WARNING,
				array(
					'headings'       => count( $headings ),
					'with_keyphrase' => $with,
				)
			);
		}

		$alts = array_filter( array_map( static fn ( ContentImage $image ): string => $image->alt ?? '', $content->images ), static fn ( string $alt ): bool => '' !== $alt );

		if ( array() !== $alts ) {
			$with = count( array_filter( $alts, fn ( string $alt ): bool => KeywordMatcher::contains( $alt, $primary, $digest->turkish ) ) );

			$findings[] = RuleCatalog::finding(
				'keyword_in_image_alt',
				$with > 0 ? Finding::GOOD : Finding::WARNING,
				array(
					'images_with_alt' => count( $alts ),
					'with_keyphrase'  => $with,
				)
			);
		}

		return $findings;
	}

	/**
	 * The finding about the additional keyphrases.
	 *
	 * @param Digest $digest The digest of the subject.
	 * @return list<Finding>
	 */
	private static function secondary( Digest $digest ): array {
		$subject = $digest->subject;

		if ( null === $subject->focus || array() === $subject->focus->extra ) {
			return array();
		}

		$present = array();
		$missing = array();

		foreach ( $subject->focus->extra as $position => $phrase ) {
			if ( KeywordMatcher::find( $digest->keys, $phrase, $digest->turkish ) !== array() || KeywordMatcher::contains( $subject->seo_title . ' ' . $subject->description, $phrase, $digest->turkish ) ) {
				$present[] = $position + 1;
			} else {
				$missing[] = $position + 1;
			}
		}

		$found = count( $present );
		$total = count( $subject->focus->extra );

		// The positions (1 to 4, as the editor lists them) say which additional keyphrases appear and which do not, as numbers only: no keyphrase is stored in a result.
		return array(
			RuleCatalog::finding(
				'secondary_keyphrases',
				$found === $total ? Finding::GOOD : ( $found > 0 ? Finding::WARNING : Finding::PROBLEM ),
				array(
					'total'      => $total,
					'found'      => $found,
					'found_at'   => $present,
					'missing_at' => $missing,
				)
			),
		);
	}

	/**
	 * The finding about other pages that use the same focus keyphrase.
	 *
	 * @param Subject $subject The subject.
	 * @return list<Finding>
	 */
	private static function reuse( Subject $subject ): array {
		if ( null === $subject->reuse ) {
			return array();
		}

		$count    = count( $subject->reuse );
		$complete = false !== $subject->reuse_complete;

		if ( 0 === $count && $complete ) {
			return array( RuleCatalog::finding( 'keyword_reuse', Finding::GOOD, array( 'count' => 0 ) ) );
		}

		// A look-up that stopped before the end of the candidates and found nothing cannot say that no other page uses the keyphrase: it says nothing, and the hint says why.
		if ( 0 === $count ) {
			return array( RuleCatalog::finding( 'reuse_scope', Finding::INFO, array( 'state' => 'partial' ) ) );
		}

		// The result is stored and shared: it holds the NUMBER of other public pages only, never their IDs, titles or keyphrases (ANA-08). Who may see which pages is decided when
		// a person asks (see AnalysisService::reuse()), for that person.
		return array(
			RuleCatalog::finding(
				'keyword_reuse',
				$count >= 3 ? Finding::PROBLEM : Finding::WARNING,
				array(
					'count'    => $count,
					'complete' => $complete,
					'scope'    => 'public',
				)
			),
		);
	}

	/**
	 * How many words of the phrase appear among the words of the address. A slug has no accents, so both sides are compared
	 * as ASCII.
	 *
	 * @param string    $slug    The post name.
	 * @param Keyphrase $primary The focus keyphrase.
	 * @return array{matched: int, words: int}
	 */
	private static function slug_match( string $slug, Keyphrase $primary ): array {
		$parts   = preg_split( '/[^a-z0-9]+/', Fold::ascii( $slug ), -1, PREG_SPLIT_NO_EMPTY );
		$parts   = false === $parts ? array() : $parts;
		$matched = 0;

		$words = array_unique( array_map( array( Fold::class, 'ascii' ), $primary->words ) );

		foreach ( $words as $word ) {
			if ( in_array( preg_replace( '/[^a-z0-9]+/', '', $word ), $parts, true ) ) {
				++$matched;
			}
		}

		return array(
			'matched' => $matched,
			'words'   => count( $words ),
		);
	}
}
