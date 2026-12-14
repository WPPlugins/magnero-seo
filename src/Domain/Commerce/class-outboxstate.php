<?php
/**
 * The bounded pending state of commerce change events.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Commerce;

use InvalidArgumentException;

/**
 * One immutable document of the commerce outbox of one site: the products whose shop data was written (provider and product post ID, never a value), the fixed words of the facts and of
 * the origins that were seen, what each of the two consumers (the modification tracker and IndexNow) has acknowledged, and, when the list was full, a dirty mark that asks for a bounded
 * reconciliation scan of the site. Pure: no clock, no randomness, no storage; the incarnation token comes from the future storage that creates the document.
 *
 * Document keys (the exact set; to_array() emits them in this canonical order, while inspection and from_stored() accept any key order): version (1), incarnation (32 lowercase hex), revision (int 0..PHP_INT_MAX), entries (list of at most MAX_PENDING), dirty (null or exact map).
 * Entry keys: provider (Dependency::ids), post_id (int > 0), sequence (int 1..revision, unique), facts (non-empty canonical subset of ChangeFacts::ALL), origins (non-empty canonical
 * subset of ORIGINS), acknowledged (exact map of the two consumers to bool; never both true, an entry that both acknowledged is removed). One entry per (provider, post_id), in first-seen
 * order. Dirty keys: generation (int 1..revision), modification and indexnow, each exact {cursor int >= 0, complete bool}, at least one incomplete.
 *
 * Every accepted change (record, ack, advance) raises the revision by one; a change that cannot raise it is refused (null), nothing wraps. What this model does NOT do: it is no lossless
 * capture (a full list only marks the site dirty), it cannot tell that a scan covered the site (the caller states it only after a successful bounded scan), and it proves no consumer
 * result; the acknowledgement is a bookkeeping fact of its caller. Storage, compare-and-swap, schema migration, uninstall and byte-size caps belong to a future adapter.
 */
final class OutboxState {

	/**
	 * The version of the document.
	 */
	public const VERSION = 1;

	/**
	 * The most products one document keeps.
	 */
	public const MAX_PENDING = 200;

	/**
	 * The most entries one head() answers.
	 */
	public const MAX_READ = 50;

	/**
	 * Nothing is stored. Reserved for the future storage adapter, which alone can prove absence (its Documents::ABSENT status); only then may it create defaults(). inspect() never returns it.
	 */
	public const ABSENT = 'absent';

	/**
	 * The stored value is exactly a current document.
	 */
	public const CURRENT = 'current';

	/**
	 * The stored value is a document of a newer version, which this code does not read or change.
	 */
	public const NEWER = 'newer';

	/**
	 * The stored value is no exact, bounded, consistent document of this version.
	 */
	public const INVALID = 'invalid';

	/**
	 * The consumer that settles the modification record of a product.
	 */
	public const MODIFICATION = 'modification';

	/**
	 * The consumer that offers a product to IndexNow.
	 */
	public const INDEXNOW = 'indexnow';

	/**
	 * The origins of a change, in the order an event lists them. Closed copy of CommerceChangeHooks::ORIGINS (the domain does not import the infrastructure); the words are the same.
	 */
	public const ORIGINS = array( 'woo_props', 'woo_variation', 'woo_variation_removed', 'brand_terms', 'edd_meta' );

	/**
	 * Creates the value; use defaults(), from_stored() or a change of an existing value.
	 *
	 * @param string                       $incarnation The token of this document, 32 lowercase hex characters.
	 * @param int                          $revision    The count of accepted changes, never below any sequence or generation.
	 * @param list<array<string,mixed>>    $entries     Valid entries, see the class comment.
	 * @param array<string,int|array>|null $dirty       The dirty mark, or null.
	 *
	 * @phpstan-param array{generation: int, modification: array{cursor: int, complete: bool}, indexnow: array{cursor: int, complete: bool}}|null $dirty
	 */
	private function __construct( public readonly string $incarnation, public readonly int $revision, private array $entries, private ?array $dirty ) {
	}

