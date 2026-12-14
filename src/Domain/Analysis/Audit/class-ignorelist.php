<?php
/**
 * The findings an administrator chose to ignore.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\Audit;

use MagneroSEO\Domain\Analysis\Document;

/**
 * The ignore list of the audit (ANA-06): whole rules, and single (rule, post) pairs. Bounded by MAX_OBJECTS pairs and the number of
 * rules, so it cannot grow with the site. Only rules of the catalog can be ignored. Stored as {"v":1,"r":["rule"],"o":[["rule",12]]}.
 * A change that would not fit, or names an unknown rule or post, is refused (null), never trimmed.
 */
final class IgnoreList {

	public const VERSION = 1;

	public const MAX_OBJECTS = 200;

	/**
	 * Creates the list; blank() and from_document() are the way in.
	 *
	 * @param string[]                                   $rules   Ignored rules.
	 * @param array<int, array{rule: string, post: int}> $objects Ignored (rule, post) pairs.
	 */
	private function __construct( public readonly array $rules, public readonly array $objects ) {
	}

	/**
	 * An empty list.
	 */
	public static function blank(): self {
		return new self( array(), array() );
	}

	/**
	 * Whether a finding is ignored: its rule is, or (for a post rule) the pair is.
	 *
	 * @param string   $rule    Rule id.
	 * @param int|null $post_id Post id of the finding, null for a site finding.
	 */
	public function is_ignored( string $rule, ?int $post_id = null ): bool {
		if ( in_array( $rule, $this->rules, true ) ) {
			return true;
		}

		foreach ( null === $post_id ? array() : $this->objects as $pair ) {
			if ( $pair['rule'] === $rule && $pair['post'] === $post_id ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The list with a whole rule ignored; null for an unknown rule.
	 *
	 * @param string $rule Rule id.
	 */
	public function with_rule( string $rule ): ?self {
		if ( ! AuditCatalog::has( $rule ) ) {
			return null;
		}

		return in_array( $rule, $this->rules, true ) ? $this : new self( AuditCatalog::order( array_merge( $this->rules, array( $rule ) ) ), $this->objects );
	}

	/**
	 * The list with a rule no longer ignored as a whole.
	 *
	 * @param string $rule Rule id.
	 */
	public function without_rule( string $rule ): self {
		return in_array( $rule, $this->rules, true ) ? new self( array_values( array_diff( $this->rules, array( $rule ) ) ), $this->objects ) : $this;
	}

	/**
	 * The list with one (rule, post) pair ignored; null for an unknown or site rule, a bad post id, or a full list.
	 *
	 * @param string $rule    Rule id.
	 * @param int    $post_id Post id.
	 */
	public function with_object( string $rule, int $post_id ): ?self {
		if ( ! AuditCatalog::has( $rule ) || AuditCatalog::SCOPE_POST !== AuditCatalog::scope( $rule ) || $post_id < 1 ) {
			return null;
		}

		foreach ( $this->objects as $pair ) {
			if ( $pair['rule'] === $rule && $pair['post'] === $post_id ) {
				return $this;
			}
		}

		if ( count( $this->objects ) >= self::MAX_OBJECTS ) {
			return null;
		}

		$objects   = $this->objects;
		$objects[] = array(
			'rule' => $rule,
			'post' => $post_id,
		);

		return new self( $this->rules, $objects );
	}

	/**
	 * The list with one (rule, post) pair no longer ignored.
	 *
	 * @param string $rule    Rule id.
	 * @param int    $post_id Post id.
	 */
	public function without_object( string $rule, int $post_id ): self {
		$objects = array_values( array_filter( $this->objects, static fn ( array $pair ): bool => ! ( $pair['rule'] === $rule && $pair['post'] === $post_id ) ) );

		return count( $objects ) === count( $this->objects ) ? $this : new self( $this->rules, $objects );
	}

	/**
	 * The stored text, or null when it cannot be encoded.
	 */
	public function to_document(): ?string {
		return Document::encode(
			array(
				'v' => self::VERSION,
				'r' => $this->rules,
				'o' => array_map( static fn ( array $pair ): array => array( $pair['rule'], $pair['post'] ), $this->objects ),
			)
		);
	}

	/**
	 * What a stored value is (a Document constant).
	 *
	 * @param mixed $raw Stored value, null when absent.
	 */
	public static function inspect( mixed $raw ): string {
		$document = Document::decode( $raw, self::VERSION );

		return Document::CURRENT === $document['state'] && null === self::from_document( $raw ) ? Document::INVALID : $document['state'];
	}

	/**
	 * The list of a stored value; an empty list for an absent one, null for one that is not exactly this format.
	 *
	 * @param mixed $raw Stored value, null when absent.
	 */
	public static function from_document( mixed $raw ): ?self {
		$document = Document::decode( $raw, self::VERSION );

		if ( Document::ABSENT === $document['state'] ) {
			return self::blank();
		}

		if ( Document::CURRENT !== $document['state'] ) {
			return null;
		}

		$rules   = $document['data']['r'] ?? null;
		$objects = $document['data']['o'] ?? null;

		if ( ! is_array( $rules ) || ! array_is_list( $rules ) || count( $rules ) > AuditCatalog::MAX_RULES || ! is_array( $objects ) || ! array_is_list( $objects ) || count( $objects ) > self::MAX_OBJECTS ) {
			return null;
		}

		foreach ( $rules as $rule ) {
			if ( ! is_string( $rule ) || ! AuditCatalog::has( $rule ) ) {
				return null;
			}
		}

		$pairs = array();

		foreach ( $objects as $pair ) {
			$rule = is_array( $pair ) && 2 === count( $pair ) ? ( $pair[0] ?? null ) : null;
			$post = is_array( $pair ) ? Document::int( $pair[1] ?? null, 1, 2000000000 ) : null;

			if ( ! is_string( $rule ) || ! AuditCatalog::has( $rule ) || AuditCatalog::SCOPE_POST !== AuditCatalog::scope( $rule ) || null === $post ) {
				return null;
			}

			$pairs[] = array(
				'rule' => $rule,
				'post' => $post,
			);
		}

		return new self( array_values( array_unique( $rules ) ), $pairs );
	}
}
