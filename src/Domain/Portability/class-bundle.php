<?php
/**
 * The versioned settings file: what it holds, what it never holds, and the strict reading of one.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Portability;

use MagneroSEO\Domain\Commerce\CommercePrefs;
use MagneroSEO\Domain\Local\LocalPrefs;
use MagneroSEO\Domain\NotFound\MonitorSettings;
use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Domain\Schema\Advanced\Limits;
use MagneroSEO\Domain\Schema\Advanced\Template;
use MagneroSEO\Domain\Schema\Advanced\TemplateDocument;
use MagneroSEO\Domain\Settings;
use MagneroSEO\Domain\SettingsSchema;

/**
 * The settings file (MIG07): one JSON text of a fixed shape, made by an export and read by an import.
 *
 *     { "format": "magneroseo-bundle", "version": 1 or 2, "part": 1, "exported_at": "...", "sections": { ... } }
 *
 * The VERSION of the file says which sections it may hold. Version 1 is what this module first wrote: the six sections below as "settings" to "redirects". Version 2 adds
 * three sections (technical_prefs, crawler_prefs, special_sitemaps_prefs: see ModulePrefs) and holds every section of version 1 unchanged. A file that holds none of the three
 * is written as version 1, byte for byte as before, so a release that only reads version 1 still reads it; a file that holds any of them is written as version 2, and a
 * release that only reads version 1 refuses it as a version it does not read (BUNDLE_VERSION) and changes nothing. This release reads both; a file that says version 1 and
 * carries a section of version 2 is refused as invalid (a version 1 file never held one), and a version above 2 is refused as a version this release does not read.
 *
 * What it can hold is a FIXED allowlist of sections, each one a document of the product that a person configures (never a name chosen by the file):
 *
 *  - settings: the settings of the site (titles, templates, noindex choices, the module switches, the sitemap, the redirect module switch). The identity of
 *    the site (its type, its name, its logo) is NEVER copied: it is the identity of the site it was entered for, and a file that carries it has it left
 *    out and reported. Four more settings are never copied either, because they are the recipient site's own decision or mean something only on the site
 *    they were made on: the choice to delete the data at uninstall, the two lists of excluded IDs, the default social image (an address on the source site)
 *    and the list of hosts a redirect may reach (a security allowlist).
 *  - notfound: the settings of the 404 monitor;
 *  - local_prefs and commerce_prefs: the preferences of the Local SEO and the shop SEO modules (their switches and choices; not the business locations);
 *  - schema_templates: the template library of the advanced schema (placeholders, never the data of a post);
 *  - redirects: a list of redirect rules in the words of the rule service (at most one operation's worth; a site with more exports them in parts);
 *  - technical_prefs, crawler_prefs, special_sitemaps_prefs (version 2): the PORTABLE choices of the technical module, the link checker and the news, video and podcast outputs, a
 *    projection of each stored document, never the document: the switches of the modules, the verification codes, the identity of the publication and of the podcast channel, and
 *    the revision, epoch and queue of the link checker stay with the site they belong to (ModulePrefs says which fields travel and how they are merged).
 *
 * What it never holds and never reads: a secret, a token, an application password, an MCP credential, the connections (their vault, their configuration,
 * their pending authorization), the IndexNow key and queue, the queue of the analysis, the audit, the link graph, the history of this module, the caches,
 * the role policy, the business locations, or anything of another plugin. A file that carries a key or a value that looks like a secret is refused as a
 * whole (BUNDLE_SECRET), never cleaned.
 *
 * Reading is strict and ALL-OR-NOTHING: parse() judges the whole file (its size, its encoding, its format word, its version, every key of the top level, every
 * section name, every document with the strict reader of the module that owns it) and returns either every section or the first issues. A version this
 * release does not read is refused with Code::BUNDLE_VERSION and nothing is guessed. Nothing is read from or written to any place here.
 */
final class Bundle {

	public const FORMAT = 'magneroseo-bundle';

