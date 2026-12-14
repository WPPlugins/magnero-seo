<?php
/**
 * What a command of the command line answers: one closed value, whatever the format it is shown in.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\CLI;

/**
 * The answer of one command: a status word (a closed list, each with one exit code, see ExitCode), a code word, a fixed sentence, and the closed parts a person or a
 * script reads: the identifiers, the progress, the cursor to continue from, the warnings, the issues of the input and the rows of a table. Nothing else is shown, so no
 * raw operation, no stored value that was not projected for the person, no secret and no token can reach the output through it: every part passes the Redactor when the
 * answer is made, and what is not a scalar, a list or an object of those is dropped.
 *
 * The payload is the one exception to the cleaning: it is the file a command exports (the settings file or the CSV file), the bytes the facade made and checked, shown only
 * by the command that asked for them and never as a part of another answer.
 */
final class Answer {

	/**
	 * The command did what it was asked, or read what it was asked to read. For a preview it means "a preview was stored", never "imported".
	 */
	public const OK = 'ok';

	/**
	 * Nothing had to be changed.
	 */
	public const UNCHANGED = 'unchanged';

	/**
	 * Nothing was stored, but there is more to look at: the cursor is given.
	 */
	public const MORE = 'continue';

	/**
	 * A bounded run stopped on purpose (its budget, a part of a larger job) and can be continued from where it stopped.
	 */
	public const PARTIAL = 'partial';

	/**
	 * The run is over, and some of its objects or fields were not written, are uncertain, conflict or failed. Never shown as a plain success.
	 */
	public const FAILURES = 'completed_with_failures';

	/**
	 * The input was not valid; nothing was attempted.
	 */
	public const INVALID = 'invalid';

	/**
	 * Nobody acts, or the acting user may not do this.
	 */
	public const DENIED = 'denied';

	/**
	 * What the command needs is not wired, switched off, or not served on this site.
	 */
	public const UNAVAILABLE = 'unavailable';

	/**
	 * What was asked cannot be done by this command (the semantics are not supported).
	 */
	public const UNSUPPORTED = 'unsupported';

	/**
	 * The state does not allow it: stale, blocked, busy, not found, wrong status, expired.
	 */
	public const REFUSED = 'refused';

	/**
	 * The service tried and could not finish or prove the result.
	 */
	public const FAILED = 'failed';

	/**
	 * Every status.
	 */
	public const STATUSES = array( self::OK, self::UNCHANGED, self::MORE, self::PARTIAL, self::FAILURES, self::INVALID, self::DENIED, self::UNAVAILABLE, self::UNSUPPORTED, self::REFUSED, self::FAILED );

	/**
	 * The code of an answer that has no word of its own.
	 */
	public const NO_CODE = 'ok';

	/**
	 * Creates the answer.
	 *
	 * @param string      $command  The command, for example "import preview".
	 * @param string      $status   One of the status constants.
	 * @param string      $code     The code word.
	 * @param string      $message  The sentence.
	 * @param array       $data     The result.
	 * @param array       $ids      The identifiers.
	 * @param array       $progress The progress.
	 * @param array|null  $next     The cursor to continue from, null for none.
	 * @param array       $warnings What the person has to know besides the status.
	 * @param array       $issues   The faults of the input.
	 * @param array       $columns  The columns of the rows.
	 * @param array       $rows     The rows of a table.
	 * @param string|null $payload  The bytes of an exported file, null for none.
	 *
	 * @phpstan-param array<string, mixed>                       $data
	 * @phpstan-param array<string, mixed>                       $ids
	 * @phpstan-param array<string, mixed>                       $progress
	 * @phpstan-param array<string, mixed>|null                  $next
	 * @phpstan-param list<array{code: string, message: string}> $warnings
	 * @phpstan-param list<array{field: string, code: string}>   $issues
	 * @phpstan-param list<string>                               $columns
	 * @phpstan-param list<array<string, mixed>>                 $rows
	 */
	private function __construct(
		public readonly string $command,
		public readonly string $status,
		public readonly string $code,
		public readonly string $message,
		public readonly array $data,
		public readonly array $ids,
		public readonly array $progress,
		public readonly ?array $next,
		public readonly array $warnings,
		public readonly array $issues,
		public readonly array $columns,
		public readonly array $rows,
		public readonly ?string $payload,
	) {
	}

