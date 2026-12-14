<?php
/**
 * The verification codes part of the Google step of the setup wizard: the site verification codes and the GA4 measurement ID, entered by hand.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin\Setup;

use Closure;
use MagneroSEO\Admin\AdminNavigation;
use MagneroSEO\Admin\TechnicalPanel;
use MagneroSEO\Admin\TrackingPanel;
use MagneroSEO\Domain\Tracking\Provider;

/**
 * The part of the Google step that the third choice of the report source ("Verification codes") opens. It owns no setting, no form target, no nonce and no storage of its own: the verification codes are the form of
 * the technical module (TechnicalPanel: its admin-post action, nonce, revision, validation and notices) and the GA4 measurement ID is the target form of the visitor measurement (TrackingPanel: its operation "target"),
 * each printed here with the return field of the wizard (AdminNavigation::SETUP_RETURN), so that its form target saves exactly what it saves on the Connections screen and sends the person back to this part with its
 * own notice. A value entered here shows in the manual setup card of the Connections screen and the other way round, because there is one owner and one stored value.
 *
 * The AdSense publisher ID and the Google Ads tag ID are the target forms of the same owner for the providers "adsense" and "gads" (TrackingPanel: the operation "target", with the provider in a hidden field): they save
 * with the same checks into the same stored settings, and saving a new ID switches the provider off until it is switched on again under Visitor measurement, as for Google Analytics 4.
 *
 * The part is printed hidden (the attribute "hidden") unless the saved choice is the verification codes, or the person has just come back from one of its forms: the script of the wizard shows and hides it with the
 * radio of the choice. Showing it reads what the two owners show and nothing else: it saves nothing and sends nothing.
 */
final class CodesSection {

	/**
	 * The element id of the part (the radio of the choice names it with aria-controls, and the address a form of the part returns to ends with it).
	 */
	public const ID = 'magneroseo-setup-google-codes';

	/**
	 * The query word that opens the part after one of its forms: the address of the return carries it. Navigation only; nothing is changed by it.
	 */
	public const QUERY = 'magneroseo_google_codes';

	/**
	 * Creates the part.
	 *
	 * @param Closure|null $technical Returns the owner of the verification codes (a TechnicalPanel, or null when the technical module has no panel on this request); called only when the part is printed or asked about.
	 * @param Closure|null $tracking  Returns the owner of the GA4 measurement ID (a TrackingPanel, or null when the visitor measurement is not wired); called only when the part is printed or asked about.
	 *
	 * @phpstan-param (Closure(): (TechnicalPanel|null))|null $technical
	 * @phpstan-param (Closure(): (TrackingPanel|null))|null  $tracking
	 */
	public function __construct(
		private readonly ?Closure $technical = null,
		private readonly ?Closure $tracking = null,
	) {
	}

	/**
	 * Whether the address says that a form of this part just returned: the part is then shown even when the saved choice is another one. Navigation only.
	 */
	public static function returned(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only: it opens a part of the page and changes nothing.
		return isset( $_GET[ self::QUERY ] ) && '1' === $_GET[ self::QUERY ];
	}

