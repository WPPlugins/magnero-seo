<?php
/**
 * The optional Magnero service step of the setup guide.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

/**
 * Prints the optional step that offers the connection to the online Magnero service: a short card that says what the connection is for and that nothing else depends on it, the account card
 * (PlatformConnectionPanel) and, when the configuration names one, a plain link to the plans page of the service.
 *
 * No SEO feature of the plugin depends on this step or on a plan: titles, descriptions, schema, sitemaps, redirects and the rest work the same without it. The connection only opens the Google features
 * of the Magnero service (Search Console and Analytics through the panel, rank tracking, AdSense). The step never holds another step, and the plugin prints no price: the plans are on the page of the service.
 * Printing writes nothing and sends nothing.
 */
final class AccountStep {

	/**
	 * The id of the card, for links to it.
	 */
	public const CARD_ID = 'magneroseo-setup-account';

	/**
	 * Prints the step.
	 *
	 * @param PlatformConnectionPanel $platform   The account connection.
	 * @param string                  $screen_url The address of the setup screen the card is printed on (the portal sends the person back to it).
	 * @param string                  $action     The admin-post action, also the action of the nonce.
	 */
	public static function render( PlatformConnectionPanel $platform, string $screen_url, string $action ): void {
		echo '<section class="magneroseo-card" id="' . esc_attr( self::CARD_ID ) . '"><header><h3>' . esc_html__( 'Magnero service', 'magnero-seo' ) . '</h3><span class="magneroseo-badge is-neutral">' . esc_html__( 'Optional', 'magnero-seo' ) . '</span></header>';
		echo '<p>' . esc_html__( 'Connect this site to the Magnero service for Google Search Console and Analytics, rank tracking and AdSense. This step is optional: without a connection, the Google features of the Magnero service are not available. Everything else in the plugin works, and you can connect later by opening this guide again.', 'magnero-seo' ) . '</p></section>';

		$platform->render( $platform->status( $screen_url ), $action );

		$plans = $platform->pricing_url();

		if ( null !== $plans && '' !== $plans ) {
			echo '<p class="magneroseo-note"><a href="' . esc_url( $plans ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'See the plans of the Magnero service', 'magnero-seo' ) . '</a></p>';
		}
	}
}
