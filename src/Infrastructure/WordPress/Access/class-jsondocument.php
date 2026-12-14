<?php
/**
 * One non-autoloaded option that holds a canonical JSON document, written by compare-and-swap.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Access;

use MagneroSEO\Domain\Connections\Documents;
use MagneroSEO\Infrastructure\WordPress\Connections\OptionDocuments;
use MagneroSEO\Infrastructure\WordPress\Rows;
use Throwable;

/**
 * Storage of one versioned document as canonical JSON text in one option that is not autoloaded: the policy of the roles and the progress of the
 * setup guide are read on the pages that need them and never on the front end. Reading goes through the option cache; a write starts from fresh(),
 * the database row itself, and replaces the row only while it still holds the bytes that were read (or creates it only while it does not exist), so
 * the loser of a race with another request gets STALE and nothing is overwritten. A stored value is a document only if decoding and encoding it again
 * gives the same bytes; anything else is "invalid" here and is never replaced by this class, so a damaged or foreign value is preserved as it is.
 * The caller names the option. Direct writes clear the option caches (Rows). It is a DocumentStore and, additionally, a ProvenDocumentStore: proven() is the read that proves it ran and tells a
 * failed read from a missing row (see there); the members of DocumentStore are unchanged.
 *
 * The framed mode. A document made with an AuthorityContext (the constructor's optional second argument, kept as an owned clone) is bound to the site that context captured: cached(), fresh(), proven() and write()
 * need the context to hold before they do anything outside and after each outside effect, and answer "cannot say" (UNAVAILABLE for a read, FAILED for a write) otherwise; the same holds for an equal-bytes write
 * that would only be accepted as a no-op. cached(), fresh() and write() go through an own delegate, the existing bounded connections OptionDocuments of the same option, made with MAX_BYTES and with a clone of
 * the context's options frame (no second compare-and-swap engine), and what it says is read again with THIS class's DEPTH, encoding and interpret(): its text is judged by the same canonical rules and its
 * statuses are mapped to the ones of this class (an answer that is none of them is UNAVAILABLE or FAILED). This class guards the whole context around the delegate, the encoding and the interpretation; the delegate
 * itself guards only its own frame of the options table (it knows nothing of the users tables or the prefix). A stored text over MAX_BYTES is never decoded or returned: the framed fresh() does not even move it (the
 * statement sends NULL), a value that get_option() or the cache already holds has been moved by them before this class sees it, and the framed fresh() and cached() answer UNAVAILABLE for it (never INVALID with its bytes, never ABSENT). proven() reads through AuthorityFacts::option() scoped to the same context and never falls back to a cache. Nothing that was written is
 * rolled back when the context moved after the write: the answer is FAILED, which promises nothing about the row. A written row keeps compare-and-swap, the read-back of the stored bytes and no autoload; no delete
 * and no reset exists. With no context (the default) every method is exactly what it always was.
 */
final class JsonDocument implements ProvenDocumentStore {

	/**
	 * Nothing is stored.
	 */
	public const ABSENT = 'absent';

	/**
	 * A canonical JSON document is stored.
	 */
	public const PRESENT = 'present';

	/**
	 * Something else is stored: not a text, not JSON, not an array, or not in the canonical spelling.
	 */
	public const INVALID = 'invalid';

	/**
	 * What proven() answers when the database did not answer provably (the read failed or never ran, or the row is something that can not be judged): not absent, not invalid, not known.
	 */
	public const UNAVAILABLE = 'unavailable';

	/**
	 * The document was written.
	 */
	public const SAVED = 'saved';

	/**
	 * The stored bytes are not the ones the write was based on (or the row appeared meanwhile): nothing was written.
	 */
	public const STALE = 'stale';

	/**
	 * The write did not end with the document stored as given.
	 */
	public const FAILED = 'failed';

	/**
	 * The deepest nesting of a document, and the most bytes of its text.
	 */
	private const DEPTH = 8;

	public const MAX_BYTES = 65536;

	/**
	 * The intended site of the framed mode: an owned clone, null in the ambient mode.
	 *
	 * @var AuthorityContext|null
	 */
	private ?AuthorityContext $context;

	/**
	 * The bounded storage of the framed mode, with its own clone of the options frame of the context; null in the ambient mode.
	 *
	 * @var OptionDocuments|null
	 */
	private ?OptionDocuments $delegate;

	/**
	 * Creates the reader and writer of one option.
	 *
	 * @param string                $name    The option name.
	 * @param AuthorityContext|null $context The intended site: the document then works only while it holds (see the class comment). None keeps the ambient behavior. The context is copied, never shared.
	 */
	public function __construct( private readonly string $name, ?AuthorityContext $context = null ) {
		$this->context  = null === $context ? null : clone $context;
		$this->delegate = null === $this->context ? null : new OptionDocuments( $name, false, self::MAX_BYTES, $this->context->option_frame() );
	}

	/**
	 * A clone owns a clone of the context and of the delegate, so that no binding state is shared with the original.
	 */
	public function __clone(): void {
		$this->context  = null === $this->context ? null : clone $this->context;
		$this->delegate = null === $this->delegate ? null : clone $this->delegate;
	}

