<?php
/**
 * The WooCommerce screen: shop plugin status, module preferences, the shop's special pages and the product SEO inventory.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use Closure;
use MagneroSEO\Domain\Commerce\CommercePrefs;
use MagneroSEO\Domain\Commerce\Dependency;
use MagneroSEO\Domain\Commerce\InventoryRow;
use MagneroSEO\Domain\Commerce\PageRoles;
use MagneroSEO\Domain\Commerce\ProductSource;
use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\MetaSchema;
use MagneroSEO\Domain\Url;
use MagneroSEO\Infrastructure\WordPress\Commerce\CommerceManagement;
use MagneroSEO\Infrastructure\WordPress\Commerce\CommercePrefsStore;
use MagneroSEO\Infrastructure\WordPress\Commerce\Dependencies;
use MagneroSEO\Infrastructure\WordPress\Commerce\InventoryReader;
use MagneroSEO\Infrastructure\WordPress\Commerce\PageIds;
use MagneroSEO\Infrastructure\WordPress\Editor\EditorRoutes;
use MagneroSEO\Infrastructure\WordPress\Editor\EditorService;
use MagneroSEO\Infrastructure\WordPress\Local\ManagementResult;
use MagneroSEO\Infrastructure\WordPress\PluginInspector;
use MagneroSEO\Infrastructure\WordPress\RestController;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use MagneroSEO\Modules\Registry;

/**
 * The content of the WooCommerce screen (it covers Easy Digital Downloads too): per shop plugin its state and the real steps when it is
 * not active (no product figure until then), why the module would print nothing, the preferences, the pages named as cart, checkout
 * and account, and a bounded product inventory per active plugin. Content only; the settings page calls render(). The one change is a
 * POST to "magneroseo_commerce" (nonce, the injected capability closure, manage_options by default), delegated to CommerceManagement; a GET changes nothing. No order or customer is
 * read: HPOS compatibility is declared through WooCompatibility, while Cart and Checkout block compatibility is not claimed.
 *
 * The preferences form carries the revision of the stored preferences it was made from ("prefs_revision": the one CommerceManagement::preferences_view() gave in the same fresh read as the values the form
 * shows) and saves through CommerceManagement::save_preferences_from(): a form that was opened before another change to the preferences was saved is refused and writes nothing, and a form that
 * carries no such revision, or a damaged one, is refused too. The panel has no other way to write the preferences.
 *
 * The preferences are shown in two tabs (Product schema, Store settings) but are ONE form: the form element is printed once, empty (PREFS_FORM), and the controls and the two save
 * buttons belong to it through their "form" attribute, so there is one revision, one nonce, one save and no second writer.
 *
 * The product drawer. Every line of the inventory has a drawer. Its facts, its variants and the answer to "would a Product node be written" are printed by the server from the line that
 * was read (CommerceManagement::describe(), which asks the module permission and the right to edit that very product again, so a person who may not edit a product gets its facts and a
 * sentence that says so, never a control). For a product the person may edit, the drawer also holds the place of the SEO fields: a section that the script commerce-editor.js fills
 * with the title, the description, the canonical address, the two robots switches and the six social fields. That script reads and writes through the ONE route of the editor,
 * "magnero-seo/v1/editor/{id}" (GET reads the stored document with its token, POST saves only the fields that were changed, with that token, in the one compare-and-swap of the SEO
 * document; its rights are the route's own), so this screen has no second writer of those fields. Saving is explicit (a button), a refused or conflicting save keeps what was typed, and the
 * script never reads or sends anything about orders, customers or downloads. Without the script (or without the closure that enqueues it) the section says where the fields are
 * changed (the product editor) and the link to it stays.
 */
final class CommercePanel {

	/**
	 * The admin-post action of the change.
	 */
	public const ACTION = 'magneroseo_commerce';

	/**
	 * The prefix of the nonce action of an operation.
	 */
	public const NONCE_PREFIX = self::ACTION . '_';

	/**
	 * The name of the posted array that holds the preferences.
	 */
	public const FIELD = self::ACTION . '_input';

	/**
	 * The name of the posted field that holds the revision of the stored preferences the form was made from.
	 */
	public const PREFS_REVISION = 'prefs_revision';

	/**
	 * The id of the one preferences form: it is printed once, empty, and the controls and the save buttons of the two tabs that show the preferences belong to it through
	 * their "form" attribute.
	 */
	private const PREFS_FORM = 'magneroseo-commerce-prefs-form';

	/**
	 * The query word of the notice after a change.
	 */
	private const DONE = self::ACTION . '_done';

	/**
	 * The query word of the page of the inventory.
	 */
	private const PAGE = self::ACTION . '_page';

	/**
	 * The query word of the shop plugin whose inventory is shown.
	 */
	private const SOURCE = self::ACTION . '_source';

	/**
	 * The service that validates and saves the preferences; the same one any other transport uses.
	 *
	 * @var CommerceManagement
	 */
	private CommerceManagement $management;

	/**
	 * Returns whether the current user may use this screen (the guard of the render and of the handler).
	 *
	 * @var Closure
	 */
	private Closure $can;

	/**
	 * Whether the closure that enqueues the script of the drawer has been called in this request.
	 *
	 * @var bool
	 */
	private bool $editor_enqueued = false;

	/**
	 * Creates the panel.
	 *
	 * @param CommercePrefsStore      $prefs         The stored preferences, which hold the module switch.
	 * @param Dependencies            $dependencies  The detector of the shop plugins.
	 * @param ProductSource[]         $sources       The shop plugin adapters.
	 * @param PageIds                 $pages         The reader of the shop plugins' special pages.
	 * @param InventoryReader         $inventory     The reader of the product inventory.
	 * @param SettingsRepository      $settings      The site settings (the schema switch).
	 * @param PluginInspector         $inspector     Detector of other SEO plugins.
	 * @param Registry                $modules       The module registry.
	 * @param CommerceManagement|null $management    The management service; the panel builds one that uses $can when none is given.
	 * @param Closure|null            $can           Returns whether the current user may use the screen (for example the Local grant of the roles gate); manage_options when none is given.
	 * @param Closure|null            $editor_assets Enqueues the script of the product drawer (commerce-editor.js, which needs the core script "wp-api-fetch") on this screen; called with nothing, at most once, and only when a drawer with SEO fields is printed. Without one the drawer stays what it is without the script.
	 */
	public function __construct(
		private readonly CommercePrefsStore $prefs,
		private readonly Dependencies $dependencies,
		private readonly array $sources,
		private readonly PageIds $pages,
		private readonly InventoryReader $inventory,
		private readonly SettingsRepository $settings,
		private readonly PluginInspector $inspector,
		private readonly Registry $modules,
		?CommerceManagement $management = null,
		?Closure $can = null,
		private readonly ?Closure $editor_assets = null,
	) {
		$this->can        = $can ?? static fn (): bool => current_user_can( 'manage_options' );
		$this->management = $management ?? new CommerceManagement( $prefs, $dependencies, $pages, $inventory, $sources, $this->can );
	}

	/**
	 * Hooks the form target.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * The address of the screen.
	 */
	public function screen_url(): string {
		return add_query_arg( 'page', AdminNavigation::SLUG_PREFIX . 'commerce', admin_url( 'admin.php' ) );
	}

	/**
	 * Prints the content of the screen.
	 */
	public function render(): void {
		if ( true !== ( $this->can )() ) {
			return;
		}

		$this->render_notice();
		$this->render_dependencies();

		// The three tabs of the original commerce screen, in the order the stored data is read (the status and the preferences, then the pages, then the products; the
		// original design opens with the products, which would read the inventory before the preferences): the product schema (what the module does and the preferences
		// that decide what is written), the store settings (the preferences about the shop's own pages, and those pages) and the products (the inventory and its drawers).
		// A link to a page of products carries the id of its card, inside the tab that holds it.
		echo '<div class="magneroseo-commerce-tabs" data-magneroseo-tabset data-magneroseo-label="' . esc_attr__( 'Shop SEO', 'magnero-seo' ) . '">';

		$view = $this->render_schema_tab();

		$this->render_store_tab( $view );
		$this->render_inventory();

		echo '</div>';
	}

