<?php
/**
 * The collection of the schema templates of the site.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Schema\Advanced;

/**
 * The versioned collection of the schema templates: at most Limits::TEMPLATES templates with different identifiers, in one document that the adapter
 * keeps as one canonical JSON text of at most Limits::TEMPLATE_DOCUMENT_BYTES bytes in one option that is never autoloaded. Pure: the storage, the
 * encoding and the size check belong to the adapter.
 *
 * What a stored value can be (from_array()): absent (never written), current (version 1 and every record readable), blocked (a version this build does
 * not know) or corrupt (not a document of version 1, a record that cannot be read, a repeated identifier or more records than the limit). A blocked or
 * corrupt document is read as an empty one for the output and is never replaced by a write.
 *
 * Order of the templates that apply to a page (matching()): the specificity first (the sum of the weights of the conditions: a post 100, a term 10, a
 * post type 1; for a template with a rule the weight of what actually holds for the page, see Template::specificity_for()), the larger first; then the
 * priority, the larger first; then the identifier, in byte order. A template that is off, one without any condition and one whose conditions the page
 * does not all meet is not in the list. The order is a pure function of the document and the facts of the page, so the same page always gets the same
 * templates in the same order.
 *
 * The version of the document is a result of its content (Limits::TEMPLATE_GROUP_VERSION): without a rule it is Limits::DOCUMENT_VERSION, exactly the
 * document every earlier build wrote and reads back (so nothing is migrated by reading, and a build that knows no groups can take the product back); with
 * at least one rule it is version 2, which such a build reads as newer and never replaces. A version 2 document with no rule and a version 1 document
 * with one are corrupt, and a rule that cannot be read makes the document corrupt rather than a template that silently applies to nothing.
 */
final class TemplateDocument {

	public const ABSENT  = 'absent';
	public const CURRENT = 'current';
	public const BLOCKED = 'blocked';
	public const CORRUPT = 'corrupt';

	/**
	 * Creates the collection from templates that were already accepted.
	 *
	 * @param array<int, Template> $templates The templates.
	 *
	 * @phpstan-param list<Template> $templates
	 */
	private function __construct( private readonly array $templates ) {
	}

	/**
	 * The collection with no template.
	 */
	public static function empty(): self {
		return new self( array() );
	}

	/**
	 * Reads a stored value.
	 *
	 * This is the stored-read path, so the text of a template is never judged against the registry of ACF mappings of today: every well formed variable name
	 * ("acf_" and an alias) is kept as it was stored (the default of $custom, null), and a variable that is not registered any more simply has no value on a page (the
	 * field is left out with its fixed note). A writer never reads through here to check a new template; it reads the new template itself with the registry of the site.
	 *
	 * @param mixed                   $stored The decoded stored value, null when nothing is stored.
	 * @param array<int, string>|null $custom The variable names the placeholders may also use (see Entry::read()); null (the default) keeps every well formed variable name.
	 * @return array{state: string, document: self}
	 */
	public static function from_array( mixed $stored, ?array $custom = null ): array {
		if ( null === $stored ) {
			return array(
				'state'    => self::ABSENT,
				'document' => self::empty(),
			);
		}

		if ( ! is_array( $stored ) || array_is_list( $stored ) || ! is_int( $stored['v'] ?? null ) ) {
			return self::unreadable( self::CORRUPT );
		}

		if ( $stored['v'] > Limits::TEMPLATE_GROUP_VERSION ) {
			return self::unreadable( self::BLOCKED );
		}

		if ( $stored['v'] < 1 || array() !== array_diff( array_keys( $stored ), array( 'v', 'templates' ) ) ) {
			return self::unreadable( self::CORRUPT );
		}

		$list = $stored['templates'] ?? array();

		if ( ! is_array( $list ) || ( array() !== $list && ! array_is_list( $list ) ) || count( $list ) > Limits::TEMPLATES ) {
			return self::unreadable( self::CORRUPT );
		}

		// The version says whether the document may hold a condition group: version 1 is the document of every earlier build, in which the key "rule" does not exist.
		$groups    = Limits::TEMPLATE_GROUP_VERSION === $stored['v'];
		$templates = array();
		$seen      = array();

		foreach ( $list as $index => $item ) {
			$read = Template::read( $item, 'templates.' . $index, false, $groups, $custom );

			if ( null === $read['template'] || isset( $seen[ $read['template']->id ] ) ) {
				return self::unreadable( self::CORRUPT );
			}

			// A rule that could not be read is never dropped: the template would then apply to nothing without anybody having said so.
			if ( is_array( $item ) && null !== ( $item['rule'] ?? null ) && ! $read['template']->has_rule() ) {
				return self::unreadable( self::CORRUPT );
			}

			$seen[ $read['template']->id ] = true;
			$templates[]                   = $read['template'];
		}

		$document = new self( $templates );

		// A version 2 document without a group, and a version 1 document with one (it cannot be read as one), are not documents this build writes: the version is a result of the content.
		if ( $document->has_groups() !== $groups ) {
			return self::unreadable( self::CORRUPT );
		}

		return array(
			'state'    => self::CURRENT,
			'document' => $document,
		);
	}

