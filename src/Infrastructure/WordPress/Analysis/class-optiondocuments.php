<?php
/**
 * JSON documents in non-autoloaded options, changed with compare-and-swap.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis;

use MagneroSEO\Infrastructure\WordPress\Rows;

/**
 * Reads one stored text of a product option and changes it with the single-statement primitives of Rows: create only when absent,
 * replace only while the stored text is still exactly what was read, and read again when another writer got in between. Used for
 * the small state documents (link scan generation, audit summary, ignore list), each of which is bounded by its own format.
 */
final class OptionDocuments {

	public const APPLIED   = 'applied';
	public const UNCHANGED = 'unchanged';
	public const REFUSED   = 'refused';
	public const CONFLICT  = 'conflict';

	/**
	 * The stored text of an option, null when there is none.
	 *
	 * @param string $option Option name.
	 */
	public function read( string $option ): ?string {
		return Rows::option( $option );
	}

	/**
	 * Changes the stored text. The callback gets the exact stored text (null when there is none) and returns the new text, null for
	 * no change, or false to refuse; it may run more than once, so it must have no effect of its own.
	 *
	 * @param string   $option Option name.
	 * @param callable $change Receives ?string, returns string|null|false.
	 * @param int      $tries  Most attempts.
	 * @return string APPLIED, UNCHANGED, REFUSED or CONFLICT.
	 */
	public function update( string $option, callable $change, int $tries = 4 ): string {
		for ( $try = 0; $try < $tries; ++$try ) {
			$current = Rows::option( $option );
			$next    = $change( $current );

			if ( false === $next ) {
				return self::REFUSED;
			}

			if ( null === $next || $next === $current ) {
				return self::UNCHANGED;
			}

			if ( null === $current ? Rows::insert_option( $option, $next ) : Rows::replace_option( $option, $current, $next ) ) {
				return self::APPLIED;
			}
		}

		return self::CONFLICT;
	}
}
