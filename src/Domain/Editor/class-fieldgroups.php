<?php
/**
 * Which SEO fields belong to which tab of the sidebar.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Editor;

use MagneroSEO\Domain\MetaSchema;

/**
 * The 22 fields of the SEO document, split by the right they need and the tab that shows them. The split is only about rights and display: all of them live in the ONE document that
 * the repository changes with one compare-and-swap, so a save that touches fields of several groups is one write and cannot overwrite itself.
 *
 *  - robots(): the eight advanced robots directives (Advanced tab). Reading and changing them needs the content permission on top of the WordPress right on the post (the technical module's rule).
 *  - base(): the other fourteen (title, description, canonical, noindex, nofollow, the Open Graph and Twitter fields, the three schema choices). The WordPress right on the post is the only right they need.
 */
final class FieldGroups {

	/**
	 * The eight advanced robots fields.
	 *
	 * @return list<string>
	 */
	public static function robots(): array {
		return MetaSchema::ROBOTS_FIELDS;
	}

	/**
	 * The other fields of the document.
	 *
	 * @return list<string>
	 */
	public static function base(): array {
		return array_values( array_diff( MetaSchema::FIELDS, MetaSchema::ROBOTS_FIELDS ) );
	}

	/**
	 * The three fields of the keyphrases part: the focus keyphrase, the additional keyphrases and the cornerstone mark. They are NOT fields of the SEO document: they live in the focus document
	 * of the post, which has a row, a state and a token of its own, and the content permission is the right they need on top of the WordPress right on the post.
	 *
	 * @return list<string>
	 */
	public static function focus(): array {
		return Limits::FOCUS_VALUE_KEYS;
	}

	/**
	 * Every key a focus part of a save may carry: the two proofs of its basis and the three fields.
	 *
	 * @return list<string>
	 */
	public static function focus_keys(): array {
		return array_merge( Limits::FOCUS_PROOFS, Limits::FOCUS_VALUE_KEYS );
	}

	/**
	 * Whether any of the keys of a patch is an advanced robots field.
	 *
	 * @param array<array-key, mixed> $fields The fields of a patch, by name.
	 */
	public static function has_robots( array $fields ): bool {
		return array() !== array_intersect( array_keys( $fields ), MetaSchema::ROBOTS_FIELDS );
	}
}
