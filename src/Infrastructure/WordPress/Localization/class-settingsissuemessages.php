<?php
/**
 * The words of the validation issues of the site wide settings, in the language of the person who sees them.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Localization;

use ArgumentCountError;
use MagneroSEO\Domain\CustomFields\Code;
use MagneroSEO\Domain\CustomFields\MappingException;
use MagneroSEO\Domain\CustomFields\MappingSet;
use MagneroSEO\Domain\CustomFields\Variables;
use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\Settings;
use MagneroSEO\Domain\SettingsSchema;
use MagneroSEO\Domain\TemplateEngine;
use MagneroSEO\Domain\Text;
use MagneroSEO\Domain\Url;
use ValueError;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The presentation of the validation issues of SettingsSchema::parse(), a whole batch at a time. Only a caller that has just run SettingsSchema::parse() and got issues asks, and it hands over those issues and the very snapshot
 * the parse used: the input, the two lists of registered types and the basis (null where the parse had none). Nothing is read again: no option, no registered type, no mapping of the site.
 *
 * An issue is known only when all of this agrees. (1) A second, pure SettingsSchema::parse() of the same snapshot, made ONCE for the whole batch (never once per issue), reports that very (path, code, message); the reports are
 * counted, so a forged repetition of a genuine issue is not known a second time. (2) The input, walked once the way the schema walks it, holds a place where this code at this path can arise, and the typed evidence of that
 * place (the key and the value of the input, the lists of types, the prospective ACF mappings and the basis, the public constants of Settings) gives the arguments of ONE rule of the closed family below. (3) The English sentence
 * rebuilt from the rule and its arguments is, byte for byte, the message of the issue. Anything else (an issue of another family, of another snapshot or of a branch this class does not know, a sentence that differs by one byte,
 * a sentence that two rules would write) is "unknown" and comes back as the very object it was: nothing is guessed, reverse-translated, taken from the sentence or handed to gettext as a variable. No pattern is run over a
 * message, no private table of the schema is read (the tables of keys and bounds are written down below from the public constants and the schema must agree with them: a change of the schema that this class does not follow makes
 * the sentences differ and the issues stay English), and nothing is cached between calls.
 *
 * The family is the 26 rules of the 32 places where SettingsSchema builds an Issue. The same code means different things (invalid_type is a switch, a text, a whole number, a list of IDs, a list of hosts, an object of
 * slugs, an entry or a field of an entry; unknown_token is a template that holds a name or a stored template that a change of the ACF mappings strands; too_long is a number of bytes or of characters; unknown_key is a setting
 * or a field), so the rule is decided by the place that the typed walk finds, never by the code alone. The path of a nested issue is only ever compared whole, never split: a key that holds a dot or a NUL byte is a path like any
 * other, and the slug of the sentence of an invalid slug or an unsupported type comes from the slug of the entry, not from the path. The units differ on purpose (the site name is bound in bytes, a template in characters).
 *
 * Each rule has ONE literal text of the plugin domain with its placeholders, so the extractor and the catalog see it; six of them are the very texts of MetaIssueMessages (a switch, a text, valid UTF-8, a choice, the number of
 * characters, unknown template tokens) because the English sentence and the arguments are the same. The paths, the names, the choices, the numbers, the reasons and the token names are arguments and are never translated. A
 * translation whose placeholders do not fit the arguments is not used: the issue stays English. The Domain, the Issue objects, their codes and paths, the REST rows and the stored data are not changed by any of this: a new Issue
 * (path, code, translated message) is made only for a known issue and the caller shows it where it shows a sentence. No hook, option, transient, locale switch or I/O is used here.
 */
final class SettingsIssueMessages {

	/**
	 * The templates of the global scope, with their limit in characters.
	 */
	private const TEMPLATE_LIMITS = array(
		'title_template'            => 300,
		'description_template'      => 500,
		'home_title_template'       => 300,
		'home_description_template' => 500,
	);

	/**
	 * The templates of one entry of a post type or a taxonomy, with their limit in characters.
	 */
	private const ENTRY_TEMPLATE_LIMITS = array(
		'title_template'       => 300,
		'description_template' => 500,
	);

	/**
	 * The settings that are true, false or null.
	 */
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
	 * The settings that take one of a few words.
	 */
	private const CHOICE_KEYS = array( 'separator', 'twitter_card', 'schema_site_type' );

	/**
	 * The whole number settings with the fewest and the most they take (the attachment ID takes any non-negative integer).
	 */
	private const INTEGER_RANGES = array(
		'sitemap_urls_per_file'  => array( Settings::SITEMAP_URLS_PER_FILE_MIN, Settings::SITEMAP_URLS_PER_FILE_MAX ),
		'sitemap_images_per_url' => array( Settings::SITEMAP_IMAGES_PER_URL_MIN, Settings::SITEMAP_IMAGES_PER_URL_MAX ),
		'schema_site_logo_id'    => array( 0, PHP_INT_MAX ),
	);

