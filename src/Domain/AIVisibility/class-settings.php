<?php
/**
 * What an administrator chose for the llms.txt guide and the brand sampling.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AIVisibility;

use MagneroSEO\Domain\AI\Document;
use MagneroSEO\Domain\AI\Shape;

/**
 * The versioned document of the choices, as plain data with no secret in it: the module switch (OFF until somebody turns it on), and two independent parts.
 *
 *  - The llms.txt guide: its own switch (OFF), the title and the plain summary of the site as the guide says them (an empty title means the name of the site), and the groups of the guide (Group: an explicit list of posts or
 *    one post type, with their limits). Nothing is published because of a stored choice alone: the guide is served only while the module and its switch are on and at least one group is chosen, and only what is public
 *    at the time of each request (see LlmsDocument). The switch records the time it was turned on.
 *  - The brand sampling: the brand names to look for (at most Limits::BRANDS_MAX), the prompts an administrator wrote (at most Limits::PROMPTS_MAX, each of at most Limits::PROMPT_CHARS characters), the ceiling of the
 *    tokens of an answer and the days a sample is kept. It has no switch of its own: a sample is a call that an administrator starts, one prompt at a time, after consenting to the exact payload (see SamplePayload), and it
 *    needs the AI family to be ready (a model, a key, a budget). A prompt keeps its number while its text is the same, so that the samples of a prompt stay together.
 *
 * Every change makes the revision grow by one, so a form opened on an older revision is refused; every writer also names the exact stored text it is based on (Store). A stored value that is not exactly what to_array()
 * writes is not a Settings: from_stored() answers null and the caller keeps what is stored and refuses to replace it.
 */
final class Settings implements Document {

	/**
	 * The version of the document.
	 */
	public const VERSION = 1;

	/**
	 * Creates the value; defaults() and from_stored() are the way in.
	 *
	 * @param int                                $revision   The revision.
	 * @param int                                $next_id    The number the next new prompt gets.
	 * @param bool                               $enabled    The module switch.
	 * @param bool                               $llms_on    The switch of the guide.
	 * @param int                                $armed_at   The time the guide was last switched on (0 for never).
	 * @param string                             $title      The title of the guide, empty for the name of the site.
	 * @param string                             $summary    The plain summary of the guide, empty for none.
	 * @param array                              $groups     The groups of the guide.
	 * @param array                              $brands     The brand names.
	 * @param list<array{id: int, text: string}> $prompts    The prompts.
	 * @param int                                $max_tokens The ceiling of the tokens of an answer.
	 * @param int                                $retention  The days a sample is kept.
	 *
	 * @phpstan-param list<Group> $groups
	 * @phpstan-param list<string> $brands
	 */
	private function __construct(
		private readonly int $revision,
		private readonly int $next_id,
		private readonly bool $enabled,
		private readonly bool $llms_on,
		private readonly int $armed_at,
		private readonly string $title,
		private readonly string $summary,
		private readonly array $groups,
		private readonly array $brands,
		private readonly array $prompts,
		private readonly int $max_tokens,
		private readonly int $retention,
	) {
	}

	/**
	 * The settings of a site that chose nothing: everything off, no group, no brand, no prompt.
	 */
	public static function defaults(): self {
		return new self( 0, 1, false, false, 0, '', '', array(), array(), array(), Limits::TOKENS_DEFAULT, Limits::RETENTION_DEFAULT );
	}

