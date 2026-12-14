<?php
/**
 * The script and the stylesheet of the sidebar of the block editor.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Editor;

use MagneroSEO\Domain\Analysis\Focus;
use MagneroSEO\Domain\Analysis\Keyphrase;
use MagneroSEO\Domain\Analysis\MetadataRules;
use MagneroSEO\Domain\MetaSchema;
use MagneroSEO\Domain\Schema\Advanced\Limits as SchemaLimits;
use MagneroSEO\Domain\Schema\Advanced\Values;
use MagneroSEO\Domain\TemplateEngine;
use MagneroSEO\Domain\Url;
use MagneroSEO\Infrastructure\WordPress\Access;
use MagneroSEO\Infrastructure\WordPress\Localization\SchemaChoiceLabels;
use MagneroSEO\Infrastructure\WordPress\Localization\SchemaLabels;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use MagneroSEO\Infrastructure\WordPress\RestController;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\Management as SchemaManagement;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\Names as SchemaNames;
use MagneroSEO\Infrastructure\WordPress\Technical\Management as TechnicalManagement;
use WP_Post;
use WP_Screen;

/**
 * Enqueues the one script and the one stylesheet of the sidebar (assets/admin/editor-sidebar.js and .css, from the plugin's own folder: no external address, no package, no build step and no font
 * service; the font is the local Manrope that the admin screens already ship) and hands the script the closed data it needs. It does so only in the POST editor of the block editor
 * (the screen is "post" and a block editor), only for a post of a type that carries the product's data, only for a person who may edit THAT post, and only when both files are really on disk; nothing
 * is requested on the front end, in the site editor, in the widgets editor, in the classic editor or on another admin page.
 *
 * What the script is given is static knowledge of this build and the identity of the post being edited, and holds no stored value and no secret: the post's ID and type, the route of the sidebar
 * (relative, as core's REST client takes it), the closed limits of the fields (the same constants the domain judges with), the names of the template tokens, the robots catalog, the catalog of the
 * fourteen schema types with the lists the choices come from, whether the person may upload media (the media library button is only offered then) and the locale of the site (the readability score is worked
 * out in the browser, for English and Turkish, by it). Everything else is read through the route,
 * after its own permission checks. Tag, ampersand and quote characters are escaped in the JSON, so that no text inside the data can end the script element.
 *
 * The address of each file carries the plugin version and the start of the SHA-256 of the file's own content, as the address of every asset of the product does, so a browser that holds an earlier copy
 * fetches the new file as soon as its content changes; without a readable file the plugin version alone is used (and then nothing is enqueued, see above).
 *
 * The strings of the script are all translatable: it asks wp.i18n for them with the text domain "magnero-seo", and the translations are loaded by wp_set_script_translations() from the JSON files of
 * the site (the plugin folder languages/ and WP_LANG_DIR/plugins/) the usual way.
 *
 * Script dependencies, traced from the wp.* globals the script uses (the handle is in the right column):
 *  - wp.a11y (speak): wp-a11y;
 *  - wp.apiFetch: wp-api-fetch;
 *  - wp.blockEditor (MediaUpload, MediaUploadCheck, the block list and block selection): wp-block-editor;
 *  - wp.components (Button, Modal, Notice and the like): wp-components;
 *  - wp.data (useSelect, useDispatch, select, dispatch, createReduxStore and register: the "core/editor" and "core/block-editor" stores are read; "core/editor" also gets one edit that carries no value of the post
 *    (so that Update, Save draft and Publish are usable while only SEO changes wait) and, after WordPress has saved the post, the sidebar sends the same save request as its own button; a notice is written to
 *    "core/notices" when that save does not go through or does (that store comes with wp-editor, which depends on it), and the sidebar registers one small store of its own): wp-data;
 *  - wp.editor (PluginSidebar, PluginSidebarMoreMenuItem and PluginPostStatusInfo, the row of the document summary that shows the state of the SEO save beside the Update button): wp-editor;
 *  - wp.element (createElement, hooks): wp-element;
 *  - wp.i18n (__, _n, sprintf): wp-i18n;
 *  - wp.plugins (registerPlugin): wp-plugins;
 *  - wp.url (cleanForSlug, the same cleaning the core slug field uses): wp-url.
 *
 * The three classic boxes that the sidebar can stand in for (the SEO fields, the structured data and the advanced robots directives) are NEVER left out by the server. This class used to answer the filter
 * "magneroseo_editor_sidebar_replaces_boxes" with true as soon as it had enqueued the script, but the server cannot know that the script runs, registers and reads its data in the browser: a script that
 * is blocked, fails to parse, fails to register or cannot read the route would then have left the block editor without any SEO surface. The boxes are therefore always printed, and the SCRIPT
 * holds a box (it hides the box and disables its controls) only after the sidebar is registered, mounted and has read the part of the post that the box edits. A box that was never held stays an
 * ordinary, editable box (no script, a failed script, or a part that could not be read leave it so). A box that was EVER held is not given back as it was, because the values and the nonce printed in it
 * may be older than what the sidebar saved, and a later Update of WordPress would submit them through the classic handlers: when the sidebar fails, goes away or loses its part, the script shows that box
 * read-only, with a note and a link that loads the editor again, keeps its controls disabled, and keeps its nonce out of every form data for the life of the page. Only a new load of the editor prints a
 * fresh, editable box. The filter stays in the boxes' code with its default false: only a site that answers true on purpose removes the boxes on the server, with no recovery.
 * What the script needs for that is handed over below ("boxes": the id of each box and the name of the nonce field of its form, which the boxes' own classes print) together with the bounds of the
 * one automatic read the sidebar makes ("refresh", see REFRESH).
 */
