<?php
/**
 * Validation and normalisation of settings input.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain;

use MagneroSEO\Domain\CustomFields\MappingException;
use MagneroSEO\Domain\CustomFields\MappingForm;
use MagneroSEO\Domain\CustomFields\MappingSet;
use MagneroSEO\Domain\CustomFields\Variables;

/**
 * Validation and normalisation of settings input (REST patches, the settings form, the stored option).
 *
 * The parse() method is the single code path. It always returns the usable part of the input as a patch plus every
 * problem found: strict callers (REST, form) reject when issues exist, the lenient reader of the stored
 * option ignores the issues and keeps whatever was valid.
 *
 * The ACF variables of the templates follow the mapping that the document WILL hold: the mappings of the input when it has any (so the order of the keys
 * of the input never matters and one atomic input may add a mapping and a template that uses it), else the mappings of the basis (the settings the input
 * is applied to; none for a lone document). A template may only use the variables of that registry; a global template may use any of them, the template
 * of a post type only those whose scope holds that type, and the template of a taxonomy none. A write that takes a mapping away (or narrows its scope)
 * while a stored template of the basis still uses its variable is refused with an issue that names the template, never repaired silently.
 */
final class SettingsSchema {

	private const TEMPLATE_LIMITS = array(
		'title_template'            => 300,
		'description_template'      => 500,
		'home_title_template'       => 300,
		'home_description_template' => 500,
	);

	private const BOOL_KEYS = array(
		'metadata_enabled',
		'social_enabled',
		'schema_enabled',
		'description_from_content',
		'noindex_author_archives',
		'noindex_date_archives',
		'noindex_search',
		'delete_data_on_uninstall',
		'sitemap_enabled',
		'sitemap_authors',
		'sitemap_images',
		'sitemap_robots_line',
		'redirects_enabled',
		'acf_enabled',
	);

	/**
	 * The whole number settings with the fewest and the most they take.
	 */
	private const INTEGER_RANGES = array(
		'sitemap_urls_per_file'  => array( Settings::SITEMAP_URLS_PER_FILE_MIN, Settings::SITEMAP_URLS_PER_FILE_MAX ),
		'sitemap_images_per_url' => array( Settings::SITEMAP_IMAGES_PER_URL_MIN, Settings::SITEMAP_IMAGES_PER_URL_MAX ),
	);

	/**
	 * The whole number settings that take any non-negative integer (an attachment ID), with the fewest and the most they
	 * take. They are read from a form with their own reader (form_large_integer()), not with the six digit limit of the
	 * sitemap numbers above.
	 */
	private const LARGE_INTEGER_RANGES = array(
		'schema_site_logo_id' => array( 0, PHP_INT_MAX ),
	);

	/**
	 * The most digits of a whole number a form field may carry before it is read as a number: enough for the largest
	 * range above, so that a long digit string is refused as text instead of overflowing a cast.
	 */
	private const FORM_INTEGER_DIGITS = 6;

	private const ENTRY_TEMPLATE_LIMITS = array(
		'title_template'       => 300,
		'description_template' => 500,
	);

