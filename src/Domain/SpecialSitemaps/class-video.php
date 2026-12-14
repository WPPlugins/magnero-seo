<?php
/**
 * One authored video of a page.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\SpecialSitemaps;

use MagneroSEO\Domain\Issue;

/**
 * The metadata of one video that a page really shows, as an editor wrote it: a stable identifier (a lower case letter and up to fifteen lower case
 * letters or digits, unique in its document), the title, the description (at most 2,048 characters), the address of the thumbnail, the address of the
 * video file and/or the address of its player, the duration in whole seconds (1 to 28,800), the publication date and the expiration date, and three
 * optional flags (family friendly, requires a subscription, live). Immutable.
 *
 * Every value that is given is checked strictly (Fields): a value of another type, an address that is not public in form, a date that is not a real
 * one or a number outside its range refuses the whole video with an issue that names the field, and nothing is repaired or cut. A video may be stored
 * incomplete (a draft that a person is still writing): missing() lists what it still lacks, and an incomplete video is written to no sitemap. Nothing is
 * invented: no thumbnail, no title and no player address is derived from anything, and nothing is fetched to find one.
 */
final class Video {

	/**
	 * The keys of a video, in the order they are stored.
	 */
	public const KEYS = array( 'id', 'title', 'description', 'thumbnail_url', 'content_url', 'player_url', 'duration', 'published', 'expires', 'family_friendly', 'requires_subscription', 'live' );

	/**
	 * The pattern of an identifier.
	 */
	public const ID_PATTERN = '/\A[a-z][a-z0-9]{0,15}\z/';

	/**
	 * Creates a video from values that were already accepted.
	 *
	 * @param string      $id                    The identifier.
	 * @param string|null $title                 The title.
	 * @param string|null $description           The description.
	 * @param string|null $thumbnail_url         The address of the thumbnail.
	 * @param string|null $content_url           The address of the video file.
	 * @param string|null $player_url            The address of the player.
	 * @param int|null    $duration              The duration in seconds.
	 * @param string|null $published             The publication date.
	 * @param string|null $expires               The expiration date.
	 * @param bool|null   $family_friendly       Whether the video is suitable for all ages.
	 * @param bool|null   $requires_subscription Whether the video needs a subscription.
	 * @param bool|null   $live                  Whether the video is a live stream.
	 */
	private function __construct(
		public readonly string $id,
		public readonly ?string $title,
		public readonly ?string $description,
		public readonly ?string $thumbnail_url,
		public readonly ?string $content_url,
		public readonly ?string $player_url,
		public readonly ?int $duration,
		public readonly ?string $published,
		public readonly ?string $expires,
		public readonly ?bool $family_friendly,
		public readonly ?bool $requires_subscription,
		public readonly ?bool $live,
	) {
	}

