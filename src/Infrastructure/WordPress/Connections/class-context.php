<?php
/**
 * The facts of the request the connection services need.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections;

use Closure;

/**
 * The few facts about the running request that the services ask for: the time, the person, the site, the callback address of the Google consent
 * and a source of random hexadecimal text. They are closures so that a test fixes them; for_request() gives the real ones.
 */
final class Context {

	/**
	 * Creates the context.
	 *
	 * @param Closure $now      Returns the Unix time (int).
	 * @param Closure $user     Returns the ID of the signed-in person (int, 0 for nobody).
	 * @param Closure $site     Returns the ID of the site (int).
	 * @param string  $callback The callback address registered with Google.
	 * @param Closure $random   Takes a number of bytes and returns that many random bytes as lower-case hexadecimal text.
	 */
	public function __construct(
		private readonly Closure $now,
		private readonly Closure $user,
		private readonly Closure $site,
		private readonly string $callback,
		private readonly Closure $random,
	) {
	}

	/**
	 * The context of the running WordPress request.
	 *
	 * @param string $callback The callback address registered with Google.
	 */
	public static function for_request( string $callback ): self {
		return new self(
			static fn (): int => time(),
			static fn (): int => get_current_user_id(),
			static fn (): int => get_current_blog_id(),
			$callback,
			static fn ( int $bytes ): string => bin2hex( random_bytes( max( 1, $bytes ) ) )
		);
	}

	/**
	 * The Unix time.
	 */
	public function now(): int {
		return (int) ( $this->now )();
	}

	/**
	 * The ID of the signed-in person, 0 for nobody.
	 */
	public function user(): int {
		return (int) ( $this->user )();
	}

	/**
	 * The ID of the site.
	 */
	public function site(): int {
		return (int) ( $this->site )();
	}

	/**
	 * The callback address registered with Google.
	 */
	public function callback(): string {
		return $this->callback;
	}

	/**
	 * Random bytes as lower-case hexadecimal text.
	 *
	 * @param int $bytes How many bytes.
	 */
	public function random( int $bytes ): string {
		return (string) ( $this->random )( $bytes );
	}
}
