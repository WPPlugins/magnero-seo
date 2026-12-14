<?php
/**
 * The stored document of the authored virtual robots.txt rules and their revisions.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Diagnostics;

use MagneroSEO\Domain\Crawler\Document;
use MagneroSEO\Domain\Crawler\Versioned;

/**
 * One immutable, versioned document, stored in one option of its own and changed only by compare-and-swap on the exact stored bytes (the store of the link checker's documents
 * does that). It holds what a person authored, which is why it is the only AUTHORED row of the diagnostics family (everything else is derived or working data):
 *
 *  - revision: counts every change of the text; a form or a tool names the revision it read and a write over another one is refused as stale (restore included). 0 means that
 *    nothing was ever authored.
 *  - rules, at, user, how: the current canonical text (VirtualRules), when and by whom it was made current, and how ("save", "restore" or "import").
 *  - history: at most Limits::REVISIONS earlier states, newest first, each {rev, at, user, how, text}. A change pushes the state it replaces; the oldest state is dropped when
 *    there are more than Limits::REVISIONS or when the whole document would be larger than Limits::RULES_DOC_BYTES (an estimate that counts every byte of text twice, as an
 *    escaped line feed is). Nothing is ever dropped silently: the caller can see how many states are kept.
 *
 * A restore does not rewind the counter: it makes the text of an earlier state current again as a NEW revision (so a stale form can never overwrite it by accident), and the
 * state it replaced goes to the history. Restoring needs the revision the caller based it on, like every other change.
 *
 * Stored as exactly these keys in this order. A newer or unreadable value is never replaced. Pure and stateless.
 */
final class RulesDocument implements Document {

	use Versioned;

	/**
	 * The version of the stored document that this build reads and writes.
	 */
	public const VERSION = 1;

	/**
	 * The largest revision number, so that no counter overflows.
	 */
	private const MAX_COUNT = 2147483647;

	/**
	 * The ways a text becomes current.
	 */
	public const HOWS = array( 'save', 'restore', 'import' );

	/**
	 * Creates the document from checked values.
	 *
	 * @param int                                                                        $revision The revision.
	 * @param string                                                                     $rules    The current canonical text, empty for none.
	 * @param int                                                                        $at       Unix time the text became current, 0 for never.
	 * @param int                                                                        $user     The user who made it current, 0 for nobody.
	 * @param string                                                                     $how      One of HOWS, or an empty text for never.
	 * @param array<int, array{rev: int, at: int, user: int, how: string, text: string}> $history  The earlier states, newest first.
	 */
	private function __construct(
		public readonly int $revision,
		public readonly string $rules,
		public readonly int $at,
		public readonly int $user,
		public readonly string $how,
		public readonly array $history,
	) {
	}

	/**
	 * The document a site has before anything is authored.
	 */
	public static function defaults(): self {
		return new self( 0, '', 0, 0, '', array() );
	}

	/**
	 * Reads a stored document of this version that is exactly the canonical one.
	 *
	 * @param mixed $stored The stored value, any type.
	 */
	public static function from_stored( mixed $stored ): ?self {
		if ( ! is_array( $stored ) || array( 'version', 'revision', 'rules', 'at', 'user', 'how', 'history' ) !== array_keys( $stored ) || self::VERSION !== $stored['version'] ) {
			return null;
		}

		if ( ! self::count_ok( $stored['revision'] ) || ! is_string( $stored['rules'] ) || ! self::text_ok( $stored['rules'] ) ) {
			return null;
		}

		if ( ! self::count_ok( $stored['at'] ) || ! self::count_ok( $stored['user'] ) || ! is_string( $stored['how'] ) || ! is_array( $stored['history'] ) || ! array_is_list( $stored['history'] ) || count( $stored['history'] ) > Limits::REVISIONS ) {
			return null;
		}

		if ( 0 === $stored['revision'] ? ( '' !== $stored['rules'] || '' !== $stored['how'] || array() !== $stored['history'] ) : ! in_array( $stored['how'], self::HOWS, true ) ) {
			return null;
		}

		$history = array();
		$above   = $stored['revision'];

		foreach ( $stored['history'] as $entry ) {
			$read = self::read_entry( $entry, $above );

			if ( null === $read ) {
				return null;
			}

			$history[] = $read;
			$above     = $read['rev'];
		}

		return new self( $stored['revision'], $stored['rules'], $stored['at'], $stored['user'], $stored['how'], $history );
	}

	/**
	 * The stored document.
	 *
	 * @return array{version: int, revision: int, rules: string, at: int, user: int, how: string, history: array<int, array{rev: int, at: int, user: int, how: string, text: string}>}
	 */
	public function to_array(): array {
		return array(
			'version'  => self::VERSION,
			'revision' => $this->revision,
			'rules'    => $this->rules,
			'at'       => $this->at,
			'user'     => $this->user,
			'how'      => $this->how,
			'history'  => $this->history,
		);
	}