	/**
	 * What is stored, from the option cache.
	 *
	 * @return array{status: string, document: array<array-key, mixed>|null, raw: string|null}
	 */
	public function cached(): array {
		if ( null !== $this->context && null !== $this->delegate ) {
			return $this->framed( $this->context, $this->delegate, true );
		}

		return self::interpret( get_option( $this->name, null ) );
	}

	/**
	 * What is stored, from the database row itself: the basis of a write.
	 *
	 * @return array{status: string, document: array<array-key, mixed>|null, raw: string|null}
	 */
	public function fresh(): array {
		if ( null !== $this->context && null !== $this->delegate ) {
			return $this->framed( $this->context, $this->delegate, false );
		}

		return self::interpret( Rows::option( $this->name ) );
	}

	/**
	 * The contract of ProvenDocumentStore, unchanged by this class becoming one. What is stored, read from the database itself in this call by a bounded statement that proves it ran (AuthorityFacts::option()): for the final authority check of a write, which must
	 * never take "the read failed" for "nothing is stored". fresh() stays what it was (Rows::option() answers null for a missing row and for a failed read alike); this is the read that tells them
	 * apart. The statuses are those of interpret() (ABSENT, PRESENT, INVALID) and UNAVAILABLE: the database did not answer provably, or the row is a NULL value or a text longer than MAX_BYTES (not
	 * moved, so it can not be judged here); the document and the text are empty then. The caller treats UNAVAILABLE as "not known", never as "nothing is stored".
	 *
	 * @return array{status: string, document: array<array-key, mixed>|null, raw: string|null}
	 */
	public function proven(): array {
		if ( null !== $this->context ) {
			return $this->framed_proven( $this->context );
		}

		$read = AuthorityFacts::option( $this->name, self::MAX_BYTES );

		if ( AuthorityFacts::PRESENT === $read['state'] ) {
			return self::interpret( $read['value'] );
		}

		if ( AuthorityFacts::ABSENT === $read['state'] ) {
			return self::interpret( null );
		}

		return array(
			'status'   => self::UNAVAILABLE,
			'document' => null,
			'raw'      => null,
		);
	}

	/**
	 * Writes a document.
	 *
	 * @param array<array-key, mixed> $document     The document.
	 * @param string|null             $expected_raw The bytes the caller read from fresh(), null when it found nothing.
	 * @return string One of SAVED, STALE, FAILED.
	 */
	public function write( array $document, ?string $expected_raw ): string {
		if ( null !== $this->context && null !== $this->delegate ) {
			return $this->framed_write( $this->context, $this->delegate, $document, $expected_raw );
		}

		$json = self::encode( $document );

		if ( null === $json || strlen( $json ) > self::MAX_BYTES ) {
			return self::FAILED;
		}

		if ( $json === $expected_raw ) {
			return self::SAVED;
		}

		$won = null === $expected_raw ? Rows::insert_option( $this->name, $json ) : Rows::replace_option( $this->name, $expected_raw, $json );

		if ( ! $won ) {
			return self::STALE;
		}

		// Believe the stored bytes, not the statement that just ran.
		return $this->fresh()['raw'] === $json ? self::SAVED : self::FAILED;
	}

	/**
	 * A read of the framed mode (the option cache for cached(), the database row for fresh()): the context must hold before it and after the outside call and after the judgment, and what the delegate says is
	 * judged again by this class (see reconcile()).
	 *
	 * @param AuthorityContext $context  The intended site.
	 * @param OptionDocuments  $delegate The bounded storage.
	 * @param bool             $cached   Whether the cache is read, not the row.
	 * @return array{status: string, document: array<array-key, mixed>|null, raw: string|null}
	 */
	private function framed( AuthorityContext $context, OptionDocuments $delegate, bool $cached ): array {
		try {
			if ( ! $context->holds() ) {
				return self::unavailable();
			}

			$read = $cached ? $delegate->cached() : $delegate->fresh();

			if ( ! $context->holds() ) {
				return self::unavailable();
			}

			$status = self::reconcile( $read );

			return $context->holds() ? $status : self::unavailable();
		} catch ( Throwable ) {
			// Whatever threw (the database object, a filter), the answer is the fixed "cannot say", with no text of it.
			return self::unavailable();
		}
	}

	/**
	 * The proven read of the framed mode: the scoped probe of AuthorityFacts (never a cache), interpreted by this class, with the context held before and after, and whatever throws is the fixed "cannot say".
	 *
	 * @param AuthorityContext $context The intended site.
	 * @return array{status: string, document: array<array-key, mixed>|null, raw: string|null}
	 */
	private function framed_proven( AuthorityContext $context ): array {
		try {
			if ( ! $context->holds() ) {
				return self::unavailable();
			}

			$read = AuthorityFacts::option( $this->name, self::MAX_BYTES, $context );

			if ( AuthorityFacts::PRESENT === $read['state'] ) {
				$status = self::interpret( $read['value'] );
			} elseif ( AuthorityFacts::ABSENT === $read['state'] ) {
				$status = self::interpret( null );
			} else {
				return self::unavailable();
			}

			// The interpretation encodes with code outside of this class: a document judged after the site moved is not a fact of the intended one.
			return $context->holds() ? $status : self::unavailable();
		} catch ( Throwable ) {
			return self::unavailable();
		}
	}

