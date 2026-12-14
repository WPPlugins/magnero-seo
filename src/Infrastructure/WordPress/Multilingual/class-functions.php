<?php
/**
 * The one counted door to the documented APIs of the multilingual plugins.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Multilingual;

use LogicException;
use RuntimeException;

/**
 * The only way the multilingual layer touches Polylang, WPML or WordPress for them. Everything is called by name from a CLOSED list, so nothing depends on a plugin at load time, no function name
 * can be built from data, and nothing here reaches into a plugin's inner model (no global object, no eval, no arbitrary callable). A name that is not on its list is a programming error
 * (LogicException); a listed function or hook that is not there is an UNAVAILABLE answer (RuntimeException), which the providers turn into an unresolved identity.
 *
 * There are two kinds of use, counted apart:
 *
 *  - probes (has_function(), constant(), has_class(), did()): the evidence of which plugin is present. They ask PHP only (function_exists, defined, class_exists WITHOUT autoload, did_action) and are
 *    never an API call;
 *  - calls (call(), filter(), action()): the documented functions and hooks of a plugin. Each one is counted by name BEFORE it runs, so an attempt that throws is counted too. "Off, absent,
 *    conflict, unavailable: no provider API call" is proved by calls() being empty.
 *
 * Without a table it uses the real PHP and WordPress. With a stand-in table it answers only from the table, for tests: functions, filters, actions, constants, classes and the counts of actions.
 */
final class Functions {

	/**
	 * The documented Polylang functions that may be called.
	 */
	public const FUNCTIONS = array( 'pll_get_post_language', 'pll_get_term_language', 'pll_current_language', 'pll_languages_list' );

	/**
	 * The documented Polylang functions that may be called but that a usable Polylang is not required to have for the layer to work (the detector reads FUNCTIONS only): whether Polylang manages
	 * languages for a post type or a taxonomy (api.php: pll_is_translated_post_type() and pll_is_translated_taxonomy(), each answering a boolean), and the home URL of a language (api.php: pll_home_url(),
	 * asked only by RequestHome for the address of a sitemap request; it is no part of the readiness of Polylang).
	 */
	public const OPTIONAL_FUNCTIONS = array( 'pll_is_translated_post_type', 'pll_is_translated_taxonomy', 'pll_home_url' );

	/**
	 * The documented WPML filters that may be applied. wpml_active_languages is not listed on purpose: it is only valid after the main query, and the layer does not ask for it.
	 */
	public const FILTERS = array( 'wpml_post_language_details', 'wpml_current_language', 'wpml_element_language_details' );

	/**
	 * The documented WPML actions that may be run.
	 */
	public const ACTIONS = array( 'wpml_switch_language' );

	/**
	 * The constants that may be read.
	 */
	public const CONSTANTS = array( 'POLYLANG_VERSION', 'ICL_SITEPRESS_VERSION' );

	/**
	 * The classes that may be looked for (never autoloaded).
	 */
	public const CLASSES = array( 'SitePress' );

	/**
	 * The actions whose number of runs may be read.
	 */
	public const DID = array( 'pll_model_init' );

	/**
	 * The calls made, by name.
	 *
	 * @var array<string, int>
	 */
	private array $calls = array();

	/**
	 * The number of probes made.
	 *
	 * @var int
	 */
	private int $probes = 0;

	/**
	 * Creates the door.
	 *
	 * @param array{functions?: array<string, callable>, filters?: array<string, callable>, actions?: array<string, callable>, constants?: array<string, mixed>, classes?: list<string>, did?: array<string, int>}|null $stand_in A table that replaces the real world, or null.
	 */
	public function __construct( private readonly ?array $stand_in = null ) {
	}

	/**
	 * Whether a listed function exists. A probe.
	 *
	 * @param string $name Function name (one of FUNCTIONS).
	 *
	 * @throws LogicException When the name is not listed.
	 */
	public function has_function( string $name ): bool {
		self::listed( $name, self::FUNCTIONS );

		++$this->probes;

		return null === $this->stand_in ? function_exists( $name ) : isset( $this->stand_in['functions'][ $name ] );
	}

	/**
	 * The value of a listed constant, null when it is not defined. A probe.
	 *
	 * @param string $name Constant name (one of CONSTANTS).
	 *
	 * @throws LogicException When the name is not listed.
	 */
	public function constant( string $name ): mixed {
		self::listed( $name, self::CONSTANTS );

		++$this->probes;

		if ( null !== $this->stand_in ) {
			return $this->stand_in['constants'][ $name ] ?? null;
		}

		return defined( $name ) ? constant( $name ) : null;
	}

