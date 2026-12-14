<?php
/**
 * The typed revisions of one post: what the last changes of its focus document and of its typed schema entries changed, bounded in count, bytes and age.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Portability;

use MagneroSEO\Domain\Analysis\Document;
use MagneroSEO\Domain\Schema\Advanced\Limits;
use MagneroSEO\Domain\Schema\Advanced\PostDocument;

/**
 * One small versioned document per post (a post meta row of its own, Names::META_TYPED_REVISIONS), newest first. It is NOT a new version of the SEO history
 * (RevisionLog, Names::META_REVISIONS): that row keeps its version 1 exactly as it was, with scalar values only, and neither class reads, writes or knows the
 * other's row. A closed additive structure of its own was chosen on purpose, because the two histories do not share a value model (a keyphrase list is a list,
 * a schema entry is a nested structure) and must not share a byte budget, a failure or a version: a typed row that is damaged, of a newer version or full
 * never touches the SEO history, and an older build that does not know this row simply never reads it.
 *
 * An entry is one successful change of one document of the post: its own number (it never repeats for the post, also after older entries are dropped), the time,
 * the user who made it (0 for none), where it came from (the same words as the SEO history: edit, import, csv, bulk, restore, rollback, settings), the operation
 * that made it (32 hex digits, or empty), the DOCUMENT it is about ("focus" or "schema") and the CHANGED VALUES only, each with the value before, the value after
 * and one number that says which of the two was left out (1: the value before, 2: the value after, 3: both).
 *
 * The values keep their types. For the focus document the fields are "primary" (null for "not set", or a text), "extra" (a list of texts: an empty list is an empty
 * list, never null) and "cornerstone" (a real boolean). For the schema document the fields are "templates" (the choice of THIS post about the templates, "inherit"
 * or "off": the assignment of the post, never the site's template library) and one field "entry_<id>" for every entry the change touched, whose value is null (the
 * entry does not exist) or the canonical JSON TEXT of the whole entry (a text, because the stored document has a fixed depth and a text is compared byte for byte).
 * A null that is a value (not set, no such entry) is told apart from a value that was left out by the mask, and a text "true" from a real true.
 *
 * Bounds, all in Capacity: at most TYPED_REVISIONS_PER_OBJECT entries, at most TYPED_REVISION_BYTES bytes of the stored document, nothing older than REVISION_TTL
 * seconds. The oldest entries go first (of either document), by those three rules, and nothing else is ever dropped. Nothing is cut inside a value: a value over
 * TYPED_VALUE_BYTES is LEFT OUT and the entry says so (the mask), so a field whose value is not kept is named in the history and is never restored from a partial
 * copy. When one entry alone does not fit the bytes, its largest values are left out the same way until it does, never the fields. A change whose document before
 * is not known (the writer could not read it as one of this build) is recorded with every value before left out.
 *
 * Reading is exact: a text that does not read back as exactly the same text (an unknown key, a value of another kind, a field that is not one of the document) is
 * of another build or damaged, and it is neither read nor replaced; a document of a newer version is never replaced either (inspect() tells which of the two it
 * is). Nothing here reads or writes any storage.
 *
 * Stored form: v version, n the number of the next entry, e the entries, each i number, t time, a user, s source, o operation, d document, c changes, each f field,
 * b value before, a value after, m omitted.
 *
 * @phpstan-type Change array{f: string, b: mixed, a: mixed, m: int}
 * @phpstan-type Entry array{i: int, t: int, a: int, s: string, o: string, d: string, c: list<Change>}
 */
final class TypedRevisionLog {

	public const VERSION = 1;

	/**
	 * The documents a typed revision can be about.
	 */
	public const FOCUS     = 'focus';
	public const SCHEMA    = 'schema';
	public const DOCUMENTS = array( self::FOCUS, self::SCHEMA );

	/**
	 * The fields of the focus document, and the names of the two kinds of field of the schema document.
	 */
	public const FOCUS_FIELDS = array( 'primary', 'extra', 'cornerstone' );
	public const TEMPLATES    = 'templates';
	public const ENTRY_PREFIX = 'entry_';

	/**
	 * What a stored text is (inspect()).
	 */
	public const OK      = 'ok';
	public const NEWER   = 'newer';
	public const DAMAGED = 'damaged';

