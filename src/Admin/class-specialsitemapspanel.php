<?php
/**
 * The screen of the news sitemap, the video sitemap and the podcast feed.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use Closure;
use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\SpecialSitemaps\Config;
use MagneroSEO\Domain\SpecialSitemaps\Fields;
use MagneroSEO\Domain\SpecialSitemaps\FormInput;
use MagneroSEO\Domain\SpecialSitemaps\Limits;
use MagneroSEO\Domain\SpecialSitemaps\Names;
use MagneroSEO\Domain\SpecialSitemaps\NewsConfig;
use MagneroSEO\Domain\SpecialSitemaps\Result;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use MagneroSEO\Infrastructure\WordPress\SpecialSitemaps\Management;
use MagneroSEO\Infrastructure\WordPress\SpecialSitemaps\PostJudge;

/**
 * The content of the "News, video and podcast" screen. It prints content only; the settings page calls render() for this screen, and showing it reads the
 * stored configuration and nothing else (no post is read, no request is made, nothing is written).
 *
 * Every change is a POST to one action that names its operation (one family, or the check of one family), with its own nonce and the same capability
 * closure as the rest of the settings (the SETTINGS permission, an administrator today). A form carries the revision of the configuration it was built from,
 * and the service refuses a change over another one (STALE: nothing is changed, and the page says so). Every field is typed by FormInput and then judged
 * strictly by the domain rules: one invalid value refuses the whole change and the page lists the fields, with fixed sentences that never hold the value.
 * The "check" operation runs one bounded build of a family and reports what it would list and, with fixed words, why posts are left out; it changes nothing
 * and sends nothing.
 *
 * Layout (the original design). A strip says whether each output is on, off or needs attention (from the status that was just read). The three outputs are the tabs of one group (cards in the flow of the
 * page without the script), each with its own form made of the rows of the original form (a name, the control and its help), its own Save, the addresses of its files and the link that opens the dialog of
 * its check. The check dialog (Ui::layer_open()) holds the small form that runs the check and, when the request that brought the person here was a check of that family, its result or its refusal, once,
 * with the marker that opens it ("magneroseo_special_op" names the operation of a refusal); every other notice stays above the tabs. Names, ids, actions, nonces, the revision and the service calls are the
 * ones the three forms and the three checks always had. A refusal of a save form is a notice of the screen with the fields it names; nothing typed is kept (no transient).
 *
 * Everything the page says about a file is a statement about this plugin's output only. It never says that a search engine or a directory accepts, shows or
 * ranks anything; the podcast feed is RSS 2.0 with the explicit flag as the only tag of Apple's namespace, and it says so.
 */
final class SpecialSitemapsPanel {

	/**
	 * The slug of the screen in the Magnero SEO menu (after AdminNavigation::SLUG_PREFIX).
	 */
	public const SCREEN = Names::MODULE;

	/**
	 * The admin-post action of every change, the prefix of the nonce of an operation and the name of the posted array.
	 */
	public const ACTION       = Names::ACTION;
	public const NONCE_PREFIX = Names::NONCE_PREFIX;
	public const FIELD        = Names::FIELD;

	/**
	 * The operations, each with its own nonce.
	 */
	private const OPERATIONS = array( 'news', 'video', 'podcast', 'check_news', 'check_video', 'check_podcast' );

	/**
	 * The query words of the notice after a change: what was done, the refusal (a code of Result), its detail word, the counters and the fixed words.
	 */
	private const DONE    = self::ACTION . '_done';
	private const ERROR   = self::ACTION . '_error';
	private const ISSUES  = self::ACTION . '_issues';
	private const COUNTS  = self::ACTION . '_counts';
	private const REASONS = self::ACTION . '_reasons';

	/**
	 * The query word that names the operation a refusal came from (one of OPERATIONS), so that the refusal of a check is shown inside the dialog of that check.
	 */
	private const OP = self::ACTION . '_op';

	/**
	 * Returns whether the current user may use this screen.
	 *
	 * @var Closure
	 */
	private Closure $can;

	/**
	 * Creates the panel.
	 *
	 * @param Management    $management The service that makes every change.
	 * @param ObjectSupport $support    The post types that carry Magnero SEO data.
	 * @param Closure|null  $can        Returns whether the current user may use the screen; manage_options when none is given.
	 */
	public function __construct( private readonly Management $management, private readonly ObjectSupport $support, ?Closure $can = null ) {
		$this->can = $can ?? static fn (): bool => current_user_can( 'manage_options' );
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
		return add_query_arg( 'page', AdminNavigation::SLUG_PREFIX . self::SCREEN, admin_url( 'admin.php' ) );
	}

	/**
	 * The sentence for the answer of a call, for any screen that shows one.
	 *
	 * @param string $code A code of Result.
	 */
	public static function message( string $code ): string {
		return match ( $code ) {
			Result::FORBIDDEN => __( 'You are not allowed to do that.', 'magnero-seo' ),
			Result::STALE => __( 'The settings changed after this page was opened, so nothing was changed. Reload the page and try again.', 'magnero-seo' ),
			Result::BLOCKED => __( 'The stored settings were written by a newer version of this plugin, or they are damaged. Nothing is used from them and they were not changed.', 'magnero-seo' ),
			Result::OVER_CAPACITY => __( 'The settings are larger than the most this plugin stores. Nothing was changed.', 'magnero-seo' ),
			Result::INVALID => __( 'Some fields were refused, so nothing was changed. Fix the fields listed below and save again.', 'magnero-seo' ),
			default => __( 'The request could not be completed. Nothing was changed.', 'magnero-seo' ),
		};
	}

