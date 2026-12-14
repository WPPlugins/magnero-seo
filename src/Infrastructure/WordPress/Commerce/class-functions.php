<?php
/**
 * The one door to the functions, constants and objects of optional shop plugins.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Commerce;

use Closure;
use Throwable;

/**
 * The one door to functions, constants and objects of optional shop plugins, called by name so nothing depends on them at load time.
 * An absent function or method, and anything that throws, answers null. Without an argument it uses the real PHP and WordPress; with a
 * stand-in table (functions, constants, classes) it answers only from the table, for tests.
 *
 * monitor() runs one read of this door under a per-instance scope: every operation of the door inside it is bracketed by the caller's allow check, and
 * anything that throws, re-enters the door or is refused by the check makes the whole read unknown for good (no later operation reaches a shop plugin).
 * The scope sees the operations of this door only, not what a shop plugin does inside them, and it claims no atomicity. Outside it nothing changes.
 */
final class Functions {

	/**
	 * Whether a monitor() is running on this door.
	 *
	 * @var bool
	 */
	private bool $monitoring = false;

	/**
	 * Whether the running monitor() can no longer vouch for what it read.
	 *
	 * @var bool
	 */
	private bool $unknown = false;

	/**
	 * Whether an operation of the door (or the check around the read) is running inside the monitor.
	 *
	 * @var bool
	 */
	private bool $operating = false;

	/**
	 * The caller's check of the running monitor().
	 *
	 * @var Closure|null
	 */
	private ?Closure $allow = null;

	/**
	 * Creates the door.
	 *
	 * @param array{functions?: array<string, callable>, constants?: array<string, mixed>, classes?: string[]}|null $stand_in A table that replaces the real world, or null.
	 */
	public function __construct( private readonly ?array $stand_in = null ) {
	}

	/**
	 * Whether a function exists.
	 *
	 * @param string $name Function name.
	 */
	public function has( string $name ): bool {
		if ( $this->monitoring ) {
			return true === $this->scoped( fn (): bool => null === $this->stand_in ? function_exists( $name ) : isset( $this->stand_in['functions'][ $name ] ), false );
		}

		return null === $this->stand_in ? function_exists( $name ) : isset( $this->stand_in['functions'][ $name ] );
	}

	/**
	 * Calls a function; null when it does not exist or throws.
	 *
	 * @param string            $name Function name.
	 * @param array<int, mixed> $args The arguments.
	 */
	public function call( string $name, array $args = array() ): mixed {
		if ( $this->monitoring ) {
			return $this->scoped( fn (): mixed => $this->call_uncaught( $name, $args ), null );
		}

		try {
			if ( null !== $this->stand_in ) {
				$function = $this->stand_in['functions'][ $name ] ?? null;

				return is_callable( $function ) ? $function( ...$args ) : null;
			}

			return function_exists( $name ) ? call_user_func_array( $name, $args ) : null;
		} catch ( Throwable ) {
			return null;
		}
	}

	/**
	 * The value of a constant, null when it is not defined.
	 *
	 * @param string $name Constant name.
	 */
	public function constant( string $name ): mixed {
		if ( $this->monitoring ) {
			return $this->scoped( fn (): mixed => null !== $this->stand_in ? ( $this->stand_in['constants'][ $name ] ?? null ) : ( defined( $name ) ? constant( $name ) : null ), null );
		}

		if ( null !== $this->stand_in ) {
			return $this->stand_in['constants'][ $name ] ?? null;
		}

		return defined( $name ) ? constant( $name ) : null;
	}

	/**
	 * Whether a class is loaded.
	 *
	 * @param string $name Class name.
	 */
	public function has_class( string $name ): bool {
		if ( $this->monitoring ) {
			return true === $this->scoped( fn (): bool => null === $this->stand_in ? class_exists( $name, false ) : in_array( $name, $this->stand_in['classes'] ?? array(), true ), false );
		}

		return null === $this->stand_in ? class_exists( $name, false ) : in_array( $name, $this->stand_in['classes'] ?? array(), true );
	}

	/**
	 * Calls a method of an object; null when the target is no object, has no such method or the call throws.
	 *
	 * @param mixed             $target The object.
	 * @param string            $name   Method name.
	 * @param array<int, mixed> $args   The arguments.
	 */
	public static function method( mixed $target, string $name, array $args = array() ): mixed {
		if ( ! is_object( $target ) || ! method_exists( $target, $name ) ) {
			return null;
		}

		try {
			return call_user_func_array( array( $target, $name ), $args );
		} catch ( Throwable ) {
			return null;
		}
	}

