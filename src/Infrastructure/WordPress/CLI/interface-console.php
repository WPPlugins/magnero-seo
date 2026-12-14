<?php
/**
 * The command line host the commands print to and register with.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\CLI;

/**
 * The few things a command needs from the host of the command line (WP-CLI in production): the two output streams, a table, a way to end the process with a code, and the
 * registration of a command. It is an interface so that the commands never name the host and a harness can stand in for it.
 */
interface Console {

	/**
	 * Whether the host is there to register with and print to.
	 */
	public function available(): bool;

	/**
	 * Prints a line to the output stream (a line break follows).
	 *
	 * @param string $text The text, one line or one JSON document.
	 */
	public function line( string $text ): void;

	/**
	 * Prints bytes to the output stream exactly as they are (no line break is added).
	 *
	 * @param string $bytes The bytes.
	 */
	public function write( string $bytes ): void;

	/**
	 * Prints a table to the output stream.
	 *
	 * @param array<int, string>                $columns The columns.
	 * @param array<int, array<string, string>> $rows    The rows, every cell a text.
	 *
	 * @phpstan-param list<string>                $columns
	 * @phpstan-param list<array<string, string>> $rows
	 */
	public function table( array $columns, array $rows ): void;

	/**
	 * Prints one line of diagnostics to the error stream. It never ends the process.
	 *
	 * @param string $line  The sanitised line.
	 * @param bool   $error Whether the line reports a failure (and not a warning).
	 */
	public function diagnose( string $line, bool $error ): void;

	/**
	 * Ends the process with an exit code.
	 *
	 * @param int $code The exit code.
	 */
	public function halt( int $code ): void;

	/**
	 * Registers a command with the host.
	 *
	 * @param string               $name           The full name, for example "magnero-seo sitemap status".
	 * @param mixed                $implementation What runs: a method of a command object (a leaf), or an object without public methods (a group that holds the commands below it).
	 * @param array<string, mixed> $settings       The description, the synopsis and the long description (with the examples).
	 * @return bool Whether the host accepted it.
	 */
	public function add_command( string $name, mixed $implementation, array $settings ): bool;
}
