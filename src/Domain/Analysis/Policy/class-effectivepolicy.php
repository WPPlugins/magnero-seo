<?php
/**
 * The analysis policy as it applies right now: which rules count, and for how much.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\Policy;

use MagneroSEO\Domain\Analysis\Analyzer;
use MagneroSEO\Domain\Analysis\Finding;
use MagneroSEO\Domain\Analysis\RuleCatalog;

/**
 * ANA-04. A pure value: for every rule of the catalog, whether it is enabled and what it weighs in the score (0 to 100), the way the sources of the text are chosen
 * (render_mode) and whether a save asks for a new analysis (auto, OFF by default). The defaults are the catalog's own weights with every rule enabled. What is stored is only what an
 * administrator changed (see PolicyDocument); this value is the complete picture, so a result can say exactly which policy made it.
 *
 * The score is a deterministic function of the rule results and of this policy: a disabled rule is not evaluated into the result at all (it is listed apart in the
 * result as disabled, never as a failure and never in the denominator), a rule of weight 0 is shown but counts for nothing, and when no enabled rule counts (all disabled,
 * or none applies) the result has no score at all and says "unavailable" (see AnalysisResult), never 0 and never 100.
 *
 * digest() names this policy in 16 hexadecimal characters: the version of the rule set, the render mode and every rule with its state and weight. Two policies with the
 * same digest make the same result from the same input. The revision (the counter of the stored document) is NOT in it: it says which saved version this is, the digest
 * says what it means.
 */
final class EffectivePolicy {

	public const RENDER_RENDERED = 'rendered';
	public const RENDER_STORED   = 'stored';

	public const SOURCE_DEFAULT = 'default';
	public const SOURCE_STORED  = 'stored';

	/**
	 * The words of the way the text is chosen.
	 */
	public const RENDER_MODES = array( self::RENDER_RENDERED, self::RENDER_STORED );

	/**
	 * Creates the value; defaults() and build() are the way in.
	 *
	 * @param array<string, array{enabled: bool, weight: int}> $rules       Every rule of the catalog, in catalog order.
	 * @param string                                           $render_mode One of the RENDER_MODES.
	 * @param bool                                             $auto        Whether a save asks for a new analysis.
	 * @param int                                              $revision    The revision of the stored document, 0 for the defaults.
	 * @param string                                           $source      SOURCE_DEFAULT or SOURCE_STORED.
	 */
	private function __construct(
		private readonly array $rules,
		private readonly string $render_mode,
		private readonly bool $auto,
		private readonly int $revision,
		private readonly string $source,
	) {
	}

	/**
	 * The policy of a site that changed nothing: the catalog weights, every rule on, the rendered text, and NO automatic analysis after a save (that renders and analyses pages in
	 * the background, so an administrator turns it on; a save of keyphrases by a person still asks for the background analysis of that one post).
	 */
	public static function defaults(): self {
		return self::build( array(), self::RENDER_RENDERED, false, 0 );
	}

	/**
	 * The policy that results from a stored document: the defaults with the given changes.
	 *
	 * @param array<string, array{enabled?: bool, weight?: int}> $overrides   What was changed, by rule id (only known ids, only whole weights 0 to 100).
	 * @param string                                             $render_mode One of the RENDER_MODES.
	 * @param bool                                               $auto        Whether a save asks for a new analysis.
	 * @param int                                                $revision    The revision of the stored document.
	 */
	public static function build( array $overrides, string $render_mode, bool $auto, int $revision ): self {
		$rules = array();

		foreach ( RuleCatalog::ids() as $id ) {
			$change = $overrides[ $id ] ?? array();

			$rules[ $id ] = array(
				'enabled' => $change['enabled'] ?? true,
				'weight'  => $change['weight'] ?? RuleCatalog::weight( $id ),
			);
		}

		return new self( $rules, in_array( $render_mode, self::RENDER_MODES, true ) ? $render_mode : self::RENDER_RENDERED, $auto, max( 0, $revision ), $revision > 0 ? self::SOURCE_STORED : self::SOURCE_DEFAULT );
	}

	/**
	 * Whether a rule is enabled. An id that is not a rule of this build is not.
	 *
	 * @param string $id Rule id.
	 */
	public function enabled( string $id ): bool {
		return $this->rules[ $id ]['enabled'] ?? false;
	}

	/**
	 * What a rule weighs in the score, 0 for an id that is not a rule of this build.
	 *
	 * @param string $id Rule id.
	 */
	public function weight( string $id ): int {
		return $this->rules[ $id ]['weight'] ?? 0;
	}

	/**
	 * Every rule with its state and weight, in catalog order.
	 *
	 * @return array<string, array{enabled: bool, weight: int}>
	 */
	public function rules(): array {
		return $this->rules;
	}

	/**
	 * The way the text of a post is chosen: RENDER_RENDERED or RENDER_STORED.
	 */
	public function render_mode(): string {
		return $this->render_mode;
	}

	/**
	 * Whether a save of a post asks for a new analysis (in the background, never in the request of the save).
	 */
	public function auto(): bool {
		return $this->auto;
	}

	/**
	 * The revision of the stored document this policy comes from, 0 for the defaults.
	 */
	public function revision(): int {
		return $this->revision;
	}

	/**
	 * Where this policy comes from: SOURCE_DEFAULT (nothing was saved) or SOURCE_STORED.
	 */
	public function source(): string {
		return $this->source;
	}

	/**
	 * Whether this is the policy of a site that changed nothing.
	 */
	public function is_default(): bool {
		return $this->digest() === self::defaults()->digest();
	}

	/**
	 * The ids of the rules the policy switched off, in catalog order.
	 *
	 * @return list<string>
	 */
	public function disabled_ids(): array {
		$ids = array();

		foreach ( $this->rules as $id => $rule ) {
			if ( ! $rule['enabled'] ) {
				$ids[] = $id;
			}
		}

		return $ids;
	}

	/**
	 * What this policy means, in 16 hexadecimal characters (see the class).
	 */
	public function digest(): string {
		$parts = array( 'v' . Analyzer::VERSION, $this->render_mode );

		foreach ( $this->rules as $id => $rule ) {
			$parts[] = $id . '=' . ( $rule['enabled'] ? '1' : '0' ) . '/' . $rule['weight'];
		}

		return substr( sha1( implode( '|', $parts ) ), 0, 16 );
	}

	/**
	 * The findings the policy lets through: a disabled rule is left out, and every other finding carries the weight of the policy.
	 *
	 * @param array<int, Finding> $findings What the rules found, with the catalog weights.
	 * @return list<Finding>
	 */
	public function apply( array $findings ): array {
		$kept = array();

		foreach ( $findings as $finding ) {
			if ( ! $this->enabled( $finding->id ) ) {
				continue;
			}

			$kept[] = new Finding( $finding->id, $finding->status, $this->weight( $finding->id ), $finding->evidence );
		}

		return $kept;
	}
}