	/**
	 * The newest version of a file this release reads and writes, and the first one (which it still reads, and still writes for a file that needs nothing newer).
	 */
	public const VERSION        = 2;
	public const VERSION_LEGACY = 1;

	public const SECTION_SETTINGS  = 'settings';
	public const SECTION_NOTFOUND  = 'notfound';
	public const SECTION_LOCAL     = 'local_prefs';
	public const SECTION_COMMERCE  = 'commerce_prefs';
	public const SECTION_TECHNICAL = 'technical_prefs';
	public const SECTION_CRAWLER   = 'crawler_prefs';
	public const SECTION_SPECIAL   = 'special_sitemaps_prefs';
	public const SECTION_TEMPLATES = 'schema_templates';
	public const SECTION_REDIRECTS = 'redirects';

	/**
	 * The sections a file of version 1 may hold, in the order a file lists them.
	 */
	public const LEGACY_SECTIONS = array( self::SECTION_SETTINGS, self::SECTION_NOTFOUND, self::SECTION_LOCAL, self::SECTION_COMMERCE, self::SECTION_TEMPLATES, self::SECTION_REDIRECTS );

	/**
	 * The sections that version 2 adds: the portable preferences of three more modules (see ModulePrefs).
	 */
	public const MODULE_SECTIONS = array( self::SECTION_TECHNICAL, self::SECTION_CRAWLER, self::SECTION_SPECIAL );

	/**
	 * Every section of version 2, in the order a file lists them (the redirect rules last).
	 */
	public const SECTIONS = array( self::SECTION_SETTINGS, self::SECTION_NOTFOUND, self::SECTION_LOCAL, self::SECTION_COMMERCE, self::SECTION_TECHNICAL, self::SECTION_CRAWLER, self::SECTION_SPECIAL, self::SECTION_TEMPLATES, self::SECTION_REDIRECTS );

	/**
	 * The option each document section is stored in (the names are those of the register of owned data).
	 */
	public const OPTIONS = array(
		self::SECTION_SETTINGS  => OwnedData::OPTION_SETTINGS,
		self::SECTION_NOTFOUND  => OwnedData::OPTION_NOTFOUND_SETTINGS,
		self::SECTION_LOCAL     => OwnedData::OPTION_LOCAL_PREFS,
		self::SECTION_COMMERCE  => OwnedData::OPTION_COMMERCE_PREFS,
		self::SECTION_TECHNICAL => OwnedData::OPTION_TECHNICAL_SETTINGS,
		self::SECTION_CRAWLER   => OwnedData::OPTION_CRAWLER_CONFIG,
		self::SECTION_SPECIAL   => OwnedData::OPTION_SPECIAL_SITEMAPS_CONFIG,
		self::SECTION_TEMPLATES => OwnedData::OPTION_SCHEMA_TEMPLATES,
	);

	/**
	 * The settings of the identity of the site: never copied from a file.
	 */
	public const IDENTITY_KEYS = array( 'schema_site_type', 'schema_site_name', 'schema_site_logo_id' );

	/**
	 * The settings that are never copied, because they are the decision of the site they are on or mean something only there.
	 */
	public const NOT_COPIED_KEYS = array( 'delete_data_on_uninstall', 'sitemap_exclude_posts', 'sitemap_exclude_terms', 'default_social_image', 'redirects_allowed_hosts' );

	/**
	 * The most issues a reading reports and the most notes it keeps.
	 */
	private const ISSUES_MAX = 12;
	private const NOTES_MAX  = 40;

	/**
	 * A key whose name says it holds a secret.
	 */
	private const SECRET_KEY = '/(?:secret|token|passw(?:or)?d|passphrase|api[_\-]?key|private[_\-]?key|credential|bearer|authorization|cookie|nonce|\bsalt\b)/i';

