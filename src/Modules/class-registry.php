<?php
/**
 * Registry of the plugin modules: validates them, orders them by dependency and registers each one once.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Modules;

use InvalidArgumentException;
use MagneroSEO\Contracts\Module;
use Throwable;

/**
 * Takes a fixed list of modules, checks it as a whole, and later registers every module that can run, each
 * once, dependencies first. It does not call WordPress, the database or the network, finds no modules by
 * itself and has no way to add one after construction.
 *
 * The constructor reads id() and dependencies() once and never calls register(). Anything wrong with the list
 * (bad or repeated ids, bad dependency lists, more than 64 modules or 64 dependencies, overrides for unknown
 * modules or without a real boolean) throws an InvalidArgumentException before any module can run.
 *
 * A module that is not enabled is switched off; everything is enabled unless an override says false. For a
 * module that cannot run, status() gives the first reason of this list that applies:
 *
 * 1. disabled: switched off by an override.
 * 2. missing_dependency: a direct dependency is not part of the registry.
 * 3. disabled_dependency: a direct dependency is switched off.
 * 4. dependency_cycle: the module is part of a dependency cycle among the enabled modules (a disabled module
 *    is never part of one).
 * 5. blocked_dependency: a dependency cannot run or failed to register; this is also what a module outside a
 *    cycle gets for leaning on a cycle member.
 *
 * Failures that depend on running code only exist after boot(): registration_failed for the module whose
 * register() threw, and blocked_dependency for everything that leans on it. A thrown message is never kept.
 * What a failing register() had already changed is not rolled back; the registry has no way to undo it.
 *
 * activate_ready() registers only a selection of the modules that can run, with the same rules; boot() later
 * registers the rest, once. A module is never registered twice, and a run of registrations asked for from inside
 * a register() callback changes nothing.
 */
final class Registry {

	/**
	 * Most modules a registry takes.
	 */
	public const MAX_MODULES = 64;

	/**
	 * Most different dependencies a module may name.
	 */
	public const MAX_DEPENDENCIES = 64;

	/**
	 * Longest module id.
	 */
	public const MAX_ID_LENGTH = 64;

	/**
	 * A valid module can run and boot() has not reached it yet.
	 */
	public const READY = 'ready';

	/**
	 * The registration returned.
	 */
	public const REGISTERED = 'registered';

	/**
	 * The module is switched off.
	 */
	public const DISABLED = 'disabled';

	/**
	 * A direct dependency is not part of the registry.
	 */
	public const MISSING_DEPENDENCY = 'missing_dependency';

	/**
	 * A direct dependency is switched off.
	 */
	public const DISABLED_DEPENDENCY = 'disabled_dependency';

	/**
	 * The module is part of a dependency cycle.
	 */
	public const DEPENDENCY_CYCLE = 'dependency_cycle';

	/**
	 * A dependency cannot run or failed to register.
	 */
	public const BLOCKED_DEPENDENCY = 'blocked_dependency';

	/**
	 * The registration threw an exception or an error.
	 */
	public const REGISTRATION_FAILED = 'registration_failed';

	/**
	 * Valid module id: lowercase letters and digits in groups separated by single hyphens, starting with a
	 * letter. The D modifier keeps "$" from matching before a trailing newline.
	 */
	private const ID_PATTERN = '/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/D';

	/**
	 * The modules by id, in id order.
	 *
	 * @var array<string, Module>
	 */
	private array $modules = array();

	/**
	 * The dependencies each module declared, by id, in the declared order.
	 *
	 * @var array<string, string[]>
	 */
	private array $dependencies = array();

	/**
	 * Whether each module is switched on, by id.
	 *
	 * @var array<string, bool>
	 */
	private array $enabled = array();

	/**
	 * Why each module is or is not running, by id.
	 *
	 * @var array<string, string>
	 */
	private array $reasons = array();

	/**
	 * Whether boot() was entered. It is set before the first callback, so a callback that boots again finds it.
	 *
	 * @var bool
	 */
	private bool $booted = false;

	/**
	 * Whether a run of registrations (boot() or activate_ready()) is under way. It is set before the first callback
	 * and cleared when the run ends, so a callback that asks for another run finds it taken and changes nothing.
	 *
	 * @var bool
	 */
	private bool $running = false;

