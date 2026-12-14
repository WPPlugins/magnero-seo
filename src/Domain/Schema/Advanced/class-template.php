<?php
/**
 * One named schema template: conditions and typed entries.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Schema\Advanced;

use MagneroSEO\Domain\Issue;

/**
 * A template: an identifier, a name, an on/off switch, a priority and two bounded lists. The conditions say which posts the template applies to; the
 * entries are typed entries like those of a post (Entry), whose text and address fields may use the placeholders of Tokens instead of fixed values.
 * A template stores nothing of any post: the facts of a post are read when a page is rendered and never written here.
 *
 * Rules: at most Limits::CONDITIONS conditions (one post type at most, one post at most, Limits::TERM_CONDITIONS terms at most, none twice) and
 * Limits::ENTRIES_PER_TEMPLATE entries with different identifiers. All the conditions must hold (AND): a template with no condition applies to nothing,
 * so it is a draft and can never apply to the whole site by accident. The priority is a whole number from 0 to Limits::PRIORITY_MAX.
 *
 * A template may instead have a "rule" (Rule): a bounded tree of "all of" and "any of" groups whose items are those same conditions. A template has either the flat list (its meaning is
 * unchanged: all of them) or a rule, never both; its flat list is then empty. With a rule the specificity is the weight of what actually holds for the page (see specificity_for()).
 *
 * Order of the templates that apply to a page, and how a conflict is solved, are rules of TemplateDocument::matching() and Composer.
 */
final class Template {

	/**
	 * The keys a template has.
	 */
	private const KEYS = array( 'id', 'name', 'enabled', 'priority', 'conditions', 'rule', 'entries' );

	/**
	 * Creates a template from parts that were already accepted.
	 *
	 * @param string                $id         The identifier.
	 * @param string                $name       The plain name.
	 * @param bool                  $enabled    Whether the template is on.
	 * @param int                   $priority   The priority, 0 to Limits::PRIORITY_MAX.
	 * @param array<int, Condition> $conditions The flat list of conditions (all of them must hold); empty when the template has a rule.
	 * @param array<int, Entry>     $entries    The entries.
	 * @param Rule|null             $rule       The rule (groups of conditions), null for a template with the flat list.
	 *
	 * @phpstan-param list<Condition> $conditions
	 * @phpstan-param list<Entry>     $entries
	 */
	private function __construct(
		public readonly string $id,
		public readonly string $name,
		public readonly bool $enabled,
		public readonly int $priority,
		public readonly array $conditions,
		public readonly array $entries,
		public readonly ?Rule $rule = null,
	) {
	}

	/**
	 * A template with a name and no condition and no entry.
	 *
	 * @param string $id   The identifier.
	 * @param string $name The plain name.
	 * @return self|null Null when the identifier or the name is not accepted.
	 */
	public static function blank( string $id, string $name ): ?self {
		$checked = Values::check( 'text', $name, array( 'max' => Limits::NAME_CHARS ) );

		if ( 1 !== preg_match( Limits::ID_PATTERN, $id ) || '' !== $checked[1] ) {
			return null;
		}

		return new self( $id, (string) $checked[0], true, Limits::PRIORITY_DEFAULT, array(), array() );
	}

