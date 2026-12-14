<?php
/**
 * The private, bounded, short-lived copy of the rows of the last CSV file that was sent in.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\MetaSchema;
use MagneroSEO\Domain\Portability\Capacity;
use MagneroSEO\Domain\Portability\Code;
use MagneroSEO\Domain\Portability\CsvTable;
use MagneroSEO\Domain\Portability\FieldValues;
use MagneroSEO\Domain\Portability\Item;
use MagneroSEO\Domain\Portability\Names;
use MagneroSEO\Infrastructure\Queue\Clock;
use MagneroSEO\Infrastructure\WordPress\Analysis\OptionDocuments;
use MagneroSEO\Infrastructure\WordPress\Rows;

/**
 * Where an uploaded CSV file waits between the upload and the previews of its parts. What is kept is NOT the file: the file is read once, in memory, and what is
 * stored is its rows (the identity of the object and the values of the fields, already judged by the schema), the columns, the counts and the descriptions of the
 * rows that were refused. The bytes of the file are never written to disk, never to the uploads folder and never to a place anybody can open by an address: they
 * go into one option of the product (Names::OPTION_UPLOAD), non-autoloaded, that only the code of this module reads.
 *
 * WHAT THE STORE KNOWS ABOUT THE ROW, AND NEVER GUESSES. Every question about the row is asked with the proven read of this module (VerifiedReads::option: one statement
 * that always answers a row when it ran, with the token of the call, a bounded value, and the exact option name compared on bytes). The answer is one of six states
 * (inspect()):
 *
 *  - ABSENT: the database PROVED that there is no row. Only this is "nothing is waiting".
 *  - CURRENT / EXPIRED: a document that is exactly a document of this version (every key, every row, every error, every value judged below), not yet / no longer
 *    within its time.
 *  - NEWER: a document that this build must not read or touch: a version later than this one, or this version with a key this build does not know.
 *  - CORRUPT: a text that is no document of this version (not JSON, deeper than allowed, a key missing, a value of another kind, a row that the CSV schema would never
 *    have made, counts that do not add up, a text that does not read back as exactly itself).
 *  - UNAVAILABLE: the database could not be asked provably, or the text is larger than the read allows (Capacity::UPLOAD_BYTES is the bound of the read as well: VerifiedReads
 *    answers "not proven" for a text over it without saying which of the two it was, so the two are ONE state here, and nothing is read as empty).
 *
 * A read never writes and never deletes anything, not even an expired document: a status call, a preview and a page view never change the database.
 *
 * THE RULES OF THE ROW.
 *  - ONE file at a time (unchanged policy): a new upload replaces the one that waits, whoever owns it (a person who was working on the replaced one is told that it is
 *    gone when they ask for its next part, never given the rows of somebody else's file). The document names its owner and only the owner (or an administrator, see
 *    Services) reads it or discards it.
 *  - put() changes only a row that is PROVED absent, or is a valid document of this version (current or expired). A newer, a corrupt or an unavailable row is kept exactly
 *    as it is and put() says which (a damaged row is NOT replaced any more). The write is a compare-and-swap on the exact bytes that were read (a pure callback: no hook, no
 *    network, nothing of its own, inside OptionDocuments::update; the retry is a fresh proven read and a fresh decision, at most TRIES in all), the entitlement of the caller is
 *    asked again right before every write, and a stored result is only claimed after a proven read-back shows that exactly these bytes are stored. No identifier is ever
 *    returned for a write that was replaced, removed, not confirmed or not made.
 *  - discard_checked() deletes only the upload that has this identifier and that the caller is allowed to discard (the owner, or the administrator rule that Services passes),
 *    judged on the SAME snapshot whose exact bytes the delete is conditioned on. A different valid upload is "not this upload" and none of its details are given. A newer,
 *    corrupt or unavailable row is never deleted and never called gone. The result is read back: only a row that no longer holds the bytes that were read is "gone", and a
 *    replacement that appeared meanwhile is never touched.
 *  - BOUNDED: at most Capacity::UPLOAD_BYTES bytes of stored document (a file that makes a larger one is refused, never cut), at most Capacity::CSV_ROWS rows and the other
 *    bounds of the CSV format, at most Capacity::UPLOAD_TTL seconds of life. Nothing runs on a schedule and no read drops an expired document: it is dropped by a new upload
 *    that replaces it, by an authorised discard of its identifier, by the last part of its job (the completion cleanup of Services, by identifier), or by the data deletion of
 *    the product (it is listed in the data register by its full option name). Until then an expired document of a person stays in the option.
 *
 * Honest limits. No statement here is a lock and the option name is the only unique key. Two puts that read the same row cannot both replace it (the replace is conditioned on
 * the exact bytes that were read): the second one reads again and, under the one-upload rule, replaces the first one's upload; the first then finds at its read-back that its bytes
 * are not the ones stored and answers a conflict (never a stored result). A delete and a replace are single conditional statements, not one transaction with the read; the read-back
 * is what is claimed, not atomicity, and an upload that was stored and replaced before the read-back is told as not stored. A corrupt, newer or unavailable row cannot be removed by
 * this class at all: there is no repair path in the product for it (see the report of the correction).
 *
 * Stored form (version 1, every key required, in this order): v version, id, ow owner, at time stored, ex expiry, nm a short plain name of the file (never a path), cl the
 * columns, ig the information columns that are ignored, tt the number of data rows of the file, ec the number of rows that were refused, er the first of them (line,
 * word, column), rw the rows (line, type, object ID, taxonomy, fields).
 *
 * @phpstan-type Upload array{id: string, owner: int, at: int, expires: int, name: string, columns: list<string>, ignored: list<string>, total: int, error_count: int, errors: list<array{l: int, c: string, f: string}>, rows: list<array{l: int, t: string, i: int, x: string, f: array<string, string|bool|null>}>}
 */
