<?php
/**
 * The part of a cache key that tells languages apart, and whether a result made under it may be kept.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Multilingual;

use InvalidArgumentException;

/**
 * An immutable pair: a deterministic text and a flag. The text is always a string and never null (the cache signature of the product reads null as the valid value "n", so a null could never say "do
 * not keep this"); the flag does. It is false when the language of the object or of the request could not be settled (an unresolved answer), and the caches then neither read nor write.
 *
 * The text is checked, not trusted: only the characters of the tokens of an Identity and of the markers of a Snapshot (letters, digits, ":", ";", "=", "_", ".", "-") and at most 512 bytes, so no free
 * text of a person or of a provider can become part of a key. Pure.
 */
final class CachePart {

	private const TOKEN_PATTERN = '/\A[A-Za-z0-9][A-Za-z0-9:;=_.-]{0,511}\z/D';

	/**
	 * Creates the part.
	 *
	 * @param string $token     The deterministic text.
	 * @param bool   $cacheable Whether a result made under this part may be kept.
	 *
	 * @throws InvalidArgumentException When the text is not one of the allowed shape.
	 */
	public function __construct( public readonly string $token, public readonly bool $cacheable ) {
		if ( 1 !== preg_match( self::TOKEN_PATTERN, $token ) ) {
			throw new InvalidArgumentException( 'The token of a cache part has a shape that is not allowed.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A fixed message of a programming error, never printed as markup.
		}
	}
}
