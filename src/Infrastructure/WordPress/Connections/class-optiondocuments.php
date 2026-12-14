<?php
/**
 * One option row as a document store.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections;

use MagneroSEO\Domain\Connections\Documents;
use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Infrastructure\WordPress\Local\JsonOption;
use MagneroSEO\Infrastructure\WordPress\OptionRowFrame;
use MagneroSEO\Infrastructure\WordPress\Rows;
use wpdb;

/**
 * The real storage of a connection document: one option row holding canonical JSON, written by compare-and-swap on the exact stored bytes and deleted only
 * while it still holds the bytes that were read (Rows). The caller names the option; a newly created row is not autoloaded unless it is asked to be (only
 * the small module switch is). The serialization (canonical JSON, JsonOption::encode()), the autoload behavior and the public methods are what they have always been.
 *
 * What a read of the row says, and how it is bounded:
 *
 *  - fresh() asks the database one statement that moves nothing it should not: the name, the byte length of the value and the value itself only when it is within
 *    the bound of this storage (MAX_BYTES, or the one a caller gives; the registered row of the secret store has the smaller SECRET_MAX_BYTES). A value over the bound
 *    is not transferred and not decoded: the status is UNAVAILABLE, never absent and never invalid. The result buffers of the database object are flushed right before the
 *    statement is sent, and the answer counts only when the database then proves that THIS statement ran: no error, and its last_query is this very text. Both are needed. A
 *    filter of the query hook can drop a statement before WordPress flushes anything, and the object then still holds the text, the rows and the empty error of the statement
 *    that ran before it; when the same text was read earlier in the request (a second read of the same row) that old answer would match this one in everything but the fact
 *    that it ran. With the buffers flushed, a dropped statement leaves no last_query and no rows; and an empty answer is read as ABSENT only together with the proof that the
 *    statement ran, so the flush alone would turn a dropped statement into a missing row. ABSENT is therefore said only when the statement ran, without an error, and returned no
 *    row. An error, a dropped or replaced statement, more than one row, a row of another name (the comparison of the database is not case sensitive) or any cell that is not what
 *    was asked is UNAVAILABLE: the answer of a database that could not say is never "nothing is stored". A row whose value is an SQL NULL is INVALID with no bytes: it exists, it
 *    is damaged, and there is nothing to name in a compare-and-swap. A value within the bound that is not a canonical document is INVALID with its bytes, as before. Known limit: a
 *    database object that answers without running anything and leaves a last_query of the right text (a caching replacement of wpdb) can not be told from one that ran.
 *  - cached() reads the option through the options cache as before (so every filter of get_option() still applies) and refuses to decode a value over the bound
 *    (UNAVAILABLE). Known limit: a row that is not in the cache is loaded by get_option() itself, before this class can look at its size; only the decoding is bounded
 *    there. The secret stores never read through it.
 *
 * What a write says: SAVED only when the stored bytes read back are the ones that were written. When the statement did not win, the row is read again: if the database cannot say, or
 * the row still holds what the write was based on (the statement failed: no change, no competitor), the answer is FAILED; STALE only when the row was changed (or created, or deleted)
 * by somebody else. A document over the bound is FAILED without a statement.
 *
 * The site frame of one instance (kept by its own OptionRowFrame): the first public operation that finds a valid frame (the database object itself, a positive integer blog ID and an options table named
 * with letters, digits and underscores, 1 to 64 of them) binds the instance to it; the constructor reads no environment. Afterwards the instance works only while the current frame
 * is exactly that one, never silently moves to another (a replacement of the database object with the same names is another frame) and works again when the original frame
 * is back. In any other frame cached() and fresh() say UNAVAILABLE, write() says FAILED and delete() says false, and nothing is sent to the database. fresh() asks the database object
 * of the frame, with the table of the frame, not whatever is ambient. The frame is checked again after each outside call: the cache read, the statement preparation, the flush, the
 * query, the reading of its answer, the encoding, the row mutations, the autoload and the readback; a frame that moved meanwhile makes the answer UNAVAILABLE, FAILED or false. A
 * negative answer after a mutation says only that this call cannot vouch for the outcome, not that the row was left alone or restored. This protects the lifetime of one concrete
 * instance, not a capability token: bytes copied to another freshly constructed store prove nothing about their origin. Known limits: a switch away and back that happens invisibly inside
 * one outside call, two sites of the same blog ID and table names that one database object routes itself, and the lifetime of the composition around the instance are not seen here.
 *
 * A composition that has already captured its site (CompositionScope) hands the storage its frame as the fourth constructor argument: the storage keeps its own copy of it (a pinned one stays bound to that
 * site, a closed one answers as in any other frame, forever), reads no environment and never shares the instance with the caller or another store.
 */
