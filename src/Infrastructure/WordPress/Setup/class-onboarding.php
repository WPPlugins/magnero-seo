<?php
/**
 * The Setup guide link of the plugin row.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Setup;

use MagneroSEO\Admin\AdminNavigation;
use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Infrastructure\WordPress\Access\Gate;

/**
 * Keeps the setup guide one click away on the plugin row. The guide is optional: nothing opens it on its own (no redirect after activation or on any
 * later page); it opens only when the person follows a link to it. A pending mark of an earlier version (OwnedData::OPTION_SETUP_ONBOARDING) is never
 * read and is removed with the other owned data at uninstall.
 */
final class Onboarding {

	/**
	 * The key of the link on the plugin row.
	 */
	public const LINK_KEY = 'magneroseo_setup';

	/**
	 * Hooks the plugin row link of one plugin file.
	 *
	 * @param string $file The main plugin file.
	 */
	public static function register( string $file ): void {
		add_filter( 'plugin_action_links_' . plugin_basename( $file ), array( self::class, 'action_links' ) );
	}

	/**
	 * Filter of the plugin row links: the Setup guide link first, for a user who may use the guide.
	 *
	 * @param mixed $links The links of the row.
	 * @return mixed
	 */
	public static function action_links( mixed $links ): mixed {
		if ( ! is_array( $links ) || ! Gate::for_site()->allows( Permission::SETTINGS ) ) {
			return $links;
		}

		return self::with_link( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Setup guide', 'magnero-seo' ) . '</a>' );
	}

	/**
	 * The address of the setup guide: the same one SetupPanel::screen_url() gives without a step.
	 */
	public static function url(): string {
		return add_query_arg( 'page', self::page(), admin_url( 'admin.php' ) );
	}

	/**
	 * The admin page slug of the setup guide.
	 */
	public static function page(): string {
		return ( new AdminNavigation() )->slug( 'setup' );
	}

	/**
	 * The row links with the Setup guide link first; a row that already has it is returned unchanged.
	 *
	 * @param array<array-key, mixed> $links The links of the row.
	 * @param string                  $html  The escaped link.
	 * @return array<array-key, mixed>
	 */
	public static function with_link( array $links, string $html ): array {
		if ( array_key_exists( self::LINK_KEY, $links ) ) {
			return $links;
		}

		return array( self::LINK_KEY => $html ) + $links;
	}
}