	/**
	 * The current rules as a value (empty for none or for a text that is not canonical, which from_stored() never lets in).
	 */
	public function current(): VirtualRules {
		return VirtualRules::from_stored( $this->rules ) ?? VirtualRules::empty();
	}

	/**
	 * The earlier state of a revision number, null when it is not kept.
	 *
	 * @param int $rev The revision number.
	 * @return array{rev: int, at: int, user: int, how: string, text: string}|null
	 */
	public function entry( int $rev ): ?array {
		foreach ( $this->history as $entry ) {
			if ( $entry['rev'] === $rev ) {
				return $entry;
			}
		}

		return null;
	}

	/**
	 * With a new text made current: a new revision, and the state it replaces pushed to the history. The same text gives this very document back (nothing changes, the
	 * revision does not move).
	 *
	 * @param VirtualRules $rules The new rules.
	 * @param int          $now   Unix time.
	 * @param int          $user  The user who changes them.
	 * @param string       $how   One of HOWS.
	 */
	public function with_rules( VirtualRules $rules, int $now, int $user, string $how ): self {
		if ( $rules->text === $this->rules || ! in_array( $how, self::HOWS, true ) || $this->revision >= self::MAX_COUNT ) {
			return $this;
		}

		return new self( $this->revision + 1, $rules->text, max( 0, $now ), max( 0, $user ), $how, $this->pushed() );
	}

	/**
	 * With the text of an earlier state made current again as a new revision; null when that revision is not kept, or when it is the text that is current already.
	 *
	 * @param int $rev  The revision number of the kept state.
	 * @param int $now  Unix time.
	 * @param int $user The user who restores it.
	 */
	public function restore( int $rev, int $now, int $user ): ?self {
		$entry = $this->entry( $rev );

		if ( null === $entry || $entry['text'] === $this->rules || $this->revision >= self::MAX_COUNT ) {
			return null;
		}

		return new self( $this->revision + 1, $entry['text'], max( 0, $now ), max( 0, $user ), 'restore', $this->pushed() );
	}

	/**
	 * The history with the current state on top (nothing when nothing was ever authored), cut to the number and the size that are kept.
	 *
	 * @return array<int, array{rev: int, at: int, user: int, how: string, text: string}>
	 */
	private function pushed(): array {
		$history = $this->history;

		if ( $this->revision > 0 ) {
			array_unshift(
				$history,
				array(
					'rev'  => $this->revision,
					'at'   => $this->at,
					'user' => $this->user,
					'how'  => $this->how,
					'text' => $this->rules,
				)
			);
		}

		$history = array_slice( $history, 0, Limits::REVISIONS );
		$budget  = Limits::RULES_DOC_BYTES - 4096 - ( 2 * Limits::RULES_BYTES );

		// The newest states stay: the oldest one goes first until the estimate fits (every byte of text counted twice, 200 bytes for the other fields of an entry).
		while ( array() !== $history && self::estimate( $history ) > $budget ) {
			array_pop( $history );
		}

		return $history;
	}

	/**
	 * An upper estimate of the bytes of a history in its stored form.
	 *
	 * @param array<int, array{rev: int, at: int, user: int, how: string, text: string}> $history The states.
	 */
	private static function estimate( array $history ): int {
		$bytes = 0;

		foreach ( $history as $entry ) {
			$bytes += 200 + ( 2 * strlen( $entry['text'] ) );
		}

		return $bytes;
	}

	/**
	 * Reads one stored state of the history.
	 *
	 * @param mixed $entry The decoded entry.
	 * @param int   $above The revision number the entry must stay below.
	 * @return array{rev: int, at: int, user: int, how: string, text: string}|null
	 */
	private static function read_entry( mixed $entry, int $above ): ?array {
		if ( ! is_array( $entry ) || array( 'rev', 'at', 'user', 'how', 'text' ) !== array_keys( $entry ) ) {
			return null;
		}

		if ( ! self::count_ok( $entry['rev'] ) || $entry['rev'] < 1 || $entry['rev'] >= $above || ! self::count_ok( $entry['at'] ) || ! self::count_ok( $entry['user'] ) ) {
			return null;
		}

		if ( ! is_string( $entry['how'] ) || ! in_array( $entry['how'], self::HOWS, true ) || ! is_string( $entry['text'] ) || ! self::text_ok( $entry['text'] ) ) {
			return null;
		}

		return array(
			'rev'  => $entry['rev'],
			'at'   => $entry['at'],
			'user' => $entry['user'],
			'how'  => $entry['how'],
			'text' => $entry['text'],
		);
	}

	/**
	 * Whether a value is a whole number from 0 to the largest counter.
	 *
	 * @param mixed $value The value.
	 */
	private static function count_ok( mixed $value ): bool {
		return is_int( $value ) && $value >= 0 && $value <= self::MAX_COUNT;
	}

	/**
	 * Whether a text is empty or exactly the canonical text of some rules.
	 *
	 * @param string $text The text.
	 */
	private static function text_ok( string $text ): bool {
		return '' === $text || null !== VirtualRules::from_stored( $text );
	}
}
