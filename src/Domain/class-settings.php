<?php
/**
 * Site wide settings document value object.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain;

use MagneroSEO\Domain\CustomFields\MappingException;
use MagneroSEO\Domain\CustomFields\MappingSet;
use MagneroSEO\Domain\CustomFields\Variables;

/**
 * Site wide settings document (the "magneroseo_settings" option). Always complete: anything that was
 * never set (or fails validation when read back) carries its default.
 */
final class Settings {

	/**
	 * The format of the document. Version 7 added the ACF field mapping (its switch, off by default, and the list of mappings of a registered field to a
	 * template variable, empty by default; only the alias, the field key, the type and the post types are stored, never a value of a field); version 6 had added the redirect module (its switch, off by default, and the explicit list of
	 * external hosts a redirect may go to, empty by default); version 5 had added the public identity of the site for
	 * structured data (a type, a name and a logo attachment ID, none of them set by default); version 4 had added the
	 * schema switch (off by default); version 3 had added the sitemap settings (off by default) and the per type and per
	 * taxonomy "sitemap" choice; version 2 had added the two module switches. Version 6, version 5, version 4, version 3, version 2,
	 * version 1 and the unversioned format are converted to it without losing a value (see Versioning).
	 */
	public const VERSION = 7;

	/**
	 * The most entries the list of allowed redirect hosts takes, counted on what is submitted (before anything is
	 * normalised and with every repeated entry counted). The same number as the redirect output reads at most.
	 */
	public const REDIRECT_HOSTS_MAX = 100;

	/**
	 * The most bytes a host name of that list takes (the longest name DNS allows, without a trailing dot).
	 */
	public const REDIRECT_HOST_MAX_BYTES = 253;

	/**
	 * The grammar of one host name of that list, in lower case: dot separated labels of letters and digits with inner
	 * hyphens, 1 to 63 characters each. It is the grammar the redirect output applies to the names it reads, so a name
	 * that is stored is a name that output accepts. There is no scheme, port, path, user information, wildcard or
	 * pattern in it; an IPv4 address is a host name of four numeric labels, an IPv6 address has no spelling in it.
	 */
	public const REDIRECT_HOST_PATTERN = '/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*\z/D';

	/**
	 * The most bytes of the text a form posts for that list. The text is measured before it is split: a longer one is not
	 * read at all. It leaves room for the longest list (100 names of 253 bytes and a CRLF each, 25500 bytes) and the blanks
	 * around the lines.
	 */
	public const REDIRECT_HOSTS_FORM_MAX_BYTES = 32768;

	/**
	 * The kinds of site identity the site may state: none (nothing is stated, the default), an organisation or a person.
	 */
	public const SCHEMA_SITE_TYPES = array( 'none', 'Organization', 'Person' );

	/**
	 * The most bytes the public site name takes, counted on what is submitted and again on its normalised text.
	 */
	public const SCHEMA_SITE_NAME_MAX_BYTES = 8192;

	/**
	 * The fewest and the most URLs a sitemap file may be asked to hold (any whole number in between is valid), and
	 * the default.
	 */
	public const SITEMAP_URLS_PER_FILE_MIN = 1;

	public const SITEMAP_URLS_PER_FILE_MAX = 50000;

	public const SITEMAP_URLS_PER_FILE_DEFAULT = 2000;

	/**
	 * The fewest and the most images listed for one URL (0 lists none), and the default.
	 */
	public const SITEMAP_IMAGES_PER_URL_MIN = 0;

	public const SITEMAP_IMAGES_PER_URL_MAX = 1000;

	public const SITEMAP_IMAGES_PER_URL_DEFAULT = 20;

	/**
	 * The most IDs each exclusion list takes, counted on what is submitted (before duplicates are removed).
	 */
	public const SITEMAP_EXCLUDE_LIMITS = array(
		'sitemap_exclude_posts' => 500,
		'sitemap_exclude_terms' => 200,
	);

	public const SEPARATORS = array( '-', '–', '—', '|', '·', '•', '»', '/', ':', '~' );

	public const TWITTER_CARDS = array( 'summary', 'summary_large_image' );

	/**
	 * Post types that default to noindex until a setting says otherwise.
	 */
	public const NOINDEX_BY_DEFAULT = array( 'attachment' );

	/**
	 * Creates the settings from a complete document.
	 *
	 * @param array<string, mixed> $data A complete, already normalised document.
	 */
	private function __construct( private readonly array $data ) {
	}

