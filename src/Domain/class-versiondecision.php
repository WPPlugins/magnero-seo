<?php
/**
 * Decision about one stored document.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain;

/**
 * What to do with one stored document: nothing (absent / current), convert it (migrate), or leave it
 * exactly as it is because converting would lose or rewrite something (blocked).
 *
 * A blocked document is never written by any path. The code says why, in terms that carry no stored
 * content, so it can be returned to a caller and kept in a journal.
 */
final class VersionDecision {

	public const ABSENT = 'absent';

	public const CURRENT = 'current';

	public const MIGRATE = 'migrate';

	public const BLOCKED = 'blocked';

	/**
	 * The document says it was written by a newer data version than this build knows.
	 */
	public const FUTURE_VERSION = 'future_version';

	/**
	 * The version marker is present but is not a non-negative integer.
	 */
	public const INVALID_VERSION = 'invalid_version';

	/**
	 * The stored value is not a document at all (or there is more than one row where one belongs).
	 */
	public const CORRUPT_DOCUMENT = 'corrupt_document';

	/**
	 * An older-format document carries a key this version does not know; converting would drop it.
	 */
	public const UNKNOWN_FIELD = 'unknown_field';

	/**
	 * An older-format document carries a value that conversion would have to change or discard.
	 */
	public const INVALID_FIELD = 'invalid_field';

	/**
	 * Creates a decision; the named constructors are the public way in.
	 *
	 * @param string                       $status    One of the status constants.
	 * @param string                       $code      Reason code, empty unless the document is blocked.
	 * @param int|null                     $from      Data version the document declares, when known.
	 * @param array<array-key, mixed>|null $converted The value to store for MIGRATE (an empty array removes the row).
	 */
	private function __construct(
		public readonly string $status,
		public readonly string $code,
		public readonly ?int $from,
		public readonly ?array $converted,
	) {
	}

	/**
	 * Decision for a document that does not exist.
	 */
	public static function absent(): self {
		return new self( self::ABSENT, '', null, null );
	}

	/**
	 * Decision for a document that is already current.
	 *
	 * @param int $version Data version the document declares.
	 */
	public static function current( int $version ): self {
		return new self( self::CURRENT, '', $version, null );
	}

	/**
	 * Decision to convert a document.
	 *
	 * @param int                     $from      Data version the document declares.
	 * @param array<array-key, mixed> $converted The converted document; an empty array removes the row.
	 */
	public static function migrate( int $from, array $converted ): self {
		return new self( self::MIGRATE, '', $from, $converted );
	}

	/**
	 * Decision to leave a document exactly as it is.
	 *
	 * @param string   $code Reason code, one of the code constants.
	 * @param int|null $from Data version the document declares, when known.
	 */
	public static function blocked( string $code, ?int $from = null ): self {
		return new self( self::BLOCKED, $code, $from, null );
	}

	/**
	 * Whether the document must not be written.
	 */
	public function is_blocked(): bool {
		return self::BLOCKED === $this->status;
	}

	/**
	 * Whether the document is to be converted.
	 */
	public function needs_migration(): bool {
		return self::MIGRATE === $this->status;
	}

	/**
	 * Fixed English text per code (no stored content), for notices and error responses.
	 */
	public function message(): string {
		return match ( $this->code ) {
			self::FUTURE_VERSION => 'The stored data was written by a newer version of Magnero SEO, so it was left unchanged.',
			self::INVALID_VERSION => 'The stored data has an invalid version marker, so it was left unchanged.',
			self::CORRUPT_DOCUMENT => 'The stored value is not a document Magnero SEO can read, so it was left unchanged.',
			self::UNKNOWN_FIELD => 'The stored data has fields this version does not know, so it was left unchanged.',
			self::INVALID_FIELD => 'The stored data has values this version cannot convert without changing them, so it was left unchanged.',
			default => '',
		};
	}
}
