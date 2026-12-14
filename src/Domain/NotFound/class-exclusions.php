<?php
/**
 * The exclusion rules of the 404 monitor: extension, path prefix and regex pattern.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\NotFound;

use InvalidArgumentException;
use MagneroSEO\Domain\Redirects\MatchResult;
use MagneroSEO\Domain\Redirects\MatchRule;
use MagneroSEO\Domain\Redirects\RuleMatcher;

/**
 * The owner's exclusion lists applied to one path (measured from the site root, canonical form): the addresses that are ignored (the whole path, byte
 * for byte, "ignored"), the extension of the last segment, then the path
 * prefixes (byte prefix, case sensitive), then the patterns. A pattern runs through the redirect engine (MatchRule, RuleMatcher::evaluate()), so it
 * has its bounds (printable ASCII, the PCRE match limit). A pattern that no longer compiles or hits a limit is "pattern_error": a path that cannot be
 * judged is not recorded. Pure.
 */
final class Exclusions {

	public const IGNORED   = 'ignored';
	public const EXTENSION = 'extension';
	public const PATH      = 'path';
	public const PATTERN   = 'pattern';

	/**
	 * The reason of a pattern that could not be judged.
	 */
	public const PATTERN_ERROR = 'pattern_error';

	/**
	 * Why the path is excluded, or null when no list excludes it.
	 *
	 * @param string          $site_path The path of the request below the home path, with a leading slash, in canonical form.
	 * @param MonitorSettings $settings  The settings with the lists.
	 */
	public static function reason( string $site_path, MonitorSettings $settings ): ?string {
		// An address the owner chose to ignore is judged first and by its exact bytes: "/old" does not ignore "/older" or "/old/".
		if ( in_array( $site_path, $settings->ignore_paths(), true ) ) {
			return self::IGNORED;
		}

		if ( in_array( self::extension_of( $site_path ), $settings->exclude_extensions(), true ) ) {
			return self::EXTENSION;
		}

		foreach ( $settings->exclude_paths() as $prefix ) {
			if ( '' !== $prefix && str_starts_with( $site_path, $prefix ) ) {
				return self::PATH;
			}
		}

		foreach ( $settings->exclude_patterns() as $pattern ) {
			$matched = self::pattern_matches( $pattern, $site_path );

			if ( null === $matched ) {
				return self::PATTERN_ERROR;
			}

			if ( $matched ) {
				return self::PATTERN;
			}
		}

		return null;
	}

	/**
	 * The lower case extension of the last segment of a path: the text after its last dot, empty when the segment has no dot, starts
	 * with the only dot it has or ends with it (a path that ends in a slash has no last segment).
	 *
	 * @param string $path A path without its query.
	 */
	public static function extension_of( string $path ): string {
		$slash   = strrpos( $path, '/' );
		$segment = false === $slash ? $path : substr( $path, $slash + 1 );
		$dot     = strrpos( $segment, '.' );

		if ( false === $dot || 0 === $dot || strlen( $segment ) - 1 === $dot ) {
			return '';
		}

		return strtolower( substr( $segment, $dot + 1 ) );
	}

	/**
	 * Whether one pattern matches the path, or null when the engine could not decide.
	 *
	 * @param string $pattern   The pattern as it was saved.
	 * @param string $site_path The path to test.
	 */
	private static function pattern_matches( string $pattern, string $site_path ): ?bool {
		try {
			$rule = MatchRule::create( $pattern, '/', 301, MatchRule::REGEX, '', MatchRule::QUERY_IGNORE, true, false );
		} catch ( InvalidArgumentException ) {
			return null;
		}

		$result = RuleMatcher::evaluate( $rule, $site_path );

		if ( MatchResult::NO_MATCH === $result->kind ) {
			return false;
		}

		return MatchResult::MATCHED === $result->kind ? true : null;
	}
}