	/**
	 * Reads a template from whatever came in.
	 *
	 * The template comes back whenever its identifier and its name are right, with the issues of everything else; a caller that writes refuses on any
	 * issue, a caller that renders uses what was accepted. With $strict the entries are read strictly (see Entry::read()).
	 *
	 * @param mixed                   $raw    The candidate: an array with "id", "name", "enabled", "priority", "conditions" (or "rule") and "entries".
	 * @param string                  $path   The path for the issues.
	 * @param bool                    $strict Whether an incomplete group or item of an entry is an issue.
	 * @param bool                    $groups Whether the "rule" key is known: false for a document of the version that has no groups, where it is an unknown field.
	 * @param array<int, string>|null $custom The variable names of the registered ACF mappings that the placeholders of the entries may also use (see Entry::read()); none by default, null only for reading a stored template.
	 * @return array{template: self|null, issues: list<Issue>}
	 */
	public static function read( mixed $raw, string $path = '', bool $strict = false, bool $groups = true, ?array $custom = array() ): array {
		$issues = array();

		if ( ! is_array( $raw ) || array_is_list( $raw ) ) {
			$issues[] = Values::issue( $path, Values::INVALID_TYPE );

			return self::result( null, $issues );
		}

		foreach ( array_keys( $raw ) as $key ) {
			if ( ! is_string( $key ) || ! in_array( $key, self::KEYS, true ) || ( 'rule' === $key && ! $groups ) ) {
				$issues[] = Values::issue( self::join( $path, '?' ), FieldSet::UNKNOWN_FIELD );
			}
		}

		$id   = $raw['id'] ?? null;
		$name = Values::check( 'text', $raw['name'] ?? null, array( 'max' => Limits::NAME_CHARS ) );

		if ( ! is_string( $id ) || 1 !== preg_match( Limits::ID_PATTERN, $id ) ) {
			$issues[] = Values::issue( self::join( $path, 'id' ), Values::INVALID_VALUE );
		}

		if ( '' !== $name[1] ) {
			$issues[] = Values::issue( self::join( $path, 'name' ), $name[1] );
		}

		if ( ! is_string( $id ) || 1 !== preg_match( Limits::ID_PATTERN, $id ) || '' !== $name[1] ) {
			return self::result( null, $issues );
		}

		$enabled  = $raw['enabled'] ?? true;
		$priority = Values::check(
			'int',
			$raw['priority'] ?? Limits::PRIORITY_DEFAULT,
			array(
				'min' => 0,
				'max' => Limits::PRIORITY_MAX,
			)
		);

		if ( ! is_bool( $enabled ) ) {
			$issues[] = Values::issue( self::join( $path, 'enabled' ), Values::INVALID_TYPE );
			$enabled  = true;
		}

		if ( '' !== $priority[1] ) {
			$issues[]    = Values::issue( self::join( $path, 'priority' ), $priority[1] );
			$priority[0] = Limits::PRIORITY_DEFAULT;
		}

		$conditions = self::conditions( $raw['conditions'] ?? null, self::join( $path, 'conditions' ), $issues );
		$entries    = self::entries( $raw['entries'] ?? null, self::join( $path, 'entries' ), $strict, $issues, $custom );
		$rule       = null;

		if ( $groups && null !== ( $raw['rule'] ?? null ) ) {
			// The flat list and the rule are two ways to say the same thing, and a template that says it twice says nothing that can be trusted: the rule is not taken.
			if ( array() !== $conditions ) {
				$issues[] = Values::issue( self::join( $path, 'rule' ), FieldSet::CONFLICTING );
			} else {
				$read = Rule::read( $raw['rule'], self::join( $path, 'rule' ) );

				foreach ( $read['issues'] as $issue ) {
					$issues[] = $issue;
				}

				$rule = $read['rule'];
			}
		}

		return self::result( new self( $id, (string) $name[0], $enabled, (int) $priority[0], $conditions, $entries, $rule ), $issues );
	}

