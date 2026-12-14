<?php
/**
 * Facts about other SEO plugins from the running site.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress;

use MagneroSEO\Domain\ConflictDetector;

/**
 * Collects the facts ConflictDetector needs from the running site. Nothing is cached so a diagnosis
 * always reflects the current activation state.
 */
final class PluginInspector {

	/**
	 * Full SEO plugins that currently own the head output.
	 *
	 * @return array<int, array{id: string, label: string, signals: string[]}>
	 */
	public function conflicts(): array {
		$active = (array) get_option( 'active_plugins', array() );

		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}

		$active    = array_values( array_filter( $active, 'is_string' ) );
		$constants = array_values( array_filter( ConflictDetector::constant_names(), 'defined' ) );

		return ConflictDetector::detect( $active, $constants );
	}

	/**
	 * Whether no other full SEO plugin owns the head output.
	 */
	public function owns_frontend(): bool {
		return $this->conflicts() === array();
	}
}
