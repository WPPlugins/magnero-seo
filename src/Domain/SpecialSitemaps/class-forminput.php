<?php
/**
 * The typed changes that the forms of the special sitemaps make out of posted text.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\SpecialSitemaps;

/**
 * A browser posts text: every field is a string, an unchecked box is missing and an empty box is an empty string. The domain rules (Fields) take typed
 * values and refuse everything else, so this class is the one place that turns what a person typed into the typed values of a change, and nothing else:
 * it trims, it makes the whitespace of a single line text single spaces, it reads an empty field as "not set", a box as a boolean, plain digits as a
 * number and the words of a select as a flag. What it cannot read as the type of its field it passes on unchanged, so the domain rule refuses it with
 * an issue that names the field; it never guesses, converts a locale or repairs an address.
 *
 * The output is a change for Config::patched() (one family) or PostDocument::apply() (one post). Pure: no WordPress call, no global, no request.
 */
final class FormInput {

	/**
	 * The change of one family of the configuration from the posted fields of its form.
	 *
	 * @param string                  $family One of the Config::FAMILY_ words.
	 * @param array<array-key, mixed> $posted The posted fields (already unslashed).
	 * @return array<string, mixed> The keys the form controls.
	 */
	public static function family( string $family, array $posted ): array {
		$enabled = isset( $posted['enabled'] );

		return match ( $family ) {
			Config::FAMILY_NEWS => array(
				'enabled'    => $enabled,
				'name'       => self::line( $posted, 'name' ),
				'language'   => self::plain( $posted, 'language' ),
				'post_types' => self::words( $posted, 'post_types' ),
				'inclusion'  => self::plain( $posted, 'inclusion' ),
				'when_empty' => self::plain( $posted, 'when_empty' ),
			),
			Config::FAMILY_VIDEO => array(
				'enabled'     => $enabled,
				'post_types'  => self::words( $posted, 'post_types' ),
				'from_schema' => isset( $posted['from_schema'] ),
			),
			Config::FAMILY_PODCAST => array(
				'enabled'     => $enabled,
				'title'       => self::line( $posted, 'title' ),
				'link'        => self::plain( $posted, 'link' ),
				'description' => self::line( $posted, 'description' ),
				'language'    => self::plain( $posted, 'language' ),
				'post_type'   => self::plain( $posted, 'post_type' ),
				'explicit'    => isset( $posted['explicit'] ),
			),
			default => array(),
		};
	}

	/**
	 * The change of the document of one post from the posted fields of the editor box. The keys of the change are the ones of PostDocument::apply().
	 *
	 * @param array<array-key, mixed> $posted The posted fields (already unslashed): "news", "videos" (groups by identifier, and "new"), "episode".
	 * @return array<string, mixed>
	 */
	public static function post( array $posted ): array {
		$patch = array();

		if ( isset( $posted['news'] ) && is_string( $posted['news'] ) ) {
			$patch['news'] = $posted['news'];
		}

		if ( isset( $posted['videos'] ) && is_array( $posted['videos'] ) ) {
			$remove = array();
			$upsert = array();

			foreach ( array_slice( $posted['videos'], 0, Limits::VIDEOS_PER_POST + 1, true ) as $id => $fields ) {
				if ( ! is_string( $id ) || ! is_array( $fields ) ) {
					continue;
				}

				if ( isset( $fields['remove'] ) ) {
					if ( 'new' !== $id ) {
						$remove[] = $id;
					}

					continue;
				}

				$video = self::video( $fields );

				if ( 'new' === $id ) {
					if ( array() !== $video ) {
						$upsert[] = $video;
					}

					continue;
				}

				$upsert[] = array( 'id' => $id ) + $video;
			}

			if ( array() !== $remove ) {
				$patch['remove_videos'] = $remove;
			}

			if ( array() !== $upsert ) {
				$patch['upsert_videos'] = $upsert;
			}
		}

		if ( isset( $posted['episode'] ) && is_array( $posted['episode'] ) ) {
			if ( isset( $posted['episode']['remove'] ) ) {
				$patch['remove_episode'] = true;
			} else {
				$patch['episode'] = self::episode( $posted['episode'] );
			}
		}

		return $patch;
	}

