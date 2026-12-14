<?php
/**
 * What the engine answers to a call: a status word, the reason word, and the operation as it is stored after the call.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\Portability\Operation;

/**
 * The statuses: OK (the call did what was asked), PARTIAL (a run did part of the work, saved its place and stopped because its time was used up: resume to
 * continue), REFUSED (nothing was changed; the code says why) and FAILED (the call started and something technical went wrong; the operation is as it is
 * stored and the code says what; items that were claimed are recovered by the next resume). The note counts the writes whose announcement (the events of
 * the write) did not run to the end; the writes themselves stand.
 *
 * "history" says what happened to the short history entry of a call that ended an operation (finish, cancel, release): HISTORY_RECORDED (the entry is
 * stored), HISTORY_FAILED (the history could not be written: it is best effort, it never undoes or repeats a write and never touches the journal, but it
 * is never reported as recorded) or HISTORY_NONE (the call ended nothing, so no entry was due). A facade reports HISTORY_FAILED with Code::HISTORY_LOST.
 *
 * An EngineResult holds the RAW operation (the whole journal, with every before and after value). It is an internal type of the engine and its facade:
 * nothing outside serializes it; the answer of a person's call is made by OperationView, which applies the rights of that person to every item.
 */
final class EngineResult {

	public const OK      = 'ok';
	public const PARTIAL = 'partial';
	public const REFUSED = 'refused';
	public const FAILED  = 'failed';

	public const HISTORY_NONE     = '';
	public const HISTORY_RECORDED = 'recorded';
	public const HISTORY_FAILED   = 'failed';

	/**
	 * Creates the result; the named constructors are the way in.
	 *
	 * @param string         $status    One of the status constants.
	 * @param string         $code      A Code word, empty for none.
	 * @param Operation|null $operation The operation as stored after the call, null when there is none.
	 * @param int            $events    How many writes of this call did not announce themselves completely.
	 * @param string         $history   One of the HISTORY_ constants.
	 */
	private function __construct(
		public readonly string $status,
		public readonly string $code,
		public readonly ?Operation $operation,
		public readonly int $events = 0,
		public readonly string $history = self::HISTORY_NONE,
	) {
	}

	/**
	 * The same result with the outcome of the history entry of the call.
	 *
	 * @param bool $recorded Whether the history entry was stored.
	 */
	public function with_history( bool $recorded ): self {
		return new self( $this->status, $this->code, $this->operation, $this->events, $recorded ? self::HISTORY_RECORDED : self::HISTORY_FAILED );
	}

	/**
	 * The call did what was asked.
	 *
	 * @param Operation|null $operation The operation as stored.
	 * @param int            $events    Writes whose announcement did not run to the end.
	 */
	public static function ok( ?Operation $operation, int $events = 0 ): self {
		return new self( self::OK, '', $operation, $events );
	}

	/**
	 * The run stopped because its time was used up.
	 *
	 * @param Operation|null $operation The operation as stored.
	 * @param int            $events    Writes whose announcement did not run to the end.
	 */
	public static function partial( ?Operation $operation, int $events = 0 ): self {
		return new self( self::PARTIAL, '', $operation, $events );
	}

	/**
	 * Nothing was changed.
	 *
	 * @param string         $code      A Code word.
	 * @param Operation|null $operation The operation as stored, when there is one.
	 */
	public static function refused( string $code, ?Operation $operation = null ): self {
		return new self( self::REFUSED, $code, $operation );
	}

	/**
	 * Something technical went wrong during the call.
	 *
	 * @param string         $code      A Code word.
	 * @param Operation|null $operation The operation as stored, when there is one.
	 * @param int            $events    Writes whose announcement did not run to the end.
	 */
	public static function failed( string $code, ?Operation $operation = null, int $events = 0 ): self {
		return new self( self::FAILED, $code, $operation, $events );
	}

	/**
	 * Whether the call ended without a refusal or a failure (a partial run counts).
	 */
	public function is_ok(): bool {
		return self::OK === $this->status || self::PARTIAL === $this->status;
	}
}
