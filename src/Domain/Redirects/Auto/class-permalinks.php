<?php
/**
 * Whether a permalink structure lets the plugin know the address an object had before a change, exactly.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Redirects\Auto;

/**
 * An address that changed can only be redirected from when the old address is known for certain. WordPress builds the address of a post from its fields
 * (the name, the date, the id, the parent of a page) and, for some structures, from things that are saved together with the post and may have changed in
 * the same save (the category, the tag, the author). The address of the old version of the post cannot be rebuilt from the database after such a save, so
 * the plugin does not guess it: it follows a change only when every tag of the structure is one of the fields of the post itself. A pure function over the
 * text of the structure: no WordPress call.
 *
 * Tags that are exact: %year%, %monthnum%, %day%, %hour%, %minute%, %second%, %post_id% and %postname%, and the tag of the content type itself that a custom
 * post type structure holds (for a type "book" the tag %book%, which stands for its name). Every other tag (%category%, %tag%, %author%, a taxonomy, a custom
 * tag) makes the structure not exact, and so does text between two percent signs that is not a tag, a percent sign that does not close, and an empty
 * structure (the plain permalinks have an address with a query, which is not a path a rule can be made for).
 */
final class Permalinks {

	/**
	 * The tags of a structure that are fields of the post itself.
	 */
	public const EXACT_TAGS = array( 'year', 'monthnum', 'day', 'hour', 'minute', 'second', 'post_id', 'postname' );

	/**
	 * The most bytes of a structure that is looked at.
	 */
	private const MAX_BYTES = 512;

	/**
	 * Whether the structure only uses tags that are fields of the post.
	 *
	 * @param string $structure The structure, as WordPress stores it ("/%year%/%postname%/").
	 * @param string $own_tag   The name of the content type, whose own tag is exact too ("" for none).
	 */
	public static function is_exact( string $structure, string $own_tag = '' ): bool {
		$length = strlen( $structure );

		if ( $length < 1 || $length > self::MAX_BYTES ) {
			return false;
		}

		$tags   = 0;
		$offset = 0;

		while ( $offset < $length ) {
			$open = strpos( $structure, '%', $offset );

			if ( false === $open ) {
				break;
			}

			$close = strpos( $structure, '%', $open + 1 );

			if ( false === $close ) {
				return false;
			}

			$name = substr( $structure, $open + 1, $close - $open - 1 );

			if ( ! in_array( $name, self::EXACT_TAGS, true ) && ( '' === $own_tag || $name !== $own_tag ) ) {
				return false;
			}

			++$tags;
			$offset = $close + 1;
		}

		// A structure without a tag has one address for every object, which no object can own.
		return $tags > 0;
	}
}