	/**
	 * The empty document: revision 0, no entries, not dirty.
	 *
	 * @param string $incarnation 32 lowercase hexadecimal characters, made by the storage that creates the document.
	 * @throws InvalidArgumentException When the token is not that; the message is fixed.
	 */
	public static function defaults( string $incarnation ): self {
		if ( ! self::is_incarnation( $incarnation ) ) {
			throw new InvalidArgumentException( 'A commerce outbox incarnation is 32 lowercase hexadecimal characters.' );
		}

		return new self( $incarnation, 0, array(), null );
	}

	/**
	 * What a stored value is. Never throws, whatever the value is; reads only what is bounded (at most MAX_PENDING entries of fixed size).
	 *
	 * @param mixed $stored The raw stored value, any type. Null is INVALID: the domain cannot prove absence, so null (or an unavailable read) is never an empty success.
	 * @return string CURRENT, NEWER or INVALID (never ABSENT; see ABSENT).
	 */
	public static function inspect( mixed $stored ): string {
		if ( is_array( $stored ) && array_key_exists( 'version', $stored ) && is_int( $stored['version'] ) && $stored['version'] > self::VERSION ) {
			return self::NEWER;
		}

		return null === self::parse( $stored ) ? self::INVALID : self::CURRENT;
	}

	/**
	 * The value of an exact current document.
	 *
	 * @param array<mixed> $stored The stored document.
	 * @throws InvalidArgumentException When it is not exactly a current document; the message is fixed and holds no value of it.
	 */
	public static function from_stored( array $stored ): self {
		$state = self::parse( $stored );

		if ( null === $state ) {
			throw new InvalidArgumentException( 'A stored commerce outbox is an exact current document.' );
		}

		return $state;
	}

	/**
	 * The exact canonical document, ready to store.
	 *
	 * @return array<string,mixed>
	 */
	public function to_array(): array {
		$entries = array();

		foreach ( $this->entries as $entry ) {
			$entries[] = array(
				'provider'     => $entry['provider'],
				'post_id'      => $entry['post_id'],
				'sequence'     => $entry['sequence'],
				'facts'        => $entry['facts'],
				'origins'      => $entry['origins'],
				'acknowledged' => array(
					self::MODIFICATION => $entry['acknowledged'][ self::MODIFICATION ],
					self::INDEXNOW     => $entry['acknowledged'][ self::INDEXNOW ],
				),
			);
		}

		return array(
			'version'     => self::VERSION,
			'incarnation' => $this->incarnation,
			'revision'    => $this->revision,
			'entries'     => $entries,
			'dirty'       => null === $this->dirty ? null : self::copy_dirty( $this->dirty ),
		);
	}

	/**
	 * The pending entries, in first-seen order.
	 *
	 * @return list<array<string,mixed>>
	 */
	public function entries(): array {
		return $this->entries;
	}

