<?php
/**
 * Runs one tool call from the permission check to the audit entry.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\MCP;

use Closure;
use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\MCP\Concurrency;
use MagneroSEO\Domain\MCP\Outcome;
use MagneroSEO\Domain\MCP\Tool;
use MagneroSEO\Domain\MCP\Validator;
use Throwable;
use WP_Error;

/**
 * The pipeline every tool call goes through, whatever route reached it: the Guard (again, whatever the permission callback said before), the strict
 * Validator against the schema the tool publishes, the handler of the family, and for a write that was really handed to a service one audit entry.
 *
 *  - A tool whose family is not wired is refused as unavailable; a handler that throws is a failed call (never a message of the exception).
 *  - Only an attempted write is audited, with the fixed fields of AuditLog. A failed append does not undo the operation and is never retried
 *    blindly: the answer says "audit: failed". Idempotency is the service's: a repeated create makes another record, a repeated update of the same
 *    data changes nothing more; no call is claimed to be atomic or exactly-once beyond what its service guarantees.
 *  - A refusal comes back as a WP_Error with fixed words (Fail), a success as the data of the handler plus its status.
 *  - Every run observes its OWN user and site (CallIdentity) before the Guard is asked and requires the same two facts after each outside call that follows (the Guard, the wired check, the getter of the handler,
 *    the handler, the clock, the audit store) and before the answer is returned; nothing is remembered between two runs, so one runner serves separate calls in different contexts, each one authorized again. A context
 *    that is not the observed one before the handler is called ends the call as forbidden (no handler, no audit); after the handler was called the answer, its data and its receipt are discarded (they could belong to
 *    another context): the call failed with a fixed reason, and a write that was attempted says only "written: uncertain" and "audit: failed". The audit entry always carries the observed user and site, never the ones
 *    found later. This is a coherence check of two facts at the boundaries, not a rollback, a sandbox or a database isolation: state may already have changed before a boundary saw the move, and nothing is retried.
 */
final class Runner {

	/**
	 * The fixed reason word of a call whose user or site was not the observed one (or could not be observed).
	 */
	private const CONTEXT_REASON = 'request_context_changed';

	/**
	 * Creates the runner.
	 *
	 * @param Guard          $guard    The permission rule.
	 * @param Handlers       $handlers The handlers of the families (Services).
	 * @param AuditSink      $audit    The audit log.
	 * @param Closure|null   $clock    Gives the UTC time as "Y-m-d\TH:i:s\Z"; the current time when null.
	 * @param RawShapes|null $shapes   What the server remembered of the JSON of the request being served (which objects only look like lists); none for a runner that serves no request of the server.
	 */
	public function __construct(
		private readonly Guard $guard,
		private readonly Handlers $handlers,
		private readonly AuditSink $audit,
		private readonly ?Closure $clock = null,
		private readonly ?RawShapes $shapes = null,
	) {
	}

	/**
	 * The permission callback of an ability: the Guard alone.
	 *
	 * @param Tool  $tool The tool.
	 * @param mixed $args The arguments as they arrived.
	 */
	public function permit( Tool $tool, mixed $args ): true|WP_Error {
		return $this->guard->allow( $tool, $args );
	}

