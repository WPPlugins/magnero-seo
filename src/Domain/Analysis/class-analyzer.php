<?php
/**
 * Runs every rule group on one subject.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis;

use MagneroSEO\Domain\Analysis\Policy\EffectivePolicy;

/**
 * The content analysis (ANA-01 to ANA-04, ANA-08): a pure function of a Subject, a policy and a clock value. It runs the keyword,
 * metadata, content, readability and link/image rule groups, lets the policy decide which findings count and for how much, and returns the findings with their score.
 *
 * VERSION is the version of the rule set. It changes whenever a rule, a threshold, a weight rule or the shape of a result changes, so that stored results
 * of older rules are recognised as old and recomputed (ANA-07); it is stored in every result, and a result of an older version is never reinterpreted: it is read as it was
 * stored and replaced only by a new analysis.
 *
 * Version 2 (this build): the readability rules are chosen by the language of the content and say when they do not apply (ANA-03); a result records the digest and the
 * revision of the policy it was made under and where its text came from (ANA-02, ANA-04); a result with nothing that counts has no score instead of a score of 0; the
 * keyphrase reuse finding holds a number of public pages and never their IDs (ANA-08); the keys of keyphrases are Unicode normalised (Fold version 2).
 */
final class Analyzer {

	/**
	 * Version of the rule set.
	 */
	public const VERSION = 2;

	/**
	 * Analyses one subject.
	 *
	 * @param Subject              $subject The subject.
	 * @param int                  $now     Unix time recorded in the result.
	 * @param EffectivePolicy|null $policy  The policy in force; null for the defaults (every rule on, the catalog weights).
	 */
	public static function analyze( Subject $subject, int $now, ?EffectivePolicy $policy = null ): AnalysisResult {
		$policy ??= EffectivePolicy::defaults();
		$digest   = new Digest( $subject );

		$findings = array_merge(
			KeywordRules::evaluate( $digest ),
			MetadataRules::evaluate( $digest ),
			ContentRules::evaluate( $digest ),
			ReadabilityRules::evaluate( $digest ),
			LinkRules::evaluate( $digest )
		);

		return AnalysisResult::build( $subject, $policy->apply( $findings ), $digest->words(), $now, $policy );
	}
}