	/**
	 * The default settings document.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'version'                   => self::VERSION,
			'metadata_enabled'          => true,
			'social_enabled'            => true,
			'schema_enabled'            => false,
			'schema_site_type'          => 'none',
			'schema_site_name'          => '',
			'schema_site_logo_id'       => 0,
			'sitemap_enabled'           => false,
			'sitemap_authors'           => false,
			'sitemap_images'            => true,
			'sitemap_robots_line'       => true,
			'sitemap_urls_per_file'     => self::SITEMAP_URLS_PER_FILE_DEFAULT,
			'sitemap_images_per_url'    => self::SITEMAP_IMAGES_PER_URL_DEFAULT,
			'sitemap_exclude_posts'     => array(),
			'sitemap_exclude_terms'     => array(),
			'redirects_enabled'         => false,
			'redirects_allowed_hosts'   => array(),
			'acf_enabled'               => false,
			'acf_mappings'              => array(),
			'separator'                 => '-',
			'title_template'            => '{title} {page} {separator} {site_title}',
			'description_template'      => '{excerpt}',
			'home_title_template'       => '{site_title} {page}',
			'home_description_template' => '{excerpt}',
			'description_from_content'  => false,
			'noindex_author_archives'   => true,
			'noindex_date_archives'     => true,
			'noindex_search'            => true,
			'default_social_image'      => '',
			'twitter_card'              => 'summary_large_image',
			'delete_data_on_uninstall'  => false,
			'post_types'                => array(),
			'taxonomies'                => array(),
		);
	}

	/**
	 * Reads whatever is stored. Invalid or missing parts fall back to defaults; this never throws.
	 *
	 * @param mixed $raw Stored option value, any type.
	 */
	public static function from_stored( mixed $raw ): self {
		$settings = new self( self::defaults() );

		if ( ! is_array( $raw ) ) {
			return $settings;
		}

		$parsed = SettingsSchema::parse( $raw, null, null );

		return $settings->with_patch( $parsed['patch'] );
	}

	/**
	 * Applies a patch produced by SettingsSchema::parse(): null resets a scalar to its default or
	 * removes a post type / taxonomy entry or entry field; nested entries merge instead of replacing.
	 *
	 * @param array<string, mixed> $patch Patch from SettingsSchema::parse(); null values reset or remove.
	 */
	public function with_patch( array $patch ): self {
		$data     = $this->data;
		$defaults = self::defaults();

		foreach ( $patch as $key => $value ) {
			if ( 'version' === $key || ! array_key_exists( $key, $defaults ) ) {
				continue;
			}

			if ( 'post_types' === $key || 'taxonomies' === $key ) {
				foreach ( (array) $value as $slug => $entry ) {
					$current = $data[ $key ][ $slug ] ?? array();

					if ( null === $entry ) {
						unset( $data[ $key ][ $slug ] );
						continue;
					}

					foreach ( (array) $entry as $field => $field_value ) {
						if ( null === $field_value ) {
							unset( $current[ $field ] );
						} else {
							$current[ $field ] = $field_value;
						}
					}

					if ( array() === $current ) {
						unset( $data[ $key ][ $slug ] );
					} else {
						$data[ $key ][ $slug ] = $current;
					}
				}

				continue;
			}

			$data[ $key ] = $value ?? $defaults[ $key ];
		}

		ksort( $data['post_types'] );
		ksort( $data['taxonomies'] );

		return new self( $data );
	}

	/**
	 * The complete document as an array.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return $this->data;
	}

	/**
	 * The separator between title parts.
	 */
	public function separator(): string {
		return (string) $this->data['separator'];
	}

	/**
	 * The title template of singular content, archives and terms.
	 */
	public function title_template(): string {
		return (string) $this->data['title_template'];
	}

	/**
	 * The meta description template.
	 */
	public function description_template(): string {
		return (string) $this->data['description_template'];
	}

	/**
	 * The title template of the home page.
	 */
	public function home_title_template(): string {
		return (string) $this->data['home_title_template'];
	}

	/**
	 * The meta description template of the home page.
	 */
	public function home_description_template(): string {
		return (string) $this->data['home_description_template'];
	}

	/**
	 * Whether a missing description is taken from the content.
	 */
	public function description_from_content(): bool {
		return (bool) $this->data['description_from_content'];
	}

	/**
	 * Whether the metadata module (title, description, robots and canonical output) is switched on.
	 */
	public function metadata_enabled(): bool {
		return (bool) $this->data['metadata_enabled'];
	}

	/**
	 * Whether the social module (Open Graph and Twitter card output) is switched on.
	 */
	public function social_enabled(): bool {
		return (bool) $this->data['social_enabled'];
	}

	/**
	 * Whether the schema module (JSON-LD structured data output) is switched on. Off unless a stored value says true.
	 */
	public function schema_enabled(): bool {
		return true === $this->data['schema_enabled'];
	}

