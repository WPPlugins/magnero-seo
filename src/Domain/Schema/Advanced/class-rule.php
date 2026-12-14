<?php
/**
 * A bounded group of conditions of a schema template: all of them, or any of them, with groups inside groups.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Schema\Advanced;

use MagneroSEO\Domain\Issue;

/**
 * The typed form of "which posts does this template apply to" when a flat list of conditions (all of them must hold) is not enough: a group that holds all of its items, or any of them, whose
 * items are the three conditions of Condition (a post type, one term of a taxonomy, one post) or further groups. There is no expression, no pattern, no hook name and no callback: a rule is a tree
 * of at most Limits::GROUP_DEPTH levels, Limits::GROUP_ITEMS items in a group and Limits::RULE_LEAVES conditions (Limits::RULE_TERM_LEAVES on terms) in all, and it is judged against PageFacts alone.
 * Stored form: one object with exactly one key, "all" or "any", whose value is a non-empty list of items; an item is a condition object (it has a "kind") or a group object.
 *
 * What a group needs: an "all" group takes at most one post type, one post and Limits::TERM_CONDITIONS terms among its conditions (a second post type or post can never hold together with the
 * first); an "any" group takes the alternatives a person wants. No condition is twice in one group, and an empty group is refused (an empty "all" would apply to everything and an empty "any" to
 * nothing, and neither is a thing anybody wants by accident).
 *
 * The specificity of a template that has a rule is not a fixed number: it is the weight of what actually holds for the page (see match()): an "all" group is the sum of its items, an "any" group is the
 * largest of the items that hold, a condition is its weight (a post 100, a term 10, a post type 1), so "the page is in this category OR is this post" is as specific as the alternative that matched.
 *
 * A flat list of conditions is not a rule and means exactly what it always meant (all of them): the two forms are never mixed in one template, and reading a document never turns one into the other.
 */
final class Rule {

	public const ALL = 'all';
	public const ANY = 'any';

	/**
	 * The two group operators.
	 */
	public const OPERATORS = array( self::ALL, self::ANY );

	/**
	 * What it costs to walk a selector (see selectors()): a post is one row, a term is a set of rows, a post type is the whole type.
	 */
	private const COST = array(
		Condition::POST      => 1,
		Condition::TERM      => 100,
		Condition::POST_TYPE => 10000,
	);

	/**
	 * Creates a group from items that were already accepted.
	 *
	 * @param string               $operator ALL or ANY.
	 * @param list<Condition|self> $items    The items: conditions and groups.
	 */
	private function __construct(
		public readonly string $operator,
		public readonly array $items,
	) {
	}

	/**
	 * Reads a rule from whatever came in.
	 *
	 * @param mixed  $raw  The candidate: an object with one key, "all" or "any".
	 * @param string $path The path for the issues.
	 * @return array{rule: self|null, issues: list<Issue>}
	 */
	public static function read( mixed $raw, string $path = 'rule' ): array {
		$issues = array();
		$counts = array(
			'leaves' => 0,
			'terms'  => 0,
		);
		$rule   = self::group( $raw, $path, 1, $counts, $issues );

		if ( $counts['leaves'] > Limits::RULE_LEAVES || $counts['terms'] > Limits::RULE_TERM_LEAVES ) {
			$issues[] = Values::issue( $path, FieldSet::TOO_MANY );
		}

		return array(
			'rule'   => array() === $issues ? $rule : null,
			'issues' => array_values( $issues ),
		);
	}

	/**
	 * The specificity of the rule for a page, or null when the page does not meet it: an "all" group is the sum of the specificity of its items (every item has to hold), an "any" group is the
	 * largest specificity among the items that hold (at least one has to), a condition is its weight.
	 *
	 * @param PageFacts $facts The facts of the page.
	 */
	public function match( PageFacts $facts ): ?int {
		if ( self::ALL === $this->operator ) {
			$sum = 0;

			foreach ( $this->items as $item ) {
				$score = self::score( $item, $facts );

				if ( null === $score ) {
					return null;
				}

				$sum += $score;
			}

			return $sum;
		}

		$best = null;

		foreach ( $this->items as $item ) {
			$score = self::score( $item, $facts );

			if ( null !== $score && ( null === $best || $score > $best ) ) {
				$best = $score;
			}
		}

		return $best;
	}

