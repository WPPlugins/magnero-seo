<?php
/**
 * The warning that goes with a write of a setting whose module is switched off.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\MCP;

use Closure;
use Throwable;

/**
 * A setting of a module that is switched off is saved but changes nothing on the site (the verification code of the technical module prints no tag while the module is off). A person sees that on the
 * screen; an AI client that drives the tools must be told in the answer. This class names, for a write tool and its input, the modules whose settings the call touches, asks whether each is on, and
 * builds the two keys the runner adds to the answer of a write that succeeded (or was previewed): "module_off" (the module id, or the list of ids when the call touches several switched-off modules) and
 * "warnings" (one sentence per module). Purely additive: nothing is added when every module the call touches is on, when the module state is unknown, or when the same call switches that module on.
 *
 * The state is asked through a reader the bootstrap provides (the one that answers the module switches of the overview), so there is one source of truth; without a reader nothing is added.
 */
final class ModuleOff {

	/**
	 * The reader of the state of a module: module id in, true (on), false (off) or null (unknown) out.
	 *
	 * @var Closure|null
	 */
	private static ?Closure $reader = null;

	/**
	 * Provides (or, with null, removes) the reader of the state of a module.
	 *
	 * @param Closure|null $reader Closure( string ): bool|null.
	 */
	public static function provide( ?Closure $reader ): void {
		self::$reader = $reader;
	}

	/**
	 * The keys to add to the answer of a write.
	 *
	 * @param string               $tool The tool name (without the server prefix).
	 * @param array<string, mixed> $args The validated input.
	 * @return array<string, mixed> Empty, or "module_off" and "warnings".
	 */
	public static function notes( string $tool, array $args ): array {
		if ( null === self::$reader ) {
			return array();
		}

		$off = array();

		foreach ( self::modules( $tool, $args ) as $module ) {
			try {
				$on = ( self::$reader )( $module );
			} catch ( Throwable ) {
				$on = null;
			}

			if ( false === $on ) {
				$off[] = $module;
			}
		}

		if ( array() === $off ) {
			return array();
		}

		return array(
			'module_off' => 1 === count( $off ) ? $off[0] : $off,
			'warnings'   => array_map( static fn ( string $module ): string => self::sentence( $module ), $off ),
		);
	}

	/**
	 * The modules whose settings a call touches (without those the call switches on itself).
	 *
	 * @param string               $tool The tool name.
	 * @param array<string, mixed> $args The input.
	 * @return list<string>
	 */
	private static function modules( string $tool, array $args ): array {
		$found = match ( $tool ) {
			'technical-settings-update' => self::beyond_switch( $args, array( 'robots', 'pagination', 'media', 'attachments', 'verification', 'feed', 'links' ), 'enabled', 'technical' ),
			'technical-post-robots-update', 'technical-term-robots-update' => array( 'technical' ),
			'presentation-settings-update' => self::beyond_switch( $args, array( 'rest', 'preview', 'blocks' ), 'enabled', 'presentation' ),
			'notfound-settings-update' => self::beyond_switch( (array) ( $args['settings'] ?? array() ), array_keys( (array) ( $args['settings'] ?? array() ) ), 'enabled', 'notfound' ),
			'local-location-create', 'local-location-update', 'local-location-delete', 'local-location-set-primary' => array( 'local' ),
			'local-preferences-save' => self::beyond_switch( (array) ( $args['preferences'] ?? array() ), array_keys( (array) ( $args['preferences'] ?? array() ) ), 'enabled', 'local' ),
			'commerce-preferences-save' => self::beyond_switch( (array) ( $args['preferences'] ?? array() ), array_keys( (array) ( $args['preferences'] ?? array() ) ), 'enabled', 'commerce' ),
			'special-sitemaps-config-patch' => self::special_config( $args ),
			'special-sitemaps-object-patch' => self::special_object( $args, array( 'news' => 'news', 'videos' => 'video', 'video' => 'video', 'episode' => 'podcast' ) ),
			'special-sitemaps-object-delete' => self::special_object( $args, array( 'remove_videos' => 'video', 'remove_episode' => 'podcast' ) ),
			'tracking-target', 'tracking-category', 'tracking-service' => array( 'tracking' ),
			'redirects-create', 'redirects-update', 'redirects-bulk', 'redirects-auto-update' => array( 'redirects' ),
			'settings-update' => self::site_settings( (array) ( $args['changes'] ?? array() ) ),
			default => array(),
		};

		return array_values( array_unique( $found ) );
	}