final class UploadStore {

	public const VERSION = 1;

	/**
	 * What the row is (inspect()).
	 */
	public const ABSENT      = 'absent';
	public const CURRENT     = 'current';
	public const EXPIRED     = 'expired';
	public const NEWER       = 'newer';
	public const CORRUPT     = 'corrupt';
	public const UNAVAILABLE = 'unavailable';

	/**
	 * What put() and discard_checked() answer ("status").
	 */
	public const STORED      = 'stored';
	public const TOO_BIG     = 'too_large';
	public const BLOCKED     = 'blocked';
	public const FAILED      = 'failed';
	public const CONFLICT    = 'conflict';
	public const DENIED      = 'denied';
	public const UNCONFIRMED = 'unconfirmed';
	public const DISCARDED   = 'discarded';
	public const GONE        = 'gone';
	public const OTHER       = 'other';

	/**
	 * The most attempts of one put(): each one is a fresh proven read and a fresh decision.
	 */
	private const TRIES = 3;

	/**
	 * Creates the store.
	 *
	 * @param OptionDocuments       $options   Option documents (the compare-and-swap write of put()).
	 * @param Clock                 $clock     The clock.
	 * @param AllowedVariables|null $variables The template variables of the registered ACF mappings, for the templates the rows of a file may hold; none when null.
	 */
	public function __construct(
		private readonly OptionDocuments $options,
		private readonly Clock $clock,
		private readonly ?AllowedVariables $variables = null,
	) {
	}

	/**
	 * The template variable names the rows of a file may use, as the settings register them now.
	 *
	 * @return list<string>
	 */
	private function additional(): array {
		return null === $this->variables ? array() : $this->variables->all();
	}