final class OptionDocuments implements Documents {

	/**
	 * The most bytes of a stored value that fresh() and cached() take (a bound of the storage; every document of the plugin is smaller).
	 */
	public const MAX_BYTES = 8388608;

	/**
	 * The most bytes of the registered row of the secret store (an envelope of at most about 66000 bytes).
	 */
	public const SECRET_MAX_BYTES = 131072;

	/**
	 * The reader of the cache and the encoder.
	 *
	 * @var JsonOption
	 */
	private JsonOption $option;

	/**
	 * The most bytes of a stored value this storage takes.
	 *
	 * @var int
	 */
	private int $max_bytes;

	/**
	 * The site frame of this instance (see the class comment): its own helper, never shared with another store or with a clone of this one. Assigned only when the store is made and when it is cloned (see __clone()), so it is not readonly.
	 *
	 * @var OptionRowFrame
	 */
	private OptionRowFrame $frame;

	/**
	 * Creates the storage.
	 *
	 * @param string              $name      The option name.
	 * @param bool                $autoload  Whether a newly created row is autoloaded.
	 * @param int|null            $max_bytes The most bytes of a stored value to take; the bound of the storage when none is given (MAX_BYTES, and SECRET_MAX_BYTES for the registered row of the secret store).
	 * @param OptionRowFrame|null $frame     The frame of a composition that has already captured its site (pinned or closed): this storage works on its own copy of it, never on the instance itself. None gives it a
	 *                                       lazy helper of its own that binds at its first use. Neither case reads the environment here.
	 */
	public function __construct( private readonly string $name, private readonly bool $autoload = false, ?int $max_bytes = null, ?OptionRowFrame $frame = null ) {
		$this->option    = new JsonOption( $name, $autoload );
		$this->frame     = null === $frame ? new OptionRowFrame() : clone $frame;
		$this->max_bytes = null !== $max_bytes && $max_bytes > 0 ? $max_bytes : ( OwnedData::OPTION_CONNECTIONS_VAULT === $name ? self::SECRET_MAX_BYTES : self::MAX_BYTES );
	}

	/**
	 * A clone gets its own helper, which keeps the frame of the original as it is now (a bound copy stays bound to the same site, an unbound copy binds by its own first use); it reads no environment and never shares the helper with the original.
	 */
	public function __clone(): void {
		$this->frame = clone $this->frame;
	}

	/**
	 * What is stored, from the options cache.
	 *
	 * @return array{status: string, document: array<array-key, mixed>|null, raw: string|null}
	 */
	public function cached(): array {
		if ( null === $this->frame->enter() ) {
			return self::unavailable();
		}

		$raw = $this->option->raw();

		// A value that came from the cache of another frame is never decoded.
		if ( ! $this->frame->holds() || ( is_string( $raw ) && strlen( $raw ) > $this->max_bytes ) ) {
			return self::unavailable();
		}

		$read = JsonOption::interpret( $raw );

		return $this->frame->holds() ? $read : self::unavailable();
	}