	/**
	 * The shapes of a value that is a secret whatever its key is called: a bearer or private key block, a JSON web token, an application password (six groups
	 * of four letters or digits), and the prefixes of the tokens and keys of Google.
	 */
	private const SECRET_VALUES = array(
		'/^Bearer\s+\S{8,}/i',
		'/-----BEGIN [A-Z ]*(?:PRIVATE KEY|CERTIFICATE)-----/',
		'/^eyJ[A-Za-z0-9_\-]{6,}\.[A-Za-z0-9_\-]{6,}\.[A-Za-z0-9_\-]*$/',
		'/^[A-Za-z0-9]{4}(?: [A-Za-z0-9]{4}){5}$/',
		'/^(?:ya29\.|1\/\/|GOCSPX-|AIza)[A-Za-z0-9_\-\.\/]{10,}$/',
	);

	/**
	 * The names of the options a settings file may write, in full.
	 *
	 * @return list<string>
	 */
	public static function allowed_options(): array {
		return array_values( self::OPTIONS );
	}

	/**
	 * The names of those options that the product keeps autoloaded (the small preference documents that are read at every boot).
	 *
	 * @return list<string>
	 */
	public static function autoloaded_options(): array {
		return array( OwnedData::OPTION_SETTINGS, OwnedData::OPTION_NOTFOUND_SETTINGS, OwnedData::OPTION_LOCAL_PREFS, OwnedData::OPTION_COMMERCE_PREFS, OwnedData::OPTION_TECHNICAL_SETTINGS, OwnedData::OPTION_CRAWLER_CONFIG, OwnedData::OPTION_SPECIAL_SITEMAPS_CONFIG );
	}

	/**
	 * The version a file that holds these sections needs: 1 while it holds nothing that version 2 added (so the file is the one this module always wrote), else 2.
	 *
	 * @param array<int, string> $names The names of the sections.
	 *
	 * @phpstan-param list<string> $names
	 */
	public static function version_for( array $names ): int {
		return array() === array_intersect( $names, self::MODULE_SECTIONS ) ? self::VERSION_LEGACY : self::VERSION;
	}

	/**
	 * Whether the stored form of a section is PHP-serialized (the settings and the 404 monitor, which the product saves with update_option()); the others are
	 * canonical JSON texts.
	 *
	 * @param string $section One of SECTIONS.
	 */
	public static function is_serialized( string $section ): bool {
		return in_array( $section, array( self::SECTION_SETTINGS, self::SECTION_NOTFOUND ), true );
	}

	/**
	 * The settings document of the site as a file holds it: every setting except the ones that are never copied.
	 *
	 * @param Settings $settings The settings.
	 * @return array<string, mixed>
	 */
	public static function settings_for_file( Settings $settings ): array {
		return array_diff_key( $settings->to_array(), array_flip( array_merge( self::IDENTITY_KEYS, self::NOT_COPIED_KEYS ) ) );
	}