	/**
	 * Stores the rows of a file, replacing the upload that waits (a valid one, current or expired) or taking the place of a row that is proved to be absent.
	 *
	 * @param int                  $owner    The user who sent the file.
	 * @param string               $name     The name of the file as the browser gave it (only plain characters are kept, at most 80).
	 * @param array<string, mixed> $table    What CsvTable::read() answered (ok).
	 * @param callable|null        $entitled Answers whether the caller still holds the entitlement to upload; asked again right before every write (never inside the callback of the
	 *                                       compare-and-swap). Null asks nothing.
	 * @return array{status: string, id: string, state: string} "status": STORED (with the identifier: these exact bytes were read back), TOO_BIG, BLOCKED (the row that waits is NEWER or
	 *                                                          CORRUPT, named in "state", and is kept as it is), UNAVAILABLE, DENIED (the entitlement is gone), CONFLICT (the row was changed or
	 *                                                          replaced by somebody else, and nothing of this write is claimed), UNCONFIRMED (the write may have happened and could not be read
	 *                                                          back) or FAILED. The identifier is empty unless the status is STORED.
	 */
	public function put( int $owner, string $name, array $table, ?callable $entitled = null ): array {
		$id  = bin2hex( random_bytes( 16 ) );
		$now = $this->clock->now();
		$doc = array(
			'v'  => self::VERSION,
			'id' => $id,
			'ow' => $owner,
			'at' => $now,
			'ex' => $now + Capacity::UPLOAD_TTL,
			'nm' => self::plain_name( $name ),
			'cl' => $table['columns'] ?? array(),
			'ig' => $table['ignored'] ?? array(),
			'tt' => (int) ( $table['total'] ?? 0 ),
			'ec' => (int) ( $table['error_count'] ?? 0 ),
			'er' => $table['errors'] ?? array(),
			'rw' => $table['rows'] ?? array(),
		);

		$text = self::encode( $doc );

		if ( null === $text ) {
			return self::answer( self::FAILED );
		}

		if ( strlen( $text ) > Capacity::UPLOAD_BYTES ) {
			return self::answer( self::TOO_BIG );
		}

		// What this class writes it can always read back: a document that its own reader would refuse is never stored.
		if ( null === self::read_document( $text, $this->additional() )['doc'] ) {
			return self::answer( self::FAILED );
		}

		for ( $try = 0; $try < self::TRIES; ++$try ) {
			$snapshot = $this->snapshot();

			if ( self::UNAVAILABLE === $snapshot['state'] ) {
				return self::answer( self::UNAVAILABLE );
			}

			// A newer document, one with a key this build does not know, and one that is damaged are kept exactly as they are.
			if ( in_array( $snapshot['state'], array( self::NEWER, self::CORRUPT ), true ) ) {
				return self::answer( self::BLOCKED, '', $snapshot['state'] );
			}

			// The entitlement is asked again right before the write, after the read (which runs the hooks of other plugins).
			if ( null !== $entitled && true !== $entitled() ) {
				return self::answer( self::DENIED );
			}

			$expected = $snapshot['raw'];
			$status   = $this->options->update(
				Names::OPTION_UPLOAD,
				static fn ( ?string $current ): string|false => $current === $expected ? $text : false,
				1
			);

			if ( OptionDocuments::APPLIED !== $status ) {
				// The row is not what was read (changed meanwhile) or the statement did not replace it: read again, decide again.
				continue;
			}

			$read = VerifiedReads::option( Names::OPTION_UPLOAD );

			if ( ! $read['ok'] ) {
				return self::answer( self::UNCONFIRMED );
			}

			// Exactly these bytes are stored: this upload is. Anything else (removed, replaced by somebody else's upload) is not claimed.
			return $text === $read['value'] ? self::answer( self::STORED, $id ) : self::answer( self::CONFLICT );
		}

		return self::answer( self::CONFLICT );
	}

	/**
	 * What the row is, and the upload it holds when it is a valid document of this version. A read: it writes nothing and drops nothing.
	 *
	 * @return array{state: string, doc: array<string, mixed>|null} The state is one of ABSENT, CURRENT, EXPIRED, NEWER, CORRUPT, UNAVAILABLE; the upload is given for CURRENT and EXPIRED only.
	 *
	 * @phpstan-return array{state: string, doc: Upload|null}
	 */
	public function inspect(): array {
		$snapshot = $this->snapshot();

		return array(
			'state' => $snapshot['state'],
			'doc'   => $snapshot['doc'],
		);
	}

	/**
	 * The waiting upload when it is current (valid and not expired), null for every other state. A read that cannot tell "nothing waits" from "the row is newer, damaged or could not
	 * be read": a caller that has to tell them apart uses inspect(). It never drops an expired upload.
	 *
	 * @return array<string, mixed>|null
	 *
	 * @phpstan-return Upload|null
	 */
	public function current(): ?array {
		$snapshot = $this->inspect();

		return self::CURRENT === $snapshot['state'] ? $snapshot['doc'] : null;
	}

