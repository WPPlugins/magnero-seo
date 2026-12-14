<?php
/**
 * The podcast fields of one episode post.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\SpecialSitemaps;

use MagneroSEO\Domain\Issue;

/**
 * The typed, versioned fields of one podcast episode as an editor wrote them: the title, the summary, the address of the media file (the enclosure),
 * its length in bytes (a known, positive whole number: nothing is estimated, guessed or measured here, and zero is never written), its media type, the
 * publication date with its time and zone, the explicit flag and the GUID. Immutable.
 *
 * The GUID is the identity of the episode in every podcast app. It is made once, by a change that an authorized person or tool asked for (never by a
 * request that only reads or renders), and it never changes after that: a title, a slug, a media file or any other field can be edited, and the GUID
 * stays. A change that names another GUID than the stored one is refused (IMMUTABLE); the only way to forget it is to remove the episode data. A GUID
 * that an earlier feed used may be entered once for an episode that did not have one (a migration), under the same text rule.
 *
 * "attachment_id" is a reference to a media library item that the editor used to fill the address, the length and the media type from what the
 * library already knows; the values themselves are stored in the fields, so a feed never asks the library and never measures a file.
 *
 * An episode may be stored incomplete (a draft): missing() lists what it still lacks, and an incomplete episode is written to no feed.
 */
final class Episode {

	/**
	 * The keys of an episode, in the order they are stored.
	 */
	public const KEYS = array( 'title', 'summary', 'audio_url', 'length', 'mime', 'published', 'explicit', 'guid', 'attachment_id' );

	/**
	 * Creates an episode from values that were already accepted.
	 *
	 * @param string|null $title         The title.
	 * @param string|null $summary       The summary.
	 * @param string|null $audio_url     The address of the media file.
	 * @param int|null    $length        The length of the file in bytes.
	 * @param string|null $mime          The media type of the file.
	 * @param string|null $published     The publication date with time and zone.
	 * @param bool|null   $explicit      Whether the episode is explicit.
	 * @param string|null $guid          The GUID.
	 * @param int|null    $attachment_id The media library item the values were filled from.
	 */
	private function __construct(
		public readonly ?string $title,
		public readonly ?string $summary,
		public readonly ?string $audio_url,
		public readonly ?int $length,
		public readonly ?string $mime,
		public readonly ?string $published,
		public readonly ?bool $explicit,
		public readonly ?string $guid,
		public readonly ?int $attachment_id,
	) {
	}

	/**
	 * Reads one episode object: every key is optional, an unknown key is an issue, and a value that is given is judged strictly.
	 *
	 * @param mixed             $raw    The candidate.
	 * @param string            $path   The path of the episode for an issue.
	 * @param array<int, Issue> $issues The issues so far; this call appends to it.
	 * @return self|null The episode, null when anything of it was refused (the issues say what).
	 */
	public static function read( mixed $raw, string $path, array &$issues ): ?self {
		if ( ! is_array( $raw ) || array_is_list( $raw ) ) {
			$issues[] = Fields::issue( $path, Fields::INVALID_TYPE );

			return null;
		}

		$start = count( $issues );

		Fields::only_keys( $raw, self::KEYS, $path, $issues );

		$title      = Fields::text( $raw['title'] ?? null, self::at( $path, 'title' ), Limits::PODCAST_TITLE_CHARS, false, $issues );
		$summary    = Fields::text( $raw['summary'] ?? null, self::at( $path, 'summary' ), Limits::PODCAST_DESCRIPTION_CHARS, false, $issues );
		$audio      = Fields::url( $raw['audio_url'] ?? null, self::at( $path, 'audio_url' ), false, true, $issues );
		$length     = Fields::whole( $raw['length'] ?? null, self::at( $path, 'length' ), 1, Limits::ENCLOSURE_BYTES_MAX, $issues );
		$mime       = Fields::choice( $raw['mime'] ?? null, self::at( $path, 'mime' ), Fields::ENCLOSURE_TYPES, $issues );
		$published  = Fields::date( $raw['published'] ?? null, self::at( $path, 'published' ), true, $issues );
		$explicit   = Fields::flag( $raw['explicit'] ?? null, self::at( $path, 'explicit' ), $issues );
		$guid       = self::guid( $raw['guid'] ?? null, self::at( $path, 'guid' ), $issues );
		$attachment = Fields::whole( $raw['attachment_id'] ?? null, self::at( $path, 'attachment_id' ), 1, Limits::ENCLOSURE_BYTES_MAX, $issues );

		if ( count( $issues ) > $start ) {
			return null;
		}

		return new self( $title, $summary, $audio, $length, $mime, $published, $explicit, $guid, $attachment );
	}

	/**
	 * Reads a stored episode: it has to be exactly the canonical form of itself, or it is not an episode of this build.
	 *
	 * @param mixed $raw The stored value.
	 */
	public static function from_stored( mixed $raw ): ?self {
		$issues  = array();
		$episode = self::read( $raw, '', $issues );

		return null !== $episode && array() === $issues && $episode->to_array() === $raw ? $episode : null;
	}

