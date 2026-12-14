<?php
/**
 * The answers of one setup step, validated with the schema of the settings.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Setup;

use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\Settings;
use MagneroSEO\Domain\SettingsSchema;

/**
 * Turns what a step form posted into validated answers. There is one schema for the settings (SettingsSchema, the same that the settings form and
 * the REST route use), and this class only decides which settings a step may take; it keeps no rules of its own.
 *
 * Only the supplied settings are read and judged: a setting that the form did not send is neither validated nor changed, and a setting that is not
 * one of the step is refused (never ignored, so a form cannot reach noindex, the retention choice or any other setting through the guide). Any issue
 * refuses the whole step and nothing of it is kept. A value that is blank or that normalises to nothing becomes null, which puts the setting back
 * to its default when the answers are applied. The messages of an issue are the fixed words of the schema and never carry the rejected value.
 */
final class StepInput {

	/**
	 * Validates the answers of a step.
	 *
	 * @param string                  $step   The step id.
	 * @param array<array-key, mixed> $fields What the form posted for the step, by setting key, as text.
	 * @param Settings|null           $basis  The current settings the answers are applied to: the templates of a step may then use the variables of the registered ACF mappings (see SettingsSchema::parse()); without it only the seven names are known.
	 * @return array{patch: array<string, mixed>, issues: Issue[]}
	 */
	public static function parse( string $step, array $fields, ?Settings $basis = null ): array {
		$allowed = Steps::fields( $step );
		$issues  = array();
		$clean   = array();

		if ( array() === $allowed ) {
			return array(
				'patch'  => array(),
				'issues' => array( new Issue( 'step', 'unknown_step', 'This step takes no answers.' ) ),
			);
		}

		if ( array() === $fields ) {
			return array(
				'patch'  => array(),
				'issues' => array( new Issue( 'step', 'empty', 'The form sent no answer.' ) ),
			);
		}

		foreach ( $fields as $key => $value ) {
			if ( ! is_string( $key ) || ! in_array( $key, $allowed, true ) ) {
				$issues[] = new Issue( 'step', 'unknown_key', 'The form sent a setting that this step does not take.' );

				continue;
			}

			if ( ! is_string( $value ) ) {
				$issues[] = new Issue( $key, 'invalid_type', 'An answer was not text.' );

				continue;
			}

			$clean[ $key ] = $value;
		}

		if ( array() !== $issues ) {
			return array(
				'patch'  => array(),
				'issues' => $issues,
			);
		}

		$parsed = SettingsSchema::parse( SettingsSchema::coerce_form( $clean ), null, null, $basis );

		if ( array() !== $parsed['issues'] ) {
			return array(
				'patch'  => array(),
				'issues' => $parsed['issues'],
			);
		}

		// The schema leaves a setting out of its patch only when it refused it, which is an issue above; a reset is a null.
		return array(
			'patch'  => $parsed['patch'],
			'issues' => array(),
		);
	}
}
