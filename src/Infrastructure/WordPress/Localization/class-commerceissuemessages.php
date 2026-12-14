<?php
/**
 * The words of the validation issues of the commerce module preferences, in the language of the person who sees them.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Localization;

use MagneroSEO\Domain\Commerce\CommercePrefs;
use MagneroSEO\Domain\Issue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The presentation of the validation issues of CommercePrefs::from_input(), a whole batch at a time. Only a caller that has just run it on an input and got issues asks, and it hands over those issues and the very input that was
 * judged (for a merged change, the merged choices). There is no WordPress I/O and no stored state is read or written here (no option, clock, cache, filter or locale switch).
 *
 * An issue is known only when all of this agrees. (1) A second, pure parse of the same input, made ONCE for the whole batch (never once per issue), reports that very (path, code, message) tuple; the tuples are counted, so a
 * forged or repeated copy of a genuine issue is not known a second time, and every key is written after the length of its parts so any bytes (a dot, a NUL, invalid UTF-8, a path that is empty because the key was a number) in a
 * path or a message are safe. (2) The code is one of the two codes of the Domain (unknown_field and invalid) and the message is, byte for byte, the English sentence written down below for that code. The two sentences carry no
 * placeholder, so there is no argument to put in, no pattern is run over a message and no path or user value is ever translated. A genuine tuple is used up once the issue is known and BEFORE gettext is asked, so the next copy
 * of it is never known. Anything else (an issue of another family that happens to use the same code, of another input, a sentence that differs by one byte, a copy beyond the genuine count) comes back as the very object it was:
 * nothing is guessed and nothing is cached between calls.
 *
 * Each sentence has ONE literal text of the plugin domain, so the extractor and the catalog see it. A known issue comes back as a NEW Issue with the same path and code, or as the very object when its sentence did not change
 * (English). Keys and order are those of the issues that were handed over. The Domain, the codes, the paths and the MCP transport are not changed by any of this.
 */
final class CommerceIssueMessages {

	/**
	 * The two sentences of CommercePrefs::from_input(), by code.
	 */
	private const SENTENCES = array(
		CommercePrefs::UNKNOWN_FIELD => 'This is not a choice of the commerce module.',
		CommercePrefs::INVALID_FLAG  => 'The choice is on or off.',
	);

	/**
	 * The issues of a CommercePrefs::from_input() with their sentences in the language of the moment, or as they were when they are not known issues of that parse.
	 *
	 * Keys and order are those of $issues. A caller asks only for the issues of a parse that refused something, with the input of THAT parse (for a merged change, the merged choices).
	 *
	 * @param array<array-key, Issue> $issues The issues that CommercePrefs::from_input() returned for the input below.
	 * @param array<array-key, mixed> $input  The input that was parsed.
	 * @return array<array-key, Issue>
	 */
	public static function preferences( array $issues, array $input ): array {
		if ( array() === $issues ) {
			return $issues;
		}

		$tally = array();

		foreach ( CommercePrefs::from_input( $input )['issues'] as $genuine ) {
			$report = self::key( $genuine->path, $genuine->code, $genuine->message );

			$tally[ $report ] = ( $tally[ $report ] ?? 0 ) + 1;
		}

		if ( array() === $tally ) {
			return $issues;
		}

		$shown = array();

		foreach ( $issues as $position => $issue ) {
			$shown[ $position ] = self::present( $issue, $tally ) ?? $issue;
		}

		return $shown;
	}

	/**
	 * The presented copy of one issue, or null when it is not a known issue of the genuine parse.
	 *
	 * @param Issue              $issue The issue.
	 * @param array<string, int> $tally The genuine tuples not yet used, by their key.
	 */
	private static function present( Issue $issue, array &$tally ): ?Issue {
		$report = self::key( $issue->path, $issue->code, $issue->message );

		if ( ( $tally[ $report ] ?? 0 ) < 1 || ( self::SENTENCES[ $issue->code ] ?? null ) !== $issue->message ) {
			return null;
		}

		// A genuine report is used up once the issue is known, before gettext is asked: the next copy of the tuple must not ask gettext again.
		--$tally[ $report ];

		$text = self::translated( $issue->code );

		if ( null === $text ) {
			return null;
		}

		return $text === $issue->message ? $issue : new Issue( $issue->path, $issue->code, $text );
	}

	/**
	 * One key for a list of texts, in which no text can run into its neighbour: every part is written after its own length, so any bytes are safe.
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
	 * The sentence of a code through gettext: one literal text per code, no placeholder and no sprintf, so whatever the catalog gives is shown. Null for a code that is not one of the two.
	 *
	 * @param string $code The code of the issue.
	 */
	private static function translated( string $code ): ?string {
		return match ( $code ) {
			CommercePrefs::UNKNOWN_FIELD => __( 'This is not a choice of the commerce module.', 'magnero-seo' ),
			CommercePrefs::INVALID_FLAG => __( 'The choice is on or off.', 'magnero-seo' ),
			default => null,
		};
	}
}