	/**
	 * The text of a file. Its version is the lowest one that can say what it holds (version_for()): a file without a section of version 2 is exactly what version 1 always wrote.
	 *
	 * @param array<string, mixed> $sections The sections, by name, each already in its file form.
	 * @param int                  $part     The number of this file when a job needed several (from 1).
	 * @param string               $at       The time the file was made, as UTC text; informational only (a reading ignores it).
	 */
	public static function to_json( array $sections, int $part, string $at ): ?string {
		$ordered = array();

		foreach ( self::SECTIONS as $name ) {
			if ( array_key_exists( $name, $sections ) ) {
				$ordered[ $name ] = $sections[ $name ];
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure PHP writer of the domain (no WordPress call there); it must fail closed instead of retrying on a sanitised copy.
		$json = json_encode(
			array(
				'format'      => self::FORMAT,
				'version'     => self::version_for( array_keys( $ordered ) ),
				'part'        => max( 1, $part ),
				'exported_at' => $at,
				'sections'    => $ordered,
			),
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_PRETTY_PRINT
		);

		return false === $json || strlen( $json ) > Capacity::BUNDLE_BYTES ? null : $json;
	}

	/**
	 * Reads a file as a whole.
	 *
	 * @param string             $text          The text of the file (a UTF-8 byte order mark is ignored).
	 * @param array<int, string> $post_types    The post types this site handles.
	 * @param array<int, string> $taxonomies    The taxonomies this site handles.
	 * @param list<string>|null  $special_types The post types a news sitemap, a video sitemap or a podcast feed of this site may read (registered, viewable, supported); null for the post types this site handles.
	 * @return array{ok: bool, code: string, issues: list<array{path: string, code: string}>, version: int, part: int, sections: array<string, mixed>, notes: list<Loss>} On success "sections" holds, by name: for "settings" the PATCH of settings (as SettingsSchema::parse() makes it, with what is never copied and what this site does not handle left out, and noted), for the three sections of version 2 the PATCH of the portable fields as the module normalised them (ModulePrefs), for the other documents the complete normalised document, for "redirects" the list of canonical rule definitions.
	 *
	 * @phpstan-param list<string> $post_types
	 * @phpstan-param list<string> $taxonomies
	 */
	public static function parse( string $text, array $post_types, array $taxonomies, ?array $special_types = null ): array {
		if ( str_starts_with( $text, "\xEF\xBB\xBF" ) ) {
			$text = substr( $text, 3 );
		}

		if ( '' === $text || strlen( $text ) > Capacity::BUNDLE_BYTES || ! mb_check_encoding( $text, 'UTF-8' ) ) {
			return self::refused( Code::BUNDLE_INVALID, array( self::issue( '', 'size_or_encoding' ) ) );
		}

		$data = json_decode( $text, true, 16 );

		if ( ! is_array( $data ) || array_is_list( $data ) ) {
			return self::refused( Code::BUNDLE_INVALID, array( self::issue( '', 'not_an_object' ) ) );
		}

		$secret = self::secret_path( $data );

		if ( null !== $secret ) {
			return self::refused( Code::BUNDLE_SECRET, array( self::issue( $secret, 'secret' ) ) );
		}

		if ( ( $data['format'] ?? null ) !== self::FORMAT ) {
			return self::refused( Code::BUNDLE_INVALID, array( self::issue( 'format', 'wrong_format' ) ) );
		}

		$version = $data['version'] ?? null;

		if ( ! is_int( $version ) || $version < 1 ) {
			return self::refused( Code::BUNDLE_INVALID, array( self::issue( 'version', 'invalid_type' ) ) );
		}

		if ( $version > self::VERSION ) {
			return self::refused( Code::BUNDLE_VERSION, array( self::issue( 'version', 'unknown_version' ) ) );
		}

		$issues = array();
		$notes  = array();

		foreach ( array_keys( $data ) as $key ) {
			if ( ! in_array( $key, array( 'format', 'version', 'part', 'exported_at', 'sections' ), true ) ) {
				$issues[] = self::issue( self::name( $key ), 'unknown_key' );
			}
		}

		$part = $data['part'] ?? 1;

		if ( ! is_int( $part ) || $part < 1 || $part > 1000 ) {
			$issues[] = self::issue( 'part', 'invalid_type' );
			$part     = 1;
		}

		if ( isset( $data['exported_at'] ) && ( ! is_string( $data['exported_at'] ) || strlen( $data['exported_at'] ) > 40 ) ) {
			$issues[] = self::issue( 'exported_at', 'invalid_type' );
		}

		$raw = $data['sections'] ?? null;

		if ( ! is_array( $raw ) || array() === $raw || array_is_list( $raw ) ) {
			$issues[] = self::issue( 'sections', 'invalid_type' );

			return self::refused( Code::BUNDLE_INVALID, $issues );
		}

		$sections = array();
		$usable   = $special_types ?? $post_types;

		foreach ( $raw as $name => $value ) {
			if ( ! in_array( $name, self::SECTIONS, true ) ) {
				$issues[] = self::issue( 'sections.' . self::name( $name ), 'unknown_section' );

				continue;
			}

			// A file that says version 1 never held a section of version 2: it is not a file of either version, and nothing of it is read.
			if ( self::VERSION_LEGACY === $version && in_array( $name, self::MODULE_SECTIONS, true ) ) {
				$issues[] = self::issue( 'sections.' . self::name( $name ), 'section_of_newer_version' );

				continue;
			}

			$read = match ( $name ) {
				self::SECTION_SETTINGS => self::settings_section( $value, $post_types, $taxonomies, $issues, $notes ),
				self::SECTION_NOTFOUND => self::notfound_section( $value, $issues ),
				self::SECTION_LOCAL => self::prefs_section( $name, $value, LocalPrefs::VERSION, static fn ( array $input ): ?array => self::local( $input ), $issues ),
				self::SECTION_COMMERCE => self::prefs_section( $name, $value, CommercePrefs::VERSION, static fn ( array $input ): ?array => self::commerce( $input ), $issues ),
				self::SECTION_TECHNICAL => ModulePrefs::read_technical( $value, $issues, $notes ),
				self::SECTION_CRAWLER => ModulePrefs::read_crawler( $value, $issues, $notes ),
				self::SECTION_SPECIAL => ModulePrefs::read_special( $value, $usable, $issues, $notes ),
				self::SECTION_TEMPLATES => self::templates_section( $value, $issues ),
				default => self::redirects_section( $value, $issues ),
			};

			if ( null !== $read ) {
				$sections[ (string) $name ] = $read;
			}
		}

		if ( array() !== $issues ) {
			$code = array_filter( $issues, static fn ( array $issue ): bool => 'unknown_version' === $issue['code'] ) ? Code::BUNDLE_VERSION : Code::BUNDLE_INVALID;

			return self::refused( $code, $issues );
		}

		return array(
			'ok'       => true,
			'code'     => '',
			'issues'   => array(),
			'version'  => $version,
			'part'     => $part,
			'sections' => $sections,
			'notes'    => array_slice( $notes, 0, self::NOTES_MAX ),
		);
	}

	/**
	 * The settings section: a patch of settings, with the identity and the settings that are never copied left out (and noted), and the entries of post
	 * types and taxonomies this site does not handle left out (and noted); the rest judged by the strict schema of the settings.
	 *
	 * @param mixed                                   $raw        The section as decoded.
	 * @param array<int, string>                      $post_types The post types this site handles.
	 * @param array<int, string>                      $taxonomies The taxonomies this site handles.
	 * @param list<array{path: string, code: string}> $issues     The issues so far (appended to).
	 * @param array<int, Loss>                        $notes      The notes so far (appended to).
	 * @return array<string, mixed>|null
	 *
	 * @phpstan-param list<string> $post_types
	 * @phpstan-param list<string> $taxonomies
	 * @phpstan-param list<Loss>   $notes
	 */
	private static function settings_section( mixed $raw, array $post_types, array $taxonomies, array &$issues, array &$notes ): ?array {
		if ( ! is_array( $raw ) || ( array() !== $raw && array_is_list( $raw ) ) ) {
			$issues[] = self::issue( 'sections.settings', 'invalid_type' );

			return null;
		}

		$input = $raw;

		if ( array_key_exists( 'version', $input ) ) {
			if ( Settings::VERSION !== $input['version'] ) {
				$issues[] = self::issue( 'sections.settings.version', 'unknown_version' );

				return null;
			}

			unset( $input['version'] );
		}

		foreach ( self::IDENTITY_KEYS as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				unset( $input[ $key ] );
				$notes[] = new Loss( Code::SETTING_IDENTITY, $key );
			}
		}

		foreach ( self::NOT_COPIED_KEYS as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				unset( $input[ $key ] );
				$notes[] = new Loss( Code::SETTING_UNSUPPORTED, $key, 'not_copied' );
			}
		}

		foreach ( array(
			'post_types' => $post_types,
			'taxonomies' => $taxonomies,
		) as $group => $known ) {
			if ( ! isset( $input[ $group ] ) || ! is_array( $input[ $group ] ) ) {
				continue;
			}

			foreach ( array_keys( $input[ $group ] ) as $slug ) {
				if ( ! in_array( (string) $slug, $known, true ) ) {
					unset( $input[ $group ][ $slug ] );
					$notes[] = new Loss( Code::UNSUPPORTED_FIELD, substr( $group . '.' . (string) $slug, 0, Loss::FIELD_MAX ), 'not_registered' );
				}
			}
		}

		$parsed = SettingsSchema::parse( $input, $post_types, $taxonomies );

		foreach ( $parsed['issues'] as $issue ) {
			$issues[] = self::issue( 'sections.settings.' . $issue->path, $issue->code );
		}

		return array() === $parsed['issues'] ? $parsed['patch'] : null;
	}

