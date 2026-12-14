<?php
/**
 * The steps of the setup guide and the settings each one may touch, as plain data.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Setup;

/**
 * The one list of the steps of the setup guide: three steps that each answer a few settings of the one settings document (the site identity, the
 * look of titles and descriptions, and the choice of modules), then the review, where the answers are shown and applied together or not at all. A
 * pure catalogue: no WordPress call and no wording (the labels are translated where they are printed).
 *
 * The guide only ever touches the settings listed here. It never changes what is kept out of search results (the noindex choices, whatever the
 * content type), never the sitemap details, the redirect hosts, the data retention or the per content type rows, and it never switches another SEO
 * plugin on or off: the Settings → Reading choice and the other plugins are only shown, as facts.
 */
final class Steps {

	public const IDENTITY   = 'identity';
	public const APPEARANCE = 'appearance';
	public const MODULES    = 'modules';
	public const REVIEW     = 'review';

	/**
	 * The settings of each step that answers settings.
	 */
	private const FIELDS = array(
		self::IDENTITY   => array( 'schema_site_type', 'schema_site_name', 'schema_site_logo_id' ),
		self::APPEARANCE => array( 'separator', 'title_template', 'description_template', 'home_title_template', 'home_description_template', 'description_from_content', 'twitter_card' ),
		self::MODULES    => array( 'metadata_enabled', 'social_enabled', 'schema_enabled', 'sitemap_enabled', 'redirects_enabled' ),
	);

	/**
	 * The ids of the steps that answer settings, in the order of the guide.
	 *
	 * @return string[]
	 */
	public static function data_steps(): array {
		return array_keys( self::FIELDS );
	}

	/**
	 * The ids of all steps, in the order of the guide: the steps that answer settings, then the review.
	 *
	 * @return string[]
	 */
	public static function all(): array {
		return array( ...self::data_steps(), self::REVIEW );
	}

	/**
	 * Whether the id is a step that answers settings.
	 *
	 * @param string $step The step id.
	 */
	public static function is_data_step( string $step ): bool {
		return isset( self::FIELDS[ $step ] );
	}

	/**
	 * Whether the id names a step of the guide.
	 *
	 * @param string $step The step id.
	 */
	public static function is_step( string $step ): bool {
		return self::is_data_step( $step ) || self::REVIEW === $step;
	}

	/**
	 * The settings a step may answer; none for the review and for anything that is no step.
	 *
	 * @param string $step The step id.
	 * @return string[]
	 */
	public static function fields( string $step ): array {
		return self::FIELDS[ $step ] ?? array();
	}

	/**
	 * Every setting the guide may touch, in the order of the steps.
	 *
	 * @return string[]
	 */
	public static function all_fields(): array {
		return array_merge( ...array_values( self::FIELDS ) );
	}

	/**
	 * The step a setting belongs to, null for a setting the guide never touches.
	 *
	 * @param string $field The setting key.
	 */
	public static function step_of( string $field ): ?string {
		foreach ( self::FIELDS as $step => $fields ) {
			if ( in_array( $field, $fields, true ) ) {
				return $step;
			}
		}

		return null;
	}
}
