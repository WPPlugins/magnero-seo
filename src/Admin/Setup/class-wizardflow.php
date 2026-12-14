<?php
/**
 * The order of the focused setup wizard: which step is shown, which follows and where a posted form lands.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin\Setup;

use MagneroSEO\Domain\Setup\Steps;

/**
 * The steps of the full screen setup wizard as plain data, without a WordPress call and without wording.
 *
 * The wizard shows one step at a time, in this order: the three steps that answer settings (Steps: the site identity, the titles and descriptions, the modules with the sitemap), the optional
 * Magnero service step (only when the guide has an account connection), the optional Google page, then the review. Two of the steps are pages of the wizard only and keep nothing of their own: the
 * Magnero service step shows and runs the connection of the site to the online service (its own record, PlatformService), and the Google page shows where the connections stand and leads to the
 * Connections screen; it stores no answer of its own (the verification codes and the GA4 measurement ID it can take are the settings of their own owners). Neither holds the review.
 *
 * - No step is ever locked: no SEO feature of the plugin depends on the connection to the Magnero service or on a plan, so every step can be opened at once, whatever the connection is.
 * - The address may ask for any step: the wizard is a set of pages that change nothing when they are opened. Without a step in the address the first step that is still open is shown, else the review.
 */
final class WizardFlow {

	public const ACCOUNT = 'account';
	public const GOOGLE  = 'google';

	/**
	 * The steps of the wizard, in order.
	 *
	 * @param bool $account Whether the guide has the optional Magnero service step.
	 * @return list<string>
	 */
	public static function steps( bool $account ): array {
		return array( ...Steps::data_steps(), ...( $account ? array( self::ACCOUNT ) : array() ), self::GOOGLE, Steps::REVIEW );
	}

	/**
	 * Whether a value names a step of the wizard.
	 *
	 * @param mixed $step    The value.
	 * @param bool  $account Whether the guide has the optional Magnero service step.
	 */
	public static function is_step( mixed $step, bool $account ): bool {
		return is_string( $step ) && in_array( $step, self::steps( $account ), true );
	}

	/**
	 * The step the wizard shows.
	 *
	 * @param mixed    $asked    The step the address asks for (anything).
	 * @param bool     $account  Whether the guide has the optional Magnero service step.
	 * @param string[] $pending  The steps that answer settings and are still to do, in order (Progress::pending()).
	 * @param bool     $finished Whether the guide is finished.
	 */
	public static function current( mixed $asked, bool $account, array $pending, bool $finished ): string {
		if ( self::is_step( $asked, $account ) ) {
			return (string) $asked;
		}

		if ( $finished ) {
			return Steps::REVIEW;
		}

		foreach ( $pending as $step ) {
			if ( Steps::is_data_step( $step ) ) {
				return $step;
			}
		}

		return Steps::REVIEW;
	}

	/**
	 * The step after a step, null after the review.
	 *
	 * @param string $step    The step id.
	 * @param bool   $account Whether the guide has the optional Magnero service step.
	 */
	public static function next( string $step, bool $account ): ?string {
		$steps = self::steps( $account );
		$at    = array_search( $step, $steps, true );

		return false === $at ? null : ( $steps[ $at + 1 ] ?? null );
	}

	/**
	 * The step before a step, null before the first.
	 *
	 * @param string $step    The step id.
	 * @param bool   $account Whether the guide has the optional Magnero service step.
	 */
	public static function previous( string $step, bool $account ): ?string {
		$steps = self::steps( $account );
		$at    = array_search( $step, $steps, true );

		return false === $at || 0 === $at ? null : $steps[ $at - 1 ];
	}

	/**
	 * The place of a step in the wizard, from 1; 0 for a value that is no step.
	 *
	 * @param string $step    The step id.
	 * @param bool   $account Whether the guide has the optional Magnero service step.
	 */
	public static function position( string $step, bool $account ): int {
		$at = array_search( $step, self::steps( $account ), true );

		return false === $at ? 0 : $at + 1;
	}

	/**
	 * Where the browser goes after a posted form of the guide (SetupPanel::run()): an operation of the account connection stays on the Magnero service step (the code and the state are there), an
	 * answered or skipped module step goes on to the optional step after it (the Magnero service step, else the Google page), and every other outcome goes to the step SetupPanel chose.
	 *
	 * @param string $operation The posted operation.
	 * @param bool   $ok        Whether the change worked.
	 * @param string $step      The step SetupPanel chose.
	 * @param bool   $account   Whether the guide has the optional Magnero service step.
	 */
	public static function landing( string $operation, bool $ok, string $step, bool $account = false ): string {
		if ( $account && str_starts_with( $operation, 'platform:' ) ) {
			return self::ACCOUNT;
		}

		if ( $ok && ( 'save:' . Steps::MODULES === $operation || 'skip:' . Steps::MODULES === $operation ) ) {
			return $account ? self::ACCOUNT : self::GOOGLE;
		}

		return $step;
	}
}