	/**
	 * Prints the first tab: why the module would write nothing, and the preferences that decide what it writes (the module, the Product node, the shop plugin's own data,
	 * the ratings). The preferences are ONE form of the screen (see render_prefs()); this tab and the next one hold its controls.
	 *
	 * @return array{state: string, revision: string, preferences: CommercePrefs|null}|null The one fresh read of the preferences the form was made from, null when they cannot be read.
	 */
	private function render_schema_tab(): ?array {
		echo '<div id="magneroseo-commerce-schema" data-magneroseo-tabpanel data-label="' . esc_attr__( 'Product schema', 'magnero-seo' ) . '">';

		$this->render_status();

		$view = $this->render_prefs();

		echo '</div>';

		return $view;
	}

	/**
	 * Prints the second tab: the preferences about the shop's own pages (the second part of the one preferences form) and the pages the shop plugins name.
	 *
	 * @param array{state: string, revision: string, preferences: CommercePrefs|null}|null $view What render_prefs() read.
	 */
	private function render_store_tab( ?array $view ): void {
		echo '<div id="magneroseo-commerce-store" data-magneroseo-tabpanel data-label="' . esc_attr__( 'Store settings', 'magnero-seo' ) . '">';

		$this->render_store_prefs( $view );
		$this->render_pages();

		echo '</div>';
	}

	/**
	 * The form target: checks the capability and the nonce, stores the preferences and goes back to the screen.
	 */
	public function handle(): void {
		if ( true !== ( $this->can )() ) {
			wp_die( esc_html__( 'You are not allowed to manage these settings.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		// A nonce in the address of a GET must never be enough: only a posted form changes preferences.
		if ( ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' !== $_SERVER['REQUEST_METHOD'] ) || ( ! isset( $_SERVER['REQUEST_METHOD'] ) && array() === $_POST ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Method check precedes nonce verification.
			wp_die( esc_html__( 'Only POST requests are accepted.', 'magnero-seo' ), '', array( 'response' => 405 ) );
		}

		check_admin_referer( self::NONCE_PREFIX . 'prefs' );

		$posted = $this->posted_fields();
		$input  = array();

		foreach ( array_keys( CommercePrefs::defaults()->choices() ) as $key ) {
			$input[ $key ] = isset( $posted[ $key ] );
		}

		$result = $this->management->save_preferences_from( $input, $this->posted_revision() );

		if ( ! $result->ok() ) {
			$this->refuse(
				match ( $result->code ) {
					ManagementResult::INVALID => $this->without_basis( $result->issues ) ? __( 'The form does not say which stored preferences it was made from. Nothing was saved; reload the screen and try again.', 'magnero-seo' ) : __( 'The preferences were not valid. Nothing was saved.', 'magnero-seo' ),
					ManagementResult::BLOCKED => __( 'The stored commerce preferences were written by a newer version of this plugin, or are damaged. Nothing was saved and the stored data was not changed.', 'magnero-seo' ),
					ManagementResult::FORBIDDEN => __( 'You are not allowed to manage these settings.', 'magnero-seo' ),
					ManagementResult::STALE => __( 'The stored preferences were changed after this form was opened, so nothing was saved. Reload the screen and make the change again.', 'magnero-seo' ),
					default => __( 'The preferences could not be stored. Nothing was saved; reload the screen and try again.', 'magnero-seo' ),
				}
			);
		}

		wp_safe_redirect( add_query_arg( self::DONE, 'prefs', $this->screen_url() ) );
		exit;
	}

	/**
	 * Ends the request with a reason and a way back. Nothing was stored.
	 *
	 * @param string $message The reason.
	 */
	private function refuse( string $message ): never {
		wp_die(
			esc_html( $message ),
			'',
			array(
				'response'  => 409,
				'back_link' => true,
			)
		);
	}

	/**
	 * The posted preferences, unslashed and otherwise exactly as posted.
	 *
	 * @return array<array-key, mixed>
	 */
	private function posted_fields(): array {
		// The nonce handle() accepted is verified again at the read: nothing is read without it.
		if ( ! isset( $_POST['_wpnonce'] ) || false === wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::NONCE_PREFIX . 'prefs' ) ) {
			return array();
		}

		$posted = isset( $_POST[ self::FIELD ] ) && is_array( $_POST[ self::FIELD ] ) ? map_deep( wp_unslash( $_POST[ self::FIELD ] ), 'sanitize_text_field' ) : array();

		return is_array( $posted ) ? $posted : array();
	}

	/**
	 * The revision of the stored preferences that the posted form says it was made from, cleaned; an empty text when it is missing or not a text.
	 */
	private function posted_revision(): string {
		// The nonce handle() accepted is verified again at the read. It is only a basis: CommerceManagement judges its form and compares it with the stored preferences.
		if ( ! isset( $_POST['_wpnonce'] ) || false === wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::NONCE_PREFIX . 'prefs' ) ) {
			return '';
		}

		return isset( $_POST[ self::PREFS_REVISION ] ) && is_string( $_POST[ self::PREFS_REVISION ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::PREFS_REVISION ] ) ) : '';
	}

