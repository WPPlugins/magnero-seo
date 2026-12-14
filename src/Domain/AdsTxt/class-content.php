<?php
/**
 * The text of the ads.txt file.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AdsTxt;

/**
 * Makes the file from the two things that belong to it: the Google AdSense line for the saved publisher ID, and the lines the administrator added (in their canonical spelling, see Lines). The Google line comes first;
 * an added line that says the same thing (the same record, in any case) is left out, so the line is never in the file twice. A file with no record and no variable is no file: the answer is the empty text, and nothing is
 * served for it.
 */
final class Content {

	/**
	 * The identifier that Google's own entry in the list of certification authorities has (the fourth field of Google's line).
	 */
	public const GOOGLE_AUTHORITY = 'f08c47fec0942fa0';

	/**
	 * The Google AdSense line for a saved publisher ID, or null when there is none.
	 *
	 * @param string|null $publisher The publisher ID in the spelling the visitor measurement stores ("ca-pub-" and sixteen digits).
	 */
	public static function google_line( ?string $publisher ): ?string {
		if ( null === $publisher || 1 !== preg_match( '/\Aca-pub-[0-9]{16}\z/D', $publisher ) ) {
			return null;
		}

		return 'google.com, ' . substr( $publisher, 3 ) . ', DIRECT, ' . self::GOOGLE_AUTHORITY;
	}

	/**
	 * The text of the file ("\n" after every line), or the empty text when there is nothing to serve.
	 *
	 * @param string|null $publisher The saved AdSense publisher ID, null for none.
	 * @param string      $extra     The added lines in their canonical spelling.
	 */
	public static function compose( ?string $publisher, string $extra ): string {
		$google = self::google_line( $publisher );
		$lines  = '' === $extra ? array() : explode( "\n", $extra );

		if ( null === $google && ! Lines::has_entries( $extra ) ) {
			return '';
		}

		$out = array();

		if ( null !== $google ) {
			$out[] = $google;
		}

		foreach ( $lines as $line ) {
			if ( null !== $google && Lines::key( $line ) === Lines::key( $google ) ) {
				continue;
			}

			$out[] = $line;
		}

		return implode( "\n", $out ) . "\n";
	}
}
