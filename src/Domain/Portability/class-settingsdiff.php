<?php
/**
 * What changes between two settings documents, setting by setting, and how a patch is applied without overwriting a setting somebody chose.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Portability;

use MagneroSEO\Domain\Settings;

/**
 * Pure helpers shared by the two ways settings come in (the settings of another SEO plugin, and a settings file of this one):
 *
 *  - flatten(): a document as a list of "path => value" (nested objects up to three levels become dotted paths, "post_types.post.title_template"; a list and a
 *    scalar are one value), so that a preview names what changes at the level of one setting;
 *  - changes(): the paths whose value differs between two documents, with the value before and after, at most a bound (the number left out is returned, never
 *    hidden);
 *  - apply(): a patch of the settings document applied to the current settings in the mode "keep" (a setting that already has a value of its own, one that
 *    is not its default, or an entry field that is set, is not overwritten and is reported) or "overwrite".
 *
 * Nothing is read or written here, and no value is changed on the way: what a patch holds is what the document holds afterwards.
 */
final class SettingsDiff {

	/**
	 * The most paths a preview lists.
	 */
	public const MAX_CHANGES = 80;

	/**
	 * The most characters of one value a preview shows.
	 */
	public const EXCERPT = 160;

	/**
	 * The most levels of nesting that become part of a path.
	 */
	private const LEVELS = 3;

	/**
	 * A document as path => value.
	 *
	 * @param array<array-key, mixed> $doc    The document.
	 * @param string                  $prefix The path of the document itself, empty for the top.
	 * @param int                     $level  The level of the document (internal).
	 * @return array<string, mixed>
	 */
	public static function flatten( array $doc, string $prefix = '', int $level = 1 ): array {
		$out = array();

		foreach ( $doc as $key => $value ) {
			$path = '' === $prefix ? (string) $key : $prefix . '.' . (string) $key;

			if ( is_array( $value ) && array() !== $value && ! array_is_list( $value ) && $level < self::LEVELS ) {
				$out = array_replace( $out, self::flatten( $value, $path, $level + 1 ) );
			} else {
				$out[ $path ] = $value;
			}
		}

		return $out;
	}

	/**
	 * The settings that differ between two documents. The values are for a person to read in a preview: a text or a list that is longer than EXCERPT characters
	 * is shown as its first EXCERPT characters and the entry says so ("t" true); the exact values are in the journal of the item, never cut.
	 *
	 * @param array<array-key, mixed> $before The document before.
	 * @param array<array-key, mixed> $after  The document after.
	 * @param string                  $prefix A word put in front of every path ("settings"), empty for none.
	 * @return array{changes: list<array{f: string, b: mixed, a: mixed, t: bool}>, more: int}
	 */
	public static function changes( array $before, array $after, string $prefix = '' ): array {
		$left  = self::flatten( $before );
		$right = self::flatten( $after );
		$paths = array_keys( array_replace( $left, $right ) );

		sort( $paths, SORT_STRING );

		$changes = array();
		$more    = 0;

		foreach ( $paths as $path ) {
			$was = $left[ $path ] ?? null;
			$now = $right[ $path ] ?? null;

			if ( Canon::same( $was, $now ) ) {
				continue;
			}

			if ( count( $changes ) >= self::MAX_CHANGES ) {
				++$more;

				continue;
			}

			$shown_before = self::excerpt( $was );
			$shown_after  = self::excerpt( $now );

			$changes[] = array(
				'f' => '' === $prefix ? (string) $path : $prefix . '.' . (string) $path,
				'b' => $shown_before[0],
				'a' => $shown_after[0],
				't' => $shown_before[1] || $shown_after[1],
			);
		}

		return array(
			'changes' => $changes,
			'more'    => $more,
		);
	}

	/**
	 * A value as a preview shows it.
	 *
	 * @param mixed $value The value.
	 * @return array{0: mixed, 1: bool} The value, or the first EXCERPT characters of its text, and whether it was cut.
	 */
	private static function excerpt( mixed $value ): array {
		if ( is_array( $value ) ) {
			$text = Canon::encode( $value );

			if ( null === $text || mb_strlen( $text, 'UTF-8' ) <= self::EXCERPT ) {
				return array( $value, false );
			}

			return array( mb_substr( $text, 0, self::EXCERPT, 'UTF-8' ), true );
		}

		if ( is_string( $value ) && mb_strlen( $value, 'UTF-8' ) > self::EXCERPT ) {
			return array( mb_substr( $value, 0, self::EXCERPT, 'UTF-8' ), true );
		}

		return array( $value, false );
	}

	/**
	 * Applies a patch of the settings document to the current settings.
	 *
	 * In the mode "keep" a setting that the person already set is left as it is and named in "kept": a top level setting counts as set when it is not its
	 * default, an entry field of a post type or a taxonomy when it is not null. A value that already is what the patch says is not a change and is not
	 * reported. In the mode "overwrite" every value of the patch is applied.
	 *
	 * @param Settings             $current The current settings.
	 * @param array<string, mixed> $patch   A patch as SettingsSchema::parse() makes it (no nulls).
	 * @param string               $mode    Provider::KEEP or Provider::OVERWRITE.
	 * @return array{doc: array<string, mixed>, kept: list<string>}
	 */
	public static function apply( Settings $current, array $patch, string $mode ): array {
		$defaults = Settings::defaults();
		$doc      = $current->to_array();
		$use      = array();
		$kept     = array();

		foreach ( $patch as $key => $value ) {
			if ( ( 'post_types' === $key || 'taxonomies' === $key ) && is_array( $value ) ) {
				foreach ( $value as $slug => $entry ) {
					foreach ( (array) $entry as $field => $field_value ) {
						$now = $doc[ $key ][ $slug ][ $field ] ?? null;

						if ( Provider::KEEP === $mode && null !== $now && ! Canon::same( $now, $field_value ) ) {
							$kept[] = $key . '.' . $slug . '.' . $field;

							continue;
						}

						$use[ $key ][ $slug ][ $field ] = $field_value;
					}
				}

				continue;
			}

			$now = $doc[ $key ] ?? null;

			if ( Provider::KEEP === $mode && ! Canon::same( $now, $defaults[ $key ] ?? null ) && ! Canon::same( $now, $value ) ) {
				$kept[] = (string) $key;

				continue;
			}

			$use[ $key ] = $value;
		}

		return array(
			'doc'  => $current->with_patch( $use )->to_array(),
			'kept' => $kept,
		);
	}
}