	/**
	 * Runs one read under this door's scope and says whether it can be vouched for.
	 *
	 * The caller's allow is asked before the read, around every operation of the door and after the read, and each time it must answer the literal true. A monitor started inside a monitor, an operation started
	 * inside an operation, a refusal, and anything thrown (the message is never kept) make the read unknown for good: no later operation reaches a shop plugin, and the value is then null. The state is restored
	 * when the read ends, whatever happened, and holds no value, name or exception of a shop plugin.
	 *
	 * @param Closure $read  The read; its return value is handed back only when the read is known.
	 * @param Closure $allow The caller's check; the read may continue only while it answers the literal true.
	 * @return array{known: bool, value: mixed}
	 */
	public function monitor( Closure $read, Closure $allow ): array {
		if ( $this->monitoring ) {
			$this->unknown = true;

			return array(
				'known' => false,
				'value' => null,
			);
		}

		$this->monitoring = true;
		$this->unknown    = false;
		$this->operating  = false;
		$this->allow      = $allow;
		$value            = null;

		try {
			if ( $this->checked() ) {
				$value = $read();

				if ( ! $this->unknown ) {
					$this->checked();
				}
			}
		} catch ( Throwable ) {
			$this->unknown = true;
		} finally {
			$known            = ! $this->unknown;
			$this->monitoring = false;
			$this->unknown    = false;
			$this->operating  = false;
			$this->allow      = null;
		}

		return array(
			'known' => $known,
			'value' => $known ? $value : null,
		);
	}

	/**
	 * Calls a method of an object through this door.
	 *
	 * Outside a monitor it is the static method(): null when the target is no object, has no such method or the call throws. Inside one the method is called without catching here, so the monitor sees
	 * the failure, marks the read unknown and answers null; a missing method stays an ordinary null.
	 *
	 * @param mixed             $target The object.
	 * @param string            $name   Method name.
	 * @param array<int, mixed> $args   The arguments.
	 */
	public function invoke( mixed $target, string $name, array $args = array() ): mixed {
		if ( ! $this->monitoring ) {
			return self::method( $target, $name, $args );
		}

		return $this->scoped( fn (): mixed => $this->method_uncaught( $target, $name, $args ), null );
	}

	/**
	 * One operation of the door inside a monitor: asks allow before and after, and turns a refusal, a re-entry or a throw into unknown and the fallback.
	 *
	 * @param Closure $operation The operation, which may throw.
	 * @param mixed   $fallback  The answer of a refused or failed operation.
	 */
	private function scoped( Closure $operation, mixed $fallback ): mixed {
		if ( $this->unknown ) {
			return $fallback;
		}

		if ( $this->operating ) {
			$this->unknown = true;

			return $fallback;
		}

		$this->operating = true;
		$value           = $fallback;

		try {
			if ( $this->asked() ) {
				$value = $operation();
			}
		} catch ( Throwable ) {
			$this->unknown = true;
		}

		try {
			if ( ! $this->unknown ) {
				$this->asked();
			}
		} finally {
			$this->operating = false;
		}

		return $this->unknown ? $fallback : $value;
	}

	/**
	 * Asks allow with the operation latch held; a refusal or a throw makes the read unknown.
	 *
	 * @phpstan-impure
	 */
	private function checked(): bool {
		$this->operating = true;

		try {
			return $this->asked();
		} finally {
			$this->operating = false;
		}
	}

	/**
	 * Asks the caller's allow once: true only for its literal true; otherwise, or when it throws, the read becomes unknown.
	 *
	 * @phpstan-impure
	 */
	private function asked(): bool {
		try {
			$allowed = null !== $this->allow && true === ( $this->allow )();
		} catch ( Throwable ) {
			$allowed = false;
		}

		if ( ! $allowed ) {
			$this->unknown = true;
		}

		return $allowed && ! $this->unknown;
	}

	/**
	 * Calls a function by name without catching: null when the function does not exist.
	 *
	 * @param string            $name Function name.
	 * @param array<int, mixed> $args The arguments.
	 */
	private function call_uncaught( string $name, array $args ): mixed {
		if ( null !== $this->stand_in ) {
			$function = $this->stand_in['functions'][ $name ] ?? null;

			return is_callable( $function ) ? $function( ...$args ) : null;
		}

		return function_exists( $name ) ? call_user_func_array( $name, $args ) : null;
	}

	/**
	 * Calls a method of an object without catching: null when the target is no object or has no such method.
	 *
	 * @param mixed             $target The object.
	 * @param string            $name   Method name.
	 * @param array<int, mixed> $args   The arguments.
	 */
	private function method_uncaught( mixed $target, string $name, array $args ): mixed {
		if ( ! is_object( $target ) || ! method_exists( $target, $name ) ) {
			return null;
		}

		return call_user_func_array( array( $target, $name ), $args );
	}
}
