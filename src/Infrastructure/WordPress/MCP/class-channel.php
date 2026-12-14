<?php
/**
 * Whether the request came over a secure channel.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\MCP;

use Closure;

/**
 * The one rule of the transport: a request from outside is served only over HTTPS, in every environment type (a local or development environment is no
 * exception). The one thing that skips it is a genuine command line run (WP-CLI under the CLI of PHP), which is not an HTTP request at all and has no
 * channel to protect. Both questions can be answered by closures so a test can ask them without a web server.
 */
final class Channel {

	/**
	 * Creates the check.
	 *
	 * @param Closure|null $ssl Gives whether the request is HTTPS; is_ssl() when null.
	 * @param Closure|null $cli Gives whether this is a genuine WP-CLI run (not an HTTP request); looked up when null.
	 */
	public function __construct( private readonly ?Closure $ssl = null, private readonly ?Closure $cli = null ) {
	}

	/**
	 * Whether the channel is secure: HTTPS, or a command line run.
	 */
	public function secure(): bool {
		return $this->https() || $this->command_line();
	}

	/**
	 * Whether the request is HTTPS.
	 */
	public function https(): bool {
		return null === $this->ssl ? is_ssl() : true === ( $this->ssl )();
	}

	/**
	 * Whether this is a genuine WP-CLI run: the constant says so, PHP runs under its command line interface AND there is no HTTP request method, so
	 * neither a web request nor a request that an in-process test dispatches inside a CLI process can pass as one.
	 */
	public function command_line(): bool {
		if ( null !== $this->cli ) {
			return true === ( $this->cli )();
		}

		return defined( 'WP_CLI' ) && true === constant( 'WP_CLI' ) && 'cli' === PHP_SAPI && ! isset( $_SERVER['REQUEST_METHOD'] );
	}
}