	/**
	 * The 404 monitor section: the complete document that the strict reader of the monitor makes of it (what the file does not say is the default).
	 * Two formats of the document are read (MonitorSettings::VERSIONS): version 1, the closed key set the section always had, and version 2, the same keys
	 * and ignore_paths. A section that says version 1 and carries ignore_paths is refused ("unknown_key"): version 1 has no such key, so it is never read as
	 * an empty list. A section of any other version is "unknown_version" and nothing of it is read, and an unknown key is refused by the monitor parser at
	 * either version, so a field this build does not know is never read as empty. A section that does not say its version is read by its keys. What is
	 * returned is what the monitor writes for those settings (MonitorSettings::to_array()): version 1 without ignore_paths while no address is ignored,
	 * version 2 with the list otherwise.
	 *
	 * @param mixed                                   $raw    The section as decoded.
	 * @param list<array{path: string, code: string}> $issues The issues so far (appended to).
	 * @return array<string, mixed>|null
	 */
	private static function notfound_section( mixed $raw, array &$issues ): ?array {
		$said  = is_array( $raw ) && array_key_exists( 'version', $raw ) ? $raw['version'] : null;
		$input = self::document_input( 'sections.notfound', $raw, in_array( $said, MonitorSettings::VERSIONS, true ) ? $said : MonitorSettings::VERSION, $issues );

		if ( null === $input ) {
			return null;
		}

		if ( MonitorSettings::LEGACY_VERSION === $said && array_key_exists( 'ignore_paths', $input ) ) {
			$issues[] = self::issue( 'sections.notfound.ignore_paths', 'unknown_key' );

			return null;
		}

		$parsed = MonitorSettings::parse( $input );

		foreach ( $parsed['issues'] as $issue ) {
			$issues[] = self::issue( 'sections.notfound.' . $issue->path, $issue->code );
		}

		return array() === $parsed['issues'] ? $parsed['settings']->to_array() : null;
	}

