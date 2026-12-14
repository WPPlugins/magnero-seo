<?php
/**
 * The configuration document of the news, video and podcast outputs.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\SpecialSitemaps;

use MagneroSEO\Domain\Issue;

/**
 * One immutable, versioned document that holds the three families (news, video and podcast), stored apart from the site settings in one option of at
 * most 256 KiB of canonical JSON, as exactly the keys "version", "news", "video" and "podcast" in this order. Everything is off and empty by default.
 * Nothing is stored until a person or a tool saves a change.
 *
 * A stored value that is not exactly the canonical form of a document of this version is never used and never replaced: a newer version is NEWER, and
 * anything else (damaged, hand made, a value that no longer meets a rule) is INVALID. The module that serves the outputs stays off for it, so data this
 * build does not understand is kept as it is.
 *
 * The revision is 20 hexadecimal digits of the canonical text of the document (Revision), so a form or a tool that names the revision it read can only
 * change the very bytes it read.
 */
final class Config {

	public const ABSENT  = 'absent';
	public const CURRENT = 'current';
	public const NEWER   = 'newer';
	public const INVALID = 'invalid';

	public const FAMILY_NEWS    = 'news';
	public const FAMILY_VIDEO   = 'video';
	public const FAMILY_PODCAST = 'podcast';

	/**
	 * The families, in the order they are stored.
	 */
	public const FAMILIES = array( self::FAMILY_NEWS, self::FAMILY_VIDEO, self::FAMILY_PODCAST );

	/**
	 * Creates the document from parts that were already accepted.
	 *
	 * @param NewsConfig    $news    The news sitemap.
	 * @param VideoConfig   $video   The video sitemap.
	 * @param PodcastConfig $podcast The podcast feed.
	 */
	private function __construct(
		public readonly NewsConfig $news,
		public readonly VideoConfig $video,
		public readonly PodcastConfig $podcast,
	) {
	}

	/**
	 * The defaults: every family off and empty.
	 */
	public static function defaults(): self {
		return new self( NewsConfig::defaults(), VideoConfig::defaults(), PodcastConfig::defaults() );
	}

	/**
	 * What a stored value is for this version.
	 *
	 * @param mixed $stored The decoded stored value, null when nothing is stored.
	 * @return string One of ABSENT, CURRENT, NEWER, INVALID.
	 */
	public static function inspect( mixed $stored ): string {
		if ( null === $stored ) {
			return self::ABSENT;
		}

		if ( ! is_array( $stored ) || ! isset( $stored['version'] ) || ! is_int( $stored['version'] ) || $stored['version'] < 1 ) {
			return self::INVALID;
		}

		if ( $stored['version'] > Limits::DOCUMENT_VERSION ) {
			return self::NEWER;
		}

		return null === self::from_stored( $stored ) ? self::INVALID : self::CURRENT;
	}

	/**
	 * Reads a stored document of this version that is exactly the canonical one.
	 *
	 * @param mixed $stored The decoded stored value, any type.
	 */
	public static function from_stored( mixed $stored ): ?self {
		if ( ! is_array( $stored ) || array( 'version', 'news', 'video', 'podcast' ) !== array_keys( $stored ) || Limits::DOCUMENT_VERSION !== $stored['version'] ) {
			return null;
		}

		$news    = NewsConfig::from_stored( $stored['news'] );
		$video   = VideoConfig::from_stored( $stored['video'] );
		$podcast = PodcastConfig::from_stored( $stored['podcast'] );

		if ( null === $news || null === $video || null === $podcast ) {
			return null;
		}

		$config = new self( $news, $video, $podcast );

		return $config->to_array() === $stored ? $config : null;
	}

	/**
	 * The document as plain data, every key, in the order they are stored.
	 *
	 * @return array{version: int, news: array<string, mixed>, video: array<string, mixed>, podcast: array<string, mixed>}
	 */
	public function to_array(): array {
		return array(
			'version' => Limits::DOCUMENT_VERSION,
			'news'    => $this->news->to_array(),
			'video'   => $this->video->to_array(),
			'podcast' => $this->podcast->to_array(),
		);
	}