	/**
	 * The fixed reasons with which the list of ACF mappings is refused (the codes of the refusal, which are also the codes of the issue).
	 */
	private const MAPPING_REASONS = array(
		Code::MAPPING_NOT_LIST,
		Code::MAPPING_TOO_MANY,
		Code::MAPPING_SHAPE,
		Code::MAPPING_ALIAS,
		Code::MAPPING_ALIAS_RESERVED,
		Code::MAPPING_ALIAS_DUPLICATE,
		Code::MAPPING_KEY,
		Code::MAPPING_KEY_DUPLICATE,
		Code::MAPPING_TYPE,
		Code::MAPPING_POST_TYPES,
	);

	/**
	 * The grammar of the slug of a post type or a taxonomy, as the schema judges it: end-only (the D modifier), so a line feed after the last character is no slug.
	 */
	private const SLUG_PATTERN = '/^[a-z0-9_\-]{1,32}$/D';

	/**
	 * The shape of a template variable in a text, as the schema finds the variables a stored template uses.
	 */
	private const VARIABLE_PATTERN = '/\{([A-Za-z_][A-Za-z0-9_]*)\}/';

	/**
	 * The English sentence of each rule, with its placeholders and in the order of its arguments. It is what the schema writes; gettext is asked for the same text in translated().
	 */
	private const ENGLISH = array(
		'unknown_setting'  => 'Unknown setting "%s".',
		'readonly'         => '"version" is read-only.',
		'mapping_refusal'  => '"acf_mappings" is not a valid list of field mappings (%s).',
		'stale_template'   => '"%1$s" still uses template variables that the new field mappings do not provide here: %2$s. Change the template in the same request.',
		'choice'           => '"%1$s" must be one of: %2$s.',
		'bool'             => '"%s" must be true, false or null.',
		'text'             => '"%s" must be a string or null.',
		'url'              => '"%s" must be an absolute http or https URL.',
		'whole_number'     => '"%s" must be a whole number or null.',
		'range'            => '"%1$s" must be from %2$d to %3$d.',
		'bytes'            => '"%1$s" must not exceed %2$d bytes.',
		'utf8'             => '"%s" must be valid UTF-8.',
		'plain_text'       => '"%s" must be plain text: it still holds an entity or markup that a second pass would change.',
		'id_list_type'     => '"%s" must be a list of positive whole numbers or null.',
		'id_list_size'     => '"%1$s" must not have more than %2$d items.',
		'id_list_item'     => '"%s" must only contain positive whole numbers.',
		'host_list_type'   => '"%s" must be a list of host names or null.',
		'host_list_size'   => '"%1$s" must not have more than %2$d entries.',
		'host_entry'       => 'Entry %1$d of "%2$s" is not a host name: use letters, digits and inner hyphens in labels separated by dots, with no scheme, port, path, user information, wildcard or pattern.',
		'chars'            => '"%1$s" must not exceed %2$d characters.',
		'unknown_tokens'   => '"%1$s" uses unknown template tokens: %2$s.',
		'slug_object'      => '"%s" must be an object keyed by slug.',
		'slug_invalid'     => '"%s" is not a valid slug.',
		'type_unsupported' => '"%s" is not a registered, supported type.',
		'entry_object'     => '"%s" must be an object or null.',
		'unknown_field'    => 'Unknown field "%s".',
	);

	/**
	 * The issues of a SettingsSchema::parse() with their sentences in the language of the moment, or as they were when they are not known issues of that parse.
	 *
	 * Keys and order are those of $issues. A known issue is a NEW Issue with the same path and code and the translated message (the very sentence in English); any other issue is the object it already was. A caller asks only for
	 * the issues of a parse that refused something, with the input, the two lists and the basis of THAT parse.
	 *
	 * @param array<array-key, Issue> $issues     The issues that SettingsSchema::parse() returned for the snapshot below.
	 * @param array<array-key, mixed> $input      The input that was parsed.
	 * @param string[]|null           $post_types Registered post types the parse accepted, or null when it accepted any valid slug.
	 * @param string[]|null           $taxonomies Registered taxonomies the parse accepted, or null when it accepted any valid slug.
	 * @param Settings|null           $basis      The settings the input was applied to, null for a document that stood alone.
	 * @return array<array-key, Issue>
	 */
	public static function project( array $issues, array $input, ?array $post_types, ?array $taxonomies, ?Settings $basis = null ): array {
		if ( array() === $issues ) {
			return array();
		}

		$tally = self::tally( SettingsSchema::parse( $input, $post_types, $taxonomies, $basis )['issues'] );

		if ( array() === $tally ) {
			return $issues;
		}

		$sites = self::sites( $input, $post_types, $taxonomies, $basis );
		$shown = array();

		foreach ( $issues as $position => $issue ) {
			$shown[ $position ] = self::present( $issue, $tally, $sites ) ?? $issue;
		}

		return $shown;
	}

