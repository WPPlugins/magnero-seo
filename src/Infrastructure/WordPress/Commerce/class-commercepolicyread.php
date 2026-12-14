<?php
/**
 * The commerce policy of a site as one positively observed read: the schema switch, the commerce preferences and a revision of the exact rows.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Commerce;

use MagneroSEO\Domain\Commerce\CommercePrefs;
use MagneroSEO\Domain\Connections\Documents;
use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Domain\Portability\Capacity;
use MagneroSEO\Domain\Settings;
use MagneroSEO\Domain\Versioning;
use MagneroSEO\Infrastructure\WordPress\Access\AuthorityContext;
use MagneroSEO\Infrastructure\WordPress\Connections\OptionDocuments;
use MagneroSEO\Infrastructure\WordPress\Local\JsonOption;
use MagneroSEO\Infrastructure\WordPress\Portability\SafeData;
use Throwable;

/**
 * Reads, and only reads, the two rows that decide whether a commerce change may be told to a search engine: the settings row (the schema switch) and the commerce preferences row. Both are read through a Documents
 * port, fresh and bounded, so that a failed, dropped or replaced query, an oversized value or a row of an SQL NULL can never be taken for a stored "off". The public repositories (SettingsRepository, CommercePrefsStore)
 * collapse those cases into "nothing stored" and are not used here.
 *
 * What read() answers: exactly {schema_enabled: bool, prefs: CommercePrefs, revision: string}, or null. Null is the one answer for everything that is not positively known: another site than the captured one, a busy
 * or re-entered call, a port that failed, answered with another shape, said UNAVAILABLE, an unknown status or an inconsistent pair of document and bytes, a settings row that cannot be decoded as plain data or is blocked
 * (a newer version, an unknown field, an invalid typed field, a damaged document), a preferences row that is not the canonical document of this version, and anything that throws. Nothing of a failure (no row text,
 * no exception, no status) is returned, logged or kept. A default is answered only in two cases: the storage said, positively, that there is no row (ABSENT with neither document nor bytes), or the settings row was
 * positively observed and Versioning explicitly treats its content as empty (an empty text, a serialized false or null), which reads as the settings defaults with the revision of the actual bytes. Never for an unknown.
 *
 * The settings row. The port is used for the bounded, positively observed bytes only, not as a model of the settings: the settings are stored as a serialized value (maybe_serialize), which is not a canonical JSON
 * document, so the port reports an ordinary row as INVALID WITH its bytes. That is accepted here, together with PRESENT (an array document and bytes), and only when the bytes are a string within Capacity::SOURCE_OPTION_BYTES.
The bytes are interpreted again by JsonOption::interpret() and must give the same status and the identical document the port handed in, before any decoding: a PRESENT reply with
 * serialized bytes, or an INVALID reply whose bytes are a canonical document, contradicts itself and is null. INVALID with no bytes is an SQL NULL (or bytes that cannot be proven): it exists, it is unknown, and the answer is null, never the defaults. The bytes are decoded by SafeData::stored() (no class allowed, ok must be
 * literally true), judged by Versioning::settings( value, true ) (a blocked decision is null, no migration is made, so a legacy row that converts without loss is read and left as it is) and read by Settings::from_stored()
 * exactly as SettingsRepository::fresh() does. A row whose value Versioning treats as no content (an empty text, a serialized false or null) reads as the defaults, as the repository reads it, and keeps its own revision.
 *
 * The preferences row. ABSENT (no document, no bytes) is CommercePrefs::defaults(). PRESENT needs an array document and bytes within PREFS_MAX_BYTES; the bytes are interpreted once more by JsonOption::interpret() and must
 * give PRESENT and the very same document the port handed in (a stand-in that disagrees with itself is no one's answer), then CommercePrefs::inspect() must say CURRENT and CommercePrefs::from_stored() must give the
 * preferences. INVALID, UNAVAILABLE, any other status, a missing or foreign field and a payload that is not canonical is null. The preferences are never decoded by the settings decoder.
 *
 * The revision. SHA-256 of a fixed domain line and, for the settings row and then the preferences row, a fixed tag, the marker A (no row) or R (a row), and for a row its byte length in decimal, a colon and the exact
 * bytes. A row with no text (no row) and a row holding the empty string therefore differ, and no two different pairs of rows can give the same text to hash. It is a fingerprint of what was observed, not a token of
 * authority and not a secret; it holds and reveals no row content. The two rows are two reads: the answer claims no atomicity of the pair and no stability after it returns. A consumer that acts on the answer later
 * reads again and compares the revision, and fences its own work by the same origin.
 *
 * The origin and the order. The object keeps its own clone of an AuthorityContext and builds nothing else from the environment. The whole origin is proven with holds() before and after each port call and once more
 * before the answer is made. A latch is set before the first call that leaves this class (including the origin); a read() that arrives while another runs (from the port or an origin callback, on this instance) is
 * answered null and poisons the running call for good, which looks at the poison again after every outside call and answers null. The latch and the poison are cleared in finally, for the next independent call. The
 * second port is not asked after the first one gave anything but a usable answer. There is no cached reader, no write, no delete, no default storage, and no digest, tracker, graph or outbox is wired here.
 *
 * Known limits, as everywhere around the context: a switch away and back that happens invisibly inside one outside call, a port or a database object that lies consistently, and the two reads not being atomic are
 * not seen here.
 *
 * @phpstan-type Observed array{status: string, document: array<array-key, mixed>|null, raw: string|null}
 */