	/**
	 * Whether a listed class is already loaded; it is never autoloaded. A probe.
	 *
	 * @param string $name Class name (one of CLASSES).
	 *
	 * @throws LogicException When the name is not listed.
	 */
	public function has_class( string $name ): bool {
		self::listed( $name, self::CLASSES );

		++$this->probes;

		return null === $this->stand_in ? class_exists( $name, false ) : in_array( $name, $this->stand_in['classes'] ?? array(), true );
	}

	/**
	 * How often a listed action has run. A probe.
	 *
	 * @param string $name Action name (one of DID).
	 *
	 * @throws LogicException When the name is not listed.
	 */
	public function did( string $name ): int {
		self::listed( $name, self::DID );

		++$this->probes;

		return null === $this->stand_in ? did_action( $name ) : (int) ( $this->stand_in['did'][ $name ] ?? 0 );
	}

	/**
	 * Calls a listed Polylang function. Counted before it runs.
	 *
	 * @param string            $name Function name (one of FUNCTIONS or OPTIONAL_FUNCTIONS).
	 * @param array<int, mixed> $args The arguments.
	 *
	 * @throws RuntimeException When the function does not exist. A name that is not listed is a LogicException from the check.
	 */
	public function call( string $name, array $args = array() ): mixed {
		self::listed( $name, array_merge( self::FUNCTIONS, self::OPTIONAL_FUNCTIONS ) );

		$this->count( $name );

		if ( null !== $this->stand_in ) {
			$function = $this->stand_in['functions'][ $name ] ?? null;

			if ( ! is_callable( $function ) ) {
				throw new RuntimeException( 'The function is not available.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A fixed message, never printed as markup.
			}

			return $function( ...$args );
		}

		if ( ! function_exists( $name ) ) {
			throw new RuntimeException( 'The function is not available.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A fixed message, never printed as markup.
		}

		return call_user_func_array( $name, $args );
	}

	/**
	 * Applies a listed WPML filter with a default value. Counted before it runs. A filter nobody answers gives the default back.
	 *
	 * @param string            $name     Filter name (one of FILTERS).
	 * @param mixed             $fallback The value a filter without an answer gives back.
	 * @param array<int, mixed> $args     The other arguments.
	 *
	 * @throws LogicException When the name is not listed.
	 */
	public function filter( string $name, mixed $fallback, array $args = array() ): mixed {
		self::listed( $name, self::FILTERS );

		$this->count( $name );

		if ( null !== $this->stand_in ) {
			$filter = $this->stand_in['filters'][ $name ] ?? null;

			return is_callable( $filter ) ? $filter( $fallback, ...$args ) : $fallback;
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- A documented hook of the WPML plugin, applied by its own name and from a closed list.
		return apply_filters( $name, $fallback, ...$args );
	}

	/**
	 * Runs a listed WPML action. Counted before it runs.
	 *
	 * @param string            $name Action name (one of ACTIONS).
	 * @param array<int, mixed> $args The arguments.
	 *
	 * @throws LogicException When the name is not listed.
	 */
	public function action( string $name, array $args = array() ): void {
		self::listed( $name, self::ACTIONS );

		$this->count( $name );

		if ( null !== $this->stand_in ) {
			$action = $this->stand_in['actions'][ $name ] ?? null;

			if ( is_callable( $action ) ) {
				$action( ...$args );
			}

			return;
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- A documented hook of the WPML plugin, run by its own name and from a closed list.
		do_action( $name, ...$args );
	}

	/**
	 * The calls made so far, by name.
	 *
	 * @return array<string, int>
	 */
	public function calls(): array {
		return $this->calls;
	}

	/**
	 * The number of calls made so far, of every name.
	 */
	public function total_calls(): int {
		return array_sum( $this->calls );
	}

	/**
	 * The number of probes made so far.
	 */
	public function probes(): int {
		return $this->probes;
	}

	/**
	 * Forgets the counts.
	 */
	public function reset(): void {
		$this->calls  = array();
		$this->probes = 0;
	}

	/**
	 * Counts one call.
	 *
	 * @param string $name The name.
	 */
	private function count( string $name ): void {
		$this->calls[ $name ] = ( $this->calls[ $name ] ?? 0 ) + 1;
	}

	/**
	 * Checks that a name is on its list.
	 *
	 * @param string             $name  The name.
	 * @param array<int, string> $names The closed list.
	 *
	 * @throws LogicException When it is not listed.
	 */
	private static function listed( string $name, array $names ): void {
		if ( ! in_array( $name, $names, true ) ) {
			throw new LogicException( 'The name is not on the closed list of the multilingual layer.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A fixed message of a programming error, never printed as markup.
		}
	}
}
