<?php
/**
 * The composition of the multilingual layer: the one language service, the one context reader and the module that keeps the caches in step.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Integration;

use Closure;
use MagneroSEO\Domain\Multilingual\State;
use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Infrastructure\WordPress\Multilingual\ContextLanguage;
use MagneroSEO\Infrastructure\WordPress\Multilingual\Detector;
use MagneroSEO\Infrastructure\WordPress\Multilingual\Functions;
use MagneroSEO\Infrastructure\WordPress\Multilingual\LanguageService;
use MagneroSEO\Infrastructure\WordPress\Multilingual\PolylangProvider;
use MagneroSEO\Infrastructure\WordPress\Multilingual\PrefsStore;
use MagneroSEO\Infrastructure\WordPress\Multilingual\RequestHome;
use MagneroSEO\Infrastructure\WordPress\Multilingual\ScopeGuard;
use MagneroSEO\Infrastructure\WordPress\Multilingual\WpmlProvider;
use MagneroSEO\Modules\MultilingualModule;

/**
 * Builds, once, the objects of the multilingual layer over ONE counted door to the providers (Functions), ONE store of the preferences and ONE detector, so that every consumer shares the same service:
 * the context reader (ContextLanguage, for the head and for the explicit contexts), the sitemap outputs and their sources, the analysis, and the module that listens to the changes of the languages.
 *
 * Composing builds objects and nothing else. It calls no provider function, makes no probe (no detector run, no state, no version constant), reads no option, writes nothing, hooks nothing and
 * schedules nothing: the plugin file is loaded before Polylang or WPML may have defined their constants, so everything that depends on them is asked later, when a request needs it. In particular the
 * guard of the all-languages scope of WPML is given a closure that reads the version constant of WPML through the very same door when the scope is run, never at composition, and nothing keeps the
 * answer: a version that is not there at one moment is not "unsupported" for ever (see ScopeGuard). The service gets the preferences through a closure and asks them when a state or a scope is needed.
 *
 * The one thing it reads on request is the stored switch (enabled(): the preferences only, false when nothing is stored or the value cannot be read, a newer or damaged document included). The caller
 * decides with it whether to register the module (independently of the sitemap switch); this class registers nothing, and module() only makes the object. The module is not a user-facing module of
 * the registry: it is the listener that tells the cache of the sitemap plans to forget when Polylang says a language or a translation changed. WPML has no such listener here and none is invented.
 * No state of this class can be switched by a test: a test hands the door (a table of stand-ins) to for_site().
 */
final class MultilingualComposition {

	/**
	 * Holds the objects.
	 *
	 * @param LanguageService $service The one language service of the site.
	 * @param ContextLanguage $context The reader of the language of an object for the contexts, over the same service.
	 * @param PrefsStore      $prefs   The one store of the preferences (the service reads them through it).
	 * @param RequestHome     $home    The resolver of the home URL a sitemap request lives under, over its own counted door (independent of the preferences and of the service: see RequestHome).
	 */
	private function __construct(
		public readonly LanguageService $service,
		public readonly ContextLanguage $context,
		private readonly PrefsStore $prefs,
		public readonly RequestHome $home,
	) {
	}

	/**
	 * Builds the parts for the running site. Nothing is read, written, hooked or asked of a provider.
	 *
	 * @param Functions|null $door      The counted door to the providers, null for the real one (a test hands a table of stand-ins).
	 * @param Functions|null $home_door The counted door of the home URL resolver of the sitemap requests, null for a real door of its own: it is kept apart from the door of the service on purpose, so that the
	 *                                  calls of the language service (none while the layer is off) and the two documented reads of the address are each counted and reported by what they are.
	 */
	public static function for_site( ?Functions $door = null, ?Functions $home_door = null ): self {
		$functions = $door ?? new Functions();
		$address   = $home_door ?? new Functions();
		$prefs     = new PrefsStore( OwnedData::OPTION_MULTILINGUAL_PREFS );

		// The way of the all-languages scope of WPML is read from the version constant when the scope is run (the constant may be defined after this plugin file), through the same door and without a memo.
		$guard = new ScopeGuard( $functions, static fn (): string => ScopeGuard::mode_for( $functions->constant( 'ICL_SITEPRESS_VERSION' ) ) );

		$service = new LanguageService(
			$prefs->prefs( ... ),
			new Detector( $functions ),
			array(
				State::POLYLANG => new PolylangProvider( $functions ),
				State::WPML     => new WpmlProvider( $functions, $guard ),
			)
		);

		return new self( $service, new ContextLanguage( $service ), $prefs, new RequestHome( $address, new Detector( $address ) ) );
	}

	/**
	 * Whether the layer is switched on: the stored switch of the preferences, false when nothing is stored or the stored value cannot be read (fail closed). Reads the preferences only.
	 */
	public function enabled(): bool {
		return $this->prefs->enabled();
	}

	/**
	 * The module that keeps what the product remembers about languages in step with Polylang, over the same service. It only makes the object: it is not registered here, and it hooks nothing until
	 * its register() is called.
	 *
	 * @param Closure $on_change Runs after a change that moves what a cache keeps (only while Polylang is the provider in use).
	 *
	 * @phpstan-param Closure(): void $on_change
	 */
	public function module( Closure $on_change ): MultilingualModule {
		return new MultilingualModule( $this->service, $on_change );
	}
}
