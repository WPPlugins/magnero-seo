<?php
/**
 * The door of the commands to the Portability facade.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\CLI;

use Closure;
use MagneroSEO\Domain\CLI\Answer;
use MagneroSEO\Domain\CLI\PortabilityAnswer;
use MagneroSEO\Infrastructure\WordPress\Portability\Services;

/**
 * The commands of the import, export and redirect families call the same facade the Data screen and the MCP tools call (Portability\Services), with the acting user as the
 * person every call is made for. This class only does what the three families share:
 *
 *  - the facade is asked for by a closure, the first time a command needs it (never at registration, never for a request that is not a command): when it is not wired the answer
 *    is "unavailable" with its own word, and no command ever pretends to have done something;
 *  - a payload (a CSV file, a settings file) is read from the standard input only after the acting user was proved to hold the right of its kind, with the cap of that kind and one
 *    byte more, and is handed to the facade as bytes (its own readers parse and bound it);
 *  - what the facade answered is translated by one rule (PortabilityAnswer), never by a rule of this class.
 */
final class PortabilityGateway {

	/**
	 * Creates the gateway.
	 *
	 * @param Closure $services Gives the facade, or null while the family is not wired.
	 * @param Stdin   $stdin    The reader of the standard input.
	 *
	 * @phpstan-param Closure(): ?Services $services
	 */
	public function __construct( private readonly Closure $services, private readonly Stdin $stdin ) {
	}

	/**
	 * Calls the facade and translates its answer.
	 *
	 * @param string  $command The command.
	 * @param string  $intent  One of the intents of PortabilityAnswer.
	 * @param Closure $call    Calls the facade and gives its answer.
	 *
	 * @phpstan-param Closure(Services): array<string, mixed> $call
	 */
	public function call( string $command, string $intent, Closure $call ): Answer {
		$services = ( $this->services )();

		if ( ! $services instanceof Services ) {
			return $this->missing( $command );
		}

		return PortabilityAnswer::from( $command, $call( $services ), $intent );
	}

	/**
	 * Calls the facade for a file it makes and translates its answer: the file is the payload of the answer.
	 *
	 * @param string  $command The command.
	 * @param string  $key     The key of the file in the answer of the facade.
	 * @param string  $cursor  The name of the cursor of the next file.
	 * @param Closure $call    Calls the facade and gives its answer.
	 *
	 * @phpstan-param Closure(Services): array<string, mixed> $call
	 */
	public function export( string $command, string $key, string $cursor, Closure $call ): Answer {
		$services = ( $this->services )();

		if ( ! $services instanceof Services ) {
			return $this->missing( $command );
		}

		return PortabilityAnswer::exported( $command, $call( $services ), $key, $cursor );
	}

	/**
	 * Reads a payload from the standard input and calls the facade with it.
	 *
	 * @param string  $command The command.
	 * @param string  $intent  One of the intents of PortabilityAnswer.
	 * @param string  $kind    The Operation kind whose right the payload needs (the right is asked before anything is read).
	 * @param int     $user    The acting user.
	 * @param int     $max     The most bytes of the payload.
	 * @param Closure $call    Calls the facade with the bytes and gives its answer.
	 *
	 * @phpstan-param Closure(Services, string): array<string, mixed> $call
	 */
	public function with_payload( string $command, string $intent, string $kind, int $user, int $max, Closure $call ): Answer {
		$services = ( $this->services )();

		if ( ! $services instanceof Services ) {
			return $this->missing( $command );
		}

		if ( ! $services->can( $kind, $user ) ) {
			return Answer::denied( $command );
		}

		$read = $this->stdin->read( $max );

		if ( ! $read['ok'] ) {
			return $this->refused_input( $command, $read['code'] );
		}

		return PortabilityAnswer::from( $command, $call( $services, $read['bytes'] ), $intent );
	}

	/**
	 * The facade, null while the family is not wired. For the one command that has to read before it decides what to ask (the next part of a job).
	 */
	public function services(): ?Services {
		$services = ( $this->services )();

		return $services instanceof Services ? $services : null;
	}

	/**
	 * The answer when the facade is not wired.
	 *
	 * @param string $command The command.
	 */
	public function missing( string $command ): Answer {
		return Answer::unavailable( $command, 'portability_unavailable', 'The import and export service is not wired on this site. Nothing was attempted.' );
	}

	/**
	 * The answer of an input that could not be read. A payload that is not there, is a terminal, is too large or is empty is invalid input (nothing was attempted). A read that
	 * failed, timed out or could not be made in the mode it needs (non-blocking mode, the wait, the restore of the original mode) is a failure (exit code 5). An input that this
	 * platform cannot wait on (a pipe on Windows) is not malformed input: it is "unavailable" (exit code 3), with a fixed sentence.
	 *
	 * @param string $command The command.
	 * @param string $code    The code word of the reader.
	 */
	private function refused_input( string $command, string $code ): Answer {
		if ( 'input_unsupported_platform' === $code ) {
			return Answer::unavailable( $command, $code, 'This platform cannot wait on this kind of input (on Windows only a redirected file can be read from the standard input, not a pipe). Nothing was attempted.' );
		}

		if ( in_array( $code, array( 'input_read_failed', 'input_timeout', 'input_nonblocking_failed', 'input_select_failed', 'input_mode_not_restored' ), true ) ) {
			return Answer::of( $command, Answer::FAILED, $code, 'The input could not be read. Nothing was attempted.' );
		}

		return Answer::invalid(
			$command,
			array(
				array(
					'field' => 'input',
					'code'  => $code,
				),
			),
			$code
		);
	}
}
