<?php
/**
 * The opaque proof of the exact SEO document a sidebar read.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Editor;

/**
 * What the sidebar sends back to say which stored SEO document its edits are based on. The token is an HMAC (SHA-256, keyed by a secret of the site that the caller gives) of the object, the
 * state of the row (absent or row), its row number and its exact stored text, so that:
 *
 *  - it changes whenever anybody changes the row, however small the change and whichever field it touched, and it is the same for the same bytes (a write that stored the document read
 *    back is told apart from a write by somebody else only by what the row holds);
 *  - it never carries the stored text (the encoded row is not given to the browser, and the token cannot be turned back into it);
 *  - a token of another post, or one made with another key, never matches.
 *
 * The token is the first of two checks of a save. The second is the compare-and-swap of MetaRepository::patch_from(), which changes the row only while it still holds the bytes the token was made from.
 * Pure: no WordPress call; the key is an argument.
 */
final class Token {

	/**
	 * The token of a basis.
	 *
	 * @param int         $post_id The post.
	 * @param string      $state   The state of the row: "absent" or "row".
	 * @param int         $meta_id The row number, 0 when there is no row.
	 * @param string|null $raw     The exact stored text, null when there is no row.
	 * @param string      $key     The secret of the site the HMAC is keyed with.
	 */
	public static function of( int $post_id, string $state, int $meta_id, ?string $raw, string $key ): string {
		return hash_hmac( 'sha256', $post_id . "\0" . $state . "\0" . $meta_id . "\0" . ( $raw ?? '' ), $key );
	}

	/**
	 * Whether a value is shaped like a token (64 lower case hexadecimal digits); it says nothing about whether it is the right one.
	 *
	 * @param mixed $token The candidate.
	 */
	public static function well_formed( mixed $token ): bool {
		return is_string( $token ) && 1 === preg_match( Limits::TOKEN_PATTERN, $token );
	}

	/**
	 * Whether two tokens are the same, compared in constant time.
	 *
	 * @param string $current The token of the document as it is stored now.
	 * @param string $given   The token the request carries.
	 */
	public static function matches( string $current, string $given ): bool {
		return '' !== $current && hash_equals( $current, $given );
	}
}
