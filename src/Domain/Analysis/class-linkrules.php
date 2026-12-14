<?php
/**
 * Rules about the links and the images of the body.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis;

use MagneroSEO\Domain\Analysis\Links\AnchorQuality;
use MagneroSEO\Domain\Analysis\Links\ImageAudit;
use MagneroSEO\Domain\Analysis\Links\LinkClass;
use MagneroSEO\Domain\Analysis\Links\LinkClassifier;

/**
 * ANA-02, link and image part. The links of the body are classified from their address alone (see LinkClassifier): this
 * says how many lead into the site and out of it, and whether their anchor texts tell anything. The images are judged by
 * the same inventory the image report uses (ImageAudit). Nothing is fetched: a link is not checked for being alive.
 */
final class LinkRules {

	/**
	 * Words below which the link rules stay silent: a note is not expected to link.
	 */
	public const MIN_WORDS = 150;

	/**
	 * Words above which an external link is a good sign of sources.
	 */
	public const MIN_WORDS_EXTERNAL = 300;

	/**
	 * Runs the rules.
	 *
	 * @param Digest $digest The digest of the subject.
	 * @return list<Finding>
	 */
	public static function evaluate( Digest $digest ): array {
		$subject = $digest->subject;
		$content = $subject->content;
		$words   = $digest->words();

		if ( ! $content->parsed ) {
			return array();
		}

		$findings = array();
		$internal = 0;
		$external = 0;
		$anchors  = array(
			'empty'   => 0,
			'generic' => 0,
			'url'     => 0,
			'long'    => 0,
		);
		$judged   = 0;

		foreach ( $content->links as $link ) {
			$class = LinkClassifier::classify( $link->href, $subject->url, $subject->home_url );

			if ( ! $class->is_page_link() ) {
				continue;
			}

			++$judged;

			if ( LinkClass::INTERNAL === $class->kind ) {
				++$internal;
			} else {
				++$external;
			}

			$problem = AnchorQuality::judge( $link->text );

			if ( null !== $problem ) {
				$anchors[ $problem ] = ( $anchors[ $problem ] ?? 0 ) + 1;
			}
		}

		if ( $words >= self::MIN_WORDS ) {
			$findings[] = RuleCatalog::finding(
				'internal_links',
				$internal >= 1 ? Finding::GOOD : Finding::WARNING,
				array(
					'internal' => $internal,
					'external' => $external,
				)
			);
		}

		if ( $words >= self::MIN_WORDS_EXTERNAL ) {
			$findings[] = RuleCatalog::finding( 'external_links', $external >= 1 ? Finding::GOOD : Finding::INFO, array( 'external' => $external ) );
		}

		if ( $judged > 0 ) {
			$bad   = array_sum( $anchors );
			$share = $bad / $judged;

			$findings[] = RuleCatalog::finding(
				'anchor_quality',
				0 === $bad ? Finding::GOOD : ( $share <= 0.25 ? Finding::WARNING : Finding::PROBLEM ),
				array(
					'links'   => $judged,
					'weak'    => (int) $bad,
					'empty'   => $anchors['empty'],
					'generic' => $anchors['generic'],
				)
			);
		}

		return array_merge( $findings, self::images( $content ) );
	}

	/**
	 * The finding about the alt text of the images of the body.
	 *
	 * @param ContentFacts $content The facts of the body.
	 * @return list<Finding>
	 */
	private static function images( ContentFacts $content ): array {
		if ( array() === $content->images ) {
			return array();
		}

		$missing    = 0;
		$weak       = 0;
		$decorative = 0;

		foreach ( $content->images as $image ) {
			$codes = ImageAudit::inspect( $image );

			if ( in_array( 'alt_empty', $codes, true ) ) {
				++$decorative;

				continue;
			}

			if ( in_array( 'alt_missing', $codes, true ) ) {
				++$missing;
			} elseif ( array() !== array_filter( $codes, array( ImageAudit::class, 'is_alt_problem' ) ) ) {
				++$weak;
			}
		}

		$judged = count( $content->images ) - $decorative;

		if ( $judged < 1 ) {
			return array();
		}

		$bad = $missing + $weak;

		return array(
			RuleCatalog::finding(
				'image_alt',
				0 === $bad ? Finding::GOOD : ( $bad * 2 <= $judged ? Finding::WARNING : Finding::PROBLEM ),
				array(
					'images'     => count( $content->images ),
					'missing'    => $missing,
					'weak'       => $weak,
					'decorative' => $decorative,
				)
			),
		);
	}
}