	/**
	 * Prints the content of the screen.
	 */
	public function render(): void {
		if ( true !== ( $this->can )() ) {
			return;
		}

		$status = $this->management->status();

		if ( null === $status ) {
			return;
		}

		echo '<div class="magneroseo-card" id="magneroseo-special-sitemaps"><header><h3>' . esc_html__( 'News, video and podcast', 'magnero-seo' );
		Ui::tip( __( 'Three separate outputs, each off until you switch it on and fill in what it needs: a news sitemap for Google News (articles of the last two days), a video sitemap (the videos you describe on a page) and an RSS feed for a podcast. Each is a file of this site that this plugin writes itself; nothing is sent anywhere. A page is listed only when it is public, indexable and its own canonical page, by the same rules as the rest of the sitemaps.', 'magnero-seo' ) . ' ' . __( 'What these files contain is a statement of this plugin about this site. It does not mean that Google, Apple or any other service accepts, shows or ranks anything, and nothing here claims it.', 'magnero-seo' ), __( 'News, video and podcast', 'magnero-seo' ), 'magneroseo-special-sitemaps-about' );
		echo '</h3></header>';

		// The notice of a request is printed here, except the result or the refusal of a check: that one is shown inside the dialog of its check, which opens by itself (when there is no such dialog,
		// because the stored configuration cannot be read, it is printed here).
		$this->render_notice( '', false === $status['readable'] );

		if ( false === $status['readable'] ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( self::message( Result::BLOCKED ) ) . '</p></div></div>';

			return;
		}

		if ( ! $status['serving']['site_public'] ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'This site asks search engines not to index it (Settings, Reading), so no file below is served.', 'magnero-seo' ) . '</p></div>';
		} elseif ( ! $status['serving']['owns_frontend'] ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Another SEO plugin owns the front end of this site, so no file below is served by this plugin.', 'magnero-seo' ) . '</p></div>';
		}

		// The state of each output, from the status that was just read: nothing is counted or measured here.
		Ui::metrics_open();

		foreach ( array(
			Config::FAMILY_NEWS    => __( 'News sitemap', 'magnero-seo' ),
			Config::FAMILY_VIDEO   => __( 'Video sitemap', 'magnero-seo' ),
			Config::FAMILY_PODCAST => __( 'Podcast feed', 'magnero-seo' ),
		) as $family => $label ) {
			$state = (array) $status['families'][ $family ];
			$on    = true === $state['enabled'];
			$ready = true === $state['ready'];

			Ui::metric( $label, $on ? ( $ready ? __( 'On', 'magnero-seo' ) : __( 'Needs attention', 'magnero-seo' ) ) : __( 'Off', 'magnero-seo' ), '', $on ? ( $ready ? 'success' : 'warning' ) : '' );
		}

		Ui::metrics_close();

		echo '</div>';

		// The three outputs are the tabs of one group: each has its own card, its own form and its own Save.
		echo '<div class="magneroseo-special-tabs" data-magneroseo-tabset data-magneroseo-label="' . esc_attr__( 'News, video and podcast', 'magnero-seo' ) . '">';

		$this->render_news( $status );
		$this->render_video( $status );
		$this->render_podcast( $status );

