<?php
/**
 * The configuration of the news sitemap.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\SpecialSitemaps;

use MagneroSEO\Domain\Issue;

/**
 * What the owner of a site decides about its news sitemap, and nothing else. Off by default. Immutable.
 *
 *  - enabled: whether the news sitemap is served at all.
 *  - name: the name of the publication, as it should appear in the sitemap (at most 100 characters). Nothing is taken from the site title.
 *  - language: the language of the publication, an ISO 639 code of two or three lower case letters (zh-cn or zh-tw for Chinese). It is never guessed from
 *    the locale of the site (a locale such as en_US is refused).
 *  - post_types: the post types whose posts may be news; none is chosen by default.
 *  - inclusion: "marked" (only posts an editor marked "include" are news, the default) or "all" (every eligible post of the chosen types that is not
 *    marked "exclude").
 *  - when_empty: what the file does while there is no news in the window: "empty" (a valid sitemap without any url, which Google accepts) or
 *    "not_found" (the file answers 404, and the index lists nothing).
 *
 * While the family is on, the name, the language and at least one post type are required. While it is off they may be empty, and whatever is given is
 * still judged by the same rules.
 */
final class NewsConfig {

	public const INCLUSION_MARKED = 'marked';
	public const INCLUSION_ALL    = 'all';
	public const EMPTY_FILE       = 'empty';
	public const EMPTY_NOT_FOUND  = 'not_found';

	/**
	 * The keys, in the order they are stored.
	 */
	public const KEYS = array( 'enabled', 'name', 'language', 'post_types', 'inclusion', 'when_empty' );

	/**
	 * Creates the configuration from checked values.
	 *
	 * @param bool               $enabled    Whether the news sitemap is served.
	 * @param string             $name       The publication name, empty for none.
	 * @param string             $language   The publication language, empty for none.
	 * @param array<int, string> $post_types The post types.
	 * @param string             $inclusion  INCLUSION_MARKED or INCLUSION_ALL.
	 * @param string             $when_empty EMPTY_FILE or EMPTY_NOT_FOUND.
	 */
	private function __construct(
		public readonly bool $enabled,
		public readonly string $name,
		public readonly string $language,
		public readonly array $post_types,
		public readonly string $inclusion,
		public readonly string $when_empty,
	) {
	}

	/**
	 * The defaults: off, nothing chosen.
	 */
	public static function defaults(): self {
		return new self( false, '', '', array(), self::INCLUSION_MARKED, self::EMPTY_FILE );
	}

	/**
	 * Reads a configuration object: a key that is not given keeps its default, an unknown key is an issue and every value is judged strictly. While
	 * "enabled" is true the name, the language and the post types are required.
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

		$enabled = array_key_exists( 'enabled', $raw ) ? $raw['enabled'] : $base->enabled;

		if ( ! is_bool( $enabled ) ) {
			$issues[] = Fields::issue( self::at( $path, 'enabled' ), Fields::INVALID_TYPE );
			$enabled  = false;
		}

		$name       = Fields::text( array_key_exists( 'name', $raw ) ? $raw['name'] : $base->name, self::at( $path, 'name' ), Limits::NEWS_NAME_CHARS, $enabled, $issues );
		$language   = Fields::news_language( array_key_exists( 'language', $raw ) ? $raw['language'] : $base->language, self::at( $path, 'language' ), $enabled, $issues );
		$post_types = Fields::post_types( array_key_exists( 'post_types', $raw ) ? $raw['post_types'] : $base->post_types, self::at( $path, 'post_types' ), $issues );
		$inclusion  = Fields::choice( array_key_exists( 'inclusion', $raw ) ? $raw['inclusion'] : $base->inclusion, self::at( $path, 'inclusion' ), array( self::INCLUSION_MARKED, self::INCLUSION_ALL ), $issues );
		$when_empty = Fields::choice( array_key_exists( 'when_empty', $raw ) ? $raw['when_empty'] : $base->when_empty, self::at( $path, 'when_empty' ), array( self::EMPTY_FILE, self::EMPTY_NOT_FOUND ), $issues );

		if ( $enabled && array() === ( $post_types ?? array() ) && ! self::has_issue_at( $issues, $start, self::at( $path, 'post_types' ) ) ) {
			$issues[] = Fields::issue( self::at( $path, 'post_types' ), Fields::REQUIRED );
		}

		// A word that is given as null is not "not given": it is refused.
		$words = array(
			'inclusion'  => $inclusion,
			'when_empty' => $when_empty,
		);

		foreach ( $words as $key => $word ) {
			if ( null === $word && ! self::has_issue_at( $issues, $start, self::at( $path, $key ) ) ) {
				$issues[] = Fields::issue( self::at( $path, $key ), Fields::INVALID_TYPE );
			}
		}

		if ( count( $issues ) > $start || null === $post_types || null === $inclusion || null === $when_empty ) {
			return null;
		}

		return new self( $enabled, $name ?? '', $language ?? '', $post_types, $inclusion, $when_empty );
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
	 * @return array{enabled: bool, name: string, language: string, post_types: array<int, string>, inclusion: string, when_empty: string}
	 */
	public function to_array(): array {
		return array(
			'enabled'    => $this->enabled,
			'name'       => $this->name,
			'language'   => $this->language,
			'post_types' => $this->post_types,
			'inclusion'  => $this->inclusion,
			'when_empty' => $this->when_empty,
		);
	}

	/**
	 * Whether the family is on and complete enough to serve.
	 */
	public function is_ready(): bool {
		return $this->enabled && '' !== $this->name && '' !== $this->language && array() !== $this->post_types;
	}

	/**
	 * Whether an issue was added at a path since a position of the list.
	 *
	 * @param array<int, Issue> $issues The issues.
	 * @param int               $from   The first position to look at.
	 * @param string            $path   The path.
	 */
	private static function has_issue_at( array $issues, int $from, string $path ): bool {
		foreach ( array_slice( $issues, $from ) as $issue ) {
			if ( $issue->path === $path || str_starts_with( $issue->path, $path . '.' ) ) {
				return true;
			}
		}

		return false;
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