	/**
	 * The module when the call carries a field other than its own switch, and does not switch it on.
	 *
	 * @param array<string, mixed> $args   The object that holds the fields.
	 * @param list<int|string>     $fields Field names that count.
	 * @param string               $switch The name of the switch field.
	 * @param string               $module The module id.
	 * @return list<string>
	 */
	private static function beyond_switch( array $args, array $fields, string $switch, string $module ): array {
		if ( true === ( $args[ $switch ] ?? null ) ) {
			return array();
		}

		foreach ( $fields as $field ) {
			if ( $field !== $switch && array_key_exists( $field, $args ) ) {
				return array( $module );
			}
		}

		return array();
	}

	/**
	 * The families of a settings patch of the news, video and podcast outputs that carry a field other than their switch.
	 *
	 * @param array<string, mixed> $args The input.
	 * @return list<string>
	 */
	private static function special_config( array $args ): array {
		$modules = array();

		foreach ( array( 'news', 'video', 'podcast' ) as $family ) {
			$part = $args[ $family ] ?? null;

			if ( is_array( $part ) ) {
				$modules = array_merge( $modules, self::beyond_switch( $part, array_keys( $part ), 'enabled', $family ) );
			}
		}

		return $modules;
	}

	/**
	 * The outputs a change of the data of one post belongs to.
	 *
	 * @param array<string, mixed>  $args The input.
	 * @param array<string, string> $map  Input field to module id.
	 * @return list<string>
	 */
	private static function special_object( array $args, array $map ): array {
		$modules = array();

		foreach ( $map as $field => $module ) {
			if ( array_key_exists( $field, $args ) && null !== $args[ $field ] && false !== $args[ $field ] && array() !== $args[ $field ] ) {
				$modules[] = $module;
			}
		}

		return $modules;
	}

	/**
	 * The modules of the site settings document whose fields a call changes (each unless the call switches it on).
	 *
	 * @param array<string, mixed> $changes The "changes" object.
	 * @return list<string>
	 */
	private static function site_settings( array $changes ): array {
		$fields = array(
			'metadata' => array( 'separator', 'title_template', 'description_template', 'home_title_template', 'home_description_template', 'description_from_content', 'noindex_author_archives', 'noindex_date_archives', 'noindex_search', 'post_types', 'taxonomies' ),
			'social'   => array( 'default_social_image', 'twitter_card' ),
			'schema'   => array( 'schema_site_type', 'schema_site_name', 'schema_site_logo_id' ),
			'sitemap'  => array( 'sitemap_authors', 'sitemap_images', 'sitemap_robots_line', 'sitemap_urls_per_file', 'sitemap_images_per_url', 'sitemap_exclude_posts', 'sitemap_exclude_terms' ),
		);
		$found  = array();

		foreach ( $fields as $module => $names ) {
			if ( true !== ( $changes[ $module . '_enabled' ] ?? null ) && array() !== array_intersect( $names, array_keys( $changes ) ) ) {
				$found[] = $module;
			}
		}

		return $found;
	}

	/**
	 * The warning sentence of one module.
	 *
	 * @param string $module The module id.
	 */
	private static function sentence( string $module ): string {
		/* translators: %s: id of a module, such as technical, social or sitemap */
		return sprintf( __( 'The "%s" module is off, so these settings are saved but have no effect on the site yet. Switch the module on first (its enabled setting, or the Modules screen).', 'magnero-seo' ), $module );
	}
}
