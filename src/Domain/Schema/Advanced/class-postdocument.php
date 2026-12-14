<?php
/**
 * The schema entries of one post.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Schema\Advanced;

/**
 * The versioned document of one post: at most Limits::ENTRIES_PER_POST typed entries with different identifiers and one choice about the templates
 * ("inherit", the default, or "off": ignore every template for this post). The adapter keeps it as one canonical JSON text of at most
 * Limits::POST_DOCUMENT_BYTES bytes in one row of post meta that is never autoloaded; this class is pure and knows nothing of the storage, the
 * encoding or the size check.
 *
 * What a stored value can be (from_array()): absent (never written), current (version 1 and every record readable), blocked (a version this build does
 * not know) or corrupt (not a document of version 1, an entry that cannot be read, a repeated identifier or more entries than the limit). A blocked or
 * corrupt document is read as an empty one for the output and is never replaced by a write.
 *
 * Per post override: an enabled entry of a post of some type replaces every template entry of the same type on that page, and "off" ignores all the
 * templates (see Composer). Nothing of a template is ever copied into the post.
 */
final class PostDocument {

	public const ABSENT  = 'absent';
	public const CURRENT = 'current';
	public const BLOCKED = 'blocked';
	public const CORRUPT = 'corrupt';

	public const TEMPLATES_INHERIT = 'inherit';
	public const TEMPLATES_OFF     = 'off';

	/**
	 * Creates the document from parts that were already accepted.
	 *
	 * @param array<int, Entry> $entries   The entries.
	 * @param string            $templates TEMPLATES_INHERIT or TEMPLATES_OFF.
	 *
	 * @phpstan-param list<Entry> $entries
	 */
	private function __construct(
		private readonly array $entries,
		private readonly string $templates,
	) {
	}

	/**
	 * The document with no entry.
	 */
	public static function empty(): self {
		return new self( array(), self::TEMPLATES_INHERIT );
	}

	/**
	 * Reads a stored value.
	 *
	 * @param mixed $stored The decoded stored value, null when nothing is stored.
	 * @return array{state: string, document: self}
	 */
	public static function from_array( mixed $stored ): array {
		if ( null === $stored ) {
			return array(
				'state'    => self::ABSENT,
				'document' => self::empty(),
			);
		}

		if ( ! is_array( $stored ) || array_is_list( $stored ) || ! is_int( $stored['v'] ?? null ) ) {
			return self::unreadable( self::CORRUPT );
		}

		if ( $stored['v'] > Limits::DOCUMENT_VERSION ) {
			return self::unreadable( self::BLOCKED );
		}

		if ( $stored['v'] < 1 || array() !== array_diff( array_keys( $stored ), array( 'v', 'templates', 'entries' ) ) ) {
			return self::unreadable( self::CORRUPT );
		}

		$templates = $stored['templates'] ?? self::TEMPLATES_INHERIT;
		$list      = $stored['entries'] ?? array();

		if ( ! is_string( $templates ) || ! in_array( $templates, array( self::TEMPLATES_INHERIT, self::TEMPLATES_OFF ), true ) ) {
			return self::unreadable( self::CORRUPT );
		}

		if ( ! is_array( $list ) || ( array() !== $list && ! array_is_list( $list ) ) || count( $list ) > Limits::ENTRIES_PER_POST ) {
			return self::unreadable( self::CORRUPT );
		}

		$entries = array();
		$seen    = array();

		foreach ( $list as $index => $item ) {
			$read = Entry::read( $item, false, 'entries.' . $index );

			if ( null === $read['entry'] || isset( $seen[ $read['entry']->id ] ) ) {
				return self::unreadable( self::CORRUPT );
			}

			$seen[ $read['entry']->id ] = true;
			$entries[]                  = $read['entry'];
		}

		return array(
			'state'    => self::CURRENT,
			'document' => new self( $entries, $templates ),
		);
	}

	/**
	 * The entries in the order they are stored.
	 *
	 * @return list<Entry>
	 */
	public function entries(): array {
		return $this->entries;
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
	 * The number of entries.
	 */
	public function count(): int {
		return count( $this->entries );
	}

	/**
	 * What the post says about the templates: TEMPLATES_INHERIT or TEMPLATES_OFF.
	 */
	public function templates(): string {
		return $this->templates;
	}

	/**
	 * Whether the document says nothing at all: no entry and the default choice about the templates (such a document is not stored).
	 */
	public function is_empty(): bool {
		return array() === $this->entries && self::TEMPLATES_INHERIT === $this->templates;
	}

	/**
	 * The document with an entry added, or replaced when the identifier is taken (it keeps its place).
	 *
	 * @param Entry $entry The entry.
	 * @return self|null Null when the document would hold more than Limits::ENTRIES_PER_POST entries.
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

		return count( $entries ) > Limits::ENTRIES_PER_POST ? null : new self( $entries, $this->templates );
	}

	/**
	 * The document without an entry.
	 *
	 * @param string $id The identifier of the entry.
	 */
	public function without( string $id ): self {
		return new self( array_values( array_filter( $this->entries, static fn ( Entry $entry ): bool => $entry->id !== $id ) ), $this->templates );
	}

	/**
	 * The document with another choice about the templates.
	 *
	 * @param string $templates TEMPLATES_INHERIT or TEMPLATES_OFF; anything else keeps the current choice.
	 */
	public function with_templates( string $templates ): self {
		if ( ! in_array( $templates, array( self::TEMPLATES_INHERIT, self::TEMPLATES_OFF ), true ) ) {
			return $this;
		}

		return new self( $this->entries, $templates );
	}

	/**
	 * The first identifier "e1", "e2" and so on that no entry has.
	 */
	public function next_id(): string {
		$taken = array();

		foreach ( $this->entries as $entry ) {
			$taken[ $entry->id ] = true;
		}

		for ( $number = 1; $number <= Limits::ENTRIES_PER_POST + 1; ++$number ) {
			if ( ! isset( $taken[ 'e' . $number ] ) ) {
				return 'e' . $number;
			}
		}

		return 'e' . ( Limits::ENTRIES_PER_POST + 1 );
	}

	/**
	 * The document as plain data, in the order the keys are stored: the version, the choice about the templates (only when it is not the default) and the
	 * entries.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		$document = array( 'v' => Limits::DOCUMENT_VERSION );

		if ( self::TEMPLATES_INHERIT !== $this->templates ) {
			$document['templates'] = $this->templates;
		}

		$document['entries'] = array_map( static fn ( Entry $entry ): array => $entry->to_array(), $this->entries );

		return $document;
	}

	/**
	 * The revision of the document: 20 hexadecimal digits that a write has to carry back. An absent document and an empty one have the same revision.
	 */
	public function revision(): string {
		return Canonical::revision( $this->to_array() );
	}

	/**
	 * The digest of what the document makes a page print: the choice about the templates and the entries that are switched on, with their values. A change
	 * of a switched off entry, of the order of the stored keys or of nothing at all keeps it; every change of what a page can print changes it. A document
	 * that makes a page print nothing of its own (no entry is on and the templates are inherited) has the empty digest, the same as no document at all.
	 * It is what the sitemap compares to know that the page output really changed.
	 */
	public function digest(): string {
		$on = array();

		foreach ( $this->entries as $entry ) {
			if ( $entry->enabled ) {
				$on[] = $entry->to_array();
			}
		}

		if ( array() === $on && self::TEMPLATES_INHERIT === $this->templates ) {
			return '';
		}

		return Canonical::hash(
			array(
				'templates' => $this->templates,
				'entries'   => $on,
			)
		);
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
