<?php
/**
 * The words of the validation issues of the per object SEO fields, in the language of the person who sees them.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Localization;

use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\MetaSchema;
use MagneroSEO\Domain\TemplateEngine;
use MagneroSEO\Domain\Text;
use MagneroSEO\Domain\Url;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The presentation of the ten validation branches of MetaSchema::validate(). Only a caller that has just run MetaSchema::validate() on a patch asks, and it hands over the issue, the SAME patch and the SAME list of registered
 * variable names the validation used (one snapshot, never read again here). An issue is known only when all of this agrees: its code and path belong to one rule of the schema (the same code means a switch for a switch field and
 * a text for any other, so the path decides); the patch really holds that field; the schema itself, run again on that one field with the same variables, reports that very issue; and the English sentence rebuilt here from
 * the typed evidence of the rule (the path, the constants of the schema, the unknown token names found in the submitted text) is, byte for byte, the message of the issue. Anything else (an issue of another family, a patch that
 * does not match, a sentence that differs by one byte) is "unknown" and comes back exactly as it was: nothing is guessed, reverse-translated or handed to gettext as a variable.
 *
 * Each rule has ONE literal text of the plugin domain, with its placeholders, so the extractor and the catalog see it; the field names, the choices, the number bound, the limits, the token names and the date examples are
 * arguments or fixed words and are never translated. The Domain, the Issue objects, their codes and paths and the REST rows are not changed by any of this: the caller uses the result only where it shows a sentence.
 *
 * A notice must show the language of the person at the moment it is shown, and it is kept for up to two minutes, so a recognized issue is recorded as a compact descriptor (see describe()) and the sentence is made by render() when
 * the notice is shown. A descriptor is a closed array of exactly six keys and holds no value of the patch: the marker KIND, the version 1, the rule name, the path, the unknown token names (only for the rule unknown_token)
 * and the canonical English sentence as the fallback. render() accepts it only when the keys, the rule, the path of the rule's family, the token names and the canonical sentence rebuilt from them all agree, and gives null
 * for anything else. No hook, option, transient, locale switch or I/O is used here.
 */
final class MetaIssueMessages {

	/**
	 * The marker of a descriptor.
	 */
	public const KIND = 'magneroseo.meta_issue';

	/**
	 * The version of the descriptor shape.
	 */
	public const VERSION = 1;

	/**
	 * The ten rules, one per validation branch.
	 */
	private const RULES = array( 'unknown_key', 'bool', 'number', 'text', 'utf8', 'choice', 'datetime', 'url', 'too_long', 'unknown_token' );

	/**
	 * The shape of a token name of a template.
	 */
	private const TOKEN_NAME = '/\A[A-Za-z_][A-Za-z0-9_]*\z/D';

	/**
	 * The sentence of an issue in the language of the moment, or the sentence it already has when it is not a known issue of MetaSchema.
	 *
	 * @param Issue                   $issue      An issue that MetaSchema::validate() returned for $patch.
	 * @param array<array-key, mixed> $patch      The patch that was validated.
	 * @param array<array-key, mixed> $additional The registered variable names that the validation used.
	 */
	public static function message( Issue $issue, array $patch, array $additional = array() ): string {
		$known = self::identify( $issue, $patch, $additional );

		if ( null === $known ) {
			return $issue->message;
		}

		return self::translated( $known['rule'], $issue->path, $known['tokens'] ) ?? $issue->message;
	}

	/**
	 * The descriptor of a known issue for a notice, or null for any other issue (which is then recorded as its message, as always).
	 *
	 * @param Issue                   $issue      An issue that MetaSchema::validate() returned for $patch.
	 * @param array<array-key, mixed> $patch      The patch that was validated.
	 * @param array<array-key, mixed> $additional The registered variable names that the validation used.
	 * @return array{kind: string, v: int, rule: string, path: string, tokens: list<string>, canonical: string}|null
	 */
	public static function describe( Issue $issue, array $patch, array $additional = array() ): ?array {
		$known = self::identify( $issue, $patch, $additional );

		if ( null === $known ) {
			return null;
		}

		return array(
			'kind'      => self::KIND,
			'v'         => self::VERSION,
			'rule'      => $known['rule'],
			'path'      => $issue->path,
			'tokens'    => $known['tokens'],
			'canonical' => $issue->message,
		);
	}

