<?php
/**
 * The automatic link rules of the site and the limits that hold for all of them.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\LinkEditing;

use MagneroSEO\Domain\Analysis\Document;
use MagneroSEO\Domain\Analysis\Fold;

/**
 * The one stored document of the link rules (an option, versioned JSON, at most Capacity::RULES rules). Besides the rules it holds three
 * site-wide settings:
 *
 *  - render: whether the output-time linking is on (default OFF). When it is on, the rules turn phrases of the page that is sent to a visitor
 *    into links; nothing is stored. When it is off the rules are only the input of previews that a person confirms;
 *  - render_max: the most links the output-time linking adds to one page;
 *  - per_target: the most links to one target that one post may have after a rule has done its work, counting the ones the post already has.
 *
 * Stored form: v version, r rules, rn render, rm render_max, mt per_target, rv revision (a number that grows with every save), up time of the
 * last save. A document of a newer version, or one that is not exactly this form, is never read and never replaced.
 */
final class RuleSet {

	public const VERSION = 1;

	/**
	 * Most links to one target that a post may end up with, whatever a rule says.
	 */
	public const MAX_PER_TARGET = 3;

	/**
	 * Creates the set; empty(), from_document() and the with_ methods are the way in.
	 *
	 * @param array<int, Rule> $rules      The rules, in the order they are tried.
	 * @param bool             $render     Whether output-time linking is on.
	 * @param int              $render_max Most links added to one page by output-time linking, 1 to Capacity::RENDER_LINKS.
	 * @param int              $per_target Most links to one target in one post, 1 to MAX_PER_TARGET.
	 * @param int              $revision   Number of saves so far.
	 * @param int              $updated    Unix time of the last save.
	 */
	private function __construct(
		public readonly array $rules,
		public readonly bool $render,
		public readonly int $render_max,
		public readonly int $per_target,
		public readonly int $revision,
		public readonly int $updated,
	) {
	}

	/**
	 * The set of a site that never saved one: no rules, output-time linking off.
	 */
	public static function empty(): self {
		return new self( array(), false, 5, 1, 0, 0 );
	}

	/**
	 * The set a stored document holds: the empty one when nothing is stored, null when the document is of a newer version or is damaged.
	 *
	 * @param string|null $raw The stored text.
	 */
	public static function from_document( ?string $raw ): ?self {
		$read = Document::decode( $raw, self::VERSION );

		if ( Document::ABSENT === $read['state'] ) {
			return self::empty();
		}

		if ( Document::CURRENT !== $read['state'] ) {
			return null;
		}

		$data   = $read['data'];
		$list   = $data['r'] ?? null;
		$render = $data['rn'] ?? null;
		$max    = Document::int( $data['rm'] ?? null, 1, Capacity::RENDER_LINKS );
		$each   = Document::int( $data['mt'] ?? null, 1, self::MAX_PER_TARGET );
		$count  = Document::int( $data['rv'] ?? null );
		$time   = Document::int( $data['up'] ?? null );

		if ( ! is_array( $list ) || ! array_is_list( $list ) || count( $list ) > Capacity::RULES || ! is_bool( $render ) || null === $max || null === $each || null === $count || null === $time ) {
			return null;
		}

		$rules = array();
		$seen  = array();

		foreach ( $list as $entry ) {
			$rule = Rule::from_array( $entry );

			if ( null === $rule || isset( $seen[ $rule->id ] ) ) {
				return null;
			}

			$seen[ $rule->id ] = true;
			$rules[]           = $rule;
		}

		return new self( $rules, $render, $max, $each, $count, $time );
	}

	/**
	 * The stored text, null when it would be too big.
	 */
	public function to_document(): ?string {
		return Document::encode(
			array(
				'v'  => self::VERSION,
				'r'  => array_map( static fn ( Rule $rule ): array => $rule->to_array(), $this->rules ),
				'rn' => $this->render,
				'rm' => $this->render_max,
				'mt' => $this->per_target,
				'rv' => $this->revision,
				'up' => $this->updated,
			)
		);
	}

	/**
	 * The rule with an id, null when there is none.
	 *
	 * @param string $id Rule id.
	 */
	public function find( string $id ): ?Rule {
		foreach ( $this->rules as $rule ) {
			if ( $rule->id === $id ) {
				return $rule;
			}
		}

		return null;
	}

	/**
	 * The rules that are switched on, in the order they are tried.
	 *
	 * @return array<int, Rule>
	 */
	public function enabled(): array {
		return array_values( array_filter( $this->rules, static fn ( Rule $rule ): bool => $rule->enabled ) );
	}

	/**
	 * The id of another rule that has the same phrase (compared without case), null when there is none.
	 *
	 * @param Rule $rule The rule to look for a twin of; a rule with its own id is not its own twin.
	 */
	public function twin_of( Rule $rule ): ?string {
		$key = Fold::lower( $rule->phrase, false );

		foreach ( $this->rules as $other ) {
			if ( $other->id !== $rule->id && Fold::lower( $other->phrase, false ) === $key ) {
				return $other->id;
			}
		}

		return null;
	}

	/**
	 * A set with a rule added, or an existing one of the same id replaced; null when the set would hold more than Capacity::RULES rules.
	 *
	 * @param Rule $rule The rule.
	 * @param int  $now  Unix time.
	 */
	public function with_rule( Rule $rule, int $now ): ?self {
		$rules = array();
		$found = false;

		foreach ( $this->rules as $other ) {
			if ( $other->id === $rule->id ) {
				$rules[] = $rule;
				$found   = true;
			} else {
				$rules[] = $other;
			}
		}

		if ( ! $found ) {
			$rules[] = $rule;
		}

		return count( $rules ) > Capacity::RULES ? null : new self( $rules, $this->render, $this->render_max, $this->per_target, $this->revision + 1, $now );
	}

	/**
	 * A set without a rule.
	 *
	 * @param string $id  Rule id.
	 * @param int    $now Unix time.
	 */
	public function without( string $id, int $now ): self {
		$rules = array_values( array_filter( $this->rules, static fn ( Rule $rule ): bool => $rule->id !== $id ) );

		return new self( $rules, $this->render, $this->render_max, $this->per_target, $this->revision + 1, $now );
	}

	/**
	 * A set with another list of rules (every rule already has its own id), null when it is too long or two rules share an id.
	 *
	 * @param array<int, Rule> $rules The rules.
	 * @param int              $now   Unix time.
	 */
	public function with_rules( array $rules, int $now ): ?self {
		$rules = array_values( $rules );
		$seen  = array();

		if ( count( $rules ) > Capacity::RULES ) {
			return null;
		}

		foreach ( $rules as $rule ) {
			if ( isset( $seen[ $rule->id ] ) ) {
				return null;
			}

			$seen[ $rule->id ] = true;
		}

		return new self( $rules, $this->render, $this->render_max, $this->per_target, $this->revision + 1, $now );
	}

	/**
	 * A set with other site-wide settings; the numbers are kept within their ranges.
	 *
	 * @param bool $render     Whether output-time linking is on.
	 * @param int  $render_max Most links added to one page by output-time linking.
	 * @param int  $per_target Most links to one target in one post.
	 * @param int  $now        Unix time.
	 */
	public function with_settings( bool $render, int $render_max, int $per_target, int $now ): self {
		return new self( $this->rules, $render, max( 1, min( Capacity::RENDER_LINKS, $render_max ) ), max( 1, min( self::MAX_PER_TARGET, $per_target ) ), $this->revision + 1, $now );
	}
}