	/**
	 * Validates the whole input and works out which modules can run. No module is registered here.
	 *
	 * @param Module[]            $modules List of the modules, at most 64.
	 * @param array<string, bool> $enabled Overrides by module id; a module that is not named is enabled.
	 * @throws InvalidArgumentException When the modules or the overrides are not valid.
	 */
	public function __construct( array $modules, array $enabled = array() ) {
		$this->read_modules( $modules );
		$this->read_overrides( $enabled );
		$this->classify();
	}

	/**
	 * Registers the modules that can run. At every step the smallest id among the modules whose dependencies
	 * all registered goes next. A module whose register() throws is marked failed and the rest carry on; what
	 * is left when nothing more can start leans on a failure and is blocked. Booting again does nothing.
	 */
	public function boot(): void {
		// A boot asked from inside a run of registrations (also a partial one) is refused before the booted flag is
		// touched, so it cannot use up the boot that is still to come.
		if ( $this->booted || $this->running ) {
			return;
		}

		// Closed before any callback runs: a callback that boots this registry again finds it taken.
		$this->booted = true;

		$this->run( null );
	}

	/**
	 * Registers only the selected modules that are ready, at every step the smallest selected id whose dependencies
	 * all registered. A selected module that is not ready (switched off, blocked, registered or failed already) is
	 * left as it is and never retried; no module outside the selection is called. A selected module that leans on
	 * a ready module outside the selection waits and stays ready, and a later call or boot() registers it. One
	 * that leans on a module that failed or is blocked becomes blocked, as do the selected modules leaning on it.
	 * A failing register() is kept as a failed registration without its message. This does not use up boot(): the
	 * modules that are still ready register there, once. A call from inside a running registration changes nothing.
	 *
	 * @param array<array-key, mixed> $ids List of at most 64 different ids of modules in this registry.
	 * @throws InvalidArgumentException When the selection is not valid; nothing was registered then.
	 */
	public function activate_ready( array $ids ): void {
		$selected = $this->read_selection( $ids );

		if ( $this->running ) {
			return;
		}

		$this->run( $selected );
	}

	/**
	 * What became of every module, by id in id order. Before boot() a module that can run is ready and not
	 * active; a module is active only once its register() returned.
	 *
	 * @return array<string, array{enabled: bool, active: bool, reason: string, dependencies: string[]}>
	 */
	public function status(): array {
		$status = array();

		foreach ( $this->reasons as $id => $reason ) {
			$status[ $id ] = array(
				'enabled'      => $this->enabled[ $id ],
				'active'       => self::REGISTERED === $reason,
				'reason'       => $reason,
				'dependencies' => $this->dependencies[ $id ],
			);
		}

		return $status;
	}

	/**
	 * Checks a selection of module ids before anything runs.
	 *
	 * @param array<array-key, mixed> $ids The selection as given.
	 * @return array<string, true> The selected ids as keys.
	 * @throws InvalidArgumentException When it is not a list of at most 64 different ids of modules in the registry.
	 */
	private function read_selection( array $ids ): array {
		if ( ! array_is_list( $ids ) || count( $ids ) > self::MAX_MODULES ) {
			throw new InvalidArgumentException( 'The selection must be a list of at most 64 different ids of modules in the registry.' );
		}

		$selected = array();

		foreach ( $ids as $id ) {
			if ( ! is_string( $id ) || ! isset( $this->modules[ $id ] ) || isset( $selected[ $id ] ) ) {
				throw new InvalidArgumentException( 'The selection must be a list of at most 64 different ids of modules in the registry.' );
			}

			$selected[ $id ] = true;
		}

		return $selected;
	}

	/**
	 * Registers the ready modules of the selection (all of them when it is null) once, dependencies first. The
	 * running flag is set before the first callback and always cleared, so nothing that a callback asks for can
	 * register a module twice.
	 *
	 * @param array<string, true>|null $selected Selected ids as keys, or null for every ready module.
	 */
	private function run( ?array $selected ): void {
		$this->running = true;

		try {
			$pending = array();

			foreach ( $this->reasons as $id => $reason ) {
				if ( self::READY === $reason && ( null === $selected || isset( $selected[ $id ] ) ) ) {
					$pending[] = $id;
				}
			}

			while ( array() !== $pending ) {
				$next = $this->next_to_register( $pending );

				if ( null === $next ) {
					break;
				}

				$pending = array_values( array_diff( $pending, array( $next ) ) );

				try {
					$this->modules[ $next ]->register();
				} catch ( Throwable ) {
					$this->reasons[ $next ] = self::REGISTRATION_FAILED;

					continue;
				}

				$this->reasons[ $next ] = self::REGISTERED;
			}

			$this->settle_leftovers( $pending, null === $selected );
		} finally {
			$this->running = false;
		}
	}

