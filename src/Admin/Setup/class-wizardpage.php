<?php
/**
 * The full screen document of the setup wizard: the head, the step rail and the frame of one step.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin\Setup;

use Closure;
use MagneroSEO\Admin\AdminAssets;
use MagneroSEO\Admin\Kses;

/**
 * Prints the whole HTML document of the setup wizard, without the WordPress admin menu, the admin bar or the screens of the plugin: the head with the
 * mark and the name, the progress and the exit link; the rail of the steps; the messages of the last posted form; and the step itself, which the caller
 * prints. It is printed in place of the admin page (SetupPanel::serve_wizard(), from the load hook of the setup page), and it prints only the handles
 * of the wizard (AdminAssets::enqueue_setup_wizard(): the tokens and the stylesheet of the wizard, and the small script), so they load only on that page
 * and no style of it reaches another admin screen. On the identity step, for a user who may upload files, those handles depend on the media library of
 * WordPress, which is then printed with them, and the templates of its dialog are printed before the scripts.
 *
 * Printing writes nothing and sends nothing. Every value of the view is escaped here.
 *
 * @phpstan-type Rail list<array{id: string, label: string, state: string, class: string, url: string|null, current: bool}>
 * @phpstan-type View array{title: string, step_title: string, position: int, total: int, rail: Rail, exit_url: string, exit_label: string, notices: list<array{ok: bool, message: string}>}
 */
final class WizardPage {

	/**
	 * The id of the heading the step prints; the script moves the focus to it when no message asks for it.
	 */
	public const TITLE_ID = 'magneroseo-wizard-title';

	/**
	 * Prints the document.
	 *
	 * @param array<string, mixed> $view What the page shows (see the View type).
	 * @param Closure              $body Prints the step.
	 * @phpstan-param View $view
	 */
	public static function document( array $view, Closure $body ): void {
		echo '<!DOCTYPE html><html ';
		language_attributes();
		echo '><head><meta charset="' . esc_attr( (string) get_bloginfo( 'charset' ) ) . '" /><meta name="viewport" content="width=device-width, initial-scale=1" /><meta name="robots" content="noindex, nofollow" />';
		echo '<title>' . esc_html( $view['step_title'] . ' ‹ ' . $view['title'] ) . '</title>';
		wp_print_styles( array( AdminAssets::SETUP_WIZARD ) );
		// The content sits in a wrapper of its own, so that the dialog of the media library, which WordPress adds to the body, is outside every rule of the wizard.
		echo '</head><body class="magneroseo-admin magneroseo-wizard-document"><div class="magneroseo-wizard">';

		self::head( $view );

		echo '<div class="magneroseo-wizard-layout">';
		self::rail( $view['rail'] );
		echo '<main class="magneroseo-wizard-main" id="magneroseo-wizard-main">';
		self::notices( $view['notices'] );
		$body();
		echo '</main></div></div>';

		// Only a script that was enqueued is printed (AdminAssets leaves it out of a package without it). When AdminAssets enqueued the media library
		// for the logo, the templates of its dialog come first, as in the admin footer (no admin footer runs here), then the script of the wizard
		// with the library among its dependencies.
		if ( wp_script_is( AdminAssets::SETUP_WIZARD, 'enqueued' ) ) {
			if ( did_action( 'wp_enqueue_media' ) > 0 && function_exists( 'wp_print_media_templates' ) ) {
				wp_print_media_templates();
			}

			wp_print_scripts( array( AdminAssets::SETUP_WIZARD ) );
		}
		echo '</body></html>';
	}

	/**
	 * The head: the mark and the name, the progress and the exit link.
	 *
	 * @param array<string, mixed> $view The view.
	 * @phpstan-param View $view
	 */
	private static function head( array $view ): void {
		$position = max( 1, min( $view['position'], $view['total'] ) );

		echo '<header class="magneroseo-wizard-head"><p class="magneroseo-wizard-brand"><span class="magneroseo-wizard-mark" aria-hidden="true"></span><span class="magneroseo-wizard-name">Magnero <span class="magneroseo-wizard-name-light">SEO</span></span><span class="screen-reader-text"> ' . esc_html( $view['title'] ) . '</span></p>';
		echo '<div class="magneroseo-wizard-progress"><p class="magneroseo-wizard-count">' . esc_html(
			sprintf(
				/* translators: 1: number of the step that is shown, 2: number of steps of the setup wizard */
				__( 'Step %1$d of %2$d', 'magnero-seo' ),
				$position,
				$view['total']
			)
		) . '</p><progress max="' . esc_attr( (string) $view['total'] ) . '" value="' . esc_attr( (string) $position ) . '" aria-label="' . esc_attr__( 'Progress of the setup guide', 'magnero-seo' ) . '"></progress></div>';
		echo '<a class="magneroseo-wizard-exit" href="' . esc_url( $view['exit_url'] ) . '">' . esc_html( $view['exit_label'] ) . '</a></header>';
	}

	/**
	 * The rail of the steps: a link to each step that may be opened, with what is true of it; a locked step is no link.
	 *
	 * @param array<int, array<string, mixed>> $rail The steps.
	 * @phpstan-param Rail $rail
	 */
	private static function rail( array $rail ): void {
		echo '<nav class="magneroseo-wizard-rail" aria-label="' . esc_attr__( 'Steps', 'magnero-seo' ) . '"><ol>';

		foreach ( $rail as $number => $entry ) {
			// The spaces between the parts keep the words apart for a screen reader, which joins the text of the spans as it is.
			$inner = '<span class="magneroseo-wizard-rail-number" aria-hidden="true">' . esc_html( (string) ( $number + 1 ) ) . '</span> <span class="magneroseo-wizard-rail-text"><span class="magneroseo-wizard-rail-label">' . esc_html( $entry['label'] ) . '</span> <span class="magneroseo-wizard-rail-state">' . esc_html( $entry['state'] ) . '</span></span>';

			echo '<li class="' . esc_attr( 'magneroseo-wizard-rail-step ' . $entry['class'] . ( $entry['current'] ? ' is-current' : '' ) ) . '">';

			if ( null === $entry['url'] ) {
				echo wp_kses( '<span class="magneroseo-wizard-rail-link" aria-disabled="true">' . $inner . '</span>', Kses::admin() );
			} else {
				echo wp_kses( '<a class="magneroseo-wizard-rail-link" href="' . esc_url( $entry['url'] ) . '"' . ( $entry['current'] ? ' aria-current="step"' : '' ) . '>' . $inner . '</a>', Kses::admin() );
			}

			echo '</li>';
		}

		echo '</ol></nav>';
	}

	/**
	 * The messages of the last posted form: an error is an alert, a success a status.
	 *
	 * @param array<int, array<string, mixed>> $notices The messages.
	 * @phpstan-param list<array{ok: bool, message: string}> $notices
	 */
	private static function notices( array $notices ): void {
		foreach ( $notices as $notice ) {
			echo '<div class="' . esc_attr( 'magneroseo-wizard-notice ' . ( $notice['ok'] ? 'is-success' : 'is-error' ) ) . '" role="' . ( $notice['ok'] ? 'status' : 'alert' ) . '" tabindex="-1"><p>' . esc_html( $notice['message'] ) . '</p></div>';
		}
	}
}
