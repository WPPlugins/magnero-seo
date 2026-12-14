<?php
/**
 * The tools of the site: status, settings, diagnostics and the data lifecycle.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\MCP;

use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\CustomFields\Limits as CustomFieldLimits;
use MagneroSEO\Domain\CustomFields\Mapping;
use MagneroSEO\Domain\Settings;
use MagneroSEO\Domain\Url;

/**
 * Definitions only (see Tool). The settings tools take the same fields the settings screen and the REST route take, except the two security fields
 * ("delete_data_on_uninstall" and "redirects_allowed_hosts"): they can be read here and are changed on the settings screen only, because one of them
 * decides whether the data is deleted and the other which sites a redirect may reach.
 *
 * The ACF field mapping ("acf_enabled" and the list "acf_mappings") is taken here too, with its closed input: a list of at most 32 objects that each carry exactly
 * an alias, a field key, a type and the list of post types they apply to. It is an input of this tool only for a person who is an administrator (the handler asks
 * the security permission, which no policy delegates), the other fields of the same call keep the settings permission, and no value of a field is ever part
 * of it.
 */
final class SiteSpec {

	/**
	 * The tools of the site.
	 *
	 * @return list<Tool>
	 */
	public static function tools(): array {
		return array(
			new Tool(
				'status-summary',
				Tool::FAMILY_SITE,
				Tool::MODE_READ,
				'Status summary',
				'Read-only overview: plugin, settings, WordPress, PHP and MCP adapter versions, the state of every module, the MCP switches, the newest queue jobs and, for administrators, the diagnostics. Every figure is a stored fact with the time of the answer; there is no health score.',
				Schema::object(),
				Permission::REPORTS
			),
			new Tool(
				'settings-get',
				Tool::FAMILY_SITE,
				Tool::MODE_READ,
				'Read the site settings',
				'Reads the whole settings document (titles, social, schema, sitemap, redirects switch, module switches, post type and taxonomy choices) and its fingerprint. Administrators only.',
				Schema::object(),
				Permission::SETTINGS
			),
			new Tool(
				'settings-update',
				Tool::FAMILY_SITE,
				Tool::MODE_WRITE,
				'Change the site settings',
				'Changes the fields given in "changes" and leaves the others as they are; null resets a field to its default. Validated by the same schema as the settings screen. With dry_run it only validates and previews the difference. The two security fields (data deletion on uninstall, allowed redirect hosts) cannot be written here. The ACF field mapping (acf_enabled, acf_mappings) is changed by administrators only, together with the templates that use its variables ({acf_ and the alias}) in one call; a mapping that a stored template still uses cannot be taken away. A list that would become empty needs confirm:true. The fingerprint check detects a change before the write; it is not an atomic lock.',
				Schema::object(
					array(
						'changes'              => self::changes(),
						'dry_run'              => Schema::dry_run(),
						'expected_fingerprint' => Schema::fingerprint(),
						'confirm'              => Schema::flag( 'Must be true when a sitemap exclusion list in "changes" is empty (it clears the list).' ),
					),
					array( 'changes' ),
				),
				Permission::SETTINGS
			),
			new Tool(
				'diagnostics-get',
				Tool::FAMILY_SITE,
				Tool::MODE_READ,
				'Read the diagnostics',
				'Reads the diagnostics of the site level: modules, other SEO plugins that own the page head, whether the site is indexable, title tag support and the supported post types and taxonomies, and which social image the policy would show (social_image: the default image, or with post_id or term_id, never both, that one post or term; the caller must also be allowed to edit it). A post that is not public reports restricted and shows no featured or custom image. Fixed codes only: no URL, file path or attachment ID. Reads nothing in the media library when the social module is off. Administrators only.',
				Schema::object(
					array(
						'post_id' => Schema::id( 'The post whose social image to report. Not together with term_id.' ),
						'term_id' => Schema::id( 'The term whose social image to report. Not together with post_id.' ),
					)
				),
				Permission::SETTINGS
			),
			new Tool(
				'data-status',
				Tool::FAMILY_SITE,
				Tool::MODE_READ,
				'Read the data migration status',
				'Reads the stored data version and the progress of the data migration (counts and codes, never content). Administrators only.',
				Schema::object(),
				Permission::SECURITY
			),
			new Tool(
				'data-migrate',
				Tool::FAMILY_SITE,
				Tool::MODE_WRITE,
				'Run one data migration batch',
				'Runs ONE explicit batch of the data migration (1 to 100 records). Nothing migrates on its own. The service has no dry run: read data-status first. Needs confirm:true. Another run in progress, or stored data this version cannot read, is refused without a change.',
				Schema::object(
					array(
						'batch'   => Schema::whole( 1, 100, 'Records in the batch; the default is 100.' ),
						'confirm' => Schema::confirm( 'Confirms that one migration batch may change stored records.' ),
					),
					array( 'confirm' )
				),
				Permission::SECURITY,
				null,
				null,
				false,
				false
			),
		);
	}