	/**
	 * A preferences section (the Local SEO or the shop SEO module).
	 *
	 * @param string                                                         $name    The section.
	 * @param mixed                                                          $raw     The section as decoded.
	 * @param int                                                            $version The version of the document of the module.
	 * @param callable(array<array-key, mixed>): (array<string, mixed>|null) $read The strict reader of the module (null when it refuses the input).
	 * @param list<array{path: string, code: string}>                        $issues  The issues so far (appended to).
	 * @return array<string, mixed>|null
	 */
	private static function prefs_section( string $name, mixed $raw, int $version, callable $read, array &$issues ): ?array {
		$input = self::document_input( 'sections.' . $name, $raw, $version, $issues );

		if ( null === $input ) {
			return null;
		}

		$doc = $read( $input );

		if ( null === $doc ) {
			$issues[] = self::issue( 'sections.' . $name, 'invalid_value' );
		}

		return $doc;
	}

	/**
	 * The Local SEO preferences of an input, null when the module refuses it.
	 *
	 * @param array<array-key, mixed> $input The input without its version.
	 * @return array<string, mixed>|null
	 */
	private static function local( array $input ): ?array {
		$read = LocalPrefs::from_input( $input );

		return null === $read['prefs'] ? null : $read['prefs']->to_array();
	}

