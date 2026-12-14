<?php
/**
 * Puts the bootstrap of the visitor measurement on the pages that may carry it.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Tracking;

use MagneroSEO\Domain\Tracking\ClientPlan;
use MagneroSEO\Domain\Tracking\Settings;

/**
 * Hooks exactly one thing: the enqueue of the front end scripts. On a request it asks, cheapest first, whether anything may be printed at all: the stored settings are read through the options cache (the row is
 * autoloaded) and anything but an absent or a current document is "nothing"; the module switch has to be on; at least one provider has to be able to run (Settings::active(): switched on, configured, with an established
 * stop); and only then does it describe the request (RequestFacts) and let the page rule decide. A request that passes gets the one script with the closed bootstrap; every other request gets nothing: no script, no data,
 * no link, no pixel, no hint.
 *
 * What a page that carries it contains is the same for every visitor and every request of that kind: the bootstrap holds no consent, no decision and no visitor fact, so a page cache may keep it. The page never says
 * "allowed": the script reads the consent in the browser, after the page was delivered. Nothing is asked of any provider by this class or by the markup it adds; the provider code is requested by the script, after an explicit
 * allow, and never before.
 */
final class ClientOutput {

	/**
	 * Creates the output. Nothing is read or hooked here.
	 *
	 * @param Store        $settings The store of the settings.
	 * @param RequestFacts $facts    The reader of the request.
	 * @param ClientAssets $assets   The script and its bootstrap.
	 *
	 * @phpstan-param Store<Settings> $settings
	 */
	public function __construct(
		private readonly Store $settings,
		private readonly RequestFacts $facts,
		private readonly ClientAssets $assets,
	) {
	}

	/**
	 * Hooks the enqueue to the front end scripts. Hooking it again changes nothing.
	 */
	public function register(): void {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Enqueues the script of this request, or nothing.
	 */
	public function enqueue(): void {
		$plan = $this->plan();

		if ( null !== $plan ) {
			$this->assets->enqueue( $plan );
		}
	}

	/**
	 * The bootstrap this request may carry, or null when it may carry none.
	 *
	 * @return array<string, mixed>|null
	 */
	public function plan(): ?array {
		$settings = $this->settings->read( false )['doc'];

		if ( null === $settings || ! $settings->enabled() ) {
			return null;
		}

		$plan = ClientPlan::of( $settings );

		return null !== $plan && $this->facts->eligible() ? $plan : null;
	}
}