	/**
	 * A write of the framed mode. The context must hold before the encoding, after it, and after the delegate's work (which also checks it around each of its own outside calls), and before an equal-bytes write is
	 * accepted as nothing to do. A document whose encoding is not canonical within DEPTH and MAX_BYTES by this class's interpret() is never handed to the delegate, and what is handed to it is the plain array that
	 * those canonical bytes decode to.
	 *
	 * @param AuthorityContext        $context      The intended site.
	 * @param OptionDocuments         $delegate     The bounded storage.
	 * @param array<array-key, mixed> $document     The document.
	 * @param string|null             $expected_raw The bytes the caller read, null when it found nothing.
	 * @return string One of SAVED, STALE, FAILED.
	 */
	private function framed_write( AuthorityContext $context, OptionDocuments $delegate, array $document, ?string $expected_raw ): string {
		try {
			if ( ! $context->holds() ) {
				return self::FAILED;
			}

			$json = self::encode( $document );

			if ( ! $context->holds() || null === $json || strlen( $json ) > self::MAX_BYTES ) {
				return self::FAILED;
			}

			// The bytes just encoded must be a canonical document by THIS class's own rule (an empty object, an object that serializes itself differently or a nesting the decoding refuses is not): only the
			// plain array they decode to is handed to the delegate, never the caller's value, so that the delegate encodes exactly these bytes and not a second, different encoding.
			$canonical = self::interpret( $json );

			if ( ! $context->holds() || self::PRESENT !== $canonical['status'] || null === $canonical['document'] ) {
				return self::FAILED;
			}

			// Nothing to change, as in the ambient mode (no read of the row): accepted only in the intended site.
			if ( $json === $expected_raw ) {
				return $context->holds() ? self::SAVED : self::FAILED;
			}

			$result = $delegate->write( $canonical['document'], $expected_raw );

			if ( ! $context->holds() ) {
				return self::FAILED;
			}

			return match ( $result ) {
				Documents::SAVED => self::SAVED,
				Documents::STALE => self::STALE,
				default          => self::FAILED,
			};
		} catch ( Throwable ) {
			// Whatever threw, the write did not end with the document stored as given that this call can vouch for: FAILED, with no text and no rollback.
			return self::FAILED;
		}
	}

	/**
	 * What the delegate read, judged by this class: absent stays absent, a text (present or invalid there) is interpreted again with this class's DEPTH, encoding and bound, a row without text is invalid without
	 * bytes, and anything else (unavailable, a status that is none of the known ones) is unavailable.
	 *
	 * @param array{status: string, document: array<array-key, mixed>|null, raw: string|null} $read What the delegate answered.
	 * @return array{status: string, document: array<array-key, mixed>|null, raw: string|null}
	 */
	private static function reconcile( array $read ): array {
		if ( Documents::ABSENT === $read['status'] ) {
			return self::interpret( null );
		}

		if ( Documents::PRESENT !== $read['status'] && Documents::INVALID !== $read['status'] ) {
			return self::unavailable();
		}

		if ( null === $read['raw'] ) {
			return Documents::INVALID === $read['status'] ? array(
				'status'   => self::INVALID,
				'document' => null,
				'raw'      => null,
			) : self::unavailable();
		}

		return self::interpret( $read['raw'] );
	}

	/**
	 * What a document that cannot say answers: not absent, not invalid, not known.
	 *
	 * @return array{status: string, document: null, raw: null}
	 */
	private static function unavailable(): array {
		return array(
			'status'   => self::UNAVAILABLE,
			'document' => null,
			'raw'      => null,
		);
	}

	/**
	 * The canonical spelling of a document: unescaped slashes and Unicode, nothing else added; null when it cannot be written.
	 *
	 * @param array<array-key, mixed> $document The document.
	 */
	public static function encode( array $document ): ?string {
		$json = wp_json_encode( $document, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION, self::DEPTH );

		return is_string( $json ) ? $json : null;
	}

	/**
	 * Reads a raw stored value.
	 *
	 * @param mixed $raw The stored value, null when the row does not exist.
	 * @return array{status: string, document: array<array-key, mixed>|null, raw: string|null}
	 */
	public static function interpret( mixed $raw ): array {
		if ( null === $raw ) {
			return array(
				'status'   => self::ABSENT,
				'document' => null,
				'raw'      => null,
			);
		}

		$document = is_string( $raw ) && strlen( $raw ) <= self::MAX_BYTES ? json_decode( $raw, true, self::DEPTH ) : null;

		if ( ! is_string( $raw ) || ! is_array( $document ) || self::encode( $document ) !== $raw ) {
			return array(
				'status'   => self::INVALID,
				'document' => null,
				'raw'      => is_string( $raw ) ? $raw : null,
			);
		}

		return array(
			'status'   => self::PRESENT,
			'document' => $document,
			'raw'      => $raw,
		);
	}
}
