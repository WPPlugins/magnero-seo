<?php
/**
 * What one tool call came to, as plain data.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\MCP;

use MagneroSEO\Domain\AI\ApplyResult;
use MagneroSEO\Domain\Portability\Operation;

use MagneroSEO\Domain\Issue;

/**
 * The result of a handler: a status word, the data the caller may read, the issues of a refused input and whether a write was really attempted.
 * "attempted" is what the audit looks at: a dry run, a read and a refusal before the service was asked are never attempted, so they are never logged.
 * "count" is the number of records the call touched (0 for a read), the only figure the audit keeps besides the operation.
 *
 * A refusal of a write that WAS handed to a service can carry a RECEIPT: the little that a caller needs to know about what the failed call left behind, and nothing else. It is built only by
 * refused_with_receipt() and only from a closed set: "written" (yes, no or uncertain: whether the service write happened), "stored" (a boolean, only beside a valid "written", and true only with
 * "yes"), "processed" (a whole number from 0 to RECEIPT_MAX: the units a run executed) and "counts" (the known counters of a run, each a whole number from 0 to RECEIPT_MAX). A yes/uncertain write may additionally carry a slot-valid operation ID and a fixed audit warning list. Any other key, any other
 * value and any other type is dropped, never carried, so a receipt is no data bag: it cannot hold a result, an object, an address, an account, a token or a word of a provider. An outcome made any other
 * way has an empty receipt, and an empty receipt says nothing (it is never read as "nothing was written").
 */
final class Outcome {

	public const OK          = 'ok';
	public const PREVIEW     = 'preview';
	public const INVALID     = 'invalid_input';
	public const FORBIDDEN   = 'forbidden';
	public const NOT_FOUND   = 'not_found';
	public const STALE       = 'stale';
	public const BLOCKED     = 'blocked';
	public const BUSY        = 'busy';
	public const FAILED      = 'failed';
	public const UNAVAILABLE = 'unavailable';

	/**
	 * The HTTP status of each refusal.
	 */
	private const HTTP = array(
		self::INVALID     => 400,
		self::FORBIDDEN   => 403,
		self::NOT_FOUND   => 404,
		self::STALE       => 409,
		self::BLOCKED     => 409,
		self::BUSY        => 409,
		self::FAILED      => 500,
		self::UNAVAILABLE => 503,
	);

	/**
	 * The words of "written" in a receipt: a result row was written, was not written, or it is not known.
	 */
	public const WRITTEN = array( 'yes', 'no', 'uncertain' );

	/**
	 * The counters of a run that a receipt may carry.
	 */
	public const COUNTERS = array( 'done', 'failed', 'skipped', 'retry', 'wait', 'lease_lost', 'discarded', 'unsettled' );

	/**
	 * The largest number a receipt carries (a bound, not a clamp: a larger number is dropped).
	 */
	public const RECEIPT_MAX = 10000;

	/**
	 * Creates the outcome; the named constructors are the way in.
	 *
	 * @param string               $status    One of the status constants.
	 * @param array<string, mixed> $data      What the caller may read.
	 * @param Issue[]              $issues    The issues of a refused input.
	 * @param int                  $count     Records the call touched.
	 * @param bool                 $attempted Whether a write was really handed to a service.
	 * @param string               $reason    A fixed word of the service that refused (never a value), empty for none.
	 * @param array<string, mixed> $receipt   The receipt of a failed attempt (see the class), already closed by receipt(); empty for none. A trailing default: every earlier call of the constructor means the same.
	 */
	private function __construct(
		public readonly string $status,
		public readonly array $data,
		public readonly array $issues,
		public readonly int $count,
		public readonly bool $attempted,
		public readonly string $reason = '',
		public readonly array $receipt = array(),
	) {
	}

	/**
	 * A read that worked.
	 *
	 * @param array<string, mixed> $data What the caller may read.
	 */
	public static function read( array $data ): self {
		return new self( self::OK, $data, array(), 0, false );
	}

	/**
	 * A write that was handed to a service and worked.
	 *
	 * @param array<string, mixed> $data  What the caller may read about it.
	 * @param int                  $count Records the call touched.
	 */
	public static function done( array $data, int $count = 1 ): self {
		return new self( self::OK, $data, array(), $count, true );
	}

	/**
	 * A dry run: validated and previewed, nothing handed to a service that writes.
	 *
	 * @param array<string, mixed> $data The preview.
	 */
	public static function preview( array $data ): self {
		return new self( self::PREVIEW, $data, array(), 0, false );
	}

