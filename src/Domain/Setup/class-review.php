<?php
/**
 * The review of the setup guide: what applying the answers would change.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Setup;

use MagneroSEO\Domain\Settings;

/**
 * Compares the answers that wait in the draft with the settings that are stored now, setting by setting, and lists only what would really change.
 * A setting whose answer equals what is stored is not a change, and a setting that was not answered is not listed at all: applying never rewrites
 * anything the owner did not answer. A null answer stands for the default of the setting (see Progress). Pure: the settings document and the draft are
 * handed in.
 */
final class Review {

	/**
	 * The settings the answers would change.
	 *
	 * @param array<string, mixed> $current The stored settings document (Settings::to_array()).
	 * @param array<string, mixed> $draft   The answers that wait for the review.
	 * @return list<array{field: string, step: string, from: mixed, to: mixed}>
	 */
	public static function changes( array $current, array $draft ): array {
		$defaults = Settings::defaults();
		$changes  = array();

		// In the order of the steps, so that the review reads like the guide.
		foreach ( Steps::all_fields() as $field ) {
			$step = Steps::step_of( $field );

			if ( null === $step || ! array_key_exists( $field, $draft ) ) {
				continue;
			}

			$from = $current[ $field ] ?? $defaults[ $field ] ?? null;
			$to   = $draft[ $field ] ?? $defaults[ $field ] ?? null;

			if ( $from !== $to ) {
				$changes[] = array(
					'field' => $field,
					'step'  => $step,
					'from'  => $from,
					'to'    => $to,
				);
			}
		}

		return $changes;
	}

	/**
	 * The names of the settings that would change.
	 *
	 * @param array<string, mixed> $current The stored settings document.
	 * @param array<string, mixed> $draft   The answers that wait for the review.
	 * @return list<string>
	 */
	public static function fields( array $current, array $draft ): array {
		return array_map( static fn ( array $change ): string => $change['field'], self::changes( $current, $draft ) );
	}
}
