<?php
/**
 * The search text of a list of addresses: read strictly, in the form the rules and the 404 log hold addresses.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Redirects;

use MagneroSEO\Domain\Issue;

/**
 * What a search field may hold, for the redirect rules (ListQuery) and the 404 log (NotFound\LogFilter): at most 128 bytes, no control byte, the blanks
 * around it (spaces and tabs) ignored. The addresses of the rules and of the log are ASCII (a byte over 0x7E is always written as a percent escape), so a
 * byte over 0x7E in the text is written as the escape the addresses use for it ("café" is searched as "caf%C3%A9"). The text is never cut, lower-cased
 * or repaired, and the wildcards of LIKE are literal characters (the adapter escapes them). Pure.
 */
final class SearchText {

	/**
	 * The most bytes of a search text.
	 */
	public const MAX_BYTES = 128;

	/**
	 * Reads the text of a search field.
	 *
	 * @param mixed   $value   The value as given, null for "not given".
	 * @param Issue[] &$issues Issues of the whole input (appended to).
	 * @return string The text in the form the addresses hold it, empty when there is none (or it was refused).
	 */
	public static function read( mixed $value, array &$issues ): string {
		if ( null === $value ) {
			return '';
		}

		if ( ! is_string( $value ) ) {
			$issues[] = new Issue( 'search', 'invalid_type', 'The search is a text.' );

			return '';
		}

		$text   = trim( $value, " \t" );
		$length = strlen( $text );

		if ( $length > self::MAX_BYTES ) {
			$issues[] = new Issue( 'search', 'too_long', 'The search is at most 128 bytes.' );

			return '';
		}

		$written = '';

		for ( $index = 0; $index < $length; ++$index ) {
			$byte = ord( $text[ $index ] );

			if ( $byte < 32 || 127 === $byte ) {
				$issues[] = new Issue( 'search', 'invalid_entry', 'The search has no control character.' );

				return '';
			}

			$written .= $byte > 127 ? '%' . strtoupper( bin2hex( $text[ $index ] ) ) : $text[ $index ];
		}

		return $written;
	}
}
