<?php
/**
 * The plain notice of a limit that the remote Magnero service applies (never a limit of the plugin), and the link to its plans.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use MagneroSEO\Infrastructure\WordPress\Platform\PlatformConfig;

/**
 * Printed where the platform answered "plan_upgrade_required" (a Pro-only action asked by a Free site) or a spent keyword limit. It is only words and one link: nothing here reads or changes the connection, the
 * grant or the Google link, and a refusal of this kind never makes any of them go away.
 */
final class UpgradeNotice {

	/**
	 * The result word of a Pro-only action asked by a site on the Free plan.
	 */
	public const UPGRADE = 'upgrade_required';

	/**
	 * The result word of the keyword limit of the plan.
	 */
	public const KEYWORD_LIMIT = 'keyword_limit';

	/**
	 * Whether a result word is one of this notice.
	 *
	 * @param string $word The result word.
	 */
	public static function is_word( string $word ): bool {
		return self::UPGRADE === $word || self::KEYWORD_LIMIT === $word;
	}

	/**
	 * The sentence of a word; the empty text for a word that is not one of this notice.
	 *
	 * @param string $word The result word.
	 */
	public static function text( string $word ): string {
		return match ( $word ) {
			self::UPGRADE => __( 'The Magnero online service does not offer this with your current plan. The plugin itself has no such limit; your connection and your Google link are fine and nothing was changed.', 'magnero-seo' ),
			self::KEYWORD_LIMIT => __( 'The Magnero online service has reached the keyword limit of your current plan. The plugin itself has no such limit; the keywords you already have stay.', 'magnero-seo' ),
			default => '',
		};
	}

	/**
	 * The address of the plans: the pricing page of the configuration, the built-in one when the configuration is not usable.
	 */
	public static function plans_url(): string {
		$config = PlatformConfig::load();

		return $config->enabled() ? $config->pricing_url() : PlatformConfig::DEFAULT_PRICING_URL;
	}

	/**
	 * The link to the plans, as HTML (escaped).
	 */
	public static function link_html(): string {
		return '<a class="magneroseo-link" href="' . esc_url( self::plans_url() ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Plans of the online service', 'magnero-seo' ) . '</a>';
	}

	/**
	 * The sentence of a word followed by the link, as HTML (escaped); the empty text for a word that is not one of this notice.
	 *
	 * @param string $word The result word.
	 */
	public static function html( string $word ): string {
		$text = self::text( $word );

		return '' === $text ? '' : esc_html( $text ) . ' ' . self::link_html();
	}
}