	/**
	 * The "changes" object of settings-update: every writable setting, each also null.
	 *
	 * @return array<string, mixed>
	 */
	private static function changes(): array {
		$flag    = Schema::nullable( Schema::flag() );
		$entry   = Schema::nullable(
			Schema::object(
				array(
					'noindex'              => $flag,
					'sitemap'              => $flag,
					'title_template'       => Schema::nullable( Schema::text( 300 ) ),
					'description_template' => Schema::nullable( Schema::text( 500 ) ),
				)
			)
		);
		$limits  = Settings::SITEMAP_EXCLUDE_LIMITS;
		$entries = 'Per slug (a registered, supported type): an object with noindex, sitemap, title_template and description_template (each also null to remove), or null to remove the whole entry.';
		$mapping = Schema::object(
			array(
				'alias'      => Schema::text( CustomFieldLimits::MAX_ALIAS, 'The variable name without its prefix: a lower case letter, then lower case letters, digits and underscores. The template variable is {acf_ and the alias}.', 1 ),
				'key'        => Schema::text( CustomFieldLimits::MAX_KEY, 'The key of a registered ACF field ("field_" and letters, digits or underscores).', 1 ),
				'type'       => Schema::choice( Mapping::TYPES, 'The type of that field.' ),
				'post_types' => Schema::array_of( Schema::text( 20, '', 1 ), CustomFieldLimits::MAX_POST_TYPES, 'The post types the mapping applies to (at least one, no repeat).', 1, true ),
			),
			array( 'alias', 'key', 'type', 'post_types' ),
			'One mapping of a registered ACF field to a template variable. It holds no value of a field.'
		);

		return Schema::object(
			array(
				'separator'                 => Schema::nullable( Schema::choice( Settings::SEPARATORS ) ),
				'title_template'            => Schema::nullable( Schema::text( 300 ) ),
				'description_template'      => Schema::nullable( Schema::text( 500 ) ),
				'home_title_template'       => Schema::nullable( Schema::text( 300 ) ),
				'home_description_template' => Schema::nullable( Schema::text( 500 ) ),
				'description_from_content'  => $flag,
				'noindex_author_archives'   => $flag,
				'noindex_date_archives'     => $flag,
				'noindex_search'            => $flag,
				'default_social_image'      => Schema::nullable( Schema::text( Url::MAX_LENGTH, 'An absolute http or https address.' ) ),
				'twitter_card'              => Schema::nullable( Schema::choice( Settings::TWITTER_CARDS ) ),
				'metadata_enabled'          => $flag,
				'social_enabled'            => $flag,
				'schema_enabled'            => $flag,
				'schema_site_type'          => Schema::nullable( Schema::choice( Settings::SCHEMA_SITE_TYPES ) ),
				'schema_site_name'          => Schema::nullable( Schema::text( Settings::SCHEMA_SITE_NAME_MAX_BYTES ) ),
				'schema_site_logo_id'       => Schema::nullable( Schema::whole( 0, Schema::MAX_ID, 'Media library attachment ID, 0 for none.' ) ),
				'sitemap_enabled'           => $flag,
				'sitemap_authors'           => $flag,
				'sitemap_images'            => $flag,
				'sitemap_robots_line'       => $flag,
				'sitemap_urls_per_file'     => Schema::nullable( Schema::whole( Settings::SITEMAP_URLS_PER_FILE_MIN, Settings::SITEMAP_URLS_PER_FILE_MAX ) ),
				'sitemap_images_per_url'    => Schema::nullable( Schema::whole( Settings::SITEMAP_IMAGES_PER_URL_MIN, Settings::SITEMAP_IMAGES_PER_URL_MAX ) ),
				'sitemap_exclude_posts'     => Schema::nullable( Schema::array_of( Schema::id(), $limits['sitemap_exclude_posts'], 'The complete list of excluded post IDs; it replaces the stored list.', 0, true ) ),
				'sitemap_exclude_terms'     => Schema::nullable( Schema::array_of( Schema::id(), $limits['sitemap_exclude_terms'], 'The complete list of excluded term IDs; it replaces the stored list.', 0, true ) ),
				'redirects_enabled'         => $flag,
				'acf_enabled'               => $flag,
				'acf_mappings'              => Schema::nullable( Schema::array_of( $mapping, CustomFieldLimits::MAX_MAPPINGS, 'The complete list of ACF field mappings; it replaces the stored list. Administrators only.' ) ),
				'post_types'                => Schema::keyed( $entry, $entries ),
				'taxonomies'                => Schema::keyed( $entry, $entries ),
			),
			array(),
			'The settings to change. Fields that are not given stay as they are.'
		);
	}
}
