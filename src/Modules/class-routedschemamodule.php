<?php
/**
 * The routed schema module: the registry entry of the shared routed schema output.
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
 * Stands for the schema output (the JSON-LD script of the head and the shortcode of the advanced entries) in the module registry while the callbacks for it
 * already exist once for the whole request, shared by every site. Registering it installs nothing: it only proves, through the readiness closure it was
 * given, that those shared routed bindings exist. It has the id "schema", depends on no other module and keeps every switch the legacy SchemaModule had,
 * because the registry still decides from the stored "schema" switch whether it registers. Constructing it does nothing but store its one argument.
 *
 * The legacy SchemaModule and the standalone registration of the head output and of the shortcode stay as they are, for callers that have no shared router.
 */
final class RoutedSchemaModule implements Module {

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
		return 'schema';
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
			throw new RuntimeException( 'The routed schema bindings are unavailable.' );
		}

		if ( true !== $ready ) {
			throw new RuntimeException( 'The routed schema bindings are unavailable.' );
		}
	}
}
