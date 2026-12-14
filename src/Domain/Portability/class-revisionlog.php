<?php
/**
 * The field revisions of one post or term: what the last edits changed in its SEO fields, bounded in count, bytes and age.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Portability;

use MagneroSEO\Domain\Analysis\Document;
use MagneroSEO\Domain\MetaSchema;

/**
 * One small versioned document per object (a post meta row or a term meta row, Names::META_REVISIONS), newest first. An entry is one successful change of the SEO
 * document: its own number (it never repeats for the object, also after older entries are dropped), the time, the user who made it (0 for none: a schedule, a
 * command), where it came from (edit, import, csv, bulk, restore, rollback, settings) and the operation that made it (32 hex digits, or empty), and the CHANGED
 * FIELDS only: for each, the value before and the value after (null is "not set"; a switch is a boolean) and one number that says which of the two values was left
 * out (see below).
 *
 * Bounds, all in Capacity: at most REVISIONS_PER_OBJECT entries, at most REVISION_BYTES bytes of the stored document, nothing older than REVISION_TTL seconds.
 * The oldest entries go first, by those three rules, and nothing else is ever dropped. Nothing is cut inside a value: a value of a field that is longer than
 * REVISION_VALUE_BYTES is LEFT OUT and the entry says so (1: the value before, 2: the value after, 3: both), so a field whose value is not kept can be named in
 * the history and is never restored from a partial copy. When one entry alone does not fit the bytes, the largest values of it are left out the same way until it
 * does, never the fields: the history of what changed is kept, the values that are too large are marked.
 *
 * Reading is exact: a document that does not read back as exactly the same text (an unknown key, a value of another kind) is of another build or damaged, and it
 * is neither read nor replaced. A document of a newer version is never replaced. Nothing here reads or writes any storage.
 *
 * Stored form: v version, n the number of the next entry, e the entries, each i number, t time, a user, s source, o operation, c changes, each f field, b value
 * before, a value after, m omitted.
 */
final class RevisionLog {

	public const VERSION = 1;

	/**
	 * Where a change can come from.
	 */
	public const SOURCES = array( 'edit', 'import', 'csv', 'bulk', 'restore', 'rollback', 'settings', 'ai' );

	/**
	 * Creates the log; empty(), from_document() and with_entry() are the way in.
	 *
	 * @param int                                                                                                                                    $next    The number of the next entry.
	 * @param list<array{i: int, t: int, a: int, s: string, o: string, c: list<array{f: string, b: string|bool|null, a: string|bool|null, m: int}>}> $entries The entries, newest first.
	 */
	private function __construct(
		private readonly int $next,
		private readonly array $entries,
	) {
	}

	/**
	 * A log with nothing in it.
	 */
	public static function empty(): self {
		return new self( 1, array() );
	}

	/**
	 * The log a stored text holds: an empty one when there is none, null when the text is of a newer version, damaged, or not exactly a document of this build.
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

		$next = Document::int( $read['data']['n'] ?? null, 1 );
		$list = $read['data']['e'] ?? null;

		if ( null === $next || ! is_array( $list ) || ( array() !== $list && ! array_is_list( $list ) ) || count( $list ) > Capacity::REVISIONS_PER_OBJECT ) {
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

		$log = new self( $next, $entries );

		return $log->to_document() === $raw ? $log : null;
	}

	/**
	 * The stored text, null when it would be bigger than Capacity::REVISION_BYTES or cannot be written.
	 */
	public function to_document(): ?string {
		$text = Document::encode(
			array(
				'v' => self::VERSION,
				'n' => $this->next,
				'e' => $this->entries,
			)
		);

		return null === $text || strlen( $text ) > Capacity::REVISION_BYTES ? null : $text;
	}

	/**
	 * The entries, newest first.
	 *
	 * @return list<array{i: int, t: int, a: int, s: string, o: string, c: list<array{f: string, b: string|bool|null, a: string|bool|null, m: int}>}>
	 */
	public function entries(): array {
		return $this->entries;
	}