	/**
	 * What is stored, from the database row itself: one bounded statement, run after the result buffers of the database object are flushed, and counted only when its last_query
	 * is this statement (a second read of the same row never takes the answer of the first for its own).
	 *
	 * @return array{status: string, document: array<array-key, mixed>|null, raw: string|null}
	 */
	public function fresh(): array {
		$frame = $this->frame->enter();

		if ( null === $frame ) {
			return self::unavailable();
		}

		// The database object and the table are those of the frame the instance is bound to, not whatever is ambient when the statement is made.
		$database  = $frame['db'];
		$statement = self::statement(
			$database,
			'SELECT option_name AS found_name, OCTET_LENGTH( option_value ) AS value_bytes, CASE WHEN OCTET_LENGTH( option_value ) <= %d THEN option_value ELSE NULL END AS value_text FROM %i WHERE option_name = %s LIMIT 2',
			$this->max_bytes,
			$frame['table'],
			$this->name
		);

		if ( null === $statement || ! $this->frame->holds() ) {
			return self::unavailable();
		}

		// Nothing of an earlier statement may be left for this one to be mistaken for: flush() clears last_result, last_query and last_error, so that a statement that is
		// dropped before it runs (a filter of the query hook answers false before WordPress flushes) leaves no text to match and no rows (see the class comment).
		$database->flush();

		if ( ! $this->frame->holds() ) {
			return self::unavailable();
		}

		$rows = $database->get_results( $statement, ARRAY_A );

		// The statement counts only when the database proves that this one ran: no error, and its last_query is this very text. A query hook that moved the frame makes the answer no one's.
		if ( ! is_array( $rows ) || '' !== $database->last_error || $statement !== $database->last_query || ! $this->frame->holds() ) {
			return self::unavailable();
		}

		$read = $this->interpret( $rows );

		return $this->frame->holds() ? $read : self::unavailable();
	}

	/**
	 * Writes a document.
	 *
	 * @param array<array-key, mixed> $document     The document.
	 * @param string|null             $expected_raw The bytes the caller read from fresh(), null when it found nothing.
	 * @return string One of SAVED, STALE, FAILED.
	 */
	public function write( array $document, ?string $expected_raw ): string {
		if ( null === $this->frame->enter() ) {
			return Documents::FAILED;
		}

		$json = JsonOption::encode( $document );

		if ( null === $json || strlen( $json ) > $this->max_bytes || ! $this->frame->holds() ) {
			return Documents::FAILED;
		}

		// Nothing to change: still only saved while the row is what the caller read.
		if ( $json === $expected_raw ) {
			$now = $this->fresh();

			if ( $json === $now['raw'] ) {
				return Documents::SAVED;
			}

			return Documents::UNAVAILABLE === $now['status'] ? Documents::FAILED : Documents::STALE;
		}

		$won = null === $expected_raw ? Rows::insert_option( $this->name, $json ) : Rows::replace_option( $this->name, $expected_raw, $json );

		// A frame that moved during the mutation: it ran in an unknown one, so the call can not say that it won, lost or left the row alone (FAILED is no promise of a rollback).
		if ( ! $this->frame->holds() ) {
			return Documents::FAILED;
		}

		if ( ! $won ) {
			return $this->lost( $expected_raw );
		}

		if ( $this->autoload && null === $expected_raw && function_exists( 'wp_set_option_autoload' ) ) {
			wp_set_option_autoload( $this->name, true );

			if ( ! $this->frame->holds() ) {
				return Documents::FAILED;
			}
		}

		// Believe the stored bytes, not the statement that just ran.
		return $this->fresh()['raw'] === $json ? Documents::SAVED : Documents::FAILED;
	}

	/**
	 * Deletes the row only while it holds exactly the given bytes.
	 *
	 * @param string $expected_raw The bytes the caller read.
	 * @return bool Whether this call deleted the row (false also for a row that holds other bytes, is gone already, whose statement failed, or that was asked in another frame than the one the
	 *              instance is bound to, or while the frame moved: then the row may or may not be gone; ask fresh() for ABSENT to say it is gone).
	 */
	public function delete( string $expected_raw ): bool {
		if ( null === $this->frame->enter() ) {
			return false;
		}

		$deleted = Rows::delete_option( $this->name, $expected_raw );

		return $deleted && $this->frame->holds();
	}