	/**
	 * The presented copy of one issue, or null when it is not a known issue of the snapshot or when its translation does not fit (the report of a known issue is used up either way).
	 *
	 * @param Issue                                                            $issue The issue.
	 * @param array<string, int>                                               $tally The (path, code, message) reports of the parse not yet used, by their key.
	 * @param array<string, list<array{rule: string, args: list<int|string>}>> $sites The places of the input where a code can arise at a path, by their key.
	 */
	private static function present( Issue $issue, array &$tally, array $sites ): ?Issue {
		$report = self::key( $issue->path, $issue->code, $issue->message );

		if ( ( $tally[ $report ] ?? 0 ) < 1 ) {
			return null;
		}

		$known = null;

		foreach ( $sites[ self::key( $issue->path, $issue->code ) ] ?? array() as $site ) {
			if ( vsprintf( self::ENGLISH[ $site['rule'] ], $site['args'] ) !== $issue->message ) {
				continue;
			}

			// Two rules that write the same sentence are never told apart by a guess.
			if ( null !== $known && $known['rule'] !== $site['rule'] ) {
				return null;
			}

			$known = $site;
		}

		if ( null === $known ) {
			return null;
		}

		// A genuine report is used up once the issue is known, even when the translation then fails: the next copy of the tuple must not ask gettext again.
		--$tally[ $report ];

		$text = self::translated( $known['rule'], $known['args'] );

		if ( null === $text ) {
			return null;
		}

		return new Issue( $issue->path, $issue->code, $text );
	}

	/**
	 * Counts the (path, code, message) reports of the parse.
	 *
	 * @param Issue[] $issues The issues of the second parse.
	 * @return array<string, int>
	 */
	private static function tally( array $issues ): array {
		$tally = array();

		foreach ( $issues as $issue ) {
			$report = self::key( $issue->path, $issue->code, $issue->message );

			$tally[ $report ] = ( $tally[ $report ] ?? 0 ) + 1;
		}

		return $tally;
	}

	/**
	 * One key for a list of texts, in which no text can run into its neighbour: every part is written after its own length, so any bytes (a dot, a colon, a NUL, invalid UTF-8) in a path or a message are safe.
	 *
	 * @param string ...$parts The texts.
	 */
	private static function key( string ...$parts ): string {
		$key = '';

		foreach ( $parts as $part ) {
			$key .= strlen( $part ) . ':' . $part;
		}

		return $key;
	}

	/**
	 * Notes one place where an issue with a code can arise at a path, and the rule and the arguments of the sentence the schema writes there.
	 *
	 * @param array<string, list<array{rule: string, args: list<int|string>}>> $sites The places so far.
	 * @param string                                                           $path  The path of the issue.
	 * @param string                                                           $code  The code of the issue.
	 * @param string                                                           $rule  The rule of the sentence.
	 * @param list<int|string>                                                 $args  The arguments of the sentence, in the order of its placeholders.
	 */
	private static function add( array &$sites, string $path, string $code, string $rule, array $args ): void {
		$sites[ self::key( $path, $code ) ][] = array(
			'rule' => $rule,
			'args' => $args,
		);
	}

	/**
	 * Walks the input the way SettingsSchema::parse() walks it and notes every place where it can report something, with the typed evidence of that place.
	 *
	 * @param array<array-key, mixed> $input      The input.
	 * @param string[]|null           $post_types Registered post types, or null.
	 * @param string[]|null           $taxonomies Registered taxonomies, or null.
	 * @param Settings|null           $basis      The basis, or null.
	 * @return array<string, list<array{rule: string, args: list<int|string>}>>
	 */
	private static function sites( array $input, ?array $post_types, ?array $taxonomies, ?Settings $basis ): array {
		$sites    = array();
		$mappings = self::prospective_mappings( $input, $basis );

		if ( null !== $mappings['reason'] ) {
			self::add( $sites, 'acf_mappings', $mappings['reason'], 'mapping_refusal', array( $mappings['reason'] ) );
		}

		if ( null !== $basis && $mappings['valid'] && array_key_exists( 'acf_mappings', $input ) ) {
			self::stale_sites( $sites, $input, $basis, $mappings['set'] );
		}

		$global = Variables::names( $mappings['set'] );

		foreach ( $input as $key => $value ) {
			$path = (string) $key;

			if ( ! is_string( $key ) ) {
				self::add( $sites, $path, 'unknown_key', 'unknown_setting', array( $path ) );
				continue;
			}

			if ( 'version' === $key ) {
				if ( Settings::VERSION !== $value ) {
					self::add( $sites, $path, 'readonly', 'readonly', array() );
				}
				continue;
			}

			if ( 'post_types' === $key || 'taxonomies' === $key ) {
				self::entry_sites( $sites, $key, $value, 'post_types' === $key ? $post_types : $taxonomies, $mappings['set'] );
				continue;
			}

			if ( 'acf_mappings' === $key ) {
				continue;
			}

			self::scalar_sites( $sites, $key, $value, $global );
		}

		return $sites;
	}

