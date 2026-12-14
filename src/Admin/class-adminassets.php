<?php
/**
 * Styles and scripts of the Magnero SEO admin screens.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

/**
 * Enqueues the three stylesheets and the scripts of the Magnero SEO admin area (the settings page script, the shared interface script and, for one screen on request, the product
 * drawer script of the shop screen), from the plugin's own folder: no
 * external address, no package and no font service. All of it is requested only while one of the Magnero SEO admin screens
 * is being loaded (SettingsPage decides that and calls enqueue() from a hook that exists only for those screens), or while a
 * classic editor or a term screen that prints a Magnero SEO box is being loaded (the box classes call enqueue_embedded() for
 * their own screen), never on the front end, in the block editor or on another admin page. The one exception is the small script and style
 * that fold the groups of the plugin's entries of the admin menu (enqueue_menu_groups()): the menu is on every admin page, so they are too.
 *
 * The stylesheets are chained (tokens, components, app) and every rule in them sits below the `.magneroseo-admin` wrapper
 * that the page prints, so nothing else in the admin is restyled. The first script (admin.js) enhances the settings page; the
 * second (ui-enhancements.js) is the behaviour that every screen and every box shares: dialogs and drawers, toasts, the names of
 * scrolling tables, selection and filters of a list, tabs inside a panel, template tokens and the preview of a title, the media
 * library picker, the warning about unsaved changes of a form and the refresh of a running job. Both are deferred and enhance the
 * page only once they run: without them every screen and every setting is on the page and can be saved.
 *
 * The address of each file carries the plugin version and the start of the SHA-256 of that file's own content
 * ("0.1.0-0123456789ab"), so that a browser or a proxy that holds an earlier copy under the same plugin version fetches the new
 * file as soon as its content changes. The files hashed are the fixed ones named below, never a name from outside. The script of
 * the shared interface is enqueued only while its file is in the package, so that a package that lacks it is left with the plain
 * page and never with a request that fails.
 */
final class AdminAssets {

	/**
	 * Handle of the stylesheet with the palette and the local font.
	 */
	public const STYLE_TOKENS = 'magnero-seo-admin-tokens';

	/**
	 * Handle of the stylesheet with the shared controls.
	 */
	public const STYLE_COMPONENTS = 'magnero-seo-admin-components';

	/**
	 * Handle of the stylesheet with the layout of the pages.
	 */
	public const STYLE_APP = 'magnero-seo-admin';

	/**
	 * Handle of the script of the settings page.
	 */
	public const SCRIPT = 'magnero-seo-admin';

	/**
	 * Handle of the script of the shared interface behaviour.
	 */
	public const SCRIPT_UI = 'magnero-seo-admin-ui';

	/**
	 * Handle of the script of the product drawer of the shop screen (the SEO fields of one product).
	 */
	public const SCRIPT_COMMERCE = 'magnero-seo-commerce-editor';

	/**
	 * Handle of the script of the rows of the ACF field mapping (the card of the Titles screen).
	 */
	public const SCRIPT_CUSTOM_FIELDS = 'magnero-seo-custom-fields';

	/**
	 * Handle of the script and of the style that fold the groups of the Magnero SEO entries of the admin menu.
	 */
	public const MENU_GROUPS = 'magnero-seo-menu-groups';

	/**
	 * Handle of the script and of the style of the full screen setup wizard (with the tokens as the dependency of the style).
	 */
	public const SETUP_WIZARD = 'magnero-seo-setup-wizard';

	/**
	 * Handle of the script and of the style of the media library of WordPress (registered by WordPress, enqueued by wp_enqueue_media()).
	 */
	public const MEDIA_VIEWS = 'media-views';

	/**
	 * Folder of the files below the plugin folder.
	 */
	private const DIRECTORY = 'assets/admin/';

	/**
	 * How many characters of the SHA-256 digest of a file are added to its version.
	 */
	private const DIGEST_LENGTH = 12;

	/**
	 * Creates the asset loader.
	 *
	 * @param string $plugin_file Path of the main plugin file, from which the asset addresses are made.
	 * @param string $version     Version that is added to every address, so that a new release is fetched again.
	 */
	public function __construct(
		private readonly string $plugin_file,
		private readonly string $version,
	) {
	}

	/**
	 * The style handles, in the order they load.
	 *
	 * @return string[]
	 */
	public static function style_handles(): array {
		return array( self::STYLE_TOKENS, self::STYLE_COMPONENTS, self::STYLE_APP );
	}

