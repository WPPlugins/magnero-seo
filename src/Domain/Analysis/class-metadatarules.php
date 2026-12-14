<?php
/**
 * Rules about the title, description and address of a post.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis;

use MagneroSEO\Domain\Text;

/**
 * ANA-02, metadata part: the lengths of what the head prints. These are the lengths in characters (code points; an emoji
 * is one), which is a rule of thumb for what a search result shows, not a measure of pixels.
 */
final class MetadataRules {

	public const TITLE_GOOD_MIN = 30;
	public const TITLE_GOOD_MAX = 60;
	public const TITLE_WARN_MIN = 15;
	public const TITLE_WARN_MAX = 70;
	public const DESC_GOOD_MIN  = 70;
	public const DESC_GOOD_MAX  = 160;
	public const DESC_WARN_MIN  = 30;
	public const DESC_WARN_MAX  = 200;
	public const SLUG_GOOD_MAX  = 75;

	/**
	 * Runs the rules.
	 *
	 * @param Digest $digest The digest of the subject.
	 * @return list<Finding>
	 */
	public static function evaluate( Digest $digest ): array {
		$subject  = $digest->subject;
		$findings = array();

		$length = Text::length( $subject->seo_title );

		$findings[] = RuleCatalog::finding(
			'seo_title_length',
			self::band( $length, self::TITLE_GOOD_MIN, self::TITLE_GOOD_MAX, self::TITLE_WARN_MIN, self::TITLE_WARN_MAX ),
			array(
				'length' => $length,
				'min'    => self::TITLE_GOOD_MIN,
				'max'    => self::TITLE_GOOD_MAX,
			)
		);

		$length = Text::length( $subject->description );

		$findings[] = RuleCatalog::finding(
			'meta_description_length',
			self::band( $length, self::DESC_GOOD_MIN, self::DESC_GOOD_MAX, self::DESC_WARN_MIN, self::DESC_WARN_MAX ),
			array(
				'length' => $length,
				'min'    => self::DESC_GOOD_MIN,
				'max'    => self::DESC_GOOD_MAX,
			)
		);

		$slug = Text::length( $subject->slug );

		if ( $slug > 0 ) {
			$findings[] = RuleCatalog::finding(
				'slug_length',
				$slug <= self::SLUG_GOOD_MAX ? Finding::GOOD : Finding::WARNING,
				array(
					'length' => $slug,
					'max'    => self::SLUG_GOOD_MAX,
				)
			);
		}

		return $findings;
	}

	/**
	 * The status of a length: good inside the good band, warning inside the wider one, problem outside it.
	 *
	 * @param int $length   Length in characters.
	 * @param int $good_min Smallest good length.
	 * @param int $good_max Largest good length.
	 * @param int $warn_min Smallest length that is only a warning.
	 * @param int $warn_max Largest length that is only a warning.
	 */
	public static function band( int $length, int $good_min, int $good_max, int $warn_min, int $warn_max ): string {
		if ( $length >= $good_min && $length <= $good_max ) {
			return Finding::GOOD;
		}

		return $length >= $warn_min && $length <= $warn_max ? Finding::WARNING : Finding::PROBLEM;
	}
}
