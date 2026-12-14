<?php
/**
 * The configuration of the video sitemap.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\SpecialSitemaps;

use MagneroSEO\Domain\Issue;

/**
 * What the owner of a site decides about its video sitemap, and nothing else. Off by default. Immutable.
 *
 *  - enabled: whether the video sitemap is served at all.
 *  - post_types: the post types whose posts may carry videos; none is chosen by default.
 *  - from_schema: whether the videos an editor already described as structured data (the VideoObject entries of the advanced schema document of a post)
 *    may be listed as well, as read from the stored document. It never makes a claim about what the page prints as structured data: the schema module may
 *    be off, and the sitemap lists only what is stored, with the same strict rules as an authored video. Off by default.
 *
 * While the family is on at least one post type is required.
 */
final class VideoConfig {

	/**
	 * The keys, in the order they are stored.
	 */
	public const KEYS = array( 'enabled', 'post_types', 'from_schema' );

	/**
	 * Creates the configuration from checked values.
	 *
	 * @param bool               $enabled     Whether the video sitemap is served.
	 * @param array<int, string> $post_types  The post types.
	 * @param bool               $from_schema Whether the stored VideoObject entries of the schema document are listed too.
	 */
	private function __construct(
		public readonly bool $enabled,
		public readonly array $post_types,
		public readonly bool $from_schema,
	) {
	}

	/**
	 * The defaults: off, nothing chosen.
	 */
	public static function defaults(): self {
		return new self( false, array(), false );
	}

	/**
	 * Reads a configuration object: a key that is not given keeps its default, an unknown key is an issue and every value is judged strictly.
	 *
	 * @param mixed             $raw    The candidate.
	 * @param string            $path   The path of the object for an issue.
	 * @param array<int, Issue> $issues The issues so far; this call appends to it.
	 */
	public static function read( mixed $raw, string $path, array &$issues ): ?self {
		if ( ! is_array( $raw ) || ( array() !== $raw && array_is_list( $raw ) ) ) {
			$issues[] = Fields::issue( $path, Fields::INVALID_TYPE );

			return null;
		}

		$start = count( $issues );
		$base  = self::defaults();

		Fields::only_keys( $raw, self::KEYS, $path, $issues );

		$enabled     = array_key_exists( 'enabled', $raw ) ? $raw['enabled'] : $base->enabled;
		$from_schema = array_key_exists( 'from_schema', $raw ) ? $raw['from_schema'] : $base->from_schema;

		if ( ! is_bool( $enabled ) ) {
			$issues[] = Fields::issue( self::at( $path, 'enabled' ), Fields::INVALID_TYPE );
			$enabled  = false;
		}

		if ( ! is_bool( $from_schema ) ) {
			$issues[]    = Fields::issue( self::at( $path, 'from_schema' ), Fields::INVALID_TYPE );
			$from_schema = false;
		}

		$types_path = self::at( $path, 'post_types' );
		$post_types = Fields::post_types( array_key_exists( 'post_types', $raw ) ? $raw['post_types'] : $base->post_types, $types_path, $issues );

		if ( $enabled && array() === ( $post_types ?? array() ) && count( $issues ) === $start ) {
			$issues[] = Fields::issue( $types_path, Fields::REQUIRED );
		}

		if ( count( $issues ) > $start || null === $post_types ) {
			return null;
		}

		return new self( $enabled, $post_types, $from_schema );
	}

	/**
	 * Reads a stored object: it has to be exactly the canonical form of itself, or it is not a configuration of this build.
	 *
	 * @param mixed $raw The stored value.
	 */
	public static function from_stored( mixed $raw ): ?self {
		$issues = array();
		$config = self::read( $raw, '', $issues );

		return null !== $config && array() === $issues && $config->to_array() === $raw ? $config : null;
	}

	/**
	 * The configuration as plain data, every key, in the order they are stored.
	 *
	 * @return array{enabled: bool, post_types: array<int, string>, from_schema: bool}
	 */
	public function to_array(): array {
		return array(
			'enabled'     => $this->enabled,
			'post_types'  => $this->post_types,
			'from_schema' => $this->from_schema,
		);
	}

	/**
	 * Whether the family is on and complete enough to serve.
	 */
	public function is_ready(): bool {
		return $this->enabled && array() !== $this->post_types;
	}

	/**
	 * Joins a path and a name.
	 *
	 * @param string $path The path of the parent.
	 * @param string $name The name of the child.
	 */
	private static function at( string $path, string $name ): string {
		return '' === $path ? $name : $path . '.' . $name;
	}
}
