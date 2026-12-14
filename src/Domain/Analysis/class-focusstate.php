<?php
/**
 * What the stored focus document of one object is.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis;

/**
 * The five things a read of the stored focus document can come to. A caller that shows or changes the keyphrases never lets one of the last three look like the first:
 *
 *  - ABSENT: the database answered and there is nothing stored (no row, or a row that holds no text). The focus is the empty one.
 *  - CURRENT: exactly one document of a version this build reads, and its fields read as a focus (Focus::from_document()).
 *  - CORRUPT: something is stored that is not a focus document: more than one row, a value that is SQL NULL or longer than any document, text that is not a JSON object with a version, or a
 *    document of a version this build reads whose fields do not read as a focus. It is reported and left as it is, never read as "no keyphrases".
 *  - FUTURE: a document of a later version, written by a newer build. It is not this build's to read or replace.
 *  - UNAVAILABLE: the database did not answer provably, so nothing is known (this class never answers it: the reader of the rows does).
 *
 * Pure: no WordPress call.
 */
final class FocusState {

	public const ABSENT      = 'absent';
	public const CURRENT     = 'current';
	public const CORRUPT     = 'corrupt';
	public const FUTURE      = 'future';
	public const UNAVAILABLE = 'unavailable';

	/**
	 * What the exact stored text of ONE row is.
	 *
	 * @param string $raw     The stored text, exactly.
	 * @param bool   $turkish Whether the Turkish rule for I applies (it only decides which additional keyphrases are repeats).
	 * @return array{state: string, focus: Focus|null} ABSENT, CURRENT (with the focus), CORRUPT or FUTURE.
	 */
	public static function of_text( string $raw, bool $turkish ): array {
		$document = Document::decode( $raw, Focus::VERSION );

		if ( Document::ABSENT === $document['state'] ) {
			return array(
				'state' => self::ABSENT,
				'focus' => null,
			);
		}

		if ( Document::NEWER === $document['state'] ) {
			return array(
				'state' => self::FUTURE,
				'focus' => null,
			);
		}

		$focus = Document::CURRENT === $document['state'] ? Focus::from_document( $raw, $turkish ) : null;

		return array(
			'state' => null === $focus ? self::CORRUPT : self::CURRENT,
			'focus' => $focus,
		);
	}

	/**
	 * Whether a stored document in this state may be replaced or removed by a save: only an absent one (created) and a current one.
	 *
	 * @param string $state One of the constants.
	 */
	public static function writable( string $state ): bool {
		return self::ABSENT === $state || self::CURRENT === $state;
	}

	/**
	 * The fixed word that says why a state is not writable (empty when it is).
	 *
	 * @param string $state One of the constants.
	 */
	public static function reason( string $state ): string {
		return match ( $state ) {
			self::CORRUPT => 'corrupt_document',
			self::FUTURE => 'newer_version',
			self::UNAVAILABLE => 'read_unavailable',
			default => '',
		};
	}
}
