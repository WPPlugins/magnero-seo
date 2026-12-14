<?php
/**
 * The configuration of the podcast feed.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\SpecialSitemaps;

use MagneroSEO\Domain\Issue;

/**
 * What the owner of a site decides about its podcast feed, and nothing else. Off by default. Immutable.
 *
 *  - enabled: whether the feed is served at all.
 *  - title: the title of the channel (at most 255 characters).
 *  - link: the address of the page of the podcast on this site (an absolute http or https address; that it is on this site is checked where the home
 *    address is known).
 *  - description: the description of the channel (at most 4,000 characters).
 *  - language: the language tag of the channel, lower case (en, en-us). Never guessed from the locale of the site.
 *  - post_type: the one post type whose posts are the episodes.
 *  - explicit: whether the channel as a whole is explicit (written as the explicit flag of the channel; an episode may say otherwise).
 *
 * While the family is on the title, the link, the description, the language and the post type are required: a feed without a real channel is not
 * written. It is an RSS 2.0 feed; the only tag of Apple's namespace it writes is the explicit flag, and it says nothing about acceptance by any directory.
 */
final class PodcastConfig {

	/**
	 * The keys, in the order they are stored.
	 */
	public const KEYS = array( 'enabled', 'title', 'link', 'description', 'language', 'post_type', 'explicit' );

	/**
	 * Creates the configuration from checked values.
	 *
	 * @param bool   $enabled     Whether the feed is served.
	 * @param string $title       The channel title, empty for none.
	 * @param string $link        The channel link, empty for none.
	 * @param string $description The channel description, empty for none.
	 * @param string $language    The channel language tag, empty for none.
	 * @param string $post_type   The post type of the episodes, empty for none.
	 * @param bool   $explicit    Whether the channel is explicit.
	 */
	private function __construct(
		public readonly bool $enabled,
		public readonly string $title,
		public readonly string $link,
		public readonly string $description,
		public readonly string $language,
		public readonly string $post_type,
		public readonly bool $explicit,
	) {
	}

	/**
	 * The defaults: off, nothing chosen.
	 */
	public static function defaults(): self {
		return new self( false, '', '', '', '', '', false );
	}

	/**
	 * Reads a configuration object: a key that is not given keeps its default, an unknown key is an issue and every value is judged strictly. While
	 * "enabled" is true the title, the link, the description, the language and the post type are required.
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

		$enabled  = array_key_exists( 'enabled', $raw ) ? $raw['enabled'] : $base->enabled;
		$explicit = array_key_exists( 'explicit', $raw ) ? $raw['explicit'] : $base->explicit;

		if ( ! is_bool( $enabled ) ) {
			$issues[] = Fields::issue( self::at( $path, 'enabled' ), Fields::INVALID_TYPE );
			$enabled  = false;
		}

		if ( ! is_bool( $explicit ) ) {
			$issues[] = Fields::issue( self::at( $path, 'explicit' ), Fields::INVALID_TYPE );
			$explicit = false;
		}

		$title       = Fields::text( array_key_exists( 'title', $raw ) ? $raw['title'] : $base->title, self::at( $path, 'title' ), Limits::PODCAST_TITLE_CHARS, $enabled, $issues );
		$link        = Fields::url( array_key_exists( 'link', $raw ) ? $raw['link'] : $base->link, self::at( $path, 'link' ), $enabled, false, $issues );
		$description = Fields::text( array_key_exists( 'description', $raw ) ? $raw['description'] : $base->description, self::at( $path, 'description' ), Limits::PODCAST_DESCRIPTION_CHARS, $enabled, $issues );
		$language    = Fields::language_tag( array_key_exists( 'language', $raw ) ? $raw['language'] : $base->language, self::at( $path, 'language' ), $enabled, $issues );
		$post_type   = self::post_type( array_key_exists( 'post_type', $raw ) ? $raw['post_type'] : $base->post_type, self::at( $path, 'post_type' ), $enabled, $issues );

		if ( count( $issues ) > $start ) {
			return null;
		}

		return new self( $enabled, $title ?? '', $link ?? '', $description ?? '', $language ?? '', $post_type ?? '', $explicit );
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
	 * @return array{enabled: bool, title: string, link: string, description: string, language: string, post_type: string, explicit: bool}
	 */
	public function to_array(): array {
		return array(
			'enabled'     => $this->enabled,
			'title'       => $this->title,
			'link'        => $this->link,
			'description' => $this->description,
			'language'    => $this->language,
			'post_type'   => $this->post_type,
			'explicit'    => $this->explicit,
		);
	}

	/**
	 * Whether the family is on and complete enough to serve.
	 */
	public function is_ready(): bool {
		return $this->enabled && '' !== $this->title && '' !== $this->link && '' !== $this->description && '' !== $this->language && '' !== $this->post_type;
	}

	/**
	 * The post type of the episodes: a lower case key of 1 to 32 letters, digits, underscores and hyphens, or empty when the family is off.
	 *
	 * @param mixed             $raw      The candidate.
	 * @param string            $path     The path of the field.
	 * @param bool              $required Whether an empty value is an issue.
	 * @param array<int, Issue> $issues   The issues so far; this call appends to it.
	 */
	private static function post_type( mixed $raw, string $path, bool $required, array &$issues ): ?string {
		if ( null === $raw || '' === $raw ) {
			if ( $required ) {
				$issues[] = Fields::issue( $path, Fields::REQUIRED );
			}

			return null;
		}

		if ( ! is_string( $raw ) || 1 !== preg_match( '/\A[a-z0-9_-]{1,32}\z/', $raw ) ) {
			$issues[] = Fields::issue( $path, is_string( $raw ) ? Fields::INVALID_VALUE : Fields::INVALID_TYPE );

			return null;
		}

		return $raw;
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