	/**
	 * Reads a stored document; null when it is not exactly what to_array() writes.
	 *
	 * @param array<array-key, mixed> $document The decoded document.
	 */
	public static function from_stored( array $document ): ?self {
		if ( ! Shape::exact( $document, array( 'version', 'revision', 'next_id', 'enabled', 'llms', 'sampling' ) ) || self::VERSION !== $document['version'] ) {
			return null;
		}

		$llms     = $document['llms'];
		$sampling = $document['sampling'];

		if ( ! Shape::whole( $document['revision'], 0, 2147483647 ) || ! Shape::whole( $document['next_id'], 1, 2147483647 ) || ! is_bool( $document['enabled'] ) ) {
			return null;
		}

		if ( ! Shape::exact( $llms, array( 'enabled', 'armed_at', 'title', 'summary', 'groups' ) ) || ! is_bool( $llms['enabled'] ) || ! Shape::whole( $llms['armed_at'], 0, 4102444800 ) || ! is_string( $llms['title'] ) || ! is_string( $llms['summary'] ) || ! Shape::list_of( $llms['groups'], Limits::GROUPS_MAX ) ) {
			return null;
		}

		if ( Shape::clean( $llms['title'], Limits::TITLE_CHARS ) !== $llms['title'] || Shape::clean( $llms['summary'], Limits::SUMMARY_CHARS ) !== $llms['summary'] ) {
			return null;
		}

		if ( ! Shape::exact( $sampling, array( 'brands', 'prompts', 'max_tokens', 'retention' ) ) || ! Shape::list_of( $sampling['brands'], Limits::BRANDS_MAX ) || ! Shape::list_of( $sampling['prompts'], Limits::PROMPTS_MAX ) || ! Shape::whole( $sampling['max_tokens'], Limits::TOKENS_MIN, Limits::TOKENS_MAX ) || ! Shape::whole( $sampling['retention'], Limits::RETENTION_MIN, Limits::RETENTION_MAX ) ) {
			return null;
		}

		$groups  = array();
		$entries = 0;

		foreach ( $llms['groups'] as $row ) {
			$group = Group::from_stored( $row );

			if ( null === $group ) {
				return null;
			}

			$entries += $group->limit;
			$groups[] = $group;
		}

		if ( $entries > Limits::TOTAL_ENTRIES ) {
			return null;
		}

		$brands = array();

		foreach ( $sampling['brands'] as $brand ) {
			if ( ! is_string( $brand ) || '' === $brand || Shape::clean( $brand, Limits::BRAND_CHARS ) !== $brand || in_array( $brand, $brands, true ) ) {
				return null;
			}

			$brands[] = $brand;
		}

		$prompts = array();
		$ids     = array();

		foreach ( $sampling['prompts'] as $row ) {
			if ( ! Shape::exact( $row, array( 'id', 'text' ) ) || ! Shape::whole( $row['id'], 1, $document['next_id'] - 1 ) || ! is_string( $row['text'] ) || '' === $row['text'] || Shape::clean( $row['text'], Limits::PROMPT_CHARS ) !== $row['text'] || isset( $ids[ $row['id'] ] ) ) {
				return null;
			}

			$ids[ $row['id'] ] = true;
			$prompts[]         = array(
				'id'   => $row['id'],
				'text' => $row['text'],
			);
		}

		return new self( $document['revision'], $document['next_id'], $document['enabled'], $llms['enabled'], $llms['armed_at'], $llms['title'], $llms['summary'], $groups, $brands, $prompts, $sampling['max_tokens'], $sampling['retention'] );
	}

	/**
	 * The document that is stored.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'version'  => self::VERSION,
			'revision' => $this->revision,
			'next_id'  => $this->next_id,
			'enabled'  => $this->enabled,
			'llms'     => array(
				'enabled'  => $this->llms_on,
				'armed_at' => $this->armed_at,
				'title'    => $this->title,
				'summary'  => $this->summary,
				'groups'   => array_map( static fn ( Group $group ): array => $group->to_array(), $this->groups ),
			),
			'sampling' => array(
				'brands'     => $this->brands,
				'prompts'    => $this->prompts,
				'max_tokens' => $this->max_tokens,
				'retention'  => $this->retention,
			),
		);
	}

	/**
	 * The revision.
	 */
	public function revision(): int {
		return $this->revision;
	}

	/**
	 * The module switch.
	 */
	public function enabled(): bool {
		return $this->enabled;
	}

	/**
	 * The switch of the guide.
	 */
	public function llms_on(): bool {
		return $this->llms_on;
	}

	/**
	 * The time the guide was last switched on, 0 for never.
	 */
	public function armed_at(): int {
		return $this->armed_at;
	}

	/**
	 * The title of the guide, an empty text for the name of the site.
	 */
	public function title(): string {
		return $this->title;
	}

	/**
	 * The plain summary of the guide, an empty text for none.
	 */
	public function summary(): string {
		return $this->summary;
	}

	/**
	 * The groups of the guide.
	 *
	 * @return list<Group>
	 */
	public function groups(): array {
		return $this->groups;
	}

	/**
	 * The brand names.
	 *
	 * @return list<string>
	 */
	public function brands(): array {
		return $this->brands;
	}

	/**
	 * The prompts.
	 *
	 * @return list<array{id: int, text: string}>
	 */
	public function prompts(): array {
		return $this->prompts;
	}

	/**
	 * The text of a prompt, null when there is none with the number.
	 *
	 * @param int $id The number of the prompt.
	 */
	public function prompt( int $id ): ?string {
		foreach ( $this->prompts as $row ) {
			if ( $row['id'] === $id ) {
				return $row['text'];
			}
		}

		return null;
	}