	/**
	 * Records that data of a product was written. The revision rises on every valid event, also for words the entry holds already: the event says data was written, not that a printed value
	 * changed. A known product keeps its place, gets the union of the words, a new sequence and both acknowledgements reset. A new product is appended below the cap; at the cap nothing is
	 * evicted or appended and the site is marked dirty instead. Any record while dirty restarts the dirty mark with a new generation and both cursors at 0, so a change behind an old scan
	 * cursor is never lost.
	 *
	 * @param int          $post_id  The ID of the product post, above 0.
	 * @param string       $provider A Dependency id.
	 * @param array<mixed> $facts    A non-empty list of at most six ChangeFacts words (repeats allowed).
	 * @param array<mixed> $origins  A non-empty list of at most five ORIGINS words (repeats allowed).
	 * @return self|null The new state, or null (this one unchanged) when an argument is not exact or the revision cannot rise.
	 */
	public function record( int $post_id, string $provider, array $facts, array $origins ): ?self {
		if ( $post_id < 1 || ! in_array( $provider, Dependency::ids(), true ) || PHP_INT_MAX === $this->revision ) {
			return null;
		}

		$fact_words   = self::words( $facts, ChangeFacts::ALL );
		$origin_words = self::words( $origins, self::ORIGINS );

		if ( null === $fact_words || null === $origin_words ) {
			return null;
		}

		$revision = $this->revision + 1;
		$entries  = $this->entries;
		$index    = $this->index_of( $provider, $post_id );
		$overflow = false;

		if ( null !== $index ) {
			$entries[ $index ] = array(
				'provider'     => $provider,
				'post_id'      => $post_id,
				'sequence'     => $revision,
				'facts'        => self::ordered( ChangeFacts::ALL, array_merge( $entries[ $index ]['facts'], $fact_words ) ),
				'origins'      => self::ordered( self::ORIGINS, array_merge( $entries[ $index ]['origins'], $origin_words ) ),
				'acknowledged' => array(
					self::MODIFICATION => false,
					self::INDEXNOW     => false,
				),
			);
		} elseif ( count( $entries ) < self::MAX_PENDING ) {
			$entries[] = array(
				'provider'     => $provider,
				'post_id'      => $post_id,
				'sequence'     => $revision,
				'facts'        => $fact_words,
				'origins'      => $origin_words,
				'acknowledged' => array(
					self::MODIFICATION => false,
					self::INDEXNOW     => false,
				),
			);
		} else {
			$overflow = true;
		}

		$dirty = $this->dirty;

		if ( $overflow || null !== $dirty ) {
			$dirty = self::fresh_dirty( $revision );
		}

		return new self( $this->incarnation, $revision, $entries, $dirty );
	}

	/**
	 * The first pending entries, for a reader that looks only; nothing is acknowledged. Every consumer sees every pending entry (also one it acknowledged already): the entry says which.
	 *
	 * @param int $limit How many, 1 to MAX_READ.
	 * @return list<array<string,mixed>> The entries, or an empty list for a limit outside that range.
	 */
	public function head( int $limit = self::MAX_READ ): array {
		if ( $limit < 1 || $limit > self::MAX_READ ) {
			return array();
		}

		return array_slice( $this->entries, 0, $limit );
	}

	/**
	 * Acknowledges one entry for one consumer. Only the exact incarnation, provider, product and sequence count: a newer record of the product (new sequence) or another document can never
	 * be removed by an old acknowledgement. When both consumers have acknowledged, the entry is removed. Other entries and the dirty mark do not change; the revision rises. It is a
	 * bookkeeping step, not a claim that the consumer's work happened exactly once.
	 *
	 * @param string $incarnation The incarnation the caller read the entry from.
	 * @param string $provider    A Dependency id.
	 * @param int    $post_id     The product post ID.
	 * @param int    $sequence    The sequence of the entry as the caller read it.
	 * @param string $consumer    MODIFICATION or INDEXNOW.
	 * @return self|null The new state, or null (this one unchanged) when nothing matches exactly, the consumer acknowledged it already or the revision cannot rise.
	 */
	public function ack( string $incarnation, string $provider, int $post_id, int $sequence, string $consumer ): ?self {
		if ( $incarnation !== $this->incarnation || ! self::is_consumer( $consumer ) || PHP_INT_MAX === $this->revision ) {
			return null;
		}

		$index = $this->index_of( $provider, $post_id );

		if ( null === $index || $this->entries[ $index ]['sequence'] !== $sequence || $this->entries[ $index ]['acknowledged'][ $consumer ] ) {
			return null;
		}

		$entries = $this->entries;

		$entries[ $index ]['acknowledged'][ $consumer ] = true;

		if ( $entries[ $index ]['acknowledged'][ self::MODIFICATION ] && $entries[ $index ]['acknowledged'][ self::INDEXNOW ] ) {
			unset( $entries[ $index ] );
			$entries = array_values( $entries );
		}

		return new self( $this->incarnation, $this->revision + 1, $entries, $this->dirty );
	}

