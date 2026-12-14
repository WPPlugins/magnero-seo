<?php
/**
 * The template variables that the registered ACF mappings add.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\CustomFields;

/**
 * The names of the template variables of the mappings: the alias "hero" is the variable {acf_hero}. Only a name of a registered mapping is ever a variable; this
 * class holds no registry of its own and reads nothing, it only turns a mapping set into names and judges whether a text has the shape of such a name.
 * Pure: it never calls WordPress.
 */
final class Variables {

	public const PREFIX = 'acf_';

	/**
	 * The shape of a variable name: the prefix and a valid alias.
	 */
	private const NAME_PATTERN = '/^acf_[a-z][a-z0-9_]{0,31}$/D';

	/**
	 * The variable name of an alias.
	 *
	 * @param string $alias A validated alias.
	 */
	public static function name( string $alias ): string {
		return self::PREFIX . $alias;
	}

	/**
	 * Whether a text has the shape of a variable name (prefix and alias grammar). It says nothing about whether a mapping registers it.
	 *
	 * @param string $name Candidate name without braces.
	 */
	public static function is_name( string $name ): bool {
		return 1 === preg_match( self::NAME_PATTERN, $name );
	}

	/**
	 * The alias of a variable name, or null when the text is not a variable name.
	 *
	 * @param string $name Variable name without braces.
	 */
	public static function alias_of( string $name ): ?string {
		return self::is_name( $name ) ? substr( $name, strlen( self::PREFIX ) ) : null;
	}

	/**
	 * The variable names of a mapping set, in the order of the mappings: all of them, or only those whose scope holds the post type.
	 *
	 * @param MappingSet  $mappings  Validated mappings.
	 * @param string|null $post_type Post type that narrows the list, null for every mapping.
	 *
	 * @return list<string>
	 */
	public static function names( MappingSet $mappings, ?string $post_type = null ): array {
		$names = array();

		foreach ( null === $post_type ? $mappings->all() : $mappings->for_post_type( $post_type ) as $mapping ) {
			$names[] = self::name( $mapping->alias() );
		}

		return $names;
	}

	/**
	 * Keeps the entries of a list that have the shape of a variable name, once each. Anything else (another token name, a non text) is dropped, so a caller can
	 * never turn a generic name into a template variable by passing it along.
	 *
	 * @param array<array-key, mixed> $names Candidate names.
	 *
	 * @return list<string>
	 */
	public static function only_names( array $names ): array {
		$kept = array();

		foreach ( $names as $name ) {
			if ( is_string( $name ) && self::is_name( $name ) && ! in_array( $name, $kept, true ) ) {
				$kept[] = $name;
			}
		}

		return $kept;
	}
}
