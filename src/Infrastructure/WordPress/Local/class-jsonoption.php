<?php
/**
 * One option that holds a canonical JSON document, written by compare-and-swap.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Local;

use MagneroSEO\Infrastructure\WordPress\Rows;

/**
 * Storage of one versioned module document as canonical JSON in one option, written by compare-and-swap. A stored value is a document
 * only if decoding and re-encoding gives the same bytes; anything else is "invalid" and never replaced. fresh() reads the database
 * row and is the basis of a write; write() creates atomically when the basis is null, else replaces only while the row still holds
 * the basis bytes, so the loser of a race gets STALE. The caller names the option. Direct writes clear the option caches (Rows).
 */
final class JsonOption {

	/**
	 * Nothing is stored.
	 */
	public const ABSENT = 'absent';

	/**
	 * A canonical JSON document is stored.
	 */
	public const PRESENT = 'present';

	/**
	 * Something else is stored: not a text, not JSON, not an array or not in the canonical spelling.
	 */
	public const INVALID = 'invalid';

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
	 * Deepest nesting of a document.
	 */
	private const DEPTH = 16;

	/**
	 * The last raw option string decoded by cached(), so repeated reads of unchanged bytes skip decoding and re-encoding.
	 *
	 * @var string|null
	 */
	private ?string $memo_raw = null;

	/**
	 * The interpreted result for $memo_raw.
	 *
	 * @var array{status: string, document: array<array-key, mixed>|null, raw: string|null}|null
	 */
	private ?array $memo_result = null;

	/**
	 * Creates the option reader and writer.
	 *
	 * @param string $name     The option name.
	 * @param bool   $autoload Whether a newly created row is autoloaded.
	 */
	public function __construct( private readonly string $name, private readonly bool $autoload = false ) {
	}

	/**
	 * The stored value as the options cache has it, null when nothing is stored.
	 */
	public function raw(): mixed {
		return get_option( $this->name, null );
	}

	/**
	 * What is stored, from the options cache.
	 *
	 * @return array{status: string, document: array<array-key, mixed>|null, raw: string|null}
	 */
	public function cached(): array {
		$raw = $this->raw();

		if ( is_string( $raw ) && $raw === $this->memo_raw && null !== $this->memo_result ) {
			return $this->memo_result;
		}

		$result = self::interpret( $raw );

		if ( is_string( $raw ) ) {
			$this->memo_raw    = $raw;
			$this->memo_result = $result;
		} else {
			$this->memo_raw    = null;
			$this->memo_result = null;
		}

		return $result;
	}

	/**
	 * What is stored, from the database row itself: the basis of a write.
	 *
	 * @return array{status: string, document: array<array-key, mixed>|null, raw: string|null}
	 */
	public function fresh(): array {
		return self::interpret( Rows::option( $this->name ) );
	}

	/**
	 * Writes a document.
	 *
	 * @param array<array-key, mixed> $document     The document.
	 * @param string|null             $expected_raw The bytes the caller read from fresh(), null when it found nothing.
	 * @return string One of SAVED, STALE, FAILED.
	 */
	public function write( array $document, ?string $expected_raw ): string {
		$json = self::encode( $document );

		if ( null === $json ) {
			return self::FAILED;
		}

		// Nothing to change: still only saved while the row is what the caller read.
		if ( $json === $expected_raw ) {
			return $this->fresh()['raw'] === $json ? self::SAVED : self::STALE;
		}

		$won = null === $expected_raw ? Rows::insert_option( $this->name, $json ) : Rows::replace_option( $this->name, $expected_raw, $json );

		if ( ! $won ) {
			return self::STALE;
		}

		if ( $this->autoload && null === $expected_raw && function_exists( 'wp_set_option_autoload' ) ) {
			wp_set_option_autoload( $this->name, true );
		}

		// Believe the stored bytes, not the statement that just ran.
		return $this->fresh()['raw'] === $json ? self::SAVED : self::FAILED;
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

		$document = is_string( $raw ) ? json_decode( $raw, true, self::DEPTH ) : null;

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