	/**
	 * Whether any template has a rule (a group of conditions) instead of the flat list: the one fact that makes the document version 2.
	 */
	public function has_groups(): bool {
		foreach ( $this->templates as $template ) {
			if ( $template->has_rule() ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The templates in the order they are stored.
	 *
	 * @return list<Template>
	 */
	public function all(): array {
		return $this->templates;
	}

	/**
	 * The number of templates.
	 */
	public function count(): int {
		return count( $this->templates );
	}

	/**
	 * The template with an identifier, or null.
	 *
	 * @param string $id The identifier.
	 */
	public function get( string $id ): ?Template {
		foreach ( $this->templates as $template ) {
			if ( $template->id === $id ) {
				return $template;
			}
		}

		return null;
	}

	/**
	 * The collection with a template added, or replaced when the identifier is taken (it keeps its place).
	 *
	 * @param Template $template The template.
	 * @return self|null Null when the collection would hold more than Limits::TEMPLATES templates.
	 */
	public function with( Template $template ): ?self {
		$templates = array();
		$replaced  = false;

		foreach ( $this->templates as $existing ) {
			if ( $existing->id === $template->id ) {
				$templates[] = $template;
				$replaced    = true;

				continue;
			}

			$templates[] = $existing;
		}

		if ( ! $replaced ) {
			$templates[] = $template;
		}

		return count( $templates ) > Limits::TEMPLATES ? null : new self( $templates );
	}

	/**
	 * The collection without a template.
	 *
	 * @param string $id The identifier of the template.
	 */
	public function without( string $id ): self {
		return new self( array_values( array_filter( $this->templates, static fn ( Template $template ): bool => $template->id !== $id ) ) );
	}

	/**
	 * The templates that apply to a page, in the order they are used (see the class comment).
	 *
	 * @param PageFacts $facts The facts of the page.
	 * @return list<Template>
	 */
	public function matching( PageFacts $facts ): array {
		$matched = array();

		foreach ( $this->templates as $template ) {
			if ( $template->matches( $facts ) ) {
				$matched[] = $template;
			}
		}

		usort(
			$matched,
			static function ( Template $a, Template $b ) use ( $facts ): int {
				$first  = $a->specificity_for( $facts );
				$second = $b->specificity_for( $facts );

				if ( $first !== $second ) {
					return $second <=> $first;
				}

				if ( $a->priority !== $b->priority ) {
					return $b->priority <=> $a->priority;
				}

				return strcmp( $a->id, $b->id );
			}
		);

		return $matched;
	}

	/**
	 * The templates that could apply to a page but cannot be judged because the terms of the post were not all read (see Template::undecided()), in the
	 * order they are stored. Empty when the terms are complete.
	 *
	 * @param PageFacts $facts The facts of the page.
	 * @return list<Template>
	 */
	public function undecided( PageFacts $facts ): array {
		$out = array();

		foreach ( $this->templates as $template ) {
			if ( $template->undecided( $facts ) ) {
				$out[] = $template;
			}
		}

		return $out;
	}

	/**
	 * The first identifier "t1", "t2" and so on that no template has.
	 */
	public function next_id(): string {
		$taken = array();

		foreach ( $this->templates as $template ) {
			$taken[ $template->id ] = true;
		}

		for ( $number = 1; $number <= Limits::TEMPLATES + 1; ++$number ) {
			if ( ! isset( $taken[ 't' . $number ] ) ) {
				return 't' . $number;
			}
		}

		return 't' . ( Limits::TEMPLATES + 1 );
	}

	/**
	 * The collection as plain data, in the order the keys are stored.
	 *
	 * @return array{v: int, templates: list<array<string, mixed>>}
	 */
	public function to_array(): array {
		return array(
			'v'         => $this->has_groups() ? Limits::TEMPLATE_GROUP_VERSION : Limits::DOCUMENT_VERSION,
			'templates' => array_map( static fn ( Template $template ): array => $template->to_array(), $this->templates ),
		);
	}

	/**
	 * The revision of the collection: 20 hexadecimal digits that a write has to carry back. An absent collection and an empty one have the same revision.
	 */
	public function revision(): string {
		return Canonical::revision( $this->to_array() );
	}

	/**
	 * The answer for a stored value that cannot be used.
	 *
	 * @param string $state BLOCKED or CORRUPT.
	 * @return array{state: string, document: self}
	 */
	private static function unreadable( string $state ): array {
		return array(
			'state'    => $state,
			'document' => self::empty(),
		);
	}
}