	/**
	 * Whether the rule could hold for a page if the terms that were not read were the ones it needs: a condition on a term that the read terms do not show counts as possible while the list of the
	 * terms is incomplete (and as not met while it is complete). It is how a template that cannot be judged is told from one that does not apply (see Template::undecided()).
	 *
	 * @param PageFacts $facts The facts of the page.
	 */
	public function possible( PageFacts $facts ): bool {
		foreach ( $this->items as $item ) {
			$holds = $item instanceof Condition ? ( ( Condition::TERM === $item->kind && ! $facts->terms_complete ) || $item->matches( $facts ) ) : $item->possible( $facts );

			if ( self::ALL === $this->operator && ! $holds ) {
				return false;
			}

			if ( self::ANY === $this->operator && $holds ) {
				return true;
			}
		}

		return self::ALL === $this->operator;
	}

	/**
	 * The largest specificity the rule can have: the number a list shows, because the real one depends on the page.
	 */
	public function max_specificity(): int {
		$scores = array();

		foreach ( $this->items as $item ) {
			$scores[] = $item instanceof Condition ? $item->weight() : $item->max_specificity();
		}

		return self::ALL === $this->operator ? array_sum( $scores ) : max( $scores );
	}

	/**
	 * Every condition of the rule, in order, groups opened.
	 *
	 * @return list<Condition>
	 */
	public function leaves(): array {
		$out = array();

		foreach ( $this->items as $item ) {
			if ( $item instanceof Condition ) {
				$out[] = $item;

				continue;
			}

			foreach ( $item->leaves() as $leaf ) {
				$out[] = $leaf;
			}
		}

		return $out;
	}

	/**
	 * The selectors that name every post the rule can apply to, as cheaply as the tree allows: the posts of a template that has this rule are among the posts that one of these names (a selector is
	 * "this post", "the posts of this term" or "the posts of this type"; the rest of the conditions are judged against each post that is found). An "any" group needs the selectors of every item;
	 * an "all" group needs only those of its cheapest item, because every post it applies to has to satisfy that item too.
	 *
	 * @return list<array{kind: string, subject: string, id: int}>
	 */
	public function selectors(): array {
		$sets = array();

		foreach ( $this->items as $item ) {
			$sets[] = $item instanceof Condition ? array( self::selector( $item ) ) : $item->selectors();
		}

		if ( self::ANY === $this->operator ) {
			return self::unique( array_merge( ...$sets ) );
		}

		return self::cheapest( $sets );
	}

	/**
	 * The selectors of a flat list of conditions (all of them must hold): those of the cheapest condition.
	 *
	 * @param array<int, Condition> $conditions The conditions of a template without a rule.
	 * @return list<array{kind: string, subject: string, id: int}>
	 *
	 * @phpstan-param list<Condition> $conditions
	 */
	public static function selectors_of( array $conditions ): array {
		$sets = array();

		foreach ( $conditions as $condition ) {
			$sets[] = array( self::selector( $condition ) );
		}

		return self::cheapest( $sets );
	}

	/**
	 * The selector of one condition: its kind, the post type slug or the taxonomy slug (empty for a post) and the post or term ID (zero for a post type).
	 *
	 * @param Condition $condition The condition.
	 * @return array{kind: string, subject: string, id: int}
	 */
	public static function selector( Condition $condition ): array {
		return array(
			'kind'    => $condition->kind,
			'subject' => $condition->subject,
			'id'      => $condition->id,
		);
	}

	/**
	 * The group as plain data: one key, the operator, and its items in order.
	 *
	 * @return array<string, list<array<string, mixed>>>
	 */
	public function to_array(): array {
		return array(
			$this->operator => array_map( static fn ( Condition|self $item ): array => $item->to_array(), $this->items ),
		);
	}

