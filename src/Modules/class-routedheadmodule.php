<?php
/**
 * The routed head module: the registry entry of the metadata or social half of the shared routed head output.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Modules;

use Closure;
use InvalidArgumentException;
use LogicException;
use MagneroSEO\Contracts\Module;

/**
 * Stands for the metadata or the social half of the head output in the module registry while the callbacks for it
 * already exist once for the whole request, shared by every site. Registering it installs nothing: it only
 * proves, through the readiness closure it was given, that those shared routed bindings exist. It stands alone
 * and depends on no other module. Constructing it does nothing but store its two arguments.
 */
final class RoutedHeadModule implements Module {

	/**
	 * The ids a routed head module can have.
	 */
	private const IDS = array( 'metadata', 'social' );

	/**
	 * Creates the module.
	 *
	 * @param string  $id             Either "metadata" or "social".
	 * @param Closure $bindings_ready Returns true when the shared routed bindings exist; nothing else counts.
	 * @throws InvalidArgumentException When the id is not "metadata" or "social".
	 */
	public function __construct( private readonly string $id, private readonly Closure $bindings_ready ) {
		if ( ! in_array( $id, self::IDS, true ) ) {
			throw new InvalidArgumentException( 'A routed head module is either the metadata or the social module.' );
		}
	}

	/**
	 * The stable id of the module.
	 */
	public function id(): string {
		return $this->id;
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
	 * Asks whether the shared routed bindings exist; registers nothing, outputs nothing and writes nothing.
	 *
	 * @throws LogicException When the answer is anything but the boolean true.
	 */
	public function register(): void {
		if ( true !== ( $this->bindings_ready )() ) {
			throw new LogicException( 'The routed head bindings are unavailable.' );
		}
	}
}
