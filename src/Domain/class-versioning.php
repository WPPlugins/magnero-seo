<?php
/**
 * Pure version decisions about stored documents.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain;

use MagneroSEO\Domain\CustomFields\MappingException;
use MagneroSEO\Domain\CustomFields\MappingSet;

/**
 * Pure decisions about stored documents: is this one current, absent, convertible from a defined older
 * format, or something that must not be touched?
 *
 * The meta documents are at version 1. The settings document is at version 7: version 7 added the ACF field mapping (the switch acf_enabled and the list
 * of mappings acf_mappings, with no field value in it) to version 6, which had added the redirect module (the
 * switch redirects_enabled and the list of external hosts redirects_allowed_hosts) to version 5, which had added the public
 * identity of the site (schema_site_type, schema_site_name, schema_site_logo_id) to version 4, which had added the schema switch
 * (schema_enabled) to version 3, which had added the sitemap settings (eight top level keys and the "sitemap" choice
 * of a post type or taxonomy entry) to version 2, which had added the two module switches (metadata_enabled,
 * social_enabled) to version 1, which had added the retention flag to the unversioned ("v0") shape. That v0 shape exists
 * only as a synthetic laboratory fixture shape (the settings fields without the version marker, the retention flag and
 * the module switches); no published release or competitor export is claimed to look like it. A document of a defined
 * older format converts to the current one without losing a value: what the user set stays as it is and defaults only
 * fill what was missing. Anything that is not a defined format blocks instead of being converted with loss: a newer or
 * unreadable version, an unknown field (a key that its own format never had counts, at the top level and inside a post
 * type or taxonomy entry, so a version 2 document with a sitemap key, or with a "sitemap" choice in an entry, is refused
 * even when that value is null, and so is a version 3 document with the schema switch, a version 4 document with a
 * site identity key, a version 5 document with a redirect key and a version 6 document with an ACF mapping key), a value that conversion would
 * have to change (a host name written with capitals is one: the list of hosts is read in lower case, so a stored list with
 * a capital is refused instead of being rewritten). A document that already is current is "current" and is never rewritten by a migration.
 *
 * Two views of the same document. The migration asks for the plain decision: the current version is current, full
 * stop. A live write (settings form, REST, meta API, metabox) asks with $for_write: it reads the stored document
 * leniently, merges and writes it back, which silently drops what it does not recognise and normalises what it can
 * read. A current document that carries an unknown field, an invalid value or text that normalisation would change
 * is therefore blocked for writing, with the same codes as an unconvertible older one, instead of being rewritten
 * behind the user's back. Reading stays lenient everywhere.
 */
final class Versioning {

	/**
	 * The data version this build reads and writes, and what a clean migration pass records. It follows the
	 * settings document (Settings::VERSION); the per-object meta documents keep their own, older version
	 * (MetaSchema::VERSION), which a data version bump does not touch.
	 */
	public const DATA_VERSION = 7;

	/**
	 * Keys of a v0 settings document. "version", the retention flag, the module switches, the sitemap settings, the
	 * schema switch, the site identity, the redirect settings and the ACF field mapping only exist from v1 / v2 / v3 / v4 / v5 / v6 / v7 on.
	 */
	private const SETTINGS_V0_KEYS = array(
		'separator',
		'title_template',
		'description_template',
		'home_title_template',
		'home_description_template',
		'description_from_content',
		'noindex_author_archives',
		'noindex_date_archives',
		'noindex_search',
		'default_social_image',
		'twitter_card',
		'post_types',
		'taxonomies',
	);

	/**
	 * Keys of a v1 settings document: v0 plus the retention flag.
	 */
	private const SETTINGS_V1_KEYS = array(
		...self::SETTINGS_V0_KEYS,
		'delete_data_on_uninstall',
	);

	/**
	 * Keys of a v2 settings document: v1 plus the two module switches.
	 */
	private const SETTINGS_V2_KEYS = array(
		...self::SETTINGS_V1_KEYS,
		'metadata_enabled',
		'social_enabled',
	);