	/**
	 * What a write that did not win means, from the row as it is now: FAILED when the database cannot say, when the row still holds what the write was based on (or is still absent, for a
	 * create), because then nothing competed and the statement simply did not end as given; STALE when somebody else changed, created or deleted the row.
	 *
	 * @param string|null $expected_raw The bytes the write was based on, null for a create.
	 */
	private function lost( ?string $expected_raw ): string {
		$now = $this->fresh();

		if ( Documents::UNAVAILABLE === $now['status'] ) {
			return Documents::FAILED;
		}

		if ( null === $expected_raw ) {
			return Documents::ABSENT === $now['status'] ? Documents::FAILED : Documents::STALE;
		}

		return $now['raw'] === $expected_raw ? Documents::FAILED : Documents::STALE;
	}

	/**
	 * What the rows of the statement of fresh() say.
	 *
	 * @param array<array-key, mixed> $rows The rows of the answer.
	 * @return array{status: string, document: array<array-key, mixed>|null, raw: string|null}
	 */
	private function interpret( array $rows ): array {
		if ( array() === $rows ) {
			return array(
				'status'   => Documents::ABSENT,
				'document' => null,
				'raw'      => null,
			);
		}

		$row = $rows[0] ?? null;

		if ( 1 !== count( $rows ) || ! is_array( $row ) || array( 'found_name', 'value_bytes', 'value_text' ) !== array_keys( $row ) || $this->name !== $row['found_name'] ) {
			return self::unavailable();
		}

		// A row that exists with no text in it: damaged, and with no bytes to name.
		if ( null === $row['value_bytes'] ) {
			return array(
				'status'   => Documents::INVALID,
				'document' => null,
				'raw'      => null,
			);
		}

		$bytes = self::whole( $row['value_bytes'] );
		$text  = $row['value_text'];

		// A value over the bound was not transferred; a value within it came with exactly the length the database measured.
		if ( null === $bytes || $bytes > $this->max_bytes || ! is_string( $text ) || strlen( $text ) !== $bytes ) {
			return self::unavailable();
		}

		return JsonOption::interpret( $text );
	}

	/**
	 * What a storage that cannot say answers.
	 *
	 * @return array{status: string, document: null, raw: null}
	 */
	private static function unavailable(): array {
		return array(
			'status'   => Documents::UNAVAILABLE,
			'document' => null,
			'raw'      => null,
		);
	}

	/**
	 * Fills the placeholders of a statement made of literal text and placeholders only: whole numbers, texts and table names.
	 *
	 * @param wpdb       $database The database.
	 * @param string     $format   Statement with %d, %s and %i placeholders only.
	 * @param int|string ...$values One value for each placeholder.
	 * @return string|null The statement, null when the database gives none.
	 */
	private static function statement( wpdb $database, string $format, int|string ...$values ): ?string {
		$statement = $database->prepare( $format, ...$values );

		return is_string( $statement ) ? $statement : null;
	}

	/**
	 * A whole number of at least 0 from a cell of the database: an integer, or the digits of one without sign, space or leading zero that fit an integer. Null for anything else.
	 *
	 * @param mixed $value The cell.
	 */
	private static function whole( mixed $value ): ?int {
		if ( is_int( $value ) ) {
			return $value >= 0 ? $value : null;
		}

		if ( ! is_string( $value ) || 1 !== preg_match( '/^(?:0|[1-9][0-9]*)$/D', $value ) ) {
			return null;
		}

		$largest = (string) PHP_INT_MAX;

		if ( strlen( $value ) > strlen( $largest ) || ( strlen( $value ) === strlen( $largest ) && strcmp( $value, $largest ) > 0 ) ) {
			return null;
		}

		return (int) $value;
	}
}
