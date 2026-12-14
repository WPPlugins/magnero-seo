<?php
/**
 * The special sitemap document of one post.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\SpecialSitemaps;

use MagneroSEO\Domain\Issue;

/**
 * Everything an editor says about one post for the news, video and podcast outputs, in one versioned document (one row of post meta, at most 64 KiB of
 * canonical JSON, never autoloaded): the news choice ("default", "include" or "exclude"), up to 16 videos and the podcast episode fields. Immutable.
 *
 * Stored as exactly these keys in this order, each only when it says something: "version", "news" (not when it is "default"), "videos" (not when there
 * is none) and "episode" (not when there is none). A document that says nothing is not stored at all (the row is removed). A document of a newer
 * version is BLOCKED and a document that is not exactly the canonical form of a document of this version is CORRUPT: neither is used and neither is
 * ever replaced, so data this build does not understand is kept as it is.
 *
 * What the document is not: it does not say that anything is published. Whether a page enters a sitemap or a feed is decided by the output, by the
 * shared indexing policy and by the switch of the family, never by this document alone. An editor may prepare a document for any post she may edit
 * while an output is off.
 */
final class PostDocument {

	public const ABSENT  = 'absent';
	public const CURRENT = 'current';
	public const BLOCKED = 'blocked';
	public const CORRUPT = 'corrupt';

	public const NEWS_DEFAULT = 'default';
	public const NEWS_INCLUDE = 'include';
	public const NEWS_EXCLUDE = 'exclude';

	/**
	 * The words of the news choice.
	 */
	public const NEWS_CHOICES = array( self::NEWS_DEFAULT, self::NEWS_INCLUDE, self::NEWS_EXCLUDE );

	/**
	 * The keys of a change (see apply()).
	 */
	public const PATCH_KEYS = array( 'news', 'upsert_videos', 'remove_videos', 'episode', 'remove_episode' );

	/**
	 * Creates a document from parts that were already accepted.
	 *
	 * @param string            $news    One of the NEWS_ words.
	 * @param array<int, Video> $videos  The videos, in the order they are stored.
	 * @param Episode|null      $episode The episode fields, null for none.
	 */
	private function __construct(
		private readonly string $news,
		private readonly array $videos,
		private readonly ?Episode $episode,
	) {
	}

	/**
	 * The document that says nothing.
	 */
	public static function empty(): self {
		return new self( self::NEWS_DEFAULT, array(), null );
	}

	/**
	 * Reads a stored value.
	 *
	 * @param mixed $stored The decoded stored document, any type.
	 * @return array{state: string, document: self} CURRENT with the document; BLOCKED for a version this build does not know; CORRUPT for anything else (the document is then the empty one and must not be written over the stored value).
	 */
	public static function from_array( mixed $stored ): array {
		if ( ! is_array( $stored ) || array_is_list( $stored ) || ! isset( $stored['version'] ) || ! is_int( $stored['version'] ) || $stored['version'] < 1 ) {
			return self::unreadable( self::CORRUPT );
		}

		if ( $stored['version'] > Limits::DOCUMENT_VERSION ) {
			return self::unreadable( self::BLOCKED );
		}

		$keys = array_keys( $stored );

		if ( array() !== array_diff( $keys, array( 'version', 'news', 'videos', 'episode' ) ) || array_values( array_intersect( array( 'version', 'news', 'videos', 'episode' ), $keys ) ) !== $keys ) {
			return self::unreadable( self::CORRUPT );
		}

		$news = $stored['news'] ?? self::NEWS_DEFAULT;

		if ( ! is_string( $news ) || ( array_key_exists( 'news', $stored ) && self::NEWS_DEFAULT === $news ) || ! in_array( $news, self::NEWS_CHOICES, true ) ) {
			return self::unreadable( self::CORRUPT );
		}

		$videos = array();
		$seen   = array();
		$listed = $stored['videos'] ?? array();

		if ( ! is_array( $listed ) || ! array_is_list( $listed ) || count( $listed ) > Limits::VIDEOS_PER_POST || ( array_key_exists( 'videos', $stored ) && array() === $listed ) ) {
			return self::unreadable( self::CORRUPT );
		}

		foreach ( $listed as $item ) {
			$video = Video::from_stored( $item );

			if ( null === $video || isset( $seen[ $video->id ] ) ) {
				return self::unreadable( self::CORRUPT );
			}

			$seen[ $video->id ] = true;
			$videos[]           = $video;
		}

		$episode = null;

		if ( array_key_exists( 'episode', $stored ) ) {
			$episode = Episode::from_stored( $stored['episode'] );

			if ( null === $episode ) {
				return self::unreadable( self::CORRUPT );
			}
		}

		$document = new self( $news, $videos, $episode );

		if ( $document->to_array() !== $stored ) {
			return self::unreadable( self::CORRUPT );
		}

		return array(
			'state'    => self::CURRENT,
			'document' => $document,
		);
	}