	/**
	 * The dirty mark: a full list asked for a reconciliation scan of the site.
	 *
	 * @return array<string,mixed>|null The exact map (generation, modification, indexnow with cursor and complete), or null when not dirty.
	 */
	public function reconciliation(): ?array {
		return null === $this->dirty ? null : self::copy_dirty( $this->dirty );
	}

	/**
	 * Moves the cursor of one consumer through the reconciliation scan. Only the matching incarnation and dirty generation, a consumer that is not complete and its exact cursor count; the new
	 * cursor must not go back, and an unfinished step must go forward. The revision rises. Only that consumer changes; when both are complete the dirty mark is cleared. Retained entries and
	 * their acknowledgements are never touched. Whether the scan covered what it should is stated by the caller after a successful bounded scan; this method cannot know it. A later record
	 * restarts the generation, so an old step is refused.
	 *
	 * @param string $incarnation     The incarnation the caller read the dirty mark from.
	 * @param int    $generation      The dirty generation the caller read.
	 * @param string $consumer        MODIFICATION or INDEXNOW.
	 * @param int    $expected_cursor The cursor the caller read for that consumer.
	 * @param int    $next_cursor     The cursor after the step, not below the expected one.
	 * @param bool   $complete        Whether the consumer finished its scan with this step.
	 * @return self|null The new state, or null (this one unchanged) when anything is stale or not exact, or the revision cannot rise.
	 */
	public function advance( string $incarnation, int $generation, string $consumer, int $expected_cursor, int $next_cursor, bool $complete ): ?self {
		if ( $incarnation !== $this->incarnation || null === $this->dirty || ! self::is_consumer( $consumer ) || PHP_INT_MAX === $this->revision ) {
			return null;
		}

		if ( $this->dirty['generation'] !== $generation || $this->dirty[ $consumer ]['complete'] || $this->dirty[ $consumer ]['cursor'] !== $expected_cursor ) {
			return null;
		}

		if ( $next_cursor < $expected_cursor || ( ! $complete && $next_cursor === $expected_cursor ) ) {
			return null;
		}

		$dirty = $this->dirty;

		$dirty[ $consumer ] = array(
			'cursor'   => $next_cursor,
			'complete' => $complete,
		);

		if ( $dirty[ self::MODIFICATION ]['complete'] && $dirty[ self::INDEXNOW ]['complete'] ) {
			$dirty = null;
		}

		return new self( $this->incarnation, $this->revision + 1, $this->entries, $dirty );
	}

	/**
	 * The index of the entry of a product, or null.
	 *
	 * @param string $provider A Dependency id.
	 * @param int    $post_id  The product post ID.
	 */
	private function index_of( string $provider, int $post_id ): ?int {
		foreach ( $this->entries as $index => $entry ) {
			if ( $entry['provider'] === $provider && $entry['post_id'] === $post_id ) {
				return $index;
			}
		}

		return null;
	}

	/**
	 * A new dirty mark: both consumers at cursor 0, not complete.
	 *
	 * @param int $generation The revision that restarts it.
	 * @return array<string,mixed>
	 */
	private static function fresh_dirty( int $generation ): array {
		return array(
			'generation'       => $generation,
			self::MODIFICATION => array(
				'cursor'   => 0,
				'complete' => false,
			),
			self::INDEXNOW     => array(
				'cursor'   => 0,
				'complete' => false,
			),
		);
	}

	/**
	 * The dirty mark with its keys in canonical order.
	 *
	 * @param array<string,mixed> $dirty A valid dirty mark.
	 * @return array<string,mixed>
	 */
	private static function copy_dirty( array $dirty ): array {
		return array(
			'generation'       => $dirty['generation'],
			self::MODIFICATION => array(
				'cursor'   => $dirty[ self::MODIFICATION ]['cursor'],
				'complete' => $dirty[ self::MODIFICATION ]['complete'],
			),
			self::INDEXNOW     => array(
				'cursor'   => $dirty[ self::INDEXNOW ]['cursor'],
				'complete' => $dirty[ self::INDEXNOW ]['complete'],
			),
		);
	}