	/**
	 * Validates settings input and returns the usable patch plus every issue found.
	 *
	 * @param array<array-key, mixed> $input      Settings input keyed by setting name.
	 * @param string[]|null           $post_types Registered post types a patch may name, or null to accept any valid slug.
	 * @param string[]|null           $taxonomies Registered taxonomies a patch may name, or null to accept any valid slug.
	 * @param Settings|null           $basis      The settings the input is applied to (the fresh current ones of a write), null for a document that stands alone.
	 * @return array{patch: array<string, mixed>, issues: Issue[]}
	 */
	public static function parse( array $input, ?array $post_types, ?array $taxonomies, ?Settings $basis = null ): array {
		$patch  = array();
		$issues = array();

		$mappings = self::prospective_mappings( $input, $basis, $issues );

		if ( null !== $basis && array_key_exists( 'acf_mappings', $input ) ) {
			self::stale_templates( $input, $basis, $mappings, $issues );
		}

		foreach ( $input as $key => $value ) {
			$path = (string) $key;

			if ( ! is_string( $key ) ) {
				$issues[] = new Issue( $path, 'unknown_key', sprintf( 'Unknown setting "%s".', $path ) );
				continue;
			}

			if ( 'version' === $key ) {
				if ( Settings::VERSION !== $value ) {
					$issues[] = new Issue( $path, 'readonly', '"version" is read-only.' );
				}
				continue;
			}

			if ( 'post_types' === $key || 'taxonomies' === $key ) {
				$patch[ $key ] = self::entries( $key, $value, 'post_types' === $key ? $post_types : $taxonomies, $issues, $mappings );
				continue;
			}

			if ( 'acf_mappings' === $key ) {
				// The list was judged first (prospective_mappings()), so that the templates of the same input are judged against it.
				if ( null === $value ) {
					$patch[ $key ] = null;
				} elseif ( $mappings['valid'] ) {
					$patch[ $key ] = $mappings['set']->to_list();
				}

				continue;
			}

			$known = isset( self::TEMPLATE_LIMITS[ $key ] )
				|| isset( self::INTEGER_RANGES[ $key ] )
				|| isset( self::LARGE_INTEGER_RANGES[ $key ] )
				|| isset( Settings::SITEMAP_EXCLUDE_LIMITS[ $key ] )
				|| 'redirects_allowed_hosts' === $key
				|| in_array( $key, self::BOOL_KEYS, true )
				|| in_array( $key, array( 'separator', 'twitter_card', 'default_social_image', 'schema_site_type', 'schema_site_name' ), true );

			if ( ! $known ) {
				$issues[] = new Issue( $path, 'unknown_key', sprintf( 'Unknown setting "%s".', $path ) );
				continue;
			}

			[$ok, $normalized] = self::scalar( $path, $key, $value, $issues, Variables::names( $mappings['set'] ) );

			if ( $ok ) {
				$patch[ $key ] = $normalized;
			}
		}

		return array(
			'patch'  => $patch,
			'issues' => $issues,
		);
	}

	/**
	 * The mappings the document will hold once the input is applied, judged before anything else of the input.
	 *
	 * The mappings of the input when it has the key (null puts the registry back to none), else those of the basis, else none. A list that is not valid is an
	 * issue with the fixed code of the refusal and gives no usable list (valid is false), and the templates of the same input are then judged against an
	 * empty registry, so that one broken list is never half applied.
	 *
	 * @param array<array-key, mixed> $input   Settings input.
	 * @param Settings|null           $basis   The settings the input is applied to, null for none.
	 * @param Issue[]                 &$issues Issue list the problems are appended to.
	 * @return array{set: MappingSet, valid: bool}
	 */
	private static function prospective_mappings( array $input, ?Settings $basis, array &$issues ): array {
		if ( ! array_key_exists( 'acf_mappings', $input ) ) {
			return array(
				'set'   => null === $basis ? MappingSet::none() : $basis->acf_mappings(),
				'valid' => true,
			);
		}

		if ( null === $input['acf_mappings'] ) {
			return array(
				'set'   => MappingSet::none(),
				'valid' => true,
			);
		}

		try {
			return array(
				'set'   => MappingSet::from_list( $input['acf_mappings'] ),
				'valid' => true,
			);
		} catch ( MappingException $refusal ) {
			$issues[] = new Issue( 'acf_mappings', $refusal->reason(), sprintf( '"acf_mappings" is not a valid list of field mappings (%s).', $refusal->reason() ) );

			return array(
				'set'   => MappingSet::none(),
				'valid' => false,
			);
		}
	}

	/**
	 * Refuses a write that changes the mappings while a template of the basis, which the input does not replace, still uses a variable that the new mappings no longer
	 * provide (a mapping taken away, or one whose scope no longer holds the post type of the template). The template is named, nothing is changed.
	 *
	 * @param array<array-key, mixed>             $input    Settings input; it has the key acf_mappings.
	 * @param Settings                            $basis    The settings the input is applied to.
	 * @param array{set: MappingSet, valid: bool} $mappings The prospective mappings.
	 * @param Issue[]                             &$issues  Issue list the problems are appended to.
	 */
	private static function stale_templates( array $input, Settings $basis, array $mappings, array &$issues ): void {
		if ( ! $mappings['valid'] ) {
			return;
		}

		$global = Variables::names( $mappings['set'] );
		$was    = Variables::names( $basis->acf_mappings() );

		foreach ( array_keys( self::TEMPLATE_LIMITS ) as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				continue;
			}

			self::note_stale( $key, (string) ( $basis->to_array()[ $key ] ?? '' ), $was, $global, $issues );
		}

		$stored = $basis->to_array()['post_types'] ?? array();
		$sent   = $input['post_types'] ?? array();