	/**
	 * The sentence of a recorded descriptor in the language of the moment, or null when the record is not a descriptor of this version that agrees with itself (nothing is then shown for it).
	 *
	 * @param array<array-key, mixed> $descriptor A recorded descriptor.
	 */
	public static function render( array $descriptor ): ?string {
		$known = self::accept( $descriptor );

		if ( null === $known ) {
			return null;
		}

		return self::translated( $known['rule'], $known['path'], $known['tokens'] );
	}

	/**
	 * The rule and the unknown token names of an issue, when it is a genuine issue of MetaSchema for this patch; null otherwise.
	 *
	 * @param Issue                   $issue      The issue.
	 * @param array<array-key, mixed> $patch      The patch.
	 * @param array<array-key, mixed> $additional The registered variable names.
	 * @return array{rule: string, tokens: list<string>}|null
	 */
	private static function identify( Issue $issue, array $patch, array $additional ): ?array {
		$path = $issue->path;
		$rule = self::rule_of( $issue->code, $path );

		// A PHP array turns a key such as "5" into the integer 5, and (string) turns it back: the path of an issue finds its own entry.
		if ( null === $rule || ! array_key_exists( $path, $patch ) ) {
			return null;
		}

		$tokens = array();

		if ( 'unknown_key' !== $rule ) {
			$value = $patch[ $path ];

			if ( null === $value ) {
				return null;
			}

			if ( 'unknown_token' === $rule ) {
				if ( ! is_string( $value ) ) {
					return null;
				}

				$tokens = array_values( TemplateEngine::unknown_tokens( Text::plain( $value ), $additional ) );
			}

			if ( ! self::reported( $issue, $value, $additional ) ) {
				return null;
			}
		}

		$english = self::canonical( $rule, $path, $tokens );

		return null !== $english && $english === $issue->message ? array(
			'rule'   => $rule,
			'tokens' => $tokens,
		) : null;
	}

