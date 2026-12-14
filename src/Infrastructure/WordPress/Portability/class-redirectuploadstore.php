<?php
/**
 * The private, bounded, short-lived copy of the rule definitions of the last redirect CSV file that was sent in.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use Exception;
use MagneroSEO\Domain\Portability\Capacity;
use MagneroSEO\Domain\Portability\Code;
use MagneroSEO\Domain\Portability\Names;
use MagneroSEO\Domain\Portability\RuleDefinition;
use MagneroSEO\Infrastructure\Queue\Clock;
use MagneroSEO\Infrastructure\WordPress\Analysis\OptionDocuments;
use MagneroSEO\Infrastructure\WordPress\Redirects\Management;
use MagneroSEO\Infrastructure\WordPress\Redirects\RuleRows;
use MagneroSEO\Infrastructure\WordPress\Rows;

/**
 * Where a redirect rule file waits between its upload and the previews of its parts. What is kept is NOT the file: the file is read once, in memory, by RedirectCsv, and what is stored is
 * what that reading made (the canonical definition of every accepted rule with the line it came from, the columns of the header, the counts and the described rows that were left out).
 * The bytes of the file are never written anywhere, and the row is one option of the product (Names::OPTION_REDIRECT_UPLOAD), non-autoloaded, that only the code of this module reads.
 * It is a row of its own: the SEO field upload (UploadStore, Names::OPTION_UPLOAD) keeps its version 1 and its bytes, and neither class reads, replaces or removes the row of the other.
 *
 * WHAT THE STORE KNOWS ABOUT THE ROW, AND NEVER GUESSES. Every question is asked with the proven read of this module (VerifiedReads::option). The answer is one of seven states (inspect()):
 *
 *  - ABSENT: the database PROVED that there is no row. Only this is "nothing is waiting".
 *  - CURRENT / EXPIRED: a document that is exactly a document of this version (every key, every line, every error, every rule judged again below) of THIS site, not yet / no longer within its time.
 *  - FOREIGN: a document that is exactly a valid document of this version but names another blog ID or another home address hash than this store was made for (a database copied to another site):
 *    it is not this site's upload, none of its details are given, and it is never replaced or removed here.
 *  - NEWER: a document that this build must not read or touch: a version later than this one, or this version with a key this build does not know.
 *  - CORRUPT: a text that is no document of this version (not JSON, deeper than allowed, a key missing or out of order, a value of another kind, a line, count, column, error word or rule that the
 *    reading of a redirect file would never have made, counts that do not add up, a text that does not read back as exactly itself).
 *  - UNAVAILABLE: the database could not be asked provably, the text is larger than the read allows (VerifiedReads answers "not proven" for it without saying why, so the two are ONE state), or this
 *    store was made with an identity that cannot name a site (no blog ID, a hash that is not 12 lower case hex digits): nothing is read, nothing is written.
 *
 * A read never writes and never deletes anything, not even an expired document.
 *
 * THE RULES OF THE ROW.
 *  - ONE file at a time, and a CURRENT upload belongs to its owner: put() never replaces a current upload of this site that somebody else owns (it answers OTHER, with no identifier, no owner and no
 *    detail). The store has no administrator bypass: a caller that is allowed to drop another person's upload does it explicitly with discard_checked() (its owner callback decides), and uploads afterwards;
 *    that flow belongs to the service. This differs on purpose from UploadStore (SEO field upload), whose policy is unchanged. Both callbacks are required everywhere.
 *  - put() changes only a row that is PROVED absent, a CURRENT upload of this site of the same owner, or an EXPIRED valid upload of this site (whoever owned it, after the entitlement). A newer, foreign,
 *    corrupt or unavailable row is kept exactly as it is and put() says which. The owner decision is made on the SAME snapshot whose bytes the write is conditioned on, before the entitlement and
 *    before the write, on every fresh attempt. The write is a compare-and-swap on the exact bytes that were read (a pure callback inside OptionDocuments::update, one try; the retry is a fresh proven read and a fresh decision,
 *    at most TRIES in all), the entitlement is asked again right before every write (never inside the callback), and an identifier is returned only after a proven read-back shows exactly these bytes.
 *  - discard_checked() deletes only the upload with the requested identifier, judged on the SAME snapshot whose exact bytes the delete is conditioned on (Rows::delete_option), after the owner callback
 *    and the entitlement callback, and reads the result back. There is no discard without both callbacks.
 *  - BOUNDED: at most Capacity::UPLOAD_BYTES bytes of document (larger is refused, never cut), Capacity::CSV_ROWS records, RedirectCsv::MAX_ERRORS described errors, Capacity::UPLOAD_TTL seconds of life.
 *    Nothing runs on a schedule: an expired document stays until a new upload replaces it, an authorised discard of its identifier removes it, or the data deletion of the product removes it (Names::options()
 *    is the only list of the stored names, and the data register takes it from there).
 *
 * Honest limits. No statement here is a lock and the option name is the only unique key. A replace or a delete is one conditional statement, not a transaction with the read: what is claimed is the
 * read-back. A clock that jumps backwards lengthens the life of a stored document by the jump, and a callback that throws leaves the row as it was (nothing was written before it ran). A corrupt,
 * newer, foreign or unavailable row cannot be removed by this class at all.
 *
 * Stored form (version 1, every key required, in this order): v version, id, ow owner, at time stored, ex expiry, bl blog ID, sh home address hash (12 hex digits), nm a plain name of the file (never a
 * path), cl the header columns, tt the number of data records, ec the number of records left out, er the first of them (line, column, code), rw the accepted rules (line, definition).
 *
 * @phpstan-type Definition array{match_type: string, source: string, query: string, query_mode: string, ignore_case: bool, target: string, status: int, enabled: bool, starts_at: string|null, ends_at: string|null}
 * @phpstan-type Upload array{id: string, owner: int, at: int, expires: int, blog: int, site: string, name: string, columns: list<string>, total: int, error_count: int, errors: list<array{line: int, column: string, code: string}>, rows: list<array{line: int, definition: Definition}>}
 */
