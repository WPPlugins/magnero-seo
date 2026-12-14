<?php
/**
 * Turns the meta rows of one object of a source into the plain facts a converter reads.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

/**
 * For each exact key: the first stored value (a plain text, NULL for an SQL NULL, or a decoded array for a key that is known to hold a serialized value or a
 * JSON text, decoded by SafeData without creating an object). A key that has more than one row with different values is not decided: it is listed under
 * "~dup" and the importer refuses the object; a key whose stored value cannot be read safely is listed under "~bad" (also refused). Nothing is repaired.
 *
 * The facts also carry what the database READ said about the object itself (see SourceDb): "~big" (the keys whose stored value was over the bound and was
 * never sent: the value is not in the facts, and it is not a missing one), "~overflow" (the object has more rows of the fixed keys than any healthy object) and
 * "~err" (the database failed for this object: nothing else is in its facts). Each of the three refuses the object as a whole, with its own word
 * (Converters::source_losses); none is ever read as "the source has nothing here".
 */
final class FactBuilder {

	/**
	 * The values of one object.
	 *
	 * @param array<string, list<string|null>> $rows       The stored values by exact key, in row order (and the pseudo keys of SourceDb: "~big", "~overflow", "~err").
	 * @param array<int, string>               $serialized The keys that hold a serialized value.
	 * @param array<int, string>               $json       The keys that hold a JSON text.
	 * @return array<string, mixed>
	 *
	 * @phpstan-param list<string> $serialized
	 * @phpstan-param list<string> $json
	 */
	public static function meta( array $rows, array $serialized = array(), array $json = array() ): array {
		$values   = array();
		$dup      = array();
		$bad      = array();
		$big      = array();
		$overflow = false;
		$failed   = false;

		foreach ( $rows as $key => $list ) {
			if ( '~big' === $key ) {
				$big = array_values( array_unique( array_filter( $list, 'is_string' ) ) );

				continue;
			}

			if ( '~overflow' === $key ) {
				$overflow = array() !== $list;

				continue;
			}

			if ( '~err' === $key ) {
				$failed = array() !== $list;

				continue;
			}

			if ( array() === $list ) {
				continue;
			}

			$first = $list[0];

			if ( count( array_unique( array_map( static fn ( ?string $value ): string => null === $value ? "\0null" : $value, $list ) ) ) > 1 ) {
				$dup[] = $key;
			}

			if ( null === $first ) {
				$values[ $key ] = null;

				continue;
			}

			if ( in_array( $key, $serialized, true ) ) {
				$decoded = SafeData::stored( $first );

				if ( ! $decoded['ok'] ) {
					$bad[] = $key;

					continue;
				}

				$values[ $key ] = $decoded['value'];

				continue;
			}

			if ( in_array( $key, $json, true ) ) {
				$decoded = SafeData::json( $first );

				if ( ! $decoded['ok'] ) {
					$bad[] = $key;

					continue;
				}

				$values[ $key ] = $decoded['value'];

				continue;
			}

			$values[ $key ] = $first;
		}

		if ( array() !== $dup ) {
			$values['~dup'] = $dup;
		}

		if ( array() !== $bad ) {
			$values['~bad'] = $bad;
		}

		if ( array() !== $big ) {
			$values['~big'] = $big;
		}

		if ( $overflow ) {
			$values['~overflow'] = true;
		}

		if ( $failed ) {
			$values['~err'] = true;
		}

		return $values;
	}

	/**
	 * The address an attachment ID resolves to, null when it resolves to nothing.
	 *
	 * @param mixed $id The stored ID (a text of digits or a number).
	 */
	public static function image_url( mixed $id ): ?string {
		if ( ( ! is_string( $id ) || 1 !== preg_match( '/^[1-9][0-9]{0,18}$/D', $id ) ) && ( ! is_int( $id ) || $id < 1 ) ) {
			return null;
		}

		$url = wp_get_attachment_url( (int) $id );

		return is_string( $url ) && '' !== $url ? $url : null;
	}

	/**
	 * Adds the derived key of a social image: the address the stored attachment ID resolves to, only when the source stores no address of its own.
	 *
	 * @param array<string, mixed> $values  The values of the object.
	 * @param string               $url_key The key of the stored address.
	 * @param string               $id_key  The key of the stored attachment ID.
	 * @return array<string, mixed>
	 */
	public static function with_image( array $values, string $url_key, string $id_key ): array {
		$stored = $values[ $url_key ] ?? null;

		if ( is_string( $stored ) && '' !== trim( $stored ) ) {
			return $values;
		}

		$url = self::image_url( $values[ $id_key ] ?? null );

		if ( null !== $url ) {
			$values[ '~' . $url_key ] = $url;
		}

		return $values;
	}
}