final class CommercePolicyRead {

	/**
	 * The most bytes of the preferences row this reader takes (the canonical document is a few hundred).
	 */
	public const PREFS_MAX_BYTES = 65536;

	/**
	 * The domain line that opens the revision text.
	 */
	private const REVISION_DOMAIN = "magneroseo-commerce-policy-read:v1\n";

	/**
	 * The storage of the settings row.
	 *
	 * @var Documents
	 */
	private Documents $settings;

	/**
	 * The storage of the preferences row.
	 *
	 * @var Documents
	 */
	private Documents $prefs;

	/**
	 * This object's own copy of the origin that every outside call is proven against.
	 *
	 * @var AuthorityContext
	 */
	private AuthorityContext $origin;

	/**
	 * Whether a read is running on this instance.
	 *
	 * @var bool
	 */
	private bool $busy = false;

	/**
	 * Whether a read arrived while the running one was outside of this class. Sticky until the running call ends.
	 *
	 * @var bool
	 */
	private bool $poisoned = false;

	/**
	 * Creates the reader. Observes no environment and calls neither port.
	 *
	 * @param Documents        $settings The storage of the settings row; it must work in the same origin.
	 * @param Documents        $prefs    The storage of the preferences row; it must work in the same origin.
	 * @param AuthorityContext $origin   The origin of every read (a clone is kept).
	 */
	public function __construct( Documents $settings, Documents $prefs, AuthorityContext $origin ) {
		$this->settings = $settings;
		$this->prefs    = $prefs;
		$this->origin   = clone $origin;
	}

	/**
	 * The reader of the rows of a site. Captures the environment and nothing else: the supplied context as it is (a bound or a closed one is cloned), or the pinned authority of the site that is current now. No row is
	 * read, nothing is written, and the two storages work on clones of the frame of that very context.
	 *
	 * @param AuthorityContext|null $origin The origin, or null to pin the current site.
	 */
	public static function for_site( ?AuthorityContext $origin = null ): self {
		$context = clone ( $origin ?? AuthorityContext::pinned() );

		return new self(
			new OptionDocuments( OwnedData::OPTION_SETTINGS, false, Capacity::SOURCE_OPTION_BYTES, $context->option_frame() ),
			new OptionDocuments( OwnedData::OPTION_COMMERCE_PREFS, false, self::PREFS_MAX_BYTES, $context->option_frame() ),
			$context
		);
	}

	/**
	 * The policy as it was observed now, or null when any part of it is not positively known (see the class comment).
	 *
	 * @return array{schema_enabled: bool, prefs: CommercePrefs, revision: string}|null
	 */
	public function read(): ?array {
		if ( $this->busy ) {
			$this->poisoned = true;

			return null;
		}

		$this->busy     = true;
		$this->poisoned = false;

		try {
			return $this->observe();
		} catch ( Throwable ) {
			return null;
		} finally {
			$this->busy     = false;
			$this->poisoned = false;
		}
	}

	/**
	 * The two reads in order, each fenced by the origin. The latch is already set.
	 *
	 * @return array{schema_enabled: bool, prefs: CommercePrefs, revision: string}|null
	 *
	 * @phpstan-impure
	 */
	private function observe(): ?array {
		if ( ! $this->holds() ) {
			return null;
		}

		$settings_read = $this->settings->fresh();

		if ( ! $this->holds() ) {
			return null;
		}

		$settings_seen = self::observed( $settings_read, Capacity::SOURCE_OPTION_BYTES );
		$model         = null === $settings_seen ? null : self::settings_model( $settings_seen );

		// The second port is asked only after the first one gave a usable answer.
		if ( null === $settings_seen || null === $model ) {
			return null;
		}

		if ( ! $this->holds() ) {
			return null;
		}

		$prefs_read = $this->prefs->fresh();

		if ( ! $this->holds() ) {
			return null;
		}

		$prefs_seen = self::observed( $prefs_read, self::PREFS_MAX_BYTES );
		$prefs      = null === $prefs_seen ? null : self::prefs_model( $prefs_seen );

		if ( null === $prefs_seen || null === $prefs || ! $this->holds() ) {
			return null;
		}

		return array(
			'schema_enabled' => $model->schema_enabled(),
			'prefs'          => $prefs,
			'revision'       => self::revision( $settings_seen['raw'], $prefs_seen['raw'] ),
		);
	}