	/**
	 * The values of one video from its posted fields: the keys that are set (an empty field is not set).
	 *
	 * @param array<array-key, mixed> $fields The posted fields of the video.
	 * @return array<string, mixed>
	 */
	private static function video( array $fields ): array {
		$values = array(
			'title'                 => self::line( $fields, 'title' ),
			'description'           => self::line( $fields, 'description' ),
			'thumbnail_url'         => self::plain( $fields, 'thumbnail_url' ),
			'content_url'           => self::plain( $fields, 'content_url' ),
			'player_url'            => self::plain( $fields, 'player_url' ),
			'duration'              => self::number( $fields, 'duration' ),
			'published'             => self::plain( $fields, 'published' ),
			'expires'               => self::plain( $fields, 'expires' ),
			'family_friendly'       => self::flag( $fields, 'family_friendly' ),
			'requires_subscription' => self::flag( $fields, 'requires_subscription' ),
			'live'                  => self::flag( $fields, 'live' ),
		);

		return array_filter( $values, static fn ( mixed $value ): bool => '' !== $value && null !== $value );
	}

	/**
	 * The change of the episode from its posted fields: every field of the form, an empty one as null (it clears the stored value).
	 *
	 * @param array<array-key, mixed> $fields The posted fields of the episode.
	 * @return array<string, mixed>
	 */
	private static function episode( array $fields ): array {
		$values = array(
			'title'         => self::line( $fields, 'title' ),
			'summary'       => self::line( $fields, 'summary' ),
			'audio_url'     => self::plain( $fields, 'audio_url' ),
			'length'        => self::number( $fields, 'length' ),
			'mime'          => self::plain( $fields, 'mime' ),
			'published'     => self::plain( $fields, 'published' ),
			'explicit'      => self::flag( $fields, 'explicit' ),
			'attachment_id' => self::number( $fields, 'attachment_id' ),
		);

		foreach ( $values as $key => $value ) {
			if ( '' === $value ) {
				$values[ $key ] = null;
			}
		}

		return $values;
	}

	/**
	 * A single line text: trimmed, every run of white space one space. A text that is not valid UTF-8 is passed on as it is, to be refused.
	 *
	 * @param array<array-key, mixed> $posted The posted fields.
	 * @param string                  $key    The field.
	 */
	private static function line( array $posted, string $key ): string {
		$value = $posted[ $key ] ?? '';

		if ( ! is_string( $value ) ) {
			return '';
		}

		if ( ! mb_check_encoding( $value, 'UTF-8' ) ) {
			return $value;
		}

		return trim( (string) preg_replace( '/\s+/u', ' ', $value ) );
	}

	/**
	 * A text that is only trimmed (an address, a code, a date).
	 *
	 * @param array<array-key, mixed> $posted The posted fields.
	 * @param string                  $key    The field.
	 */
	private static function plain( array $posted, string $key ): string {
		$value = $posted[ $key ] ?? '';

		return is_string( $value ) ? trim( $value ) : '';
	}

	/**
	 * A whole number typed as plain digits; an empty field is empty, and anything else is passed on as the text it is, to be refused.
	 *
	 * @param array<array-key, mixed> $posted The posted fields.
	 * @param string                  $key    The field.
	 */
	private static function number( array $posted, string $key ): int|string {
		$value = self::plain( $posted, $key );

		return 1 === preg_match( '/\A[0-9]{1,16}\z/', $value ) ? (int) $value : $value;
	}

	/**
	 * A flag of a select: empty is not set, "yes" is true and "no" is false; any other text is passed on to be refused.
	 *
	 * @param array<array-key, mixed> $posted The posted fields.
	 * @param string                  $key    The field.
	 */
	private static function flag( array $posted, string $key ): bool|string|null {
		$value = self::plain( $posted, $key );

		return match ( $value ) {
			'' => null,
			'yes' => true,
			'no' => false,
			default => $value,
		};
	}

	/**
	 * A list of words typed as a list of checkboxes.
	 *
	 * @param array<array-key, mixed> $posted The posted fields.
	 * @param string                  $key    The field.
	 * @return array<int, string>
	 */
	private static function words( array $posted, string $key ): array {
		$list = $posted[ $key ] ?? array();

		if ( ! is_array( $list ) ) {
			return array();
		}

		$words = array();

		foreach ( $list as $word ) {
			if ( is_string( $word ) ) {
				$words[] = trim( $word );
			}
		}

		return $words;
	}
}
