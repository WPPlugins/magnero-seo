<?php
/**
 * The one way a stored document says what it is.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Crawler;

/**
 * The shared part of every stored document: inspect() decides absent, current, newer or invalid from the stored value alone, using the VERSION of the
 * class and its own from_stored() (a document is current only if it reads back exactly). A class that uses it declares the constant VERSION.
 */
trait Versioned {

	/**
	 * What a stored value is for this version.
	 *
	 * @param mixed $stored The stored value, null when nothing is stored.
	 * @return string One of Document::ABSENT, CURRENT, NEWER, INVALID.
	 */
	public static function inspect( mixed $stored ): string {
		if ( null === $stored ) {
			return Document::ABSENT;
		}

		if ( ! is_array( $stored ) || ! isset( $stored['version'] ) || ! is_int( $stored['version'] ) || $stored['version'] < 1 ) {
			return Document::INVALID;
		}

		if ( $stored['version'] > self::VERSION ) {
			return Document::NEWER;
		}

		return null === self::from_stored( $stored ) ? Document::INVALID : Document::CURRENT;
	}
}