	/**
	 * Drops the upload with this identifier when the caller may discard it.
	 *
	 * The decision and the delete are made on ONE snapshot: the upload with this identifier is the document that was read; the caller is judged on its owner ($owned); the delete
	 * is conditioned on the exact bytes that were read, so an upload that replaced it meanwhile survives; and the result is read back.
	 *
	 * @param string        $id       The identifier.
	 * @param callable      $owned    Answers, for the owner of the upload that was read, whether the caller may discard it (the owner, or the administrator rule).
	 * @param callable|null $entitled Answers whether the caller still holds the entitlement; asked again right before the delete. Null asks nothing.
	 * @return array{status: string, state: string} "status": DISCARDED (this upload's bytes were deleted and are proven gone), GONE (nothing of this upload is stored: the row is proven
	 *                                              absent, or no longer holds the bytes that were read, and nothing was erased by this call), OTHER (a valid upload with another
	 *                                              identifier waits: not this upload, nothing of it is said), DENIED (this upload, not the caller's to discard), BLOCKED (the row is NEWER
	 *                                              or CORRUPT, named in "state", and is kept), UNAVAILABLE (the row could not be read provably), UNCONFIRMED (the delete was made and the
	 *                                              read-back is not proven) or FAILED (the delete did not take the row).
	 */
	public function discard_checked( string $id, callable $owned, ?callable $entitled = null ): array {
		$snapshot = $this->snapshot();

		if ( self::UNAVAILABLE === $snapshot['state'] ) {
			return self::outcome( self::UNAVAILABLE );
		}

		if ( self::ABSENT === $snapshot['state'] ) {
			return self::outcome( self::GONE );
		}

		if ( in_array( $snapshot['state'], array( self::NEWER, self::CORRUPT ), true ) ) {
			return self::outcome( self::BLOCKED, $snapshot['state'] );
		}

		$doc = $snapshot['doc'];
		$raw = $snapshot['raw'];

		// A valid upload with another identifier is not this one: nothing of it is deleted and nothing of it (not its owner) is said.
		if ( null === $doc || null === $raw || $doc['id'] !== $id ) {
			return self::outcome( self::OTHER );
		}

		if ( true !== $owned( $doc['owner'] ) || ( null !== $entitled && true !== $entitled() ) ) {
			return self::outcome( self::DENIED );
		}

		$deleted = Rows::delete_option( Names::OPTION_UPLOAD, $raw );
		$read    = VerifiedReads::option( Names::OPTION_UPLOAD );

		if ( ! $read['ok'] ) {
			return self::outcome( self::UNCONFIRMED );
		}

		// The row still holds the bytes that were read: the delete did not take it (a contradiction when the statement said it did: never called gone).
		if ( $raw === $read['value'] ) {
			return self::outcome( $deleted ? self::UNCONFIRMED : self::FAILED );
		}

		// The bytes are not stored any more. A replacement (a new upload) that stands there is not this call's and is left exactly as it is.
		return self::outcome( $deleted ? self::DISCARDED : self::GONE );
	}

	/**
	 * Drops the upload with this identifier, by its identifier alone (no caller: the completion cleanup of a job that used the upload). It deletes only a valid document with exactly this
	 * identifier, on the exact bytes that were read, and answers true only when the upload is proven not to be stored any more: gone now, never there, or another upload waits. A newer,
	 * corrupt or unavailable row is never deleted and answers false. A caller that has a person to judge uses discard_checked().
	 *
	 * @param string $id The identifier.
	 * @return bool Whether the upload with this identifier is proven not to be stored.
	 */
	public function discard( string $id ): bool {
		$done = $this->discard_checked( $id, static fn (): bool => true );

		return in_array( $done['status'], array( self::DISCARDED, self::GONE, self::OTHER ), true );
	}