final class RedirectUploadStore {

	public const VERSION = 1;

	/**
	 * What the row is (inspect()).
	 */
	public const ABSENT      = 'absent';
	public const CURRENT     = 'current';
	public const EXPIRED     = 'expired';
	public const FOREIGN     = 'foreign';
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
	 * The deepest JSON the document has (the document, the list of rules, one rule record, its definition).
	 */
	private const DEPTH = 5;

	/**
	 * The most bytes of the plain name of the file.
	 */
	private const NAME_BYTES = 80;

	/**
	 * The keys of the document, in the order it is written.
	 */
	private const KEYS = array( 'v', 'id', 'ow', 'at', 'ex', 'bl', 'sh', 'nm', 'cl', 'tt', 'ec', 'er', 'rw' );

	/**
	 * The words a described row may carry, with the columns each may name: the codes RedirectCsv writes (Code::INVALID_VALUE for a width, Code::TOO_LONG for a cell) and the codes of the two parsers
	 * it calls (RuleRows::fields() and Management::parse()). An empty text means "no column" (the row or the rule as a whole); null means any column of the header.
	 */
	private const ERROR_COLUMNS = array(
		Code::INVALID_VALUE  => array( '' ),
		Code::TOO_LONG       => null,
		'unknown_column'     => array( '' ),
		'unknown_key'        => array( '' ),
		'required'           => array( 'source', 'status' ),
		'invalid_type'       => null,
		'invalid_status'     => array( 'status' ),
		'invalid_match_type' => array( 'match_type' ),
		'invalid_query_mode' => array( 'query_mode' ),
		'invalid_rule'       => array( '' ),
		'invalid_schedule'   => array( '' ),
		'self_redirect'      => array( 'target' ),
	);

	/**
	 * Creates the store of one site.
	 *
	 * @param OptionDocuments $options Option documents (the compare-and-swap write of put()).
	 * @param Clock           $clock   The clock.
	 * @param int             $blog    The ID of the site this store serves (1 or more).
	 * @param string          $site    The short hash of the home address of that site (12 lower case hex digits, Engine::site_hash()).
	 */
	public function __construct(
		private readonly OptionDocuments $options,
		private readonly Clock $clock,
		private readonly int $blog,
		private readonly string $site,
	) {
	}

