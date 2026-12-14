<?php
/**
 * The multilingual module: keeps what the product remembers about languages in step with the provider.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Modules;

use Closure;
use MagneroSEO\Contracts\Module;
use MagneroSEO\Domain\Multilingual\State;
use MagneroSEO\Infrastructure\WordPress\Multilingual\LanguageService;
use Throwable;

/**
 * The module of the multilingual layer. Registering it only listens to the documented actions of Polylang that say something about languages changed, and writes nothing, schedules nothing and
 * prints nothing (no hreflang: the provider prints its own).
 *
 * The change callback belongs to the active provider: it runs ONLY while the layer is in the POLYLANG state (on, and Polylang is really the provider in use). With the layer off, with no provider,
 * in conflict, unavailable, or with WPML in use (WPML does not own a Polylang action), a Polylang action leaves the callback alone, so nothing that a cache or a generation keeps is touched, no
 * provider API is called and nothing is written. The state is read from the stored preferences and probes only. A change of the state itself (off to on, a provider activated or removed) needs no
 * action: the state is part of the cache facts, so what was kept under the old state is not reused.
 *
 *  - pll_add_language, pll_update_language, delete_language, pll_update_default_lang: the list of languages changed (Polylang deletes a language through wp_delete_term() on its "language" taxonomy, which fires WordPress's delete_language action; there is no pll_delete_language action). The service always drops the digest it kept (that only forgets, it never writes); the change
 *    callback runs only in the POLYLANG state (the cache of the sitemap plans forgets its generation);
 *  - pll_save_post, pll_save_term: the language or the translations of an object changed. Only the change callback runs, only in the POLYLANG state (the native generations that the caches read may
 *    not move for it, so the plans forget their generation).
 *
 * The callback is given by the caller; a callback that throws never reaches the request that fired the action. The module is not registered by the plugin until the wiring slice.
 */
final class MultilingualModule implements Module {

	/**
	 * The actions that change the list of languages.
	 */
	public const LANGUAGE_ACTIONS = array( 'pll_add_language', 'pll_update_language', 'delete_language', 'pll_update_default_lang' );

	/**
	 * The actions that change the language or the translations of an object.
	 */
	public const OBJECT_ACTIONS = array( 'pll_save_post', 'pll_save_term' );

	/**
	 * How many change callbacks threw.
	 *
	 * @var int
	 */
	private int $failures = 0;

	/**
	 * Creates the module.
	 *
	 * @param LanguageService $language  The service whose kept digest is dropped.
	 * @param Closure|null    $on_change Runs after a change that moves what a cache keeps, null for none.
	 *
	 * @phpstan-param (Closure(): void)|null $on_change
	 */
	public function __construct( private readonly LanguageService $language, private readonly ?Closure $on_change = null ) {
	}

	/**
	 * The identifier of the module.
	 */
	public function id(): string {
		return 'multilingual';
	}

	/**
	 * No module is needed before this one.
	 *
	 * @return array<int, string>
	 */
	public function dependencies(): array {
		return array();
	}

	/**
	 * Listens to the actions, once.
	 */
	public function register(): void {
		foreach ( self::LANGUAGE_ACTIONS as $hook ) {
			add_action( $hook, array( $this, 'languages_changed' ), 10, 0 );
		}

		foreach ( self::OBJECT_ACTIONS as $hook ) {
			add_action( $hook, array( $this, 'objects_changed' ), 10, 0 );
		}
	}

	/**
	 * The list of languages changed.
	 */
	public function languages_changed(): void {
		$this->language->forget();
		$this->notify();
	}

	/**
	 * The language or the translations of an object changed.
	 */
	public function objects_changed(): void {
		$this->notify();
	}

	/**
	 * Runs the change callback, only while Polylang is the provider in use; whatever it throws stays here.
	 */
	private function notify(): void {
		if ( null === $this->on_change || State::POLYLANG !== $this->language->state() ) {
			return;
		}

		try {
			( $this->on_change )();
		} catch ( Throwable ) {
			// A cache that could not be told to forget is not a reason to break the request that changed a language; it is counted.
			++$this->failures;
		}
	}

	/**
	 * How many change callbacks threw (and were kept away from the request).
	 */
	public function failures(): int {
		return $this->failures;
	}
}