	/**
	 * Settles the modules that could not start. A full run is final: every one of them leans on a failure and is
	 * blocked. A partial run blocks only those that lean, directly or through other leftovers of the selection, on
	 * a module that failed or is blocked; the ones that wait for a ready module outside the selection stay ready.
	 *
	 * @param string[] $pending Ids that did not start.
	 * @param bool     $final   Whether nothing can start later.
	 */
	private function settle_leftovers( array $pending, bool $final ): void {
		if ( $final ) {
			foreach ( $pending as $id ) {
				$this->reasons[ $id ] = self::BLOCKED_DEPENDENCY;
			}

			return;
		}

		// Each pass settles one more level of the chain, so the loop ends after at most one pass per leftover.
		do {
			$changed = false;

			foreach ( $pending as $key => $id ) {
				foreach ( $this->dependencies[ $id ] as $dependency ) {
					if ( self::REGISTRATION_FAILED === $this->reasons[ $dependency ] || self::BLOCKED_DEPENDENCY === $this->reasons[ $dependency ] ) {
						$this->reasons[ $id ] = self::BLOCKED_DEPENDENCY;

						unset( $pending[ $key ] );

						$changed = true;

						break;
					}
				}
			}
		} while ( $changed );
	}

	/**
	 * Reads and checks every module once and keeps them by id in id order.
	 *
	 * @param array<array-key, mixed> $modules The module list as given.
	 * @throws InvalidArgumentException When the list or one of its modules is not valid.
	 */
	private function read_modules( array $modules ): void {
		if ( ! array_is_list( $modules ) || count( $modules ) > self::MAX_MODULES ) {
			throw new InvalidArgumentException( 'The modules must be a list of at most 64 modules.' );
		}

		$found = array();
		$needs = array();

		foreach ( $modules as $module ) {
			if ( ! $module instanceof Module ) {
				throw new InvalidArgumentException( 'Every entry of the module list must be a module.' );
			}

			$id = $module->id();

			if ( ! self::is_id( $id ) ) {
				throw new InvalidArgumentException( 'A module id must be 1 to 64 ASCII characters: lowercase letters and digits in groups separated by single hyphens, starting with a letter.' );
			}

			if ( isset( $found[ $id ] ) ) {
				throw new InvalidArgumentException( 'A module id may be used only once.' );
			}

			$found[ $id ] = $module;
			$needs[ $id ] = self::read_dependencies( $module->dependencies() );
		}

		ksort( $found, SORT_STRING );
		ksort( $needs, SORT_STRING );

		$this->modules      = $found;
		$this->dependencies = $needs;
	}

	/**
	 * Checks the dependency list of one module and returns it unchanged.
	 *
	 * @param array<array-key, mixed> $dependencies What dependencies() returned.
	 * @return string[]
	 * @throws InvalidArgumentException When the list is not a list of at most 64 different valid ids.
	 */
	private static function read_dependencies( array $dependencies ): array {
		if ( ! array_is_list( $dependencies ) || count( $dependencies ) > self::MAX_DEPENDENCIES ) {
			throw new InvalidArgumentException( 'The dependencies of a module must be a list of at most 64 ids.' );
		}

		$checked = array();

		foreach ( $dependencies as $dependency ) {
			if ( ! is_string( $dependency ) || ! self::is_id( $dependency ) ) {
				throw new InvalidArgumentException( 'Every dependency must be a valid module id.' );
			}

			if ( in_array( $dependency, $checked, true ) ) {
				throw new InvalidArgumentException( 'A module may name each dependency only once.' );
			}

			$checked[] = $dependency;
		}

		return $checked;
	}

	/**
	 * Checks the overrides and settles whether every module is enabled.
	 *
	 * @param array<array-key, mixed> $enabled The overrides as given.
	 * @throws InvalidArgumentException When an override is for a module that is not there or is not a boolean.
	 */
	private function read_overrides( array $enabled ): void {
		foreach ( $enabled as $id => $value ) {
			if ( ! is_string( $id ) || ! isset( $this->modules[ $id ] ) || ! is_bool( $value ) ) {
				throw new InvalidArgumentException( 'The overrides must map ids of modules in the registry to true or false.' );
			}
		}

		foreach ( array_keys( $this->modules ) as $id ) {
			$this->enabled[ $id ] = false !== ( $enabled[ $id ] ?? true );
		}
	}