	/**
	 * Keys of a v3 settings document: v2 plus the sitemap settings.
	 */
	private const SETTINGS_V3_KEYS = array(
		...self::SETTINGS_V2_KEYS,
		'sitemap_enabled',
		'sitemap_authors',
		'sitemap_images',
		'sitemap_robots_line',
		'sitemap_urls_per_file',
		'sitemap_images_per_url',
		'sitemap_exclude_posts',
		'sitemap_exclude_terms',
	);

	/**
	 * Keys of a v4 settings document: v3 plus the schema switch.
	 */
	private const SETTINGS_V4_KEYS = array(
		...self::SETTINGS_V3_KEYS,
		'schema_enabled',
	);

	/**
	 * Keys of a v5 settings document: v4 plus the public identity of the site.
	 */
	private const SETTINGS_V5_KEYS = array(
		...self::SETTINGS_V4_KEYS,
		'schema_site_type',
		'schema_site_name',
		'schema_site_logo_id',
	);

	/**
	 * Keys of a v6 settings document: v5 plus the redirect module (its switch and the list of external hosts).
	 */
	private const SETTINGS_V6_KEYS = array(
		...self::SETTINGS_V5_KEYS,
		'redirects_enabled',
		'redirects_allowed_hosts',
	);

	/**
	 * Keys of a v7 settings document: v6 plus the ACF field mapping (its switch and the list of mappings).
	 */
	private const SETTINGS_V7_KEYS = array(
		...self::SETTINGS_V6_KEYS,
		'acf_enabled',
		'acf_mappings',
	);

	/**
	 * Fields of a post type or taxonomy entry up to v2: the "sitemap" choice only exists from v3 on.
	 */
	private const SETTINGS_ENTRY_FIELDS_UP_TO_V2 = array(
		'noindex',
		'title_template',
		'description_template',
	);

	/**
	 * Decision for the "magneroseo_settings" value as stored (null: no option).
	 *
	 * @param mixed $raw       Stored option value, null when absent.
	 * @param bool  $for_write Whether a live write is about to read, merge and store this document (see the class comment).
	 */
	public static function settings( mixed $raw, bool $for_write = false ): VersionDecision {
		if ( self::is_empty( $raw ) ) {
			return VersionDecision::absent();
		}

		if ( ! is_array( $raw ) ) {
			return VersionDecision::blocked( VersionDecision::CORRUPT_DOCUMENT );
		}

		$version = self::marker( $raw, 'version' );

		if ( $version instanceof VersionDecision ) {
			return $version;
		}

		if ( $version > Settings::VERSION ) {
			return VersionDecision::blocked( VersionDecision::FUTURE_VERSION, $version );
		}

		if ( Settings::VERSION === $version ) {
			return $for_write ? self::check_settings( $raw, $version ) : VersionDecision::current( $version );
		}

		return self::check_settings( $raw, $version );
	}

	/**
	 * Decision for one "_magneroseo_meta" value as stored (null: no row).
	 *
	 * @param mixed $raw       Stored meta value, any type.
	 * @param bool  $for_write Whether a live write is about to read, merge and store this document (see the class comment).
	 */
	public static function meta( mixed $raw, bool $for_write = false ): VersionDecision {
		if ( self::is_empty( $raw ) ) {
			return VersionDecision::absent();
		}

		if ( ! is_array( $raw ) ) {
			return VersionDecision::blocked( VersionDecision::CORRUPT_DOCUMENT );
		}

		$version = self::marker( $raw, 'v' );

		if ( $version instanceof VersionDecision ) {
			return $version;
		}

		if ( $version > MetaSchema::VERSION ) {
			return VersionDecision::blocked( VersionDecision::FUTURE_VERSION, $version );
		}

		if ( MetaSchema::VERSION === $version ) {
			return $for_write ? self::check_meta( $raw, true ) : VersionDecision::current( $version );
		}

		return self::check_meta( $raw, false );
	}