	/**
	 * Creates the log; empty(), inspect() and with_entry() are the way in.
	 *
	 * @param int                        $next    The number of the next entry.
	 * @param list<array<string, mixed>> $entries The entries, newest first.
	 *
	 * @phpstan-param list<Entry> $entries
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
	 * What a stored text is, and the log it holds.
	 *
	 * @param string|null $raw The stored text.
	 * @return array{state: string, log: self|null} OK (the log; an empty one for no text), NEWER (a version this build does not read: never replaced) or DAMAGED (not exactly a document of this build: never replaced).
	 */
	public static function inspect( ?string $raw ): array {
		$read = Document::decode( $raw, self::VERSION );

		if ( Document::ABSENT === $read['state'] ) {
			return array(
				'state' => self::OK,
				'log'   => self::empty(),
			);
		}

		if ( Document::NEWER === $read['state'] ) {
			return array(
				'state' => self::NEWER,
				'log'   => null,
			);
		}

		$damaged = array(
			'state' => self::DAMAGED,
			'log'   => null,
		);

		if ( Document::CURRENT !== $read['state'] ) {
			return $damaged;
		}

		$next = Document::int( $read['data']['n'] ?? null, 1 );
		$list = $read['data']['e'] ?? null;

		if ( null === $next || ! is_array( $list ) || ( array() !== $list && ! array_is_list( $list ) ) || count( $list ) > Capacity::TYPED_REVISIONS_PER_OBJECT ) {
			return $damaged;
		}

		$entries = array();

		foreach ( $list as $entry ) {
			$clean = self::entry_from( $entry );

			if ( null === $clean ) {
				return $damaged;
			}

			$entries[] = $clean;
		}

		$log = new self( $next, $entries );

		if ( $log->to_document() !== $raw ) {
			return $damaged;
		}

		return array(
			'state' => self::OK,
			'log'   => $log,
		);
	}

	/**
	 * The stored text, null when it would be bigger than Capacity::TYPED_REVISION_BYTES or cannot be written.
	 */
	public function to_document(): ?string {
		$text = Document::encode(
			array(
				'v' => self::VERSION,
				'n' => $this->next,
				'e' => $this->entries,
			)
		);

		return null === $text || strlen( $text ) > Capacity::TYPED_REVISION_BYTES ? null : $text;
	}

	/**
	 * The entries, newest first.
	 *
	 * @return list<array<string, mixed>>
	 *
	 * @phpstan-return list<Entry>
	 */
	public function entries(): array {
		return $this->entries;
	}

	/**
	 * The entry of a document with a number, null when there is none (it was never made, or it was dropped by the bounds).
	 *
	 * @param string $document One of DOCUMENTS.
	 * @param int    $number   The number of the entry.
	 * @return array<string, mixed>|null
	 *
	 * @phpstan-return Entry|null
	 */
	public function find( string $document, int $number ): ?array {
		foreach ( $this->entries as $entry ) {
			if ( $entry['i'] === $number && $entry['d'] === $document ) {
				return $entry;
			}
		}

		return null;
	}

	/**
	 * The name of the field of a schema entry.
	 *
	 * @param string $id The identifier of the entry.
	 */
	public static function field_of( string $id ): string {
		return self::ENTRY_PREFIX . $id;
	}

	/**
	 * The identifier of the entry a schema field names, null for a field that is not the field of an entry.
	 *
	 * @param string $field The field.
	 */
	public static function entry_of( string $field ): ?string {
		if ( ! str_starts_with( $field, self::ENTRY_PREFIX ) ) {
			return null;
		}

		$id = substr( $field, strlen( self::ENTRY_PREFIX ) );

		return 1 === preg_match( Limits::ID_PATTERN, $id ) ? $id : null;
	}

	/**
	 * Whether a name is a field of a document.
	 *
	 * @param string $document One of DOCUMENTS.
	 * @param string $field    The field.
	 */
	public static function is_field( string $document, string $field ): bool {
		if ( self::FOCUS === $document ) {
			return in_array( $field, self::FOCUS_FIELDS, true );
		}

		return self::SCHEMA === $document && ( self::TEMPLATES === $field || null !== self::entry_of( $field ) );
	}