	/**
	 * The news choice: "default", "include" or "exclude".
	 */
	public function news(): string {
		return $this->news;
	}

	/**
	 * The videos, in the order they are stored.
	 *
	 * @return list<Video>
	 */
	public function videos(): array {
		return $this->videos;
	}

	/**
	 * The video with an identifier, or null.
	 *
	 * @param string $id The identifier.
	 */
	public function video( string $id ): ?Video {
		foreach ( $this->videos as $video ) {
			if ( $video->id === $id ) {
				return $video;
			}
		}

		return null;
	}

	/**
	 * The episode fields, or null for none.
	 */
	public function episode(): ?Episode {
		return $this->episode;
	}

	/**
	 * Whether the document says nothing at all (such a document is not stored).
	 */
	public function is_empty(): bool {
		return self::NEWS_DEFAULT === $this->news && array() === $this->videos && null === $this->episode;
	}

	/**
	 * The smallest unused identifier "v1", "v2" and so on.
	 */
	public function next_video_id(): string {
		$used = array();

		foreach ( $this->videos as $video ) {
			$used[ $video->id ] = true;
		}

		for ( $number = 1; $number <= Limits::VIDEOS_PER_POST + 1; ++$number ) {
			if ( ! isset( $used[ 'v' . $number ] ) ) {
				return 'v' . $number;
			}
		}

		return 'v' . ( Limits::VIDEOS_PER_POST + 1 );
	}

	/**
	 * The document as plain data, in the order the keys are stored.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		$document = array( 'version' => Limits::DOCUMENT_VERSION );

		if ( self::NEWS_DEFAULT !== $this->news ) {
			$document['news'] = $this->news;
		}

		if ( array() !== $this->videos ) {
			$document['videos'] = array_map( static fn ( Video $video ): array => $video->to_array(), $this->videos );
		}

		if ( null !== $this->episode ) {
			$document['episode'] = $this->episode->to_array();
		}

		return $document;
	}

	/**
	 * The revision of the document: 20 hexadecimal digits that a write has to carry back. An absent document and an empty one have the same revision.
	 */
	public function revision(): string {
		return Revision::of( $this->to_array() );
	}

	/**
	 * Applies a change and answers the new document, or null when anything of the change was refused (the issues say what and nothing was applied).
	 *
	 * The keys of a change, all optional:
	 *  - "news": "default", "include" or "exclude";
	 *  - "remove_videos": identifiers of stored videos to remove (each has to exist);
	 *  - "upsert_videos": whole video objects; one with the identifier of a stored video replaces it, one without an identifier is added with the next free
	 *    identifier, one with an identifier that is not stored is refused;
	 *  - "episode": an object with any of the episode keys, applied over the stored episode (see Episode::patched()); a GUID that is not the stored one is
	 *    refused;
	 *  - "remove_episode": true removes the episode fields and the GUID with them.
	 * The removals are applied first, then the upserts, then the news choice and the episode. More than 16 videos refuse the whole change.
	 *
	 * @param array<array-key, mixed> $patch  The change.
	 * @param string                  $mint   A GUID the caller made, used only when the episode gets data and has no GUID.
	 * @param array<int, Issue>       $issues The issues so far; this call appends to it.
	 */
	public function apply( array $patch, string $mint, array &$issues ): ?self {
		$start = count( $issues );

		Fields::only_keys( $patch, self::PATCH_KEYS, '', $issues );

		$document = $this;

		$remove = $patch['remove_videos'] ?? array();

		if ( ! is_array( $remove ) || ! array_is_list( $remove ) || count( $remove ) > Limits::VIDEOS_PER_POST ) {
			$issues[] = Fields::issue( 'remove_videos', Fields::INVALID_TYPE );
			$remove   = array();
		}

		foreach ( $remove as $index => $id ) {
			if ( ! is_string( $id ) || null === $document->video( $id ) ) {
				$issues[] = Fields::issue( 'remove_videos.' . $index, Fields::NOT_AVAILABLE );

				continue;
			}

			$document = $document->without_video( $id );
		}

		$upserts = $patch['upsert_videos'] ?? array();

		if ( ! is_array( $upserts ) || ! array_is_list( $upserts ) || count( $upserts ) > Limits::VIDEOS_PER_POST ) {
			$issues[] = Fields::issue( 'upsert_videos', is_array( $upserts ) && array_is_list( $upserts ) ? Fields::TOO_MANY : Fields::INVALID_TYPE );
			$upserts  = array();
		}

		foreach ( $upserts as $index => $raw ) {
			$path = 'upsert_videos.' . $index;

			if ( is_array( $raw ) && ! array_is_list( $raw ) ) {
				if ( ! array_key_exists( 'id', $raw ) ) {
					$raw['id'] = $document->next_video_id();
				} elseif ( ! is_string( $raw['id'] ) || null === $document->video( $raw['id'] ) ) {
					$issues[] = Fields::issue( $path . '.id', Fields::NOT_AVAILABLE );

					continue;
				}
			}

			$video = Video::read( $raw, $path, $issues );

			if ( null === $video ) {
				continue;
			}

			$next = $document->with_video( $video );

			if ( null === $next ) {
				$issues[] = Fields::issue( 'upsert_videos', Fields::TOO_MANY );
			} else {
				$document = $next;
			}
		}

		if ( array_key_exists( 'news', $patch ) ) {
			$news = Fields::choice( $patch['news'], 'news', self::NEWS_CHOICES, $issues );

			if ( null === $patch['news'] ) {
				$issues[] = Fields::issue( 'news', Fields::INVALID_TYPE );
			} elseif ( null !== $news ) {
				$document = $document->with_news( $news );
			}
		}

		$document = $document->with_episode_change( $patch, $mint, $issues );

		return count( $issues ) > $start ? null : $document;
	}

