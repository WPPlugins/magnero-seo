<?php
/**
 * The stored result of analysing one object.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis;

use MagneroSEO\Domain\Analysis\Policy\EffectivePolicy;
use MagneroSEO\Domain\Analysis\Policy\RenderProvenance;

/**
 * What the analysis found about one object, as it is stored (ANA-04, ANA-07): a score of 0 to 100 (or none), a label, the findings with
 * their weights and evidence, and what is needed to know whether the result is current (the analysis version, the fingerprint of the inputs, the
 * digest and revision of the policy it was made under, where its text came from, and the time).
 *
 * The score is the weighted share of the checks that passed (see Finding::factor()), a heuristic summary of a checklist.
 * It is not a ranking prediction and two pages with the same score are not equally likely to rank. When no check counts (every rule is switched off, or
 * none applies) there is NO score: the label is "unavailable", and nothing is shown as 0 or as 100. A language the readability rules are not written for
 * does not take the score away: it leaves the readability checks out and the score of the others stands (the finding "readability_scope" says so).
 *
 * Stored document: {"v":1,"av":2,"at":1760000000,"h":"<fingerprint>","sc":72,"lb":"warning","w":512,"lc":"tr_TR","pd":"<policy digest>","pr":3,
 * "rp":{...},"dr":["slug_length"],"n":{"g":10,"w":3,"p":2,"i":1},"f":[{"i":"seo_title_length","s":"g","w":8,"e":{"length":54}},...]}. It holds no text of the
 * content, no title and no keyphrase: the findings carry ids and numbers only.
 *
 * Versions. "av" is the version of the rules (Analyzer::VERSION). A result of an older version is read exactly as it was stored (its score, its weights and its findings
 * are never reinterpreted), is reported as old (is_stale()) and is replaced only by an analysis. Version 1 results have no "pd", "pr", "rp" or "dr": they read as
 * "made under no recorded policy, from a text of unknown origin". A result of a later version is not this build's to read or replace.
 */
final class AnalysisResult {

	public const FORMAT = 1;

	public const LABEL_GOOD        = 'good';
	public const LABEL_WARNING     = 'warning';
	public const LABEL_PROBLEM     = 'problem';
	public const LABEL_UNAVAILABLE = 'unavailable';

	/**
	 * Smallest score that is labelled good, and smallest that is labelled warning.
	 */
	public const GOOD_FROM    = 80;
	public const WARNING_FROM = 50;

	/**
	 * Most findings of one result.
	 */
	private const MAX_FINDINGS = 64;

	/**
	 * Creates the result; build() and from_document() are the way in.
	 *
	 * @param int                   $version         Version of the rules that made it (Analyzer::VERSION).
	 * @param int                   $analyzed_at     Unix time of the analysis.
	 * @param string                $fingerprint     Fingerprint of the inputs (Subject::fingerprint()).
	 * @param int|null              $score           Score, 0 to 100; null when no check counts.
	 * @param string                $label           One of the label constants.
	 * @param int                   $words           Words of the body.
	 * @param string                $locale          Locale the rules ran with.
	 * @param array<int, Finding>   $findings        The findings, in display order.
	 * @param string                $policy_digest   Digest of the policy it was made under ('' for a result that recorded none).
	 * @param int                   $policy_revision Revision of the stored policy it was made under (0 for the defaults and for none).
	 * @param RenderProvenance|null $render          Where its text came from, null for a result that recorded none.
	 * @param array<int, string>    $disabled        The ids of the rules the policy had switched off.
	 */
	private function __construct(
		public readonly int $version,
		public readonly int $analyzed_at,
		public readonly string $fingerprint,
		public readonly ?int $score,
		public readonly string $label,
		public readonly int $words,
		public readonly string $locale,
		public readonly array $findings,
		public readonly string $policy_digest = '',
		public readonly int $policy_revision = 0,
		public readonly ?RenderProvenance $render = null,
		public readonly array $disabled = array(),
	) {
	}

	/**
	 * Builds a result from findings: the score, the label and the display order are worked out here. The findings are the ones the policy let through (see
	 * EffectivePolicy::apply()), each with the weight of the policy.
	 *
	 * @param Subject              $subject  The analysed subject.
	 * @param array<int, Finding>  $findings The findings.
	 * @param int                  $words    Words of the body.
	 * @param int                  $now      Unix time of the analysis.
	 * @param EffectivePolicy|null $policy   The policy the result is made under, null for the defaults.
	 */
	public static function build( Subject $subject, array $findings, int $words, int $now, ?EffectivePolicy $policy = null ): self {
		$policy ??= EffectivePolicy::defaults();
		$order    = array_flip( RuleCatalog::ids() );

		usort(
			$findings,
			static fn ( Finding $a, Finding $b ): int => ( $order[ $a->id ] ?? PHP_INT_MAX ) <=> ( $order[ $b->id ] ?? PHP_INT_MAX )
		);

		$score = self::weighted( $findings );

		return new self(
			Analyzer::VERSION,
			$now,
			$subject->fingerprint( $policy->digest() ),
			$score,
			self::label_of( $score ),
			$words,
			$subject->locale,
			$findings,
			$policy->digest(),
			$policy->revision(),
			$subject->render,
			$policy->disabled_ids()
		);
	}

