<?php
/**
 * The all-languages scope of WPML, opened and closed around one query.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Multilingual;

use Closure;
use MagneroSEO\Domain\Multilingual\Language;
use MagneroSEO\Domain\Multilingual\Prefs;
use RuntimeException;
use Throwable;

/**
 * Runs a query callback with WPML's "all languages" scope open WHILE the callback runs, through the documented action "wpml_switch_language" and nothing else, and leaves no global state behind
 * whatever the callback does (a return, an exception). Polylang does not need it: its scope is a query argument.
 *
 * The documented contract differs between the WPML versions, so the guard has two ways, chosen by the version of the plugin and never mixed:
 *
 *  - STACK (5.0 and later): every opening is a new level of a stack and is closed by switching with null. The guard opens once ("all") and closes once (null) in a finally block, so nested guards
 *    close level by level. Calling the action with the old language NAME is NOT a restore in this version: it opens another scope, so it is never done;
 *  - RESTORE (before 5.0): there is no stack, the scope is put back by switching to the language that was current before. The guard reads that language first; when it cannot be read it does not
 *    open the scope at all (it throws) rather than leave the site switched;
 *  - UNSUPPORTED (a version that is not a version string): the all-languages scope is refused (it throws and the callback is not run).
 *
 * The request scope needs no switching: the callback just runs. The scope is never opened inside pre_get_posts or any hook: the callers wrap the whole run of the query.
 */
final class ScopeGuard {

	public const STACK       = 'stack';
	public const RESTORE     = 'restore';
	public const UNSUPPORTED = 'unsupported';

	/**
	 * Creates the guard. Nothing is read here: a closure is never called by the constructor.
	 *
	 * The mode is either a fixed text (STACK, RESTORE or UNSUPPORTED; any other text is kept as given and is refused by run()), or a closure that gives the mode when it is asked. The closure exists for
	 * the one moment the product is composed: the plugin file is loaded before WPML may have defined its version, so a mode taken from the version at that moment could be "unsupported" for ever. The
	 * closure is called without arguments, never at construction, never for the scope of the request, never for a scope that is not one of the two, and (for the scope of every language) exactly once
	 * for each run(), which fixes the way of that run: the way back is the one that was taken when the run began, whatever the closure says later. Nothing is memoised between runs, so a version that
	 * was not there at one run and is there at the next one is used at the next. A closure that throws, or gives anything but STACK or RESTORE, is UNSUPPORTED. This is written from the documented
	 * contracts of the action and says nothing about a real WPML.
	 *
	 * @param Functions      $functions The counted door to WPML.
	 * @param string|Closure $mode      STACK, RESTORE or UNSUPPORTED as a text, or a closure that gives one of them.
	 *
	 * @phpstan-param string|(Closure(): mixed) $mode
	 */
	public function __construct( private readonly Functions $functions, private readonly string|Closure $mode ) {
	}

	/**
	 * The mode for a WPML version.
	 *
	 * @param mixed $version The value of the version constant of WPML.
	 */
	public static function mode_for( mixed $version ): string {
		if ( ! is_string( $version ) || 1 !== preg_match( '/\A([0-9]+(?:\.[0-9]+){1,3})(?:[-+][0-9A-Za-z.-]+)?\z/D', $version, $found ) ) {
			return self::UNSUPPORTED;
		}

		// Only the numbers decide, padded to three parts so that "5.0" is "5.0.0" (version_compare() reads a missing part as lower).
		$numbers = $found[1] . str_repeat( '.0', max( 0, 2 - substr_count( $found[1], '.' ) ) );

		return version_compare( $numbers, '5.0.0', '>=' ) ? self::STACK : self::RESTORE;
	}

	/**
	 * The mode of this guard now. A fixed text is given back exactly as it was given (an unknown one included: run() refuses it). A closure is called at each call of this method (no memo) and
	 * its answer is STACK or RESTORE when it gave exactly that; a closure that throws, or gave anything else, is UNSUPPORTED.
	 */
	public function mode(): string {
		if ( ! $this->mode instanceof Closure ) {
			return $this->mode;
		}

		try {
			$mode = ( $this->mode )();
		} catch ( Throwable ) {
			return self::UNSUPPORTED;
		}

		return self::STACK === $mode || self::RESTORE === $mode ? $mode : self::UNSUPPORTED;
	}

	/**
	 * Runs the callback with the scope open while it runs.
	 *
	 * @param string  $scope Prefs::SCOPE_REQUEST or Prefs::SCOPE_ALL.
	 * @param Closure $query The callback; its answer is handed back.
	 *
	 * @throws RuntimeException When the all-languages scope cannot be opened safely (the callback is not run).
	 */
	public function run( string $scope, Closure $query ): mixed {
		if ( Prefs::SCOPE_REQUEST === $scope ) {
			return $query();
		}

		if ( Prefs::SCOPE_ALL !== $scope ) {
			throw new RuntimeException( 'The scope is not one of the two the layer knows.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A fixed message, never printed as markup.
		}

		// The way of this run is taken once, here, and kept in a variable: the stack or the restore below never ask again, so a mode that changes while the query runs cannot change the way back.
		return match ( $this->mode() ) {
			self::STACK => $this->stacked( $query ),
			self::RESTORE => $this->restored( $query ),
			default => throw new RuntimeException( 'The all-languages scope is not available for this version.' ), // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A fixed message, never printed as markup.
		};
	}

	/**
	 * WPML 5.0 and later: one opening, one closing with null, whatever the callback does.
	 *
	 * @param Closure $query The callback.
	 */
	private function stacked( Closure $query ): mixed {
		$this->functions->action( 'wpml_switch_language', array( 'all' ) );

		try {
			return $query();
		} finally {
			$this->functions->action( 'wpml_switch_language', array( null ) );
		}
	}

	/**
	 * WPML before 5.0: switch to all languages and put the language that was current back, whatever the callback does.
	 *
	 * @param Closure $query The callback.
	 *
	 * @throws RuntimeException When the current language cannot be read, so it could not be put back.
	 */
	private function restored( Closure $query ): mixed {
		$previous = $this->functions->filter( 'wpml_current_language', null );

		if ( ! Language::is_slug( $previous ) ) {
			throw new RuntimeException( 'The current language cannot be read, so it could not be put back.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A fixed message, never printed as markup.
		}

		$this->functions->action( 'wpml_switch_language', array( 'all' ) );

		try {
			return $query();
		} finally {
			$this->functions->action( 'wpml_switch_language', array( $previous ) );
		}
	}
}