	/**
	 * Stores what RedirectCsv::read() made of a file, replacing the upload that waits when it is this owner's current one or an expired one of this site, or taking the place of a row that is proved
	 * to be absent. A current upload of another owner is never replaced (OTHER).
	 *
	 * @param int                  $owner    The user who sent the file (1 or more).
	 * @param string               $name     The name of the file as the browser gave it (only plain characters are kept, at most 80).
	 * @param array<string, mixed> $table    What RedirectCsv::read() answered, with "ok" true: it is stored exactly or not at all.
	 * @param callable             $entitled Answers whether the caller still holds the entitlement to upload; asked again right before every write (never inside the callback of the compare-and-swap).
	 * @return array{status: string, id: string, state: string} "status": STORED (with the identifier: these exact bytes were read back), TOO_BIG, BLOCKED (the row that waits is NEWER, FOREIGN or CORRUPT,
	 *                                                          named in "state", and is kept as it is), OTHER (a current upload of another owner waits: kept, nothing of it is said), UNAVAILABLE, DENIED (the entitlement is gone), CONFLICT (the row was changed or replaced by
	 *                                                          somebody else, and nothing of this write is claimed), UNCONFIRMED (the write may have happened and could not be read back) or FAILED
	 *                                                          (the table is not one this store keeps, or no identifier could be made). The identifier is empty unless the status is STORED.
	 */
	public function put( int $owner, string $name, array $table, callable $entitled ): array {
		if ( ! $this->usable() || $owner < 1 || true !== ( $table['ok'] ?? null ) ) {
			return self::answer( self::FAILED );
		}

		try {
			$id = bin2hex( random_bytes( 16 ) );
		} catch ( Exception ) {
			return self::answer( self::FAILED );
		}

		$now = $this->clock->now();
		$doc = array(
			'v'  => self::VERSION,
			'id' => $id,
			'ow' => $owner,
			'at' => $now,
			'ex' => $now + Capacity::UPLOAD_TTL,
			'bl' => $this->blog,
			'sh' => $this->site,
			'nm' => self::plain_name( $name ),
			'cl' => $table['columns'] ?? null,
			'tt' => $table['total'] ?? null,
			'ec' => $table['error_count'] ?? null,
			'er' => self::error_records( $table['errors'] ?? null ),
			'rw' => self::rule_records( $table['rows'] ?? null ),
		);

		$text = self::encode( $doc );

		if ( null === $text ) {
			return self::answer( self::FAILED );
		}

		if ( strlen( $text ) > Capacity::UPLOAD_BYTES ) {
			return self::answer( self::TOO_BIG );
		}

		// What this class writes it can always read back: a document that its own reader would refuse, or that the encoder changed on the way (it repairs invalid text), is never stored.
		if ( null === self::read_document( $text )['doc'] || json_decode( $text, true, self::DEPTH ) !== $doc ) {
			return self::answer( self::FAILED );
		}

		for ( $try = 0; $try < self::TRIES; ++$try ) {
			$snapshot = $this->snapshot();

			if ( self::UNAVAILABLE === $snapshot['state'] ) {
				return self::answer( self::UNAVAILABLE );
			}

			// A newer document, one of another site and one that is damaged are kept exactly as they are.
			if ( in_array( $snapshot['state'], array( self::NEWER, self::FOREIGN, self::CORRUPT ), true ) ) {
				return self::answer( self::BLOCKED, '', $snapshot['state'] );
			}

			// A current upload of somebody else is theirs: decided on this snapshot (the one the write is conditioned on), before the entitlement and the write, on every attempt.
			if ( self::CURRENT === $snapshot['state'] && null !== $snapshot['doc'] && $snapshot['doc']['owner'] !== $owner ) {
				return self::answer( self::OTHER );
			}

			// The entitlement is asked again right before the write, after the read (which runs the hooks of other plugins).
			if ( true !== $entitled() ) {
				return self::answer( self::DENIED );
			}

			$expected = $snapshot['raw'];
			$status   = $this->options->update(
				Names::OPTION_REDIRECT_UPLOAD,
				static fn ( ?string $current ): string|false => $current === $expected ? $text : false,
				1
			);

			if ( OptionDocuments::APPLIED !== $status ) {
				// The row is not what was read (changed meanwhile) or the statement did not replace it: read again, decide again.
				continue;
			}

			$read = VerifiedReads::option( Names::OPTION_REDIRECT_UPLOAD );

			if ( ! $read['ok'] ) {
				return self::answer( self::UNCONFIRMED );
			}

			// Exactly these bytes are stored: this upload is. Anything else (removed, replaced by somebody else's upload) is not claimed.
			return $text === $read['value'] ? self::answer( self::STORED, $id ) : self::answer( self::CONFLICT );
		}

		return self::answer( self::CONFLICT );
	}