		if ( ! is_array( $stored ) ) {
			return;
		}

		foreach ( $stored as $slug => $entry ) {
			if ( ! is_string( $slug ) || ! is_array( $entry ) ) {
				continue;
			}

			$sent_entry = is_array( $sent ) && array_key_exists( $slug, $sent ) ? $sent[ $slug ] : false;

			if ( null === $sent_entry ) {
				continue;
			}

			foreach ( array_keys( self::ENTRY_TEMPLATE_LIMITS ) as $field ) {
				if ( is_array( $sent_entry ) && array_key_exists( $field, $sent_entry ) ) {
					continue;
				}

				self::note_stale( 'post_types.' . $slug . '.' . $field, (string) ( $entry[ $field ] ?? '' ), Variables::names( $basis->acf_mappings(), $slug ), Variables::names( $mappings['set'], $slug ), $issues );
			}
		}
	}

	/**
	 * Notes one stored template that uses a variable the old registry provided there and the new one does not. A variable that was not registered there before
	 * (a dormant reference) is not this write's doing and stays as it is.
	 *
	 * @param string   $path    Path of the template for the issue.
	 * @param string   $text    The stored template text.
	 * @param string[] $was     The variable names that were allowed there with the old mappings.
	 * @param string[] $now     The variable names that are allowed there with the new mappings.
	 * @param Issue[]  &$issues Issue list the problems are appended to.
	 */
	private static function note_stale( string $path, string $text, array $was, array $now, array &$issues ): void {
		if ( '' === $text ) {
			return;
		}

		$lost = array_values(
			array_filter(
				self::used_names( $text ),
				static fn ( string $name ): bool => in_array( $name, $was, true ) && ! in_array( $name, $now, true )
			)
		);

		if ( array() === $lost ) {
			return;
		}

		$issues[] = new Issue(
			$path,
			'unknown_token',
			sprintf( '"%s" still uses template variables that the new field mappings do not provide here: %s. Change the template in the same request.', $path, '{' . implode( '}, {', $lost ) . '}' )
		);
	}

	/**
	 * The variable names a template text uses (names with the shape of a mapping variable), in order of appearance, once each.
	 *
	 * @param string $text Template text.
	 * @return list<string>
	 */
	private static function used_names( string $text ): array {
		preg_match_all( '/\{([A-Za-z_][A-Za-z0-9_]*)\}/', $text, $matches );

		return Variables::only_names( $matches[1] );
	}

	/**
	 * Turns the strings a browser form posts into the types parse() expects. Blank means "inherit/default". A value that
	 * cannot be read exactly (a number with letters or too many digits, a list with an empty or a bad item) is handed
	 * back as it was posted, so that parse() refuses it: nothing is guessed, cut short or turned into a default.
	 *
	 * @param array<array-key, mixed> $input Values posted by the settings form.
	 * @return array<array-key, mixed>
	 */
	public static function coerce_form( array $input ): array {
		foreach ( self::BOOL_KEYS as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$input[ $key ] = self::form_bool( $input[ $key ] );
			}
		}

		foreach ( array_keys( self::INTEGER_RANGES ) as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$input[ $key ] = self::form_integer( $input[ $key ] );
			}
		}

		foreach ( array_keys( self::LARGE_INTEGER_RANGES ) as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$input[ $key ] = self::form_large_integer( $input[ $key ] );
			}
		}

		foreach ( Settings::SITEMAP_EXCLUDE_LIMITS as $key => $limit ) {
			if ( array_key_exists( $key, $input ) ) {
				$input[ $key ] = self::form_id_list( $input[ $key ], $limit );
			}
		}

		if ( array_key_exists( 'redirects_allowed_hosts', $input ) ) {
			$input['redirects_allowed_hosts'] = self::form_host_list( $input['redirects_allowed_hosts'] );
		}

		if ( array_key_exists( 'acf_mappings', $input ) ) {
			$input['acf_mappings'] = MappingForm::coerce( $input['acf_mappings'] );
		}

		foreach ( array( 'post_types', 'taxonomies' ) as $group ) {
			if ( ! isset( $input[ $group ] ) || ! is_array( $input[ $group ] ) ) {
				continue;
			}

			foreach ( $input[ $group ] as $slug => $entry ) {
				if ( ! is_array( $entry ) ) {
					continue;
				}

				foreach ( array( 'noindex', 'sitemap' ) as $field ) {
					if ( array_key_exists( $field, $entry ) ) {
						$input[ $group ][ $slug ][ $field ] = self::form_bool( $entry[ $field ] );
					}
				}
			}
		}

		return $input;
	}

	/**
	 * Normalises one scalar setting.
	 *
	 * @param string   $path      Path of the value in the input, used for issues.
	 * @param string   $key       Setting key.
	 * @param mixed    $value     Raw input value.
	 * @param Issue[]  &$issues   Issue list the problems are appended to.
	 * @param string[] $variables Variable names of the registered mappings a template may use here.
	 * @return array{0: bool, 1: mixed} [usable, normalised value].
	 */
	private static function scalar( string $path, string $key, mixed $value, array &$issues, array $variables = array() ): array {
		if ( null === $value ) {
			return array( true, null );
		}

		if ( 'separator' === $key || 'twitter_card' === $key || 'schema_site_type' === $key ) {
			$choices = match ( $key ) {
				'separator' => Settings::SEPARATORS,
				'twitter_card' => Settings::TWITTER_CARDS,
				default => Settings::SCHEMA_SITE_TYPES,
			};

			if ( ! is_string( $value ) || ! in_array( $value, $choices, true ) ) {
				$issues[] = new Issue( $path, 'invalid_choice', sprintf( '"%s" must be one of: %s.', $path, implode( ' ', $choices ) ) );

				return array( false, null );
			}

			return array( true, $value );
		}

		if ( in_array( $key, self::BOOL_KEYS, true ) ) {
			if ( ! is_bool( $value ) ) {
				$issues[] = new Issue( $path, 'invalid_type', sprintf( '"%s" must be true, false or null.', $path ) );

				return array( false, null );
			}

			return array( true, $value );
		}

		if ( isset( self::INTEGER_RANGES[ $key ] ) ) {
			return self::integer( $path, $value, self::INTEGER_RANGES[ $key ][0], self::INTEGER_RANGES[ $key ][1], $issues );
		}

		if ( isset( self::LARGE_INTEGER_RANGES[ $key ] ) ) {
			return self::integer( $path, $value, self::LARGE_INTEGER_RANGES[ $key ][0], self::LARGE_INTEGER_RANGES[ $key ][1], $issues );
		}

		if ( isset( Settings::SITEMAP_EXCLUDE_LIMITS[ $key ] ) ) {
			return self::id_list( $path, $value, Settings::SITEMAP_EXCLUDE_LIMITS[ $key ], $issues );
		}

		if ( 'schema_site_name' === $key ) {
			return self::site_name( $path, $value, $issues );
		}

		if ( 'redirects_allowed_hosts' === $key ) {
			return self::host_list( $path, $value, $issues );
		}

		if ( 'default_social_image' === $key ) {
			if ( ! is_string( $value ) ) {
				$issues[] = new Issue( $path, 'invalid_type', sprintf( '"%s" must be a string or null.', $path ) );

				return array( false, null );
			}

			if ( trim( $value ) === '' ) {
				return array( true, null );
			}

			$url = Url::sanitize( $value );

			if ( null === $url ) {
				$issues[] = new Issue( $path, 'invalid_url', sprintf( '"%s" must be an absolute http or https URL.', $path ) );

				return array( false, null );
			}

			return array( true, $url );
		}

		return self::template( $path, $value, self::TEMPLATE_LIMITS[ $key ], $issues, $variables );
	}

	/**
	 * Checks one whole number setting. Only a real integer counts: a float, a text of digits and a boolean are not
	 * converted into one.
	 *
	 * @param string  $path    Path of the value in the input, used for issues.
	 * @param mixed   $value   Raw input value, never null here.
	 * @param int     $min     Smallest accepted value.
	 * @param int     $max     Largest accepted value.
	 * @param Issue[] &$issues Issue list the problems are appended to.
	 * @return array{0: bool, 1: ?int}
	 */
	private static function integer( string $path, mixed $value, int $min, int $max, array &$issues ): array {
		if ( ! is_int( $value ) ) {
			$issues[] = new Issue( $path, 'invalid_type', sprintf( '"%s" must be a whole number or null.', $path ) );

			return array( false, null );
		}

		if ( $value < $min || $value > $max ) {
			$issues[] = new Issue( $path, 'out_of_range', sprintf( '"%s" must be from %d to %d.', $path, $min, $max ) );

			return array( false, null );
		}

		return array( true, $value );
	}

	/**
	 * Checks the public name of the site: a string of valid UTF-8 with at most 8192 bytes as submitted, whose normalised
	 * text is not longer than that either and does not change when it is normalised again. The normalisation is the one
	 * the site identity entity applies to the name (Text::from_html(): markup and control characters are removed, HTML
	 * entities are decoded, spaces are collapsed), so what is stored is exactly what the entity prints: "Tom &amp; Jerry"
	 * is stored as "Tom & Jerry". A name that is not stable (a second normalisation would change it: a double entity such
	 * as "&amp;amp;", or an entity that decodes to markup such as "&lt;b&gt;") is refused, never half decoded. Nothing is
	 * cut, no fallback is made and the text is not read as a template: "{" and "@" are ordinary characters. A text that
	 * normalises to nothing resets the name.
	 *
	 * @param string  $path    Path of the value in the input, used for issues.
	 * @param mixed   $value   Raw input value, never null here.
	 * @param Issue[] &$issues Issue list the problems are appended to.
	 * @return array{0: bool, 1: ?string}
	 */
	private static function site_name( string $path, mixed $value, array &$issues ): array {
		if ( ! is_string( $value ) ) {
			$issues[] = new Issue( $path, 'invalid_type', sprintf( '"%s" must be a string or null.', $path ) );

			return array( false, null );
		}

		if ( strlen( $value ) > Settings::SCHEMA_SITE_NAME_MAX_BYTES ) {
			$issues[] = new Issue( $path, 'too_long', sprintf( '"%s" must not exceed %d bytes.', $path, Settings::SCHEMA_SITE_NAME_MAX_BYTES ) );

			return array( false, null );
		}

		if ( ! mb_check_encoding( $value, 'UTF-8' ) ) {
			$issues[] = new Issue( $path, 'invalid_utf8', sprintf( '"%s" must be valid UTF-8.', $path ) );

			return array( false, null );
		}

		$text = Text::from_html( $value );

		if ( strlen( $text ) > Settings::SCHEMA_SITE_NAME_MAX_BYTES ) {
			$issues[] = new Issue( $path, 'too_long', sprintf( '"%s" must not exceed %d bytes.', $path, Settings::SCHEMA_SITE_NAME_MAX_BYTES ) );

			return array( false, null );
		}

		if ( Text::from_html( $text ) !== $text ) {
			$issues[] = new Issue( $path, 'invalid_text', sprintf( '"%s" must be plain text: it still holds an entity or markup that a second pass would change.', $path ) );

			return array( false, null );
		}

		return array( true, '' === $text ? null : $text );
	}

	/**
	 * Checks one list of IDs: a list (no keys) of positive whole numbers with at most $limit items as submitted. Nothing
	 * is cut: a longer list, or one item that is not a positive integer, makes the whole value invalid. A valid list is
	 * returned without duplicates, in ascending order.
	 *
	 * @param string  $path    Path of the value in the input, used for issues.
	 * @param mixed   $value   Raw input value, never null here.
	 * @param int     $limit   Most items the submitted list may have.
	 * @param Issue[] &$issues Issue list the problems are appended to.
	 * @return array{0: bool, 1: ?list<int>}
	 */
	private static function id_list( string $path, mixed $value, int $limit, array &$issues ): array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			$issues[] = new Issue( $path, 'invalid_type', sprintf( '"%s" must be a list of positive whole numbers or null.', $path ) );

			return array( false, null );
		}

		if ( count( $value ) > $limit ) {
			$issues[] = new Issue( $path, 'too_many', sprintf( '"%s" must not have more than %d items.', $path, $limit ) );

			return array( false, null );
		}

		$ids = array();

		foreach ( $value as $id ) {
			if ( ! is_int( $id ) || $id < 1 ) {
				$issues[] = new Issue( $path, 'invalid_id', sprintf( '"%s" must only contain positive whole numbers.', $path ) );

				return array( false, null );
			}

			$ids[ $id ] = $id;
		}

		$ids = array_values( $ids );

		sort( $ids );

		return array( true, $ids );
	}

	/**
	 * Checks the list of external hosts a redirect may go to: a list (no keys) of at most 100 host names as submitted, every
	 * repeated entry counted. The count is made before any entry is looked at, so nothing is cut and nothing is normalised
	 * for a list that is too long. Every entry has to be a text (no number, boolean, null, list or object is turned into
	 * one) that is a host name (see host_name()); one entry that is not makes the whole list invalid, so a list that is
	 * refused leaves no usable part of it behind. A valid list keeps its order and its repeated entries: the only change
	 * made to an entry is writing its ASCII capitals in lower case, and an empty list is a valid list (no external host).
	 *
	 * @param string  $path    Path of the value in the input, used for issues.
	 * @param mixed   $value   Raw input value, never null here.
	 * @param Issue[] &$issues Issue list the problems are appended to.
	 * @return array{0: bool, 1: ?list<string>}
	 */
	private static function host_list( string $path, mixed $value, array &$issues ): array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			$issues[] = new Issue( $path, 'invalid_type', sprintf( '"%s" must be a list of host names or null.', $path ) );

			return array( false, null );
		}

		if ( count( $value ) > Settings::REDIRECT_HOSTS_MAX ) {
			$issues[] = new Issue( $path, 'too_many', sprintf( '"%s" must not have more than %d entries.', $path, Settings::REDIRECT_HOSTS_MAX ) );

			return array( false, null );
		}

		$hosts = array();

		foreach ( $value as $index => $entry ) {
			$host = self::host_name( $entry );

			if ( null === $host ) {
				$issues[] = new Issue(
					$path,
					'invalid_host',
					sprintf( 'Entry %d of "%s" is not a host name: use letters, digits and inner hyphens in labels separated by dots, with no scheme, port, path, user information, wildcard or pattern.', $index + 1, $path )
				);

				return array( false, null );
			}

			$hosts[] = $host;
		}

		return array( true, $hosts );
	}

	/**
	 * The lower case form of one host name, or null when the entry is not one: it has to be a text of 1 to 253 bytes that,
	 * once its ASCII capitals are written in lower case, fits Settings::REDIRECT_HOST_PATTERN. Nothing else is changed: blanks,
	 * a trailing dot, a scheme, a port, user information, a path, a wildcard, a pattern, an IPv6 address and every non-ASCII
	 * byte make it no host name. A regular expression that fails to run is no match.
	 *
	 * @param mixed $entry One entry of the list as submitted.
	 */
	private static function host_name( mixed $entry ): ?string {
		if ( ! is_string( $entry ) || '' === $entry || strlen( $entry ) > Settings::REDIRECT_HOST_MAX_BYTES ) {
			return null;
		}

		$name = strtolower( $entry );

		return 1 === preg_match( Settings::REDIRECT_HOST_PATTERN, $name ) ? $name : null;
	}

	/**
	 * Normalises one template string.
	 *
	 * @param string   $path      Path of the value in the input, used for issues.
	 * @param mixed    $value     Raw input value.
	 * @param int      $limit     Maximum length in characters.
	 * @param Issue[]  &$issues   Issue list the problems are appended to.
	 * @param string[] $variables Variable names of the registered mappings the template may use here, none by default.
	 * @return array{0: bool, 1: ?string}
	 */
	private static function template( string $path, mixed $value, int $limit, array &$issues, array $variables = array() ): array {
		if ( null === $value ) {
			return array( true, null );
		}

		if ( ! is_string( $value ) ) {
			$issues[] = new Issue( $path, 'invalid_type', sprintf( '"%s" must be a string or null.', $path ) );

			return array( false, null );
		}

		if ( ! mb_check_encoding( $value, 'UTF-8' ) ) {
			$issues[] = new Issue( $path, 'invalid_utf8', sprintf( '"%s" must be valid UTF-8.', $path ) );

			return array( false, null );
		}

		$text = Text::plain( $value );

		if ( '' === $text ) {
			return array( true, null );
		}

		if ( Text::length( $text ) > $limit ) {
			$issues[] = new Issue( $path, 'too_long', sprintf( '"%s" must not exceed %d characters.', $path, $limit ) );

			return array( false, null );
		}

		$unknown = TemplateEngine::unknown_tokens( $text, $variables );

		if ( array() !== $unknown ) {
			$issues[] = new Issue(
				$path,
				'unknown_token',
				sprintf( '"%s" uses unknown template tokens: %s.', $path, '{' . implode( '}, {', $unknown ) . '}' )
			);

			return array( false, null );
		}

		return array( true, $text );
	}

	/**
	 * Normalises the per post type or per taxonomy entries.
	 *
	 * @param string                              $key      Either post_types or taxonomies.
	 * @param mixed                               $value    Raw input value.
	 * @param string[]|null                       $known    Registered slugs the entries may name, or null to accept any valid slug.
	 * @param Issue[]                             &$issues  Issue list the problems are appended to.
	 * @param array{set: MappingSet, valid: bool} $mappings The prospective mappings: a post type template may use the variables whose scope holds the type, a taxonomy template none.
	 * @return array<string, array<string, mixed>|null>
	 */
	private static function entries( string $key, mixed $value, ?array $known, array &$issues, array $mappings ): array {
		if ( ! is_array( $value ) ) {
			$issues[] = new Issue( $key, 'invalid_type', sprintf( '"%s" must be an object keyed by slug.', $key ) );

			return array();
		}

		$entries = array();

		foreach ( $value as $slug => $entry ) {
			$path = $key . '.' . $slug;

			if ( ! is_string( $slug ) || preg_match( '/^[a-z0-9_\-]{1,32}$/D', $slug ) !== 1 ) {
				$issues[] = new Issue( $path, 'invalid_key', sprintf( '"%s" is not a valid slug.', (string) $slug ) );
				continue;
			}

			if ( null !== $known && ! in_array( $slug, $known, true ) ) {
				$issues[] = new Issue( $path, 'unknown_type', sprintf( '"%s" is not a registered, supported type.', $slug ) );
				continue;
			}

			if ( null === $entry ) {
				$entries[ $slug ] = null;
				continue;
			}

			if ( ! is_array( $entry ) ) {
				$issues[] = new Issue( $path, 'invalid_type', sprintf( '"%s" must be an object or null.', $path ) );
				continue;
			}

			$normalized = array();

			foreach ( $entry as $field => $field_value ) {
				$field_path = $path . '.' . $field;

				if ( 'noindex' === $field || 'sitemap' === $field ) {
					if ( null === $field_value || is_bool( $field_value ) ) {
						$normalized[ $field ] = $field_value;
					} else {
						$issues[] = new Issue( $field_path, 'invalid_type', sprintf( '"%s" must be true, false or null.', $field_path ) );
					}
					continue;
				}

				if ( is_string( $field ) && isset( self::ENTRY_TEMPLATE_LIMITS[ $field ] ) ) {
					[$ok, $template] = self::template( $field_path, $field_value, self::ENTRY_TEMPLATE_LIMITS[ $field ], $issues, 'post_types' === $key ? Variables::names( $mappings['set'], $slug ) : array() );

					if ( $ok ) {
						$normalized[ $field ] = $template;
					}
					continue;
				}

				$issues[] = new Issue( $field_path, 'unknown_key', sprintf( 'Unknown field "%s".', $field_path ) );
			}

			$entries[ $slug ] = $normalized;
		}

		return $entries;
	}

	/**
	 * Reads a posted whole number: blank is null, plain digits (no sign, no leading zero, at most six of them) become an
	 * integer. Anything else is handed back as it was posted, so it is refused and never half read.
	 *
	 * @param mixed $value Posted value.
	 */
	private static function form_integer( mixed $value ): mixed {
		if ( ! is_string( $value ) ) {
			return $value;
		}

		$text = trim( $value );

		if ( '' === $text ) {
			return null;
		}

		if ( 1 === preg_match( '/^(?:0|[1-9][0-9]{0,' . ( self::FORM_INTEGER_DIGITS - 1 ) . '})$/D', $text ) ) {
			return (int) $text;
		}

		return $value;
	}

	/**
	 * Reads a posted whole number that may be any non-negative integer (an attachment ID): blank is null, plain digits (no
	 * sign, no leading zero, none above the largest integer) become an integer. Anything else is handed back as it was
	 * posted, so it is refused and never half read. The digit text is compared with the text of the largest integer before
	 * it is cast (equal lengths compare digit by digit), so a too large number never overflows into a different one.
	 *
	 * @param mixed $value Posted value.
	 */
	private static function form_large_integer( mixed $value ): mixed {
		if ( ! is_string( $value ) ) {
			return $value;
		}

		$text = trim( $value );

		if ( '' === $text ) {
			return null;
		}

		$largest = (string) PHP_INT_MAX;

		if ( 1 !== preg_match( '/^(?:0|[1-9][0-9]*)$/D', $text ) || strlen( $text ) > strlen( $largest ) ) {
			return $value;
		}

		if ( strlen( $text ) === strlen( $largest ) && strcmp( $text, $largest ) > 0 ) {
			return $value;
		}

		return (int) $text;
	}

	/**
	 * Reads a posted list of IDs: blank is null; positive whole numbers (no sign, no leading zero, none above the largest
	 * integer) separated by commas, spaces or both become a list of integers in the order given. An empty item ("1,,2", a
	 * trailing comma), an item that is not such a number, or more items than the list takes plus one hands the text back
	 * as it was posted, so that it is refused and never turned into a shorter or an empty list.
	 *
	 * @param mixed $value Posted value.
	 * @param int   $limit Most items the list takes.
	 */
	private static function form_id_list( mixed $value, int $limit ): mixed {
		if ( ! is_string( $value ) ) {
			return $value;
		}

		$text = trim( $value );

		if ( '' === $text ) {
			return null;
		}

		// At most $limit + 1 items are cut out of the text, so that the work stays bounded and a list one item too long
		// still reaches parse() as a list (and is refused as too long); the rest of a longer text stays in the last item.
		$items = preg_split( '/\s*,\s*|\s+/', $text, $limit + 1 );
		$ids   = array();

		if ( false === $items ) {
			return $value;
		}

		foreach ( $items as $item ) {
			$id = self::form_id( $item );

			if ( null === $id ) {
				return $value;
			}

			$ids[] = $id;
		}

		return $ids;
	}

	/**
	 * Reads one posted ID: digits only, no sign and no leading zero, from 1 up to the largest integer. The digit text is
	 * compared with the text of the largest integer before it is cast (equal lengths compare digit by digit), so nothing
	 * that is too large ever overflows into a different number.
	 *
	 * @param string $item One item of a posted list.
	 */
	private static function form_id( string $item ): ?int {
		$largest = (string) PHP_INT_MAX;

		if ( strlen( $item ) > strlen( $largest ) || 1 !== preg_match( '/^[1-9][0-9]*$/D', $item ) ) {
			return null;
		}

		if ( strlen( $item ) === strlen( $largest ) && strcmp( $item, $largest ) > 0 ) {
			return null;
		}

		return (int) $item;
	}

	/**
	 * Reads the posted text of the list of redirect hosts: one host name per line. A text longer than
	 * Settings::REDIRECT_HOSTS_FORM_MAX_BYTES is handed back as it was posted (a text where a list is needed, so it is
	 * refused) before it is looked at any further, and a text that is only blanks is null (the list is emptied). The
	 * blanks around the whole text (spaces, tabs, carriage returns and line feeds) are ignored. What remains is cut into
	 * lines at LF or CRLF, into at most one more line than the list takes, so that a list one entry too long still arrives
	 * as a list and is refused as too long, and the work stays bounded. Spaces and tabs around a line are ignored. Nothing
	 * else is read: a blank line between two names is an empty entry, a lone carriage return and every other control
	 * character stay in their line, and parse() refuses the whole list for them. The order and the repeated lines are
	 * kept. A value that is not text (a list posted as host[]=...) is handed on untouched for parse() to judge as it
	 * would a JSON list, without any blanks removed.
	 *
	 * @param mixed $value Posted value.
	 */
	private static function form_host_list( mixed $value ): mixed {
		if ( ! is_string( $value ) || strlen( $value ) > Settings::REDIRECT_HOSTS_FORM_MAX_BYTES ) {
			return $value;
		}

		$text = trim( $value, " \t\r\n" );

		if ( '' === $text ) {
			return null;
		}

		$lines = preg_split( '/\r?\n/', $text, Settings::REDIRECT_HOSTS_MAX + 1 );

		if ( false === $lines ) {
			return $value;
		}

		return array_map( static fn ( string $line ): string => trim( $line, " \t" ), $lines );
	}

	/**
	 * Reads a posted flag: blank is null, the usual true and false words become booleans.
	 *
	 * @param mixed $value Posted value.
	 */
	private static function form_bool( mixed $value ): mixed {
		if ( null === $value || is_bool( $value ) ) {
			return $value;
		}

		if ( is_string( $value ) ) {
			$lower = strtolower( trim( $value ) );

			if ( '' === $lower ) {
				return null;
			}

			if ( in_array( $lower, array( '1', 'true', 'on', 'yes' ), true ) ) {
				return true;
			}

			if ( in_array( $lower, array( '0', 'false', 'off', 'no' ), true ) ) {
				return false;
			}
		}

		return $value;
	}
}