	/**
	 * The entry with a number, null when there is none (it was never made, or it was dropped by the bounds).
	 *
	 * @param int $number The number of the entry.
	 * @return array{i: int, t: int, a: int, s: string, o: string, c: list<array{f: string, b: string|bool|null, a: string|bool|null, m: int}>}|null
	 */
	public function find( int $number ): ?array {
		foreach ( $this->entries as $entry ) {
			if ( $entry['i'] === $number ) {
				return $entry;
			}
		}

		return null;
	}

	/**
	 * The entry that a change of the SEO document makes: the CHANGED fields only, null when nothing changed.
	 *
	 * @param int                        $time      Unix time.
	 * @param int                        $actor     The user who made the change, 0 for none.
	 * @param string                     $source    One of SOURCES (anything else is an ordinary edit).
	 * @param string                     $operation The operation that made it (32 hex digits), empty for none.
	 * @param array<string, string|bool> $before    The document before (only the fields that were set).
	 * @param array<string, string|bool> $after     The document after.
	 * @return array{t: int, a: int, s: string, o: string, c: list<array{f: string, b: string|bool|null, a: string|bool|null, m: int}>}|null
	 */
	public static function make( int $time, int $actor, string $source, string $operation, array $before, array $after ): ?array {
		$changes = array();

		foreach ( MetaSchema::FIELDS as $field ) {
			$was = $before[ $field ] ?? null;
			$now = $after[ $field ] ?? null;

			if ( $was === $now ) {
				continue;
			}

			$omitted   = ( self::too_big( $was ) ? 1 : 0 ) | ( self::too_big( $now ) ? 2 : 0 );
			$changes[] = array(
				'f' => $field,
				'b' => ( $omitted & 1 ) > 0 ? null : $was,
				'a' => ( $omitted & 2 ) > 0 ? null : $now,
				'm' => $omitted,
			);
		}

		if ( array() === $changes ) {
			return null;
		}

		return array(
			't' => $time,
			'a' => max( 0, $actor ),
			's' => in_array( $source, self::SOURCES, true ) ? $source : 'edit',
			'o' => 1 === preg_match( '/^[0-9a-f]{32}$/D', $operation ) ? $operation : '',
			'c' => $changes,
		);
	}

	/**
	 * A log with one more entry (it gets the next number) and the bounds applied: the entries older than Capacity::REVISION_TTL go, then the oldest ones while there
	 * are more than Capacity::REVISIONS_PER_OBJECT or the document is bigger than Capacity::REVISION_BYTES. When the new entry alone is too big its largest values
	 * are left out (marked) until it fits.
	 *
	 * @param array{t: int, a: int, s: string, o: string, c: list<array{f: string, b: string|bool|null, a: string|bool|null, m: int}>} $made The entry from make().
	 * @param int                                                                                                                      $now  Unix time.
	 * @return self|null Null when the entry cannot be stored even with every value left out (it is never partly kept).
	 */
	public function with_entry( array $made, int $now ): ?self {
		$entry   = array( 'i' => $this->next ) + $made;
		$entries = array( $entry );

		foreach ( $this->entries as $existing ) {
			if ( $existing['t'] >= $now - Capacity::REVISION_TTL ) {
				$entries[] = $existing;
			}
		}

		$entries = array_slice( $entries, 0, Capacity::REVISIONS_PER_OBJECT );
		$kept    = count( $entries );

		while ( $kept > 1 && null === ( new self( $this->next + 1, $entries ) )->to_document() ) {
			array_pop( $entries );

			$kept = count( $entries );
		}

		$log = new self( $this->next + 1, $entries );

		if ( null !== $log->to_document() ) {
			return $log;
		}

		$shrunk = self::shrunk( $entries[0] );

		if ( null === $shrunk ) {
			return null;
		}

		$log = new self( $this->next + 1, array( $shrunk ) );

		return null === $log->to_document() ? null : $log;
	}