	/**
	 * The shop SEO preferences of an input, null when the module refuses it.
	 *
	 * @param array<array-key, mixed> $input The input without its version.
	 * @return array<string, mixed>|null
	 */
	private static function commerce( array $input ): ?array {
		$read = CommercePrefs::from_input( $input );

		return null === $read['prefs'] ? null : $read['prefs']->to_array();
	}

	/**
	 * The template library section: a current document of the advanced schema, exactly as its own reader reads it.
	 *
	 * @param mixed                                   $raw    The section as decoded.
	 * @param list<array{path: string, code: string}> $issues The issues so far (appended to).
	 * @return array<string, mixed>|null
	 */
	private static function templates_section( mixed $raw, array &$issues ): ?array {
		if ( ! is_array( $raw ) || ( array() !== $raw && array_is_list( $raw ) ) ) {
			$issues[] = self::issue( 'sections.schema_templates', 'invalid_type' );

			return null;
		}

		if ( is_int( $raw['v'] ?? null ) && $raw['v'] > Limits::DOCUMENT_VERSION ) {
			$issues[] = self::issue( 'sections.schema_templates.v', 'unknown_version' );

			return null;
		}

		// The templates of a file are NEW data. The reader of the stored library below keeps what is stored and drops a placeholder it does not know, so a name that is no placeholder at all
		// ("{custom1}") would be erased from the file before anything judges it: each template is read strictly from the RAW text first, and a name that is neither one of the seven nor
		// shaped like a variable of a mapping refuses the file. Whether a variable-shaped name is REGISTERED is judged later against the registry the site will have (BundleService).
		$names  = self::variables_spelled( $raw );
		$groups = 2 === ( $raw['v'] ?? 1 );
		$bad    = false;

		foreach ( is_array( $raw['templates'] ?? null ) ? $raw['templates'] : array() as $position => $template ) {
			$strict = Template::read( $template, 'sections.schema_templates.templates.' . (string) $position, true, $groups, $names );

			foreach ( $strict['issues'] as $found ) {
				if ( 'unknown_token' === $found->code && count( $issues ) < 12 ) {
					$issues[] = self::issue( $found->path, 'unknown_token' );
					$bad      = true;
				}
			}
		}

		if ( $bad ) {
			return null;
		}

		$read = TemplateDocument::from_array( $raw );

		if ( TemplateDocument::CURRENT !== $read['state'] ) {
			$issues[] = self::issue( 'sections.schema_templates', 'invalid_value' );

			return null;
		}

		return $read['document']->to_array();
	}

	/**
	 * The names of the form {acf_...} (the exact shape of a variable of a mapping) that the texts of a decoded value spell, once each.
	 *
	 * @param mixed $value A decoded value.
	 * @param int   $depth How deep the value is.
	 * @return array<int, string>
	 */
	private static function variables_spelled( mixed $value, int $depth = 0 ): array {
		if ( is_string( $value ) ) {
			return false !== preg_match_all( '/\{(acf_[a-z][a-z0-9_]{0,31})\}/', $value, $found ) ? $found[1] : array();
		}

		if ( ! is_array( $value ) || $depth > 14 ) {
			return array();
		}

		$names = array();

		foreach ( $value as $item ) {
			$names = array_merge( $names, self::variables_spelled( $item, $depth + 1 ) );
		}

		return array_values( array_unique( $names ) );
	}

	/**
	 * The redirects section: a list of rule definitions, each exactly the ten fields of the rule service with their types (whether the rule is valid is
	 * judged later by the rule domain, one rule at a time, in the preview).
	 *
	 * @param mixed                                   $raw    The section as decoded.
	 * @param list<array{path: string, code: string}> $issues The issues so far (appended to).
	 * @return list<array<string, mixed>>|null
	 */
	private static function redirects_section( mixed $raw, array &$issues ): ?array {
		if ( ! is_array( $raw ) || ( array() !== $raw && ! array_is_list( $raw ) ) ) {
			$issues[] = self::issue( 'sections.redirects', 'invalid_type' );

			return null;
		}

		if ( count( $raw ) > Capacity::REDIRECTS_PER_OPERATION ) {
			$issues[] = self::issue( 'sections.redirects', 'too_many' );

			return null;
		}

		$rules = array();

		foreach ( $raw as $position => $rule ) {
			$definition = is_array( $rule ) ? RuleDefinition::from_text( Canon::encode( $rule ) ) : null;

			if ( null === $definition ) {
				$issues[] = self::issue( 'sections.redirects.' . (string) $position, 'invalid_value' );

				continue;
			}

			$rules[] = $definition;
		}

		return $rules;
	}

