<?php
/**
 * The "Verification codes & tracking IDs" card of the Connections screen: the site verification codes, the GA4 measurement ID, the AdSense publisher ID and the Google Ads tag ID, entered by hand.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use Closure;
use MagneroSEO\Domain\Technical\Verification;
use MagneroSEO\Domain\Tracking\Provider;
use MagneroSEO\Domain\Tracking\Result;
use MagneroSEO\Infrastructure\WordPress\Technical\Result as TechnicalResult;

/**
 * A provider card of the Connections screen with two drawers. It owns no setting, no form target, no nonce and no storage of its own: the verification codes are the form of the technical module
 * (TechnicalPanel, its admin-post action, nonce, revision and service) and the GA4 measurement ID is the target form of the visitor measurement (TrackingPanel, its operation "target", nonce, revision and
 * service). Each owner prints its own form here, with the return field of this card (AdminNavigation::CONNECTIONS_RETURN), so that its form target sends the person back to this card with its notice; the
 * card only reads what each owner shows (once per request) to say what is saved and whether anything is printed on the pages.
 *
 * The technical owner is asked for only when the card is printed (a closure), so that the code that composes the plugin keeps hooking the technical module where it always did.
 *
 * The card is a compact list of what is saved (the verification codes and the three tracking IDs, each a value or "Not set") with one "Edit" control per row that opens that row's drawer. Connecting a Google
 * account is the Google card's job: this card only points to it.
 */
final class ManualSetupCard {

	/**
	 * The element id of the card (the address a form of the card returns to ends with it).
	 */
	public const ID = 'magneroseo-connections-manual';

	/**
	 * The element id of the drawer of the verification codes.
	 */
	public const VERIFICATION_LAYER = self::ID . '-verification';

	/**
	 * The element id of the drawer of the GA4 measurement ID.
	 */
	public const GA4_LAYER = self::ID . '-ga4';

	/**
	 * The element ids of the drawers of the AdSense publisher ID and of the Google Ads tag ID.
	 */
	public const ADSENSE_LAYER = self::ID . '-adsense';
	public const GADS_LAYER    = self::ID . '-gads';

	/**
	 * Creates the card.
	 *
	 * @param Closure|null       $technical Returns the owner of the verification codes (a TechnicalPanel, or null when the technical module has no panel on this request); called only when the card is printed.
	 * @param TrackingPanel|null $tracking  The owner of the GA4 measurement ID, null when the visitor measurement is not wired.
	 * @param bool               $google_card Whether the Google card (the one-click connection) stands on the same screen: the card then points to it.
	 *
	 * @phpstan-param (Closure(): (TechnicalPanel|null))|null $technical
	 */
	public function __construct(
		private readonly ?Closure $technical,
		private readonly ?TrackingPanel $tracking,
		private readonly bool $google_card = false,
	) {
	}