	/**
	 * Nothing was stored. An empty string is what the meta API answers for a missing row and what an
	 * option holds after being set to false; neither is a document and neither carries data.
	 *
	 * @param mixed $raw Stored value.
	 */
	private static function is_empty( mixed $raw ): bool {
		return null === $raw || false === $raw || '' === $raw;
	}

	/**
	 * The version marker of a document: 0 when it carries none, otherwise its integer value, or the blocking
	 * decision when the marker is not a non-negative integer.
	 *
	 * @param array<array-key, mixed> $raw Stored document.
	 * @param string                  $key Marker key: version or v.
	 */
	private static function marker( array $raw, string $key ): int|VersionDecision {
		if ( ! array_key_exists( $key, $raw ) ) {
			return 0;
		}

		$value = $raw[ $key ];

		if ( ! is_int( $value ) || $value < 0 ) {
			return VersionDecision::blocked( VersionDecision::INVALID_VERSION );
		}

		return $value;
	}

	/**
	 * The shared check of a settings document: only the keys its own format has, only valid values, nothing a
	 * normalising round trip would change. For an older document (version 0, 1, 2, 3, 4, 5 or 6) the result is the conversion to
	 * the current version, which remembers the version it came from; for a current document (a live write is about
	 * to round-trip it) it is "current".
	 *
	 * @param array<array-key, mixed> $raw  Stored settings document.
	 * @param int                     $from The version the document declares: 0 when it has no marker, 1, 2, 3, 4, 5, 6 or the current one.
	 */
	private static function check_settings( array $raw, int $from ): VersionDecision {
		$current  = Settings::VERSION === $from;
		$document = $raw;
		unset( $document['version'] );

		$allowed = match ( $from ) {
			0 => self::SETTINGS_V0_KEYS,
			1 => self::SETTINGS_V1_KEYS,
			2 => self::SETTINGS_V2_KEYS,
			3 => self::SETTINGS_V3_KEYS,
			4 => self::SETTINGS_V4_KEYS,
			5 => self::SETTINGS_V5_KEYS,
			6 => self::SETTINGS_V6_KEYS,
			default => self::SETTINGS_V7_KEYS,
		};

		foreach ( array_keys( $document ) as $key ) {
			if ( ! is_string( $key ) || ! in_array( $key, $allowed, true ) ) {
				return VersionDecision::blocked( VersionDecision::UNKNOWN_FIELD, $from );
			}
		}

		// The schema below knows every field of the current format, so what an older format never had has to be refused
		// before it is asked: a post type or taxonomy entry with a field of a newer format (a "sitemap" choice in a v2
		// document, null included) is no document of its own format.
		if ( self::has_entry_field_outside( $document, $from ) ) {
			return VersionDecision::blocked( VersionDecision::UNKNOWN_FIELD, $from );
		}

		$parsed = SettingsSchema::parse( $document, null, null );

		if ( array() !== $parsed['issues'] ) {
			$unknown = array_filter(
				$parsed['issues'],
				static fn ( Issue $issue ): bool => 'unknown_key' === $issue->code
			);

			return VersionDecision::blocked( array() !== $unknown ? VersionDecision::UNKNOWN_FIELD : VersionDecision::INVALID_FIELD, $from );
		}

		$converted = Settings::from_stored( $document )->to_array();

		// Conversion may stamp the version and fill in defaults, but it must not rewrite a value the user set.
		foreach ( $document as $key => $value ) {
			// null and "" are the two spellings of "unset": the field falls back to its default.
			if ( null === $value || '' === $value ) {
				continue;
			}

			if ( 'post_types' === $key || 'taxonomies' === $key ) {
				$same = self::same_entries( $value, $converted[ $key ] );
			} elseif ( 'acf_mappings' === $key ) {
				$same = self::same_mappings( $value, $converted[ $key ] );
			} else {
				$same = $converted[ $key ] === $value;
			}

			if ( ! $same ) {
				return VersionDecision::blocked( VersionDecision::INVALID_FIELD, $from );
			}
		}

		return $current ? VersionDecision::current( Settings::VERSION ) : VersionDecision::migrate( $from, $converted );
	}