	/**
	 * Whether a value is the token of an incarnation.
	 *
	 * @param mixed $value Candidate, any type.
	 */
	private static function is_incarnation( mixed $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/\A[0-9a-f]{32}\z/', $value );
	}

	/**
	 * Whether a value is one of the two consumers.
	 *
	 * @param mixed $value Candidate, any type.
	 */
	private static function is_consumer( mixed $value ): bool {
		return self::MODIFICATION === $value || self::INDEXNOW === $value;
	}

	/**
	 * The words of a vocabulary that a list holds, once each, in the order of the vocabulary.
	 *
	 * @param array $vocabulary The closed vocabulary.
	 * @param array $words      Words of that vocabulary.
	 * @return list<string>
	 *
	 * @phpstan-param list<string> $vocabulary
	 * @phpstan-param list<string> $words
	 */
	private static function ordered( array $vocabulary, array $words ): array {
		return array_values( array_filter( $vocabulary, static fn ( string $word ): bool => in_array( $word, $words, true ) ) );
	}

	/**
	 * The canonical words of an input list, or null. The raw size is checked before any loop; repeats are allowed.
	 *
	 * @param mixed $raw        Candidate, any type.
	 * @param array $vocabulary The closed vocabulary.
	 * @return list<string>|null Non-empty, from the vocabulary only, once each, in its order; null for anything else.
	 *
	 * @phpstan-param list<string> $vocabulary
	 */
	private static function words( mixed $raw, array $vocabulary ): ?array {
		if ( ! is_array( $raw ) || count( $raw ) < 1 || count( $raw ) > count( $vocabulary ) || ! array_is_list( $raw ) ) {
			return null;
		}

		foreach ( $raw as $word ) {
			if ( ! is_string( $word ) || ! in_array( $word, $vocabulary, true ) ) {
				return null;
			}
		}

		return self::ordered( $vocabulary, $raw );
	}

	/**
	 * The words of a stored list when they are exactly canonical, or null.
	 *
	 * @param mixed $raw        Candidate, any type.
	 * @param array $vocabulary The closed vocabulary.
	 * @return list<string>|null
	 *
	 * @phpstan-param list<string> $vocabulary
	 */
	private static function canonical_words( mixed $raw, array $vocabulary ): ?array {
		$words = self::words( $raw, $vocabulary );

		return null !== $words && $words === $raw ? $words : null;
	}