	/**
	 * The mappings the document will hold once the input is applied, as the schema judges them first: those of the input when it has the key (null puts the registry back to none), else those of the basis, else none. A refused
	 * list gives none, is not valid and names its fixed reason (only when the reason is one of the ten the family knows).
	 *
	 * @param array<array-key, mixed> $input The input.
	 * @param Settings|null           $basis The basis, or null.
	 * @return array{set: MappingSet, valid: bool, reason: ?string}
	 */
	private static function prospective_mappings( array $input, ?Settings $basis ): array {
		if ( ! array_key_exists( 'acf_mappings', $input ) ) {
			return array(
				'set'    => null === $basis ? MappingSet::none() : $basis->acf_mappings(),
				'valid'  => true,
				'reason' => null,
			);
		}

		if ( null === $input['acf_mappings'] ) {
			return array(
				'set'    => MappingSet::none(),
				'valid'  => true,
				'reason' => null,
			);
		}

		try {
			return array(
				'set'    => MappingSet::from_list( $input['acf_mappings'] ),
				'valid'  => true,
				'reason' => null,
			);
		} catch ( MappingException $refusal ) {
			return array(
				'set'    => MappingSet::none(),
				'valid'  => false,
				'reason' => in_array( $refusal->reason(), self::MAPPING_REASONS, true ) ? $refusal->reason() : null,
			);
		}
	}

	/**
	 * The stored templates of the basis that the input does not replace and that a change of the mappings strands: the four global ones and the two of every stored post type that the input does not clear (the taxonomies have none).
	 *
	 * @param array<string, list<array{rule: string, args: list<int|string>}>> $sites The places so far.
	 * @param array<array-key, mixed>                                          $input The input; it has the key acf_mappings.
	 * @param Settings                                                         $basis The settings the input is applied to.
	 * @param MappingSet                                                       $set   The prospective mappings.
	 */
	private static function stale_sites( array &$sites, array $input, Settings $basis, MappingSet $set ): void {
		$stored = $basis->to_array();
		$was    = Variables::names( $basis->acf_mappings() );
		$now    = Variables::names( $set );

		foreach ( array_keys( self::TEMPLATE_LIMITS ) as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				continue;
			}

			self::stale_site( $sites, $key, $stored[ $key ] ?? '', $was, $now );
		}

		$types = $stored['post_types'] ?? array();
		$sent  = $input['post_types'] ?? array();

		if ( ! is_array( $types ) ) {
			return;
		}