	/**
	 * What the site states about itself in structured data: "Organization", "Person", or "none" (the default, also what
	 * anything that is not exactly one of the three reads as). A chosen type keeps the name and the logo that are stored,
	 * and "none" does not clear them: they are preferences, whether they are used is up to the output.
	 *
	 * @return 'none'|'Organization'|'Person'
	 */
	public function schema_site_type(): string {
		$type = $this->data['schema_site_type'];

		return 'Organization' === $type || 'Person' === $type ? $type : 'none';
	}

	/**
	 * The public name of the organisation or person, exactly as it was stored: empty when none was given. There is no
	 * fallback to a user here; the output (SiteOwner) names an Organization without a name after the site title, a Person never.
	 */
	public function schema_site_name(): string {
		$name = $this->data['schema_site_name'];

		return is_string( $name ) ? $name : '';
	}

	/**
	 * The media library ID of the logo attachment: 0 when there is none. Only a real non-negative integer counts. The ID
	 * is a preference, whether the attachment is usable is checked where it is read.
	 */
	public function schema_site_logo_id(): int {
		$id = $this->data['schema_site_logo_id'];

		return is_int( $id ) && $id >= 0 ? $id : 0;
	}

	/**
	 * Whether the sitemap module is switched on. Off unless a stored value says true.
	 */
	public function sitemap_enabled(): bool {
		return true === $this->data['sitemap_enabled'];
	}

	/**
	 * Whether the author archives are offered to the sitemap (they still need to pass the author archive policy).
	 */
	public function sitemap_authors(): bool {
		return true === $this->data['sitemap_authors'];
	}

	/**
	 * Whether the sitemap lists the images of the content.
	 */
	public function sitemap_images(): bool {
		return false !== $this->data['sitemap_images'];
	}

	/**
	 * Whether robots.txt names the sitemap.
	 */
	public function sitemap_robots_line(): bool {
		return false !== $this->data['sitemap_robots_line'];
	}

	/**
	 * How many URLs a sitemap file is asked to hold, 1 to 50000.
	 */
	public function sitemap_urls_per_file(): int {
		return (int) $this->data['sitemap_urls_per_file'];
	}

	/**
	 * How many images are listed for one URL, 0 to 1000.
	 */
	public function sitemap_images_per_url(): int {
		return (int) $this->data['sitemap_images_per_url'];
	}

	/**
	 * The post IDs that are kept out of the sitemap: positive, without duplicates, in ascending order.
	 *
	 * @return list<int>
	 */
	public function sitemap_excluded_posts(): array {
		return $this->id_list( 'sitemap_exclude_posts' );
	}

	/**
	 * The term IDs that are kept out of the sitemap: positive, without duplicates, in ascending order.
	 *
	 * @return list<int>
	 */
	public function sitemap_excluded_terms(): array {
		return $this->id_list( 'sitemap_exclude_terms' );
	}

	/**
	 * Whether the redirect module is switched on. Off unless a stored value is exactly true: the module registry takes a module
	 * without a switch for an enabled one, so this is the one answer to hand it as the switch of "redirects", never an absent
	 * entry.
	 */
	public function redirects_enabled(): bool {
		return true === $this->data['redirects_enabled'];
	}

	/**
	 * The external hosts a redirect may go to, lower case, in the order they were stored, repeated entries included: empty
	 * when there are none. The list counts as a whole: when anything in it is not a text, none of it is given, so a damaged
	 * list never leaves a part of the permission behind. Whether a name is a host name is decided where the list is
	 * validated (SettingsSchema), not here.
	 *
	 * @return list<string>
	 */
	public function redirects_allowed_hosts(): array {
		$stored = $this->data['redirects_allowed_hosts'];

		if ( ! is_array( $stored ) || ! array_is_list( $stored ) ) {
			return array();
		}

		$hosts = array();

		foreach ( $stored as $host ) {
			if ( ! is_string( $host ) ) {
				return array();
			}

			$hosts[] = $host;
		}

		return $hosts;
	}

	/**
	 * Whether the ACF field mapping is switched on. Off unless a stored value is exactly true. Switching it off keeps the mappings and every template that
	 * uses their variables: it only stops every field value from being read.
	 */
	public function acf_enabled(): bool {
		return true === $this->data['acf_enabled'];
	}

	/**
	 * The registered mappings of ACF fields to template variables. The list counts as a whole: a stored list that is not valid gives none, so a damaged list
	 * never leaves a part of the registry behind. The registry is a list of names, not of values.
	 */
	public function acf_mappings(): MappingSet {
		try {
			return MappingSet::from_list( $this->data['acf_mappings'] ?? array() );
		} catch ( MappingException ) {
			return MappingSet::none();
		}
	}

