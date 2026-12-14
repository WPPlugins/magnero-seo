<?php
/**
 * WP-CLI as the host of the commands.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\CLI;

use Closure;

/**
 * The only class that names WP-CLI. Every call goes through a callable that is looked up when it is used: nothing here runs in a request that is not a genuine WP-CLI run
 * (the WP_CLI constant that only WP-CLI defines, the command line interface of PHP and the loaded class of WP-CLI; an HTTP request method in $_SERVER is not looked at, because
 * WP-CLI itself and some local hosts fill it in), and when the host is not there a call does nothing and a registration says that it did not happen.
 *
 * The output streams are WP-CLI's own helpers: line() and out() for the output stream (they are not hidden by --quiet), the table helper for a table, and error() with the
 * exit switched off for a failure line, warning() for any other line of the error stream. The process is ended with halt() only.
 */
final class WpCliConsole implements Console {

	/**
	 * The host class and its table helper.
	 */
	private const HOST   = 'WP_CLI';
	private const FORMAT = 'WP_CLI\Utils\format_items';

	/**
	 * Creates the console.
	 *
	 * @param Closure|null $cli Gives whether this process is a genuine WP-CLI run; the real rule when null.
	 */
	public function __construct( private readonly ?Closure $cli = null ) {
	}

	/**
	 * Whether this is a genuine WP-CLI run and its class is loaded.
	 */
	public function available(): bool {
		$run = null === $this->cli
			? self::is_cli_run( defined( 'WP_CLI' ), defined( 'WP_CLI' ) ? constant( 'WP_CLI' ) : null, PHP_SAPI )
			: true === ( $this->cli )();

		return $run && class_exists( self::HOST, false );
	}

	/**
	 * The rule of a genuine WP-CLI run: the constant is defined and exactly true, and PHP runs under its command line interface. A request method in $_SERVER does not decide it.
	 *
	 * @param bool   $defined Whether the WP_CLI constant is defined.
	 * @param mixed  $value   What the constant holds.
	 * @param string $sapi    The server API of PHP.
	 */
	public static function is_cli_run( bool $defined, mixed $value, string $sapi ): bool {
		return $defined && true === $value && 'cli' === $sapi;
	}

	/**
	 * Prints a line to the output stream.
	 *
	 * @param string $text The text.
	 */
	public function line( string $text ): void {
		$this->call( 'line', array( $text ) );
	}

	/**
	 * Prints bytes to the output stream exactly as they are.
	 *
	 * @param string $bytes The bytes.
	 */
	public function write( string $bytes ): void {
		$this->call( 'out', array( $bytes ) );
	}

	/**
	 * Prints a table to the output stream.
	 *
	 * @param array<int, string>          $columns The columns.
	 * @param list<array<string, string>> $rows    The rows.
	 *
	 * @phpstan-param list<string> $columns
	 */
	public function table( array $columns, array $rows ): void {
		if ( $this->available() ) {
			self::call_function( self::FORMAT, array( 'table', $rows, $columns ) );
		}
	}

	/**
	 * Prints one line to the error stream.
	 *
	 * @param string $line  The sanitised line.
	 * @param bool   $error Whether the line reports a failure.
	 */
	public function diagnose( string $line, bool $error ): void {
		if ( $error ) {
			$this->call( 'error', array( $line, false ) );

			return;
		}

		$this->call( 'warning', array( $line ) );
	}

	/**
	 * Ends the process.
	 *
	 * @param int $code The exit code.
	 */
	public function halt( int $code ): void {
		$this->call( 'halt', array( $code ) );
	}

	/**
	 * Registers a command with WP-CLI.
	 *
	 * @param string               $name           The full name.
	 * @param mixed                $implementation What runs.
	 * @param array<string, mixed> $settings       The description, the synopsis and the long description.
	 * @return bool Whether WP-CLI accepted it.
	 */
	public function add_command( string $name, mixed $implementation, array $settings ): bool {
		return true === $this->call( 'add_command', array( $name, $implementation, $settings ) );
	}

	/**
	 * Calls a static method of the host, when the host is there.
	 *
	 * @param string            $method The method.
	 * @param array<int, mixed> $args   The arguments.
	 *
	 * @phpstan-param list<mixed> $args
	 */
	private function call( string $method, array $args ): mixed {
		$target = array( self::HOST, $method );

		if ( ! $this->available() || ! is_callable( $target ) ) {
			return null;
		}

		return call_user_func_array( $target, $args );
	}

	/**
	 * Calls a function of the host by its name, when it can be called. The function belongs to WP-CLI, which is not loaded when the plugin is analysed, so the name is looked up when it is used.
	 *
	 * @param string            $name The name of the function.
	 * @param array<int, mixed> $args The arguments.
	 *
	 * @phpstan-param list<mixed> $args
	 */
	private static function call_function( string $name, array $args ): void {
		if ( is_callable( $name ) ) {
			call_user_func_array( $name, $args );
		}
	}
}