		foreach ( $types as $slug => $entry ) {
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

				self::stale_site( $sites, 'post_types.' . $slug . '.' . $field, $entry[ $field ] ?? '', Variables::names( $basis->acf_mappings(), $slug ), Variables::names( $set, $slug ) );
			}
		}
	}

	/**
	 * Notes one stored template that uses a variable the old registry provided there and the new one does not (a variable that was not registered there before is no one's doing and is not noted).
	 *
	 * @param array<string, list<array{rule: string, args: list<int|string>}>> $sites The places so far.
	 * @param string                                                           $path  The path of the template.
	 * @param mixed                                                            $text  The stored template text.
	 * @param array                                                            $was   The variable names allowed there with the old mappings.
	 * @param array                                                            $now   The variable names allowed there with the new mappings.
	 *
	 * @phpstan-param list<string> $was
	 * @phpstan-param list<string> $now
	 */
	private static function stale_site( array &$sites, string $path, mixed $text, array $was, array $now ): void {
		if ( ! is_string( $text ) || '' === $text ) {
			return;
		}

		preg_match_all( self::VARIABLE_PATTERN, $text, $found );

		$lost = array_values(
			array_filter(
				Variables::only_names( $found[1] ),
				static fn ( string $name ): bool => in_array( $name, $was, true ) && ! in_array( $name, $now, true )
			)
		);

		if ( array() !== $lost ) {
			self::add( $sites, $path, 'unknown_token', 'stale_template', array( $path, '{' . implode( '}, {', $lost ) . '}' ) );
		}
	}

	/**
	 * The places of one setting of the root of the input (the key is a string that is neither the version nor one of the three documents).
	 *
	 * @param array<string, list<array{rule: string, args: list<int|string>}>> $sites     The places so far.
	 * @param string                                                           $key       The setting key.
	 * @param mixed                                                            $value     The submitted value.
	 * @param array                                                            $variables The variable names of the prospective mappings (global scope).
	 *
	 * @phpstan-param list<string> $variables
	 */
	private static function scalar_sites( array &$sites, string $key, mixed $value, array $variables ): void {
		$family = self::family( $key );

		if ( null === $family ) {
			self::add( $sites, $key, 'unknown_key', 'unknown_setting', array( $key ) );

			return;
		}

		if ( null === $value ) {
			return;
		}

		switch ( $family ) {
			case 'choice':
				$choices = match ( $key ) {
					'separator' => Settings::SEPARATORS,
					'twitter_card' => Settings::TWITTER_CARDS,
					default => Settings::SCHEMA_SITE_TYPES,
				};

				if ( ! is_string( $value ) || ! in_array( $value, $choices, true ) ) {
					self::add( $sites, $key, 'invalid_choice', 'choice', array( $key, implode( ' ', $choices ) ) );
				}
				break;

			case 'bool':
				if ( ! is_bool( $value ) ) {
					self::add( $sites, $key, 'invalid_type', 'bool', array( $key ) );
				}
				break;

			case 'integer':
				[$min, $max] = self::INTEGER_RANGES[ $key ];

				if ( ! is_int( $value ) ) {
					self::add( $sites, $key, 'invalid_type', 'whole_number', array( $key ) );
				} elseif ( $value < $min || $value > $max ) {
					self::add( $sites, $key, 'out_of_range', 'range', array( $key, $min, $max ) );
				}
				break;

			case 'id_list':
				self::id_list_sites( $sites, $key, $value, Settings::SITEMAP_EXCLUDE_LIMITS[ $key ] );
				break;

			case 'site_name':
				self::site_name_sites( $sites, $key, $value );
				break;

			case 'hosts':
				self::host_sites( $sites, $key, $value );
				break;

			case 'image':
				if ( ! is_string( $value ) ) {
					self::add( $sites, $key, 'invalid_type', 'text', array( $key ) );
				} elseif ( '' !== trim( $value ) && null === Url::sanitize( $value ) ) {
					self::add( $sites, $key, 'invalid_url', 'url', array( $key ) );
				}
				break;

			default:
				self::template_sites( $sites, $key, $value, self::TEMPLATE_LIMITS[ $key ], $variables );
				break;
		}
	}

	/**
	 * The family of a setting key of the root of the input, or null when the key is no setting.
	 *
	 * @param string $key The setting key.
	 */
	private static function family( string $key ): ?string {
		return match ( true ) {
			isset( self::TEMPLATE_LIMITS[ $key ] ) => 'template',
			isset( self::INTEGER_RANGES[ $key ] ) => 'integer',
			isset( Settings::SITEMAP_EXCLUDE_LIMITS[ $key ] ) => 'id_list',
			'redirects_allowed_hosts' === $key => 'hosts',
			in_array( $key, self::BOOL_KEYS, true ) => 'bool',
			in_array( $key, self::CHOICE_KEYS, true ) => 'choice',
			'default_social_image' === $key => 'image',
			'schema_site_name' === $key => 'site_name',
			default => null,
		};
	}

	/**
	 * The places of one list of IDs: not a list, more items than the limit (counted as submitted), the first item that is no positive whole number.
	 *
	 * @param array<string, list<array{rule: string, args: list<int|string>}>> $sites The places so far.
	 * @param string                                                           $path  The path (the key) of the list.
	 * @param mixed                                                            $value The submitted value, never null.
	 * @param int                                                              $limit The most items the list takes.
	 */
	private static function id_list_sites( array &$sites, string $path, mixed $value, int $limit ): void {
		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			self::add( $sites, $path, 'invalid_type', 'id_list_type', array( $path ) );

			return;
		}

		if ( count( $value ) > $limit ) {
			self::add( $sites, $path, 'too_many', 'id_list_size', array( $path, $limit ) );

			return;
		}

		foreach ( $value as $id ) {
			if ( ! is_int( $id ) || $id < 1 ) {
				self::add( $sites, $path, 'invalid_id', 'id_list_item', array( $path ) );

				return;
			}
		}
	}

	/**
	 * The places of the public site name: not a string, too many bytes as submitted, not UTF-8, too many bytes once normalised, not stable under a second normalisation.
	 *
	 * @param array<string, list<array{rule: string, args: list<int|string>}>> $sites The places so far.
	 * @param string                                                           $path  The path (the key) of the name.
	 * @param mixed                                                            $value The submitted value, never null.
	 */
	private static function site_name_sites( array &$sites, string $path, mixed $value ): void {
		if ( ! is_string( $value ) ) {
			self::add( $sites, $path, 'invalid_type', 'text', array( $path ) );

			return;
		}

		if ( strlen( $value ) > Settings::SCHEMA_SITE_NAME_MAX_BYTES ) {
			self::add( $sites, $path, 'too_long', 'bytes', array( $path, Settings::SCHEMA_SITE_NAME_MAX_BYTES ) );

			return;
		}

		if ( ! mb_check_encoding( $value, 'UTF-8' ) ) {
			self::add( $sites, $path, 'invalid_utf8', 'utf8', array( $path ) );

			return;
		}

		$text = Text::from_html( $value );

		if ( strlen( $text ) > Settings::SCHEMA_SITE_NAME_MAX_BYTES ) {
			self::add( $sites, $path, 'too_long', 'bytes', array( $path, Settings::SCHEMA_SITE_NAME_MAX_BYTES ) );

			return;
		}

		if ( Text::from_html( $text ) !== $text ) {
			self::add( $sites, $path, 'invalid_text', 'plain_text', array( $path ) );
		}
	}

	/**
	 * The places of the list of redirect hosts: not a list, more entries than the limit (counted as submitted), the first entry that is no host name (its position counted from one).
	 *
	 * @param array<string, list<array{rule: string, args: list<int|string>}>> $sites The places so far.
	 * @param string                                                           $path  The path (the key) of the list.
	 * @param mixed                                                            $value The submitted value, never null.
	 */
	private static function host_sites( array &$sites, string $path, mixed $value ): void {
		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			self::add( $sites, $path, 'invalid_type', 'host_list_type', array( $path ) );

			return;
		}

		if ( count( $value ) > Settings::REDIRECT_HOSTS_MAX ) {
			self::add( $sites, $path, 'too_many', 'host_list_size', array( $path, Settings::REDIRECT_HOSTS_MAX ) );

			return;
		}

		foreach ( $value as $index => $entry ) {
			if ( ! self::is_host_name( $entry ) ) {
				self::add( $sites, $path, 'invalid_host', 'host_entry', array( $index + 1, $path ) );

				return;
			}
		}
	}

	/**
	 * Whether one entry of the list of hosts is a host name: a text of 1 to 253 bytes that fits the public grammar once its ASCII capitals are written in lower case.
	 *
	 * @param mixed $entry One entry of the list as submitted.
	 */
	private static function is_host_name( mixed $entry ): bool {
		if ( ! is_string( $entry ) || '' === $entry || strlen( $entry ) > Settings::REDIRECT_HOST_MAX_BYTES ) {
			return false;
		}

		return 1 === preg_match( Settings::REDIRECT_HOST_PATTERN, strtolower( $entry ) );
	}

	/**
	 * The places of one template: not a string, not UTF-8, longer than the limit in characters once normalised (then nothing else is judged), unknown tokens.
	 *
	 * @param array<string, list<array{rule: string, args: list<int|string>}>> $sites     The places so far.
	 * @param string                                                           $path      The path of the template.
	 * @param mixed                                                            $value     The submitted value.
	 * @param int                                                              $limit     The most characters the template takes.
	 * @param array                                                            $variables The variable names of the mappings the template may use here.
	 *
	 * @phpstan-param list<string> $variables
	 */
	private static function template_sites( array &$sites, string $path, mixed $value, int $limit, array $variables ): void {
		if ( null === $value ) {
			return;
		}

		if ( ! is_string( $value ) ) {
			self::add( $sites, $path, 'invalid_type', 'text', array( $path ) );

			return;
		}

		if ( ! mb_check_encoding( $value, 'UTF-8' ) ) {
			self::add( $sites, $path, 'invalid_utf8', 'utf8', array( $path ) );

			return;
		}

		$text = Text::plain( $value );

		if ( '' === $text ) {
			return;
		}

		if ( Text::length( $text ) > $limit ) {
			self::add( $sites, $path, 'too_long', 'chars', array( $path, $limit ) );

			return;
		}

		$unknown = TemplateEngine::unknown_tokens( $text, $variables );

		if ( array() !== $unknown ) {
			self::add( $sites, $path, 'unknown_token', 'unknown_tokens', array( $path, '{' . implode( '}, {', $unknown ) . '}' ) );
		}
	}

	/**
	 * The places of the per post type or per taxonomy entries, as the schema walks them: the object itself, then every slug (a slug that is no slug or no registered type ends the walk of its entry), then every field of the entry.
	 *
	 * @param array<string, list<array{rule: string, args: list<int|string>}>> $sites The places so far.
	 * @param string                                                           $group Either post_types or taxonomies.
	 * @param mixed                                                            $value The submitted value.
	 * @param string[]|null                                                    $known Registered slugs the entries may name, or null to accept any valid slug.
	 * @param MappingSet                                                       $set   The prospective mappings: a post type template may use the variables whose scope holds the type, a taxonomy template none.
	 */
	private static function entry_sites( array &$sites, string $group, mixed $value, ?array $known, MappingSet $set ): void {
		if ( ! is_array( $value ) ) {
			self::add( $sites, $group, 'invalid_type', 'slug_object', array( $group ) );

			return;
		}

		foreach ( $value as $slug => $entry ) {
			$path = $group . '.' . $slug;

			if ( ! is_string( $slug ) || 1 !== preg_match( self::SLUG_PATTERN, $slug ) ) {
				self::add( $sites, $path, 'invalid_key', 'slug_invalid', array( (string) $slug ) );
				continue;
			}

			if ( null !== $known && ! in_array( $slug, $known, true ) ) {
				self::add( $sites, $path, 'unknown_type', 'type_unsupported', array( $slug ) );
				continue;
			}

			if ( null === $entry ) {
				continue;
			}

			if ( ! is_array( $entry ) ) {
				self::add( $sites, $path, 'invalid_type', 'entry_object', array( $path ) );
				continue;
			}

			foreach ( $entry as $field => $field_value ) {
				$field_path = $path . '.' . $field;

				if ( 'noindex' === $field || 'sitemap' === $field ) {
					if ( null !== $field_value && ! is_bool( $field_value ) ) {
						self::add( $sites, $field_path, 'invalid_type', 'bool', array( $field_path ) );
					}
					continue;
				}

				if ( is_string( $field ) && isset( self::ENTRY_TEMPLATE_LIMITS[ $field ] ) ) {
					self::template_sites( $sites, $field_path, $field_value, self::ENTRY_TEMPLATE_LIMITS[ $field ], 'post_types' === $group ? Variables::names( $set, $slug ) : array() );
					continue;
				}

				self::add( $sites, $field_path, 'unknown_key', 'unknown_field', array( $field_path ) );
			}
		}
	}

	/**
	 * The sentence of a rule through gettext: one literal text per rule, the arguments are never translated. A translation that does not fit the arguments (a placeholder more than the sentence has, or a format that is not
	 * one) gives null, and the issue stays as it was.
	 *
	 * @param string           $rule The rule.
	 * @param list<int|string> $args The arguments of the sentence, in the order of its placeholders.
	 */
	private static function translated( string $rule, array $args ): ?string {
		try {
			return match ( $rule ) {
				'unknown_setting' => sprintf(
					/* translators: %s: the name of a setting that was sent and is not known, as it was sent */
					__( 'Unknown setting "%s".', 'magnero-seo' ),
					...$args
				),
				'readonly' => sprintf(
					/* translators: "version" is the name of a setting in the request and stays as it is */
					__( '"version" is read-only.', 'magnero-seo' ),
					...$args
				),
				'mapping_refusal' => sprintf(
					/* translators: %s: the fixed code of the reason the list of field mappings was refused, such as mapping_alias_duplicate; it is an identifier and stays as it is. "acf_mappings" is the name of a setting in the request and stays as it is */
					__( '"acf_mappings" is not a valid list of field mappings (%s).', 'magnero-seo' ),
					...$args
				),
				'stale_template' => sprintf(
					/* translators: 1: the path of a template that is already saved, as it is in the request, 2: the template variables in braces, separated by commas; they are names and stay as they are */
					__( '"%1$s" still uses template variables that the new field mappings do not provide here: %2$s. Change the template in the same request.', 'magnero-seo' ),
					...$args
				),
				'choice' => sprintf(
					/* translators: 1: the name of a setting or an SEO field, as it is in the request, 2: the words it takes, separated by spaces; they are values and are not translated */
					__( '"%1$s" must be one of: %2$s.', 'magnero-seo' ),
					...$args
				),
				'bool' => sprintf(
					/* translators: %s: the name of a setting or an SEO field, as it is in the request; true, false and null are the values of the request and stay as they are */
					__( '"%s" must be true, false or null.', 'magnero-seo' ),
					...$args
				),
				'text' => sprintf(
					/* translators: %s: the name of a setting or an SEO field, as it is in the request; null is the value of the request and stays as it is */
					__( '"%s" must be a string or null.', 'magnero-seo' ),
					...$args
				),
				'url' => sprintf(
					/* translators: %s: the name of a setting, as it is in the request; http and https are the names of the schemes and stay as they are */
					__( '"%s" must be an absolute http or https URL.', 'magnero-seo' ),
					...$args
				),
				'whole_number' => sprintf(
					/* translators: %s: the name of a setting, as it is in the request; null is the value of the request and stays as it is */
					__( '"%s" must be a whole number or null.', 'magnero-seo' ),
					...$args
				),
				'range' => sprintf(
					/* translators: 1: the name of a setting, as it is in the request, 2: the smallest number it takes, 3: the largest number it takes */
					__( '"%1$s" must be from %2$d to %3$d.', 'magnero-seo' ),
					...$args
				),
				'bytes' => sprintf(
					/* translators: 1: the name of a setting, as it is in the request, 2: the largest number of bytes (not characters) of the text */
					__( '"%1$s" must not exceed %2$d bytes.', 'magnero-seo' ),
					...$args
				),
				'utf8' => sprintf(
					/* translators: %s: the name of a setting or an SEO field, as it is in the request */
					__( '"%s" must be valid UTF-8.', 'magnero-seo' ),
					...$args
				),
				'plain_text' => sprintf(
					/* translators: %s: the name of a setting, as it is in the request */
					__( '"%s" must be plain text: it still holds an entity or markup that a second pass would change.', 'magnero-seo' ),
					...$args
				),
				'id_list_type' => sprintf(
					/* translators: %s: the name of a setting, as it is in the request; null is the value of the request and stays as it is */
					__( '"%s" must be a list of positive whole numbers or null.', 'magnero-seo' ),
					...$args
				),
				'id_list_size' => sprintf(
					/* translators: 1: the name of a setting, as it is in the request, 2: the most items the list takes */
					__( '"%1$s" must not have more than %2$d items.', 'magnero-seo' ),
					...$args
				),
				'id_list_item' => sprintf(
					/* translators: %s: the name of a setting, as it is in the request */
					__( '"%s" must only contain positive whole numbers.', 'magnero-seo' ),
					...$args
				),
				'host_list_type' => sprintf(
					/* translators: %s: the name of a setting, as it is in the request; null is the value of the request and stays as it is */
					__( '"%s" must be a list of host names or null.', 'magnero-seo' ),
					...$args
				),
				'host_list_size' => sprintf(
					/* translators: 1: the name of a setting, as it is in the request, 2: the most entries the list takes */
					__( '"%1$s" must not have more than %2$d entries.', 'magnero-seo' ),
					...$args
				),
				'host_entry' => sprintf(
					/* translators: 1: the position of the entry in the list, counted from one, 2: the name of the setting, as it is in the request */
					__( 'Entry %1$d of "%2$s" is not a host name: use letters, digits and inner hyphens in labels separated by dots, with no scheme, port, path, user information, wildcard or pattern.', 'magnero-seo' ),
					...$args
				),
				'chars' => sprintf(
					/* translators: 1: the name of a setting or an SEO field, as it is in the request, 2: the largest number of characters of the text */
					__( '"%1$s" must not exceed %2$d characters.', 'magnero-seo' ),
					...$args
				),
				'unknown_tokens' => sprintf(
					/* translators: 1: the name of a setting or an SEO field, as it is in the request, 2: the unknown template tokens in braces, separated by commas; they are names and stay as they are */
					__( '"%1$s" uses unknown template tokens: %2$s.', 'magnero-seo' ),
					...$args
				),
				'slug_object' => sprintf(
					/* translators: %s: the name of a setting, as it is in the request */
					__( '"%s" must be an object keyed by slug.', 'magnero-seo' ),
					...$args
				),
				'slug_invalid' => sprintf(
					/* translators: %s: the slug of a post type or a taxonomy, as it was sent */
					__( '"%s" is not a valid slug.', 'magnero-seo' ),
					...$args
				),
				'type_unsupported' => sprintf(
					/* translators: %s: the slug of a post type or a taxonomy, as it was sent */
					__( '"%s" is not a registered, supported type.', 'magnero-seo' ),
					...$args
				),
				'entry_object' => sprintf(
					/* translators: %s: the path of the settings of a post type or a taxonomy, as it is in the request; null is the value of the request and stays as it is */
					__( '"%s" must be an object or null.', 'magnero-seo' ),
					...$args
				),
				'unknown_field' => sprintf(
					/* translators: %s: the path of a field that was sent and is not known, as it was sent */
					__( 'Unknown field "%s".', 'magnero-seo' ),
					...$args
				),
				default => null,
			};
		} catch ( ArgumentCountError | ValueError ) {
			return null;
		}
	}
}