	/**
	 * Works out, before anything runs, which modules can run and why the others cannot.
	 */
	private function classify(): void {
		$cyclic  = $this->cycle_members();
		$reasons = array();

		foreach ( array_keys( $this->modules ) as $id ) {
			$reasons[ $id ] = $this->direct_reason( $id, $cyclic );
		}

		// What is left leans, directly or through others, on a module that cannot run. Each pass settles one
		// more level, so the loop ends after at most one pass per module.
		do {
			$changed = false;

			foreach ( $reasons as $id => $reason ) {
				if ( null !== $reason ) {
					continue;
				}

				foreach ( $this->dependencies[ $id ] as $dependency ) {
					if ( null !== $reasons[ $dependency ] ) {
						$reasons[ $id ] = self::BLOCKED_DEPENDENCY;
						$changed        = true;

						break;
					}
				}
			}
		} while ( $changed );

		foreach ( $reasons as $id => $reason ) {
			$this->reasons[ $id ] = $reason ?? self::READY;
		}
	}

	/**
	 * The first reason of the documented order that can be told from the module itself and its direct
	 * dependencies, or null when none applies (it may still be blocked by a dependency further down).
	 *
	 * @param string              $id     Module id.
	 * @param array<string, bool> $cyclic The enabled modules that are part of a dependency cycle.
	 */
	private function direct_reason( string $id, array $cyclic ): ?string {
		if ( ! $this->enabled[ $id ] ) {
			return self::DISABLED;
		}

		$has_disabled = false;

		foreach ( $this->dependencies[ $id ] as $dependency ) {
			if ( ! isset( $this->enabled[ $dependency ] ) ) {
				return self::MISSING_DEPENDENCY;
			}

			if ( ! $this->enabled[ $dependency ] ) {
				$has_disabled = true;
			}
		}

		if ( $has_disabled ) {
			return self::DISABLED_DEPENDENCY;
		}

		return isset( $cyclic[ $id ] ) ? self::DEPENDENCY_CYCLE : null;
	}

	/**
	 * The enabled modules that can reach themselves through the enabled modules they depend on. Disabled
	 * modules and dependencies that are not in the registry are not part of the graph.
	 *
	 * @return array<string, bool>
	 */
	private function cycle_members(): array {
		$members = array();

		foreach ( array_keys( $this->modules ) as $id ) {
			if ( $this->enabled[ $id ] && $this->reaches_itself( $id ) ) {
				$members[ $id ] = true;
			}
		}

		return $members;
	}

	/**
	 * Whether the walk along the enabled dependencies of an enabled module comes back to the module. Every
	 * module is expanded at most once, so the walk ends.
	 *
	 * @param string $start Module id.
	 */
	private function reaches_itself( string $start ): bool {
		$seen     = array();
		$frontier = $this->enabled_dependencies( $start );

		while ( array() !== $frontier ) {
			$next = array();

			foreach ( $frontier as $id ) {
				if ( $id === $start ) {
					return true;
				}

				if ( isset( $seen[ $id ] ) ) {
					continue;
				}

				$seen[ $id ] = true;
				$next        = array_merge( $next, $this->enabled_dependencies( $id ) );
			}

			$frontier = $next;
		}

		return false;
	}

	/**
	 * The dependencies of a module that are in the registry and enabled.
	 *
	 * @param string $id Module id.
	 * @return string[]
	 */
	private function enabled_dependencies( string $id ): array {
		$found = array();

		foreach ( $this->dependencies[ $id ] as $dependency ) {
			if ( true === ( $this->enabled[ $dependency ] ?? false ) ) {
				$found[] = $dependency;
			}
		}

		return $found;
	}

	/**
	 * The smallest id among the pending modules whose dependencies have all registered, or null when there
	 * is none.
	 *
	 * @param string[] $pending Ids still to register, in id order.
	 */
	private function next_to_register( array $pending ): ?string {
		foreach ( $pending as $id ) {
			$ready = true;

			foreach ( $this->dependencies[ $id ] as $dependency ) {
				if ( self::REGISTERED !== $this->reasons[ $dependency ] ) {
					$ready = false;

					break;
				}
			}

			if ( $ready ) {
				return $id;
			}
		}

		return null;
	}

	/**
	 * Whether a string is a valid module id.
	 *
	 * @param string $id Candidate id.
	 */
	private static function is_id( string $id ): bool {
		return strlen( $id ) <= self::MAX_ID_LENGTH && 1 === preg_match( self::ID_PATTERN, $id );
	}
}