	/**
	 * Prints the card and, after it in the same grid, the drawers that hold the forms of the owners. Nothing is printed when neither owner is present.
	 */
	public function render(): void {
		$technical = null === $this->technical ? null : ( $this->technical )();
		$technical = $technical instanceof TechnicalPanel ? $technical : null;

		if ( null === $technical && null === $this->tracking ) {
			return;
		}

		$codes = $technical?->verification_state();
		$ga4   = $this->tracking?->ga4_state();
		$ads   = array(
			Provider::ADSENSE => $this->tracking?->provider_state( Provider::ADSENSE ),
			Provider::GADS    => $this->tracking?->provider_state( Provider::GADS ),
		);
		$saved = array_filter( null === $codes ? array() : $codes['codes'], static fn ( string $code ): bool => '' !== $code );
		$title = __( 'Verification codes & tracking IDs', 'magnero-seo' );
		$set   = array() !== $saved || ( null !== $ga4 && '' !== $ga4['target'] ) || array() !== array_filter( $ads, static fn ( ?array $state ): bool => null !== $state && '' !== $state['target'] );

		echo '<article class="magneroseo-card magneroseo-module-card magneroseo-connection-card" id="' . esc_attr( self::ID ) . '" data-magneroseo-state="on"><header class="magneroseo-module-top"><span class="magneroseo-module-icon" aria-hidden="true"></span>';
		echo '<span class="magneroseo-badge ' . esc_attr( $set ? 'is-success' : 'is-neutral' ) . '">' . esc_html( $set ? __( 'Set', 'magnero-seo' ) : __( 'Not set', 'magnero-seo' ) ) . '</span></header>';
		echo '<h3>' . esc_html( $title );
		Ui::tip( __( 'Enter the site verification codes and the IDs of Google Analytics 4, Google AdSense and Google Ads by hand. They are saved in the same place and with the same checks as on their own screens, and saving sends nothing to Google or to any other service.', 'magnero-seo' ), $title, self::ID . '-about' );
		echo '</h3><p>' . esc_html__( 'Site verification codes, the GA4 measurement ID and the AdSense and Google Ads IDs, entered by hand.', 'magnero-seo' ) . '</p>';

		$this->render_facts( null !== $technical, $codes, $saved, $ga4, $ads );

		if ( null !== $codes && array() !== $saved && ! $codes['enabled'] ) {
			echo '<p class="magneroseo-note" data-state="warning" id="' . esc_attr( self::ID . '-technical-off' ) . '">' . esc_html__( 'The technical module is off: the codes are saved, but no tag is written until you switch the module on under Links.', 'magnero-seo' ) . ' <a href="' . esc_url( AdminNavigation::general_url( 'links' ) ) . '">' . esc_html__( 'Open settings', 'magnero-seo' ) . '</a></p>';
		}

		$this->render_ga4_note( $ga4, self::ID . '-ga4-off' );

		foreach ( $ads as $provider => $state ) {
			$this->render_ads_note( $state, $provider, self::ID . '-' . $provider . '-off' );
		}

		if ( $this->google_card ) {
			/* translators: %s: a link named "Connect Google account" to the Google card of this screen */
			echo '<p class="description magneroseo-manual-google">' . sprintf( esc_html__( 'To see Search Console and Analytics data, use %s.', 'magnero-seo' ), '<a href="#magneroseo-connections-broker">' . esc_html__( 'Connect Google account', 'magnero-seo' ) . '</a>' ) . '</p>';
		}

		echo '</article>';

		// The drawer of the codes is printed for usable and for blocked settings alike: the owner then says why nothing can be changed, and the notice of a request that came back here is not lost.
		if ( null !== $codes && null !== $technical ) {
			Ui::layer_open( self::VERIFICATION_LAYER, __( 'Site verification codes', 'magnero-seo' ), 'drawer' );
			$owned = $technical->render_connections_verification();
			ConnectionsPanel::layer_finish( 'drawer' );

			if ( $owned ) {
				ConnectionsPanel::layer_marker( self::VERIFICATION_LAYER );
			}
		}

		if ( null !== $ga4 && null !== $this->tracking ) {
			Ui::layer_open( self::GA4_LAYER, __( 'Google Analytics 4', 'magnero-seo' ), 'drawer' );
			echo '<p class="description">' . esc_html__( 'This is the measurement ID of Visitor measurement. The script of Google Analytics 4 is added to your pages only while Visitor measurement and Google Analytics 4 are both switched on, and only for a visitor who allowed it in the consent tool of your site.', 'magnero-seo' ) . '</p>';
			$owned = $this->tracking->render_connections_ga4();

			// The drawer opens over the card after a save, so the note that nothing is printed yet is said inside it as well.
			$this->render_ga4_note( $ga4, self::GA4_LAYER . '-note' );
			ConnectionsPanel::layer_finish( 'drawer' );

			if ( $owned ) {
				ConnectionsPanel::layer_marker( self::GA4_LAYER );
			}
		}

		$layers = array(
			Provider::ADSENSE => self::ADSENSE_LAYER,
			Provider::GADS    => self::GADS_LAYER,
		);

		foreach ( $layers as $provider => $layer ) {
			if ( null === $ads[ $provider ] || null === $this->tracking ) {
				continue;
			}

			Ui::layer_open( $layer, TrackingPanel::label( $provider ), 'drawer' );
			echo '<p class="description">' . esc_html__( 'The script is added to your pages only while Visitor measurement and this provider are both switched on, and only for a visitor who allowed marketing in the consent tool of your site.', 'magnero-seo' ) . '</p>';
			$owned = $this->tracking->render_connections_provider( $provider );

			$this->render_ads_note( $ads[ $provider ], $provider, $layer . '-note' );
			ConnectionsPanel::layer_finish( 'drawer' );

			if ( $owned ) {
				ConnectionsPanel::layer_marker( $layer );
			}
		}
	}