	/**
	 * Reads one video object: every key is optional except the identifier, an unknown key is an issue, and a value that is given is judged strictly.
	 *
	 * @param mixed             $raw    The candidate.
	 * @param string            $path   The path of the video for an issue.
	 * @param array<int, Issue> $issues The issues so far; this call appends to it.
	 * @return self|null The video, null when anything of it was refused (the issues say what).
	 */
	public static function read( mixed $raw, string $path, array &$issues ): ?self {
		if ( ! is_array( $raw ) || array_is_list( $raw ) ) {
			$issues[] = Fields::issue( $path, Fields::INVALID_TYPE );

			return null;
		}

		$start = count( $issues );

		Fields::only_keys( $raw, self::KEYS, $path, $issues );

		$id = $raw['id'] ?? null;

		if ( ! is_string( $id ) || 1 !== preg_match( self::ID_PATTERN, $id ) ) {
			$issues[] = Fields::issue( self::at( $path, 'id' ), Fields::INVALID_VALUE );
		}

		$title        = Fields::text( $raw['title'] ?? null, self::at( $path, 'title' ), Limits::VIDEO_TITLE_CHARS, false, $issues );
		$description  = Fields::text( $raw['description'] ?? null, self::at( $path, 'description' ), Limits::VIDEO_DESCRIPTION_CHARS, false, $issues );
		$thumbnail    = Fields::url( $raw['thumbnail_url'] ?? null, self::at( $path, 'thumbnail_url' ), false, true, $issues );
		$content      = Fields::url( $raw['content_url'] ?? null, self::at( $path, 'content_url' ), false, true, $issues );
		$player       = Fields::url( $raw['player_url'] ?? null, self::at( $path, 'player_url' ), false, true, $issues );
		$duration     = Fields::whole( $raw['duration'] ?? null, self::at( $path, 'duration' ), Limits::VIDEO_DURATION_MIN, Limits::VIDEO_DURATION_MAX, $issues );
		$published    = Fields::date( $raw['published'] ?? null, self::at( $path, 'published' ), false, $issues );
		$expires      = Fields::date( $raw['expires'] ?? null, self::at( $path, 'expires' ), false, $issues );
		$family       = Fields::flag( $raw['family_friendly'] ?? null, self::at( $path, 'family_friendly' ), $issues );
		$subscription = Fields::flag( $raw['requires_subscription'] ?? null, self::at( $path, 'requires_subscription' ), $issues );
		$live         = Fields::flag( $raw['live'] ?? null, self::at( $path, 'live' ), $issues );

		if ( count( $issues ) > $start || ! is_string( $id ) ) {
			return null;
		}

		return new self( $id, $title, $description, $thumbnail, $content, $player, $duration, $published, $expires, $family, $subscription, $live );
	}

	/**
	 * Reads a stored video: it has to be exactly the canonical form of itself, or it is not a video of this build.
	 *
	 * @param mixed $raw The stored value.
	 */
	public static function from_stored( mixed $raw ): ?self {
		$issues = array();
		$video  = self::read( $raw, '', $issues );

		return null !== $video && array() === $issues && $video->to_array() === $raw ? $video : null;
	}

	/**
	 * The video as plain data: the identifier and then every value that is set, in the order of KEYS.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		$values = array(
			'title'                 => $this->title,
			'description'           => $this->description,
			'thumbnail_url'         => $this->thumbnail_url,
			'content_url'           => $this->content_url,
			'player_url'            => $this->player_url,
			'duration'              => $this->duration,
			'published'             => $this->published,
			'expires'               => $this->expires,
			'family_friendly'       => $this->family_friendly,
			'requires_subscription' => $this->requires_subscription,
			'live'                  => $this->live,
		);

		$out = array( 'id' => $this->id );

		foreach ( $values as $key => $value ) {
			if ( null !== $value ) {
				$out[ $key ] = $value;
			}
		}

		return $out;
	}

	/**
	 * What the video still lacks of what a sitemap entry needs: the title, the description, the thumbnail and the address of the file or of the player.
	 *
	 * @return list<string> Field names ("content_url" is named "content_url_or_player_url" when neither address is there).
	 */
	public function missing(): array {
		$missing = array();

		if ( null === $this->title ) {
			$missing[] = 'title';
		}

		if ( null === $this->description ) {
			$missing[] = 'description';
		}

		if ( null === $this->thumbnail_url ) {
			$missing[] = 'thumbnail_url';
		}

		if ( null === $this->content_url && null === $this->player_url ) {
			$missing[] = 'content_url_or_player_url';
		}

		return $missing;
	}

	/**
	 * Whether the video has everything a sitemap entry needs.
	 */
	public function is_complete(): bool {
		return array() === $this->missing();
	}

	/**
	 * Whether the video's own expiration date has passed.
	 *
	 * @param int $now The Unix time now, UTC.
	 */
	public function is_expired( int $now ): bool {
		if ( null === $this->expires ) {
			return false;
		}

		$at = Fields::seconds( $this->expires );

		return null !== $at && $at <= $now;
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
