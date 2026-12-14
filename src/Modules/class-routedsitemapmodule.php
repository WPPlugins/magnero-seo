<?php
/**
 * The routed sitemap module: the registry entry of the shared routed sitemap output.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Modules;

use Closure;
use MagneroSEO\Contracts\Module;
use RuntimeException;
use Throwable;

/**
 * Stands for the standard sitemap family (the XML request, the core sitemap switch, the robots.txt line, the HTML shortcode and the invalidation of the kept lists by meta changes) in the module registry while the
 * callbacks for it already exist once for the whole request, shared by every site. Registering it installs nothing: it only proves, through the readiness closure it was given, that those shared routed bindings exist.
 * It has the id "sitemap", depends on no other module and keeps every switch the legacy SitemapModule had, because the registry still decides from the stored "sitemap" switch whether it registers. Constructing it does
 * nothing but store its one argument.
 *
 * The legacy SitemapModule and the standalone registration of the XML output, of the keeper of the kept lists and of the shortcode stay as they are, for callers that have no shared router.
 */
final class RoutedSitemapModule implements Module {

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
		return 'sitemap';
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
	 * @throws RuntimeException With a fixed message when the answer is anything but the boolean true, or when the closure throws (its own message is not kept).
	 */
	public function register(): void {
		try {
			$ready = ( $this->bindings_ready )();
		} catch ( Throwable ) {
			throw new RuntimeException( 'The routed sitemap bindings are unavailable.' );
		}

		if ( true !== $ready ) {
			throw new RuntimeException( 'The routed sitemap bindings are unavailable.' );
		}
	}
}