	/**
	 * Makes an answer. A status that is not in the list is a failure (a command never invents one), and a code that is not a plain word is "unknown".
	 *
	 * @param string               $command The command.
	 * @param string               $status  One of the status constants.
	 * @param string               $code    The code word; empty for none.
	 * @param string               $message The sentence.
	 * @param array<string, mixed> $parts   Any of: data, ids, progress, next, warnings, issues, columns, rows, payload.
	 */
	public static function of( string $command, string $status, string $code, string $message, array $parts = array() ): self {
		$status = in_array( $status, self::STATUSES, true ) ? $status : self::FAILED;
		$code   = 1 === preg_match( '/^[a-z][a-z0-9_]{0,63}$/D', $code ) ? $code : ( '' === $code ? self::NO_CODE : 'unknown' );
		$next   = $parts['next'] ?? null;

		return new self(
			Redactor::line( $command, 80 ),
			$status,
			$code,
			Redactor::line( $message, 400 ),
			self::object_of( $parts['data'] ?? array() ),
			self::object_of( $parts['ids'] ?? array() ),
			self::object_of( $parts['progress'] ?? array() ),
			is_array( $next ) && array() !== $next ? self::object_of( $next ) : null,
			self::warnings_of( $parts['warnings'] ?? array() ),
			self::issues_of( $parts['issues'] ?? array() ),
			self::columns_of( $parts['columns'] ?? array() ),
			self::rows_of( $parts['rows'] ?? array() ),
			isset( $parts['payload'] ) && is_string( $parts['payload'] ) ? $parts['payload'] : null
		);
	}

	/**
	 * The answer of input that is not valid. Nothing was attempted.
	 *
	 * @param string                                   $command The command.
	 * @param list<array{field: string, code: string}> $issues  The faults.
	 * @param string                                   $code    The code word.
	 */
	public static function invalid( string $command, array $issues, string $code = 'invalid_input' ): self {
		return self::of( $command, self::INVALID, $code, 'The input is not valid. Nothing was attempted.', array( 'issues' => $issues ) );
	}

	/**
	 * The answer of a person who may not do this (or of nobody acting).
	 *
	 * @param string $command The command.
	 * @param string $code    The code word.
	 */
	public static function denied( string $command, string $code = 'not_permitted' ): self {
		return self::of( $command, self::DENIED, $code, 'The acting user may not do this. Nothing was attempted.' );
	}

	/**
	 * The answer of something that is not there to be used.
	 *
	 * @param string               $command The command.
	 * @param string               $code    The code word.
	 * @param string               $message The sentence.
	 * @param array<string, mixed> $parts   Any part of of().
	 */
	public static function unavailable( string $command, string $code, string $message, array $parts = array() ): self {
		return self::of( $command, self::UNAVAILABLE, $code, $message, $parts );
	}

	/**
	 * The exit code of this answer.
	 */
	public function exit_code(): int {
		return ExitCode::of( $this->status );
	}

	/**
	 * Whether the run ended well: nothing to continue, nothing failed, nothing refused.
	 */
	public function succeeded(): bool {
		return 0 === $this->exit_code();
	}

	/**
	 * The same answer with more warnings.
	 *
	 * @param list<array{code: string, message: string}> $warnings The warnings to add.
	 */
	public function with_warnings( array $warnings ): self {
		return new self(
			$this->command,
			$this->status,
			$this->code,
			$this->message,
			$this->data,
			$this->ids,
			$this->progress,
			$this->next,
			array_slice( array_merge( $this->warnings, self::warnings_of( $warnings ) ), 0, 20 ),
			$this->issues,
			$this->columns,
			$this->rows,
			$this->payload
		);
	}

	/**
	 * The same answer with the bytes of an exported file (the file is shown only by the command that made it).
	 *
	 * @param string $payload The bytes.
	 */
	public function with_payload( string $payload ): self {
		return new self(
			$this->command,
			$this->status,
			$this->code,
			$this->message,
			$this->data,
			$this->ids,
			$this->progress,
			$this->next,
			$this->warnings,
			$this->issues,
			$this->columns,
			$this->rows,
			$payload
		);
	}

