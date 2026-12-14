<?php
/**
 * The news, video and podcast box of the post editor.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\SpecialSitemaps\Config;
use MagneroSEO\Domain\SpecialSitemaps\Fields;
use MagneroSEO\Domain\SpecialSitemaps\FormInput;
use MagneroSEO\Domain\SpecialSitemaps\Limits;
use MagneroSEO\Domain\SpecialSitemaps\Names;
use MagneroSEO\Domain\SpecialSitemaps\PostDocument;
use MagneroSEO\Domain\SpecialSitemaps\Result;
use MagneroSEO\Infrastructure\WordPress\SpecialSitemaps\ConfigStore;
use MagneroSEO\Infrastructure\WordPress\SpecialSitemaps\Management;
use WP_Post;
use WP_Screen;

/**
 * The box of the post editor where a person who may edit the post writes what the news sitemap, the video sitemap and the podcast feed need to know about
 * it: whether it is news, the videos the page shows and the podcast episode fields. A regular meta box (it works in the classic and the block editor), added
 * only to the post types that one of the three outputs reads (the types chosen on the settings screen, whether the output is on or not: an editor may prepare
 * data while an output is still off). It is an admin base service, not part of the module that serves the files: the bootstrap registers it on every admin
 * request, once (registering twice changes nothing), so it works while the module is off, and nothing of it runs on the front end.
 *
 * Saving needs the form's nonce AND the right on that very post: the nonce only proves the request came from this form, and the service decides (the WordPress
 * right to edit the post, then the CONTENT permission; Management::object_patch() asks it again, whatever this class checked). A save without the nonce
 * (quick edit, REST, import, autosave, a revision) changes nothing. The form carries the revision of the document it was built from, so a document that
 * somebody else changed meanwhile is refused (STALE) instead of overwritten, and a stored document of a newer version, or a damaged one, is shown as such and
 * never rewritten. One invalid field refuses the whole change and the notice names the fields with fixed sentences that never hold what was typed. Nothing is
 * written from the front end and no GUID is made by anything that only reads or renders: an episode gets its GUID when it is saved here (or by a tool),
 * once.
 *
 * Layout (the original design, in the language of the approved editor's field rows and cards). The outputs that read the post type are the tabs of one group (News sitemap, Videos on this page,
 * Podcast episode; with one output there is nothing to switch between and the fields are simply there); every control is a field row (a label, the control, no nested form); each stored video is a
 * collapsible entry with a badge that says whether the stored data of that video is complete or how many fields it still lacks, and a blank group adds one more; the episode shows its GUID when it has
 * one and says, when it has none, that the GUID is made once when these fields are first saved (showing the box never makes it); the card "Right now, from what is saved" is a table of the three
 * outputs, each with a badge and the fixed reasons. The size of an audio file is only what is typed or what WordPress stored for the named media item: it is never guessed or measured, and nothing is
 * fetched. The box id, the nonce, the revision field, the names and ids of the fields, the hooks and the service calls are the ones the box always had.
 *
 * Preparing data is allowed whether an output is on or not. The box says what each output would do with the post right now, in the words of the shared
 * indexing policy ("not public", "noindex", "its canonical address names another page" and so on); it never says that anything is published, indexed or accepted
 * by a search engine or a directory.
 */
final class SpecialSitemapsEditor {

	/**
	 * Whether the hooks were added.
	 *
	 * @var bool
	 */
	private bool $registered = false;

	/**
	 * Creates the editor.
	 *
	 * @param Management  $management The one service that reads and changes the data of a post.
	 * @param ConfigStore $config     The stored configuration (it says which post types an output reads).
	 */
	public function __construct(
		private readonly Management $management,
		private readonly ConfigStore $config,
	) {
	}