	/**
	 * A stored map of exactly the given keys, each in the same set; the keys are not checked for order.
	 *
	 * @param mixed $raw  Candidate, any type.
	 * @param array $keys The exact keys.
	 *
	 * @phpstan-param list<string> $keys
	 */
	private static function has_exact_keys( mixed $raw, array $keys ): bool {
		if ( ! is_array( $raw ) || count( $raw ) !== count( $keys ) ) {
			return false;
		}

		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $raw ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * One stored entry as a canonical entry, or null when it is not exact.
	 *
	 * @param mixed $raw      Candidate, any type.
	 * @param int   $revision The revision of the document.
	 * @return array<string,mixed>|null
	 */
	private static function parse_entry( mixed $raw, int $revision ): ?array {
		if ( ! self::has_exact_keys( $raw, array( 'provider', 'post_id', 'sequence', 'facts', 'origins', 'acknowledged' ) ) ) {
			return null;
		}

		$provider = $raw['provider'];
		$post_id  = $raw['post_id'];
		$sequence = $raw['sequence'];

		if ( ! is_string( $provider ) || ! in_array( $provider, Dependency::ids(), true ) || ! is_int( $post_id ) || $post_id < 1 || ! is_int( $sequence ) || $sequence < 1 || $sequence > $revision ) {
			return null;
		}

		$facts   = self::canonical_words( $raw['facts'], ChangeFacts::ALL );
		$origins = self::canonical_words( $raw['origins'], self::ORIGINS );
		$acks    = $raw['acknowledged'];

		if ( null === $facts || null === $origins || ! self::has_exact_keys( $acks, array( self::MODIFICATION, self::INDEXNOW ) ) ) {
			return null;
		}

		if ( ! is_bool( $acks[ self::MODIFICATION ] ) || ! is_bool( $acks[ self::INDEXNOW ] ) || ( $acks[ self::MODIFICATION ] && $acks[ self::INDEXNOW ] ) ) {
			return null;
		}

		return array(
			'provider'     => $provider,
			'post_id'      => $post_id,
			'sequence'     => $sequence,
			'facts'        => $facts,
			'origins'      => $origins,
			'acknowledged' => array(
				self::MODIFICATION => $acks[ self::MODIFICATION ],
				self::INDEXNOW     => $acks[ self::INDEXNOW ],
			),
		);
	}

	/**
	 * A stored dirty mark as a canonical one, or null when it is not exact.
	 *
	 * @param mixed $raw      Candidate, any type; null (not dirty) is handled by the caller. A mark whose consumers are both complete is never stored, so it is not exact (null).
	 * @param int   $revision The revision of the document.
	 * @return array<string,mixed>|null
	 */
	private static function parse_dirty( mixed $raw, int $revision ): ?array {
		if ( ! self::has_exact_keys( $raw, array( 'generation', self::MODIFICATION, self::INDEXNOW ) ) ) {
			return null;
		}

		$generation = $raw['generation'];

		if ( ! is_int( $generation ) || $generation < 1 || $generation > $revision ) {
			return null;
		}

		$dirty = array( 'generation' => $generation );

		foreach ( array( self::MODIFICATION, self::INDEXNOW ) as $consumer ) {
			$progress = $raw[ $consumer ];

			if ( ! self::has_exact_keys( $progress, array( 'cursor', 'complete' ) ) || ! is_int( $progress['cursor'] ) || $progress['cursor'] < 0 || ! is_bool( $progress['complete'] ) ) {
				return null;
			}

			$dirty[ $consumer ] = array(
				'cursor'   => $progress['cursor'],
				'complete' => $progress['complete'],
			);
		}

		return $dirty[ self::MODIFICATION ]['complete'] && $dirty[ self::INDEXNOW ]['complete'] ? null : $dirty;
	}

	/**
	 * The state of an exact current document, or null for anything else. Never throws.
	 *
	 * @param mixed $stored Candidate, any type.
	 */
	private static function parse( mixed $stored ): ?self {
		if ( ! self::has_exact_keys( $stored, array( 'version', 'incarnation', 'revision', 'entries', 'dirty' ) ) ) {
			return null;
		}

		$revision = $stored['revision'];
		$entries  = $stored['entries'];

		if ( self::VERSION !== $stored['version'] || ! self::is_incarnation( $stored['incarnation'] ) || ! is_int( $revision ) || $revision < 0 ) {
			return null;
		}

		if ( ! is_array( $entries ) || count( $entries ) > self::MAX_PENDING || ! array_is_list( $entries ) ) {
			return null;
		}

		$parsed    = array();
		$keys      = array();
		$sequences = array();

		foreach ( $entries as $raw ) {
			$entry = self::parse_entry( $raw, $revision );

			if ( null === $entry ) {
				return null;
			}

			$key = $entry['provider'] . ':' . $entry['post_id'];

			if ( isset( $keys[ $key ] ) || isset( $sequences[ $entry['sequence'] ] ) ) {
				return null;
			}

			$keys[ $key ]                    = true;
			$sequences[ $entry['sequence'] ] = true;
			$parsed[]                        = $entry;
		}

		$dirty = null;

		if ( null !== $stored['dirty'] ) {
			$dirty = self::parse_dirty( $stored['dirty'], $revision );

			if ( null === $dirty ) {
				return null;
			}
		}

		return new self( $stored['incarnation'], $revision, $parsed, $dirty );
	}
}