final class EditorAssets {

	/**
	 * Handle of the script.
	 */
	public const SCRIPT = 'magnero-seo-editor-sidebar';

	/**
	 * Handle of the stylesheet.
	 */
	public const STYLE = 'magnero-seo-editor-sidebar';

	/**
	 * The name of the filter the three classic boxes ask (see the class comment). Nothing in this class answers it any more: the default false stays.
	 */
	public const REPLACES_BOXES = 'magneroseo_editor_sidebar_replaces_boxes';

	/**
	 * The classic boxes the sidebar can hold (and, once held, only ever show read-only until the editor is loaded again), as the script is told: the key is the sidebar part that must have been read for the
	 * box to be taken over ("meta" for the SEO fields, "robots" for the advanced robots directives, which also needs the SEO document, and "schema" for the structured data), the box id is
	 * the one the box is registered with and the nonce is the name of the hidden field its form prints. The ids and the names are those of Admin/class-metabox.php, class-technicaleditor.php and
	 * class-schemaeditor.php. If the id changes there, the script finds no box with that id and holds none: nothing disappears, and the old box stays on the page, editable. If the nonce name changes there, the guard that drops it from the form data of a held box would miss it, so this list and those classes must change together.
	 */
	private const CLASSIC_BOXES = array(
		'meta'   => array(
			'id'    => 'magneroseo_meta',
			'nonce' => 'magneroseo_post_nonce',
		),
		'robots' => array(
			'id'    => 'magneroseo_technical',
			'nonce' => 'magneroseo_technical_nonce',
		),
		'schema' => array(
			'id'    => 'magneroseo_schema',
			'nonce' => 'magneroseo_schema_nonce',
		),
	);

	/**
	 * The bounds of the one automatic read: after a save of keyphrases that asked for a background analysis, and only while the sidebar is open in a visible tab, the script reads the
	 * stored analysis again (and only the analysis part of the answer is taken over, so nothing the person is editing is touched), first after "firstMs", then after a longer wait each time
	 * (the wait grows by "growthPercent" per cent, never beyond "maxMs"), at most "maxChecks" times, never longer than "maxTotalMs" after the save and never after "maxFailures" failed reads in a row.
	 * Then it stops and says so; the Refresh button is the person's own act. These are bounds of the browser's own reading, not of a job of the server: nothing is scheduled or run by it.
	 */
	private const REFRESH = array(
		'firstMs'       => 8000,
		'growthPercent' => 160,
		'maxMs'         => 60000,
		'maxChecks'     => 8,
		'maxTotalMs'    => 300000,
		'maxFailures'   => 2,
	);