	/**
	 * The ceiling of the tokens of an answer of a sample.
	 */
	public function max_tokens(): int {
		return $this->max_tokens;
	}

	/**
	 * The days a sample is kept.
	 */
	public function retention(): int {
		return $this->retention;
	}

	/**
	 * Whether the guide can be served under these settings: the module and the guide are on and at least one group is chosen.
	 */
	public function llms_ready(): bool {
		return $this->enabled && $this->llms_on && array() !== $this->groups;
	}

	/**
	 * Whether another value holds exactly the same choices (the revision, and the counter of the prompts, are not choices).
	 *
	 * @param self $other The other settings.
	 */
	public function same_choices( self $other ): bool {
		$mine   = $this->to_array();
		$theirs = $other->to_array();

		unset( $mine['revision'], $theirs['revision'], $mine['next_id'], $theirs['next_id'] );

		return $mine === $theirs;
	}

	/**
	 * The same choices with the revision that follows the revision of the settings a write was based on: a change made of several steps still grows the revision by exactly one.
	 *
	 * @param self $base The settings the change was based on.
	 */
	public function settled( self $base ): self {
		return new self( $base->revision + 1, $this->next_id, $this->enabled, $this->llms_on, $this->armed_at, $this->title, $this->summary, $this->groups, $this->brands, $this->prompts, $this->max_tokens, $this->retention );
	}

	/**
	 * The settings with the module switch changed.
	 *
	 * @param bool $enabled The module switch.
	 */
	public function with_enabled( bool $enabled ): self {
		return $this->made( $this->next_id, $enabled, $this->llms_on, $this->armed_at, $this->title, $this->summary, $this->groups, $this->brands, $this->prompts, $this->max_tokens, $this->retention );
	}

	/**
	 * The settings with the switch of the guide changed; switching it on records the time.
	 *
	 * @param bool $on  The switch.
	 * @param int  $now The Unix time.
	 */
	public function with_llms_on( bool $on, int $now ): self {
		return $this->made( $this->next_id, $this->enabled, $on, $on && ! $this->llms_on ? $now : $this->armed_at, $this->title, $this->summary, $this->groups, $this->brands, $this->prompts, $this->max_tokens, $this->retention );
	}

	/**
	 * The settings with another title and summary of the guide (an empty text for none); null when one is not plain text within its bound (nothing is cut or repaired: a text that is changed by cleaning is refused).
	 *
	 * @param mixed $title   The title as it was typed.
	 * @param mixed $summary The summary as it was typed.
	 */
	public function with_text( mixed $title, mixed $summary ): ?self {
		$clean_title   = self::plain( $title, Limits::TITLE_CHARS, true );
		$clean_summary = self::plain( $summary, Limits::SUMMARY_CHARS, true );

		if ( null === $clean_title || null === $clean_summary ) {
			return null;
		}

		return $this->made( $this->next_id, $this->enabled, $this->llms_on, $this->armed_at, $clean_title, $clean_summary, $this->groups, $this->brands, $this->prompts, $this->max_tokens, $this->retention );
	}

	/**
	 * The settings with another list of groups (an empty list takes them all away); null when it is not a list of at most Limits::GROUPS_MAX groups that Group accepts, whose limits add up to at most Limits::TOTAL_ENTRIES.
	 *
	 * @param mixed $groups The list.
	 */
	public function with_groups( mixed $groups ): ?self {
		if ( ! Shape::list_of( $groups, Limits::GROUPS_MAX ) ) {
			return null;
		}

		$made    = array();
		$entries = 0;

		foreach ( $groups as $raw ) {
			$group = Group::make( $raw );

			if ( null === $group ) {
				return null;
			}

			$entries += $group->limit;
			$made[]   = $group;
		}

		if ( $entries > Limits::TOTAL_ENTRIES ) {
			return null;
		}

		return $this->made( $this->next_id, $this->enabled, $this->llms_on, $this->armed_at, $this->title, $this->summary, $made, $this->brands, $this->prompts, $this->max_tokens, $this->retention );
	}

	/**
	 * The settings with other brand names (an empty list takes them away); null when it is not a list of at most Limits::BRANDS_MAX plain names, each within its bound, with no repeat.
	 *
	 * @param mixed $brands The list.
	 */
	public function with_brands( mixed $brands ): ?self {
		if ( ! Shape::list_of( $brands, Limits::BRANDS_MAX ) ) {
			return null;
		}

		$made = array();

		foreach ( $brands as $brand ) {
			$clean = self::plain( $brand, Limits::BRAND_CHARS, false );

			if ( null === $clean || in_array( $clean, $made, true ) ) {
				return null;
			}

			$made[] = $clean;
		}

		return $this->made( $this->next_id, $this->enabled, $this->llms_on, $this->armed_at, $this->title, $this->summary, $this->groups, $made, $this->prompts, $this->max_tokens, $this->retention );
	}