	/**
	 * The revision of the document: 20 hexadecimal digits that a change has to carry back. An absent document has the revision of the defaults.
	 */
	public function revision(): string {
		return Revision::of( $this->to_array() );
	}

	/**
	 * Whether any family is switched on: the module that serves the outputs is on exactly while this is true.
	 */
	public function any_enabled(): bool {
		return $this->news->enabled || $this->video->enabled || $this->podcast->enabled;
	}

	/**
	 * Whether one family is switched on.
	 *
	 * @param string $family One of the FAMILY_ words.
	 */
	public function family_enabled( string $family ): bool {
		return match ( $family ) {
			self::FAMILY_NEWS => $this->news->enabled,
			self::FAMILY_VIDEO => $this->video->enabled,
			self::FAMILY_PODCAST => $this->podcast->enabled,
			default => false,
		};
	}

	/**
	 * Whether one family is on and complete enough to serve.
	 *
	 * @param string $family One of the FAMILY_ words.
	 */
	public function family_ready( string $family ): bool {
		return match ( $family ) {
			self::FAMILY_NEWS => $this->news->is_ready(),
			self::FAMILY_VIDEO => $this->video->is_ready(),
			self::FAMILY_PODCAST => $this->podcast->is_ready(),
			default => false,
		};
	}

	/**
	 * The post types a family reads, empty for a family that is not known.
	 *
	 * @param string $family One of the FAMILY_ words.
	 * @return array<int, string>
	 */
	public function post_types( string $family ): array {
		return match ( $family ) {
			self::FAMILY_NEWS => $this->news->post_types,
			self::FAMILY_VIDEO => $this->video->post_types,
			self::FAMILY_PODCAST => '' === $this->podcast->post_type ? array() : array( $this->podcast->post_type ),
			default => array(),
		};
	}

	/**
	 * Applies a change and answers the new document, or null when anything of the change was refused (the issues say what and nothing was applied).
	 * The change is an object with any of the keys "news", "video" and "podcast"; each holds the keys of its family that change, and the keys that are not
	 * given stay as they are. The result is judged as a whole, so a family that is switched on and incomplete refuses the whole change.
	 *
	 * @param array<array-key, mixed> $patch  The change.
	 * @param array<int, Issue>       $issues The issues so far; this call appends to it.
	 */
	public function patched( array $patch, array &$issues ): ?self {
		$start = count( $issues );

		Fields::only_keys( $patch, self::FAMILIES, '', $issues );

		$families = array(
			self::FAMILY_NEWS    => $this->news->to_array(),
			self::FAMILY_VIDEO   => $this->video->to_array(),
			self::FAMILY_PODCAST => $this->podcast->to_array(),
		);

		foreach ( self::FAMILIES as $family ) {
			if ( ! array_key_exists( $family, $patch ) ) {
				continue;
			}

			$given = $patch[ $family ];

			if ( ! is_array( $given ) || ( array() !== $given && array_is_list( $given ) ) ) {
				$issues[] = Fields::issue( $family, Fields::INVALID_TYPE );

				continue;
			}

			$families[ $family ] = array_replace( $families[ $family ], $given );
		}

		if ( count( $issues ) > $start ) {
			return null;
		}

		$news    = NewsConfig::read( $families[ self::FAMILY_NEWS ], self::FAMILY_NEWS, $issues );
		$video   = VideoConfig::read( $families[ self::FAMILY_VIDEO ], self::FAMILY_VIDEO, $issues );
		$podcast = PodcastConfig::read( $families[ self::FAMILY_PODCAST ], self::FAMILY_PODCAST, $issues );

		if ( count( $issues ) > $start || null === $news || null === $video || null === $podcast ) {
			return null;
		}

		return new self( $news, $video, $podcast );
	}
}