	/**
	 * What is saved: the providers that have a verification code and the GA4 measurement ID, as each owner read it. A part the person may not see is said so, or left out, and settings that cannot be used
	 * are said to be so.
	 *
	 * @param bool                                                                             $technical Whether the technical owner is present.
	 * @param array{usable: bool, enabled: bool, codes: array<string, string>}|null            $codes     The verification state, null when the person may not see the codes.
	 * @param array<string, string>                                                            $saved     The codes that are not empty.
	 * @param array{usable: bool, enabled: bool, on: bool, target: string}|null                $ga4       The GA4 state, null when the person may not manage the measurement.
	 * @param array<string, array{usable: bool, enabled: bool, on: bool, target: string}|null> $ads       The AdSense and Google Ads states by provider id, null where the person may not manage the measurement.
	 */
	private function render_facts( bool $technical, ?array $codes, array $saved, ?array $ga4, array $ads ): void {
		echo '<dl class="magneroseo-facts magneroseo-manual-list">';

		if ( $technical ) {
			if ( null === $codes ) {
				$value = esc_html__( 'Only an administrator can see and change the verification codes', 'magnero-seo' );
			} elseif ( ! $codes['usable'] ) {
				$value = esc_html( TechnicalPanel::message( TechnicalResult::BLOCKED ) );
			} elseif ( array() === $saved ) {
				$value = esc_html__( 'Not set', 'magnero-seo' );
			} else {
				$value = esc_html( implode( ', ', array_map( static fn ( string $provider ): string => Verification::LABELS[ $provider ] ?? $provider, array_keys( $saved ) ) ) );
			}

			$this->row( __( 'Site verification codes', 'magnero-seo' ), $value, null === $codes ? null : self::VERIFICATION_LAYER );
		}

		if ( null !== $ga4 ) {
			$this->row( __( 'GA4 measurement ID (G-…)', 'magnero-seo' ), self::target_value( $ga4 ), self::GA4_LAYER );
		}

		foreach ( $ads as $provider => $state ) {
			if ( null === $state ) {
				continue;
			}

			$this->row( Provider::ADSENSE === $provider ? __( 'AdSense publisher ID (ca-pub-…)', 'magnero-seo' ) : __( 'Google Ads conversion ID (AW-…)', 'magnero-seo' ), self::target_value( $state ), Provider::ADSENSE === $provider ? self::ADSENSE_LAYER : self::GADS_LAYER );

			// The ads.txt file goes with the AdSense ID: its state is one more row, and its form is in the same drawer.
			$ads_txt = Provider::ADSENSE === $provider ? $this->tracking?->ads_txt_summary() : null;

			if ( null !== $ads_txt ) {
				$this->row( __( 'ads.txt', 'magnero-seo' ), esc_html( $ads_txt ), self::ADSENSE_LAYER );
			}
		}

		echo '</dl>';
	}

	/**
	 * The value of a tracking ID row: what blocks the settings, "Not set", or the saved ID.
	 *
	 * @param array{usable: bool, enabled: bool, on: bool, target: string} $state The state of the provider.
	 * @return string Escaped markup.
	 */
	private static function target_value( array $state ): string {
		if ( ! $state['usable'] ) {
			return esc_html( TrackingPanel::message( Result::BLOCKED ) );
		}

		return '' === $state['target'] ? esc_html__( 'Not set', 'magnero-seo' ) : '<code>' . esc_html( $state['target'] ) . '</code>';
	}