	/**
	 * The script below the plugin folder.
	 */
	private const SCRIPT_FILE = 'assets/admin/editor-sidebar.js';

	/**
	 * The stylesheet below the plugin folder.
	 */
	private const STYLE_FILE = 'assets/admin/editor-sidebar.css';

	/**
	 * How many characters of the SHA-256 digest of a file are added to its version.
	 */
	private const DIGEST_LENGTH = 12;

	/**
	 * The scripts of WordPress the script needs (see the class comment).
	 */
	private const DEPENDENCIES = array( 'wp-a11y', 'wp-api-fetch', 'wp-block-editor', 'wp-components', 'wp-data', 'wp-editor', 'wp-element', 'wp-i18n', 'wp-plugins', 'wp-url' );

	/**
	 * Creates the loader. Nothing is read or hooked here.
	 *
	 * @param string        $plugin_file Path of the main plugin file, from which the addresses are made.
	 * @param string        $version     Version that is added to every address, so that a new release is fetched again.
	 * @param ObjectSupport $support     The post types that carry the data.
	 * @param Access        $access      The object rights.
	 */
	public function __construct(
		private readonly string $plugin_file,
		private readonly string $version,
		private readonly ObjectSupport $support,
		private readonly Access $access,
	) {
	}

	/**
	 * Hooks the enqueue to the block editor. The filter of the classic boxes is not answered here (see the class comment): the boxes are always printed, and the script takes them over.
	 */
	public function register(): void {
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue' ) );
	}

	/**
	 * Enqueues the script and the stylesheet and hands the script its data, when this is the block editor of a post that the person may edit.
	 */
	public function enqueue(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen instanceof WP_Screen || 'post' !== $screen->base || ! $screen->is_block_editor() ) {
			return;
		}

		$post = get_post();

		if ( ! $post instanceof WP_Post || ! $this->support->supports_post_type( (string) $post->post_type ) || true !== $this->access->edit_post( (int) $post->ID ) ) {
			return;
		}

		// Without both files the sidebar cannot exist, so nothing is enqueued and the classic boxes stay (they stay in every case: see the class comment).
		if ( ! $this->readable( self::SCRIPT_FILE ) || ! $this->readable( self::STYLE_FILE ) ) {
			return;
		}

		wp_enqueue_style( self::STYLE, plugins_url( self::STYLE_FILE, $this->plugin_file ), array(), $this->version_of( self::STYLE_FILE ) );
		wp_enqueue_script( self::SCRIPT, plugins_url( self::SCRIPT_FILE, $this->plugin_file ), self::DEPENDENCIES, $this->version_of( self::SCRIPT_FILE ), array( 'in_footer' => true ) );
		wp_set_script_translations( self::SCRIPT, 'magnero-seo', dirname( $this->plugin_file ) . '/languages' );

		// Tag, ampersand and quote characters are escaped, so that no text inside the data can end the script element.
		$json = wp_json_encode( $this->data( $post ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );

		wp_add_inline_script( self::SCRIPT, 'window.magneroSeoEditor = ' . ( false === $json ? '{}' : $json ) . ';', 'before' );
	}