	/**
	 * Whether the values of ACF fields can reach an output at all: the switch is on and at least one mapping is registered. A result that was made while this
	 * is true may hold a value of a field, which no cache of the product can see change, so it must not be kept for reuse.
	 */
	public function acf_active(): bool {
		return $this->acf_enabled() && 0 < $this->acf_mappings()->count();
	}

	/**
	 * The names of the template variables of the registered mappings, with their prefix ("acf_hero"): all of them, or only those of the mappings whose scope
	 * holds the post type. They stay registered while the switch is off; whether a value is read is a question of acf_enabled().
	 *
	 * @param string|null $post_type Post type that narrows the list, null for the global registry.
	 *
	 * @return list<string>
	 */
	public function acf_tokens( ?string $post_type = null ): array {
		return Variables::names( $this->acf_mappings(), $post_type );
	}

	/**
	 * Whether author archives are noindex.
	 */
	public function noindex_author_archives(): bool {
		return (bool) $this->data['noindex_author_archives'];
	}

	/**
	 * Whether date archives are noindex.
	 */
	public function noindex_date_archives(): bool {
		return (bool) $this->data['noindex_date_archives'];
	}

	/**
	 * Whether search results are noindex.
	 */
	public function noindex_search(): bool {
		return (bool) $this->data['noindex_search'];
	}

	/**
	 * The fallback social image URL, empty when there is none.
	 */
	public function default_social_image(): string {
		return (string) $this->data['default_social_image'];
	}

	/**
	 * The Twitter card type.
	 */
	public function twitter_card(): string {
		return (string) $this->data['twitter_card'];
	}

	/**
	 * Whether deleting the plugin may also delete its data. Off unless explicitly turned on.
	 */
	public function delete_data_on_uninstall(): bool {
		return true === $this->data['delete_data_on_uninstall'];
	}

	/**
	 * The own template of a post type, empty when the global one applies.
	 *
	 * @param string                $post_type Post type slug.
	 * @param 'title'|'description' $kind      Which template: title or description.
	 * @return string Empty when the post type has no own template (the global one applies).
	 */
	public function post_type_template( string $post_type, string $kind ): string {
		return (string) ( $this->data['post_types'][ $post_type ][ $kind . '_template' ] ?? '' );
	}

	/**
	 * Whether a post type is noindex.
	 *
	 * @param string $post_type Post type slug.
	 */
	public function post_type_noindex( string $post_type ): bool {
		return (bool) ( $this->data['post_types'][ $post_type ]['noindex'] ?? in_array( $post_type, self::NOINDEX_BY_DEFAULT, true ) );
	}

	/**
	 * The own template of a taxonomy, empty when the global one applies.
	 *
	 * @param string                $taxonomy Taxonomy slug.
	 * @param 'title'|'description' $kind     Which template: title or description.
	 */
	public function taxonomy_template( string $taxonomy, string $kind ): string {
		return (string) ( $this->data['taxonomies'][ $taxonomy ][ $kind . '_template' ] ?? '' );
	}

	/**
	 * Whether a taxonomy is noindex.
	 *
	 * @param string $taxonomy Taxonomy slug.
	 */
	public function taxonomy_noindex( string $taxonomy ): bool {
		return (bool) ( $this->data['taxonomies'][ $taxonomy ]['noindex'] ?? false );
	}

	/**
	 * The sitemap choice of a post type: true to list it, false to keep it out, null when nothing was chosen (the
	 * default applies, which the sitemap itself decides).
	 *
	 * @param string $post_type Post type slug.
	 */
	public function post_type_sitemap( string $post_type ): ?bool {
		$value = $this->data['post_types'][ $post_type ]['sitemap'] ?? null;

		return is_bool( $value ) ? $value : null;
	}

	/**
	 * The sitemap choice of a taxonomy: true to list it, false to keep it out, null when nothing was chosen.
	 *
	 * @param string $taxonomy Taxonomy slug.
	 */
	public function taxonomy_sitemap( string $taxonomy ): ?bool {
		$value = $this->data['taxonomies'][ $taxonomy ]['sitemap'] ?? null;

		return is_bool( $value ) ? $value : null;
	}

	/**
	 * One of the stored ID lists, as whole numbers.
	 *
	 * @param string $key Setting key of the list.
	 * @return list<int>
	 */
	private function id_list( string $key ): array {
		$ids = array();

		foreach ( (array) $this->data[ $key ] as $id ) {
			if ( is_int( $id ) ) {
				$ids[] = $id;
			}
		}

		return $ids;
	}
}