	/**
	 * Hooks the box and the save handler. Hooking them again changes nothing.
	 */
	public function register(): void {
		if ( $this->registered ) {
			return;
		}

		$this->registered = true;

		add_action( 'add_meta_boxes', array( $this, 'add_box' ) );
		add_action( 'save_post', array( $this, 'save_post' ), 20, 2 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Loads the stylesheets and the script of the shared interface on the edit screen of a post type that has this box (the post types of the SEO fields box already
	 * load them; a type that only this box serves would otherwise be left with a plain box). Nothing is loaded anywhere else, and nothing twice.
	 *
	 * @param mixed $hook Hook suffix of the admin page that is loading.
	 */
	public function enqueue( mixed $hook ): void {
		unset( $hook );

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen instanceof WP_Screen || 'post' !== $screen->base || ! in_array( (string) $screen->post_type, $this->types(), true ) || wp_script_is( AdminAssets::SCRIPT_UI, 'enqueued' ) ) {
			return;
		}

		( new AdminAssets( dirname( __DIR__, 2 ) . '/magnero-seo.php', defined( 'MAGNERO_SEO_VERSION' ) ? (string) MAGNERO_SEO_VERSION : '0' ) )->enqueue_embedded();
	}

	/**
	 * Adds the box to a post type that one of the three outputs reads.
	 *
	 * @param mixed $post_type Post type slug passed by core.
	 */
	public function add_box( mixed $post_type ): void {
		if ( ! is_string( $post_type ) || ! in_array( $post_type, $this->types(), true ) ) {
			return;
		}

		add_meta_box( Names::PREFIX . 'special', __( 'Magnero SEO — News, video and podcast', 'magnero-seo' ), array( $this, 'render_box' ), $post_type, 'normal', 'default' );
	}

	/**
	 * Prints the box of a post.
	 *
	 * @param mixed $post The post being edited.
	 */
	public function render_box( mixed $post ): void {
		if ( ! $post instanceof WP_Post ) {
			return;
		}

		$post_id = (int) $post->ID;
		$read    = $this->management->object_get( $post_id );

		// A person who may not change the data of this post gets nothing of it: not the data, not a hint that there is any.
		if ( Result::FORBIDDEN === $read->code ) {
			return;
		}

		if ( ! $read->ok() ) {
			echo '<p>' . esc_html__( 'The news, video and podcast data of this post cannot be shown.', 'magnero-seo' ) . '</p>';

			return;
		}

		$data    = $read->data;
		$applies = (array) $data['applies'];

		echo '<div class="magneroseo-admin magneroseo-embedded magneroseo-special-box">';
		echo '<p class="description">' . esc_html__( 'What you write here is kept with the post. Nothing of it is published unless the output is switched on, the site is public and this page is public, indexable and its own canonical page. It is not sent anywhere, and it makes no promise about what any search engine or directory shows.', 'magnero-seo' ) . '</p>';

		if ( false === $data['writable'] ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'The stored data of this post was written by a newer version of this plugin, or it is damaged. Nothing is used from it, and it cannot be changed here until that is resolved. It was left as it is.', 'magnero-seo' ) . '</p></div></div>';

			return;
		}

		wp_nonce_field( Names::POST_NONCE_PREFIX . $post_id, Names::POST_NONCE );
		echo '<input type="hidden" name="' . esc_attr( Names::POST_INPUT . '[revision]' ) . '" value="' . esc_attr( (string) $read->revision ) . '" />';

		// The outputs that read this post type are the tabs of one group (the fields of each in the flow of the box without the script); with only one of them there is nothing to switch between.
		echo '<div data-magneroseo-tabset data-magneroseo-label="' . esc_attr__( 'News, video and podcast', 'magnero-seo' ) . '">';

		if ( true === ( $applies[ Config::FAMILY_NEWS ] ?? false ) ) {
			echo '<div class="magneroseo-metapanel" id="magneroseo-special-panel-news" data-magneroseo-tabpanel data-label="' . esc_attr__( 'News sitemap', 'magnero-seo' ) . '">';
			$this->render_news( (string) $data['news'] );
			echo '</div>';
		}

		if ( true === ( $applies[ Config::FAMILY_VIDEO ] ?? false ) ) {
			echo '<div class="magneroseo-metapanel" id="magneroseo-special-panel-video" data-magneroseo-tabpanel data-label="' . esc_attr__( 'Videos on this page', 'magnero-seo' ) . '">';
			$this->render_videos( $post_id, (array) $data['document'], (array) $data['missing'] );
			echo '</div>';
		}

		if ( true === ( $applies[ Config::FAMILY_PODCAST ] ?? false ) ) {
			echo '<div class="magneroseo-metapanel" id="magneroseo-special-panel-podcast" data-magneroseo-tabpanel data-label="' . esc_attr__( 'Podcast episode', 'magnero-seo' ) . '">';
			$this->render_episode( (array) $data['document'], (array) $data['missing'] );
			echo '</div>';
		}

		echo '</div>';

		$this->render_outputs( $post_id );

		echo '</div>';
	}