	/**
	 * The values of a document as the log keeps them, by field: the focus fields typed (null, a text, a list of texts, a boolean), or, for the schema, the choice about
	 * the templates and the canonical JSON text of every entry by its field. Null for anything that is not exactly a document of that kind (a value of another type,
	 * an entry without an identifier, a repeated identifier, more entries than a post may hold).
	 *
	 * @param string $document One of DOCUMENTS.
	 * @param mixed  $doc      The normalised document the writer announced.
	 * @return array<string, mixed>|null
	 */
	public static function values_of( string $document, mixed $doc ): ?array {
		if ( ! is_array( $doc ) ) {
			return null;
		}

		return self::FOCUS === $document ? self::focus_values( $doc ) : ( self::SCHEMA === $document ? self::schema_values( $doc ) : null );
	}

	/**
	 * The entry that a change of a document makes: the CHANGED values only, null when nothing changed or the document after is not a document of that kind.
	 *
	 * @param int    $time      Unix time.
	 * @param int    $actor     The user who made the change, 0 for none.
	 * @param string $source    One of RevisionLog::SOURCES (anything else is an ordinary edit).
	 * @param string $operation The operation that made it (32 hex digits), empty for none.
	 * @param string $document  One of DOCUMENTS.
	 * @param mixed  $before    The normalised document before; null (or anything that is not a document of that kind) when it is not known.
	 * @param mixed  $after     The normalised document after.
	 * @return array<string, mixed>|null
	 *
	 * @phpstan-return array{t: int, a: int, s: string, o: string, d: string, c: list<Change>}|null
	 */
	public static function make( int $time, int $actor, string $source, string $operation, string $document, mixed $before, mixed $after ): ?array {
		$now = self::values_of( $document, $after );

		if ( null === $now ) {
			return null;
		}

		$was     = null === $before ? null : self::values_of( $document, $before );
		$changes = array();

		foreach ( self::names( $document, $now, $was ) as $field ) {
			$new = $now[ $field ] ?? null;
			$old = null === $was ? null : ( $was[ $field ] ?? null );

			if ( null !== $was && Canon::same( $old, $new ) ) {
				continue;
			}

			// A document before that is not known leaves every value before out: the history says that it changed, never what it held.
			$omitted   = ( null === $was || self::too_big( $old ) ? 1 : 0 ) | ( self::too_big( $new ) ? 2 : 0 );
			$changes[] = array(
				'f' => $field,
				'b' => ( $omitted & 1 ) > 0 ? null : $old,
				'a' => ( $omitted & 2 ) > 0 ? null : $new,
				'm' => $omitted,
			);
		}

		if ( array() === $changes || count( $changes ) > Capacity::TYPED_CHANGES_PER_ENTRY ) {
			return null;
		}

		return array(
			't' => $time,
			'a' => max( 0, $actor ),
			's' => in_array( $source, RevisionLog::SOURCES, true ) ? $source : 'edit',
			'o' => 1 === preg_match( '/^[0-9a-f]{32}$/D', $operation ) ? $operation : '',
			'd' => $document,
			'c' => $changes,
		);
	}