	/**
	 * Whether at least one verification code, the GA4 measurement ID, the AdSense publisher ID or the Google Ads tag ID is saved, as the two owners read it (a person who may not see them, and settings that cannot be used,
	 * are "no"). Reads only.
	 */
	public function saved(): bool {
		$codes = $this->technical_panel()?->verification_state();

		if ( null !== $codes && array() !== array_filter( $codes['codes'], static fn ( string $code ): bool => '' !== $code ) ) {
			return true;
		}

		foreach ( array( Provider::GA4, Provider::ADSENSE, Provider::GADS ) as $provider ) {
			$state = $this->tracking_panel()?->provider_state( $provider );

			if ( null !== $state && '' !== $state['target'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Prints the part, hidden unless it is asked to be open.
	 *
	 * @param bool $open Whether the part is shown (the saved choice is the verification codes, or a form of the part just returned).
	 */
	public function render( bool $open ): void {
		$technical = $this->technical_panel();
		$tracking  = $this->tracking_panel();

		echo '<article class="magneroseo-card magneroseo-connection-card magneroseo-setup-codes" id="' . esc_attr( self::ID ) . '"' . ( $open ? '' : ' hidden' ) . '>';
		echo '<h3>' . esc_html__( 'Verification codes', 'magnero-seo' ) . '</h3>';
		echo '<p class="description">' . esc_html__( 'Enter the verification codes and IDs your accounts gave you. They are saved in the same place and with the same checks as on their own screens, and saving sends nothing to Google or to any other service.', 'magnero-seo' ) . '</p>';

		if ( null === $technical && null === $tracking ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'These settings cannot be used here. Open the Connections screen to enter them.', 'magnero-seo' ) . '</p>';
		}

		if ( null !== $technical ) {
			echo '<section class="magneroseo-setup-codes-group" id="' . esc_attr( self::ID . '-verification' ) . '"><h4>' . esc_html__( 'Site verification codes', 'magnero-seo' ) . '</h4>';
			$technical->render_connections_verification( AdminNavigation::SETUP_RETURN );
			$this->render_technical_note( $technical );
			echo '</section>';
		}

		if ( null !== $tracking ) {
			echo '<section class="magneroseo-setup-codes-group" id="' . esc_attr( self::ID . '-ga4' ) . '"><h4>' . esc_html__( 'Google Analytics 4', 'magnero-seo' ) . '</h4>';
			echo '<p class="description">' . esc_html__( 'This is the measurement ID of Visitor measurement. The script of Google Analytics 4 is added to your pages only while Visitor measurement and Google Analytics 4 are both switched on, and only for a visitor who allowed it in the consent tool of your site.', 'magnero-seo' ) . '</p>';
			$tracking->render_connections_ga4( AdminNavigation::SETUP_RETURN );
			$this->render_ga4_note( $tracking );
			echo '</section>';
		}

		$this->render_ads( $tracking );

		echo '</article>';
	}

	/**
	 * Says when the saved verification codes write no tag because the technical module is switched off, with a link to its switch. Nothing otherwise.
	 *
	 * @param TechnicalPanel $technical The owner of the codes.
	 */
	private function render_technical_note( TechnicalPanel $technical ): void {
		$codes = $technical->verification_state();

		if ( null === $codes || ! $codes['usable'] || $codes['enabled'] || array() === array_filter( $codes['codes'], static fn ( string $code ): bool => '' !== $code ) ) {
			return;
		}

		echo '<p class="magneroseo-note" data-state="warning" id="' . esc_attr( self::ID . '-technical-off' ) . '">' . esc_html__( 'The technical module is off: the codes are saved, but no tag is written until you switch the module on under Links.', 'magnero-seo' ) . ' <a href="' . esc_url( AdminNavigation::general_url( 'links' ) ) . '">' . esc_html__( 'Open settings', 'magnero-seo' ) . '</a></p>';
	}

	/**
	 * Says when the saved GA4 ID is not printed on the pages because Visitor measurement, or Google Analytics 4 in it, is switched off, with a link to that screen. Nothing when it is printed, when no ID is saved or when the
	 * settings cannot be used.
	 *
	 * @param TrackingPanel $tracking The owner of the GA4 measurement ID.
	 */
	private function render_ga4_note( TrackingPanel $tracking ): void {
		$ga4 = $tracking->ga4_state();

		if ( null === $ga4 || ! $ga4['usable'] || '' === $ga4['target'] || ( $ga4['enabled'] && $ga4['on'] ) ) {
			return;
		}

		$text = $ga4['enabled']
			? __( 'The GA4 measurement ID is saved, but nothing is printed on your pages until Google Analytics 4 is switched on under Visitor measurement.', 'magnero-seo' )
			: __( 'The GA4 measurement ID is saved, but nothing is printed on your pages until Visitor measurement is switched on.', 'magnero-seo' );

		/* translators: %s: the name of a screen or a section */
		$open = sprintf( __( 'Open %s', 'magnero-seo' ), __( 'Visitor measurement', 'magnero-seo' ) );

		echo '<p class="magneroseo-note" data-state="warning" id="' . esc_attr( self::ID . '-ga4-off' ) . '">' . esc_html( $text ) . ' <a href="' . esc_url( $tracking->screen_url() ) . '">' . esc_html( $open ) . '</a></p>';
	}

	/**
	 * The Google ad products: the AdSense publisher ID and the Google Ads tag ID, each the target form of the visitor measurement for its provider. Nothing is printed when the visitor measurement is not wired.
	 *
	 * @param TrackingPanel|null $tracking The owner of the IDs.
	 */
	private function render_ads( ?TrackingPanel $tracking ): void {
		if ( null === $tracking ) {
			return;
		}

		echo '<section class="magneroseo-setup-codes-group" id="' . esc_attr( self::ID . '-ads' ) . '"><h4>' . esc_html__( 'Google ad products', 'magnero-seo' ) . '</h4>';
		echo '<p class="description">' . esc_html__( 'The IDs of your Google AdSense and Google Ads accounts. Their scripts are added to your pages only while Visitor measurement and the provider are both switched on, and only for a visitor who allowed marketing in the consent tool of your site.', 'magnero-seo' ) . '</p>';

		foreach ( array( Provider::ADSENSE, Provider::GADS ) as $provider ) {
			echo '<div class="magneroseo-setup-codes-product" id="' . esc_attr( self::ID . '-' . $provider ) . '">';
			$tracking->render_connections_provider( $provider, AdminNavigation::SETUP_RETURN );
			$this->render_ads_note( $tracking, $provider );
			echo '</div>';
		}

		echo '</section>';
	}

	/**
	 * Says when the saved ID of an ad product is not printed on the pages because Visitor measurement, or the provider in it, is switched off, with a link to that screen. Nothing when it is printed, when no ID is saved
	 * or when the settings cannot be used.
	 *
	 * @param TrackingPanel $tracking The owner of the ID.
	 * @param string        $provider The provider id (the element id of the note ends with it).
	 */
	private function render_ads_note( TrackingPanel $tracking, string $provider ): void {
		$state = $tracking->provider_state( $provider );

		if ( null === $state || ! $state['usable'] || '' === $state['target'] || ( $state['enabled'] && $state['on'] ) ) {
			return;
		}

		$text = $state['enabled']
			/* translators: %s: the name of a provider */
			? sprintf( __( 'The ID is saved, but nothing is printed on your pages until %s is switched on under Visitor measurement.', 'magnero-seo' ), TrackingPanel::label( $provider ) )
			: __( 'The ID is saved, but nothing is printed on your pages until Visitor measurement is switched on.', 'magnero-seo' );

		/* translators: %s: the name of a screen or a section */
		$open = sprintf( __( 'Open %s', 'magnero-seo' ), __( 'Visitor measurement', 'magnero-seo' ) );

		echo '<p class="magneroseo-note" data-state="warning" id="' . esc_attr( self::ID . '-' . $provider . '-off' ) . '">' . esc_html( $text ) . ' <a href="' . esc_url( $tracking->screen_url() ) . '">' . esc_html( $open ) . '</a></p>';
	}

	/**
	 * The owner of the verification codes, null when there is none on this request.
	 */
	private function technical_panel(): ?TechnicalPanel {
		$panel = null === $this->technical ? null : ( $this->technical )();

		return $panel instanceof TechnicalPanel ? $panel : null;
	}

	/**
	 * The owner of the GA4 measurement ID, null when there is none on this request.
	 */
	private function tracking_panel(): ?TrackingPanel {
		$panel = null === $this->tracking ? null : ( $this->tracking )();

		return $panel instanceof TrackingPanel ? $panel : null;
	}
}