	/**
	 * One row of the list: what it is, what is saved and the one "Edit" control that opens its drawer (none when the person may not change it).
	 *
	 * @param string      $label The name of the item.
	 * @param string      $value Escaped markup of what is saved.
	 * @param string|null $layer The element id of its drawer, null for none.
	 */
	private function row( string $label, string $value, ?string $layer ): void {
		echo '<div><dt>' . esc_html( $label ) . '</dt><dd><span class="magneroseo-manual-value">' . wp_kses( $value, Kses::admin() ) . '</span>';

		if ( null !== $layer ) {
			echo ' <span class="magneroseo-manual-edit">';
			$this->layer_link( $layer, __( 'Edit', 'magnero-seo' ), $label );
			echo '</span>';
		}

		echo '</dd></div>';
	}

	/**
	 * Says when the saved ID of an ad product is not printed on the pages because Visitor measurement, or the provider in it, is switched off, with a link to that screen. Nothing when it is printed, when no ID is saved
	 * or when the settings cannot be used.
	 *
	 * @param array{usable: bool, enabled: bool, on: bool, target: string}|null $state    The state of the provider, null when the person may not manage the measurement.
	 * @param string                                                            $provider The provider id.
	 * @param string                                                            $id       The element id of the note (one on the card, one in the drawer).
	 */
	private function render_ads_note( ?array $state, string $provider, string $id ): void {
		if ( null === $state || null === $this->tracking || ! $state['usable'] || '' === $state['target'] || ( $state['enabled'] && $state['on'] ) ) {
			return;
		}

		$text = $state['enabled']
			/* translators: %s: the name of a provider */
			? sprintf( __( 'The ID is saved, but nothing is printed on your pages until %s is switched on under Visitor measurement.', 'magnero-seo' ), TrackingPanel::label( $provider ) )
			: __( 'The ID is saved, but nothing is printed on your pages until Visitor measurement is switched on.', 'magnero-seo' );

		/* translators: %s: the name of a screen or a section */
		$open = sprintf( __( 'Open %s', 'magnero-seo' ), __( 'Visitor measurement', 'magnero-seo' ) );

		echo '<p class="magneroseo-note" data-state="warning" id="' . esc_attr( $id ) . '">' . esc_html( $text ) . ' <a href="' . esc_url( $this->tracking->screen_url() ) . '">' . esc_html( $open ) . '</a></p>';
	}

	/**
	 * Says when the saved GA4 ID is not printed on the pages because Visitor measurement, or Google Analytics 4 in it, is switched off, with a link to that screen. Nothing when it is printed, when no ID is
	 * saved or when the settings cannot be used.
	 *
	 * @param array{usable: bool, enabled: bool, on: bool, target: string}|null $ga4 The GA4 state, null when the person may not manage the measurement.
	 * @param string                                                            $id  The element id of the note (one on the card, one in the drawer).
	 */
	private function render_ga4_note( ?array $ga4, string $id ): void {
		if ( null === $ga4 || null === $this->tracking || ! $ga4['usable'] || '' === $ga4['target'] || ( $ga4['enabled'] && $ga4['on'] ) ) {
			return;
		}

		$text = $ga4['enabled']
			? __( 'The GA4 measurement ID is saved, but nothing is printed on your pages until Google Analytics 4 is switched on under Visitor measurement.', 'magnero-seo' )
			: __( 'The GA4 measurement ID is saved, but nothing is printed on your pages until Visitor measurement is switched on.', 'magnero-seo' );

		/* translators: %s: the name of a screen or a section */
		$open = sprintf( __( 'Open %s', 'magnero-seo' ), __( 'Visitor measurement', 'magnero-seo' ) );

		echo '<p class="magneroseo-note" data-state="warning" id="' . esc_attr( $id ) . '">' . esc_html( $text ) . ' <a href="' . esc_url( $this->tracking->screen_url() ) . '">' . esc_html( $open ) . '</a></p>';
	}

	/**
	 * The control of a row that opens its drawer (as on every provider card).
	 *
	 * @param string $layer The element id of the drawer.
	 * @param string $label The words of the control.
	 * @param string $title The name of the row.
	 */
	private function layer_link( string $layer, string $label, string $title ): void {
		/* translators: 1: name of a provider, 2: what the control does */
		Ui::layer_link( $layer, $label, sprintf( __( '%1$s: %2$s', 'magnero-seo' ), $title, $label ) );
	}
}
