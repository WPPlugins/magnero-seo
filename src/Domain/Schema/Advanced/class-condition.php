<?php
/**
 * One bounded condition of a schema template.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Schema\Advanced;

use MagneroSEO\Domain\Issue;

/**
 * One condition a post has to meet for a template to apply, of exactly three kinds and nothing else: its post type ("post_type", with the slug of the
 * type), one of its terms ("term", with the taxonomy and the term ID) or the post itself ("post", with the post ID). There is no expression, no pattern,
 * no hook name, no callback and no way to name code: a condition is a kind and one or two plain values, and it is judged against PageFacts alone.
 *
 * Specificity (the first key of the order of the templates, see TemplateDocument::matching()): a post condition weighs 100, a term condition 10 and a
 * post type condition 1; the specificity of a template is the sum of its conditions.
 */
final class Condition {

	public const POST_TYPE = 'post_type';
	public const TERM      = 'term';
	public const POST      = 'post';

	/**
	 * The kinds.
	 */
	public const KINDS = array( self::POST_TYPE, self::TERM, self::POST );

	/**
	 * Creates a condition from parts that were already accepted.
	 *
	 * @param string $kind    One of KINDS.
	 * @param string $subject The post type slug (POST_TYPE) or the taxonomy slug (TERM); empty for POST.
	 * @param int    $id      The term ID (TERM) or the post ID (POST); zero for POST_TYPE.
	 */
	private function __construct(
		public readonly string $kind,
		public readonly string $subject,
		public readonly int $id,
	) {
	}

	/**
	 * Reads a condition: an array with "kind" and the one or two values of the kind ("post_type"; "taxonomy" and "term_id"; "post_id"), nothing else.
	 *
	 * @param mixed  $raw  The candidate.
	 * @param string $path The path for the issues.
	 * @return array{condition: self|null, issues: list<Issue>}
	 */
	public static function read( mixed $raw, string $path ): array {
		$issues = array();

		if ( ! is_array( $raw ) || array_is_list( $raw ) ) {
			$issues[] = Values::issue( $path, Values::INVALID_TYPE );

			return self::result( null, $issues );
		}

		$kind = $raw['kind'] ?? null;

		if ( ! is_string( $kind ) || ! in_array( $kind, self::KINDS, true ) ) {
			$issues[] = Values::issue( self::join( $path, 'kind' ), Values::INVALID_CHOICE );

			return self::result( null, $issues );
		}

		$allowed = match ( $kind ) {
			self::POST_TYPE => array( 'kind', 'post_type' ),
			self::TERM => array( 'kind', 'taxonomy', 'term_id' ),
			default => array( 'kind', 'post_id' ),
		};

		foreach ( array_keys( $raw ) as $key ) {
			if ( ! is_string( $key ) || ! in_array( $key, $allowed, true ) ) {
				$issues[] = Values::issue( self::join( $path, '?' ), FieldSet::UNKNOWN_FIELD );
			}
		}

		$condition = match ( $kind ) {
			self::POST_TYPE => self::of_type( $raw, $path, $issues ),
			self::TERM => self::of_term( $raw, $path, $issues ),
			default => self::of_post( $raw, $path, $issues ),
		};

		return self::result( array() === $issues ? $condition : null, $issues );
	}

	/**
	 * Whether the page meets the condition.
	 *
	 * @param PageFacts $facts The facts of the page.
	 */
	public function matches( PageFacts $facts ): bool {
		return match ( $this->kind ) {
			self::POST_TYPE => $facts->post_type === $this->subject,
			self::TERM => $facts->has_term( $this->subject, $this->id ),
			default => $facts->post_id === $this->id,
		};
	}

	/**
	 * The weight of the condition in the specificity of a template.
	 */
	public function weight(): int {
		return match ( $this->kind ) {
			self::POST => 100,
			self::TERM => 10,
			default => 1,
		};
	}

