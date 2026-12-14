<?php
/**
 * The register of the analysis rules: id, group and weight.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis;

/**
 * The one list of the content analysis rules (ANA-02, ANA-04). Every rule has a stable id, a group and a weight. The
 * weight is what the rule counts for in the score: a rule that is good earns all of it, a warning half, a problem none
 * (see Finding::factor()); a rule that does not apply to an object is not reported and is not in the score at all.
 *
 * The weights are a product decision, kept in this one place so that they can be read, tested and changed together. They
 * say how much a check matters for a page that is meant to be found; they are not a model of any search engine and the
 * score they produce is not a ranking prediction.
 *
 * These are the DEFAULT weights. A site can switch a rule off or give it another weight from 0 to 100 (ANA-04, see Policy\PolicyDocument and
 * Policy\EffectivePolicy); the weight a result was made with is the one stored in its findings. The rules of weight 0 here (the keyphrase hint and
 * the two scope notes, "readability_scope" and "reuse_scope", which say why a group of checks does not apply or is not complete) are not part of
 * the score and cannot be configured.
 */
final class RuleCatalog {

	public const GROUP_KEYWORD     = 'keyword';
	public const GROUP_META        = 'meta';
	public const GROUP_CONTENT     = 'content';
	public const GROUP_READABILITY = 'readability';
	public const GROUP_LINKS       = 'links';
	public const GROUP_IMAGES      = 'images';

	/**
	 * Id => group and weight, in display order within a group.
	 */
	private const RULES = array(
		'keyphrase_set'           => array( self::GROUP_KEYWORD, 0 ),
		'keyword_in_title'        => array( self::GROUP_KEYWORD, 8 ),
		'keyword_in_description'  => array( self::GROUP_KEYWORD, 5 ),
		'keyword_in_slug'         => array( self::GROUP_KEYWORD, 3 ),
		'keyword_in_intro'        => array( self::GROUP_KEYWORD, 6 ),
		'keyword_density'         => array( self::GROUP_KEYWORD, 8 ),
		'keyword_distribution'    => array( self::GROUP_KEYWORD, 4 ),
		'keyword_in_headings'     => array( self::GROUP_KEYWORD, 5 ),
		'keyword_in_image_alt'    => array( self::GROUP_KEYWORD, 3 ),
		'secondary_keyphrases'    => array( self::GROUP_KEYWORD, 3 ),
		'keyword_reuse'           => array( self::GROUP_KEYWORD, 6 ),
		'reuse_scope'             => array( self::GROUP_KEYWORD, 0 ),
		'seo_title_length'        => array( self::GROUP_META, 8 ),
		'meta_description_length' => array( self::GROUP_META, 8 ),
		'slug_length'             => array( self::GROUP_META, 2 ),
		'content_length'          => array( self::GROUP_CONTENT, 10 ),
		'subheadings'             => array( self::GROUP_CONTENT, 5 ),
		'heading_order'           => array( self::GROUP_CONTENT, 3 ),
		'empty_headings'          => array( self::GROUP_CONTENT, 2 ),
		'h1_in_content'           => array( self::GROUP_CONTENT, 3 ),
		'images_present'          => array( self::GROUP_CONTENT, 4 ),
		'readability_scope'       => array( self::GROUP_READABILITY, 0 ),
		'sentence_length'         => array( self::GROUP_READABILITY, 6 ),
		'long_sentences'          => array( self::GROUP_READABILITY, 4 ),
		'paragraph_length'        => array( self::GROUP_READABILITY, 4 ),
		'transition_words'        => array( self::GROUP_READABILITY, 4 ),
		'sentence_variety'        => array( self::GROUP_READABILITY, 2 ),
		'internal_links'          => array( self::GROUP_LINKS, 5 ),
		'external_links'          => array( self::GROUP_LINKS, 2 ),
		'anchor_quality'          => array( self::GROUP_LINKS, 3 ),
		'image_alt'               => array( self::GROUP_IMAGES, 5 ),
	);

	/**
	 * The groups, in display order.
	 *
	 * @return list<string>
	 */
	public static function groups(): array {
		return array( self::GROUP_KEYWORD, self::GROUP_META, self::GROUP_CONTENT, self::GROUP_READABILITY, self::GROUP_LINKS, self::GROUP_IMAGES );
	}

	/**
	 * Every rule id, in display order.
	 *
	 * @return list<string>
	 */
	public static function ids(): array {
		return array_map( 'strval', array_keys( self::RULES ) );
	}

	/**
	 * Whether the id is a rule of this build.
	 *
	 * @param string $id Rule id.
	 */
	public static function has( string $id ): bool {
		return isset( self::RULES[ $id ] );
	}

	/**
	 * The group of a rule, '' for an unknown id.
	 *
	 * @param string $id Rule id.
	 */
	public static function group( string $id ): string {
		return self::RULES[ $id ][0] ?? '';
	}

	/**
	 * The weight of a rule, 0 for an unknown id.
	 *
	 * @param string $id Rule id.
	 */
	public static function weight( string $id ): int {
		return self::RULES[ $id ][1] ?? 0;
	}

	/**
	 * A finding of a rule with the weight of the register.
	 *
	 * @param string                                               $id       Rule id.
	 * @param string                                               $status   Finding status.
	 * @param array<string, int|float|string|bool|array<int, int>> $evidence Evidence of the status.
	 */
	public static function finding( string $id, string $status, array $evidence = array() ): Finding {
		return new Finding( $id, $status, self::weight( $id ), $evidence );
	}
}