	/**
	 * Whether the whole cloned origin holds now and no read arrived meanwhile. Any Throwable is "no".
	 *
	 * @phpstan-impure
	 */
	private function holds(): bool {
		if ( $this->poisoned ) {
			return false;
		}

		try {
			return $this->origin_holds_unpoisoned();
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Whether the origin holds and no read arrived while it was asked. The flag is set by a re-entering call during the outside call, so it is read only after that call returned.
	 *
	 * @phpstan-impure
	 */
	private function origin_holds_unpoisoned(): bool {
		return $this->origin->holds() && ! $this->poisoned;
	}

	/**
	 * The answer of a port when it has exactly the shape of the contract: an array of three keys status, document and raw (in any order), a text status, a document that is an array or null, bytes that are a text within
	 * the bound or null. Nothing is indexed before that is proven; null for anything else.
	 *
	 * @param mixed $read  What the port answered.
	 * @param int   $bound The most bytes of a stored value this reader takes.
	 * @return array{status: string, document: array<array-key, mixed>|null, raw: string|null}|null
	 */
	private static function observed( mixed $read, int $bound ): ?array {
		if ( ! is_array( $read ) || 3 !== count( $read ) || ! array_key_exists( 'status', $read ) || ! array_key_exists( 'document', $read ) || ! array_key_exists( 'raw', $read ) ) {
			return null;
		}

		$status   = $read['status'];
		$document = $read['document'];
		$raw      = $read['raw'];

		if ( ! is_string( $status ) || ( null !== $document && ! is_array( $document ) ) || ( null !== $raw && ( ! is_string( $raw ) || strlen( $raw ) > $bound ) ) ) {
			return null;
		}

		return array(
			'status'   => $status,
			'document' => $document,
			'raw'      => $raw,
		);
	}

	/**
	 * The settings a settings row says, null when it does not say them positively.
	 *
	 * @param array{status: string, document: array<array-key, mixed>|null, raw: string|null} $seen What the port observed.
	 */
	private static function settings_model( array $seen ): ?Settings {
		// Positive absence: no row at all.
		if ( Documents::ABSENT === $seen['status'] ) {
			return null === $seen['document'] && null === $seen['raw'] ? Settings::from_stored( null ) : null;
		}

		// A present canonical document (an array and its bytes) or a row of other bytes (no document, its bytes). Bytes are needed in both: an SQL NULL is unknown, never the defaults.
		$known = ( Documents::PRESENT === $seen['status'] && is_array( $seen['document'] ) ) || ( Documents::INVALID === $seen['status'] && null === $seen['document'] );

		if ( ! $known || ! is_string( $seen['raw'] ) ) {
			return null;
		}

		// The bytes must describe the very reply the port gave: interpreted again they give the same status and the identical document (a serialized row is INVALID with no document; a canonical JSON text is PRESENT with its document). A contradictory reply is no one's answer.
		$again = JsonOption::interpret( $seen['raw'] );

		if ( $again['status'] !== $seen['status'] || $again['document'] !== $seen['document'] ) {
			return null;
		}

		$decoded = SafeData::stored( $seen['raw'] );

		if ( true !== $decoded['ok'] || Versioning::settings( $decoded['value'], true )->is_blocked() ) {
			return null;
		}

		return Settings::from_stored( $decoded['value'] );
	}

	/**
	 * The preferences a preferences row says, null when it does not say them positively.
	 *
	 * @param array{status: string, document: array<array-key, mixed>|null, raw: string|null} $seen What the port observed.
	 */
	private static function prefs_model( array $seen ): ?CommercePrefs {
		if ( Documents::ABSENT === $seen['status'] ) {
			return null === $seen['document'] && null === $seen['raw'] ? CommercePrefs::defaults() : null;
		}

		if ( Documents::PRESENT !== $seen['status'] || ! is_array( $seen['document'] ) || ! is_string( $seen['raw'] ) ) {
			return null;
		}

		// The bytes and the document must agree with each other: the bytes are interpreted again and have to be the same canonical document.
		$again = JsonOption::interpret( $seen['raw'] );

		if ( JsonOption::PRESENT !== $again['status'] || $again['document'] !== $seen['document'] || CommercePrefs::CURRENT !== CommercePrefs::inspect( $seen['document'] ) ) {
			return null;
		}

		return CommercePrefs::from_stored( $seen['document'] );
	}

	/**
	 * The revision of the two rows: SHA-256 of the domain line and, row after row, tag, marker and (for a row) length and exact bytes.
	 *
	 * @param string|null $settings_raw The bytes of the settings row, null when there is none.
	 * @param string|null $prefs_raw    The bytes of the preferences row, null when there is none.
	 */
	private static function revision( ?string $settings_raw, ?string $prefs_raw ): string {
		return hash( 'sha256', self::REVISION_DOMAIN . self::part( 'S', $settings_raw ) . self::part( 'P', $prefs_raw ) );
	}

	/**
	 * One row of the revision text: the tag, A for no row, or R, the byte length, a colon and the bytes of a row.
	 *
	 * @param string      $tag The tag of the row.
	 * @param string|null $raw The bytes, null when there is no row.
	 */
	private static function part( string $tag, ?string $raw ): string {
		return null === $raw ? $tag . 'A;' : $tag . 'R' . strlen( $raw ) . ':' . $raw . ';';
	}
}
