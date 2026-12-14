<?php
/**
 * The short history of finished operations: what ran, when, and how it ended, as counts and words only.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Portability;

use MagneroSEO\Domain\Analysis\Document;

/**
 * One small document (an option, versioned JSON, newest first) of at most Capacity::HISTORY_ENTRIES entries and Capacity::HISTORY_BYTES bytes. It keeps
 * what a person needs to see in the list of past runs after the operation itself was dropped from its slot: the identifier, the kind, the source, the
 * final status, the time, and the counts. It never holds a field value, a title, a URL or the text of a post. The oldest entries go first when the
 * document would be too big; that is the history, not the rollback data (which stays in the slot of an operation until it is taken back or released).
 *
 * Stored form: v version, e entries, each id, k kind, p provider, s status, t time, a actor, n objects, w written, x uncertain (a write that may have
 * happened and was never judged: never counted as written), c conflicts and blocks, f failures, u taken back, r released (the rollback was given up on
 * purpose: not counted as taken back), l losses.
 */
final class History {

	public const VERSION = 1;

	/**
	 * Creates the history; empty(), from_document() and with() are the way in.
	 *
	 * @param list<array{id: string, k: string, p: string, s: string, t: int, a: int, n: int, w: int, x: int, c: int, f: int, u: int, r: int, l: int}> $entries The entries, newest first.
	 */
	private function __construct( private readonly array $entries ) {
	}

	/**
	 * A history with nothing in it.
	 */
	public static function empty(): self {
		return new self( array() );
	}

	/**
	 * The history a stored text holds: an empty one when nothing is stored, null when the document is of a newer version or damaged.
	 *
	 * @param string|null $raw The stored text.
	 */
	public static function from_document( ?string $raw ): ?self {
		$read = Document::decode( $raw, self::VERSION );

		if ( Document::ABSENT === $read['state'] ) {
			return self::empty();
		}

		if ( Document::CURRENT !== $read['state'] ) {
			return null;
		}

		$list = $read['data']['e'] ?? null;

		if ( ! is_array( $list ) || ! array_is_list( $list ) || count( $list ) > Capacity::HISTORY_ENTRIES ) {
			return null;
		}

		$entries = array();

		foreach ( $list as $entry ) {
			$clean = self::entry_from( $entry );

			if ( null === $clean ) {
				return null;
			}

			$entries[] = $clean;
		}

		$history = new self( $entries );

		// A document that does not read back as exactly the same text carries something this build does not know: it is not read and never replaced.
		return $history->to_document() === $raw ? $history : null;
	}

	/**
	 * The stored text, null when it cannot be written.
	 */
	public function to_document(): ?string {
		return Document::encode(
			array(
				'v' => self::VERSION,
				'e' => $this->entries,
			)
		);
	}

	/**
	 * The entries, newest first.
	 *
	 * @return list<array{id: string, k: string, p: string, s: string, t: int, a: int, n: int, w: int, x: int, c: int, f: int, u: int, r: int, l: int}>
	 */
	public function entries(): array {
		return $this->entries;
	}

	/**
	 * A history with the final state of an operation recorded (an earlier entry of the same operation is replaced), the oldest entries dropped until
	 * the document fits.
	 *
	 * @param Operation $operation The operation.
	 * @param int       $now       Unix time.
	 */
	public function with( Operation $operation, int $now ): self {
		$counts = $operation->counts();
		$entry  = array(
			'id' => $operation->id,
			'k'  => $operation->kind,
			'p'  => $operation->provider,
			's'  => $operation->status,
			't'  => $now,
			'a'  => $operation->actor,
			'n'  => $counts['objects'],
			'w'  => $counts['applied'],
			'x'  => $counts['uncertain'],
			'c'  => $counts['conflict'] + $counts['blocked'],
			'f'  => $counts['failed'],
			'u'  => $counts['undone'] + $counts['undo_partial'],
			'r'  => $counts['released'],
			'l'  => $counts['losses'],
		);

		$entries = array( $entry );

		foreach ( $this->entries as $existing ) {
			if ( $existing['id'] !== $operation->id ) {
				$entries[] = $existing;
			}
		}

		$entries = array_slice( $entries, 0, Capacity::HISTORY_ENTRIES );
		$kept    = count( $entries );

		while ( $kept > 1 ) {
			$text = ( new self( $entries ) )->to_document();

			if ( null !== $text && strlen( $text ) <= Capacity::HISTORY_BYTES ) {
				break;
			}

			array_pop( $entries );

			$kept = count( $entries );
		}

		return new self( $entries );
	}

	/**
	 * One entry read from its stored form, null when it is not exactly that form.
	 *
	 * @param mixed $raw The decoded value.
	 * @return array{id: string, k: string, p: string, s: string, t: int, a: int, n: int, w: int, x: int, c: int, f: int, u: int, r: int, l: int}|null
	 */
	private static function entry_from( mixed $raw ): ?array {
		if ( ! is_array( $raw ) || array_is_list( $raw ) ) {
			return null;
		}

		$id       = $raw['id'] ?? null;
		$kind     = $raw['k'] ?? null;
		$provider = $raw['p'] ?? null;
		$status   = $raw['s'] ?? null;
		$number   = array();

		foreach ( array( 't', 'a', 'n', 'w', 'x', 'c', 'f', 'u', 'r', 'l' ) as $key ) {
			$number[ $key ] = Document::int( $raw[ $key ] ?? null );
		}

		if ( ! is_string( $id ) || null === Operation::slot_of( $id ) || ! is_string( $kind ) || ! in_array( $kind, Operation::KINDS, true ) || ! is_string( $provider ) || 1 !== preg_match( '/^[a-z]{0,16}$/D', $provider ) || ! is_string( $status ) || ! in_array( $status, Operation::STATUSES, true ) || in_array( null, $number, true ) ) {
			return null;
		}

		return array(
			'id' => $id,
			'k'  => $kind,
			'p'  => $provider,
			's'  => $status,
			't'  => (int) $number['t'],
			'a'  => (int) $number['a'],
			'n'  => (int) $number['n'],
			'w'  => (int) $number['w'],
			'x'  => (int) $number['x'],
			'c'  => (int) $number['c'],
			'f'  => (int) $number['f'],
			'u'  => (int) $number['u'],
			'r'  => (int) $number['r'],
			'l'  => (int) $number['l'],
		);
	}
}