	/**
	 * A log with one more entry (it gets the next number) and the bounds applied: the entries older than Capacity::REVISION_TTL go, then the oldest ones while there
	 * are more than Capacity::TYPED_REVISIONS_PER_OBJECT or the document is bigger than Capacity::TYPED_REVISION_BYTES. When the new entry alone is too big its
	 * largest values are left out (marked) until it fits.
	 *
	 * @param array<string, mixed> $made The entry from make().
	 * @param int                  $now  Unix time.
	 * @return self|null Null when the entry cannot be stored even with every value left out (it is never partly kept).
	 *
	 * @phpstan-param array{t: int, a: int, s: string, o: string, d: string, c: list<Change>} $made
	 */
	public function with_entry( array $made, int $now ): ?self {
		$entry   = array( 'i' => $this->next ) + $made;
		$entries = array( $entry );

		foreach ( $this->entries as $existing ) {
			if ( $existing['t'] >= $now - Capacity::REVISION_TTL ) {
				$entries[] = $existing;
			}
		}

		$entries = array_slice( $entries, 0, Capacity::TYPED_REVISIONS_PER_OBJECT );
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
	 * The fields a change can touch, in a fixed order: the three focus fields, or the choice about the templates and then the entries of both documents by name.
	 *
	 * @param string                    $document One of DOCUMENTS.
	 * @param array<string, mixed>      $now      The values after.
	 * @param array<string, mixed>|null $was      The values before, null when they are not known.
	 * @return list<string>
	 */
	private static function names( string $document, array $now, ?array $was ): array {
		if ( self::FOCUS === $document ) {
			return self::FOCUS_FIELDS;
		}

		$entries = array();

		foreach ( array_merge( array_keys( $now ), null === $was ? array() : array_keys( $was ) ) as $field ) {
			if ( null !== self::entry_of( (string) $field ) ) {
				$entries[ (string) $field ] = true;
			}
		}

		$names = array_keys( $entries );

		sort( $names, SORT_NATURAL );

		return array( self::TEMPLATES, ...$names );
	}

	/**
	 * The values of a focus document: the three fields, typed.
	 *
	 * @param array<array-key, mixed> $doc The announced document.
	 * @return array<string, mixed>|null
	 */
	private static function focus_values( array $doc ): ?array {
		$primary = $doc['primary'] ?? null;
		$extra   = $doc['extra'] ?? array();
		$corner  = $doc['cornerstone'] ?? false;

		if ( ( null !== $primary && ! is_string( $primary ) ) || ! is_array( $extra ) || ! array_is_list( $extra ) || ! self::all_strings( $extra ) || ! is_bool( $corner ) ) {
			return null;
		}

		return array(
			'primary'     => $primary,
			'extra'       => $extra,
			'cornerstone' => $corner,
		);
	}

	/**
	 * The values of a schema document: the choice about the templates and the canonical text of every entry.
	 *
	 * @param array<array-key, mixed> $doc The announced document (the stored form of the post document).
	 * @return array<string, mixed>|null
	 */
	private static function schema_values( array $doc ): ?array {
		$templates = $doc['templates'] ?? PostDocument::TEMPLATES_INHERIT;
		$list      = $doc['entries'] ?? array();

		if ( ! is_string( $templates ) || ! in_array( $templates, array( PostDocument::TEMPLATES_INHERIT, PostDocument::TEMPLATES_OFF ), true ) || ! is_array( $list ) || ( array() !== $list && ! array_is_list( $list ) ) || count( $list ) > Limits::ENTRIES_PER_POST ) {
			return null;
		}

		$values = array( self::TEMPLATES => $templates );

		foreach ( $list as $entry ) {
			$id = is_array( $entry ) ? ( $entry['id'] ?? null ) : null;

			if ( ! is_string( $id ) || 1 !== preg_match( Limits::ID_PATTERN, $id ) ) {
				return null;
			}

			$field = self::field_of( $id );
			$text  = Canon::encode( $entry );

			if ( isset( $values[ $field ] ) || null === $text ) {
				return null;
			}

			$values[ $field ] = $text;
		}

		return $values;
	}

	/**
	 * Whether every element of a list is a text.
	 *
	 * @param array<array-key, mixed> $items The list.
	 */
	private static function all_strings( array $items ): bool {
		foreach ( $items as $item ) {
			if ( ! is_string( $item ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The number of bytes a value takes in the stored form.
	 *
	 * @param mixed $value The value.
	 */
	private static function size_of( mixed $value ): int {
		if ( is_string( $value ) ) {
			return strlen( $value );
		}

		if ( is_array( $value ) ) {
			$text = Canon::encode( $value );

			return null === $text ? PHP_INT_MAX : strlen( $text );
		}

		return 0;
	}

	/**
	 * Whether a value is too big to be kept (over Capacity::TYPED_VALUE_BYTES).
	 *
	 * @param mixed $value The value.
	 */
	private static function too_big( mixed $value ): bool {
		return self::size_of( $value ) > Capacity::TYPED_VALUE_BYTES;
	}

	/**
	 * An entry with its largest values left out one by one (marked) until the document that holds it alone fits.
	 *
	 * @param array<string, mixed> $entry The entry.
	 * @return array<string, mixed>|null
	 *
	 * @phpstan-param Entry $entry
	 * @phpstan-return Entry|null
	 */
	private static function shrunk( array $entry ): ?array {
		$steps = 2 * count( $entry['c'] ) + 1;

		for ( $step = 0; $step < $steps; ++$step ) {
			if ( null !== ( new self( $entry['i'] + 1, array( $entry ) ) )->to_document() ) {
				return $entry;
			}

			$largest = 0;
			$at      = -1;
			$side    = '';

			foreach ( $entry['c'] as $position => $change ) {
				foreach ( array(
					'b' => 1,
					'a' => 2,
				) as $key => $bit ) {
					$size = self::size_of( $change[ $key ] );

					if ( 0 === ( $change['m'] & $bit ) && $size > $largest ) {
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
	 * One entry read from its stored form, null when it is not exactly that form.
	 *
	 * @param mixed $raw The decoded value.
	 * @return array<string, mixed>|null
	 *
	 * @phpstan-return Entry|null
	 */
	private static function entry_from( mixed $raw ): ?array {
		if ( ! is_array( $raw ) || array_is_list( $raw ) ) {
			return null;
		}

		$number   = Document::int( $raw['i'] ?? null, 1 );
		$time     = Document::int( $raw['t'] ?? null );
		$actor    = Document::int( $raw['a'] ?? null );
		$source   = $raw['s'] ?? null;
		$op       = $raw['o'] ?? null;
		$document = $raw['d'] ?? null;
		$list     = $raw['c'] ?? null;

		if ( null === $number || null === $time || null === $actor || ! is_string( $source ) || ! in_array( $source, RevisionLog::SOURCES, true ) || ! is_string( $op ) || ( '' !== $op && 1 !== preg_match( '/^[0-9a-f]{32}$/D', $op ) ) || ! is_string( $document ) || ! in_array( $document, self::DOCUMENTS, true ) ) {
			return null;
		}

		if ( ! is_array( $list ) || ! array_is_list( $list ) || array() === $list || count( $list ) > Capacity::TYPED_CHANGES_PER_ENTRY ) {
			return null;
		}

		$changes = array();
		$seen    = array();

		foreach ( $list as $change ) {
			$clean = self::change_from( $document, $change );

			if ( null === $clean || isset( $seen[ $clean['f'] ] ) ) {
				return null;
			}

			$seen[ $clean['f'] ] = true;
			$changes[]           = $clean;
		}

		return array(
			'i' => $number,
			't' => $time,
			'a' => $actor,
			's' => $source,
			'o' => $op,
			'd' => $document,
			'c' => $changes,
		);
	}

	/**
	 * One change read from its stored form, null when it is not exactly that form: a field of the document, a mask, and for every side that is not left out a value of
	 * the kind of the field (a side that is left out is null).
	 *
	 * @param string $document One of DOCUMENTS.
	 * @param mixed  $raw      The decoded value.
	 * @return array<string, mixed>|null
	 *
	 * @phpstan-return Change|null
	 */
	private static function change_from( string $document, mixed $raw ): ?array {
		if ( ! is_array( $raw ) || array_is_list( $raw ) ) {
			return null;
		}

		$field = $raw['f'] ?? null;
		$mask  = Document::int( $raw['m'] ?? null, 0, 3 );

		if ( ! is_string( $field ) || ! self::is_field( $document, $field ) || null === $mask || ! array_key_exists( 'b', $raw ) || ! array_key_exists( 'a', $raw ) ) {
			return null;
		}

		foreach ( array(
			'b' => 1,
			'a' => 2,
		) as $key => $bit ) {
			if ( ( $mask & $bit ) > 0 ) {
				if ( null !== $raw[ $key ] ) {
					return null;
				}
			} elseif ( ! self::valid_value( $document, $field, $raw[ $key ] ) ) {
				return null;
			}
		}

		return array(
			'f' => $field,
			'b' => $raw['b'],
			'a' => $raw['a'],
			'm' => $mask,
		);
	}

	/**
	 * Whether a value that was kept is a value of its field.
	 *
	 * @param string $document One of DOCUMENTS.
	 * @param string $field    The field.
	 * @param mixed  $value    The value.
	 */
	private static function valid_value( string $document, string $field, mixed $value ): bool {
		if ( self::FOCUS === $document ) {
			return match ( $field ) {
				'primary' => null === $value || is_string( $value ),
				'extra' => is_array( $value ) && array_is_list( $value ) && self::all_strings( $value ),
				'cornerstone' => is_bool( $value ),
				default => false,
			};
		}

		if ( self::TEMPLATES === $field ) {
			return is_string( $value ) && in_array( $value, array( PostDocument::TEMPLATES_INHERIT, PostDocument::TEMPLATES_OFF ), true );
		}

		if ( null === $value ) {
			return true;
		}

		// The text of an entry: an object that names exactly the entry of its field.
		if ( ! is_string( $value ) || strlen( $value ) > Capacity::TYPED_VALUE_BYTES ) {
			return false;
		}

		$decoded = json_decode( $value, true, 12 );

		return is_array( $decoded ) && ! array_is_list( $decoded ) && ( $decoded['id'] ?? null ) === self::entry_of( $field );
	}
}