	/**
	 * The same answer with a cursor to continue from.
	 *
	 * @param array<string, mixed> $next The cursor.
	 */
	public function with_next( array $next ): self {
		return new self(
			$this->command,
			$this->status,
			$this->code,
			$this->message,
			$this->data,
			$this->ids,
			$this->progress,
			array() === $next ? null : self::object_of( $next ),
			$this->warnings,
			$this->issues,
			$this->columns,
			$this->rows,
			$this->payload
		);
	}

	/**
	 * The same answer with the columns and the rows of a table.
	 *
	 * @param array<int, string>               $columns The columns.
	 * @param array<int, array<string, mixed>> $rows    The rows.
	 *
	 * @phpstan-param list<string>               $columns
	 * @phpstan-param list<array<string, mixed>> $rows
	 */
	public function with_rows( array $columns, array $rows ): self {
		return new self(
			$this->command,
			$this->status,
			$this->code,
			$this->message,
			$this->data,
			$this->ids,
			$this->progress,
			$this->next,
			$this->warnings,
			$this->issues,
			self::columns_of( $columns ),
			self::rows_of( $rows ),
			$this->payload
		);
	}

	/**
	 * An object of cleaned values (a list or anything else that is not an object becomes an empty object).
	 *
	 * @param mixed $value The value.
	 * @return array<string, mixed>
	 */
	private static function object_of( mixed $value ): array {
		$clean = Redactor::clean( $value );

		return is_array( $clean ) ? $clean : array();
	}

	/**
	 * The warnings, each a code and a sentence.
	 *
	 * @param mixed $given The warnings as given.
	 * @return list<array{code: string, message: string}>
	 */
	private static function warnings_of( mixed $given ): array {
		$out = array();

		foreach ( is_array( $given ) ? array_slice( $given, 0, 20 ) : array() as $warning ) {
			if ( ! is_array( $warning ) ) {
				continue;
			}

			$code = $warning['code'] ?? '';

			$out[] = array(
				'code'    => is_string( $code ) && 1 === preg_match( '/^[a-z][a-z0-9_]{0,63}$/D', $code ) ? $code : 'unknown',
				'message' => Redactor::line( is_string( $warning['message'] ?? null ) ? $warning['message'] : '', 300 ),
			);
		}

		return $out;
	}

	/**
	 * The issues of the input, each a field and a code.
	 *
	 * @param mixed $given The issues as given.
	 * @return list<array{field: string, code: string}>
	 */
	private static function issues_of( mixed $given ): array {
		$out = array();

		foreach ( is_array( $given ) ? array_slice( $given, 0, 50 ) : array() as $issue ) {
			if ( ! is_array( $issue ) ) {
				continue;
			}

			$field = $issue['field'] ?? '';
			$code  = $issue['code'] ?? '';

			$out[] = array(
				'field' => is_string( $field ) ? Redactor::line( $field, 48 ) : '',
				'code'  => is_string( $code ) && 1 === preg_match( '/^[a-z][a-z0-9_]{0,63}$/D', $code ) ? $code : 'invalid',
			);
		}

		return $out;
	}

	/**
	 * The names of the columns of a table.
	 *
	 * @param mixed $given The names as given.
	 * @return list<string>
	 */
	private static function columns_of( mixed $given ): array {
		$out = array();

		foreach ( is_array( $given ) ? array_slice( $given, 0, 32 ) : array() as $name ) {
			if ( is_string( $name ) && 1 === preg_match( '/^[a-z][a-z0-9_]{0,31}$/D', $name ) ) {
				$out[] = $name;
			}
		}

		return $out;
	}

	/**
	 * The rows of a table, cleaned.
	 *
	 * @param mixed $given The rows as given.
	 * @return list<array<string, mixed>>
	 */
	private static function rows_of( mixed $given ): array {
		$out = array();

		foreach ( is_array( $given ) ? array_slice( $given, 0, 1000 ) : array() as $row ) {
			$clean = Redactor::clean( $row );

			if ( is_array( $clean ) ) {
				$out[] = $clean;
			}
		}

		return $out;
	}
}
