<?php
/**
 * The verification tags on the home page.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Technical;

use MagneroSEO\Domain\Technical\Verification;

/**
 * Writes the meta tag of each verification code the owner stored (see Verification: five providers, a fixed tag name each) in the head of the front page of the site, and nowhere else.
 * With no code stored (or the module off) nothing is hooked and nothing is written.
 *
 * The front page is the home page of the site: the page of the latest posts or the static page chosen as the front page, its first page only (a second page of the posts is not the home
 * page), and on a site installed in a subdirectory the home page of that site, because the conditional tag is relative to the address of the site. It is written only on an ordinary
 * HTML page of the front end that Magnero SEO owns the head of (FrontGate): not on the login page, a REST response, a feed, a preview or in the admin, and not where another full SEO plugin
 * owns the head. A tag another plugin or the theme wrote is never removed, replaced or edited, and a code the owner stored is never removed by this class (only the owner removes it).
 *
 * The value of a tag is the stored code, which was accepted by Verification::issue() when it was stored and is checked again here, then escaped for an attribute. No remote address
 * is requested, no verification is started and nothing says that an account is verified; whether a provider accepts the tag is the provider's to say.
 */
final class VerificationOutput {

	/**
	 * The priority of the output on wp_head: with the other tags of the head of ours (after 2), before core's own links (10).
	 */
	public const PRIORITY = 3;

	/**
	 * Creates the output.
	 *
	 * @param SettingsStore $store The settings of the module.
	 * @param FrontGate     $gate  The gate of the front end.
	 */
	public function __construct(
		private readonly SettingsStore $store,
		private readonly FrontGate $gate,
	) {
	}

	/**
	 * Hooks the output, only when the module is on and at least one code is stored.
	 */
	public function register(): void {
		$settings = $this->store->settings();

		if ( null === $settings || ! $settings->enabled() || array() === Verification::tags( $settings->verification_codes() ) ) {
			return;
		}

		add_action( 'wp_head', array( $this, 'print_tags' ), self::PRIORITY );
	}

	/**
	 * Writes the tags on the first page of the front page.
	 */
	public function print_tags(): void {
		$settings = $this->store->settings();

		if ( null === $settings || ! $settings->enabled() || ! $this->gate->html_page() || ! is_front_page() || is_paged() || (int) get_query_var( 'page' ) > 1 ) {
			return;
		}

		foreach ( Verification::tags( $settings->verification_codes() ) as $tag ) {
			echo '<meta name="' . esc_attr( $tag['name'] ) . '" content="' . esc_attr( $tag['content'] ) . '" />' . "\n";
		}
	}
}