	/**
	 * Reads one group (and the groups inside it).
	 *
	 * @param mixed              $raw    The candidate.
	 * @param string             $path   The path.
	 * @param int                $depth  The level of the group, the root being 1.
	 * @param array<string, int> $counts The conditions read so far in the whole rule: "leaves" and "terms"; this call adds to them.
	 * @param array<int, Issue>  $issues The issues so far; this call appends to it.
	 */
	private static function group( mixed $raw, string $path, int $depth, array &$counts, array &$issues ): ?self {
		if ( ! is_array( $raw ) || array_is_list( $raw ) || 1 !== count( $raw ) ) {
			$issues[] = Values::issue( $path, Values::INVALID_TYPE );

			return null;
		}

		$operator = array_key_first( $raw );

		if ( ! is_string( $operator ) || ! in_array( $operator, self::OPERATORS, true ) ) {
			$issues[] = Values::issue( $path, FieldSet::UNKNOWN_FIELD );

			return null;
		}

		if ( $depth > Limits::GROUP_DEPTH ) {
			$issues[] = Values::issue( $path, FieldSet::TOO_MANY );

			return null;
		}

		$list = $raw[ $operator ];

		if ( ! is_array( $list ) || ! array_is_list( $list ) || array() === $list ) {
			$issues[] = Values::issue( $path . '.' . $operator, Values::INVALID_TYPE );

			return null;
		}

		if ( count( $list ) > Limits::GROUP_ITEMS ) {
			$issues[] = Values::issue( $path . '.' . $operator, FieldSet::TOO_MANY );

			return null;
		}

		$items = array();
		$seen  = array();
		$kinds = array(
			Condition::POST_TYPE => 0,
			Condition::TERM      => 0,
			Condition::POST      => 0,
		);

		foreach ( $list as $index => $item ) {
			$at = $path . '.' . $operator . '.' . $index;

			if ( ! is_array( $item ) || array_is_list( $item ) || ! array_key_exists( 'kind', $item ) ) {
				$inner = self::group( $item, $at, $depth + 1, $counts, $issues );

				if ( null !== $inner ) {
					$items[] = $inner;
				}

				continue;
			}

			$read = Condition::read( $item, $at );

			foreach ( $read['issues'] as $issue ) {
				$issues[] = $issue;
			}

			$condition = $read['condition'];

			if ( null === $condition ) {
				continue;
			}

			++$counts['leaves'];

			if ( Condition::TERM === $condition->kind ) {
				++$counts['terms'];
			}

			++$kinds[ $condition->kind ];

			if ( self::ALL === $operator && $kinds[ $condition->kind ] > ( Condition::TERM === $condition->kind ? Limits::TERM_CONDITIONS : 1 ) ) {
				$issues[] = Values::issue( $at, FieldSet::TOO_MANY );

				continue;
			}

			if ( isset( $seen[ $condition->mark() ] ) ) {
				$issues[] = Values::issue( $at, FieldSet::DUPLICATE );

				continue;
			}

			$seen[ $condition->mark() ] = true;
			$items[]                    = $condition;
		}

		return array() === $items ? null : new self( $operator, $items );
	}

	/**
	 * The specificity of one item for a page: the weight of a condition that holds, the score of a group that holds, null for either that does not.
	 *
	 * @param Condition|self $item  The item.
	 * @param PageFacts      $facts The facts of the page.
	 */
	private static function score( Condition|self $item, PageFacts $facts ): ?int {
		if ( $item instanceof Condition ) {
			return $item->matches( $facts ) ? $item->weight() : null;
		}

		return $item->match( $facts );
	}

	/**
	 * The set with the lowest cost, an empty list for none.
	 *
	 * @param list<list<array{kind: string, subject: string, id: int}>> $sets The candidate sets of selectors.
	 * @return list<array{kind: string, subject: string, id: int}>
	 */
	private static function cheapest( array $sets ): array {
		$best = array();
		$cost = PHP_INT_MAX;

		foreach ( $sets as $set ) {
			$total = 0;

			foreach ( $set as $selector ) {
				$total += self::COST[ $selector['kind'] ] ?? 10000;
			}

			if ( array() !== $set && $total < $cost ) {
				$cost = $total;
				$best = $set;
			}
		}

		return self::unique( $best );
	}

	/**
	 * The selectors without repeats, in a fixed order: posts, then terms, then post types, each by value.
	 *
	 * @param list<array{kind: string, subject: string, id: int}> $selectors The selectors.
	 * @return list<array{kind: string, subject: string, id: int}>
	 */
	public static function unique( array $selectors ): array {
		$by_key = array();

		foreach ( $selectors as $selector ) {
			$by_key[ $selector['kind'] . '|' . $selector['subject'] . '|' . $selector['id'] ] = $selector;
		}

		$order = array(
			Condition::POST      => 0,
			Condition::TERM      => 1,
			Condition::POST_TYPE => 2,
		);

		uksort(
			$by_key,
			static function ( string $left, string $right ) use ( $by_key, $order ): int {
				$a = $by_key[ $left ];
				$b = $by_key[ $right ];

				if ( $a['kind'] !== $b['kind'] ) {
					return ( $order[ $a['kind'] ] ?? 3 ) <=> ( $order[ $b['kind'] ] ?? 3 );
				}

				return strcmp( $left, $right );
			}
		);

		return array_values( $by_key );
	}
}