	/**
	 * The settings with other prompts (an empty list takes them away): a prompt whose text is already there keeps its number, a new one gets the next. Null when it is not a list of at most Limits::PROMPTS_MAX plain
	 * texts, each of one to Limits::PROMPT_CHARS characters, with no repeat.
	 *
	 * @param mixed $texts The list of texts.
	 */
	public function with_prompts( mixed $texts ): ?self {
		if ( ! Shape::list_of( $texts, Limits::PROMPTS_MAX ) ) {
			return null;
		}

		$known   = array();
		$made    = array();
		$next_id = $this->next_id;

		foreach ( $this->prompts as $row ) {
			$known[ $row['text'] ] = $row['id'];
		}

		foreach ( $texts as $raw ) {
			$text = self::plain( $raw, Limits::PROMPT_CHARS, false );

			if ( null === $text || isset( $made[ $text ] ) ) {
				return null;
			}

			$made[ $text ] = $known[ $text ] ?? $next_id++;
		}

		$rows = array();

		foreach ( $made as $text => $id ) {
			$rows[] = array(
				'id'   => $id,
				'text' => (string) $text,
			);
		}

		return $this->made( $next_id, $this->enabled, $this->llms_on, $this->armed_at, $this->title, $this->summary, $this->groups, $this->brands, $rows, $this->max_tokens, $this->retention );
	}

	/**
	 * The settings with another ceiling of the tokens of an answer and another number of days a sample is kept; null when one is out of bounds.
	 *
	 * @param mixed $max_tokens The ceiling.
	 * @param mixed $retention  The days.
	 */
	public function with_sampling( mixed $max_tokens, mixed $retention ): ?self {
		if ( ! Shape::whole( $max_tokens, Limits::TOKENS_MIN, Limits::TOKENS_MAX ) || ! Shape::whole( $retention, Limits::RETENTION_MIN, Limits::RETENTION_MAX ) ) {
			return null;
		}

		return $this->made( $this->next_id, $this->enabled, $this->llms_on, $this->armed_at, $this->title, $this->summary, $this->groups, $this->brands, $this->prompts, $max_tokens, $retention );
	}

	/**
	 * A typed text as plain text: trimmed, runs of white space squeezed to one space, and refused (null) when it has an angle bracket or a control character (cleaning would change it), is longer than the bound, or is empty
	 * and an empty text is not allowed. Nothing is cut or repaired.
	 *
	 * @param mixed $value        The text as it was typed.
	 * @param int   $max          The most characters.
	 * @param bool  $may_be_empty Whether an empty text is a value.
	 */
	private static function plain( mixed $value, int $max, bool $may_be_empty ): ?string {
		if ( ! is_string( $value ) || ! mb_check_encoding( $value, 'UTF-8' ) ) {
			return null;
		}

		$squeezed = trim( (string) preg_replace( '/\s+/u', ' ', $value ) );

		if ( Shape::clean( $squeezed, 100000 ) !== $squeezed || mb_strlen( $squeezed, 'UTF-8' ) > $max ) {
			return null;
		}

		return '' === $squeezed && ! $may_be_empty ? null : $squeezed;
	}

	/**
	 * Makes the next settings: the same document with one more revision.
	 *
	 * @param int                                $next_id    The number the next new prompt gets.
	 * @param bool                               $enabled    The module switch.
	 * @param bool                               $llms_on    The switch of the guide.
	 * @param int                                $armed_at   The time the guide was last switched on.
	 * @param string                             $title      The title.
	 * @param string                             $summary    The summary.
	 * @param array                              $groups     The groups.
	 * @param array                              $brands     The brand names.
	 * @param list<array{id: int, text: string}> $prompts    The prompts.
	 * @param int                                $max_tokens The ceiling of the tokens of an answer.
	 * @param int                                $retention  The days a sample is kept.
	 *
	 * @phpstan-param list<Group> $groups
	 * @phpstan-param list<string> $brands
	 */
	private function made( int $next_id, bool $enabled, bool $llms_on, int $armed_at, string $title, string $summary, array $groups, array $brands, array $prompts, int $max_tokens, int $retention ): self {
		return new self( $this->revision + 1, $next_id, $enabled, $llms_on, $armed_at, $title, $summary, $groups, $brands, $prompts, $max_tokens, $retention );
	}
}
