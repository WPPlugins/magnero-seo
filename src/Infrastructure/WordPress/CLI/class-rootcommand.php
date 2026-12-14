<?php
/**
 * The root of the commands: the one that prints the contract.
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

/**
 * "wp magnero-seo" is the parent of the command families, and its one command, "contract", prints what a script can rely on: the formats, the keys of the JSON document and
 * the table of the statuses and the exit codes. It asks no service, reads nothing of the site and needs no acting user, because it prints only what is written in this product.
 */
final class RootCommand {

	/**
	 * Creates the command.
	 *
	 * @param Runner $runner The runner.
	 */
	public function __construct( private readonly Runner $runner ) {
	}

	/**
	 * Prints the contract of the commands.
	 *
	 * @param array<mixed> $args  The positional arguments.
	 * @param array<mixed> $assoc The associative arguments.
	 */
	public function contract( array $args, array $assoc ): void {
		$this->runner->run(
			'contract',
			$args,
			$assoc,
			array(),
			0,
			fn (): Closure => fn (): Answer => Answer::of(
				'contract',
				Answer::OK,
				'ok',
				'The formats, the keys of the JSON document and the exit codes of the commands.',
				array(
					'data' => array(
						'schema'      => Envelope::SCHEMA,
						'version'     => Envelope::VERSION,
						'formats'     => Format::ALL,
						'default'     => Format::JSON,
						'keys'        => array( 'schema', 'version', 'command', 'status', 'code', 'message', 'exit', 'site', 'ids', 'progress', 'next', 'warnings', 'issues', 'data' ),
						'exit_codes'  => ExitCode::table(),
						'acting_user' => 'Every command except this one needs --user=<id|login|email>; nobody (user 0) is denied and the process owner is not a WordPress user.',
						'cursor'      => 'A "next" with exit code 0 is the cursor of the next part of a larger scope; exit code 10 means this command stopped on purpose and can be run again.',
					),
				)
			)->with_rows( array( 'status', 'exit', 'meaning' ), ExitCode::table() ),
			false
		);
	}
}