	/**
	 * Runs the tool.
	 *
	 * @param Tool  $tool The tool.
	 * @param mixed $args The arguments as they arrived.
	 * @return array<string, mixed>|WP_Error
	 */
	public function run( Tool $tool, mixed $args ): array|WP_Error {
		// This call's own facts, taken before anything outside is asked; a refusal of the Guard stays exactly what it said, with or without them.
		$origin  = CallIdentity::capture();
		$allowed = $this->guard->allow( $tool, $args );

		if ( $allowed instanceof WP_Error ) {
			return $allowed;
		}

		// A context that could not be observed at the start ends the call exactly like one that moved; from here on $origin is a real observation.
		if ( null === $origin || ! self::stable( $origin ) ) {
			return self::context_denied();
		}

		// The body of this server request could not be read for its shapes (too large, too deep, too many calls) although the adapter accepted it: the input schema the tool publishes (lists above all)
		// cannot be kept for it, so NO tool runs on it, a read no more than a change. A PHP caller never meets this: nothing was captured for it, and a normal request is checked as always.
		if ( null !== $this->shapes && $this->shapes->unverifiable() ) {
			return Fail::from( Outcome::refused( Outcome::INVALID, array( new Issue( '', 'shape_unverifiable', 'The request is too large or too deeply nested for its shape to be checked; send a smaller request.' ) ) ) );
		}

		// Keep the raw arguments as captured from the request before alias normalization so RawShapes matches the original JSON digest (including in batched requests).
		$raw_args = $args;

		// One name for "what did you read": expected_fingerprint is resolved to the name the tool defines (expected_revision stays valid), and two different values for it are refused, before the strict check.
		list( $args, $alias_issues ) = Concurrency::normalize( $tool, $args );

		if ( array() !== $alias_issues ) {
			return Fail::from( Outcome::refused( Outcome::INVALID, $alias_issues ), null, Fail::hint( $tool ) );
		}

		// The places where the JSON of this very call wrote an object that PHP holds as a list; none for a call that did not come through the server (a PHP caller keeps the typed meaning of its value).
		$issues = Validator::check( $tool->input, $args, null === $this->shapes ? array() : $this->shapes->places_for( $tool, $raw_args ) );

		if ( array() !== $issues ) {
			$refusal = Outcome::refused( Outcome::INVALID, $issues );

			return Fail::from( $refusal, null, Fail::is_about_expected( $refusal ) ? Fail::hint( $tool ) : '' );
		}

		$args = is_array( $args ) ? $args : array();
		$dry  = Guard::is_dry_run( $tool, $args );
		$work = $tool->is_write() && ! $dry;

		// Neither the validation above nor anything before it is a boundary of authorization: the observed context is required again before the first call to the handlers.
		if ( ! self::stable( $origin ) ) {
			return self::context_denied();
		}

		// Each outside call is followed by its own check, before the next one: the wired check may move the context, and then the getter of the handler is never asked.
		$wired = $this->handlers->wired( $tool );

		if ( ! self::stable( $origin ) ) {
			return self::context_denied();
		}

		$handler = $wired ? $this->handlers->handler( $tool->family ) : null;

		if ( ! self::stable( $origin ) ) {
			return self::context_denied();
		}

		if ( null === $handler ) {
			return Fail::from( Outcome::refused( Outcome::UNAVAILABLE ) );
		}

		try {
			$outcome = $handler->call( $tool->name, $args, $dry );
		} catch ( Throwable ) {
			$outcome = Outcome::refused( Outcome::FAILED, array(), $work );
		}

		// Whatever the handler answered, or the catch assumed, may belong to another user or site now: none of it is returned, and no audit entry is written for it.
		if ( ! self::stable( $origin ) ) {
			return self::context_changed( $work && $outcome->attempted );
		}

		$logged = null;

		if ( $work && $outcome->attempted ) {
			$logged = $this->record( $tool, $outcome, $origin );

			// The audit store (or the clock) moved the context: the handler's answer is discarded too. Its entry, if the store wrote one, is not confirmed.
			if ( ! self::stable( $origin ) ) {
				return self::context_changed( true );
			}
		}

		if ( ! $outcome->is_ok() ) {
			return Fail::from( $outcome, $logged, Fail::is_about_expected( $outcome ) ? Fail::hint( $tool ) : '' );
		}

		$answer = array(
			'tool'   => $tool->tool_name(),
			'status' => $outcome->status,
		);

		if ( null !== $logged ) {
			$answer['audit'] = $logged ? 'logged' : 'failed';
		}

		// A write (or its dry run) of a setting of a module that is switched off says so: "module_off" and "warnings" are added, never replacing a key of the answer.
		$notes = $tool->is_write() ? ModuleOff::notes( $tool->name, $args ) : array();

		return $answer + $outcome->data + $notes;
	}

	/**
	 * Appends the audit entry of an attempted write. A store that throws, like one that cannot write, only makes the entry "failed": the outcome of the
	 * operation itself is never hidden, changed or retried because of it.
	 *
	 * The entry carries the user and the site observed when the call began, never the ones found now. The observed context is checked before the clock, after the clock and before the append, and after the append: a
	 * context that moved (or cannot be observed) skips the next call and says "not stored", and an entry that the store already wrote before the last check is NOT confirmed (false means unconfirmed, not "no row").
	 *
	 * @param Tool         $tool    The tool.
	 * @param Outcome      $outcome What the handler answered.
	 * @param CallIdentity $origin  The user and site observed when the call began.
	 */
	private function record( Tool $tool, Outcome $outcome, CallIdentity $origin ): bool {
		try {
			if ( ! $origin->holds() ) {
				return false;
			}

			$at = $this->now();

			if ( ! $origin->holds() ) {
				return false;
			}

			$stored = $this->audit->append( $at, $tool->name, $origin->user, $origin->blog, $outcome->audit_word(), $outcome->count );

			return $origin->holds() && $stored;
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Whether the observed user and site still are the current ones. It observes the live context at each call, so it is impure: a repeated check after an outside call is never the same
	 * question as the one before it, and nothing is concluded from an earlier answer.
	 *
	 * @phpstan-impure
	 *
	 * @param CallIdentity $origin What capture() gave at the start of the call.
	 */
	private static function stable( CallIdentity $origin ): bool {
		return $origin->holds();
	}

	/**
	 * The refusal of a call whose context was not the observed one before any handler was called: forbidden, with the fixed reason, nothing dispatched and nothing audited.
	 */
	private static function context_denied(): WP_Error {
		return Fail::from( Outcome::refused( Outcome::FORBIDDEN, array(), false, self::CONTEXT_REASON ) );
	}

	/**
	 * The failure of a call whose context moved after a handler was called. Nothing of the handler is carried. A write that was attempted says only the closed receipt "written: uncertain" and "audit: failed"
	 * (it may have been written, in whichever context; it is neither claimed untouched nor retried or rolled back); anything else adds no receipt and no audit word.
	 *
	 * @param bool $attempted Whether write work was handed to the handler (a write that is not a dry run, and an outcome that says it was attempted).
	 */
	private static function context_changed( bool $attempted ): WP_Error {
		if ( ! $attempted ) {
			return Fail::from( Outcome::refused( Outcome::FAILED, array(), false, self::CONTEXT_REASON ) );
		}

		return Fail::from( Outcome::refused_with_receipt( Outcome::FAILED, true, self::CONTEXT_REASON, array( 'written' => 'uncertain' ) ), false );
	}

	/**
	 * The UTC time of an audit entry.
	 */
	private function now(): string {
		return null === $this->clock ? gmdate( 'Y-m-d\TH:i:s\Z' ) : (string) ( $this->clock )();
	}
}