	/**
	 * The score of findings: the weighted share of what passed, 0 to 100. Findings that are not scored (hints) are not in it. Without a single scored finding the answer is 0:
	 * the version 1 behaviour, kept for callers that need a number; weighted() is the honest one.
	 *
	 * @param array<int, Finding> $findings The findings.
	 */
	public static function score( array $findings ): int {
		return self::weighted( $findings ) ?? 0;
	}

	/**
	 * The score of findings, or null when no finding counts (a result with nothing that weighs anything has no score, not a score of 0 or 100).
	 *
	 * @param array<int, Finding> $findings The findings.
	 */
	public static function weighted( array $findings ): ?int {
		$earned = 0.0;
		$total  = 0;

		foreach ( $findings as $finding ) {
			if ( $finding->is_scored() ) {
				$earned += $finding->weight * $finding->factor();
				$total  += $finding->weight;
			}
		}

		return 0 === $total ? null : (int) round( $earned / $total * 100 );
	}

	/**
	 * The label of a score.
	 *
	 * @param int $score Score, 0 to 100.
	 */
	public static function label( int $score ): string {
		if ( $score >= self::GOOD_FROM ) {
			return self::LABEL_GOOD;
		}

		return $score >= self::WARNING_FROM ? self::LABEL_WARNING : self::LABEL_PROBLEM;
	}

	/**
	 * The label of a score that may not exist: "unavailable" for none.
	 *
	 * @param int|null $score Score, 0 to 100, or null.
	 */
	public static function label_of( ?int $score ): string {
		return null === $score ? self::LABEL_UNAVAILABLE : self::label( $score );
	}

	/**
	 * Whether the result has a score.
	 */
	public function has_score(): bool {
		return null !== $this->score;
	}

	/**
	 * How many findings there are of each status.
	 *
	 * @return array{good: int, warning: int, problem: int, info: int}
	 */
	public function counts(): array {
		$counts = array(
			Finding::GOOD    => 0,
			Finding::WARNING => 0,
			Finding::PROBLEM => 0,
			Finding::INFO    => 0,
		);

		foreach ( $this->findings as $finding ) {
			++$counts[ $finding->status ];
		}

		return $counts;
	}

	/**
	 * Whether the result was made by older rules than this build has.
	 */
	public function is_stale(): bool {
		return $this->version < Analyzer::VERSION;
	}

	/**
	 * Whether the result was made under this very policy (the same digest). A result that recorded no policy was not.
	 *
	 * @param EffectivePolicy $policy The policy in force now.
	 */
	public function matches_policy( EffectivePolicy $policy ): bool {
		return '' !== $this->policy_digest && $this->policy_digest === $policy->digest();
	}

	/**
	 * The finding of a rule, null when the rule did not apply.
	 *
	 * @param string $id Rule id.
	 */
	public function finding( string $id ): ?Finding {
		foreach ( $this->findings as $finding ) {
			if ( $finding->id === $id ) {
				return $finding;
			}
		}

		return null;
	}

	/**
	 * The findings of one group, in display order.
	 *
	 * @param string $group A RuleCatalog group.
	 * @return list<Finding>
	 */
	public function in_group( string $group ): array {
		return array_values( array_filter( $this->findings, static fn ( Finding $finding ): bool => RuleCatalog::group( $finding->id ) === $group ) );
	}

	/**
	 * The stored document, or null when it cannot be encoded.
	 */
	public function to_document(): ?string {
		$data = array(
			'v'  => self::FORMAT,
			'av' => $this->version,
			'at' => $this->analyzed_at,
			'h'  => $this->fingerprint,
			'sc' => $this->score,
			'lb' => $this->label,
			'w'  => $this->words,
			'lc' => $this->locale,
		);

		if ( '' !== $this->policy_digest ) {
			$data['pd'] = $this->policy_digest;
			$data['pr'] = $this->policy_revision;
		}

		if ( null !== $this->render ) {
			$data['rp'] = $this->render->to_array();
		}

		if ( array() !== $this->disabled ) {
			$data['dr'] = array_values( $this->disabled );
		}

		$data['n'] = $this->counts();
		$data['f'] = array_map( static fn ( Finding $finding ): array => $finding->to_array(), $this->findings );

		return Document::encode( $data );
	}

