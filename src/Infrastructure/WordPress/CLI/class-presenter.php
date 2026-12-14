<?php
/**
 * Shows an answer in the format that was asked.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\CLI;

use Closure;
use MagneroSEO\Domain\CLI\Answer;
use MagneroSEO\Domain\CLI\Envelope;
use MagneroSEO\Domain\CLI\ExitCode;
use MagneroSEO\Domain\CLI\Format;
use MagneroSEO\Domain\CLI\Redactor;

/**
 * The one writer of the output streams. What goes to which stream is fixed:
 *
 *  - json: exactly one document on the output stream (the same keys for every command), nothing on the error stream. The document holds the status, the warnings and the
 *    cursor, so no banner, progress line or log line is needed or printed.
 *  - table and csv: the rows (or the four columns of the status) on the output stream; one sanitised line of diagnostics on the error stream when the exit code is not 0,
 *    when there is a cursor, and one line per warning.
 *  - raw (only for the commands that export a file): the bytes of the file alone on the output stream, exactly as they were made, and the same diagnostics on the error stream.
 *
 * The exit code is the one of the status (see ExitCode). If the JSON document cannot be made, a fixed document that says so is printed and the exit code is 5.
 */
final class Presenter {

	private const FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION;

	/**
	 * Creates the presenter.
	 *
	 * @param Console $console The host.
	 * @param Closure $site    Gives the facts of the site the command runs on (the blog, whether the install is a network); never a claim of support.
	 *
	 * @phpstan-param Closure(): array<string, mixed> $site
	 */
	public function __construct( private readonly Console $console, private readonly Closure $site ) {
	}

	/**
	 * Shows an answer.
	 *
	 * @param Answer $answer The answer.
	 * @param string $format One of the Format constants.
	 * @param bool   $raw    Whether only the bytes of the exported file are printed.
	 * @return int The exit code the process must end with.
	 */
	public function show( Answer $answer, string $format, bool $raw ): int {
		$exit = $answer->exit_code();

		if ( $raw ) {
			if ( null !== $answer->payload && '' !== $answer->payload ) {
				$this->console->write( $answer->payload );
			}

			$this->diagnostics( $answer );

			return $exit;
		}

		if ( Format::TABLE === $format ) {
			$table = Envelope::table( $answer );

			$this->console->table( $table['columns'], $table['rows'] );
			$this->diagnostics( $answer );

			return $exit;
		}

		if ( Format::CSV === $format ) {
			$this->console->write( Envelope::csv( $answer ) );
			$this->diagnostics( $answer );

			return $exit;
		}

		$json = wp_json_encode( Envelope::document( $answer, ( $this->site )() ), self::FLAGS, 32 );

		if ( ! is_string( $json ) ) {
			$this->console->line( '{"schema":"' . Envelope::SCHEMA . '","version":' . Envelope::VERSION . ',"status":"' . Answer::FAILED . '","code":"encode_failed","exit":' . ExitCode::FAILED . '}' );

			return ExitCode::FAILED;
		}

		$this->console->line( $json );

		return $exit;
	}

	/**
	 * The lines of the error stream: the status line when something is left to say (the exit code is not 0, or there is a cursor), and the warnings.
	 *
	 * @param Answer $answer The answer.
	 */
	private function diagnostics( Answer $answer ): void {
		$exit = $answer->exit_code();

		if ( 0 !== $exit || null !== $answer->next ) {
			$this->console->diagnose( Envelope::line( $answer ), $exit > 0 && ExitCode::RESUMABLE !== $exit );
		}

		foreach ( $answer->warnings as $warning ) {
			$this->console->diagnose( Redactor::line( 'warning ' . $warning['code'] . ': ' . $warning['message'], 400 ), false );
		}
	}
}