	/**
	 * Enqueues the stylesheets and the scripts of a settings page and hands the scripts their data.
	 *
	 * @param array<string, mixed> $data Translated words and the screen list the script of the page needs.
	 * @param array<string, mixed> $ui   Data of the shared interface script (the preview of the titles, the refresh of a running job), without its words, which are added here.
	 */
	public function enqueue( array $data, array $ui = array() ): void {
		$this->enqueue_styles();

		wp_enqueue_script(
			self::SCRIPT,
			$this->url( 'admin.js' ),
			array(),
			$this->version_of( 'admin.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);

		// Tag, ampersand and quote characters are escaped, so that no text inside the data can end the script element.
		$json = wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );

		wp_add_inline_script( self::SCRIPT, 'window.magneroSeoAdmin = ' . ( false === $json ? '{}' : $json ) . ';', 'before' );

		$this->enqueue_interface( $ui, array( self::SCRIPT ) );
	}

	/**
	 * Enqueues what a classic editor box or a term screen needs: the stylesheets and the shared interface script (no settings page
	 * script, because such a screen is not a Magnero SEO page). The box prints the wrapper `magneroseo-admin magneroseo-embedded`
	 * that the stylesheets are scoped to.
	 *
	 * @param array<string, mixed> $ui Data of the shared interface script, without its words, which are added here.
	 */
	public function enqueue_embedded( array $ui = array() ): void {
		$this->enqueue_styles();
		$this->enqueue_interface( $ui, array() );
	}

	/**
	 * Enqueues the script of the product drawer of the shop screen, when its file is in the package. The shop screen asks for it only when it prints a drawer with SEO fields for a product the person
	 * may change (the screen's own checks come first), so it is never loaded for a person who cannot use it, on another screen or on the front end. The script reads everything it needs from the markup of
	 * the screen (the route of the editor, the limits and its sentences) and talks to the one route of the editor through the core script "wp-api-fetch", which brings the address and the nonce of the
	 * session: nothing is handed to it here, and it does not wait for the shared interface script.
	 */
	public function enqueue_commerce_editor(): void {
		if ( ! $this->has( 'commerce-editor.js' ) ) {
			return;
		}

		wp_enqueue_script(
			self::SCRIPT_COMMERCE,
			$this->url( 'commerce-editor.js' ),
			array( 'wp-api-fetch' ),
			$this->version_of( 'commerce-editor.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/**
	 * Enqueues the script of the rows of the ACF field mapping, when its file is in the package. It is a convenience (the card of the mapping is complete without it), takes no data from here
	 * (it reads the maximum, the row template and the types of the fields from the markup of the card), and is asked for only by the settings page for somebody who may change the settings.
	 */
	public function enqueue_custom_fields(): void {
		if ( ! $this->has( 'custom-fields.js' ) ) {
			return;
		}

		wp_enqueue_script(
			self::SCRIPT_CUSTOM_FIELDS,
			$this->url( 'custom-fields.js' ),
			array(),
			$this->version_of( 'custom-fields.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/**
	 * Enqueues the small script and style that fold the groups of the Magnero SEO entries of the admin menu, when the script is in the package. They are the
	 * only assets of the plugin on every admin page: the script touches only the sub entries of the top level entry it is given, and every rule of the style
	 * sits below the class that the script puts on that entry. The script is not deferred: print_menu_groups() prints it right after the menu.
	 *
	 * @param array<string, mixed> $groups The element id of the top level entry and its groups (words and page slugs of the entries).
	 */
	public function enqueue_menu_groups( array $groups ): void {
		if ( ! $this->has( 'menu-groups.js' ) ) {
			return;
		}

		wp_enqueue_style( self::MENU_GROUPS, $this->url( 'menu-groups.css' ), array(), $this->version_of( 'menu-groups.css' ) );
		wp_enqueue_script( self::MENU_GROUPS, $this->url( 'menu-groups.js' ), array(), $this->version_of( 'menu-groups.js' ), array( 'in_footer' => true ) );

		$json = wp_json_encode( $groups, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );

		wp_add_inline_script( self::MENU_GROUPS, 'window.magneroSeoMenuGroups = ' . ( false === $json ? '{}' : $json ) . ';', 'before' );
	}

	/**
	 * Enqueues the tokens, the stylesheet and the small script of the full screen setup wizard, and nothing else: the wizard prints its own document in place
	 * of the setup page (SetupPanel::serve_wizard()), which prints only these handles. The script is left out when it is not in the package; the wizard
	 * works without it.
	 *
	 * With $media (the identity step, where the logo is chosen) the media library of WordPress is enqueued too, but only for a user who may upload files
	 * and only with the script, which is what opens it. The stylesheet and the script of the wizard then depend on media-views, so the document, which
	 * prints only the handles of the wizard, prints the library with them and in the order of its dependencies.
	 *
	 * @param bool $media Whether the step shows the logo picker.
	 */
	public function enqueue_setup_wizard( bool $media = false ): void {
		$script = $this->has( 'setup-wizard.js' );
		$media  = $media && $script && current_user_can( 'upload_files' );

		if ( $media ) {
			wp_enqueue_media();
		}

		$this->enqueue_tokens();
		wp_enqueue_style( self::SETUP_WIZARD, $this->url( 'setup-wizard.css' ), $media ? array( self::STYLE_TOKENS, self::MEDIA_VIEWS ) : array( self::STYLE_TOKENS ), $this->version_of( 'setup-wizard.css' ) );

		if ( $script ) {
			wp_enqueue_script( self::SETUP_WIZARD, $this->url( 'setup-wizard.js' ), $media ? array( self::MEDIA_VIEWS ) : array(), $this->version_of( 'setup-wizard.js' ), array( 'in_footer' => true ) );
		}
	}

	/**
	 * Prints the menu script now, when it was enqueued and not printed yet (WordPress then leaves it out of the footer). Called right after the menu list.
	 */
	public function print_menu_groups(): void {
		if ( wp_script_is( self::MENU_GROUPS, 'enqueued' ) && ! wp_script_is( self::MENU_GROUPS, 'done' ) ) {
			wp_scripts()->do_items( array( self::MENU_GROUPS ) );
		}
	}

	/**
	 * Enqueues the design tokens (the font and the custom properties), the first stylesheet of the screens and of the setup wizard.
	 */
	private function enqueue_tokens(): void {
		wp_enqueue_style( self::STYLE_TOKENS, $this->url( 'tokens.css' ), array(), $this->version_of( 'tokens.css' ) );
	}

	/**
	 * Enqueues the three stylesheets.
	 */
	private function enqueue_styles(): void {
		$this->enqueue_tokens();
		wp_enqueue_style( self::STYLE_COMPONENTS, $this->url( 'components.css' ), array( self::STYLE_TOKENS ), $this->version_of( 'components.css' ) );
		wp_enqueue_style( self::STYLE_APP, $this->url( 'app.css' ), array( self::STYLE_COMPONENTS ), $this->version_of( 'app.css' ) );
	}

	/**
	 * Enqueues the script of the shared interface behaviour and hands it its words and its data, when its file is in the package.
	 *
	 * @param array<string, mixed> $ui   Data of the script, without its words.
	 * @param string[]             $deps Handles the script waits for.
	 */
	private function enqueue_interface( array $ui, array $deps ): void {
		if ( ! $this->has( 'ui-enhancements.js' ) ) {
			return;
		}

		wp_enqueue_script(
			self::SCRIPT_UI,
			$this->url( 'ui-enhancements.js' ),
			$deps,
			$this->version_of( 'ui-enhancements.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);

		$json = wp_json_encode( array_merge( $ui, array( 'text' => Ui::words() ) ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );

		wp_add_inline_script( self::SCRIPT_UI, 'window.magneroSeoUi = ' . ( false === $json ? '{}' : $json ) . ';', 'before' );
	}

	/**
	 * The address of a file of the admin assets.
	 *
	 * @param string $file File name below the assets folder.
	 */
	private function url( string $file ): string {
		return plugins_url( self::DIRECTORY . $file, $this->plugin_file );
	}

	/**
	 * Whether a file of the admin assets is in the package and can be read.
	 *
	 * @param string $file File name below the assets folder.
	 */
	private function has( string $file ): bool {
		$path = dirname( $this->plugin_file ) . '/' . self::DIRECTORY . $file;

		return is_file( $path ) && is_readable( $path );
	}

	/**
	 * The version of a file of the admin assets: the plugin version and the start of the SHA-256 of the file's content. When the
	 * file cannot be read the plugin version alone is used, so that a page is never left without a version.
	 *
	 * @param string $file File name below the assets folder (one of the fixed names that enqueue() uses).
	 */
	private function version_of( string $file ): string {
		$path   = dirname( $this->plugin_file ) . '/' . self::DIRECTORY . $file;
		$digest = is_file( $path ) && is_readable( $path ) ? hash_file( 'sha256', $path ) : false;

		return is_string( $digest ) ? $this->version . '-' . substr( $digest, 0, self::DIGEST_LENGTH ) : $this->version;
	}
}