	/**
	 * Whether the schema itself, asked about this one field, reports exactly this issue.
	 *
	 * @param Issue                   $issue      The issue.
	 * @param mixed                   $value      The submitted value of its field.
	 * @param array<array-key, mixed> $additional The registered variable names.
	 */
	private static function reported( Issue $issue, mixed $value, array $additional ): bool {
		foreach ( MetaSchema::validate( array( $issue->path => $value ), $additional ) as $again ) {
			if ( $again->path === $issue->path && $again->code === $issue->code && $again->message === $issue->message ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The rule that a code and a path belong to, or null when the pair is not one of the schema.
	 *
	 * @param string $code The code of the issue.
	 * @param string $path The path of the issue.
	 */
	private static function rule_of( string $code, string $path ): ?string {
		$rule = match ( $code ) {
			'unknown_key' => 'unknown_key',
			'invalid_type' => in_array( $path, MetaSchema::BOOL_FIELDS, true ) ? 'bool' : 'text',
			'invalid_number' => 'number',
			'invalid_utf8' => 'utf8',
			'invalid_choice' => 'choice',
			'invalid_datetime' => 'datetime',
			'invalid_url' => 'url',
			'too_long' => 'too_long',
			'unknown_token' => 'unknown_token',
			default => null,
		};

		return null !== $rule && self::in_family( $rule, $path ) ? $rule : null;
	}

	/**
	 * Whether a path is one that the rule can be reported for.
	 *
	 * @param string $rule The rule.
	 * @param string $path The path.
	 */
	private static function in_family( string $rule, string $path ): bool {
		$not_switch_or_number = ! in_array( $path, MetaSchema::BOOL_FIELDS, true ) && ! in_array( $path, MetaSchema::NUMBER_FIELDS, true );

		return match ( $rule ) {
			'unknown_key' => ! in_array( $path, MetaSchema::FIELDS, true ),
			'bool' => in_array( $path, MetaSchema::BOOL_FIELDS, true ),
			'number' => in_array( $path, MetaSchema::NUMBER_FIELDS, true ),
			'text', 'utf8' => $not_switch_or_number && in_array( $path, MetaSchema::FIELDS, true ),
			'choice' => isset( MetaSchema::CHOICE_FIELDS[ $path ] ),
			'datetime' => in_array( $path, MetaSchema::DATETIME_FIELDS, true ),
			'url' => in_array( $path, MetaSchema::URL_FIELDS, true ),
			'too_long', 'unknown_token' => $not_switch_or_number && isset( MetaSchema::TEXT_LIMITS[ $path ] ) && ! in_array( $path, MetaSchema::DATETIME_FIELDS, true ),
			default => false,
		};
	}

	/**
	 * The parts of a recorded descriptor when it is a closed, current and self-consistent one; null otherwise.
	 *
	 * @param array<array-key, mixed> $descriptor A recorded descriptor.
	 * @return array{rule: string, path: string, tokens: list<string>}|null
	 */
	private static function accept( array $descriptor ): ?array {
		$keys = array_keys( $descriptor );

		sort( $keys );

		if ( array( 'canonical', 'kind', 'path', 'rule', 'tokens', 'v' ) !== $keys ) {
			return null;
		}

		$rule   = $descriptor['rule'];
		$path   = $descriptor['path'];
		$tokens = $descriptor['tokens'];

		if ( self::KIND !== $descriptor['kind'] || self::VERSION !== $descriptor['v'] || ! is_string( $descriptor['canonical'] ) || ! is_string( $rule ) || ! is_string( $path ) || ! is_array( $tokens ) ) {
			return null;
		}

		if ( ! in_array( $rule, self::RULES, true ) || ! self::in_family( $rule, $path ) || ! array_is_list( $tokens ) ) {
			return null;
		}

		$names = array();

		foreach ( $tokens as $name ) {
			if ( ! is_string( $name ) || 1 !== preg_match( self::TOKEN_NAME, $name ) || in_array( $name, $names, true ) ) {
				return null;
			}

			$names[] = $name;
		}

		// Names belong to the rule unknown_token alone, and that rule needs at least one.
		if ( ( 'unknown_token' === $rule ) === ( array() === $names ) ) {
			return null;
		}

		$english = self::canonical( $rule, $path, $names );

		if ( null === $english || $english !== $descriptor['canonical'] ) {
			return null;
		}

		return array(
			'rule'   => $rule,
			'path'   => $path,
			'tokens' => $names,
		);
	}

	/**
	 * The English sentence of a rule, written the way MetaSchema::validate() writes it, from the typed evidence only.
	 *
	 * @param string             $rule   The rule.
	 * @param string             $path   The path.
	 * @param array<int, string> $tokens The unknown token names (the rule unknown_token only).
	 *
	 * @phpstan-param list<string> $tokens
	 */
	private static function canonical( string $rule, string $path, array $tokens ): ?string {
		if ( ! self::in_family( $rule, $path ) ) {
			return null;
		}

		return match ( $rule ) {
			'unknown_key' => sprintf( 'Unknown meta field "%s".', $path ),
			'bool' => sprintf( '"%s" must be true, false or null.', $path ),
			'number' => sprintf( '"%s" must be -1 (no limit) or a whole number from 0 to %d, as a number or as digits only.', $path, MetaSchema::NUMBER_MAX ),
			'text' => sprintf( '"%s" must be a string or null.', $path ),
			'utf8' => sprintf( '"%s" must be valid UTF-8.', $path ),
			'choice' => sprintf( '"%s" must be one of: %s.', $path, implode( ' ', MetaSchema::CHOICE_FIELDS[ $path ] ) ),
			'datetime' => sprintf( '"%s" must be a date and time with its zone, such as 2026-12-31T23:59:59Z or 2026-12-31T23:59:59+02:00, or empty.', $path ),
			'url' => sprintf( '"%s" must be an absolute http or https URL of at most %d characters without credentials.', $path, Url::MAX_LENGTH ),
			'too_long' => sprintf( '"%s" must not exceed %d characters.', $path, MetaSchema::TEXT_LIMITS[ $path ] ),
			'unknown_token' => array() === $tokens ? null : sprintf( '"%s" uses unknown template tokens: %s.', $path, '{' . implode( '}, {', $tokens ) . '}' ),
			default => null,
		};
	}

	/**
	 * The sentence of a rule through gettext: one literal text per rule, the arguments are never translated.
	 *
	 * @param string             $rule   The rule.
	 * @param string             $path   The path.
	 * @param array<int, string> $tokens The unknown token names (the rule unknown_token only).
	 *
	 * @phpstan-param list<string> $tokens
	 */
	private static function translated( string $rule, string $path, array $tokens ): ?string {
		if ( ! self::in_family( $rule, $path ) ) {
			return null;
		}

		return match ( $rule ) {
			'unknown_key' => sprintf(
				/* translators: %s: the name of a field that was sent and is not known, as it was sent */
				__( 'Unknown meta field "%s".', 'magnero-seo' ),
				$path
			),
			'bool' => sprintf(
				/* translators: %s: the name of an SEO field, as it is in the request; true, false and null are the values of the request and stay as they are */
				__( '"%s" must be true, false or null.', 'magnero-seo' ),
				$path
			),
			'number' => sprintf(
				/* translators: 1: the name of an SEO field, as it is in the request, 2: the largest number the field takes */
				__( '"%1$s" must be -1 (no limit) or a whole number from 0 to %2$d, as a number or as digits only.', 'magnero-seo' ),
				$path,
				MetaSchema::NUMBER_MAX
			),
			'text' => sprintf(
				/* translators: %s: the name of an SEO field, as it is in the request; null is the value of the request and stays as it is */
				__( '"%s" must be a string or null.', 'magnero-seo' ),
				$path
			),
			'utf8' => sprintf(
				/* translators: %s: the name of an SEO field, as it is in the request */
				__( '"%s" must be valid UTF-8.', 'magnero-seo' ),
				$path
			),
			'choice' => sprintf(
				/* translators: 1: the name of an SEO field, as it is in the request, 2: the words the field takes, separated by spaces; they are values and are not translated */
				__( '"%1$s" must be one of: %2$s.', 'magnero-seo' ),
				$path,
				implode( ' ', MetaSchema::CHOICE_FIELDS[ $path ] ?? array() )
			),
			'datetime' => sprintf(
				/* translators: %s: the name of an SEO field, as it is in the request; the two dates are examples of the format and stay as they are */
				__( '"%s" must be a date and time with its zone, such as 2026-12-31T23:59:59Z or 2026-12-31T23:59:59+02:00, or empty.', 'magnero-seo' ),
				$path
			),
			'url' => sprintf(
				/* translators: 1: the name of an SEO field, as it is in the request, 2: the largest number of characters of the URL */
				__( '"%1$s" must be an absolute http or https URL of at most %2$d characters without credentials.', 'magnero-seo' ),
				$path,
				Url::MAX_LENGTH
			),
			'too_long' => sprintf(
				/* translators: 1: the name of an SEO field, as it is in the request, 2: the largest number of characters of the field */
				__( '"%1$s" must not exceed %2$d characters.', 'magnero-seo' ),
				$path,
				MetaSchema::TEXT_LIMITS[ $path ] ?? 0
			),
			'unknown_token' => sprintf(
				/* translators: 1: the name of an SEO field, as it is in the request, 2: the unknown template tokens in braces, separated by commas; they are names and stay as they are */
				__( '"%1$s" uses unknown template tokens: %2$s.', 'magnero-seo' ),
				$path,
				'{' . implode( '}, {', $tokens ) . '}'
			),
			default => null,
		};
	}
}
