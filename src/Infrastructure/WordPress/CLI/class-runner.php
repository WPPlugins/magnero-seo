<?php
/**
 * The one way a command is run: the same order of checks for every command.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\CLI;

use Closure;
use MagneroSEO\Domain\CLI\Answer;
use MagneroSEO\Domain\CLI\Format;
use MagneroSEO\Domain\CLI\Input;
use Throwable;

/**
 * Every command runs through here, in this order, so no command can skip a step:
 *
 *  1. The format is read (an unknown one is invalid input, shown as JSON).
 *  2. The acting user is asked: the user WP-CLI resolved from --user. Nobody (user 0) is denied, with no fallback to an administrator, and the process owner (root, a deploy
 *     account) is not a WordPress user and counts for nothing. A command that needs no actor (the one that only prints the contract) says so.
 *  3. The arguments are checked against the closed list of the command (a flag outside it is invalid, which WP-CLI itself only warns about), and the values against their
 *     types, before any service is asked and before any input is read.
 *  4. The command runs. It reads its values from the Input and gives back what to run (a closure): the closure runs only if every value was valid. Whatever it throws is
 *     answered by a fixed sentence, never by the text of the exception.
 *  5. The answer is shown by the Presenter and the process ends with the exit code of its status.
 *
 * The rights are not decided here: the services ask them again, for the acting user, at every read, every batch and every write.
 */
final class Runner {

	/**
	 * Creates the runner.
	 *
	 * @param Console   $console   The host.
	 * @param Presenter $presenter The writer of the answers.
	 * @param Closure   $user      Gives the ID of the acting user (the current user WP-CLI set from --user), 0 for nobody.
	 *
	 * @phpstan-param Closure(): int $user
	 */
	public function __construct(
		private readonly Console $console,
		private readonly Presenter $presenter,
		private readonly Closure $user,
	) {
	}

	/**
	 * Runs a command and ends the process with its exit code when that is not 0.
	 *
	 * @param string             $command    The command, for example "import preview".
	 * @param array<mixed>       $args       The positional arguments WP-CLI gave.
	 * @param array<mixed>       $assoc      The associative arguments and flags WP-CLI gave.
	 * @param array<int, string> $flags      The names of the flags the command takes (--format, and --raw when the command exports a file, are added here).
	 * @param int                $max_args   The most positional arguments.
	 * @param Closure            $body       Reads the values and gives the closure to run, or an answer.
	 * @param bool               $needs_user Whether a user must act.
	 * @param bool               $exports    Whether the command can print the bytes of an exported file alone (--raw).
	 *
	 * @phpstan-param list<string> $flags
	 * @phpstan-param Closure(Input, int): (Answer|Closure(): Answer) $body
	 */
	public function run( string $command, array $args, array $assoc, array $flags, int $max_args, Closure $body, bool $needs_user = true, bool $exports = false ): void {
		$format = Format::parse( $assoc['format'] ?? null );
		$raw    = $exports && true === ( $assoc['raw'] ?? false );
		$answer = $this->answer( $command, $args, $assoc, $format, $flags, $max_args, $body, $needs_user, $exports );
		$exit   = $this->presenter->show( $answer, $format ?? Format::JSON, $raw && null !== $format && Format::JSON === $format );

		if ( 0 !== $exit ) {
			$this->console->halt( $exit );
		}
	}

	/**
	 * The answer of a command, after the checks.
	 *
	 * @param string             $command    The command.
	 * @param array<mixed>       $args       The positional arguments.
	 * @param array<mixed>       $assoc      The associative arguments and flags.
	 * @param string|null        $format     The format, null when it was not a format.
	 * @param array<int, string> $flags      The flags of the command.
	 * @param int                $max_args   The most positional arguments.
	 * @param Closure            $body       The command.
	 * @param bool               $needs_user Whether a user must act.
	 * @param bool               $exports    Whether --raw is a flag of the command.
	 *
	 * @phpstan-param list<string> $flags
	 * @phpstan-param Closure(Input, int): (Answer|Closure(): Answer) $body
	 */
	private function answer( string $command, array $args, array $assoc, ?string $format, array $flags, int $max_args, Closure $body, bool $needs_user, bool $exports ): Answer {
		$user = ( $this->user )();

		if ( $needs_user && $user < 1 ) {
			return Answer::denied( $command, 'no_acting_user' );
		}

		$positional = array();

		foreach ( $args as $arg ) {
			if ( is_string( $arg ) ) {
				$positional[] = $arg;
			}
		}

		$keyed = array();

		foreach ( $assoc as $name => $value ) {
			$keyed[ (string) $name ] = $value;
		}

		$input = new Input( $positional, $keyed );

		$input->closed( array_merge( $flags, array( 'format' ), $exports ? array( 'raw' ) : array() ), $max_args );

		if ( null === $format ) {
			$input->issue( 'format', 'invalid' );
		}

		if ( $exports && true === ( $keyed['raw'] ?? false ) && Format::JSON !== $format ) {
			$input->issue( 'raw', 'conflicts_with_format' );
		}

		if ( ! $input->ok() ) {
			return Answer::invalid( $command, $input->issues() );
		}

		try {
			$made = $body( $input, $user );

			if ( $made instanceof Closure ) {
				$faults = $input->issues();

				return array() === $faults ? $made() : Answer::invalid( $command, $faults );
			}

			return $made;
		} catch ( Throwable ) {
			return Answer::of( $command, Answer::FAILED, 'internal_error', 'The command failed unexpectedly. Nothing is claimed about what was written; ask for the status of the operation.' );
		}
	}
}