	/**
	 * What a stored value is: Document::ABSENT, CURRENT, NEWER (this format or a later rules version than this build's) or INVALID.
	 *
	 * @param mixed $raw Stored value, null when absent.
	 */
	public static function state( mixed $raw ): string {
		$document = Document::decode( $raw, self::FORMAT );

		if ( Document::CURRENT !== $document['state'] ) {
			return $document['state'];
		}

		$version = Document::int( $document['data']['av'] ?? null, 1 );

		if ( null === $version ) {
			return Document::INVALID;
		}

		return $version > Analyzer::VERSION ? Document::NEWER : ( null === self::from_document( $raw ) ? Document::INVALID : Document::CURRENT );
	}

	/**
	 * The result of a stored document, or null when the value is not exactly a document this class wrote.
	 *
	 * @param mixed $raw Stored value, null when absent.
	 */
	public static function from_document( mixed $raw ): ?self {
		$document = Document::decode( $raw, self::FORMAT );

		if ( Document::CURRENT !== $document['state'] ) {
			return null;
		}

		$data = $document['data'];

		$version = Document::int( $data['av'] ?? null, 1, Analyzer::VERSION );
		$at      = Document::int( $data['at'] ?? null );
		$words   = Document::int( $data['w'] ?? null );
		$hash    = $data['h'] ?? null;
		$label   = $data['lb'] ?? null;
		$locale  = Document::text( $data['lc'] ?? null, 20 );
		$raw_f   = $data['f'] ?? null;

		if ( null === $version || null === $at || null === $words || null === $locale || ! array_key_exists( 'sc', $data ) ) {
			return null;
		}

		$score = self::stored_score( $data['sc'], $label, $version );

		if ( false === $score || ! is_string( $hash ) || 1 !== preg_match( '/^[0-9a-f]{16}$/D', $hash ) ) {
			return null;
		}

		if ( ! is_array( $raw_f ) || ! array_is_list( $raw_f ) || count( $raw_f ) > self::MAX_FINDINGS ) {
			return null;
		}

		$findings = array();

		foreach ( $raw_f as $item ) {
			$finding = Finding::from_array( $item );

			if ( null === $finding ) {
				return null;
			}

			$findings[] = $finding;
		}

		$policy = self::stored_policy( $data, $version );

		if ( null === $policy ) {
			return null;
		}

		return new self( $version, $at, $hash, $score, (string) $label, $words, $locale, $findings, $policy['digest'], $policy['revision'], $policy['render'], $policy['disabled'] );
	}

	/**
	 * The score of a stored document: an integer, or null (a result of version 2 or later with no score and the label "unavailable"), or false when it is not exactly what was written.
	 *
	 * @param mixed $score   The stored value.
	 * @param mixed $label   The stored label.
	 * @param int   $version The version of the rules of the document.
	 * @return int|false|null
	 */
	private static function stored_score( mixed $score, mixed $label, int $version ): int|false|null {
		if ( null === $score ) {
			return $version >= 2 && self::LABEL_UNAVAILABLE === $label ? null : false;
		}

		$number = Document::int( $score, 0, 100 );

		return null === $number || self::label( $number ) !== $label ? false : $number;
	}

	/**
	 * The policy facts of a stored document: the digest and the revision of the policy, the provenance of the text and the disabled rules. A document of version 1 has none
	 * of them. Null when something that is there is not exactly what was written.
	 *
	 * @param array<string, mixed> $data    The decoded document.
	 * @param int                  $version The version of the rules of the document.
	 * @return array{digest: string, revision: int, render: RenderProvenance|null, disabled: list<string>}|null
	 */
	private static function stored_policy( array $data, int $version ): ?array {
		$none = array(
			'digest'   => '',
			'revision' => 0,
			'render'   => null,
			'disabled' => array(),
		);

		if ( $version < 2 ) {
			return $none;
		}

		$digest   = $data['pd'] ?? '';
		$revision = Document::int( $data['pr'] ?? 0, 0, 2000000000 );

		if ( ! is_string( $digest ) || ( '' !== $digest && 1 !== preg_match( '/^[0-9a-f]{16}$/D', $digest ) ) || null === $revision ) {
			return null;
		}

		$render = null;

		if ( array_key_exists( 'rp', $data ) ) {
			$render = RenderProvenance::from_array( $data['rp'] );

			if ( null === $render ) {
				return null;
			}
		}

		$disabled = $data['dr'] ?? array();

		if ( ! is_array( $disabled ) || ! array_is_list( $disabled ) || count( $disabled ) > self::MAX_FINDINGS || count( array_unique( $disabled ) ) !== count( $disabled ) ) {
			return null;
		}

		foreach ( $disabled as $id ) {
			if ( ! is_string( $id ) || 1 !== preg_match( '/^[a-z][a-z0-9_]{0,39}$/D', $id ) ) {
				return null;
			}
		}

		return array(
			'digest'   => $digest,
			'revision' => $revision,
			'render'   => $render,
			'disabled' => $disabled,
		);
	}
}