	/**
	 * Saves the posted fields of a post.
	 *
	 * @param mixed $post_id Post ID.
	 * @param mixed $post    The post being saved.
	 */
	public function save_post( mixed $post_id, mixed $post ): void {
		if ( ! is_int( $post_id ) || ! $post instanceof WP_Post ) {
			return;
		}

		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}

		$posted = $this->posted_input( Names::POST_NONCE, Names::POST_NONCE_PREFIX . $post_id );

		if ( null === $posted ) {
			return;
		}

		$revision = is_string( $posted['revision'] ?? null ) ? $posted['revision'] : '';
		$patch    = FormInput::post( $posted );

		if ( array() === $patch ) {
			return;
		}

		$result = $this->management->object_patch( $post_id, $patch, $revision, false );

		if ( ! $result->ok() ) {
			Notices::add( self::messages( $result ) );
		}
	}

	/**
	 * The notice sentences of a refused change: one sentence for the refusal and one for each field that was refused.
	 *
	 * @param Result $result The answer of the service.
	 * @return array<int, string>
	 */
	public static function messages( Result $result ): array {
		$head = match ( $result->code ) {
			Result::FORBIDDEN => __( 'You are not allowed to change the news, video and podcast data of this post.', 'magnero-seo' ),
			Result::STALE => __( 'The news, video and podcast data of this post was changed by somebody else after this page was opened, so your changes to it were not saved. Reload the page and enter them again.', 'magnero-seo' ),
			Result::BLOCKED => __( 'The stored news, video and podcast data of this post was written by a newer version of this plugin, or it is damaged, so it was left as it is.', 'magnero-seo' ),
			Result::OVER_CAPACITY => __( 'The news, video and podcast data of this post would be larger than the most this plugin stores for one post (64 KiB, 16 videos). Nothing was saved.', 'magnero-seo' ),
			Result::INVALID => __( 'Some news, video or podcast fields were refused, so none of them was saved:', 'magnero-seo' ),
			default => __( 'The news, video and podcast data of this post could not be saved.', 'magnero-seo' ),
		};
		$out = array( $head );

		foreach ( array_slice( $result->issues, 0, 12 ) as $issue ) {
			if ( $issue instanceof Issue ) {
				$out[] = $issue->path . ': ' . $issue->message;
			}
		}

		return $out;
	}

	/**
	 * The post types that one of the three outputs reads, whether the output is on or not; none while the stored configuration cannot be read.
	 *
	 * @return array<int, string>
	 */
	private function types(): array {
		$config = $this->config->cached()['config'];

		if ( null === $config ) {
			return array();
		}

		return array_values( array_unique( array_merge( $config->post_types( Config::FAMILY_NEWS ), $config->post_types( Config::FAMILY_VIDEO ), $config->post_types( Config::FAMILY_PODCAST ) ) ) );
	}

	/**
	 * The news choice.
	 *
	 * @param string $news The stored choice.
	 */
	private function render_news( string $news ): void {
		$name    = Names::POST_INPUT . '[news]';
		$choices = array(
			PostDocument::NEWS_DEFAULT => __( 'As the site chooses (the News sitemap setting decides whether the posts of this type are news)', 'magnero-seo' ),
			PostDocument::NEWS_INCLUDE => __( 'This post is news (listed for two days after it was first published, when it is eligible)', 'magnero-seo' ),
			PostDocument::NEWS_EXCLUDE => __( 'This post is not news (never listed in the news sitemap)', 'magnero-seo' ),
		);

		echo '<fieldset class="magneroseo-special-news"><legend><strong>' . esc_html__( 'News sitemap', 'magnero-seo' ) . '</strong></legend>';

		foreach ( $choices as $word => $label ) {
			echo '<label><input type="radio" name="' . esc_attr( $name ) . '" value="' . esc_attr( $word ) . '"' . checked( $news, $word, false ) . ' /> ' . esc_html( $label ) . '</label><br />';
		}

		echo '</fieldset>';
	}

	/**
	 * The videos of the post: each stored one, and one blank group to add another.
	 *
	 * @param int                     $post_id  The post ID.
	 * @param array<array-key, mixed> $document The stored document as plain data.
	 * @param array<array-key, mixed> $missing  What the stored videos and the episode still lack.
	 */
	private function render_videos( int $post_id, array $document, array $missing ): void {
		$videos  = isset( $document['videos'] ) && is_array( $document['videos'] ) ? $document['videos'] : array();
		$lacking = isset( $missing['videos'] ) && is_array( $missing['videos'] ) ? $missing['videos'] : array();

		echo '<fieldset class="magneroseo-special-videos"><legend><strong>' . esc_html__( 'Videos on this page', 'magnero-seo' ) . '</strong></legend>';
		echo '<p class="description">' . esc_html( sprintf( /* translators: 1: most videos of a page, 2: most characters of a description */ __( 'Describe the videos this page really shows (at most %1$d). A video is listed only when it has a title, a description (at most %2$d characters), a thumbnail and the address of its file or of its player; nothing is made up or fetched, and the addresses must be public ones that are not this page itself.', 'magnero-seo' ), Limits::VIDEOS_PER_POST, Limits::VIDEO_DESCRIPTION_CHARS ) ) . '</p>';

		foreach ( $videos as $video ) {
			if ( is_array( $video ) && isset( $video['id'] ) && is_string( $video['id'] ) ) {
				$this->render_video( $post_id, $video['id'], $video, isset( $lacking[ $video['id'] ] ) && is_array( $lacking[ $video['id'] ] ) ? $lacking[ $video['id'] ] : array() );
			}
		}

		if ( count( $videos ) < Limits::VIDEOS_PER_POST ) {
			echo '<details class="magneroseo-details magneroseo-special-video"><summary><strong>' . esc_html__( 'Add a video', 'magnero-seo' ) . '</strong></summary>';
			$this->video_fields( $post_id, 'new', array() );
			echo '</details>';
		} else {
			echo '<p>' . esc_html__( 'This post has the most videos it takes. Remove one to add another.', 'magnero-seo' ) . '</p>';
		}

		echo '</fieldset>';
	}

	/**
	 * One stored video.
	 *
	 * @param int                     $post_id The post ID.
	 * @param string                  $id      The identifier of the video.
	 * @param array<array-key, mixed> $video   The video as plain data.
	 * @param array<array-key, mixed> $lacking The names of the fields it still lacks.
	 */
	private function render_video( int $post_id, string $id, array $video, array $lacking ): void {
		$title = isset( $video['title'] ) && is_string( $video['title'] ) ? $video['title'] : $id;

		// The state of the video as the stored data says it (no other read): complete, or how many fields it still lacks.
		$state = array() === $lacking
			? '<span class="magneroseo-badge is-success">' . esc_html__( 'Complete', 'magnero-seo' ) . '</span>'
			: '<span class="magneroseo-badge is-warning">' . esc_html( sprintf( /* translators: %d: number of fields a video still lacks */ __( '%d missing', 'magnero-seo' ), count( $lacking ) ) ) . '</span>';

		echo '<details class="magneroseo-details magneroseo-special-video" open="open"><summary><strong>' . esc_html( $title ) . '</strong> <code>' . esc_html( $id ) . '</code> ' . wp_kses( $state, Kses::admin() ) . '</summary>';

		if ( array() !== $lacking ) {
			echo '<p class="magneroseo-note">' . esc_html( sprintf( /* translators: %s: names of the fields that are still missing */ __( 'Not listed yet: still missing %s.', 'magnero-seo' ), implode( ', ', array_map( 'strval', $lacking ) ) ) ) . '</p>';
		}

		$this->video_fields( $post_id, $id, $video );
		echo '<p><label><input type="checkbox" name="' . esc_attr( Names::POST_INPUT . '[videos][' . $id . '][remove]' ) . '" value="1" /> ' . esc_html__( 'Remove this video when I update the post (it cannot be restored)', 'magnero-seo' ) . '</label></p>';
		echo '</details>';
	}

	/**
	 * The fields of one video.
	 *
	 * @param int                     $post_id The post ID.
	 * @param string                  $id      The identifier of the video, or "new".
	 * @param array<array-key, mixed> $video   The video as plain data, empty for a new one.
	 */
	private function video_fields( int $post_id, string $id, array $video ): void {
		$base = Names::POST_INPUT . '[videos][' . $id . ']';
		$dom  = 'magneroseo-special-' . $post_id . '-' . $id;

		$this->input( $dom . '-title', $base . '[title]', __( 'Title', 'magnero-seo' ), self::text_of( $video, 'title' ), 'text', Limits::VIDEO_TITLE_CHARS );
		$this->area( $dom . '-description', $base . '[description]', __( 'Description', 'magnero-seo' ), self::text_of( $video, 'description' ), Limits::VIDEO_DESCRIPTION_CHARS );
		$this->input( $dom . '-thumbnail', $base . '[thumbnail_url]', __( 'Thumbnail address', 'magnero-seo' ), self::text_of( $video, 'thumbnail_url' ), 'url', Limits::URL_CHARS );
		$this->input( $dom . '-content', $base . '[content_url]', __( 'Address of the video file', 'magnero-seo' ), self::text_of( $video, 'content_url' ), 'url', Limits::URL_CHARS );
		$this->input( $dom . '-player', $base . '[player_url]', __( 'Address of the player (an embed address)', 'magnero-seo' ), self::text_of( $video, 'player_url' ), 'url', Limits::URL_CHARS );
		$this->input( $dom . '-duration', $base . '[duration]', __( 'Duration in seconds (1 to 28,800, optional)', 'magnero-seo' ), self::text_of( $video, 'duration' ), 'text', 5 );
		$this->input( $dom . '-published', $base . '[published]', __( 'Publication date (YYYY-MM-DD, or with time and zone; optional)', 'magnero-seo' ), self::text_of( $video, 'published' ), 'text', 32 );
		$this->input( $dom . '-expires', $base . '[expires]', __( 'Expiration date (YYYY-MM-DD, or with time and zone; optional)', 'magnero-seo' ), self::text_of( $video, 'expires' ), 'text', 32 );
		$this->flag( $dom . '-family', $base . '[family_friendly]', __( 'Suitable for all ages', 'magnero-seo' ), $video['family_friendly'] ?? null );
		$this->flag( $dom . '-subscription', $base . '[requires_subscription]', __( 'Needs a subscription', 'magnero-seo' ), $video['requires_subscription'] ?? null );
		$this->flag( $dom . '-live', $base . '[live]', __( 'Is a live stream', 'magnero-seo' ), $video['live'] ?? null );
	}

	/**
	 * The podcast episode fields.
	 *
	 * @param array<array-key, mixed> $document The stored document as plain data.
	 * @param array<array-key, mixed> $missing  What the stored videos and the episode still lack.
	 */
	private function render_episode( array $document, array $missing ): void {
		$episode = isset( $document['episode'] ) && is_array( $document['episode'] ) ? $document['episode'] : array();
		$base    = Names::POST_INPUT . '[episode]';
		$types   = array( '' => __( '— choose —', 'magnero-seo' ) );

		foreach ( Fields::ENCLOSURE_TYPES as $type ) {
			$types[ $type ] = $type;
		}

		echo '<fieldset class="magneroseo-special-episode"><legend><strong>' . esc_html__( 'Podcast episode', 'magnero-seo' ) . '</strong></legend>';
		echo '<p class="description">' . esc_html__( 'The fields of this episode in the podcast feed. The size of the audio file must be known: it is taken from the media library when you name the media item (when WordPress stored it), or you enter it. It is never guessed or measured, and a zero is never written; an episode without one is not listed. The GUID is made once, the first time you save these fields, and never changes afterwards.', 'magnero-seo' ) . '</p>';

		if ( isset( $missing['episode'] ) && is_array( $missing['episode'] ) && array() !== $missing['episode'] ) {
			echo '<p class="magneroseo-note">' . esc_html( sprintf( /* translators: %s: names of the fields that are still missing */ __( 'Not listed yet: still missing %s.', 'magnero-seo' ), implode( ', ', array_map( 'strval', $missing['episode'] ) ) ) ) . '</p>';
		}

		$this->input( 'magneroseo-special-episode-title', $base . '[title]', __( 'Title', 'magnero-seo' ), self::text_of( $episode, 'title' ), 'text', Limits::PODCAST_TITLE_CHARS );
		$this->area( 'magneroseo-special-episode-summary', $base . '[summary]', __( 'Summary', 'magnero-seo' ), self::text_of( $episode, 'summary' ), Limits::PODCAST_DESCRIPTION_CHARS );
		$this->input( 'magneroseo-special-episode-attachment', $base . '[attachment_id]', __( 'Media library item (ID of the audio file; fills the address, the type and the size that are left empty below)', 'magnero-seo' ), self::text_of( $episode, 'attachment_id' ), 'text', 16 );
		$this->input( 'magneroseo-special-episode-audio', $base . '[audio_url]', __( 'Address of the audio file', 'magnero-seo' ), self::text_of( $episode, 'audio_url' ), 'url', Limits::URL_CHARS );
		$this->input( 'magneroseo-special-episode-length', $base . '[length]', __( 'Size of the audio file in bytes', 'magnero-seo' ), self::text_of( $episode, 'length' ), 'text', 16 );
		$this->choice( 'magneroseo-special-episode-mime', $base . '[mime]', __( 'Media type of the audio file', 'magnero-seo' ), self::text_of( $episode, 'mime' ), $types );
		$this->input( 'magneroseo-special-episode-published', $base . '[published]', __( 'Publication date with time and zone (for example 2026-10-13T10:00:00+00:00)', 'magnero-seo' ), self::text_of( $episode, 'published' ), 'text', 32 );
		$this->flag( 'magneroseo-special-episode-explicit', $base . '[explicit]', __( 'Explicit', 'magnero-seo' ), $episode['explicit'] ?? null );

		// The GUID is only SHOWN here: it is made by the service when these fields are really saved (once), never by showing the box.
		if ( isset( $episode['guid'] ) && is_string( $episode['guid'] ) ) {
			echo '<p><strong>' . esc_html__( 'GUID', 'magnero-seo' ) . '</strong> <code>' . esc_html( $episode['guid'] ) . '</code> <span class="description">' . esc_html__( 'It never changes. Do not reuse it for another episode.', 'magnero-seo' ) . '</span></p>';
		} else {
			echo '<p><strong>' . esc_html__( 'GUID', 'magnero-seo' ) . '</strong> <span class="description">' . esc_html__( 'None yet. It is made once, the first time these fields are saved.', 'magnero-seo' ) . '</span></p>';
		}

		if ( array() !== $episode ) {
			echo '<p><label><input type="checkbox" name="' . esc_attr( $base . '[remove]' ) . '" value="1" /> ' . esc_html__( 'Remove the episode data when I update the post, GUID included (it cannot be restored)', 'magnero-seo' ) . '</label></p>';
		}

		echo '</fieldset>';
	}

	/**
	 * What each output would do with the post now, from the stored data: whether it is on, whether the post type is chosen and whether the post would be
	 * listed, with the fixed words of why not. Reads only.
	 *
	 * @param int $post_id The post ID.
	 */
	private function render_outputs( int $post_id ): void {
		$preview = $this->management->object_preview( $post_id );

		if ( ! $preview->ok() || ! isset( $preview->data['outputs'] ) || ! is_array( $preview->data['outputs'] ) ) {
			return;
		}

		$names = array(
			Config::FAMILY_NEWS    => __( 'News sitemap', 'magnero-seo' ),
			Config::FAMILY_VIDEO   => __( 'Video sitemap', 'magnero-seo' ),
			Config::FAMILY_PODCAST => __( 'Podcast feed', 'magnero-seo' ),
		);

		echo '<div class="magneroseo-card magneroseo-special-outputs"><header><h4>' . esc_html__( 'Right now, from what is saved', 'magnero-seo' ) . '</h4></header>';

		Ui::table_open( __( 'What each output would do with this post', 'magnero-seo' ) );
		echo '<thead><tr><th>' . esc_html__( 'Output', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Status', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Why', 'magnero-seo' ) . '</th></tr></thead><tbody>';

		foreach ( $names as $family => $name ) {
			$state = $preview->data['outputs'][ $family ] ?? null;

			if ( ! is_array( $state ) || true !== ( $state['selected'] ?? false ) ) {
				continue;
			}

			$tone = 'is-warning';
			$text = match ( true ) {
				true === ( $state['listed'] ?? false ) => __( 'would be listed', 'magnero-seo' ),
				true !== ( $state['enabled'] ?? false ) => __( 'switched off', 'magnero-seo' ),
				true !== ( $state['ready'] ?? false ) => __( 'switched on but not complete', 'magnero-seo' ),
				default => __( 'would not be listed', 'magnero-seo' ),
			};

			if ( true === ( $state['listed'] ?? false ) ) {
				$tone = 'is-success';
			} elseif ( true !== ( $state['enabled'] ?? false ) ) {
				$tone = 'is-neutral';
			}

			$why = array();

			foreach ( is_array( $state['reasons'] ?? null ) ? $state['reasons'] : array() as $word ) {
				if ( is_string( $word ) ) {
					$why[] = SpecialSitemapsPanel::reason_text( $word );
				}
			}

			echo '<tr><td>' . esc_html( $name ) . '</td><td><span class="magneroseo-badge ' . esc_attr( $tone ) . '">' . esc_html( $text ) . '</span></td><td>' . esc_html( implode( '; ', $why ) ) . '</td></tr>';
		}

		echo '</tbody>';
		Ui::table_close();
		echo '</div>';
	}

	/**
	 * One single line field.
	 *
	 * @param string $id    The id of the field.
	 * @param string $name  The name of the field.
	 * @param string $label The label.
	 * @param string $value The stored value.
	 * @param string $type  The input type.
	 * @param int    $max   The most characters.
	 */
	private function input( string $id, string $name, string $label, string $value, string $type, int $max ): void {
		echo '<div class="magneroseo-field"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>';
		echo '<input type="' . esc_attr( $type ) . '" class="large-text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" maxlength="' . esc_attr( (string) $max ) . '" autocomplete="off" spellcheck="false" /></div>';
	}

	/**
	 * One text area.
	 *
	 * @param string $id    The id of the field.
	 * @param string $name  The name of the field.
	 * @param string $label The label.
	 * @param string $value The stored value.
	 * @param int    $max   The most characters.
	 */
	private function area( string $id, string $name, string $label, string $value, int $max ): void {
		echo '<div class="magneroseo-field"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>';
		echo '<textarea class="large-text" rows="3" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" maxlength="' . esc_attr( (string) $max ) . '">' . esc_textarea( $value ) . '</textarea></div>';
	}

	/**
	 * One select.
	 *
	 * @param string                $id      The id of the field.
	 * @param string                $name    The name of the field.
	 * @param string                $label   The label.
	 * @param string                $value   The stored value.
	 * @param array<string, string> $choices The choices: the word and its label.
	 */
	private function choice( string $id, string $name, string $label, string $value, array $choices ): void {
		echo '<div class="magneroseo-field"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label><select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '">';

		foreach ( $choices as $word => $text ) {
			echo '<option value="' . esc_attr( (string) $word ) . '"' . selected( $value, (string) $word, false ) . '>' . esc_html( $text ) . '</option>';
		}

		echo '</select></div>';
	}

	/**
	 * One yes, no or not set select.
	 *
	 * @param string $id    The id of the field.
	 * @param string $name  The name of the field.
	 * @param string $label The label.
	 * @param mixed  $value The stored value: true, false or null.
	 */
	private function flag( string $id, string $name, string $label, mixed $value ): void {
		$word = true === $value ? 'yes' : ( false === $value ? 'no' : '' );

		$this->choice(
			$id,
			$name,
			$label,
			$word,
			array(
				''    => __( 'not set', 'magnero-seo' ),
				'yes' => __( 'yes', 'magnero-seo' ),
				'no'  => __( 'no', 'magnero-seo' ),
			)
		);
	}

	/**
	 * A stored value as the text of a field: strings as they are, whole numbers as digits, anything else empty.
	 *
	 * @param array<array-key, mixed> $values The values.
	 * @param string                  $key    The name of the field.
	 */
	private static function text_of( array $values, string $key ): string {
		$value = $values[ $key ] ?? null;

		if ( is_string( $value ) ) {
			return $value;
		}

		return is_int( $value ) ? (string) $value : '';
	}

	/**
	 * The unslashed form input, or null when the request carries no valid nonce for $action or posted no fields. The nonce is read, unslashed and sanitized once,
	 * and verified here before any other form data is touched; the right on the post is the service's business.
	 *
	 * @param string $nonce_field Name of the posted nonce field.
	 * @param string $action      Nonce action.
	 * @return array<array-key, mixed>|null
	 */
	private function posted_input( string $nonce_field, string $action ): ?array {
		$nonce = isset( $_POST[ $nonce_field ] ) && is_string( $_POST[ $nonce_field ] )
			? sanitize_text_field( wp_unslash( $_POST[ $nonce_field ] ) )
			: '';

		if ( '' === $nonce || false === wp_verify_nonce( $nonce, $action ) ) {
			return null;
		}

		// Tags are stripped while percent-encoding (e.g. video/audio URLs) and line breaks stay intact; FormInput and the domain rules judge every field strictly.
		$posted = isset( $_POST[ Names::POST_INPUT ] ) ? map_deep( wp_unslash( $_POST[ Names::POST_INPUT ] ), 'wp_strip_all_tags' ) : null;

		return is_array( $posted ) ? $posted : null;
	}
}