	/**
	 * Whether a refusal of the preferences is about the form's revision (none, or one that is not a revision) rather than about a choice.
	 *
	 * @param Issue[] $issues The issues of the refusal.
	 */
	private function without_basis( array $issues ): bool {
		foreach ( $issues as $issue ) {
			if ( 'revision' === $issue->path ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * A word of the query string, cleaned. Navigation only: nothing is changed by a request that carries it.
	 *
	 * @param string $key The query word.
	 */
	private function query_value( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only: the notice, the page number and the source change nothing, and each is read as a plain whole number or one word of a fixed list.
		return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_key( wp_unslash( $_GET[ $key ] ) ) : '';
	}

	/**
	 * The notice after a change.
	 */
	private function render_notice(): void {
		if ( 'prefs' === $this->query_value( self::DONE ) ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'The preferences were saved.', 'magnero-seo' ) . '</p></div>';
		}
	}

	/**
	 * One card per shop plugin: its state, and what to do when it is not active.
	 */
	private function render_dependencies(): void {
		echo '<div class="magneroseo-cards">';

		foreach ( $this->dependencies->all() as $dependency ) {
			$label = Dependency::WOOCOMMERCE === $dependency->id ? 'WooCommerce' : 'Easy Digital Downloads';
			$class = match ( $dependency->state ) {
				Dependency::ACTIVE => 'is-success',
				Dependency::INSTALLED => 'is-warning',
				default => 'is-neutral',
			};
			$word = match ( $dependency->state ) {
				Dependency::ACTIVE => __( 'Active', 'magnero-seo' ),
				Dependency::INSTALLED => __( 'Installed, not active', 'magnero-seo' ),
				default => __( 'Not installed', 'magnero-seo' ),
			};

			echo '<article class="magneroseo-card"><header><h3>' . esc_html( $label ) . '</h3><span class="magneroseo-badge ' . esc_attr( $class ) . '">' . esc_html( $word ) . '</span></header>';
			echo '<p>' . esc_html( $this->dependency_text( $dependency, $label ) ) . '</p>';

			if ( Dependency::MISSING === $dependency->state ) {
				echo '<p><a class="button" href="' . esc_url( admin_url( 'plugin-install.php?s=' . rawurlencode( $label ) . '&tab=search&type=term' ) ) . '">' . esc_html__( 'Search the plugin directory', 'magnero-seo' ) . '</a></p>';
			} elseif ( Dependency::INSTALLED === $dependency->state ) {
				echo '<p><a class="button" href="' . esc_url( admin_url( 'plugins.php' ) ) . '">' . esc_html__( 'Open the Plugins screen', 'magnero-seo' ) . '</a></p>';
			}

			echo '</article>';
		}

		echo '</div>';
	}

	/**
	 * What to say about one shop plugin.
	 *
	 * @param Dependency $dependency The state of the plugin.
	 * @param string     $label      Its name.
	 */
	private function dependency_text( Dependency $dependency, string $label ): string {
		if ( Dependency::MISSING === $dependency->state ) {
			return sprintf(
				/* translators: %s: plugin name */
				__( '%1$s is not installed on this site, so there are no products to describe. To use this module with it: open Plugins, Add New Plugin, search for %2$s, install and activate it, then come back to this screen. Nothing here is measured or shown for products until it is active.', 'magnero-seo' ),
				$label,
				$label
			);
		}

		if ( Dependency::INSTALLED === $dependency->state ) {
			return sprintf(
				/* translators: %s: plugin name */
				__( '%s is installed but not active. Activate it on the Plugins screen; until then this module reads no products and changes nothing.', 'magnero-seo' ),
				$label
			);
		}

		$text = sprintf(
			/* translators: 1: plugin name, 2: version number */
			__( '%1$s %2$s is active. Products are read only through its own product functions; orders and customers are never read. That this plugin version works with Magnero SEO has not been tested here.', 'magnero-seo' ),
			$label,
			'' === $dependency->version ? '' : $dependency->version
		);

		return Dependency::WOOCOMMERCE === $dependency->id
			? $text . ' ' . __( 'High-performance order storage (HPOS) is declared compatible because this plugin never reads or writes orders. Compatibility with the Cart and Checkout blocks is not claimed: the cart, checkout and account pages are only identified by the page ID WooCommerce reports.', 'magnero-seo' )
			: $text;
	}

	/**
	 * Why the module would write or change nothing right now.
	 */
	private function render_status(): void {
		$reasons = array();

		if ( ! $this->prefs->enabled() ) {
			$reasons[] = __( 'The commerce module is switched off under Preferences.', 'magnero-seo' );
		} elseif ( ! ( $this->modules->status()['commerce']['active'] ?? false ) ) {
			$reasons[] = __( 'The module is on but not running yet; it starts with the next page load.', 'magnero-seo' );
		}

		if ( ! $this->settings->get()->schema_enabled() ) {
			$reasons[] = __( 'The Schema module is off, and no structured data is printed while it is.', 'magnero-seo' );
		}

		if ( array() !== $this->inspector->conflicts() ) {
			$reasons[] = __( 'Another SEO plugin is active and owns the page head.', 'magnero-seo' );
		}

		if ( ! $this->any_available() ) {
			$reasons[] = __( 'No shop plugin is active, so there are no products and no shop pages.', 'magnero-seo' );
		}

		if ( ! $this->prefs->readable() ) {
			$reasons[] = __( 'The stored commerce preferences were written by a newer version of this plugin, or are damaged; nothing is changed on the site from them and they cannot be saved here.', 'magnero-seo' );
		}

		echo '<div class="magneroseo-card" id="magneroseo-commerce-status"><h3>' . esc_html__( 'What this module does', 'magnero-seo' );
		Ui::tip( __( 'While it is on, a product page gets Product structured data built from the product data the shop plugin reports (price, currency, stock, SKU, GTIN, brand, images, and real approved reviews with ratings). A WooCommerce product that has variants is written as a product group whose variants each state their own price, SKU, GTIN and address; when the shop has more variants than are read (50), nothing is written and the shop plugin\'s own data stays. Where that was written, the shop plugin\'s own Product data for the same product is left out so the page does not carry two. The cart, checkout and account pages are noindex by default. Nothing is invented: a missing field is left out.', 'magnero-seo' ), __( 'What this module does', 'magnero-seo' ), 'magneroseo-commerce-status-about' );
		echo '</h3>';

		if ( array() === $reasons ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'Nothing stops the module right now.', 'magnero-seo' ) . '</p>';
		} else {
			echo '<ul class="magneroseo-list">';

			foreach ( $reasons as $reason ) {
				echo '<li>' . esc_html( $reason ) . '</li>';
			}

			echo '</ul>';
		}

		echo '</div>';
	}

	/**
	 * The preferences form, first part. The preferences are ONE form with one revision, one nonce and one save (CommerceManagement::save_preferences_from()); they are shown
	 * in two tabs, so the form element is printed once, empty, here, and every control of both tabs belongs to it through its "form" attribute (see PREFS_FORM). This part holds
	 * the module switch and what is written for a product; render_store_prefs() holds the shop's own pages.
	 *
	 * @return array{state: string, revision: string, preferences: CommercePrefs|null}|null The one fresh read the form was made from, null when it cannot be read.
	 */
	private function render_prefs(): ?array {
		// ONE fresh read gives the values of the form and the revision it carries, so the form never shows one document and vouches for another.
		$view  = $this->management->preferences_view();
		$prefs = null === $view ? null : $view['preferences'];

		echo '<div class="magneroseo-card" id="magneroseo-commerce-preferences"><h3>' . esc_html__( 'Preferences', 'magnero-seo' ) . '</h3>';

		if ( null === $view || null === $prefs ) {
			Ui::state( 'error', __( 'The preferences cannot be used', 'magnero-seo' ), __( 'The stored preferences cannot be read, so they cannot be changed here.', 'magnero-seo' ), __( 'Reload the screen', 'magnero-seo' ), $this->screen_url(), true );
			echo '</div>';

			return $view;
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="' . esc_attr( self::PREFS_FORM ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" /><input type="hidden" name="' . esc_attr( self::PREFS_REVISION ) . '" value="' . esc_attr( $view['revision'] ) . '" /><input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::NONCE_PREFIX . 'prefs' ) ) . '" />';
		echo '</form>';
		echo '<table class="form-table" role="presentation">';

		$this->checkbox_row( 'enabled', __( 'Commerce module', 'magnero-seo' ), $prefs->enabled, __( 'Switch the module on: nothing below works while it is off.', 'magnero-seo' ) );
		$this->checkbox_row( 'product_schema', __( 'Product structured data', 'magnero-seo' ), $prefs->product_schema, __( 'Write Product structured data on a product page.', 'magnero-seo' ) );
		$this->checkbox_row( 'replace_core_schema', __( 'Replace the shop plugin\'s data', 'magnero-seo' ), $prefs->replace_core_schema, __( 'Leave out WooCommerce\'s own Product data of a product, but only where ours was written on that page. If ours is not written, WooCommerce\'s stays.', 'magnero-seo' ) );
		$this->checkbox_row( 'include_reviews', __( 'Ratings and reviews', 'magnero-seo' ), $prefs->include_reviews, __( 'Include the rating (computed from the ratings customers gave) and up to five approved reviews that carry a rating. Never invented: no ratings, no rating data.', 'magnero-seo' ) );
		echo '</table><p>';
		submit_button(
			__( 'Save preferences', 'magnero-seo' ),
			'primary',
			'submit',
			false,
			array(
				'id'   => 'magneroseo-commerce-prefs-save',
				'form' => self::PREFS_FORM,
			)
		);
		echo '</p></div>';

		return $view;
	}

	/**
	 * The preferences form, second part: what the shop's own pages are told (the cart, the checkout, the account pages and the sorted or filtered listings). The controls and the
	 * save button belong to the same one form as the first part, through their "form" attribute; nothing is posted twice and nothing has a second writer.
	 *
	 * @param array{state: string, revision: string, preferences: CommercePrefs|null}|null $view What render_prefs() read.
	 */
	private function render_store_prefs( ?array $view ): void {
		$prefs = null === $view ? null : $view['preferences'];

		echo '<div class="magneroseo-card" id="magneroseo-commerce-store-preferences"><h3>' . esc_html__( 'Store settings', 'magnero-seo' ) . '</h3>';

		if ( null === $prefs ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'The stored preferences cannot be read, so they cannot be changed here.', 'magnero-seo' ) . '</p></div>';

			return;
		}

		echo '<table class="form-table" role="presentation">';

