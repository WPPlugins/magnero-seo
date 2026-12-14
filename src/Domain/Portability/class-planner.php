<?php
/**
 * From what a conversion wants and what the target holds to the fields of an item.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Portability;

/**
 * One pure step, written once and used by every import (providers, CSV, bulk): it turns the values a conversion WANTS and the values the target HOLDS into
 * the list of fields that really change, and decides, per field, what happens to a value the target already has.
 *
 *  - A field with a BLOCKING loss is never in the result (field_changes() skips it first, before any comparison): the field blockers are excluded from
 *    the FieldChange list here, in code, and the engine refuses a plan that still holds one (Item::has_blocked_field()).
 *  - A field whose wanted value is already the value of the target changes nothing and is left out.
 *  - A field that the target already has a value for is KEPT when the mode is "keep" (the default; the wanted value is reported, Code::TARGET_HAS_VALUE) and
 *    replaced when the mode is "overwrite".
 *  - What counts as "has a value" depends on the document: a SEO field has one when it is not null; the focus keyphrase when it is not null, the additional
 *    keyphrases when the list is not empty, the cornerstone mark when it is on.
 *
 * Nothing is read and nothing is written here.
 */
final class Planner {

	/**
	 * The fields that change.
	 *
	 * @param array<string, array{value: mixed, key: string, state: string}> $wanted  The wanted values by field.
	 * @param array<string, mixed>                                           $current The values the target holds, by field (null for a field that is not set).
	 * @param array<int, Loss>                                               $losses  The losses of the conversion.
	 * @param string                                                         $mode    Provider::KEEP or Provider::OVERWRITE.
	 * @param string                                                         $target  One of Provider::TARGETS.
	 * @return array{fields: list<FieldChange>, losses: list<Loss>}
	 *
	 * @phpstan-param list<Loss> $losses
	 */
	public static function field_changes( array $wanted, array $current, array $losses, string $mode, string $target ): array {
		$blocked = array();

		foreach ( $losses as $loss ) {
			if ( $loss->is_blocking() && '' !== $loss->field ) {
				$blocked[ $loss->field ] = true;
			}
		}

		$fields = array();
		$notes  = $losses;

		foreach ( $wanted as $field => $entry ) {
			// The explicit exclusion: a blocked field never gets a FieldChange.
			if ( isset( $blocked[ $field ] ) ) {
				continue;
			}

			$before = $current[ $field ] ?? null;
			$after  = $entry['value'];

			if ( Canon::same( $before, $after ) ) {
				continue;
			}

			if ( Provider::KEEP === $mode && self::has_value( $target, $field, $before ) ) {
				$notes[] = new Loss( Code::TARGET_HAS_VALUE, $field );

				continue;
			}

			$fields[] = new FieldChange( $field, $before, $after, $entry['key'], $entry['state'] );
		}

		return array(
			'fields' => $fields,
			'losses' => $notes,
		);
	}

	/**
	 * Whether the target already has a value for a field.
	 *
	 * @param string $target One of Provider::TARGETS.
	 * @param string $field  The field.
	 * @param mixed  $before The value the target holds.
	 */
	public static function has_value( string $target, string $field, mixed $before ): bool {
		if ( Provider::TARGET_FOCUS === $target ) {
			return match ( $field ) {
				'primary' => null !== $before && '' !== $before,
				'extra' => is_array( $before ) && array() !== $before,
				'cornerstone' => true === $before,
				default => null !== $before,
			};
		}

		return null !== $before;
	}
}