	/**
	 * The data of the script (see the class comment).
	 *
	 * @param WP_Post $post The post being edited.
	 * @return array<string, mixed>
	 */
	public function data( WP_Post $post ): array {
		$catalog = SchemaManagement::catalog();
		$robots  = TechnicalManagement::catalog()['robots'];

		return array(
			'version'  => EditorService::VERSION,
			'postId'   => (int) $post->ID,
			'postType' => (string) $post->post_type,
			'route'    => '/' . RestController::ROUTE_NAMESPACE . EditorRoutes::ROUTE . '/' . (int) $post->ID,
			'limits'   => array(
				'title'              => MetaSchema::TEXT_LIMITS['title'],
				'description'        => MetaSchema::TEXT_LIMITS['description'],
				'ogTitle'            => MetaSchema::TEXT_LIMITS['og_title'],
				'ogDescription'      => MetaSchema::TEXT_LIMITS['og_description'],
				'twitterTitle'       => MetaSchema::TEXT_LIMITS['twitter_title'],
				'twitterDescription' => MetaSchema::TEXT_LIMITS['twitter_description'],
				'url'                => Url::MAX_LENGTH,
				'robotsNumberChars'  => MetaSchema::TEXT_LIMITS['robots_max_snippet'],
				'robotsMomentChars'  => MetaSchema::TEXT_LIMITS['robots_unavailable_after'],
				'numberMax'          => MetaSchema::NUMBER_MAX,
				'keyphrase'          => array(
					'words' => Keyphrase::MAX_WORDS,
					'chars' => Keyphrase::MAX_CHARS,
					'extra' => Focus::MAX_EXTRA,
				),
				'titleBands'         => array(
					'goodMin' => MetadataRules::TITLE_GOOD_MIN,
					'goodMax' => MetadataRules::TITLE_GOOD_MAX,
					'warnMin' => MetadataRules::TITLE_WARN_MIN,
					'warnMax' => MetadataRules::TITLE_WARN_MAX,
				),
				'descriptionBands'   => array(
					'goodMin' => MetadataRules::DESC_GOOD_MIN,
					'goodMax' => MetadataRules::DESC_GOOD_MAX,
					'warnMin' => MetadataRules::DESC_WARN_MIN,
					'warnMax' => MetadataRules::DESC_WARN_MAX,
				),
			),
			'tokens'   => TemplateEngine::TOKENS,
			'robots'   => array(
				'flags'         => $robots['flags'],
				'imagePreviews' => $robots['image_previews'],
				'numberMax'     => $robots['number_max'],
			),
			'schema'   => array(
				'types'        => SchemaLabels::types( $catalog['types'] ),
				'maxEntries'   => SchemaLimits::ENTRIES_PER_POST,
				'shortcode'    => SchemaNames::SHORTCODE,
				'pageTypes'    => MetaSchema::SCHEMA_PAGE_TYPES,
				'articleTypes' => MetaSchema::SCHEMA_ARTICLE_TYPES,
				'currencies'   => Values::ACTIVE_CURRENCIES,
				'choiceLabels' => SchemaChoiceLabels::labels(),
			),
			'media'    => array( 'canUpload' => current_user_can( 'upload_files' ) ),
			'boxes'    => self::CLASSIC_BOXES,
			'refresh'  => self::REFRESH,
			// The language of the site's content: the readability score of the toolbar and the General tab is worked out in the browser for English and Turkish only, by this locale.
			'locale'   => function_exists( 'get_locale' ) ? (string) get_locale() : '',
		);
	}

	/**
	 * Whether a file of the assets is a regular, readable file.
	 *
	 * @param string $file The file below the plugin folder.
	 */
	private function readable( string $file ): bool {
		$path = dirname( $this->plugin_file ) . '/' . $file;

		return is_file( $path ) && is_readable( $path );
	}

	/**
	 * The version of a file: the plugin version and the start of the SHA-256 of the file's content. When the file cannot be read the plugin version alone is used.
	 *
	 * @param string $file The file below the plugin folder (one of the two this class names).
	 */
	private function version_of( string $file ): string {
		$path   = dirname( $this->plugin_file ) . '/' . $file;
		$digest = is_file( $path ) && is_readable( $path ) ? hash_file( 'sha256', $path ) : false;

		return is_string( $digest ) ? $this->version . '-' . substr( $digest, 0, self::DIGEST_LENGTH ) : $this->version;
	}
}