		echo '</div>';
	}

	/**
	 * The form target: checks the capability, the operation and its nonce, then makes the one change and goes back to the screen.
	 */
	public function handle(): void {
		if ( true !== ( $this->can )() ) {
			wp_die( esc_html__( 'You are not allowed to manage the news, video and podcast outputs.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		// A nonce in the address of a GET must never be enough: only a posted form changes these settings.
		if ( ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' !== $_SERVER['REQUEST_METHOD'] ) || ( ! isset( $_SERVER['REQUEST_METHOD'] ) && array() === $_POST ) ) {
			wp_die( esc_html__( 'Only POST requests are accepted.', 'magnero-seo' ), '', array( 'response' => 405 ) );
		}

		// The word only picks which nonce to check; it is matched against the fixed list, and nothing else is read before check_admin_referer() below.
		$operation = isset( $_POST['operation'] ) && is_string( $_POST['operation'] ) ? sanitize_key( wp_unslash( $_POST['operation'] ) ) : '';

		if ( ! in_array( $operation, self::OPERATIONS, true ) ) {
			wp_die( esc_html__( 'The request does not name a known change. Nothing was changed.', 'magnero-seo' ), '', array( 'response' => 400 ) );
		}

		check_admin_referer( self::NONCE_PREFIX . $operation );

		if ( str_starts_with( $operation, 'check_' ) ) {
			$family = substr( $operation, 6 );

			$this->back( $this->management->diagnostics( $family ), $operation );
		}

		// Tags are stripped while percent-encoding (e.g. feed/media URLs) and line breaks stay intact; FormInput and the domain rules refuse anything that is not valid.
		$fields   = isset( $_POST[ self::FIELD ] ) && is_array( $_POST[ self::FIELD ] ) ? map_deep( wp_unslash( $_POST[ self::FIELD ] ), 'wp_strip_all_tags' ) : array();
		$text     = isset( $_POST['revision'] ) && is_string( $_POST['revision'] ) ? sanitize_text_field( wp_unslash( $_POST['revision'] ) ) : '';
		$revision = 1 === preg_match( '/\A[0-9a-f]{20}\z/', $text ) ? $text : '';
		$result   = $this->management->config_patch( array( $operation => FormInput::family( $operation, $fields ) ), $revision, false );

		$this->back( $result, $operation );
	}

	/**
	 * The news card.
	 *
	 * @param array<string, mixed> $status What the service gave.
	 */
	private function render_news( array $status ): void {
		$family = $status['families'][ Config::FAMILY_NEWS ];
		$values = $family['settings'];

		$this->open_card( Config::FAMILY_NEWS, __( 'News sitemap', 'magnero-seo' ), $family );
		echo '<p>' . esc_html__( 'Lists the articles that were first published within the last two days (at most 1,000 to a file; the next ones go to the next file). The date is the date the post was first published, never the date of its last change or of the sitemap. The publication name and language are written exactly as you give them here, and never taken from the site title or its locale.', 'magnero-seo' ) . '</p>';
		echo '<form id="magneroseo-special-news-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( 'news', (string) $status['revision'] );
		echo '<table class="form-table" role="presentation"><tbody>';
		$this->row_check( 'news-enabled', 'enabled', __( 'Serve the news sitemap', 'magnero-seo' ), true === $values['enabled'] );
		$this->row_text( 'news-name', 'name', __( 'Publication name', 'magnero-seo' ), (string) $values['name'], __( 'The name of the publication as it should appear, at most 100 characters.', 'magnero-seo' ), 'text', Limits::NEWS_NAME_CHARS );
		$this->row_text( 'news-language', 'language', __( 'Publication language', 'magnero-seo' ), (string) $values['language'], __( 'An ISO 639 code of two or three lower case letters, for example en or tr; zh-cn or zh-tw for Chinese. A locale such as en_US is refused.', 'magnero-seo' ), 'text', 5 );
		$this->row_post_types( 'news', (array) $values['post_types'], __( 'Post types whose posts may be news', 'magnero-seo' ) );
		$this->row_select(
			'news-inclusion',
			'inclusion',
			__( 'Which posts are news', 'magnero-seo' ),
			(string) $values['inclusion'],
			array(
				NewsConfig::INCLUSION_MARKED => __( 'Only the posts I mark as news in the editor', 'magnero-seo' ),
				NewsConfig::INCLUSION_ALL    => __( 'Every eligible post of these types (except those marked "not news")', 'magnero-seo' ),
			)
		);
		$this->row_select(
			'news-when-empty',
			'when_empty',
			__( 'While there is no news', 'magnero-seo' ),
			(string) $values['when_empty'],
			array(
				NewsConfig::EMPTY_FILE      => __( 'Serve a valid sitemap without any article (Google accepts that)', 'magnero-seo' ),
				NewsConfig::EMPTY_NOT_FOUND => __( 'Answer "not found", and list nothing in the index', 'magnero-seo' ),
			)
		);
		echo '</tbody></table>';
		$this->save_button( 'news' );
		echo '</form>';
		$this->files( $family );
		$this->check_form( Config::FAMILY_NEWS );
		echo '</div>';
	}

	/**
	 * The video card.
	 *
	 * @param array<string, mixed> $status What the service gave.
	 */
	private function render_video( array $status ): void {
		$family = $status['families'][ Config::FAMILY_VIDEO ];
		$values = $family['settings'];

		$this->open_card( Config::FAMILY_VIDEO, __( 'Video sitemap', 'magnero-seo' ), $family );
		echo '<p>' . esc_html__( 'Lists the pages of the chosen post types that have videos you described in the editor (a title, a description, a thumbnail and the address of the video file or of its player). Nothing is invented: no thumbnail or player address is made up, nothing is fetched, and no embed is run to find a video. A page with videos is listed only when the page itself is public, indexable and its own canonical page.', 'magnero-seo' ) . '</p>';
		echo '<form id="magneroseo-special-video-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( 'video', (string) $status['revision'] );
		echo '<table class="form-table" role="presentation"><tbody>';
		$this->row_check( 'video-enabled', 'enabled', __( 'Serve the video sitemap', 'magnero-seo' ), true === $values['enabled'] );
		$this->row_post_types( 'video', (array) $values['post_types'], __( 'Post types whose posts may have videos', 'magnero-seo' ) );
		$this->row_check( 'video-from-schema', 'from_schema', __( 'Videos of structured data', 'magnero-seo' ), true === $values['from_schema'], __( 'Also list the videos I described as structured data (the VideoObject entries of the schema editor), as they are stored. This does not say that the page prints them.', 'magnero-seo' ) );
		echo '</tbody></table>';
		$this->save_button( 'video' );
		echo '</form>';
		$this->files( $family );
		$this->check_form( Config::FAMILY_VIDEO );
		echo '</div>';
	}

	/**
	 * The podcast card.
	 *
	 * @param array<string, mixed> $status What the service gave.
	 */
	private function render_podcast( array $status ): void {
		$family = $status['families'][ Config::FAMILY_PODCAST ];
		$values = $family['settings'];

		$this->open_card( Config::FAMILY_PODCAST, __( 'Podcast feed', 'magnero-seo' ), $family );
		echo '<p>' . esc_html__( 'An RSS 2.0 feed of the episodes of one post type: the posts that have episode fields (title, the address and the known size of the audio file, its type, the publication date with its time zone, and a GUID that is made once and never changes). The size is never guessed or measured, and a zero is never written: an episode without a known size is not listed. The only tag of Apple\'s namespace the feed writes is the explicit flag; this is not a certified Apple feed and nothing here says that any directory accepts it.', 'magnero-seo' ) . '</p>';
		echo '<form id="magneroseo-special-podcast-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( 'podcast', (string) $status['revision'] );
		echo '<table class="form-table" role="presentation"><tbody>';
		$this->row_check( 'podcast-enabled', 'enabled', __( 'Serve the podcast feed', 'magnero-seo' ), true === $values['enabled'] );
		$this->row_text( 'podcast-title', 'title', __( 'Channel title', 'magnero-seo' ), (string) $values['title'], __( 'The title of the podcast, at most 255 characters.', 'magnero-seo' ), 'text', Limits::PODCAST_TITLE_CHARS );
		$this->row_text( 'podcast-link', 'link', __( 'Channel link', 'magnero-seo' ), (string) $values['link'], __( 'The address of the page of the podcast on this site.', 'magnero-seo' ), 'url', Limits::URL_CHARS );
		$this->row_textarea( 'podcast-description', 'description', __( 'Channel description', 'magnero-seo' ), (string) $values['description'], __( 'What the podcast is about, at most 4,000 characters, in plain text.', 'magnero-seo' ), Limits::PODCAST_DESCRIPTION_CHARS );
		$this->row_text( 'podcast-language', 'language', __( 'Channel language', 'magnero-seo' ), (string) $values['language'], __( 'A lower case language tag, for example en or en-us. A locale such as en_US is refused.', 'magnero-seo' ), 'text', Limits::LANGUAGE_CHARS );
		$this->row_post_type_choice( (string) $values['post_type'] );
		$this->row_check( 'podcast-explicit', 'explicit', __( 'The podcast as a whole is explicit', 'magnero-seo' ), true === $values['explicit'] );
		echo '</tbody></table>';
		$this->save_button( 'podcast' );
		echo '</form>';
		$this->files( $family );
		$this->check_form( Config::FAMILY_PODCAST );
		echo '</div>';
	}

	/**
	 * Opens a card with its title and its state badge.
	 *
	 * @param string               $family The family.
	 * @param string               $title  The title.
	 * @param array<string, mixed> $state  The family of the status.
	 */
	private function open_card( string $family, string $title, array $state ): void {
		$class = 'is-neutral';
		$text  = __( 'Off', 'magnero-seo' );

		if ( true === $state['enabled'] ) {
			$class = true === $state['ready'] ? 'is-success' : 'is-warning';
			$text  = true === $state['ready'] ? __( 'On', 'magnero-seo' ) : __( 'Needs attention', 'magnero-seo' );
		}

		echo '<div class="magneroseo-card" id="' . esc_attr( 'magneroseo-special-' . $family ) . '" data-magneroseo-tabpanel data-label="' . esc_attr( $title ) . '"><header><h3>' . esc_html( $title ) . '</h3><span class="magneroseo-badge ' . esc_attr( $class ) . '">' . esc_html( $text ) . '</span></header>';

		if ( true === $state['enabled'] && true !== $state['ready'] ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'It is switched on but not complete, so nothing is served. Fill in the fields it needs.', 'magnero-seo' ) . '</p>';
		}
	}

	/**
	 * The addresses of the files of a family that is on and complete.
	 *
	 * @param array<string, mixed> $family The family of the status.
	 */
	private function files( array $family ): void {
		$files = (array) $family['files'];

		if ( array() === $files ) {
			return;
		}

		echo '<dl class="magneroseo-facts"><dt>' . esc_html__( 'Files', 'magnero-seo' ) . '</dt><dd>';

		foreach ( $files as $word => $address ) {
			if ( is_string( $address ) && is_string( $word ) ) {
				echo '<code>' . esc_html( $address ) . '</code> (' . esc_html( 'index' === $word ? __( 'index of the files', 'magnero-seo' ) : __( 'first file', 'magnero-seo' ) ) . ')<br />';
			}
		}

		echo '</dd></dl>';
	}

	/**
	 * The bounded check of a family: the link that opens its dialog (a card in the flow of the page without the script, a layer with it). The dialog holds the small form that runs the check and,
	 * when the request that brought the person here was a check of this family, its result or its refusal, once, with the marker that opens the dialog. The form is printed whole inside the dialog,
	 * outside every other form, with the id, the action, the operation and the nonce it always had.
	 *
	 * @param string $family The family.
	 */
	private function check_form( string $family ): void {
		$operation = 'check_' . $family;
		$layer     = 'magneroseo-special-' . $family . '-check-layer';

		echo '<p class="magneroseo-actions">';
		Ui::layer_link( $layer, __( 'Check what it would list', 'magnero-seo' ) );
		echo '</p>';

		Ui::layer_open( $layer, __( 'Check what it would list', 'magnero-seo' ) );

		$this->render_notice( $family );

		echo '<form id="' . esc_attr( 'magneroseo-special-' . $family . '-check-form' ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="magneroseo-inline-form">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" /><input type="hidden" name="operation" value="' . esc_attr( $operation ) . '" />';
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::NONCE_PREFIX . $operation ) ) . '" />';
		echo '<p>';
		submit_button( __( 'Check what it would list', 'magnero-seo' ), 'secondary', 'submit', false, array( 'id' => 'magneroseo-special-' . $family . '-check' ) );
		echo ' <span class="description">' . esc_html__( 'Looks at a bounded number of posts, changes nothing and sends nothing. Works while the output is still off.', 'magnero-seo' ) . '</span></p></form>';

		Ui::layer_foot();

		echo '<button type="button" class="button" data-magneroseo-close>' . esc_html__( 'Close', 'magnero-seo' ) . '</button>';

		Ui::layer_close( true );

		if ( $this->check_family() === $family ) {
			echo '<span hidden data-magneroseo-initial-layer="' . esc_attr( $layer ) . '"></span>';
		}
	}

	/**
	 * The hidden fields every form carries.
	 *
	 * @param string $operation The operation.
	 * @param string $revision  The revision the form is made from.
	 */
	private function hidden( string $operation, string $revision ): void {
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" /><input type="hidden" name="operation" value="' . esc_attr( $operation ) . '" />';
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::NONCE_PREFIX . $operation ) ) . '" />';
		echo '<input type="hidden" name="revision" value="' . esc_attr( $revision ) . '" />';
	}

	/**
	 * The save button of a form.
	 *
	 * @param string $family The family.
	 */
	private function save_button( string $family ): void {
		echo '<p>';
		submit_button( __( 'Save', 'magnero-seo' ), 'primary', 'submit', false, array( 'id' => 'magneroseo-special-' . $family . '-save' ) );
		echo '</p>';
	}

	/**
	 * One row with a switch (a check box of the posted array: absent is off, as it always was).
	 *
	 * @param string $id      The id of the field.
	 * @param string $name    The name inside the posted array.
	 * @param string $label   The label of the row.
	 * @param bool   $checked Whether it is checked.
	 * @param string $help    The help text; empty for none.
	 */
	private function row_check( string $id, string $name, string $label, bool $checked, string $help = '' ): void {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td><label class="magneroseo-toggle-label" for="' . esc_attr( 'magneroseo-special-' . $id ) . '"><input type="checkbox" id="' . esc_attr( 'magneroseo-special-' . $id ) . '" name="' . esc_attr( self::FIELD . '[' . $name . ']' ) . '" value="1"' . checked( $checked, true, false ) . ' /> <span class="magneroseo-switch-on">' . esc_html__( 'On', 'magnero-seo' ) . '</span><span class="magneroseo-switch-off">' . esc_html__( 'Off', 'magnero-seo' ) . '</span></label>' . ( '' === $help ? '' : '<p class="description">' . esc_html( $help ) . '</p>' ) . '</td></tr>';
	}

	/**
	 * One row with a single line field of the posted array.
	 *
	 * @param string $id    The id of the field.
	 * @param string $name  The name inside the posted array.
	 * @param string $label The label of the row.
	 * @param string $value The stored value.
	 * @param string $help  The help text.
	 * @param string $type  The input type.
	 * @param int    $max   The most characters.
	 */
	private function row_text( string $id, string $name, string $label, string $value, string $help, string $type, int $max ): void {
		echo '<tr><th scope="row"><label for="' . esc_attr( 'magneroseo-special-' . $id ) . '">' . esc_html( $label ) . '</label></th><td>';
		echo '<input type="' . esc_attr( $type ) . '" class="large-text" id="' . esc_attr( 'magneroseo-special-' . $id ) . '" name="' . esc_attr( self::FIELD . '[' . $name . ']' ) . '" value="' . esc_attr( $value ) . '" maxlength="' . esc_attr( (string) $max ) . '" autocomplete="off" spellcheck="false" />';
		echo '<p class="description">' . esc_html( $help ) . '</p></td></tr>';
	}

	/**
	 * One row with a text area of the posted array.
	 *
	 * @param string $id    The id of the field.
	 * @param string $name  The name inside the posted array.
	 * @param string $label The label of the row.
	 * @param string $value The stored value.
	 * @param string $help  The help text.
	 * @param int    $max   The most characters.
	 */
	private function row_textarea( string $id, string $name, string $label, string $value, string $help, int $max ): void {
		echo '<tr><th scope="row"><label for="' . esc_attr( 'magneroseo-special-' . $id ) . '">' . esc_html( $label ) . '</label></th><td>';
		echo '<textarea class="large-text" rows="4" id="' . esc_attr( 'magneroseo-special-' . $id ) . '" name="' . esc_attr( self::FIELD . '[' . $name . ']' ) . '" maxlength="' . esc_attr( (string) $max ) . '">' . esc_textarea( $value ) . '</textarea>';
		echo '<p class="description">' . esc_html( $help ) . '</p></td></tr>';
	}

	/**
	 * One row with a select of the posted array.
	 *
	 * @param string                $id      The id of the field.
	 * @param string                $name    The name inside the posted array.
	 * @param string                $label   The label of the row.
	 * @param string                $value   The stored value.
	 * @param array<string, string> $choices The choices: the word and its label.
	 */
	private function row_select( string $id, string $name, string $label, string $value, array $choices ): void {
		echo '<tr><th scope="row"><label for="' . esc_attr( 'magneroseo-special-' . $id ) . '">' . esc_html( $label ) . '</label></th><td>';
		echo '<select id="' . esc_attr( 'magneroseo-special-' . $id ) . '" name="' . esc_attr( self::FIELD . '[' . $name . ']' ) . '">';

		foreach ( $choices as $word => $text ) {
			echo '<option value="' . esc_attr( $word ) . '"' . selected( $value, $word, false ) . '>' . esc_html( $text ) . '</option>';
		}

		echo '</select></td></tr>';
	}

	/**
	 * One row with the check boxes of the post types a family may read.
	 *
	 * @param string             $family   The family.
	 * @param array<int, string> $selected The post types that are chosen.
	 * @param string             $label    The label of the group.
	 */
	private function row_post_types( string $family, array $selected, string $label ): void {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td><fieldset class="magneroseo-fieldset"><legend class="screen-reader-text">' . esc_html( $label ) . '</legend><div class="magneroseo-choices">';

		foreach ( $this->types() as $type => $name ) {
			$id = 'magneroseo-special-' . $family . '-type-' . $type;

			echo '<label class="magneroseo-choice" for="' . esc_attr( $id ) . '"><input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( self::FIELD . '[post_types][]' ) . '" value="' . esc_attr( $type ) . '"' . checked( in_array( $type, $selected, true ), true, false ) . ' /> ' . esc_html( $name ) . '</label>';
		}

		echo '</div></fieldset></td></tr>';
	}

	/**
	 * The row with the select of the one post type of the episodes.
	 *
	 * @param string $selected The post type that is chosen, empty for none.
	 */
	private function row_post_type_choice( string $selected ): void {
		$choices = array( '' => __( '— choose a post type —', 'magnero-seo' ) ) + $this->types();

		$this->row_select( 'podcast-post-type', 'post_type', __( 'Post type of the episodes', 'magnero-seo' ), $selected, $choices );
	}

	/**
	 * The post types a person may choose: the ones that carry Magnero SEO data and have a public front end, by their key and their name.
	 *
	 * @return array<string, string>
	 */
	private function types(): array {
		$types = array();

		foreach ( $this->support->post_types() as $type ) {
			if ( ! PostJudge::is_usable_type( $type ) ) {
				continue;
			}

			$object         = get_post_type_object( $type );
			$types[ $type ] = null === $object ? $type : (string) $object->labels->singular_name;
		}

		return $types;
	}

	/**
	 * The family whose check the request that brought the person here was (its result, or its refusal), or the empty text. Navigation only: it decides where a notice is printed and changes nothing.
	 */
	private function check_family(): string {
		$word = '' !== $this->query_word( self::ERROR ) ? $this->query_word( self::OP ) : $this->query_word( self::DONE );

		return in_array( $word, array( 'check_news', 'check_video', 'check_podcast' ), true ) ? substr( $word, 6 ) : '';
	}

	/**
	 * The notice after a change, a refusal or a check, from the fixed words and counters of the query string. The result or the refusal of a check is printed once, inside the dialog of its
	 * family (a call with that family); the call of the screen prints every other notice, and a check only when there is no dialog to print it in ($force).
	 *
	 * @param string $family The family of the dialog that prints it, the empty text for the screen.
	 * @param bool   $force  Whether the screen prints the notice of a check too.
	 */
	private function render_notice( string $family = '', bool $force = false ): void {
		$check = $this->check_family();

		if ( '' === $family && '' !== $check && ! $force ) {
			return;
		}

		if ( '' !== $family && $check !== $family ) {
			return;
		}

		$done   = $this->query_word( self::DONE );
		$error  = $this->query_word( self::ERROR );
		$issues = $this->issues_from_query();

		if ( '' !== $error ) {
			echo '<div class="notice notice-error inline" role="status"><p>' . esc_html( self::message( $error ) ) . '</p>';

			if ( array() !== $issues ) {
				echo '<ul>';

				foreach ( $issues as $issue ) {
					echo '<li><code>' . esc_html( $issue->path ) . '</code>: ' . esc_html( $issue->message ) . '</li>';
				}

				echo '</ul>';
			}

			echo '</div>';

			return;
		}

		$text = match ( $done ) {
			'news' => __( 'The news sitemap settings were saved.', 'magnero-seo' ),
			'video' => __( 'The video sitemap settings were saved.', 'magnero-seo' ),
			'podcast' => __( 'The podcast feed settings were saved.', 'magnero-seo' ),
			'check_news', 'check_video', 'check_podcast' => __( 'The check ran. Nothing was changed or sent.', 'magnero-seo' ),
			default => '',
		};

		if ( '' === $text ) {
			return;
		}

		echo '<div class="notice notice-success inline" role="status"><p>' . esc_html( $text ) . '</p>';

		$counts = $this->counts_from_query();

		if ( array() !== $counts ) {
			echo '<p>' . esc_html( self::counts_text( $counts ) ) . '</p>';
		}

		$reasons = $this->reasons_from_query();

		if ( array() !== $reasons ) {
			$parts = array();

			foreach ( $reasons as $word => $count ) {
				$parts[] = self::reason_text( $word ) . ': ' . number_format_i18n( $count );
			}

			echo '<p>' . esc_html__( 'Left out:', 'magnero-seo' ) . ' ' . esc_html( implode( '; ', $parts ) ) . '</p>';
		}

		echo '</div>';
	}

	/**
	 * Sends the browser back to the screen with a notice and ends the request.
	 *
	 * @param Result $result    The answer.
	 * @param string $operation The operation that was made.
	 */
	private function back( Result $result, string $operation ): never {
		$args = array();

		if ( $result->ok() ) {
			$args[ self::DONE ] = $operation;

			$counts = self::counts_to_query( $result->data );

			if ( '' !== $counts ) {
				$args[ self::COUNTS ] = $counts;
			}

			$reasons = self::reasons_to_query( $result->data );

			if ( '' !== $reasons ) {
				$args[ self::REASONS ] = $reasons;
			}
		} else {
			$args[ self::ERROR ] = $result->code;
			$args[ self::OP ]    = $operation;

			$issues = self::issues_to_query( $result->issues );

			if ( '' !== $issues ) {
				$args[ self::ISSUES ] = $issues;
			}
		}

		wp_safe_redirect( add_query_arg( $args, $this->screen_url() ) );
		exit;
	}

	/**
	 * The counters of an answer as one short query value: "name.number" pairs joined by commas, names and numbers only (a flag is 0 or 1).
	 *
	 * @param array<string, mixed> $data The data of the answer.
	 */
	private static function counts_to_query( array $data ): string {
		$pairs = array();

		foreach ( array( 'listed', 'files', 'candidates', 'scanned', 'stored', 'not_listed', 'first_pages', 'first_looked' ) as $name ) {
			if ( isset( $data[ $name ] ) && is_int( $data[ $name ] ) && $data[ $name ] >= 0 ) {
				$pairs[] = $name . '.' . $data[ $name ];
			}
		}

		foreach ( array( 'cut', 'scan_capped', 'retention_cut' ) as $name ) {
			if ( isset( $data[ $name ] ) && is_bool( $data[ $name ] ) ) {
				$pairs[] = $name . '.' . ( $data[ $name ] ? 1 : 0 );
			}
		}

		if ( isset( $data['would_fail'] ) && is_string( $data['would_fail'] ) && '' !== $data['would_fail'] ) {
			$pairs[] = 'would_fail.1';
		}

		return implode( ',', $pairs );
	}

	/**
	 * The words of the report of an answer as one short query value: "word.number" pairs joined by commas, at most twelve.
	 *
	 * @param array<string, mixed> $data The data of the answer.
	 */
	private static function reasons_to_query( array $data ): string {
		$counts = isset( $data['report']['counts'] ) && is_array( $data['report']['counts'] ) ? $data['report']['counts'] : array();
		$pairs  = array();

		foreach ( $counts as $word => $count ) {
			if ( is_string( $word ) && is_int( $count ) && 1 === preg_match( '/\A[a-z0-9_]{1,40}\z/', $word ) ) {
				$pairs[] = $word . '.' . $count;
			}
		}

		return implode( ',', array_slice( $pairs, 0, 12 ) );
	}

	/**
	 * The issues of a refusal as one short query value: "path:code" pairs joined by commas, at most ten (fixed words and field paths only).
	 *
	 * @param array<int, Issue> $issues The issues.
	 */
	private static function issues_to_query( array $issues ): string {
		$pairs = array();

		foreach ( $issues as $issue ) {
			if ( 1 === preg_match( '/\A[a-z0-9_.]{1,80}\z/', $issue->path ) && 1 === preg_match( '/\A[a-z0-9_]{1,40}\z/', $issue->code ) ) {
				$pairs[] = $issue->path . ':' . $issue->code;
			}
		}

		return implode( ',', array_slice( $pairs, 0, 10 ) );
	}

	/**
	 * The counters of the query string, validated word by word.
	 *
	 * @return array<string, int>
	 */
	private function counts_from_query(): array {
		return self::pairs( $this->query_text( self::COUNTS ), '/\A([a-z_]{1,20})\.([0-9]{1,10})\z/' );
	}

	/**
	 * The words of the report of the query string, validated word by word.
	 *
	 * @return array<string, int>
	 */
	private function reasons_from_query(): array {
		return self::pairs( $this->query_text( self::REASONS ), '/\A([a-z0-9_]{1,40})\.([0-9]{1,10})\z/' );
	}

	/**
	 * The issues of the query string, validated pair by pair; the sentence of an issue is the fixed sentence of its code.
	 *
	 * @return array<int, Issue>
	 */
	private function issues_from_query(): array {
		$issues = array();

		foreach ( explode( ',', $this->query_text( self::ISSUES ) ) as $pair ) {
			if ( 1 === preg_match( '/\A([a-z0-9_.]{1,80}):([a-z0-9_]{1,40})\z/', $pair, $found ) ) {
				$issues[] = Fields::issue( $found[1], $found[2] );
			}
		}

		return array_slice( $issues, 0, 10 );
	}

	/**
	 * Reads "name.number" pairs.
	 *
	 * @param string $text    The query value.
	 * @param string $pattern The pattern of one pair, with the name and the number as its groups.
	 * @return array<string, int>
	 */
	private static function pairs( string $text, string $pattern ): array {
		$out = array();

		foreach ( explode( ',', $text ) as $pair ) {
			if ( 1 === preg_match( $pattern, $pair, $found ) ) {
				$out[ $found[1] ] = (int) $found[2];
			}
		}

		return array_slice( $out, 0, 24, true );
	}

	/**
	 * The sentence of a list of counters.
	 *
	 * @param array<string, int> $counts The counters.
	 */
	private static function counts_text( array $counts ): string {
		$known = array(
			'listed'        => __( 'would be listed', 'magnero-seo' ),
			'files'         => __( 'files', 'magnero-seo' ),
			'candidates'    => __( 'posts with data', 'magnero-seo' ),
			'scanned'       => __( 'posts looked at', 'magnero-seo' ),
			'stored'        => __( 'posts with episode fields', 'magnero-seo' ),
			'not_listed'    => __( 'not listed', 'magnero-seo' ),
			'first_pages'   => __( 'pages in the first file', 'magnero-seo' ),
			'first_looked'  => __( 'posts looked at for the first file', 'magnero-seo' ),
			'cut'           => __( 'cut by a limit (1 = yes)', 'magnero-seo' ),
			'scan_capped'   => __( 'stopped by the scan limit (1 = yes)', 'magnero-seo' ),
			'retention_cut' => __( 'more than the 500 newest episodes were found (1 = yes)', 'magnero-seo' ),
			'would_fail'    => __( 'a request for the file would fail with a fixed reason, because a limit would only make it look complete (1 = yes)', 'magnero-seo' ),
		);
		$parts = array();

		foreach ( $counts as $name => $count ) {
			if ( isset( $known[ $name ] ) ) {
				$parts[] = $known[ $name ] . ': ' . number_format_i18n( $count );
			}
		}

		return implode( '; ', $parts );
	}

	/**
	 * The words of the reasons a post is left out of an output, for the screen and for the notices.
	 *
	 * @param string $word The fixed word.
	 */
	public static function reason_text( string $word ): string {
		return match ( $word ) {
			'excluded_manually' => __( 'excluded from the sitemaps by hand', 'magnero-seo' ),
			'site_private' => __( 'the site asks search engines not to index it', 'magnero-seo' ),
			'not_public' => __( 'not public (draft, private, scheduled or password protected)', 'magnero-seo' ),
			'noindex' => __( 'marked noindex', 'magnero-seo' ),
			'canonical_elsewhere' => __( 'its canonical address names another page', 'magnero-seo' ),
			'no_canonical' => __( 'it declares no canonical address', 'magnero-seo' ),
			'outside_site' => __( 'its address is outside this site', 'magnero-seo' ),
			'invalid_url' => __( 'its address cannot be written', 'magnero-seo' ),
			'redirected' => __( 'a redirect rule redirects it', 'magnero-seo' ),
			'unsupported_type' => __( 'a post type this plugin does not manage', 'magnero-seo' ),
			'doc_unreadable' => __( 'its stored data is damaged or newer', 'magnero-seo' ),
			'unreadable' => __( 'its data could not be read within the safe limit', 'magnero-seo' ),
			'not_found' => __( 'the post no longer exists', 'magnero-seo' ),
			'news_excluded' => __( 'marked "not news"', 'magnero-seo' ),
			'news_not_included' => __( 'not marked as news', 'magnero-seo' ),
			'date_invalid' => __( 'no valid publication date', 'magnero-seo' ),
			'date_out_of_window' => __( 'not published within the last two days', 'magnero-seo' ),
			'date_future' => __( 'published in the future', 'magnero-seo' ),
			'title_invalid' => __( 'no usable title', 'magnero-seo' ),
			'video_none' => __( 'no complete video', 'magnero-seo' ),
			'video_incomplete' => __( 'a video is incomplete', 'magnero-seo' ),
			'video_expired' => __( 'a video has expired', 'magnero-seo' ),
			'video_url_same_as_page' => __( 'a video address is the page itself', 'magnero-seo' ),
			'schema_video_invalid' => __( 'a structured data video does not meet the rules', 'magnero-seo' ),
			'schema_duration_dropped' => __( 'a duration was left out', 'magnero-seo' ),
			'episode_missing' => __( 'no episode fields', 'magnero-seo' ),
			'episode_incomplete' => __( 'an episode field is missing', 'magnero-seo' ),
			'episode_invalid' => __( 'the episode cannot be written', 'magnero-seo' ),
			'guid_missing' => __( 'no GUID yet (save the episode to make it)', 'magnero-seo' ),
			'duplicate_guid' => __( 'the GUID is used by another episode', 'magnero-seo' ),
			'duplicate_enclosure' => __( 'the audio address is used by another episode', 'magnero-seo' ),
			'seo_doc_duplicate' => __( 'it has two rows of its SEO data, so the indexing rules cannot be applied with certainty', 'magnero-seo' ),
			'schema_doc_duplicate' => __( 'it has two rows of its structured data, so its structured data videos are not used', 'magnero-seo' ),
			'video_over_limit' => __( 'more than 16 videos on the page', 'magnero-seo' ),
			'video_duplicate' => __( 'the same video file and player twice', 'magnero-seo' ),
			'source_failed' => __( 'its data could not be read', 'magnero-seo' ),
			default => $word,
		};
	}

	/**
	 * A text of the query string, cleaned. Navigation only: nothing is changed by a request that carries it.
	 *
	 * @param string $key The query word.
	 */
	private function query_text( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only: the notice after a change changes nothing, and every part of the value is validated against a fixed pattern before it is shown.
		return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
	}

	/**
	 * A word of the query string, cleaned.
	 *
	 * @param string $key The query word.
	 */
	private function query_word( string $key ): string {
		return sanitize_key( $this->query_text( $key ) );
	}
}