	/**
	 * One proven read of the row and what it is: the state, the exact bytes (never leaves this class) and the upload.
	 *
	 * @return array{state: string, raw: string|null, doc: array<string, mixed>|null}
	 *
	 * @phpstan-return array{state: string, raw: string|null, doc: Upload|null}
	 */
	private function snapshot(): array {
		$read = VerifiedReads::option( Names::OPTION_UPLOAD );

		if ( ! $read['ok'] ) {
			return array(
				'state' => self::UNAVAILABLE,
				'raw'   => null,
				'doc'   => null,
			);
		}

		if ( null === $read['value'] ) {
			return array(
				'state' => self::ABSENT,
				'raw'   => null,
				'doc'   => null,
			);
		}

		$made = self::read_document( $read['value'], $this->additional() );

		if ( null === $made['doc'] ) {
			return array(
				'state' => $made['state'],
				'raw'   => $read['value'],
				'doc'   => null,
			);
		}

		return array(
			'state' => $made['doc']['expires'] <= $this->clock->now() ? self::EXPIRED : self::CURRENT,
			'raw'   => $read['value'],
			'doc'   => $made['doc'],
		);
	}

	/**
	 * What a stored text is, and its document when it is exactly a document of this version.
	 *
	 * @param string                  $raw        The stored text.
	 * @param array<array-key, mixed> $additional The template variable names of the registered ACF mappings that the rows may use.
	 * @return array{state: string, doc: array<string, mixed>|null} NEWER, CORRUPT, or CURRENT (with the document; the time is not judged here).
	 *
	 * @phpstan-return array{state: string, doc: Upload|null}
	 */
	private static function read_document( string $raw, array $additional = array() ): array {
		$corrupt = array(
			'state' => self::CORRUPT,
			'doc'   => null,
		);

		if ( strlen( $raw ) > Capacity::UPLOAD_BYTES ) {
			return $corrupt;
		}

		$data = json_decode( $raw, true, 8 );

		if ( ! is_array( $data ) || array() === $data || array_is_list( $data ) ) {
			return $corrupt;
		}

		$version = $data['v'] ?? null;

		if ( ! is_int( $version ) || $version < 1 ) {
			return $corrupt;
		}

		// A later version is not this build's to read, to replace or to remove.
		if ( $version > self::VERSION ) {
			return array(
				'state' => self::NEWER,
				'doc'   => null,
			);
		}

		$doc = self::document_of( $data, $additional );

		if ( null === $doc ) {
			return $corrupt;
		}

		// A document of this version that carries a key this build does not know was written by another build: preserved, never read as its own.
		if ( array() !== array_diff( array_keys( $data ), array( 'v', 'id', 'ow', 'at', 'ex', 'nm', 'cl', 'ig', 'tt', 'ec', 'er', 'rw' ) ) ) {
			return array(
				'state' => self::NEWER,
				'doc'   => null,
			);
		}

		// The text has to read back as exactly itself (no other spacing, no other order, nothing the encoder would write differently).
		if ( self::encode( $data ) !== $raw ) {
			return $corrupt;
		}

		return array(
			'state' => self::CURRENT,
			'doc'   => $doc,
		);
	}

	/**
	 * The upload of a decoded document of version 1, judged key by key against the CSV format; null when anything is not exactly what the reading of a CSV file makes.
	 *
	 * @param array<array-key, mixed> $data       The decoded document.
	 * @param array<array-key, mixed> $additional The template variable names of the registered ACF mappings that the rows may use.
	 * @return array<string, mixed>|null
	 *
	 * @phpstan-return Upload|null
	 */
	private static function document_of( array $data, array $additional = array() ): ?array {
		$owner = self::whole( $data['ow'] ?? null, 1 );
		$at    = self::whole( $data['at'] ?? null, 1 );
		$ex    = self::whole( $data['ex'] ?? null, 1 );
		$total = self::whole( $data['tt'] ?? null, 0, Capacity::CSV_ROWS );
		$count = self::whole( $data['ec'] ?? null, 0, Capacity::CSV_ROWS );
		$id    = $data['id'] ?? null;
		$name  = $data['nm'] ?? null;

		if ( null === $owner || null === $at || null === $ex || null === $total || null === $count ) {
			return null;
		}

		if ( ! is_string( $id ) || 1 !== preg_match( '/^[0-9a-f]{32}$/D', $id ) || ! is_string( $name ) || strlen( $name ) > 80 || 1 !== preg_match( '/^[A-Za-z0-9._\- ]*$/D', $name ) ) {
			return null;
		}

		if ( $ex <= $at || $ex - $at > Capacity::UPLOAD_TTL ) {
			return null;
		}

		$columns = self::columns_of( $data['cl'] ?? null );

		if ( null === $columns || ( $data['ig'] ?? null ) !== array_values( array_intersect( $columns, CsvTable::INFO ) ) ) {
			return null;
		}

		$errors = self::errors_of( $data['er'] ?? null, $columns );
		$rows   = self::rows_of( $data['rw'] ?? null, $columns, $additional );

		if ( null === $errors || null === $rows ) {
			return null;
		}

		// Every record of the file is a row or a described error (CsvTable counts every refused row, and describes the first ones only).
		if ( count( $rows ) + $count !== $total || count( $errors ) !== min( $count, CsvTable::MAX_ERRORS ) ) {
			return null;
		}

		return array(
			'id'          => $id,
			'owner'       => $owner,
			'at'          => $at,
			'expires'     => $ex,
			'name'        => $name,
			'columns'     => $columns,
			'ignored'     => array_values( array_intersect( $columns, CsvTable::INFO ) ),
			'total'       => $total,
			'error_count' => $count,
			'errors'      => $errors,
			'rows'        => $rows,
		);
	}