	/**
	 * A text that is the same for two conditions that say the same thing.
	 */
	public function mark(): string {
		return $this->kind . '|' . $this->subject . '|' . $this->id;
	}

	/**
	 * The condition as plain data.
	 *
	 * @return array<string, int|string>
	 */
	public function to_array(): array {
		return match ( $this->kind ) {
			self::POST_TYPE => array(
				'kind'      => self::POST_TYPE,
				'post_type' => $this->subject,
			),
			self::TERM => array(
				'kind'     => self::TERM,
				'taxonomy' => $this->subject,
				'term_id'  => $this->id,
			),
			default => array(
				'kind'    => self::POST,
				'post_id' => $this->id,
			),
		};
	}

	/**
	 * The condition on a post type.
	 *
	 * @param array<array-key, mixed> $raw    The candidate.
	 * @param string                  $path   The path.
	 * @param array<int, Issue>       $issues The issues so far.
	 */
	private static function of_type( array $raw, string $path, array &$issues ): ?self {
		$slug = self::slug( $raw['post_type'] ?? null, 20, self::join( $path, 'post_type' ), $issues );

		return null === $slug ? null : new self( self::POST_TYPE, $slug, 0 );
	}

	/**
	 * The condition on a term.
	 *
	 * @param array<array-key, mixed> $raw    The candidate.
	 * @param string                  $path   The path.
	 * @param array<int, Issue>       $issues The issues so far.
	 */
	private static function of_term( array $raw, string $path, array &$issues ): ?self {
		$taxonomy = self::slug( $raw['taxonomy'] ?? null, 32, self::join( $path, 'taxonomy' ), $issues );
		$term_id  = self::id( $raw['term_id'] ?? null, self::join( $path, 'term_id' ), $issues );

		return null === $taxonomy || null === $term_id ? null : new self( self::TERM, $taxonomy, $term_id );
	}

	/**
	 * The condition on one post.
	 *
	 * @param array<array-key, mixed> $raw    The candidate.
	 * @param string                  $path   The path.
	 * @param array<int, Issue>       $issues The issues so far.
	 */
	private static function of_post( array $raw, string $path, array &$issues ): ?self {
		$post_id = self::id( $raw['post_id'] ?? null, self::join( $path, 'post_id' ), $issues );

		return null === $post_id ? null : new self( self::POST, '', $post_id );
	}

	/**
	 * A slug of a post type or a taxonomy: lower case letters, digits, hyphens and underscores.
	 *
	 * @param mixed             $value  The candidate.
	 * @param int               $max    The most characters.
	 * @param string            $path   The path.
	 * @param array<int, Issue> $issues The issues so far.
	 */
	private static function slug( mixed $value, int $max, string $path, array &$issues ): ?string {
		if ( ! is_string( $value ) || 1 !== preg_match( '/\A[a-z0-9_\-]{1,' . $max . '}\z/', $value ) ) {
			$issues[] = Values::issue( $path, Values::INVALID_VALUE );

			return null;
		}

		return $value;
	}

	/**
	 * A positive whole number: a post ID or a term ID.
	 *
	 * @param mixed             $value  The candidate.
	 * @param string            $path   The path.
	 * @param array<int, Issue> $issues The issues so far.
	 */
	private static function id( mixed $value, string $path, array &$issues ): ?int {
		$checked = Values::check(
			'int',
			$value,
			array(
				'min' => 1,
				'max' => 2147483647,
			)
		);

		if ( '' !== $checked[1] ) {
			$issues[] = Values::issue( $path, $checked[1] );

			return null;
		}

		return (int) $checked[0];
	}

	/**
	 * The answer of read().
	 *
	 * @param self|null         $condition The condition.
	 * @param array<int, Issue> $issues    The issues.
	 * @return array{condition: self|null, issues: list<Issue>}
	 */
	private static function result( ?self $condition, array $issues ): array {
		return array(
			'condition' => $condition,
			'issues'    => array_values( $issues ),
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
