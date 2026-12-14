<?php
/**
 * The exit codes of the command line: one code per status, documented once.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\CLI;

/**
 * The process exit code a command ends with. It is a closed table (status word to code), and it is the contract a script relies on:
 *
 *  - 0: the command did what it was asked (ok), or nothing had to be changed (unchanged).
 *  - 1: the input was not valid; nothing was attempted (invalid).
 *  - 2: nobody acts, or the acting user may not do this (denied).
 *  - 3: what the command needs is not wired, is switched off or is not served here, or the semantics are not supported (unavailable, unsupported).
 *  - 4: the state does not allow it: stale, blocked, busy, not found, wrong status, expired (refused).
 *  - 5: the service tried and could not finish or prove the result (failed).
 *  - 10: a bounded run stopped on purpose and is resumable, or there are more parts to ask for (partial, continue). The cursor is in the answer.
 *  - 11: the run is over but some of its objects were not written, are uncertain, conflict or failed (completed_with_failures). Never exit 0.
 *
 * Every status that is not a plain success exits non-zero. A script that stops on the first non-zero code therefore never takes a preview for an import, a stopped run for a
 * finished one, or a run with failures for a clean one.
 */
final class ExitCode {

	public const OK          = 0;
	public const INVALID     = 1;
	public const DENIED      = 2;
	public const UNAVAILABLE = 3;
	public const REFUSED     = 4;
	public const FAILED      = 5;
	public const RESUMABLE   = 10;
	public const FAILURES    = 11;

	/**
	 * The exit code of a status word. A word that is not a status is a failure.
	 *
	 * @param string $status An Answer status.
	 */
	public static function of( string $status ): int {
		return match ( $status ) {
			Answer::OK, Answer::UNCHANGED => self::OK,
			Answer::INVALID => self::INVALID,
			Answer::DENIED => self::DENIED,
			Answer::UNAVAILABLE, Answer::UNSUPPORTED => self::UNAVAILABLE,
			Answer::REFUSED => self::REFUSED,
			Answer::MORE, Answer::PARTIAL => self::RESUMABLE,
			Answer::FAILURES => self::FAILURES,
			default => self::FAILED,
		};
	}

	/**
	 * The table of the statuses, for the one command that documents the contract (no service is asked).
	 *
	 * @return list<array{status: string, exit: int, meaning: string}>
	 */
	public static function table(): array {
		return array(
			array(
				'status'  => Answer::OK,
				'exit'    => self::OK,
				'meaning' => 'Done. For a preview: a preview was stored and nothing was written.',
			),
			array(
				'status'  => Answer::UNCHANGED,
				'exit'    => self::OK,
				'meaning' => 'Nothing had to be changed.',
			),
			array(
				'status'  => Answer::INVALID,
				'exit'    => self::INVALID,
				'meaning' => 'The input is not valid. Nothing was attempted.',
			),
			array(
				'status'  => Answer::DENIED,
				'exit'    => self::DENIED,
				'meaning' => 'Nobody acts, or the acting user may not do this.',
			),
			array(
				'status'  => Answer::UNAVAILABLE,
				'exit'    => self::UNAVAILABLE,
				'meaning' => 'Not wired, switched off or not served here.',
			),
			array(
				'status'  => Answer::UNSUPPORTED,
				'exit'    => self::UNAVAILABLE,
				'meaning' => 'The semantics are not supported by this command.',
			),
			array(
				'status'  => Answer::REFUSED,
				'exit'    => self::REFUSED,
				'meaning' => 'The state does not allow it (stale, blocked, busy, not found, wrong status, expired).',
			),
			array(
				'status'  => Answer::FAILED,
				'exit'    => self::FAILED,
				'meaning' => 'The service could not finish or prove the result.',
			),
			array(
				'status'  => Answer::PARTIAL,
				'exit'    => self::RESUMABLE,
				'meaning' => 'A bounded run stopped on purpose. Continue from the cursor.',
			),
			array(
				'status'  => Answer::MORE,
				'exit'    => self::RESUMABLE,
				'meaning' => 'Nothing was stored; there is more to look at. Continue from the cursor.',
			),
			array(
				'status'  => Answer::FAILURES,
				'exit'    => self::FAILURES,
				'meaning' => 'The run is over, but some objects were not written, are uncertain, conflict or failed.',
			),
		);
	}
}