	/**
	 * The columns of the file: a list of at most Capacity::CSV_COLUMNS different columns of the format, with the two that name the object.
	 *
	 * @param mixed $raw The decoded value.
	 * @return list<string>|null
	 */
	private static function columns_of( mixed $raw ): ?array {
		if ( ! is_array( $raw ) || ! array_is_list( $raw ) || count( $raw ) > Capacity::CSV_COLUMNS ) {
			return null;
		}

		$known = self::column_names();

		foreach ( $raw as $column ) {
			if ( ! is_string( $column ) || ! in_array( $column, $known, true ) ) {
				return null;
			}
		}

		if ( count( $raw ) !== count( array_unique( $raw ) ) || ! in_array( CsvTable::COL_TYPE, $raw, true ) || ! in_array( CsvTable::COL_ID, $raw, true ) ) {
			return null;
		}

		return $raw;
	}

	/**
	 * The described errors: at most CsvTable::MAX_ERRORS entries, each exactly a line, a fixed word of the family and a column of the file (or no column).
	 *
	 * @param mixed              $raw     The decoded value.
	 * @param array<int, string> $columns The columns of the file.
	 * @return list<array{l: int, c: string, f: string}>|null
	 *
	 * @phpstan-param list<string> $columns
	 */
	private static function errors_of( mixed $raw, array $columns ): ?array {
		if ( ! is_array( $raw ) || ( array() !== $raw && ! array_is_list( $raw ) ) || count( $raw ) > CsvTable::MAX_ERRORS ) {
			return null;
		}

		$errors = array();

		foreach ( $raw as $error ) {
			if ( ! is_array( $error ) || array_keys( $error ) !== array( 'l', 'c', 'f' ) ) {
				return null;
			}

			$line = self::whole( $error['l'], 1 );
			$code = $error['c'];
			$col  = $error['f'];

			if ( null === $line || ! is_string( $code ) || ! Code::is_known( $code ) || ! is_string( $col ) || ( '' !== $col && ! in_array( $col, $columns, true ) ) ) {
				return null;
			}

			$errors[] = array(
				'l' => $line,
				'c' => $code,
				'f' => $col,
			);
		}

		return $errors;
	}

