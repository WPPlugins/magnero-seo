<?php
/**
 * Plugin Name:       Magnero SEO
 * Plugin URI:        https://magnero.com/seo/
 * Author:            Magnero
 * Author URI:        https://magnero.com
 * Description:       Independent SEO metadata, social tags and robots/canonical resolution for WordPress.
 * Version:           0.2.3
 * Requires at least: 7.1
 * Requires PHP:      8.3
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       magnero-seo
 *
 * @package MagneroSEO
 */

/*
 * Copyright (C) 2026 Magnero
 *
 * This program is free software; you can redistribute it and/or modify it under the terms of the GNU General Public
 * License as published by the Free Software Foundation; either version 2 of the License, or (at your option) any later
 * version.
 *
 * This program is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY; without even the implied
 * warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License along with this program; if not, see
 * https://www.gnu.org/licenses/old-licenses/gpl-2.0.html.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( class_exists( 'MagneroSEO\\Bootstrap', false ) ) {
	return;
}

// This gate must stay free of PHP 8 syntax: it runs on interpreters that cannot parse the rest of the plugin.
if ( version_compare( PHP_VERSION, '8.3', '<' ) || version_compare( (string) $GLOBALS['wp_version'], '7.1', '<' ) ) {
	if ( ! defined( 'MAGNERO_SEO_UNSUPPORTED_REGISTERED' ) ) {
		define( 'MAGNERO_SEO_UNSUPPORTED_REGISTERED', true );

		// One notice for both places an administrator reads: the screens of a site and the screens of the network (a network activation shows only the second).
		$magnero_seo_unsupported_notice = function () {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			echo '<div class="notice notice-error"><p>'
			. esc_html__( 'Magnero SEO requires PHP 8.3 or newer and WordPress 7.1 or newer. The plugin is inactive.', 'magnero-seo' )
			. '</p></div>';
		};

		add_action( 'admin_notices', $magnero_seo_unsupported_notice );
		add_action( 'network_admin_notices', $magnero_seo_unsupported_notice );
	}

	return;
}

define( 'MAGNERO_SEO_VERSION', '0.2.3' );

require_once __DIR__ . '/autoload.php';

// Multisite only: the two core site hooks of the lifecycle (schema of a new network site, table names of a deleted site). It registers nothing on a single site and composes no service; existing sites of a network are not handled here.
\MagneroSEO\Infrastructure\WordPress\Multisite\SiteLifecycle::register( __FILE__ );

// Multisite only: the hooks of the network provisioning (the preparation of the existing sites in resumable batches on the main site, started by the network activation or by a network administrator, and its basic network page). It registers nothing on a single site and reads no option and no queue here; nothing runs on a front end request.
\MagneroSEO\Infrastructure\WordPress\Multisite\Provisioning\Hooks::register( __FILE__ );

\MagneroSEO\Bootstrap::boot();

// Fresh installs: the schema of the redirect and 404 tables. An update does not run this hook; Bootstrap::check_schema() covers that.
register_activation_hook( __FILE__, array( \MagneroSEO\Bootstrap::class, 'activate' ) );

// The plugin row gets a Setup guide link. The guide is optional and never opens on its own (no redirect after activation or later).
\MagneroSEO\Infrastructure\WordPress\Setup\Onboarding::register( __FILE__ );

// Every scheduled event of the product (the 404 cleanup, the queue tick, the analysis of one post, with any arguments) is cleared when the plugin is deactivated; data stays unless the owner opted in to its deletion.
register_deactivation_hook( __FILE__, array( \MagneroSEO\Bootstrap::class, 'deactivate' ) );