	/**
	 * The input of a document section without its version, null (and an issue) when it is not an object or its version is not the one of this release.
	 *
	 * @param string                                  $path    The path of the section, for the issues.
	 * @param mixed                                   $raw     The section as decoded.
	 * @param int                                     $version The version of the document of the module.
	 * @param list<array{path: string, code: string}> $issues  The issues so far (appended to).
	 * @return array<array-key, mixed>|null
	 */
	private static function document_input( string $path, mixed $raw, int $version, array &$issues ): ?array {
		if ( ! is_array( $raw ) || ( array() !== $raw && array_is_list( $raw ) ) ) {
			$issues[] = self::issue( $path, 'invalid_type' );

			return null;
		}

		if ( array_key_exists( 'version', $raw ) ) {
			if ( $version !== $raw['version'] ) {
				$issues[] = self::issue( $path . '.version', 'unknown_version' );

				return null;
			}

			unset( $raw['version'] );
		}

		return $raw;
	}

	/**
	 * The path of the first key or value of a decoded file that is, or looks like, a secret; null when there is none.
	 *
	 * @param mixed  $value The decoded value.
	 * @param string $path  The path so far.
	 * @param int    $depth The depth so far.
	 */
	private static function secret_path( mixed $value, string $path = '', int $depth = 0 ): ?string {
		if ( is_array( $value ) ) {
			if ( $depth > 14 ) {
				return $path;
			}

			foreach ( $value as $key => $item ) {
				$here = '' === $path ? (string) $key : $path . '.' . (string) $key;

				if ( is_string( $key ) && 1 === preg_match( self::SECRET_KEY, $key ) ) {
					return substr( $here, 0, 80 );
				}

				$found = self::secret_path( $item, $here, $depth + 1 );

				if ( null !== $found ) {
					return $found;
				}
			}

			return null;
		}

		if ( is_string( $value ) ) {
			foreach ( self::SECRET_VALUES as $pattern ) {
				if ( 1 === preg_match( $pattern, $value ) ) {
					return substr( $path, 0, 80 );
				}
			}
		}

		return null;
	}

	/**
	 * A refused reading.
	 *
	 * @param string                                  $code   A Code word.
	 * @param list<array{path: string, code: string}> $issues The issues.
	 * @return array{ok: bool, code: string, issues: list<array{path: string, code: string}>, version: int, part: int, sections: array<string, mixed>, notes: list<Loss>}
	 */
	private static function refused( string $code, array $issues ): array {
		return array(
			'ok'       => false,
			'code'     => $code,
			'issues'   => array_slice( $issues, 0, self::ISSUES_MAX ),
			'version'  => 0,
			'part'     => 1,
			'sections' => array(),
			'notes'    => array(),
		);
	}

	/**
	 * One issue: a path of plain characters and a fixed word, never a value.
	 *
	 * @param string $path The path.
	 * @param string $code A fixed word.
	 * @return array{path: string, code: string}
	 */
	public static function issue( string $path, string $code ): array {
		$clean = preg_replace( '/[^A-Za-z0-9_.\-]+/', '', $path );

		return array(
			'path' => substr( null === $clean ? '' : $clean, 0, 80 ),
			'code' => $code,
		);
	}

	/**
	 * A key of a file as plain text for an issue.
	 *
	 * @param int|string $key The key.
	 */
	private static function name( int|string $key ): string {
		return (string) $key;
	}
}