	/**
	 * The rows: at most Capacity::CSV_ROWS, each exactly the line, the type, the object ID, the taxonomy and the fields that the reading of a CSV file makes (CsvTable::read): the
	 * fields are columns of the file and fields of the SEO document, every value is one that the field takes exactly as it is stored (FieldValues, no coercion), and no object is
	 * named twice.
	 *
	 * @param mixed                   $raw        The decoded value.
	 * @param array<int, string>      $columns    The columns of the file.
	 * @param array<array-key, mixed> $additional The template variable names of the registered ACF mappings that the rows may use.
	 * @return list<array{l: int, t: string, i: int, x: string, f: array<string, string|bool|null>}>|null
	 *
	 * @phpstan-param list<string> $columns
	 */
	private static function rows_of( mixed $raw, array $columns, array $additional = array() ): ?array {
		if ( ! is_array( $raw ) || ( array() !== $raw && ! array_is_list( $raw ) ) || count( $raw ) > Capacity::CSV_ROWS ) {
			return null;
		}

		$fields = array_values( array_intersect( $columns, MetaSchema::FIELDS ) );
		$rows   = array();
		$seen   = array();

		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) || array_keys( $row ) !== array( 'l', 't', 'i', 'x', 'f' ) ) {
				return null;
			}

			$line     = self::whole( $row['l'], 1 );
			$id       = self::whole( $row['i'], 1, 9999999999 );
			$type     = $row['t'];
			$taxonomy = $row['x'];
			$values   = $row['f'];

			if ( null === $line || null === $id || ! is_string( $type ) || ! in_array( $type, array( Item::OBJECT_POST, Item::OBJECT_TERM ), true ) || ! is_string( $taxonomy ) ) {
				return null;
			}

			if ( Item::OBJECT_TERM === $type ? 1 !== preg_match( '/^[a-z0-9_\-]{1,32}$/D', $taxonomy ) || ! in_array( CsvTable::COL_TAXONOMY, $columns, true ) : '' !== $taxonomy ) {
				return null;
			}

			if ( ! is_array( $values ) || array() === $values || array_is_list( $values ) ) {
				return null;
			}

			foreach ( $values as $field => $value ) {
				if ( ! is_string( $field ) || ! in_array( $field, $fields, true ) ) {
					return null;
				}

				$read = FieldValues::from_typed( $field, $value, $additional );

				if ( ! $read['ok'] || $read['value'] !== $value ) {
					return null;
				}
			}

			$key = $type . ':' . $taxonomy . ':' . $id;

			if ( isset( $seen[ $key ] ) ) {
				return null;
			}

			$seen[ $key ] = true;
			$rows[]       = array(
				'l' => $line,
				't' => $type,
				'i' => $id,
				'x' => $taxonomy,
				'f' => $values,
			);
		}

		return $rows;
	}

	/**
	 * Every column the format has: the identity, the information and the fields of the SEO document.
	 *
	 * @return list<string>
	 */
	private static function column_names(): array {
		return array_merge( CsvTable::IDENTITY, CsvTable::INFO, MetaSchema::FIELDS );
	}

	/**
	 * A whole number out of a decoded value: an int (never a float, a numeric text or a boolean) within bounds.
	 *
	 * @param mixed $value The value.
	 * @param int   $min   The smallest accepted.
	 * @param int   $max   The largest accepted.
	 */
	private static function whole( mixed $value, int $min, int $max = PHP_INT_MAX ): ?int {
		return is_int( $value ) && $value >= $min && $value <= $max ? $value : null;
	}

	/**
	 * The text of a document, the way this class writes it.
	 *
	 * @param array<array-key, mixed> $doc The document.
	 */
	private static function encode( array $doc ): ?string {
		$text = wp_json_encode( $doc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION, 8 );

		return is_string( $text ) ? $text : null;
	}

	/**
	 * The answer of put().
	 *
	 * @param string $status One of the status words.
	 * @param string $id     The identifier, only for STORED.
	 * @param string $state  The state that blocked the write, only for BLOCKED.
	 * @return array{status: string, id: string, state: string}
	 */
	private static function answer( string $status, string $id = '', string $state = '' ): array {
		return array(
			'status' => $status,
			'id'     => $id,
			'state'  => $state,
		);
	}

	/**
	 * The answer of discard_checked().
	 *
	 * @param string $status One of the status words.
	 * @param string $state  The state that blocked the delete, only for BLOCKED.
	 * @return array{status: string, state: string}
	 */
	private static function outcome( string $status, string $state = '' ): array {
		return array(
			'status' => $status,
			'state'  => $state,
		);
	}

	/**
	 * The name of a file reduced to plain characters (never a path).
	 *
	 * @param string $name The name as given.
	 */
	private static function plain_name( string $name ): string {
		$base  = basename( str_replace( '\\', '/', $name ) );
		$clean = preg_replace( '/[^A-Za-z0-9._\- ]+/', '', $base );

		return substr( null === $clean ? '' : $clean, 0, 80 );
	}
}