		$this->checkbox_row( 'noindex_cart', __( 'Cart page', 'magnero-seo' ), $prefs->noindex_cart, __( 'Noindex by default. An explicit "index" set on the page itself still wins.', 'magnero-seo' ) );
		$this->checkbox_row( 'noindex_checkout', __( 'Checkout pages', 'magnero-seo' ), $prefs->noindex_checkout, __( 'Noindex by default (checkout, order received, payment failed).', 'magnero-seo' ) );
		$this->checkbox_row( 'noindex_account', __( 'Account pages', 'magnero-seo' ), $prefs->noindex_account, __( 'Noindex by default (the customer\'s own area and order history).', 'magnero-seo' ) );
		$this->checkbox_row( 'noindex_filters', __( 'Sorted and filtered listings', 'magnero-seo' ), $prefs->noindex_filters, __( 'Noindex WooCommerce shop and product category, tag and brand pages whose address sorts or filters the list (orderby, min_price, max_price, rating_filter, filtering, filter_*, query_type_*). The plain listing is not changed.', 'magnero-seo' ) );

		echo '</table><p>';
		submit_button(
			__( 'Save preferences', 'magnero-seo' ),
			'primary',
			'submit',
			false,
			array(
				'id'   => 'magneroseo-commerce-prefs-save-store',
				'form' => self::PREFS_FORM,
			)
		);
		echo '</p></div>';
	}

	/**
	 * Prints a checkbox row of the preferences form.
	 *
	 * @param string $key     The preference.
	 * @param string $label   The row label.
	 * @param bool   $checked Whether it is on.
	 * @param string $text    The text next to the box.
	 */
	private function checkbox_row( string $key, string $label, bool $checked, string $text ): void {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td><label class="magneroseo-toggle-label"><input type="checkbox" name="' . esc_attr( self::FIELD . '[' . $key . ']' ) . '" value="1"' . checked( $checked, true, false ) . ' form="' . esc_attr( self::PREFS_FORM ) . '" /> ' . esc_html( $text ) . '</label></td></tr>';
	}

	/**
	 * The pages the shop plugins name as cart, checkout and account, with the default that applies to each.
	 */
	private function render_pages(): void {
		$prefs = $this->prefs->prefs() ?? CommercePrefs::defaults();

		echo '<div class="magneroseo-card" id="magneroseo-commerce-pages"><h3>' . esc_html__( 'Cart, checkout and account pages', 'magnero-seo' ) . '</h3>';

		if ( ! $this->any_available() ) {
			Ui::state( 'disconnected', __( 'No shop plugin is active', 'magnero-seo' ), __( 'So no page is named. Activate WooCommerce or Easy Digital Downloads to see them.', 'magnero-seo' ), __( 'Open the Plugins screen', 'magnero-seo' ), admin_url( 'plugins.php' ), true );
			echo '</div>';

			return;
		}

		Ui::table_open( __( 'Cart, checkout and account pages', 'magnero-seo' ), 'magneroseo-commerce-pages-table' );
		echo '<thead><tr><th>' . esc_html__( 'Kind', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Page', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Noindex by default', 'magnero-seo' ) . '</th></tr></thead><tbody>';

		foreach ( $this->pages->ids() as $role => $ids ) {
			$name = match ( $role ) {
				PageRoles::CART => __( 'Cart', 'magnero-seo' ),
				PageRoles::CHECKOUT => __( 'Checkout', 'magnero-seo' ),
				default => __( 'Account', 'magnero-seo' ),
			};

			echo '<tr><td>' . esc_html( $name ) . '</td><td>';

			if ( array() === $ids ) {
				echo esc_html__( 'Not set in the shop plugin', 'magnero-seo' );
			}

			foreach ( $ids as $id ) {
				$link = get_edit_post_link( $id );

				echo '<div>' . ( is_string( $link ) ? '<a href="' . esc_url( $link ) . '">' : '' ) . esc_html( get_the_title( $id ) . ' (#' . $id . ')' ) . ( is_string( $link ) ? '</a>' : '' ) . '</div>';
			}

			echo '</td><td>' . esc_html( PageRoles::default_noindex( $role, $prefs ) ? __( 'Yes', 'magnero-seo' ) : __( 'No', 'magnero-seo' ) ) . '</td></tr>';
		}

		echo '</tbody>';
		Ui::table_close();
		echo '</div>';
	}

	/**
	 * The product inventory of each active shop plugin.
	 */
	private function render_inventory(): void {
		$active = array_values( array_filter( $this->sources, static fn ( ProductSource $source ): bool => $source->is_available() ) );

		echo '<div class="magneroseo-card" id="magneroseo-commerce-inventory" data-magneroseo-tabpanel data-label="' . esc_attr__( 'Products', 'magnero-seo' ) . '" data-magneroseo-commerce-config="' . esc_attr( (string) wp_json_encode( $this->editor_config() ) ) . '"><h3>' . esc_html__( 'Product SEO inventory', 'magnero-seo' ) . '</h3>';

		if ( array() === $active ) {
			Ui::state( 'disconnected', __( 'No shop plugin is active', 'magnero-seo' ), __( 'There are no products to list. Nothing is measured or shown here until a shop plugin is active.', 'magnero-seo' ), __( 'Open the Plugins screen', 'magnero-seo' ), admin_url( 'plugins.php' ), true );
			echo '</div>';

			return;
		}

		$wanted = $this->query_value( self::SOURCE );
		$source = $active[0];
		$page   = max( 1, (int) $this->query_value( self::PAGE ) );

		foreach ( $active as $candidate ) {
			if ( $candidate->provider() === $wanted ) {
				$source = $candidate;
			}
		}

		if ( count( $active ) > 1 ) {
			echo '<div class="magneroseo-filters" role="group" aria-label="' . esc_attr__( 'Shop plugin', 'magnero-seo' ) . '">';

			foreach ( $active as $candidate ) {
				echo '<a href="' . esc_url( add_query_arg( self::SOURCE, $candidate->provider(), $this->screen_url() ) . '#magneroseo-commerce-inventory' ) . '"' . ( $candidate->provider() === $source->provider() ? ' aria-current="true"' : '' ) . '>' . esc_html( Dependency::WOOCOMMERCE === $candidate->provider() ? 'WooCommerce' : 'Easy Digital Downloads' ) . '</a>';
			}

			echo '</div>';
		}

		$list = $this->inventory->page( $source, $page );

		echo '<p>' . esc_html(
			sprintf(
				/* translators: 1: number of products, 2: page, 3: number of pages */
				_n( '%1$d product. Page %2$d of %3$d.', '%1$d products. Page %2$d of %3$d.', $list['total'], 'magnero-seo' ),
				$list['total'],
				$list['page'],
				$list['pages']
			)
		) . '</p>';

		if ( $list['capped'] ) {
			echo '<p class="magneroseo-note">' . esc_html(
				sprintf(
					/* translators: %d: the most products listed */
					__( 'Only the first %d products are listed.', 'magnero-seo' ),
					InventoryReader::PER_PAGE * InventoryReader::MAX_PAGES
				)
			) . '</p>';
		}

		if ( array() === $list['rows'] ) {
			Ui::state( 'empty', __( 'There are no products yet', 'magnero-seo' ), __( 'Add a product in the shop plugin and it will be listed here.', 'magnero-seo' ), '', '', true );
			echo '</div>';

			return;
		}

		$this->render_counts( $list['rows'] );
		$this->render_tools();
		$this->render_rows( $source, $list['rows'] );
		$this->render_pager( $source, $list['page'], $list['pages'] );

		echo '</div>';
	}

	/**
	 * The tool bar of the product list: a search of the products on this page, and a filter for the ones that miss something (the script shows it).
	 */
	private function render_tools(): void {
		echo '<div class="magneroseo-toolbar" data-magneroseo-filter="magneroseo-commerce-products" data-magneroseo-filter-items="tbody tr" hidden>';
		echo '<div class="magneroseo-toolbar-group"><span class="magneroseo-search"><label class="screen-reader-text" for="magneroseo-commerce-filter">' . esc_html__( 'Search the products on this page', 'magnero-seo' ) . '</label>';
		echo '<input type="search" id="magneroseo-commerce-filter" data-magneroseo-filter-search placeholder="' . esc_attr__( 'Search the products on this page', 'magnero-seo' ) . '" autocomplete="off" /></span>';
		echo '<div class="magneroseo-filters" role="group" aria-label="' . esc_attr__( 'Filter the products on this page', 'magnero-seo' ) . '">';
		echo '<button type="button" data-magneroseo-filter-value="all" aria-pressed="true">' . esc_html__( 'All', 'magnero-seo' ) . '</button>';
		echo '<button type="button" data-magneroseo-filter-value="attention" aria-pressed="false">' . esc_html__( 'Missing something', 'magnero-seo' ) . '</button></div></div>';
		echo '<p class="magneroseo-result-count magneroseo-toolbar-end" data-magneroseo-filter-count role="status"></p></div>';
	}

	/**
	 * What is missing most on this page, as counts.
	 *
	 * @param InventoryRow[] $rows The lines of the page.
	 */
	private function render_counts( array $rows ): void {
		echo '<p class="magneroseo-note">' . esc_html__( 'Missing on this page:', 'magnero-seo' ) . ' ';

		$parts = array();

		foreach ( InventoryRow::count_issues( $rows ) as $code => $count ) {
			if ( $count > 0 ) {
				$parts[] = $this->issue_label( $code ) . ': ' . $count;
			}
		}

		echo esc_html( array() === $parts ? __( 'nothing.', 'magnero-seo' ) : implode( '; ', $parts ) ) . '</p>';
	}

	/**
	 * The table of the products of a page.
	 *
	 * @param ProductSource  $source The shop plugin adapter the lines are from.
	 * @param InventoryRow[] $rows   The lines of the page.
	 */
	private function render_rows( ProductSource $source, array $rows ): void {
		Ui::table_open( __( 'Products on this page', 'magnero-seo' ), 'magneroseo-commerce-products' );
		echo '<thead><tr><th>' . esc_html__( 'Product', 'magnero-seo' ) . '</th><th>' . esc_html__( 'SKU', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Price', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Stock', 'magnero-seo' ) . '</th><th>' . esc_html__( 'GTIN', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Brand', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Images', 'magnero-seo' ) . '</th><th>' . esc_html__( 'SEO title', 'magnero-seo' ) . '</th><th>' . esc_html__( 'SEO description', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Missing', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Details', 'magnero-seo' ) . '</th></tr></thead><tbody>';

		foreach ( $rows as $row ) {
			$link  = get_edit_post_link( $row->id );
			$facts = $row->facts;
			$yes   = __( 'Yes', 'magnero-seo' );
			$none  = '—';

			echo '<tr' . ( array() === $row->issues() ? '' : ' data-magneroseo-attention' ) . '><td>' . ( is_string( $link ) ? '<a href="' . esc_url( $link ) . '">' : '' ) . '<strong>' . esc_html( $row->title ) . '</strong>' . ( is_string( $link ) ? '</a>' : '' ) . '<br />' . esc_html( $row->status . ( $row->noindex ? ' · noindex' : '' ) ) . '</td>';
			echo '<td>' . esc_html( null === $facts || '' === $facts->sku ? $none : $facts->sku ) . '</td>';
			echo '<td>' . esc_html( $this->price_words( $row ) ) . '</td>';
			echo '<td>' . esc_html( $this->stock_words( $row ) ) . '</td>';
			echo '<td>' . esc_html( null === $facts || '' === $facts->gtin ? $none : $facts->gtin ) . '</td>';
			echo '<td>' . esc_html( null === $facts || '' === $facts->brand ? $none : $facts->brand ) . '</td>';
			echo '<td>' . esc_html( null === $facts ? $none : (string) count( $facts->images ) ) . '</td>';
			echo '<td>' . esc_html( $row->seo_title ? $yes : $none ) . '</td><td>' . esc_html( $row->seo_description ? $yes : $none ) . '</td>';
			echo '<td>' . ( array() === $row->issues() ? '<span class="magneroseo-badge is-success">' . esc_html__( 'Nothing', 'magnero-seo' ) . '</span>' : '<span class="magneroseo-badge is-warning">' . esc_html( implode( ', ', array_map( array( $this, 'issue_label' ), $row->issues() ) ) ) . '</span>' ) . '</td>';
			echo '<td>';
			Ui::layer_link(
				'magneroseo-product-' . $row->id,
				__( 'Details', 'magnero-seo' ),
				sprintf(
					/* translators: %s: the name of a product */
					__( 'Details of %s', 'magnero-seo' ),
					$row->title
				)
			);
			echo '</td></tr>';
		}

		echo '</tbody>';
		Ui::table_close();

		// The detail of each product of the page, as a drawer that the script opens from the row; without the script it is a card below the table, reached by the link.
		foreach ( $rows as $row ) {
			$this->render_product_drawer( $source, $row );
		}
	}

	/**
	 * The drawer of one product: every fact the inventory has about it (a variable product states its variants, not one price), what is missing, whether a Product node would be written
	 * and, for a person who may edit the product, the place of its SEO fields, which the script of the drawer fills (see the class description). The facts come from the line that was read,
	 * through CommerceManagement::describe(); a person who may not edit the product sees the facts and a sentence, and no control.
	 *
	 * @param ProductSource $source The shop plugin adapter the line is from.
	 * @param InventoryRow  $row    The product line.
	 */
	private function render_product_drawer( ProductSource $source, InventoryRow $row ): void {
		$view   = $this->management->describe( $source->provider(), $row );
		$link   = get_edit_post_link( $row->id );
		$facts  = $row->facts;
		$none   = '—';
		$issues = array_map( array( $this, 'issue_label' ), $row->issues() );
		$count  = null === $facts || null === $facts->variants ? 0 : count( $facts->variants->variants );

		Ui::layer_open( 'magneroseo-product-' . $row->id, $row->title, 'drawer' );
		echo '<dl class="magneroseo-facts">';
		echo '<div><dt>' . esc_html__( 'Status', 'magnero-seo' ) . '</dt><dd>' . esc_html( $row->status ) . '</dd></div>';
		echo '<div><dt>' . esc_html__( 'Search visibility', 'magnero-seo' ) . '</dt><dd>' . esc_html( $row->noindex ? __( 'Set to noindex', 'magnero-seo' ) : __( 'Not set to noindex', 'magnero-seo' ) ) . '</dd></div>';
		echo '<div><dt>' . esc_html__( 'Price', 'magnero-seo' ) . '</dt><dd>' . esc_html( $this->price_words( $row ) ) . '</dd></div>';
		echo '<div><dt>' . esc_html__( 'Stock', 'magnero-seo' ) . '</dt><dd>' . esc_html( $this->stock_words( $row ) ) . '</dd></div>';
		echo '<div><dt>' . esc_html__( 'SKU', 'magnero-seo' ) . '</dt><dd>' . esc_html( null === $facts || '' === $facts->sku ? $none : $facts->sku ) . '</dd></div>';
		echo '<div><dt>' . esc_html__( 'GTIN', 'magnero-seo' ) . '</dt><dd>' . esc_html( null === $facts || '' === $facts->gtin ? $none : $facts->gtin ) . '</dd></div>';
		echo '<div><dt>' . esc_html__( 'Brand', 'magnero-seo' ) . '</dt><dd>' . esc_html( null === $facts || '' === $facts->brand ? $none : $facts->brand ) . '</dd></div>';
		echo '<div><dt>' . esc_html__( 'Images', 'magnero-seo' ) . '</dt><dd>' . esc_html( null === $facts ? $none : (string) count( $facts->images ) ) . '</dd></div>';

		if ( $count > 0 ) {
			echo '<div><dt>' . esc_html__( 'Variants', 'magnero-seo' ) . '</dt><dd>' . esc_html( $this->variants_words( $row ) ) . '</dd></div>';
		}

		echo '<div><dt>' . esc_html__( 'SEO title', 'magnero-seo' ) . '</dt><dd>' . esc_html( $row->seo_title ? __( 'Set', 'magnero-seo' ) : __( 'Not set', 'magnero-seo' ) ) . '</dd></div>';
		echo '<div><dt>' . esc_html__( 'SEO description', 'magnero-seo' ) . '</dt><dd>' . esc_html( $row->seo_description ? __( 'Set', 'magnero-seo' ) : __( 'Not set', 'magnero-seo' ) ) . '</dd></div>';
		echo '<div><dt>' . esc_html__( 'Missing', 'magnero-seo' ) . '</dt><dd>' . esc_html( array() === $issues ? __( 'Nothing', 'magnero-seo' ) : implode( ', ', $issues ) ) . '</dd></div>';
		echo '</dl>';

		if ( null === $view ) {
			Ui::state( 'locked', __( 'You cannot change this product here', 'magnero-seo' ), __( 'Your account may not edit this product, so its SEO fields cannot be changed from this screen.', 'magnero-seo' ), '', '', true );
		} else {
			$this->render_product_view( $view );
			$this->render_editor_mount( $source, $row );
		}

		Ui::layer_foot( 'drawer' );

		if ( null !== $view ) {
			echo '<button type="button" class="button button-primary" data-magneroseo-commerce-save hidden disabled>' . esc_html__( 'Save SEO fields', 'magnero-seo' ) . '</button>';
			echo '<button type="button" class="button" data-magneroseo-commerce-discard hidden>' . esc_html__( 'Discard my edits', 'magnero-seo' ) . '</button>';
		}

		if ( is_string( $link ) ) {
			echo '<a class="button' . ( null === $view ? ' button-primary' : '' ) . '" href="' . esc_url( $link ) . '">' . esc_html__( 'Edit the product', 'magnero-seo' ) . '</a>';
		}

		echo '<button type="button" class="button" data-magneroseo-close>' . esc_html__( 'Close', 'magnero-seo' ) . '</button>';
		Ui::layer_close( true );
	}

	/**
	 * What the drawer says about the facts of a product that the person may edit: the variants of a product that has them (a table), what was left out of its facts, and whether a Product
	 * node would be written from them and, if not, why. Everything is printed from the fixed words of the view; a word this version does not describe is left out, never printed raw.
	 *
	 * @param array<string, mixed> $view What CommerceManagement::describe() answered.
	 */
	private function render_product_view( array $view ): void {
		$variants = is_array( $view['variants'] ?? null ) ? $view['variants'] : array();
		$axes     = is_array( $view['axes'] ?? null ) ? $view['axes'] : array();
		$product  = is_array( $view['product'] ?? null ) ? $view['product'] : array();
		$schema   = is_array( $view['schema'] ?? null ) ? $view['schema'] : array();
		$notes    = is_array( $view['notes'] ?? null ) ? $view['notes'] : array();
		$id       = is_int( $product['id'] ?? null ) ? $product['id'] : 0;

		if ( array() !== $variants ) {
			$this->render_variants_table( $id, $variants, $axes );
		}

		if ( true === ( $view['capped'] ?? false ) ) {
			echo '<p class="magneroseo-note">' . esc_html(
				sprintf(
					/* translators: 1: number of variants the shop reports, 2: number of variants that were read */
					__( 'The shop reports %1$d variants and only %2$d are read. A product group is not written for this product: the shop plugin\'s own structured data stays.', 'magnero-seo' ),
					is_int( $product['variants_total'] ?? null ) ? $product['variants_total'] : 0,
					count( $variants )
				)
			) . '</p>';
		}

		$reasons = array_values( array_filter( array_map( array( $this, 'reason_label' ), is_array( $schema['reasons'] ?? null ) ? $schema['reasons'] : array() ) ) );

		if ( true === ( $schema['node'] ?? false ) ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'From these facts a Product structured data node can be written (when the module and the schema are on and the page may be indexed).', 'magnero-seo' ) . '</p>';
		} elseif ( array() !== $reasons ) {
			echo '<p class="magneroseo-note">' . esc_html( __( 'No Product structured data node is written from these facts:', 'magnero-seo' ) . ' ' . implode( '; ', $reasons ) . '.' ) . '</p>';
		}

		$left_out = array_values( array_filter( array_map( array( $this, 'note_label' ), $notes ) ) );

		if ( array() !== $left_out ) {
			echo '<details class="magneroseo-details"><summary>' . esc_html__( 'What was left out of the facts', 'magnero-seo' ) . '</summary><ul class="magneroseo-list">';

			foreach ( $left_out as $text ) {
				echo '<li>' . esc_html( $text ) . '</li>';
			}

			echo '</ul></details>';
		}
	}

	/**
	 * The variants of a product as a table: the name, the identifiers, the price, the stock and the value of each way they differ.
	 *
	 * @param int                              $id       The product post ID.
	 * @param array<int, array<string, mixed>> $variants The variants of the view.
	 * @param array<int, array<string, mixed>> $axes     The axes of the view.
	 */
	private function render_variants_table( int $id, array $variants, array $axes ): void {
		$none = '—';

		Ui::table_open( __( 'Variants of this product', 'magnero-seo' ), 'magneroseo-product-' . $id . '-variants' );
		echo '<thead><tr><th>' . esc_html__( 'Variant', 'magnero-seo' ) . '</th><th>' . esc_html__( 'SKU', 'magnero-seo' ) . '</th><th>' . esc_html__( 'GTIN', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Price', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Stock', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Differs by', 'magnero-seo' ) . '</th></tr></thead><tbody>';

		foreach ( $variants as $variant ) {
			$values = array();

			foreach ( $axes as $axis ) {
				$key   = is_string( $axis['key'] ?? null ) ? $axis['key'] : '';
				$value = is_array( $variant['values'] ?? null ) && is_string( $variant['values'][ $key ] ?? null ) ? $variant['values'][ $key ] : '';

				if ( '' !== $value ) {
					$values[] = ( is_string( $axis['label'] ?? null ) ? $axis['label'] : $key ) . ': ' . $value;
				}
			}

			$name  = is_string( $variant['name'] ?? null ) && '' !== $variant['name'] ? $variant['name'] : '#' . ( is_int( $variant['id'] ?? null ) ? $variant['id'] : 0 );
			$sku   = is_string( $variant['sku'] ?? null ) && '' !== $variant['sku'] ? $variant['sku'] : $none;
			$gtin  = is_string( $variant['gtin'] ?? null ) && '' !== $variant['gtin'] ? $variant['gtin'] : $none;
			$cost  = ( is_string( $variant['price'] ?? null ) ? $variant['price'] : '' ) . ' ' . ( is_string( $variant['currency'] ?? null ) ? $variant['currency'] : '' );
			$stock = is_string( $variant['availability'] ?? null ) && '' !== $variant['availability'] ? $this->stock_label( $variant['availability'] ) : $none;

			echo '<tr><td>' . esc_html( $name ) . '</td><td>' . esc_html( $sku ) . '</td><td>' . esc_html( $gtin ) . '</td><td>' . esc_html( trim( $cost ) ) . '</td><td>' . esc_html( '' === $stock ? $none : $stock ) . '</td><td>' . esc_html( array() === $values ? $none : implode( ', ', $values ) ) . '</td></tr>';
		}

		echo '</tbody>';
		Ui::table_close();
	}

	/**
	 * The place of the SEO fields of a product in its drawer. The server prints no field: the script of the drawer (commerce-editor.js) reads the stored fields through the route of the
	 * editor and builds the controls. Without it, or without the closure that enqueues it, the sentence stays and says where the fields are changed.
	 *
	 * @param ProductSource $source The shop plugin adapter the line is from.
	 * @param InventoryRow  $row    The product line.
	 */
	private function render_editor_mount( ProductSource $source, InventoryRow $row ): void {
		if ( null !== $this->editor_assets && ! $this->editor_enqueued ) {
			$this->editor_enqueued = true;

			( $this->editor_assets )();
		}

		$title = 'magneroseo-product-' . $row->id . '-seo-title';

		echo '<section class="magneroseo-commerce-editor" data-magneroseo-commerce-editor data-product="' . esc_attr( (string) $row->id ) . '" data-provider="' . esc_attr( $source->provider() ) . '" aria-labelledby="' . esc_attr( $title ) . '">';
		echo '<h4 id="' . esc_attr( $title ) . '">' . esc_html__( 'SEO fields of this product', 'magnero-seo' ) . '</h4>';
		echo '<p class="magneroseo-note" data-magneroseo-commerce-fallback>' . esc_html__( 'Change the SEO title, the meta description and the social fields in the box of the product editor. They are saved there, together with the product.', 'magnero-seo' ) . '</p>';
		echo '</section>';
	}

	/**
	 * What the script of the drawer is given, in the attribute of the card of the inventory: the route of the editor, the version of the shape of its answer, the limits the fields are
	 * counted against (the server judges every value again) and every sentence the script writes, already translated.
	 *
	 * @return array<string, mixed>
	 */
	private function editor_config(): array {
		$limits = MetaSchema::TEXT_LIMITS;

		return array(
			'route'   => '/' . RestController::ROUTE_NAMESPACE . EditorRoutes::ROUTE . '/',
			'version' => EditorService::VERSION,
			'limits'  => array(
				'title'               => $limits['title'],
				'description'         => $limits['description'],
				'og_title'            => $limits['og_title'],
				'og_description'      => $limits['og_description'],
				'twitter_title'       => $limits['twitter_title'],
				'twitter_description' => $limits['twitter_description'],
				'url'                 => Url::MAX_LENGTH,
			),
			'text'    => $this->editor_words(),
		);
	}

	/**
	 * The sentences of the script of the drawer.
	 *
	 * @return array<string, string>
	 */
	private function editor_words(): array {
		return array(
			'load'                => __( 'Edit the SEO fields here', 'magnero-seo' ),
			'loading'             => __( 'Loading the SEO fields…', 'magnero-seo' ),
			'loadFailed'          => __( 'The SEO fields could not be loaded. Nothing was changed.', 'magnero-seo' ),
			'retry'               => __( 'Try again', 'magnero-seo' ),
			'wrongProduct'        => __( 'The answer was for another product, so it was dropped. Nothing was changed.', 'magnero-seo' ),
			'unknownVersion'      => __( 'This page does not know the shape of the answer. Reload the page.', 'magnero-seo' ),
			'forbidden'           => __( 'You are not allowed to change the SEO fields of this product.', 'magnero-seo' ),
			'notFound'            => __( 'The product was not found, or its post type is not enabled for SEO fields in the settings of this plugin.', 'magnero-seo' ),
			'blocked'             => __( 'The stored SEO fields of this product are of a newer version or damaged and are never replaced.', 'magnero-seo' ),
			'unavailable'         => __( 'The database did not answer, so the SEO fields cannot be shown. Try again.', 'magnero-seo' ),
			'groupSearch'         => __( 'Search result', 'magnero-seo' ),
			'groupSocial'         => __( 'Social sharing', 'magnero-seo' ),
			'title'               => __( 'SEO title', 'magnero-seo' ),
			'description'         => __( 'Meta description', 'magnero-seo' ),
			'canonical'           => __( 'Canonical address', 'magnero-seo' ),
			'noindex'             => __( 'Search results', 'magnero-seo' ),
			'nofollow'            => __( 'Links on the page', 'magnero-seo' ),
			'og_title'            => __( 'Open Graph title', 'magnero-seo' ),
			'og_description'      => __( 'Open Graph description', 'magnero-seo' ),
			'og_image'            => __( 'Open Graph image address', 'magnero-seo' ),
			'twitter_title'       => __( 'X (Twitter) title', 'magnero-seo' ),
			'twitter_description' => __( 'X (Twitter) description', 'magnero-seo' ),
			'twitter_image'       => __( 'X (Twitter) image address', 'magnero-seo' ),
			'hintTitle'           => __( 'Empty: the title template of the site is used.', 'magnero-seo' ),
			'hintDescription'     => __( 'Empty: the description template of the site is used.', 'magnero-seo' ),
			'hintCanonical'       => __( 'An absolute http or https address. Empty: the address of the product itself.', 'magnero-seo' ),
			'hintSocial'          => __( 'Empty: the title and the description of the page are used.', 'magnero-seo' ),
			'hintImage'           => __( 'The address of an image of this site\'s Media Library. Empty: the image the site rules choose.', 'magnero-seo' ),
			'inherit'             => __( 'Use the site setting', 'magnero-seo' ),
			'noindexYes'          => __( 'Hide from search results (noindex)', 'magnero-seo' ),
			'noindexNo'           => __( 'Allow in search results (index)', 'magnero-seo' ),
			'nofollowYes'         => __( 'Do not follow the links (nofollow)', 'magnero-seo' ),
			'nofollowNo'          => __( 'Follow the links', 'magnero-seo' ),
			'length'              => /* translators: %d: number of characters of a title or a description */ __( '%d characters', 'magnero-seo' ),
			'lengthOf'            => /* translators: 1: number of characters, 2: most characters that can be saved */ __( '%1$d of %2$d characters', 'magnero-seo' ),
			'imageNow'            => /* translators: %s: address of an image */ __( 'Image used now (saved state): %s', 'magnero-seo' ),
			'imageNone'           => __( 'No image is used now (saved state).', 'magnero-seo' ),
			'moduleTitles'        => __( 'The Titles module is not running: these values are saved but not printed on the page.', 'magnero-seo' ),
			'moduleSocial'        => __( 'The Social module is not running: the social fields are saved but not printed on the page.', 'magnero-seo' ),
			'save'                => __( 'Save SEO fields', 'magnero-seo' ),
			'saving'              => __( 'Saving…', 'magnero-seo' ),
			'discard'             => __( 'Discard my edits', 'magnero-seo' ),
			'clean'               => __( 'No unsaved changes.', 'magnero-seo' ),
			'dirtyOne'            => __( 'You have an unsaved change. It is kept until you save or discard it.', 'magnero-seo' ),
			'dirtyMany'           => /* translators: %d: number of unsaved fields */ __( 'You have %d unsaved changes. They are kept until you save or discard them.', 'magnero-seo' ),
			'savedOk'             => __( 'The SEO fields were saved.', 'magnero-seo' ),
			'unchanged'           => __( 'Nothing differed from what is stored.', 'magnero-seo' ),
			'conflict'            => __( 'These SEO fields were changed after you opened them, so nothing was written. Your edits are kept: copy them if you need them, then discard them to load the latest values.', 'magnero-seo' ),
			'invalid'             => __( 'Not saved: some values are not valid. Your edits are kept.', 'magnero-seo' ),
			'forbiddenSave'       => __( 'You are not allowed to change this. Your edits are kept.', 'magnero-seo' ),
			'blockedSave'         => __( 'The stored SEO fields are of a newer version or damaged and are never replaced. Your edits are kept.', 'magnero-seo' ),
			'notFoundSave'        => __( 'The product was not found, or its post type is not enabled for SEO fields in the settings of this plugin. Your edits are kept.', 'magnero-seo' ),
			'unavailableSave'     => __( 'The database did not answer, so nothing was written. Try again.', 'magnero-seo' ),
			'failedSave'          => __( 'The write did not complete. It may or may not have changed what is stored; discard your edits and reload to see it. Your edits are kept until then.', 'magnero-seo' ),
			'notSaved'            => __( 'Nothing was saved. Your edits are kept.', 'magnero-seo' ),
			'session'             => __( 'Your session has expired or this page is out of date. Reload the page; your edits stay on this page until then.', 'magnero-seo' ),
			'tooLarge'            => __( 'The request was too large, so nothing was saved. Your edits are kept.', 'magnero-seo' ),
			'network'             => __( 'The server could not be reached, so nothing was saved. Your edits are kept.', 'magnero-seo' ),
			'discarded'           => __( 'Your edits were discarded and the stored values were loaded.', 'magnero-seo' ),
			'problems'            => __( 'Some fields need fixing before they can be saved.', 'magnero-seo' ),
			'issueTooLong'        => __( 'This is longer than can be saved.', 'magnero-seo' ),
			'issueUrl'            => __( 'The address must be an absolute http or https address without a user name.', 'magnero-seo' ),
			'issueToken'          => __( 'This text uses a variable that does not exist.', 'magnero-seo' ),
			'issueChoice'         => __( 'This is not one of the choices.', 'magnero-seo' ),
			'issueGeneric'        => __( 'The value is not valid.', 'magnero-seo' ),
		);
	}

	/**
	 * The previous and next page links.
	 *
	 * @param ProductSource $source The shop plugin adapter.
	 * @param int           $page   The current page.
	 * @param int           $pages  The number of pages.
	 */
	private function render_pager( ProductSource $source, int $page, int $pages ): void {
		$provider = $source->provider();
		$screen   = $this->screen_url();

		Ui::pager(
			$page,
			$pages,
			static fn ( int $target ): string => add_query_arg(
				array(
					self::SOURCE => $provider,
					self::PAGE   => $target,
				),
				$screen
			) . '#magneroseo-commerce-inventory'
		);
	}

	/**
	 * The price of a product as words: one price or a range, with the currency; for a product that has variants the range of its variants (and a word when only a part of them was read).
	 *
	 * @param InventoryRow $row The product line.
	 */
	private function price_words( InventoryRow $row ): string {
		$summary = $row->facts?->price_summary();

		if ( null === $summary ) {
			return '—';
		}

		$text = ( $summary['low'] === $summary['high'] ? $summary['low'] : $summary['low'] . ' – ' . $summary['high'] ) . ' ' . $summary['currency'];

		return $summary['partial'] ? $text . ' ' . __( '(only the variants that were read)', 'magnero-seo' ) : $text;
	}

	/**
	 * The stock of a product as words: the state of its offer, or for a product that has variants how many of them are in each state.
	 *
	 * @param InventoryRow $row The product line.
	 */
	private function stock_words( InventoryRow $row ): string {
		$facts = $row->facts;

		if ( null === $facts ) {
			return '—';
		}

		if ( null !== $facts->offer ) {
			return '' === $facts->offer->availability ? '—' : $this->stock_label( $facts->offer->availability );
		}

		if ( null === $facts->variants ) {
			return '—';
		}

		$words  = array(
			'InStock'    => /* translators: %d: number of variants */ __( '%d in stock', 'magnero-seo' ),
			'OutOfStock' => /* translators: %d: number of variants */ __( '%d out of stock', 'magnero-seo' ),
			'BackOrder'  => /* translators: %d: number of variants */ __( '%d on backorder', 'magnero-seo' ),
		);
		$counts = array_fill_keys( array_keys( $words ), 0 );

		foreach ( $facts->variants->variants as $variant ) {
			if ( isset( $counts[ $variant->offer->availability ] ) ) {
				++$counts[ $variant->offer->availability ];
			}
		}

		$parts = array();

		foreach ( $counts as $state => $number ) {
			if ( $number > 0 ) {
				$parts[] = sprintf( $words[ $state ], $number );
			}
		}

		if ( array() === $parts ) {
			return '—';
		}

		return implode( ', ', $parts ) . ( $facts->variants->capped ? ' ' . __( '(only the variants that were read)', 'magnero-seo' ) : '' );
	}

	/**
	 * How many variants a product has, and how many of them were read when the shop has more.
	 *
	 * @param InventoryRow $row The product line.
	 */
	private function variants_words( InventoryRow $row ): string {
		$set = $row->facts?->variants;

		if ( null === $set ) {
			return '—';
		}

		return $set->capped ? sprintf(
			/* translators: 1: number of variants that were read, 2: number of variants the shop reports */
			__( '%1$d of %2$d read', 'magnero-seo' ),
			count( $set->variants ),
			$set->total
		) : (string) count( $set->variants );
	}

	/**
	 * The words of the reason a Product node would not be written. A reason this version does not describe is an empty text (it is left out).
	 *
	 * @param mixed $code The fixed word of ProductSchema.
	 */
	private function reason_label( mixed $code ): string {
		return match ( $code ) {
			'no_offer_or_rating' => __( 'it has no price, no rating and no variant to state', 'magnero-seo' ),
			'variants_over_capacity' => __( 'the shop has more variants than are read, so the shop plugin\'s own data stays', 'magnero-seo' ),
			'variants_unreadable' => __( 'the variants could not be read, so the shop plugin\'s own data stays', 'magnero-seo' ),
			'prices_over_capacity' => __( 'it has more price options than a range may cover, so the shop plugin\'s own data stays', 'magnero-seo' ),
			'invalid_page_url' => __( 'the address of its page cannot make an identifier', 'magnero-seo' ),
			default => '',
		};
	}

	/**
	 * The words of a note of what the facts of a product dropped. A note this version does not describe is an empty text (it is left out).
	 *
	 * @param mixed $code The fixed word of ProductFacts, Variant or VariantSet.
	 */
	private function note_label( mixed $code ): string {
		return match ( $code ) {
			'gtin_invalid' => __( 'the GTIN is not valid and was left out', 'magnero-seo' ),
			'image_invalid' => __( 'an image address is not valid and was left out', 'magnero-seo' ),
			'rating_counts_invalid' => __( 'the rating counts are not valid and were left out', 'magnero-seo' ),
			'review_invalid' => __( 'a review is not valid and was left out', 'magnero-seo' ),
			'variants_capped' => __( 'only the first variants were read: the shop has more', 'magnero-seo' ),
			'variants_unreadable' => __( 'the variants could not be read', 'magnero-seo' ),
			'prices_over_capacity' => __( 'there are more price options than a range may cover, so no range is given', 'magnero-seo' ),
			'variant_gtin_invalid' => __( 'the GTIN of a variant is not valid and was left out', 'magnero-seo' ),
			'variant_url_invalid' => __( 'the address of a variant is not valid and was left out', 'magnero-seo' ),
			'variant_image_invalid' => __( 'the image address of a variant is not valid and was left out', 'magnero-seo' ),
			'variant_value_invalid' => __( 'a value of a variant is not valid and was left out', 'magnero-seo' ),
			'variant_sku_duplicate' => __( 'a SKU belongs to more than one variant: only the first keeps it', 'magnero-seo' ),
			'variant_gtin_duplicate' => __( 'a GTIN belongs to more than one variant: only the first keeps it', 'magnero-seo' ),
			'variant_url_duplicate' => __( 'an address belongs to more than one variant: only the first keeps it', 'magnero-seo' ),
			'variant_url_foreign' => __( 'the address of a variant is not on this site and was left out', 'magnero-seo' ),
			'variant_id_duplicate' => __( 'a variant appeared twice and was counted once', 'magnero-seo' ),
			'axis_dropped' => __( 'a way the variants differ was left out: not every variant has a value for it, or the values are all alike', 'magnero-seo' ),
			default => '',
		};
	}

	/**
	 * The words of a stock state.
	 *
	 * @param string $availability InStock, OutOfStock or BackOrder.
	 */
	private function stock_label( string $availability ): string {
		return match ( $availability ) {
			'InStock' => __( 'In stock', 'magnero-seo' ),
			'OutOfStock' => __( 'Out of stock', 'magnero-seo' ),
			'BackOrder' => __( 'On backorder', 'magnero-seo' ),
			default => '',
		};
	}

	/**
	 * The words of an inventory issue.
	 *
	 * @param string $code The issue code.
	 */
	private function issue_label( string $code ): string {
		return match ( $code ) {
			'unreadable' => __( 'no data from the shop plugin', 'magnero-seo' ),
			'no_price' => __( 'no price', 'magnero-seo' ),
			'no_image' => __( 'no image', 'magnero-seo' ),
			'no_description' => __( 'no description', 'magnero-seo' ),
			'no_sku' => __( 'no SKU', 'magnero-seo' ),
			'no_gtin' => __( 'no valid GTIN', 'magnero-seo' ),
			'no_brand' => __( 'no brand', 'magnero-seo' ),
			'no_seo_title' => __( 'no SEO title', 'magnero-seo' ),
			'no_seo_description' => __( 'no meta description', 'magnero-seo' ),
			default => $code,
		};
	}

	/**
	 * Whether any shop plugin is active.
	 */
	private function any_available(): bool {
		foreach ( $this->sources as $source ) {
			if ( $source->is_available() ) {
				return true;
			}
		}

		return false;
	}
}