	/**
	 * An entry with its largest values left out one by one (marked) until the document that holds it alone fits.
	 *
	 * @param array{i: int, t: int, a: int, s: string, o: string, c: list<array{f: string, b: string|bool|null, a: string|bool|null, m: int}>} $entry The entry.
	 * @return array{i: int, t: int, a: int, s: string, o: string, c: list<array{f: string, b: string|bool|null, a: string|bool|null, m: int}>}|null
	 */
	private static function shrunk( array $entry ): ?array {
		$steps = 2 * count( $entry['c'] ) + 1;

		for ( $step = 0; $step < $steps; ++$step ) {
			if ( null !== ( new self( $entry['i'] + 1, array( $entry ) ) )->to_document() ) {
				return $entry;
			}

			$largest = -1;
			$at      = -1;
			$side    = '';

			foreach ( $entry['c'] as $position => $change ) {
				foreach ( array(
					'b' => 1,
					'a' => 2,
				) as $key => $bit ) {
					$size = is_string( $change[ $key ] ) ? strlen( $change[ $key ] ) : 0;

					if ( 0 === ( $change['m'] & $bit ) && $size > $largest && $size > 0 ) {
						$largest = $size;
						$at      = $position;
						$side    = $key;
					}
				}
			}

			if ( $at < 0 ) {
				return null;
			}

			$entry['c'][ $at ][ $side ] = null;
			$entry['c'][ $at ]['m']    |= 'b' === $side ? 1 : 2;
		}

		return null;
	}

	/**
	 * Whether a value is too big to be kept (a text over Capacity::REVISION_VALUE_BYTES).
	 *
	 * @param mixed $value The value.
	 */
	private static function too_big( mixed $value ): bool {
		return is_string( $value ) && strlen( $value ) > Capacity::REVISION_VALUE_BYTES;
	}

	/**
	 * One entry read from its stored form, null when it is not exactly that form.
	 *
	 * @param mixed $raw The decoded value.
	 * @return array{i: int, t: int, a: int, s: string, o: string, c: list<array{f: string, b: string|bool|null, a: string|bool|null, m: int}>}|null
	 */
	private static function entry_from( mixed $raw ): ?array {
		if ( ! is_array( $raw ) || array_is_list( $raw ) ) {
			return null;
		}

		$number = Document::int( $raw['i'] ?? null, 1 );
		$time   = Document::int( $raw['t'] ?? null );
		$actor  = Document::int( $raw['a'] ?? null );
		$source = $raw['s'] ?? null;
		$op     = $raw['o'] ?? null;
		$list   = $raw['c'] ?? null;

		if ( null === $number || null === $time || null === $actor || ! is_string( $source ) || ! in_array( $source, self::SOURCES, true ) || ! is_string( $op ) || ( '' !== $op && 1 !== preg_match( '/^[0-9a-f]{32}$/D', $op ) ) ) {
			return null;
		}

		if ( ! is_array( $list ) || ! array_is_list( $list ) || array() === $list || count( $list ) > count( MetaSchema::FIELDS ) ) {
			return null;
		}

		$changes = array();
		$seen    = array();

		foreach ( $list as $change ) {
			if ( ! is_array( $change ) || array_is_list( $change ) ) {
				return null;
			}

			$field = $change['f'] ?? null;
			$mask  = Document::int( $change['m'] ?? null, 0, 3 );

			if ( ! is_string( $field ) || ! in_array( $field, MetaSchema::FIELDS, true ) || isset( $seen[ $field ] ) || null === $mask || ! array_key_exists( 'b', $change ) || ! array_key_exists( 'a', $change ) ) {
				return null;
			}

			foreach ( array( 'b', 'a' ) as $key ) {
				if ( null !== $change[ $key ] && ! is_string( $change[ $key ] ) && ! is_bool( $change[ $key ] ) ) {
					return null;
				}
			}

			$seen[ $field ] = true;
			$changes[]      = array(
				'f' => $field,
				'b' => $change['b'],
				'a' => $change['a'],
				'm' => $mask,
			);
		}

		return array(
			'i' => $number,
			't' => $time,
			'a' => $actor,
			's' => $source,
			'o' => $op,
			'c' => $changes,
		);
	}
}
