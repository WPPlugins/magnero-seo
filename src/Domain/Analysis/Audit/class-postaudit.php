<?php
/**
 * The per-post audit rules.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\Audit;

/**
 * Decides which audit rules a post breaks, from its stored facts alone (ANA-06). A rule whose input is missing (no content analysis,
 * no link scan, an incomplete link graph) is not decided: it does not fire, and unavailable() says which inputs were missing so the
 * summary can say "not checked" instead of implying that the post passed.
 */
final class PostAudit {

	public const TITLE_MIN       = 15;
	public const TITLE_MAX       = 70;
	public const DESCRIPTION_MIN = 30;
	public const DESCRIPTION_MAX = 200;
	public const THIN_WORDS      = 150;

	/**
	 * The rules a post breaks, most important first.
	 *
	 * @param PostFacts $facts The post's stored facts.
	 * @return string[]
	 */
	public static function evaluate( PostFacts $facts ): array {
		$rules = array();

		if ( 0 === $facts->title_length ) {
			$rules[] = 'meta_title_missing';
		} elseif ( $facts->title_length < self::TITLE_MIN || $facts->title_length > self::TITLE_MAX ) {
			$rules[] = 'meta_title_length';
		}

		if ( 0 === $facts->description_length ) {
			$rules[] = 'meta_description_missing';
		} elseif ( $facts->description_length < self::DESCRIPTION_MIN || $facts->description_length > self::DESCRIPTION_MAX ) {
			$rules[] = 'meta_description_length';
		}

		if ( $facts->noindex ) {
			$rules[] = 'noindex_published';
		}

		if ( $facts->canonical_offsite ) {
			$rules[] = 'canonical_offsite';
		} elseif ( $facts->canonical_custom ) {
			$rules[] = 'canonical_custom';
		}

		if ( null !== $facts->words && $facts->words < self::THIN_WORDS ) {
			$rules[] = 'thin_content';
		}

		if ( 'problem' === $facts->analysis_label ) {
			$rules[] = 'analysis_problem';
		}

		if ( true === $facts->keyword_reused ) {
			$rules[] = 'keyword_reused';
		}

		if ( true === $facts->orphan ) {
			$rules[] = 'orphan';
		}

		$rules = array_merge( $rules, self::link_rules( $facts->links ) );

		return AuditCatalog::order( $rules );
	}

	/**
	 * The inputs a post lacks: 'analysis' without a stored content analysis, 'links' without a stored link scan, 'graph' when the link
	 * graph is not complete (the orphan rule cannot be decided).
	 *
	 * @param PostFacts $facts The post's stored facts.
	 * @return string[]
	 */
	public static function unavailable( PostFacts $facts ): array {
		$missing = array();

		if ( null === $facts->analysis_label ) {
			$missing[] = 'analysis';
		}

		if ( null === $facts->links ) {
			$missing[] = 'links';
		}

		if ( null === $facts->orphan ) {
			$missing[] = 'graph';
		}

		return $missing;
	}

	/**
	 * The rules of the stored link scan counters.
	 *
	 * @param array<string, int>|null $links The counters, null without a scan.
	 * @return string[]
	 */
	private static function link_rules( ?array $links ): array {
		if ( null === $links ) {
			return array();
		}

		$map = array(
			'ob' => 'link_target_not_public',
			'ou' => 'link_target_unknown',
			'on' => 'link_target_noindex',
			'or' => 'link_target_redirected',
			'aw' => 'link_text_weak',
			'ma' => 'image_alt_missing',
			'mw' => 'image_alt_weak',
		);

		$rules = array();

		foreach ( $map as $counter => $rule ) {
			if ( ( $links[ $counter ] ?? 0 ) > 0 ) {
				$rules[] = $rule;
			}
		}

		return $rules;
	}
}
