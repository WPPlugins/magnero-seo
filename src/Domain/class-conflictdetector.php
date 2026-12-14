<?php
/**
 * Detection of other full SEO plugins.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain;

/**
 * Recognises other full SEO plugins from facts the adapter collected (active plugin basenames and
 * defined constants). A hit means someone else already owns the title, canonical, robots and social
 * output, so Magnero SEO must not print its own.
 */
final class ConflictDetector {

	/**
	 * Constants identify a provider whose folder name differs from the usual one (premium builds,
	 * renamed folders, mu-plugin installs).
	 */
	private const PROVIDERS = array(
		'rank-math' => array(
			'label'     => 'Rank Math SEO',
			'plugins'   => array( 'seo-by-rank-math/rank-math.php', 'seo-by-rank-math-pro/rank-math-pro.php' ),
			'constants' => array( 'RANK_MATH_VERSION' ),
		),
		'yoast'     => array(
			'label'     => 'Yoast SEO',
			'plugins'   => array( 'wordpress-seo/wp-seo.php', 'wordpress-seo-premium/wp-seo-premium.php' ),
			'constants' => array( 'WPSEO_VERSION' ),
		),
		'seopress'  => array(
			'label'     => 'SEOPress',
			'plugins'   => array( 'wp-seopress/seopress.php', 'wp-seopress-pro/seopress-pro.php' ),
			'constants' => array( 'SEOPRESS_VERSION' ),
		),
		'aioseo'    => array(
			'label'     => 'All in One SEO',
			'plugins'   => array( 'all-in-one-seo-pack/all_in_one_seo_pack.php', 'all-in-one-seo-pack-pro/all_in_one_seo_pack.php' ),
			'constants' => array( 'AIOSEO_VERSION' ),
		),
	);

	/**
	 * Reports which other full SEO plugins are present.
	 *
	 * @param string[] $active_plugins    Active plugin basenames ("folder/file.php"), site and network wide.
	 * @param string[] $defined_constants Names (from the provider constant lists) that are defined.
	 * @return array<int, array{id: string, label: string, signals: string[]}>
	 */
	public static function detect( array $active_plugins, array $defined_constants ): array {
		$conflicts = array();

		foreach ( self::PROVIDERS as $id => $provider ) {
			$signals = array();

			foreach ( $provider['plugins'] as $basename ) {
				if ( in_array( $basename, $active_plugins, true ) ) {
					$signals[] = 'plugin:' . $basename;
				}
			}

			foreach ( $provider['constants'] as $constant ) {
				if ( in_array( $constant, $defined_constants, true ) ) {
					$signals[] = 'constant:' . $constant;
				}
			}

			if ( array() !== $signals ) {
				$conflicts[] = array(
					'id'      => $id,
					'label'   => $provider['label'],
					'signals' => $signals,
				);
			}
		}

		return $conflicts;
	}

	/**
	 * Every constant name detect() may look for, so the adapter can test them with defined().
	 *
	 * @return string[]
	 */
	public static function constant_names(): array {
		$names = array();

		foreach ( self::PROVIDERS as $provider ) {
			foreach ( $provider['constants'] as $constant ) {
				$names[] = $constant;
			}
		}

		return $names;
	}
}