	/**
	 * Whether the template applies to a page: it is on, it has at least one condition and the page meets all of them.
	 *
	 * @param PageFacts $facts The facts of the page.
	 */
	public function matches( PageFacts $facts ): bool {
		if ( ! $this->enabled ) {
			return false;
		}

		if ( null !== $this->rule ) {
			return null !== $this->rule->match( $facts );
		}

		if ( array() === $this->conditions ) {
			return false;
		}

		foreach ( $this->conditions as $condition ) {
			if ( ! $condition->matches( $facts ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether the template could apply to a page but cannot be judged because the terms of the post were not all read: it is on, it has conditions, every
	 * condition that is not about a term holds, and at least one condition about a term is not met by the terms that were read while that list is incomplete.
	 * Such a template is not applied (matches() is false) and is reported, so that a missing result is explained and never mistaken for "does not apply".
	 *
	 * @param PageFacts $facts The facts of the page.
	 */
	public function undecided( PageFacts $facts ): bool {
		if ( $facts->terms_complete || ! $this->enabled ) {
			return false;
		}

		if ( null !== $this->rule ) {
			return null === $this->rule->match( $facts ) && $this->rule->possible( $facts );
		}

		if ( array() === $this->conditions ) {
			return false;
		}

		$gap = false;

		foreach ( $this->conditions as $condition ) {
			if ( Condition::TERM === $condition->kind ) {
				$gap = $gap || ! $condition->matches( $facts );

				continue;
			}

			if ( ! $condition->matches( $facts ) ) {
				return false;
			}
		}

		return $gap;
	}

	/**
	 * The specificity of the template: the sum of the weights of its conditions; for a template with a rule the LARGEST it can have (what a list shows: the specificity that orders the
	 * templates of a page is specificity_for(), which depends on what holds for that page).
	 */
	public function specificity(): int {
		if ( null !== $this->rule ) {
			return $this->rule->max_specificity();
		}

		$sum = 0;

		foreach ( $this->conditions as $condition ) {
			$sum += $condition->weight();
		}

		return $sum;
	}

	/**
	 * The specificity of the template for a page, the first key of the order of the templates that apply to it: for a flat list the sum of the weights of its conditions, for a rule the weight
	 * of what actually holds (an "any" group counts the largest alternative that holds, never the others). Zero for a rule the page does not meet.
	 *
	 * @param PageFacts $facts The facts of the page.
	 */
	public function specificity_for( PageFacts $facts ): int {
		if ( null === $this->rule ) {
			return $this->specificity();
		}

		return $this->rule->match( $facts ) ?? 0;
	}

	/**
	 * Whether the template has a rule instead of the flat list.
	 */
	public function has_rule(): bool {
		return null !== $this->rule;
	}

	/**
	 * The selectors that name the posts the template can apply to, as cheaply as its conditions allow (see Rule::selectors()): empty for a template that applies to nothing (no condition).
	 *
	 * @return list<array{kind: string, subject: string, id: int}>
	 */
	public function selectors(): array {
		return null === $this->rule ? Rule::selectors_of( $this->conditions ) : $this->rule->selectors();
	}

	/**
	 * The entry with an identifier, or null.
	 *
	 * @param string $id The identifier.
	 */
	public function entry( string $id ): ?Entry {
		foreach ( $this->entries as $entry ) {
			if ( $entry->id === $id ) {
				return $entry;
			}
		}

		return null;
	}

	/**
	 * The template with an entry added, or replaced when the identifier is taken.
	 *
	 * @param Entry $entry The entry.
	 * @return self|null Null when the template would hold more than Limits::ENTRIES_PER_TEMPLATE entries.
	 */
	public function with_entry( Entry $entry ): ?self {
		$entries  = array();
		$replaced = false;

		foreach ( $this->entries as $existing ) {
			if ( $existing->id === $entry->id ) {
				$entries[] = $entry;
				$replaced  = true;

				continue;
			}

			$entries[] = $existing;
		}

		if ( ! $replaced ) {
			$entries[] = $entry;
		}

		return count( $entries ) > Limits::ENTRIES_PER_TEMPLATE ? null : new self( $this->id, $this->name, $this->enabled, $this->priority, $this->conditions, $entries, $this->rule );
	}

	/**
	 * The template without an entry.
	 *
	 * @param string $id The identifier of the entry.
	 */
	public function without_entry( string $id ): self {
		return new self( $this->id, $this->name, $this->enabled, $this->priority, $this->conditions, array_values( array_filter( $this->entries, static fn ( Entry $entry ): bool => $entry->id !== $id ) ), $this->rule );
	}

	/**
	 * The template with the name, the switch, the priority and the conditions of another one and its own entries.
	 *
	 * @param self $other The template whose settings are taken.
	 */
	public function with_settings_of( self $other ): self {
		return new self( $this->id, $other->name, $other->enabled, $other->priority, $other->conditions, $this->entries, $other->rule );
	}

	/**
	 * The first identifier "e1", "e2" and so on that no entry of the template has.
	 */
	public function next_entry_id(): string {
		$taken = array();

		foreach ( $this->entries as $entry ) {
			$taken[ $entry->id ] = true;
		}

		for ( $number = 1; $number <= Limits::ENTRIES_PER_TEMPLATE + 1; ++$number ) {
			if ( ! isset( $taken[ 'e' . $number ] ) ) {
				return 'e' . $number;
			}
		}

		return 'e' . ( Limits::ENTRIES_PER_TEMPLATE + 1 );
	}

	/**
	 * The template as plain data, in the order the keys are stored. The key "rule" is there only for a template that has one, so that a template with the flat list is stored byte for byte
	 * as every earlier build stored it.
	 *
	 * @return array<string, mixed> id, name, enabled, priority, conditions, entries and, when there is one, rule.
	 */
	public function to_array(): array {
		$plain = array(
			'id'         => $this->id,
			'name'       => $this->name,
			'enabled'    => $this->enabled,
			'priority'   => $this->priority,
			'conditions' => array_map( static fn ( Condition $condition ): array => $condition->to_array(), $this->conditions ),
			'entries'    => array_map( static fn ( Entry $entry ): array => $entry->to_array(), $this->entries ),
		);

		if ( null !== $this->rule ) {
			$plain['rule'] = $this->rule->to_array();
		}

		return $plain;
	}

	/**
	 * Reads the conditions: a list of at most Limits::CONDITIONS, with the limits of each kind, none twice.
	 *
	 * @param mixed             $raw    The candidate.
	 * @param string            $path   The path.
	 * @param array<int, Issue> $issues The issues so far; this call appends to it.
	 * @return list<Condition>
	 */
	private static function conditions( mixed $raw, string $path, array &$issues ): array {
		if ( null === $raw || array() === $raw ) {
			return array();
		}

		if ( ! is_array( $raw ) || ! array_is_list( $raw ) ) {
			$issues[] = Values::issue( $path, Values::INVALID_TYPE );

			return array();
		}

		if ( count( $raw ) > Limits::CONDITIONS ) {
			$issues[] = Values::issue( $path, FieldSet::TOO_MANY );

			return array();
		}

		$out   = array();
		$seen  = array();
		$count = array(
			Condition::POST_TYPE => 0,
			Condition::TERM      => 0,
			Condition::POST      => 0,
		);

		foreach ( $raw as $index => $item ) {
			$read = Condition::read( $item, $path . '.' . $index );

			foreach ( $read['issues'] as $issue ) {
				$issues[] = $issue;
			}

			$condition = $read['condition'];

			if ( null === $condition ) {
				continue;
			}

			++$count[ $condition->kind ];

			$limit = Condition::TERM === $condition->kind ? Limits::TERM_CONDITIONS : 1;

			if ( $count[ $condition->kind ] > $limit ) {
				$issues[] = Values::issue( $path . '.' . $index, FieldSet::TOO_MANY );

				continue;
			}

			if ( isset( $seen[ $condition->mark() ] ) ) {
				$issues[] = Values::issue( $path . '.' . $index, FieldSet::DUPLICATE );

				continue;
			}

			$seen[ $condition->mark() ] = true;
			$out[]                      = $condition;
		}

		return $out;
	}

	/**
	 * Reads the entries: a list of at most Limits::ENTRIES_PER_TEMPLATE with different identifiers.
	 *
	 * @param mixed                   $raw    The candidate.
	 * @param string                  $path   The path.
	 * @param bool                    $strict Whether an incomplete group or item is an issue.
	 * @param array<int, Issue>       $issues The issues so far; this call appends to it.
	 * @param array<int, string>|null $custom The variable names of the registered ACF mappings the placeholders may also use (see Entry::read()).
	 * @return list<Entry>
	 */
	private static function entries( mixed $raw, string $path, bool $strict, array &$issues, ?array $custom ): array {
		if ( null === $raw || array() === $raw ) {
			return array();
		}

		if ( ! is_array( $raw ) || ! array_is_list( $raw ) ) {
			$issues[] = Values::issue( $path, Values::INVALID_TYPE );

			return array();
		}

		if ( count( $raw ) > Limits::ENTRIES_PER_TEMPLATE ) {
			$issues[] = Values::issue( $path, FieldSet::TOO_MANY );

			return array();
		}

		$out  = array();
		$seen = array();

		foreach ( $raw as $index => $item ) {
			$read = Entry::read( $item, true, $path . '.' . $index, $strict, $custom );

			foreach ( $read['issues'] as $issue ) {
				$issues[] = $issue;
			}

			$entry = $read['entry'];

			if ( null === $entry ) {
				continue;
			}

			if ( isset( $seen[ $entry->id ] ) ) {
				$issues[] = Values::issue( $path . '.' . $index . '.id', FieldSet::DUPLICATE );

				continue;
			}

			$seen[ $entry->id ] = true;
			$out[]              = $entry;
		}

		return $out;
	}

	/**
	 * The answer of read().
	 *
	 * @param self|null         $template The template.
	 * @param array<int, Issue> $issues   The issues.
	 * @return array{template: self|null, issues: list<Issue>}
	 */
	private static function result( ?self $template, array $issues ): array {
		return array(
			'template' => $template,
			'issues'   => array_values( $issues ),
		);
	}

	/**
	 * Joins a path and a name.
	 *
	 * @param string $path The path of the parent.
	 * @param string $name The name of the child.
	 */
	private static function join( string $path, string $name ): string {
		return '' === $path ? $name : $path . '.' . $name;
	}
}