	/**
	 * What the row is, and the upload it holds when it is a valid document of this version of this site. A read: it writes nothing and drops nothing.
	 *
	 * @return array{state: string, doc: array<string, mixed>|null} The state is one of ABSENT, CURRENT, EXPIRED, FOREIGN, NEWER, CORRUPT, UNAVAILABLE; the upload is given for CURRENT and EXPIRED only.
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
	 * Drops the upload with this identifier when the caller may discard it.
	 *
	 * The decision and the delete are made on ONE snapshot: the upload with this identifier is the document that was read; the caller is judged on its owner ($owned) and on its entitlement
	 * ($entitled); the delete is conditioned on the exact bytes that were read, so an upload that replaced it meanwhile survives; and the result is read back.
	 *
	 * @param string   $id       The identifier.
	 * @param callable $owned    Answers, for the owner of the upload that was read, whether the caller may discard it (the owner, or an administrator rule of the service).
	 * @param callable $entitled Answers whether the caller still holds the entitlement; asked again right before the delete.
	 * @return array{status: string, state: string} "status": DISCARDED (this upload's bytes were deleted and are proven gone), GONE (nothing of this upload is stored: the row is proven absent, or no
	 *                                              longer holds the bytes that were read, and nothing was erased by this call), OTHER (a valid upload with another identifier waits: not this upload,
	 *                                              nothing of it is said), DENIED (this upload, not the caller's to discard), BLOCKED (the row is NEWER, FOREIGN or CORRUPT, named in "state", and is
	 *                                              kept), UNAVAILABLE (the row could not be read provably), UNCONFIRMED (the delete was made and the read-back is not proven) or FAILED (the delete did
	 *                                              not take the row).
	 */
	public function discard_checked( string $id, callable $owned, callable $entitled ): array {
		$snapshot = $this->snapshot();

		if ( self::UNAVAILABLE === $snapshot['state'] ) {
			return self::outcome( self::UNAVAILABLE );
		}

		if ( self::ABSENT === $snapshot['state'] ) {
			return self::outcome( self::GONE );
		}

		if ( in_array( $snapshot['state'], array( self::NEWER, self::FOREIGN, self::CORRUPT ), true ) ) {
			return self::outcome( self::BLOCKED, $snapshot['state'] );
		}

		$doc = $snapshot['doc'];
		$raw = $snapshot['raw'];

		// A valid upload with another identifier is not this one: nothing of it is deleted and nothing of it (not its owner) is said.
		if ( null === $doc || null === $raw || ! hash_equals( $doc['id'], $id ) ) {
			return self::outcome( self::OTHER );
		}

		if ( true !== $owned( $doc['owner'] ) || true !== $entitled() ) {
			return self::outcome( self::DENIED );
		}

		$deleted = Rows::delete_option( Names::OPTION_REDIRECT_UPLOAD, $raw );
		$read    = VerifiedReads::option( Names::OPTION_REDIRECT_UPLOAD );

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
	 * Whether this store was made with an identity that names a site.
	 */
	private function usable(): bool {
		return $this->blog >= 1 && 1 === preg_match( '/^[0-9a-f]{12}$/D', $this->site );
	}

	/**
	 * One proven read of the row and what it is: the state, the exact bytes (never leave this class) and the upload.
	 *
	 * @return array{state: string, raw: string|null, doc: array<string, mixed>|null}
	 *
	 * @phpstan-return array{state: string, raw: string|null, doc: Upload|null}
	 */
	private function snapshot(): array {
		if ( ! $this->usable() ) {
			return array(
				'state' => self::UNAVAILABLE,
				'raw'   => null,
				'doc'   => null,
			);
		}

		$read = VerifiedReads::option( Names::OPTION_REDIRECT_UPLOAD );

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

		$made = self::read_document( $read['value'] );

		if ( null === $made['doc'] ) {
			return array(
				'state' => $made['state'],
				'raw'   => $read['value'],
				'doc'   => null,
			);
		}

		// A valid document of another site is kept and told as foreign: its rules are not this site's and none of them is given.
		if ( $made['doc']['blog'] !== $this->blog || $made['doc']['site'] !== $this->site ) {
			return array(
				'state' => self::FOREIGN,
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
	 * What a stored text is, and its document when it is exactly a document of this version (of any site: the identity is judged by the caller).
	 *
	 * @param string $raw The stored text.
	 * @return array{state: string, doc: array<string, mixed>|null} NEWER, CORRUPT, or CURRENT (with the document; the time and the site are not judged here).
	 *
	 * @phpstan-return array{state: string, doc: Upload|null}
	 */
	private static function read_document( string $raw ): array {
		$corrupt = array(
			'state' => self::CORRUPT,
			'doc'   => null,
		);

		if ( strlen( $raw ) > Capacity::UPLOAD_BYTES ) {
			return $corrupt;
		}

		$data = json_decode( $raw, true, self::DEPTH );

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

		$doc = self::document_of( $data );

		if ( null === $doc ) {
			return $corrupt;
		}

		// A document of this version that carries a key this build does not know was written by another build: preserved, never read as its own.
		if ( array() !== array_diff( array_keys( $data ), self::KEYS ) ) {
			return array(
				'state' => self::NEWER,
				'doc'   => null,
			);
		}

		// The text has to read back as exactly itself (the keys in order, no other spacing, nothing the encoder would write differently).
		if ( array_keys( $data ) !== self::KEYS || self::encode( $data ) !== $raw ) {
			return $corrupt;
		}

		return array(
			'state' => self::CURRENT,
			'doc'   => $doc,
		);
	}

	/**
	 * The upload of a decoded document of version 1, judged key by key against what the reading of a redirect file makes; null when anything is not exactly that.
	 *
	 * @param array<array-key, mixed> $data The decoded document.
	 * @return array<string, mixed>|null
	 *
	 * @phpstan-return Upload|null
	 */
	private static function document_of( array $data ): ?array {
		$owner = self::whole( $data['ow'] ?? null, 1 );
		$at    = self::whole( $data['at'] ?? null, 1 );
		$ex    = self::whole( $data['ex'] ?? null, 1 );
		$blog  = self::whole( $data['bl'] ?? null, 1 );
		$total = self::whole( $data['tt'] ?? null, 1, Capacity::CSV_ROWS );
		$count = self::whole( $data['ec'] ?? null, 0, Capacity::CSV_ROWS );
		$id    = $data['id'] ?? null;
		$site  = $data['sh'] ?? null;
		$name  = $data['nm'] ?? null;

		if ( null === $owner || null === $at || null === $ex || null === $blog || null === $total || null === $count ) {
			return null;
		}

		if ( ! is_string( $id ) || 1 !== preg_match( '/^[0-9a-f]{32}$/D', $id ) || ! is_string( $site ) || 1 !== preg_match( '/^[0-9a-f]{12}$/D', $site ) ) {
			return null;
		}

		if ( ! is_string( $name ) || strlen( $name ) > self::NAME_BYTES || 1 !== preg_match( '/^[A-Za-z0-9._\- ]*$/D', $name ) ) {
			return null;
		}

		if ( $ex <= $at || $ex - $at > Capacity::UPLOAD_TTL ) {
			return null;
		}

		$columns = self::columns_of( $data['cl'] ?? null );

		if ( null === $columns ) {
			return null;
		}

		$errors = self::errors_of( $data['er'] ?? null, $columns );
		$rows   = self::rows_of( $data['rw'] ?? null );

		if ( null === $errors || null === $rows ) {
			return null;
		}

		// Every record of the file is a rule or a described row (RedirectCsv counts every row it leaves out and describes the first ones only).
		if ( count( $rows ) + $count !== $total || count( $errors ) !== min( $count, RedirectCsv::MAX_ERRORS ) || ! self::lines_are_sound( $rows, $errors ) ) {
			return null;
		}

		return array(
			'id'          => $id,
			'owner'       => $owner,
			'at'          => $at,
			'expires'     => $ex,
			'blog'        => $blog,
			'site'        => $site,
			'name'        => $name,
			'columns'     => $columns,
			'total'       => $total,
			'error_count' => $count,
			'errors'      => $errors,
			'rows'        => $rows,
		);
	}

	/**
	 * The columns of the header: a list of different columns of a rule (RuleRows::COLUMNS) that has the two without which a file is not read.
	 *
	 * @param mixed $raw The decoded value.
	 * @return list<string>|null
	 */
	private static function columns_of( mixed $raw ): ?array {
		if ( ! is_array( $raw ) || ! array_is_list( $raw ) || count( $raw ) > count( RuleRows::COLUMNS ) ) {
			return null;
		}

		foreach ( $raw as $column ) {
			if ( ! is_string( $column ) || ! in_array( $column, RuleRows::COLUMNS, true ) ) {
				return null;
			}
		}

		if ( count( $raw ) !== count( array_unique( $raw ) ) || ! in_array( 'source', $raw, true ) || ! in_array( 'status', $raw, true ) ) {
			return null;
		}

		return $raw;
	}

	/**
	 * The described rows: at most RedirectCsv::MAX_ERRORS entries in the order of the file, each exactly a line, a column of the header (or none) and a code word that may name that column.
	 *
	 * @param mixed              $raw     The decoded value.
	 * @param array<int, string> $columns The columns of the header.
	 * @return list<array{line: int, column: string, code: string}>|null
	 *
	 * @phpstan-param list<string> $columns
	 */
	private static function errors_of( mixed $raw, array $columns ): ?array {
		if ( ! is_array( $raw ) || ( array() !== $raw && ! array_is_list( $raw ) ) || count( $raw ) > RedirectCsv::MAX_ERRORS ) {
			return null;
		}

		$errors   = array();
		$previous = 1;

		foreach ( $raw as $error ) {
			if ( ! is_array( $error ) || array_keys( $error ) !== array( 'line', 'column', 'code' ) ) {
				return null;
			}

			$line   = self::whole( $error['line'], $previous + 1, Capacity::CSV_BYTES + 1 );
			$column = $error['column'];
			$code   = $error['code'];

			if ( null === $line || ! is_string( $column ) || ! is_string( $code ) || ! array_key_exists( $code, self::ERROR_COLUMNS ) ) {
				return null;
			}

			$named = self::ERROR_COLUMNS[ $code ];

			// The column is one of the header (or none), and one that this word may name (a word that names a cell needs a column; a word about the row or the rule as a whole has none).
			if ( '' !== $column && ! in_array( $column, $columns, true ) ) {
				return null;
			}

			if ( null === $named ? '' === $column : ! in_array( $column, $named, true ) ) {
				return null;
			}

			$previous = $line;
			$errors[] = array(
				'line'   => $line,
				'column' => $column,
				'code'   => $code,
			);
		}

		return $errors;
	}

	/**
	 * The accepted rules: at most Capacity::CSV_ROWS, in the order of the file, each exactly a line and a definition that the parser of every other transport accepts and writes back unchanged.
	 *
	 * @param mixed $raw The decoded value.
	 * @return list<array{line: int, definition: Definition}>|null
	 */
	private static function rows_of( mixed $raw ): ?array {
		if ( ! is_array( $raw ) || ( array() !== $raw && ! array_is_list( $raw ) ) || count( $raw ) > Capacity::CSV_ROWS ) {
			return null;
		}

		$rows     = array();
		$previous = 1;

		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) || array_keys( $row ) !== array( 'line', 'definition' ) ) {
				return null;
			}

			$line       = self::whole( $row['line'], $previous + 1, Capacity::CSV_BYTES + 1 );
			$definition = self::definition_of( $row['definition'] );

			if ( null === $line || null === $definition ) {
				return null;
			}

			$previous = $line;
			$rows[]   = array(
				'line'       => $line,
				'definition' => $definition,
			);
		}

		return $rows;
	}

	/**
	 * The definition of a rule when it is canonical: the ten fields in order, no cell over Capacity::CSV_CELL, and exactly what Management::parse() and RuleDefinition::of() make of it again.
	 *
	 * @param mixed $value The decoded value.
	 * @return Definition|null
	 */
	private static function definition_of( mixed $value ): ?array {
		if ( ! is_array( $value ) || array_keys( $value ) !== RuleDefinition::FIELDS ) {
			return null;
		}

		foreach ( array( 'source', 'target', 'query' ) as $text ) {
			if ( ! is_string( $value[ $text ] ) || strlen( $value[ $text ] ) > Capacity::CSV_CELL ) {
				return null;
			}
		}

		$parsed = Management::parse( $value );

		if ( null === $parsed['rule'] || null === $parsed['schedule'] || array() !== $parsed['issues'] ) {
			return null;
		}

		$definition = RuleDefinition::of( $parsed['rule'], $parsed['schedule'] );

		return $definition === $value ? $definition : null;
	}

	/**
	 * Whether the lines of the rules and of the described rows can be the lines of the records of one file: after the header (line 1) every record starts on its own line, later than the one
	 * before, so no line is named twice and the n-th known record starts on line n + 1 or later.
	 *
	 * @param array<int, array<string, mixed>> $rows   The rules.
	 * @param array<int, array<string, mixed>> $errors The described rows.
	 *
	 * @phpstan-param list<array{line: int, definition: Definition}>       $rows
	 * @phpstan-param list<array{line: int, column: string, code: string}> $errors
	 */
	private static function lines_are_sound( array $rows, array $errors ): bool {
		$lines = array();

		foreach ( $rows as $row ) {
			$lines[] = $row['line'];
		}

		foreach ( $errors as $error ) {
			$lines[] = $error['line'];
		}

		sort( $lines, SORT_NUMERIC );

		if ( count( $lines ) !== count( array_unique( $lines ) ) ) {
			return false;
		}

		foreach ( $lines as $index => $line ) {
			if ( $line < $index + 2 ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The records of the described rows of a table, in the form the document keeps; a value that is not a list of exactly those three keys is passed on as it is and refused by the reader.
	 *
	 * @param mixed $errors What RedirectCsv::read() answered under "errors".
	 */
	private static function error_records( mixed $errors ): mixed {
		if ( ! is_array( $errors ) || ! array_is_list( $errors ) ) {
			return $errors;
		}

		$records = array();

		foreach ( $errors as $error ) {
			$records[] = is_array( $error ) && array_keys( $error ) === array( 'line', 'column', 'code' ) ? $error : null;
		}

		return $records;
	}

	/**
	 * The records of the accepted rules of a table, in the form the document keeps; a value that is not a list of exactly those two keys is passed on as it is and refused by the reader.
	 *
	 * @param mixed $rows What RedirectCsv::read() answered under "rows".
	 */
	private static function rule_records( mixed $rows ): mixed {
		if ( ! is_array( $rows ) || ! array_is_list( $rows ) ) {
			return $rows;
		}

		$records = array();

		foreach ( $rows as $row ) {
			$records[] = is_array( $row ) && array_keys( $row ) === array( 'line', 'definition' ) ? $row : null;
		}

		return $records;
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
		$text = wp_json_encode( $doc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION, self::DEPTH );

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

		return substr( null === $clean ? '' : $clean, 0, self::NAME_BYTES );
	}
}