	/**
	 * Whether a post type or taxonomy entry of the document has a field that its format does not have. Entries that are
	 * not objects and groups that are not objects are left to the schema, which reports them as invalid values.
	 *
	 * @param array<array-key, mixed> $document Stored settings document without its version marker.
	 * @param int                     $format   The version the document declares.
	 */
	private static function has_entry_field_outside( array $document, int $format ): bool {
		$fields = $format <= 2 ? self::SETTINGS_ENTRY_FIELDS_UP_TO_V2 : array( ...self::SETTINGS_ENTRY_FIELDS_UP_TO_V2, 'sitemap' );

		foreach ( array( 'post_types', 'taxonomies' ) as $group ) {
			$entries = $document[ $group ] ?? null;

			if ( ! is_array( $entries ) ) {
				continue;
			}

			foreach ( $entries as $entry ) {
				if ( ! is_array( $entry ) ) {
					continue;
				}

				foreach ( array_keys( $entry ) as $field ) {
					if ( ! is_string( $field ) || ! in_array( $field, $fields, true ) ) {
						return true;
					}
				}
			}
		}

		return false;
	}

	/**
	 * Whether the stored list of ACF mappings survives unchanged in the converted document. The list is compared as a whole in its canonical form: the order of
	 * the keys inside one mapping is not a value, the mappings, their order and every part of them are.
	 *
	 * @param mixed $raw       Stored list.
	 * @param mixed $converted The list of the converted document.
	 */
	private static function same_mappings( mixed $raw, mixed $converted ): bool {
		try {
			return MappingSet::from_list( $raw )->to_list() === $converted;
		} catch ( MappingException ) {
			return false;
		}
	}

	/**
	 * Whether every value of the raw per-slug entries survives unchanged in the converted ones.
	 *
	 * @param mixed $raw       Raw per slug entries.
	 * @param mixed $converted Converted per slug entries.
	 */
	private static function same_entries( mixed $raw, mixed $converted ): bool {
		if ( ! is_array( $raw ) || ! is_array( $converted ) ) {
			return false;
		}

		foreach ( $raw as $slug => $entry ) {
			if ( null === $entry ) {
				continue;
			}

			if ( ! is_array( $entry ) ) {
				return false;
			}

			foreach ( $entry as $field => $value ) {
				if ( null === $value || '' === $value ) {
					continue;
				}

				$kept = $converted[ $slug ] ?? null;

				if ( ! is_array( $kept ) || ! array_key_exists( $field, $kept ) || $kept[ $field ] !== $value ) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * The shared check of a per-object document (see check_settings()).
	 *
	 * @param array<array-key, mixed> $raw     Stored per object document.
	 * @param bool                    $current Whether $raw already is a v1 document.
	 */
	private static function check_meta( array $raw, bool $current ): VersionDecision {
		$from     = $current ? MetaSchema::VERSION : 0;
		$document = $raw;
		unset( $document['v'] );

		foreach ( array_keys( $document ) as $field ) {
			if ( ! is_string( $field ) || ! in_array( $field, MetaSchema::FIELDS, true ) ) {
				return VersionDecision::blocked( VersionDecision::UNKNOWN_FIELD, $from );
			}
		}

		$clean = MetaSchema::from_stored( $document );

		foreach ( $document as $field => $value ) {
			// null and "" are the two spellings of "unset": the field simply stays unset. false is a value.
			if ( null === $value || '' === $value ) {
				continue;
			}

			if ( ! array_key_exists( $field, $clean ) || $clean[ $field ] !== $value ) {
				return VersionDecision::blocked( VersionDecision::INVALID_FIELD, $from );
			}
		}

		return $current ? VersionDecision::current( MetaSchema::VERSION ) : VersionDecision::migrate( 0, MetaSchema::to_stored( $clean ) );
	}
}
