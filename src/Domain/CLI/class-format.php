<?php
/**
 * The closed list of output formats of the command line.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\CLI;

/**
 * The three formats a command can show its answer in: one JSON document (the default, for scripts), a table of the closed columns of the command, or the same rows as CSV.
 * Anything else is invalid input, never a guess.
 */
final class Format {

	public const JSON  = 'json';
	public const TABLE = 'table';
	public const CSV   = 'csv';

	public const ALL = array( self::JSON, self::TABLE, self::CSV );

	/**
	 * The format a flag asks for.
	 *
	 * @param mixed $raw The value of --format as WP-CLI gave it; null (the flag is absent) is JSON.
	 * @return string|null One of the constants, null for a value that is not a format.
	 */
	public static function parse( mixed $raw ): ?string {
		if ( null === $raw ) {
			return self::JSON;
		}

		return is_string( $raw ) && in_array( $raw, self::ALL, true ) ? $raw : null;
	}
}
