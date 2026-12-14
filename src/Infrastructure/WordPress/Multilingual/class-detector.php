<?php
/**
 * Tells which multilingual plugin is really present.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Multilingual;

use MagneroSEO\Domain\Multilingual\State;

/**
 * Decides the provider state from the OWN evidence of each plugin and from nothing else, with probes only (no provider API call):
 *
 *  - Polylang is READY when its version constant POLYLANG_VERSION is a version text, its four documented functions exist and its action "pll_model_init" has run. It is only ANNOUNCED when the
 *    constant is there and the rest is not (not usable yet);
 *  - WPML is PRESENT when its version constant ICL_SITEPRESS_VERSION is a version text and its class SitePress is already loaded (never autoloaded). This rule is a hypothesis from the
 *    documentation and is not proved against a real WPML package.
 *
 * Polylang registers WPML-compatible filters ("wpml_current_language", "wpml_post_language_details", ...), defines ICL_LANGUAGE_CODE and ships icl_* functions on its own. None of those is read
 * here, so Polylang alone is never taken for WPML and never makes a conflict.
 *
 * The answer: both plugins' evidence (announced or ready, and present) is CONFLICT, neither is believed; Polylang ready alone is POLYLANG; Polylang announced alone is UNAVAILABLE; WPML
 * present alone is WPML; nothing is BUILTIN. The preference of the site (OFF) is not decided here.
 */
final class Detector {

	/**
	 * Creates the detector.
	 *
	 * @param Functions $functions The counted door (probes only are used).
	 */
	public function __construct( private readonly Functions $functions ) {
	}

	/**
	 * The provider state of the site: POLYLANG, WPML, CONFLICT, UNAVAILABLE or BUILTIN.
	 */
	public function detect(): string {
		$polylang_version = $this->functions->constant( 'POLYLANG_VERSION' );
		$polylang_marked  = is_string( $polylang_version ) && '' !== $polylang_version;
		$wpml_version     = $this->functions->constant( 'ICL_SITEPRESS_VERSION' );
		$wpml_present     = is_string( $wpml_version ) && '' !== $wpml_version && $this->functions->has_class( 'SitePress' );

		if ( $polylang_marked && $wpml_present ) {
			return State::CONFLICT;
		}

		if ( $wpml_present ) {
			return State::WPML;
		}

		if ( ! $polylang_marked ) {
			return State::BUILTIN;
		}

		return $this->polylang_ready() ? State::POLYLANG : State::UNAVAILABLE;
	}

	/**
	 * Whether the documented functions of Polylang exist and its model was initialised.
	 */
	private function polylang_ready(): bool {
		foreach ( Functions::FUNCTIONS as $name ) {
			if ( ! $this->functions->has_function( $name ) ) {
				return false;
			}
		}

		return $this->functions->did( 'pll_model_init' ) > 0;
	}
}
