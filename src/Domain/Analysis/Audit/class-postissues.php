<?php
/**
 * The audit findings of one post, as stored.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\Audit;

use MagneroSEO\Domain\Analysis\Document;

/**
 * The per-post rules a post broke at the last audit and when. Stored as {"v":1,"at":1760000000,"i":["orphan","link_text_weak"]}: rule ids
 * only, so a database search for "posts that break rule X" can use the quoted id, and no content is kept.
 */
final class PostIssues {

	public const VERSION = 1;

	public const MAX = 24;

	/**
	 * Creates the value; from_document() and the constructor are the way in.
	 *
	 * @param int      $at    Unix time of the audit.
	 * @param string[] $rules The rules the post broke.
	 */
	public function __construct( public readonly int $at, public readonly array $rules ) {
	}

	/**
	 * The stored text, or null when it cannot be encoded.
	 */
	public function to_document(): ?string {
		return Document::encode(
			array(
				'v'  => self::VERSION,
				'at' => $this->at,
				'i'  => array_slice( $this->rules, 0, self::MAX ),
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
	 * The value of a stored text, or null when it is not exactly a document this class wrote.
	 *
	 * @param mixed $raw Stored value, null when absent.
	 */
	public static function from_document( mixed $raw ): ?self {
		$document = Document::decode( $raw, self::VERSION );

		if ( Document::CURRENT !== $document['state'] ) {
			return null;
		}

		$at    = Document::int( $document['data']['at'] ?? null );
		$rules = $document['data']['i'] ?? null;

		if ( null === $at || ! is_array( $rules ) || ! array_is_list( $rules ) || count( $rules ) > self::MAX ) {
			return null;
		}

		foreach ( $rules as $rule ) {
			if ( ! is_string( $rule ) || ! AuditCatalog::has( $rule ) || AuditCatalog::SCOPE_POST !== AuditCatalog::scope( $rule ) ) {
				return null;
			}
		}

		return new self( $at, $rules );
	}

	/**
	 * The search fragment that finds documents with a rule: the quoted id.
	 *
	 * @param string $rule Rule id (letters, digits and underscores only).
	 */
	public static function fragment( string $rule ): string {
		return '"' . $rule . '"';
	}
}