	/**
	 * Changes an episode with a patch: the keys that are given replace the stored values, a key that is given as null removes an optional value, and
	 * the keys that are not given stay. The GUID is never replaced: giving the stored one is a no-op, giving another is IMMUTABLE, and an episode that has
	 * data and no GUID gets the candidate that the caller made for the purpose (it is judged by the same rule).
	 *
	 * @param self|null         $current The stored episode, null for none.
	 * @param mixed             $patch   The candidate patch: an object with any of the keys.
	 * @param string            $path    The path of the episode for an issue.
	 * @param string            $mint    A new GUID the caller made, used only when the episode has data and no GUID.
	 * @param array<int, Issue> $issues  The issues so far; this call appends to it.
	 * @return array{ok: bool, episode: self|null} ok false when anything was refused (the issues say what); the episode is null when the result holds no data at all.
	 */
	public static function patched( ?self $current, mixed $patch, string $path, string $mint, array &$issues ): array {
		if ( ! is_array( $patch ) || array_is_list( $patch ) ) {
			$issues[] = Fields::issue( $path, Fields::INVALID_TYPE );

			return array(
				'ok'      => false,
				'episode' => $current,
			);
		}

		$start  = count( $issues );
		$merged = null === $current ? array() : $current->to_array();

		Fields::only_keys( $patch, self::KEYS, $path, $issues );

		foreach ( $patch as $key => $value ) {
			if ( ! is_string( $key ) || ! in_array( $key, self::KEYS, true ) ) {
				continue;
			}

			if ( 'guid' === $key ) {
				if ( null !== $value && null !== $current && null !== $current->guid && $value !== $current->guid ) {
					$issues[] = Fields::issue( self::at( $path, 'guid' ), Fields::IMMUTABLE );
				} elseif ( null !== $value && ( null === $current || null === $current->guid ) ) {
					$merged['guid'] = $value;
				}

				continue;
			}

			if ( null === $value ) {
				unset( $merged[ $key ] );
			} else {
				$merged[ $key ] = $value;
			}
		}

		if ( count( $issues ) > $start ) {
			return array(
				'ok'      => false,
				'episode' => $current,
			);
		}

		$has_data = array() !== array_diff_key( $merged, array( 'guid' => true ) );
		$has_guid = array_key_exists( 'guid', $merged );

		// An episode that holds nothing and never had a GUID is no episode. One that has a GUID keeps it, even when every other field was cleared.
		if ( ! $has_data && ! $has_guid ) {
			return array(
				'ok'      => true,
				'episode' => null,
			);
		}

		if ( $has_data && ! $has_guid ) {
			$merged['guid'] = $mint;
		}

		$episode = self::read( $merged, $path, $issues );

		return array(
			'ok'      => count( $issues ) === $start && null !== $episode,
			'episode' => $episode,
		);
	}

	/**
	 * The episode as plain data: every value that is set, in the order of KEYS.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		$values = array(
			'title'         => $this->title,
			'summary'       => $this->summary,
			'audio_url'     => $this->audio_url,
			'length'        => $this->length,
			'mime'          => $this->mime,
			'published'     => $this->published,
			'explicit'      => $this->explicit,
			'guid'          => $this->guid,
			'attachment_id' => $this->attachment_id,
		);

		$out = array();

		foreach ( $values as $key => $value ) {
			if ( null !== $value ) {
				$out[ $key ] = $value;
			}
		}

		return $out;
	}

	/**
	 * What the episode still lacks of what a feed item needs: the title, the address and the length of the media file, its media type, the publication
	 * date and the GUID.
	 *
	 * @return list<string> Field names.
	 */
	public function missing(): array {
		$missing = array();

		if ( null === $this->title ) {
			$missing[] = 'title';
		}

		if ( null === $this->audio_url ) {
			$missing[] = 'audio_url';
		}

		if ( null === $this->length ) {
			$missing[] = 'length';
		}

		if ( null === $this->mime ) {
			$missing[] = 'mime';
		}

		if ( null === $this->published ) {
			$missing[] = 'published';
		}

		if ( null === $this->guid ) {
			$missing[] = 'guid';
		}

		return $missing;
	}

	/**
	 * Whether the episode has everything a feed item needs.
	 */
	public function is_complete(): bool {
		return array() === $this->missing();
	}

	/**
	 * Whether a text may be a GUID: 1 to 255 characters of valid XML text without any whitespace, control or format character.
	 *
	 * @param mixed $value The candidate.
	 */
	public static function is_guid( mixed $value ): bool {
		if ( ! is_string( $value ) || '' === $value || mb_strlen( $value, 'UTF-8' ) > Limits::GUID_CHARS ) {
			return false;
		}

		return Fields::is_plain( $value ) && 1 !== preg_match( '/[\s\p{Cf}\p{Z}]/u', $value );
	}

	/**
	 * The GUID field.
	 *
	 * @param mixed             $raw    The candidate.
	 * @param string            $path   The path of the field.
	 * @param array<int, Issue> $issues The issues so far; this call appends to it.
	 */
	private static function guid( mixed $raw, string $path, array &$issues ): ?string {
		if ( null === $raw ) {
			return null;
		}

		if ( ! is_string( $raw ) ) {
			$issues[] = Fields::issue( $path, Fields::INVALID_TYPE );

			return null;
		}

		if ( ! self::is_guid( $raw ) ) {
			$issues[] = Fields::issue( $path, Fields::INVALID_VALUE );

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
