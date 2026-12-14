<?php
/**
 * The routed special sitemaps module: the registry entry of the shared routed news, video and podcast output.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Modules;

use Closure;
use MagneroSEO\Contracts\Module;
use MagneroSEO\Domain\SpecialSitemaps\Names;
use RuntimeException;
use Throwable;

/**
 * Stands for the news sitemap, the video sitemap, the podcast feed and the robots.txt lines of the special indexes in the module registry while the two callbacks for them (SpecialSitemapsHooks: the request at
 * template_redirect and the robots_txt filter) already exist once for the whole request, shared by every site. Registering it installs nothing: it only proves, through the readiness closure it was given, that those
 * shared routed bindings exist. It has the id "special-sitemaps", depends on no other module and keeps every switch the legacy SpecialSitemapsModule had, because the registry still decides from the stored switch
 * of the family ("any output is on") whether it registers. Constructing it does nothing but store its one argument.
 *
 * The legacy SpecialSitemapsModule and the standalone registration of the output (Output::register()) and of the robots.txt filter (SpecialDiscovery::register()) stay as they are, for callers that have no shared router.
 */
final class RoutedSpecialSitemapsModule implements Module {

	/**
	 * The one message of every refusal.
	 */
	private const UNAVAILABLE = 'The routed special sitemap bindings are unavailable.';

	/**
	 * Creates the module.
	 *
	 * @param Closure $bindings_ready Returns true when the shared routed bindings exist and the graph is on its own site; nothing else counts.
	 *
	 * @phpstan-param Closure(): mixed $bindings_ready
	 */
	public function __construct( private readonly Closure $bindings_ready ) {
	}

	/**
	 * The stable id of the module.
	 */
	public function id(): string {
		return Names::MODULE;
	}

	/**
	 * The module needs no other module.
	 *
	 * @return string[]
	 */
	public function dependencies(): array {
		return array();
	}

	/**
	 * Asks whether the shared routed bindings exist; registers nothing, outputs nothing and writes nothing. Every call asks again.
	 *
	 * @throws RuntimeException With a fixed message when the answer is anything but the boolean true, or when the closure throws (its own message and the exception itself are not kept).
	 */
	public function register(): void {
		$ready = false;

		try {
			$ready = ( $this->bindings_ready )();
		} catch ( Throwable ) {
			$ready = false;
		}

		if ( true !== $ready ) {
			$error = new RuntimeException( self::UNAVAILABLE );

			throw $error;
		}
	}
}