	/**
	 * The document with another news choice.
	 *
	 * @param string $news One of the NEWS_ words.
	 */
	public function with_news( string $news ): self {
		return new self( $news, $this->videos, $this->episode );
	}

	/**
	 * The document with a video added, or replaced when its identifier is taken (it keeps its place). Null when it would hold more than 16 videos.
	 *
	 * @param Video $video The video.
	 */
	public function with_video( Video $video ): ?self {
		$videos   = array();
		$replaced = false;

		foreach ( $this->videos as $stored ) {
			if ( $stored->id === $video->id ) {
				$videos[] = $video;
				$replaced = true;
			} else {
				$videos[] = $stored;
			}
		}

		if ( ! $replaced ) {
			$videos[] = $video;
		}

		return count( $videos ) > Limits::VIDEOS_PER_POST ? null : new self( $this->news, $videos, $this->episode );
	}

	/**
	 * The document without the video of an identifier.
	 *
	 * @param string $id The identifier.
	 */
	public function without_video( string $id ): self {
		return new self( $this->news, array_values( array_filter( $this->videos, static fn ( Video $video ): bool => $video->id !== $id ) ), $this->episode );
	}

	/**
	 * The document with another episode (null removes it).
	 *
	 * @param Episode|null $episode The episode fields.
	 */
	public function with_episode( ?Episode $episode ): self {
		return new self( $this->news, $this->videos, $episode );
	}

	/**
	 * Applies the "episode" and "remove_episode" keys of a change.
	 *
	 * @param array<array-key, mixed> $patch  The change.
	 * @param string                  $mint   A GUID the caller made.
	 * @param array<int, Issue>       $issues The issues so far; this call appends to it.
	 */
	private function with_episode_change( array $patch, string $mint, array &$issues ): self {
		$document = $this;

		if ( array_key_exists( 'remove_episode', $patch ) ) {
			if ( true !== $patch['remove_episode'] ) {
				$issues[] = Fields::issue( 'remove_episode', Fields::INVALID_TYPE );
			} elseif ( array_key_exists( 'episode', $patch ) ) {
				$issues[] = Fields::issue( 'remove_episode', Fields::INVALID_VALUE );
			} else {
				return $document->with_episode( null );
			}
		}

		if ( array_key_exists( 'episode', $patch ) ) {
			$changed = Episode::patched( $this->episode, $patch['episode'], 'episode', $mint, $issues );

			if ( $changed['ok'] ) {
				$document = $document->with_episode( $changed['episode'] );
			}
		}

		return $document;
	}

	/**
	 * The answer for a stored value that cannot be used.
	 *
	 * @param string $state BLOCKED or CORRUPT.
	 * @return array{state: string, document: self}
	 */
	private static function unreadable( string $state ): array {
		return array(
			'state'    => $state,
			'document' => self::empty(),
		);
	}
}
