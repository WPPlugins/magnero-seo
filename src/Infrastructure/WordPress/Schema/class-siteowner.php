<?php
/**
 * The owner of the site (Organization or Person) from the saved settings, for every output that writes or links it.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Schema;

use MagneroSEO\Domain\Schema\SiteEntity;
use MagneroSEO\Domain\Settings;
use MagneroSEO\Domain\Text;

/**
 * One place that builds the SiteEntity of the saved identity settings, so the schema graph, the local business nodes and the advanced page facts agree about who owns the
 * site. The type and the name are the explicit ones of the settings; the only fallback is that an Organization without a typed name is named after the site (the WordPress
 * site title), because an organisation site that stated its type has said who it is and an empty name would silently drop the whole node. A Person has no fallback, and a typed
 * name is never replaced. It reads the site title when it is asked and keeps nothing between calls.
 */
final class SiteOwner {

	/**
	 * The owner of the site, or null for a closed or refused identity.
	 *
	 * @param Settings $settings The saved settings.
	 * @param string   $home     The home URL of this call.
	 */
	public static function entity( Settings $settings, string $home ): ?SiteEntity {
		$title = SiteEntity::ORGANIZATION === $settings->schema_site_type() ? Text::from_html( (string) get_bloginfo( 'name' ) ) : '';

		return SiteEntity::from_values_or_site_name( $settings->schema_site_type(), $settings->schema_site_name(), $home, $title )['entity'];
	}
}