	/**
	 * A refusal. "attempted" is true when the write reached a service and it did not end well (stale, blocked, busy or failed).
	 *
	 * @param string  $status    One of the refusal constants.
	 * @param Issue[] $issues    The issues of a refused input.
	 * @param bool    $attempted Whether a service was asked to write.
	 * @param string  $reason    A fixed word of the service that refused (never a value), empty for none.
	 */
	public static function refused( string $status, array $issues = array(), bool $attempted = false, string $reason = '' ): self {
		$word = 1 === preg_match( '/\A[a-z0-9_]{1,40}\z/D', $reason ) ? $reason : '';

		return new self( $status, array(), $issues, 0, $attempted, $word );
	}

	/**
	 * A refusal that carries a receipt: what a failed attempt left behind, as far as the service could say it. It is an addition: refused() is unchanged (same signature, same result: an empty receipt), so every
	 * caller that has no receipt keeps its behavior. The receipt is closed here (see receipt()), whatever the caller hands over; the issues of a refused input have no place in it.
	 *
	 * @param string               $status    One of the refusal constants.
	 * @param bool                 $attempted Whether a service was asked to write.
	 * @param string               $reason    A fixed word of the service that refused (never a value), empty for none.
	 * @param array<string, mixed> $receipt   What the service said (only the closed keys of receipt() are kept).
	 */
	public static function refused_with_receipt( string $status, bool $attempted, string $reason, array $receipt ): self {
		$word = 1 === preg_match( '/\A[a-z0-9_]{1,40}\z/D', $reason ) ? $reason : '';

		return new self( $status, array(), array(), 0, $attempted, $word, self::receipt( $receipt ) );
	}

	/**
	 * The closed receipt of what is handed over: "written" (yes, no, uncertain), "stored" (a boolean, kept only beside a valid "written", and true only beside "yes"), "processed" (a whole number from 0 to
	 * RECEIPT_MAX) and "counts" (the known counters, each a whole number from 0 to RECEIPT_MAX; unknown counters are dropped, and an empty list is left out). Anything else is dropped. Pure: no clock, no
	 * service, nothing is read but the closed keys. A yes/uncertain write may include a slot-valid operation ID and fixed audit warning words; no arbitrary text is carried.
	 *
	 * @param array<array-key, mixed> $raw What a service said.
	 * @return array<string, mixed> The receipt, empty when nothing valid was said.
	 */
	public static function receipt( array $raw ): array {
		$out     = array();
		$written = $raw['written'] ?? null;

		if ( is_string( $written ) && in_array( $written, self::WRITTEN, true ) ) {
			$out['written'] = $written;
		}

		$stored = $raw['stored'] ?? null;

		if ( isset( $out['written'] ) && is_bool( $stored ) && ( ! $stored || 'yes' === $out['written'] ) ) {
			$out['stored'] = $stored;
		}

		if ( in_array( $written, array( 'yes', 'uncertain' ), true ) ) {
			$operation = $raw['operation'] ?? null;

			if ( is_string( $operation ) && null !== Operation::slot_of( $operation ) ) {
				$out['operation'] = $operation;
			}

			$warnings = $raw['warnings'] ?? null;
			$warnings = is_array( $warnings ) ? ApplyResult::known_warnings( $warnings ) : array();

			if ( array() !== $warnings ) {
				$out['warnings'] = $warnings;
			}
		}

		$processed = $raw['processed'] ?? null;

		if ( is_int( $processed ) && $processed >= 0 && $processed <= self::RECEIPT_MAX ) {
			$out['processed'] = $processed;
		}

		$counts = $raw['counts'] ?? null;
		$known  = array();

		if ( is_array( $counts ) ) {
			foreach ( self::COUNTERS as $name ) {
				$value = $counts[ $name ] ?? null;

				if ( is_int( $value ) && $value >= 0 && $value <= self::RECEIPT_MAX ) {
					$known[ $name ] = $value;
				}
			}
		}

		if ( array() !== $known ) {
			$out['counts'] = $known;
		}

		return $out;
	}

	/**
	 * Whether the call worked (a done write, a read or a preview).
	 */
	public function is_ok(): bool {
		return self::OK === $this->status || self::PREVIEW === $this->status;
	}

	/**
	 * The HTTP status of the refusal, 200 when the call worked.
	 */
	public function http(): int {
		return self::HTTP[ $this->status ] ?? 200;
	}

	/**
	 * The status word of the audit: "ok" or "failed".
	 */
	public function audit_word(): string {
		return $this->is_ok() ? AuditLog::OK : AuditLog::FAILED;
	}
}
