<?php
/**
 * The screen of the technical module.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use Closure;
use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Domain\Technical\AttachmentPolicy;
use MagneroSEO\Domain\Technical\Directives;
use MagneroSEO\Domain\Technical\FeedTemplate;
use MagneroSEO\Domain\Technical\Limits;
use MagneroSEO\Domain\Technical\MediaText;
use MagneroSEO\Domain\Technical\Verification;
use MagneroSEO\Infrastructure\WordPress\Technical\Management;
use MagneroSEO\Infrastructure\WordPress\Technical\Result;

/**
 * The content of the screen "Technical" (it prints content only; the settings page calls render() for the screen, see the binding in the report of the technical module). Seven forms, one
 * for each choice of the module, each on its own and none inside another: the module switch, the advanced robots directives of the site, the prev and next links, the text of images, the
 * attachment pages, the verification codes and the feeds. Everything is off or empty until the owner says otherwise.
 *
 * Showing the screen reads the stored settings and nothing else (no write, no request). Every change is a POST to one admin-post action that names its form, with its own nonce, the
 * permission of the settings (administrators; the same closure the service was given) and the revision the form was built from: the service refuses a change over another revision, reads the
 * whole form before it writes anything and answers with a word, from which this class makes a notice. A form that was refused is kept for two minutes per user (OwnedData::FORM_TRANSIENT_PREFIX) so
 * the page can show what was typed next to the reasons; it is dropped as it is read, and only when the address says that a refusal sent the browser here. Every field is a typed control (a
 * switch, a list of words, a number, a short text) with its own help, never a free text of directives; a number or a moment that is not exactly valid is refused and named, not repaired.
 *
 * Layout (the original design). A table says what each form holds now (made from the settings that were just read: no further read). The module switch is its own card; the robots, page
 * links, image text, attachment pages and verification forms are the tabs of one group (cards in the flow of the page without the script); the feed form is the detail drawer "RSS & Feed
 * preferences" of the original (Ui::layer_open(), the id the card always had), opened from the strip "More in this area". The seven forms are still seven independent forms with the same names,
 * fields, nonces, revision and service call. A request that came from the feed form comes back with the name of its form ("magneroseo_technical_group") and the fragment of the drawer: the drawer
 * prints the notice, and the reasons of a refusal, inside itself (once) and the marker of the script opens it; every other request prints its notice above the screen. Nothing here posts, writes,
 * schedules or asks anybody anything when the screen is shown; the one transient (the refused form that is shown again) is written only by handle(), for a refused form, and is dropped as it is read.
 *
 * The verification codes are shown only to an administrator. The screen says what each feature does and does not do (no search engine is told anything by the robots directives of a page it
 * can not fetch, noarchive is not used by Google, a verification tag verifies nothing by itself, the attachment redirect never goes to a page that is not public).
 */
final class TechnicalPanel {

	/**
	 * The admin-post action of every change and the prefix of the nonce of each form.
	 */
	public const ACTION = 'magneroseo_technical';

	/**
	 * The name of the posted array that holds the fields of a form.
	 */
	public const FIELD = 'magneroseo_technical_input';

	/**
	 * The query words of the notice after a change and of the page that shows a refused form again.
	 */
	private const NOTICE = 'magneroseo_technical_notice';

	private const RETRY = 'magneroseo_technical_retry';

	/**
	 * The query word that names the form a request came from (one of GROUPS): the feed form is a drawer, and the notice of a request that came from it is shown inside that drawer.
	 */
	private const GROUP = 'magneroseo_technical_group';

	/**
	 * The id of the drawer of the feed form (the id the card of the feed form always had, so that an address that named the card names the drawer).
	 */
	private const FEED_LAYER = 'magneroseo-technical-feed';

	/**
	 * The forms. The links of the content ("links") are a form of the Links section of the general settings, printed only when the stored settings have that group.
	 */
	private const GROUPS = array( 'module', 'robots', 'pagination', 'media', 'attachments', 'verification', 'feed', 'links' );

	/**
	 * The section of the general settings each form printed there belongs to: a request from one of them returns to that section and its notice is printed there.
	 */
	private const GENERAL_SECTIONS = array(
		'module'       => 'links',
		'attachments'  => 'links',
		'links'        => 'links',
		'media'        => 'links',
		'feed'         => 'links',
		'verification' => 'webmaster',
	);

	/**
	 * The place outside this screen the forms being printed belong to (a section of the general settings, or AdminNavigation::CONNECTIONS_RETURN for the manual setup card of the Connections screen),
	 * empty while the screen of the module is printed.
	 *
	 * @var string
	 */
	private string $section = '';

	/**
	 * The snapshot the sections of the general settings and the manual setup card are printed from, read once per request (false until it was read).
	 *
	 * @var array<string, mixed>|null|false
	 */
	private array|null|false $general = false;

	/**
	 * Whether the current user may use the screen.
	 *
	 * @var Closure
	 */
	private Closure $can;

	/**
	 * What a refused form had in it, read once: the group, the text typed in each field and the reasons.
	 *
	 * @var array{group: string, input: array<string, mixed>, messages: list<string>}|null
	 */
	private ?array $recalled = null;

	/**
	 * Creates the panel.
	 *
	 * @param Management   $management The service that makes every change.
	 * @param Closure|null $can        Returns whether the current user may use the screen; manage_options when none is given.
	 */
	public function __construct( private readonly Management $management, ?Closure $can = null ) {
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
		return add_query_arg( 'page', AdminNavigation::SLUG_PREFIX . 'technical', admin_url( 'admin.php' ) );
	}

	/**
	 * A refused value said to a person: the name of the field as the form shows it and what is wrong with the value, never the internal path or code of the settings document.
	 *
	 * @param Issue $issue A refusal of the technical settings.
	 */
	public static function issue_text( Issue $issue ): string {
		$fields = array(
			'feed.before'              => __( 'Text before the content', 'magnero-seo' ),
			'feed.after'               => __( 'Text after the content', 'magnero-seo' ),
			'media.alt_template'       => __( 'Template of the alt text', 'magnero-seo' ),
			'media.title_template'     => __( 'Template of the title', 'magnero-seo' ),
			'links.sponsored_prefixes' => __( 'Sponsored link prefixes', 'magnero-seo' ),
			'links.excluded_hosts'     => __( 'Excluded domains', 'magnero-seo' ),
		);
		$field  = '';

		// A list item is refused under the path of its list and its position ("links.excluded_hosts.2").
		foreach ( $fields as $path => $label ) {
			if ( $issue->path === $path || str_starts_with( $issue->path, $path . '.' ) ) {
				$field = $label;
			}
		}

		$what = match ( $issue->code ) {
			'invalid_template' => __( 'the text is not accepted: plain text only, without HTML tags or control characters, and not too long.', 'magnero-seo' ),
			'invalid_host' => __( 'an entry is not a valid domain name.', 'magnero-seo' ),
			'invalid_prefix' => __( 'an entry is not a valid address prefix.', 'magnero-seo' ),
			'duplicate' => __( 'an entry is listed twice.', 'magnero-seo' ),
			'too_many' => __( 'there are too many entries.', 'magnero-seo' ),
			'too_large' => __( 'the value is too long.', 'magnero-seo' ),
			'invalid_number' => __( 'the number is outside the allowed range.', 'magnero-seo' ),
			'invalid_datetime' => __( 'the date and time are not valid.', 'magnero-seo' ),
			'invalid_code' => __( 'the code is not valid.', 'magnero-seo' ),
			'invalid_choice' => __( 'the choice is not one of the offered ones.', 'magnero-seo' ),
			default => __( 'the value is not accepted.', 'magnero-seo' ),
		};

		/* translators: 1: name of a field as the form shows it, 2: what is wrong with its value */
		return sprintf( __( '%1$s: %2$s', 'magnero-seo' ), '' === $field ? __( 'A value', 'magnero-seo' ) : $field, $what );
	}

	/**
	 * The sentence for the answer of a call, for any screen that shows one.
	 *
	 * @param string $code A code of Result.
	 */
	public static function message( string $code ): string {
		return match ( $code ) {
			Result::OK => __( 'The settings were saved.', 'magnero-seo' ),
			Result::UNCHANGED => __( 'Nothing changed: the form holds what is stored.', 'magnero-seo' ),
			Result::FORBIDDEN => __( 'You are not allowed to do that.', 'magnero-seo' ),
			Result::INVALID => __( 'The form was refused; see the reasons below. Nothing was changed.', 'magnero-seo' ),
			Result::STALE => __( 'The settings changed after this page was opened, so nothing was changed. Reload the page and try again.', 'magnero-seo' ),
			Result::BLOCKED => __( 'The stored settings were written by a newer version of this plugin, or they are damaged. Nothing is used from them, and they were not changed.', 'magnero-seo' ),
			default => __( 'The settings could not be saved.', 'magnero-seo' ),
		};
	}

	/**
	 * Prints the screen.
	 */
	public function render(): void {
		if ( ! ( $this->can )() ) {
			Ui::state( 'locked', __( 'You are not allowed to manage these settings', 'magnero-seo' ), __( 'Ask an administrator for access, or open another screen.', 'magnero-seo' ) );

			return;
		}

		$snapshot = $this->management->snapshot();

		if ( null === $snapshot ) {
			Ui::state( 'locked', __( 'You are not allowed to manage these settings', 'magnero-seo' ), __( 'Ask an administrator for access, or open another screen.', 'magnero-seo' ) );

			return;
		}

		$usable = null !== $snapshot['settings'];

		// A request that came from the feed form (a drawer) shows its notice inside that drawer, once, and the marker of the script opens the drawer. Every other notice, and the notice of a
		// screen whose settings cannot be used (there is no drawer then), is printed here, above the screen.
		$owner = $usable && 'feed' === $this->query_group() ? 'feed' : '';

		if ( '' === $owner ) {
			$this->print_notice();
		}

		if ( ! $usable ) {
			Ui::state( 'error', __( 'The settings cannot be used', 'magnero-seo' ), self::message( Result::BLOCKED ), __( 'Reload the screen', 'magnero-seo' ), $this->screen_url() );

			return;
		}

		$settings = (array) $snapshot['settings'];
		$revision = (string) $snapshot['revision'];

		echo '<div class="magneroseo-card"><p>' . esc_html__( 'Every choice here is off or empty until you change it. A change takes effect on the next page that is loaded. Nothing on this screen asks a search engine or any other service anything.', 'magnero-seo' ) . '</p></div>';

		// What is on, read from the settings that were just read (no other read): one row for each form, with the link to it.
		$this->render_overview( $settings );

		// The master switch is its own card; the groups of choices are the tabs below it, each with its own form and its own Save. The feeds are the detail drawer that follows the tabs.
		$this->form_module( $settings, $revision );

		echo '<div class="magneroseo-technical-tabs" data-magneroseo-tabset data-magneroseo-label="' . esc_attr__( 'Technical settings', 'magnero-seo' ) . '">';

		$this->form_robots( (array) $settings['robots'], $revision );
		$this->form_pagination( (array) $settings['pagination'], $revision );
		$this->form_media( (array) $settings['media'], $revision );
		$this->form_attachments( (array) $settings['attachments'], $revision );

		if ( isset( $settings['verification'] ) ) {
			$this->form_verification( (array) $settings['verification'], $revision );
		}

		echo '</div>';

		echo '<div class="magneroseo-card" id="magneroseo-technical-more"><header><h3>' . esc_html__( 'More in this area', 'magnero-seo' );
		Ui::tip( __( 'Open the detail of the feeds: its form and what it does and does not do.', 'magnero-seo' ), __( 'More in this area', 'magnero-seo' ), 'magneroseo-technical-more-about' );
		echo '</h3></header><p class="magneroseo-actions">';
		Ui::layer_link( self::FEED_LAYER, __( 'Feeds', 'magnero-seo' ) );
		echo '</p></div>';

		$this->form_feed( (array) $settings['feed'], $revision, '' !== $owner );
	}

	/**
	 * Prints the forms of the module that stand in a section of the general settings: "links" (the module switch, the attachment pages, the links of the content when the stored settings have that
	 * group, and, under Advanced, the text of images and the feeds) or "webmaster" (the verification codes, administrators only). They are the very forms of this screen (the same fields, nonces,
	 * revision and service call), printed outside every other form; each one carries the section it stands in, so that its request returns there with its notice. The settings are read once for the
	 * request, and only when a section is printed (the general settings print it only while they are the page).
	 *
	 * @param string $section links or webmaster.
	 */
	public function render_general( string $section ): void {
		$snapshot = $this->outside_snapshot();

		if ( null === $snapshot ) {
			Ui::state( 'locked', __( 'You are not allowed to manage these settings', 'magnero-seo' ), __( 'Ask an administrator for access, or open another screen.', 'magnero-seo' ), '', '', true );

			return;
		}

		$this->section = $section;

		if ( ( self::GENERAL_SECTIONS[ $this->query_group() ] ?? '' ) === $section ) {
			$this->print_notice();
		}

		if ( null === $snapshot['settings'] ) {
			Ui::state( 'error', __( 'The settings cannot be used', 'magnero-seo' ), self::message( Result::BLOCKED ), '', '', true );
			$this->section = '';

			return;
		}

		$settings = (array) $snapshot['settings'];
		$revision = (string) $snapshot['revision'];
		$enabled  = true === ( $settings['enabled'] ?? false );

		if ( 'webmaster' === $section ) {
			if ( ! $enabled ) {
				echo '<p class="magneroseo-note" data-state="warning">' . esc_html__( 'The verification codes are saved, but no verification tag is printed on the site while the Technical SEO module is off.', 'magnero-seo' ) . '</p>';
				echo wp_kses( ModuleControl::off_notice( ModuleControl::TECHNICAL ), Kses::admin() );
			}

			// The codes are in the snapshot of an administrator only, and the service asks for an administrator again when they are changed.
			if ( isset( $settings['verification'] ) ) {
				$this->form_verification( (array) $settings['verification'], $revision );
			} else {
				Ui::state( 'locked', __( 'Only an administrator can see and change the verification codes', 'magnero-seo' ), '', '', '', true );
			}

			$this->section = '';

			return;
		}

		if ( ! $enabled ) {
			echo wp_kses( ModuleControl::off_notice( ModuleControl::TECHNICAL ), Kses::admin() );
		}

		$this->form_module( $settings, $revision );
		$this->form_attachments( (array) $settings['attachments'], $revision );

		if ( isset( $settings['links'] ) ) {
			$this->form_links( (array) $settings['links'], $revision );
		}

		echo '<details class="magneroseo-general-advanced"' . ( in_array( $this->query_group(), array( 'media', 'feed' ), true ) ? ' open' : '' ) . '><summary>' . esc_html__( 'Advanced: text of images and feeds', 'magnero-seo' ) . '</summary>';
		$this->form_media( (array) $settings['media'], $revision );
		$this->form_feed_card( (array) $settings['feed'], $revision );
		echo '</details>';

		$this->section = '';
	}

	/**
	 * The owner of the Google verification code for the broker's "add this site to Search Console": the very service, right and revision of the verification form of the Manual setup card, so the token it saves is the
	 * code that card shows. It only reads and writes through that service.
	 */
	public function code_owner(): TechnicalCodeOwner {
		return new TechnicalCodeOwner( $this->management );
	}

	/**
	 * What the manual setup card of the Connections screen shows of the verification codes: whether the stored settings can be used, whether the module is switched on and the code saved for each provider
	 * (an empty text for none), from the one snapshot of the request. Settings that cannot be used (newer, damaged) are "usable" false with no code, so that the card says so instead of a refusal of the person.
	 * Null when the person may not use the screen, or may not see the codes (they are in the snapshot of an administrator only).
	 *
	 * @return array{usable: bool, enabled: bool, codes: array<string, string>}|null
	 */
	public function verification_state(): ?array {
		$snapshot = $this->outside_snapshot();

		if ( null === $snapshot ) {
			return null;
		}

		$settings = $snapshot['settings'];

		// Settings that cannot be used hold no code to look at; that they cannot be used is told to an administrator (the one who sees the codes, Rights::administrator()), and the card stays as it is for anybody else.
		if ( ! is_array( $settings ) ) {
			if ( ! current_user_can( 'manage_options' ) ) {
				return null;
			}

			return array(
				'usable'  => false,
				'enabled' => false,
				'codes'   => array(),
			);
		}

		if ( ! isset( $settings['verification'] ) ) {
			return null;
		}

		$codes = array();

		foreach ( array_keys( Verification::PROVIDERS ) as $provider ) {
			$code               = ( (array) $settings['verification'] )[ $provider ] ?? '';
			$codes[ $provider ] = is_string( $code ) ? $code : '';
		}

		return array(
			'usable'  => true,
			'enabled' => true === ( $settings['enabled'] ?? false ),
			'codes'   => $codes,
		);
	}

	/**
	 * Prints the verification form of this screen inside the manual setup card of the Connections screen: the very form (the same fields, nonce, revision and service call), which carries the return field of
	 * the card, so that its request comes back there with its notice. The notice of a request that came from it, and the reasons and the typed text of a refusal, are printed first.
	 *
	 * @param string $place Where the form returns to: AdminNavigation::CONNECTIONS_RETURN (the manual setup card, the default) or AdminNavigation::SETUP_RETURN (the verification codes part of the Google step of the setup wizard); any other word is the card.
	 * @return bool Whether a notice of this request was printed (the card then opens the drawer that holds the form).
	 */
	public function render_connections_verification( string $place = AdminNavigation::CONNECTIONS_RETURN ): bool {
		$snapshot = $this->outside_snapshot();
		$owned    = 'verification' === $this->query_group();

		if ( $owned ) {
			$this->print_notice();
		}

		// Three different answers, as on the screen of the module: the person may not use the screen; the stored settings cannot be used (newer or damaged: said as such to an administrator, never as a
		// refusal of the person); the person may use the screen but is not an administrator, who alone sees the codes.
		if ( null === $snapshot ) {
			Ui::state( 'locked', __( 'You are not allowed to manage these settings', 'magnero-seo' ), __( 'Ask an administrator for access, or open another screen.', 'magnero-seo' ), '', '', true );

			return $owned;
		}

		$settings = $snapshot['settings'];

		if ( ! is_array( $settings ) && current_user_can( 'manage_options' ) ) {
			Ui::state( 'error', __( 'The settings cannot be used', 'magnero-seo' ), self::message( Result::BLOCKED ), '', '', true );

			return $owned;
		}

		if ( ! isset( $settings['verification'] ) ) {
			Ui::state( 'locked', __( 'Only an administrator can see and change the verification codes', 'magnero-seo' ), '', '', '', true );

			return $owned;
		}

		$this->section = AdminNavigation::SETUP_RETURN === $place ? AdminNavigation::SETUP_RETURN : AdminNavigation::CONNECTIONS_RETURN;

		try {
			echo '<p class="description">' . esc_html( $this->general_intro( 'verification', '' ) ) . '</p>';

			$this->open_form( 'verification', (string) $snapshot['revision'] );
			$this->verification_rows( (array) $settings['verification'] );
			$this->close_form();
		} finally {
			// The forms of this screen and of the general settings never carry the return field of the card, whatever happened while the card's form was printed.
			$this->section = '';
		}

		return $owned;
	}

	/**
	 * The snapshot that the forms printed outside this screen are made from, read once per request and only for a person who may use the screen; null otherwise.
	 *
	 * @return array<string, mixed>|null
	 */
	private function outside_snapshot(): ?array {
		if ( false === $this->general ) {
			$this->general = ( $this->can )() ? $this->management->snapshot() : null;
		}

		// The block above leaves only a snapshot or null here: false (not yet read) was replaced by one of them.
		return $this->general;
	}

	/**
	 * Handles one posted form.
	 */
	public function handle(): void {
		if ( ! ( $this->can )() ) {
			wp_die( esc_html__( 'You are not allowed to manage these settings.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		// A nonce in the address of a GET must never be enough: only a posted form changes technical settings.
		if ( ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' !== $_SERVER['REQUEST_METHOD'] ) || ( ! isset( $_SERVER['REQUEST_METHOD'] ) && array() === $_POST ) ) {
			wp_die( esc_html__( 'Only POST requests are accepted.', 'magnero-seo' ), '', array( 'response' => 405 ) );
		}

		$group = $this->posted_group();

		if ( null === $group ) {
			wp_die( esc_html__( 'The link you followed has expired.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::ACTION . '_' . $group, '_wpnonce_' . $group );

		// Every field is a one-line text or a switch word; the service still reads each value strictly and refuses what is not exactly valid.
		$input    = isset( $_POST[ self::FIELD ] ) && is_array( $_POST[ self::FIELD ] ) ? map_deep( wp_unslash( $_POST[ self::FIELD ] ), 'sanitize_textarea_field' ) : array();
		$revision = isset( $_POST['magneroseo_revision'] ) && is_string( $_POST['magneroseo_revision'] ) ? sanitize_text_field( wp_unslash( $_POST['magneroseo_revision'] ) ) : '';

		$result = $this->management->update( self::patch( $group, $input ), $revision, false );

		if ( Result::INVALID === $result->code ) {
			set_transient(
				OwnedData::FORM_TRANSIENT_PREFIX . get_current_user_id(),
				array(
					'group'    => $group,
					'input'    => $input,
					'messages' => array_values( array_map( array( self::class, 'issue_text' ), $result->issues ) ),
				),
				120
			);
		}

		// The address names the form the request came from, so that the notice of the feed form is shown inside its drawer; the fragment of that drawer takes a page without the script to it. A form of
		// the general settings returns to its section there instead (the address ends with the id of that section), and the verification form of the manual setup card returns to that card.
		$general = AdminNavigation::general_return() ?? AdminNavigation::connections_return() ?? AdminNavigation::setup_return();

		wp_safe_redirect(
			add_query_arg(
				array(
					self::NOTICE => $result->code,
					self::RETRY  => Result::INVALID === $result->code ? '1' : false,
					self::GROUP  => $group,
				),
				$general ?? $this->screen_url()
			) . ( null === $general && 'feed' === $group ? '#' . self::FEED_LAYER : '' )
		);
		exit;
	}

	/**
	 * The patch a posted form means. A value is passed on as it was posted (a switch as true or false, a three state select as null, true or false) and the service refuses what is not
	 * exactly valid; nothing is cleaned or guessed here.
	 *
	 * @param string               $group The form.
	 * @param array<string, mixed> $input The posted fields.
	 * @return array<string, mixed>
	 */
	private static function patch( string $group, array $input ): array {
		$text = static fn ( string $field ): mixed => $input[ $field ] ?? null;

		return match ( $group ) {
			'module' => array( 'enabled' => self::flag( $text( 'enabled' ) ) ),
			'robots' => array(
				'robots' => array(
					'nosnippet'         => self::tri( $text( 'nosnippet' ) ),
					'noimageindex'      => self::tri( $text( 'noimageindex' ) ),
					'notranslate'       => self::tri( $text( 'notranslate' ) ),
					'noarchive'         => self::tri( $text( 'noarchive' ) ),
					'max_snippet'       => $text( 'max_snippet' ),
					'max_video_preview' => $text( 'max_video_preview' ),
					'max_image_preview' => $text( 'max_image_preview' ),
					'unavailable_after' => $text( 'unavailable_after' ),
				),
			),
			'pagination' => array( 'pagination' => array( 'links' => self::flag( $text( 'links' ) ) ) ),
			'media' => array(
				'media' => array(
					'alt'            => self::flag( $text( 'alt' ) ),
					'alt_template'   => $text( 'alt_template' ),
					'title'          => self::flag( $text( 'title' ) ),
					'title_template' => $text( 'title_template' ),
				),
			),
			'attachments' => array(
				'attachments' => array(
					'policy'   => $text( 'policy' ),
					'fallback' => $text( 'fallback' ),
				),
			),
			'verification' => array( 'verification' => array_map( static fn ( string $provider ): mixed => $text( $provider ), array_combine( array_keys( Verification::PROVIDERS ), array_keys( Verification::PROVIDERS ) ) ) ),
			'links' => array(
				'links' => array(
					'external_new_tab'   => self::flag( $text( 'external_new_tab' ) ),
					'external_nofollow'  => self::flag( $text( 'external_nofollow' ) ),
					'sponsored_prefixes' => self::lines( $text( 'sponsored_prefixes' ) ),
					'excluded_hosts'     => self::lines( $text( 'excluded_hosts' ) ),
				),
			),
			default => array(
				'feed' => array(
					'content' => self::flag( $text( 'content' ) ),
					'before'  => $text( 'before' ),
					'after'   => $text( 'after' ),
					'robots'  => $text( 'robots' ),
				),
			),
		};
	}

	/**
	 * A checkbox: "1" is on, "0" or nothing is off, anything else is passed on as it is (and refused).
	 *
	 * @param mixed $value The posted value.
	 */
	private static function flag( mixed $value ): mixed {
		return '1' === $value ? true : ( null === $value || '0' === $value ? false : $value );
	}

	/**
	 * A text area of one entry a line: the list of its lines that are not blank (each without the spaces around it); anything that is not a text is passed on as it is (and refused).
	 *
	 * @param mixed $value The posted value.
	 */
	private static function lines( mixed $value ): mixed {
		if ( ! is_string( $value ) ) {
			return $value;
		}

		$lines = preg_split( '/\r\n|\r|\n/', $value );

		return array_values( array_filter( array_map( 'trim', false === $lines ? array() : $lines ), static fn ( string $line ): bool => '' !== $line ) );
	}

	/**
	 * A three state select: "" (not chosen, null), "1" (true) or "0" (false); anything else is passed on as it is (and refused).
	 *
	 * @param mixed $value The posted value.
	 */
	private static function tri( mixed $value ): mixed {
		return match ( $value ) {
			null, '' => null,
			'1' => true,
			'0' => false,
			default => $value,
		};
	}

	/**
	 * The form that was posted, null when it is none of ours.
	 */
	private function posted_group(): ?string {
		// The group is the one whose nonce the request carries: the posted group field is never read before a nonce is verified.
		foreach ( self::GROUPS as $candidate ) {
			$field = '_wpnonce_' . $candidate;

			if ( ! isset( $_POST[ $field ] ) || ! is_string( $_POST[ $field ] ) ) {
				continue;
			}

			if ( false === wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ $field ] ) ), self::ACTION . '_' . $candidate ) ) {
				continue;
			}

			$posted = isset( $_POST['magneroseo_group'] ) && is_string( $_POST['magneroseo_group'] ) ? sanitize_key( wp_unslash( $_POST['magneroseo_group'] ) ) : '';

			return $posted === $candidate ? $candidate : null;
		}

		return null;
	}

	/**
	 * Prints the notice of the last change, once: a word of the address, matched against the fixed list.
	 */
	private function print_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only: a word that is matched against a fixed list below and changes nothing.
		$code = isset( $_GET[ self::NOTICE ] ) && is_string( $_GET[ self::NOTICE ] ) ? sanitize_key( wp_unslash( $_GET[ self::NOTICE ] ) ) : '';

		if ( ! in_array( $code, array( Result::OK, Result::UNCHANGED, Result::FORBIDDEN, Result::INVALID, Result::STALE, Result::BLOCKED, Result::FAILED ), true ) ) {
			return;
		}

		$tone = in_array( $code, array( Result::OK, Result::UNCHANGED ), true ) ? 'success' : 'error';

		echo '<div class="notice notice-' . esc_attr( $tone ) . ' inline" role="status"><p>' . esc_html( self::message( $code ) ) . '</p>';

		// A saved choice of a module that is switched off changes no page: the success says so, and for a verification code it says which tag is missing.
		if ( 'success' === $tone && $this->module_is_off() ) {
			if ( 'verification' === $this->query_group() ) {
				echo '<p>' . esc_html__( 'The verification code is saved, but the Technical SEO module is off, so no verification tag is printed on the site yet.', 'magnero-seo' ) . '</p>';
			}

			echo wp_kses( ModuleControl::off_notice( ModuleControl::TECHNICAL ), Kses::admin() );
		}

		$recalled = $this->recall();

		if ( null !== $recalled && array() !== $recalled['messages'] ) {
			echo '<ul class="magneroseo-list">';

			foreach ( $recalled['messages'] as $message ) {
				echo '<li>' . esc_html( $message ) . '</li>';
			}

			echo '</ul>';
		}

		echo '</div>';
	}

	/**
	 * Whether the stored settings can be read and hold the module switched off.
	 */
	private function module_is_off(): bool {
		$snapshot = $this->outside_snapshot();

		return null !== $snapshot && is_array( $snapshot['settings'] ?? null ) && true !== ( $snapshot['settings']['enabled'] ?? false );
	}

	/**
	 * The form the request came from, from the address: one of GROUPS, or the empty text. Navigation only: it decides where a notice is printed and changes nothing.
	 */
	private function query_group(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only: a word that is matched against the fixed list of forms below and changes nothing.
		$group = isset( $_GET[ self::GROUP ] ) && is_string( $_GET[ self::GROUP ] ) ? sanitize_key( wp_unslash( $_GET[ self::GROUP ] ) ) : '';

		return in_array( $group, self::GROUPS, true ) ? $group : '';
	}

	/**
	 * What a refused form had in it, once: only when the address says that a refusal sent the browser here, and dropped as it is read. This is the one intentional transient of the screen
	 * (OwnedData::FORM_TRANSIENT_PREFIX, two minutes, one user): handle() writes it only for a refused form, and this method deletes it as it reads it, so opening the screen again shows nothing of it.
	 *
	 * @return array{group: string, input: array<string, mixed>, messages: list<string>}|null
	 */
	private function recall(): ?array {
		if ( null !== $this->recalled ) {
			return $this->recalled;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A flag in the address that only asks the page to show the form again; nothing is changed by it.
		if ( ! isset( $_GET[ self::RETRY ] ) ) {
			return null;
		}

		$key  = OwnedData::FORM_TRANSIENT_PREFIX . get_current_user_id();
		$kept = get_transient( $key );

		delete_transient( $key );

		if ( ! is_array( $kept ) || ! isset( $kept['group'], $kept['input'], $kept['messages'] ) || ! is_string( $kept['group'] ) || ! is_array( $kept['input'] ) || ! is_array( $kept['messages'] ) ) {
			return null;
		}

		$this->recalled = array(
			'group'    => $kept['group'],
			'input'    => $kept['input'],
			'messages' => array_values( array_filter( $kept['messages'], 'is_string' ) ),
		);

		return $this->recalled;
	}

	/**
	 * The text typed in a field of a form that was refused, null when the form was not refused or the field was not in it.
	 *
	 * @param string $group The form.
	 * @param string $field The field.
	 */
	private function typed( string $group, string $field ): ?string {
		$recalled = $this->recall();

		if ( null === $recalled || $group !== $recalled['group'] || ! isset( $recalled['input'][ $field ] ) || ! is_string( $recalled['input'][ $field ] ) ) {
			return null;
		}

		return $recalled['input'][ $field ];
	}

	/**
	 * What each form has saved, in one table: its name (a link to its card, its tab or its drawer), its saved state, and a short sentence. It is made from the settings that render() has
	 * already read, so showing it reads nothing more; it says nothing that the settings do not hold, and nothing about what a page prints: every output asks its own conditions again
	 * (the module switch, the owner of the front end, the kind of request), which this table does not know.
	 *
	 * The module row is the saved switch (On or Off). Every other row says whether its form holds a saved choice (Set or Not set), and "Set, module off" while the switch is off, because
	 * then no output uses it (each one reads the switch and does nothing while it is off). A robots switch saved as false ("No, do not ask for it") is a saved choice that restricts nothing, so it is counted
	 * apart from the restrictions and limits. The two choices of the feeds are independent (FeedOutput::register() hooks the robots header for "noindex" whether the text is on or not, and
	 * hooks the text only when it is on and one of its two texts is not empty), so both are told.
	 *
	 * @param array<string, mixed> $settings The settings.
	 */
	private function render_overview( array $settings ): void {
		$enabled  = true === ( $settings['enabled'] ?? false );
		$robots   = (array) ( $settings['robots'] ?? array() );
		$declined = count( array_filter( $robots, static fn ( mixed $value ): bool => false === $value ) );
		$limits   = count( array_filter( $robots, static fn ( mixed $value ): bool => null !== $value && false !== $value ) );
		$media    = (array) ( $settings['media'] ?? array() );
		$policy   = (string) ( ( (array) ( $settings['attachments'] ?? array() ) )['policy'] ?? AttachmentPolicy::OFF );
		$feed     = (array) ( $settings['feed'] ?? array() );
		$content  = true === ( $feed['content'] ?? false );
		$texts    = '' !== (string) ( $feed['before'] ?? '' ) || '' !== (string) ( $feed['after'] ?? '' );
		$noindex  = FeedTemplate::ROBOTS_NOINDEX === ( $feed['robots'] ?? FeedTemplate::ROBOTS_INHERIT );
		$rows     = array(
			array(
				'magneroseo-technical-module',
				__( 'The technical module', 'magnero-seo' ),
				$enabled,
				$enabled ? __( 'This table shows what is saved, not what a page prints.', 'magnero-seo' ) : __( 'While the module is off, none of the saved choices below is used.', 'magnero-seo' ),
			),
			array(
				'magneroseo-technical-robots',
				__( 'Robots', 'magnero-seo' ),
				$limits + $declined > 0,
				$limits + $declined > 0
					/* translators: 1: number of robots restrictions and limits that are saved, 2: number of robots switches saved as "No, do not ask for it" */
					? sprintf( __( 'Restrictions and limits set: %1$d. Switches set to "No": %2$d.', 'magnero-seo' ), $limits, $declined )
					: __( 'No directive is chosen.', 'magnero-seo' ),
			),
			array( 'magneroseo-technical-pagination', __( 'Page links', 'magnero-seo' ), true === ( ( (array) ( $settings['pagination'] ?? array() ) )['links'] ?? false ), '' ),
			array( 'magneroseo-technical-media', __( 'Image text', 'magnero-seo' ), true === ( $media['alt'] ?? false ) || true === ( $media['title'] ?? false ), '' ),
			array(
				'magneroseo-technical-attachments',
				__( 'Attachment pages', 'magnero-seo' ),
				AttachmentPolicy::OFF !== $policy,
				match ( $policy ) {
					AttachmentPolicy::REDIRECT => __( 'Redirect (301) to the page the file belongs to', 'magnero-seo' ),
					AttachmentPolicy::NOINDEX => __( 'Keep the page and ask search engines not to index it', 'magnero-seo' ),
					default => '',
				},
			),
		);

		if ( isset( $settings['verification'] ) ) {
			$codes  = count( array_filter( (array) $settings['verification'], static fn ( mixed $value ): bool => is_string( $value ) && '' !== $value ) );
			$rows[] = array(
				'magneroseo-technical-verification',
				__( 'Verification', 'magnero-seo' ),
				$codes > 0,
				$codes > 0 ? sprintf( /* translators: %d: number of verification codes that are stored */ __( '%d codes are stored.', 'magnero-seo' ), $codes ) : __( 'No code is stored.', 'magnero-seo' ),
			);
		}

		$text = match ( true ) {
			$content && $texts => __( 'Text of the entries: on.', 'magnero-seo' ),
			$content => __( 'Text of the entries: on, but both texts are empty.', 'magnero-seo' ),
			$texts => __( 'Text of the entries: off; a text is saved.', 'magnero-seo' ),
			default => __( 'Text of the entries: off.', 'magnero-seo' ),
		};
		$rows[] = array(
			self::FEED_LAYER,
			__( 'Feeds', 'magnero-seo' ),
			$content || $noindex,
			$text . ' ' . ( $noindex ? __( 'Robots header of the feeds: noindex.', 'magnero-seo' ) : __( 'Robots header of the feeds: says nothing of its own.', 'magnero-seo' ) ),
		);

		echo '<div class="magneroseo-card" id="magneroseo-technical-overview"><header><h3>' . esc_html__( 'At a glance', 'magnero-seo' );
		Ui::tip( __( 'Read from the stored settings. A choice only counts while the technical module is on.', 'magnero-seo' ), __( 'At a glance', 'magnero-seo' ), 'magneroseo-technical-overview-about' );
		echo '</h3></header>';

		Ui::table_open( __( 'Choices of the technical module', 'magnero-seo' ) );
		echo '<thead><tr><th>' . esc_html__( 'Choice', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Saved state', 'magnero-seo' ) . '</th><th>' . esc_html__( 'In short', 'magnero-seo' ) . '</th></tr></thead><tbody>';

		foreach ( $rows as $index => $row ) {
			// The first row is the module switch itself; every other row is a saved choice, which no output uses while that switch is off.
			$badge = match ( true ) {
				0 === $index => $row[2] ? array( 'is-success', __( 'On', 'magnero-seo' ) ) : array( 'is-neutral', __( 'Off', 'magnero-seo' ) ),
				! $row[2] => array( 'is-neutral', __( 'Not set', 'magnero-seo' ) ),
				$enabled => array( 'is-info', __( 'Set', 'magnero-seo' ) ),
				default => array( 'is-warning', __( 'Set, module off', 'magnero-seo' ) ),
			};

			echo '<tr><td><a href="#' . esc_attr( $row[0] ) . '">' . esc_html( $row[1] ) . '</a></td><td><span class="magneroseo-badge ' . esc_attr( $badge[0] ) . '">' . esc_html( $badge[1] ) . '</span></td><td>' . esc_html( $row[3] ) . '</td></tr>';
		}

		echo '</tbody>';
		Ui::table_close();
		echo '</div>';
	}

	/**
	 * The module switch.
	 *
	 * @param array<string, mixed> $settings The settings.
	 * @param string               $revision The revision the form is built from.
	 */
	private function form_module( array $settings, string $revision ): void {
		$on = $this->typed( 'module', 'enabled' ) ?? ( true === ( $settings['enabled'] ?? false ) ? '1' : '0' );

		$this->open( 'module', $revision, __( 'The technical module', 'magnero-seo' ), __( 'Off by default. While it is off the module hooks, reads and prints nothing, whatever the choices below say. Switching it on changes no page by itself: each choice below is off or empty until you set it.', 'magnero-seo' ) );

		// The state that is stored, not the one that was typed in a refused form: the badge says what the module does now.
		echo '<tr><th scope="row">' . esc_html__( 'Status', 'magnero-seo' ) . '</th><td>' . ( true === ( $settings['enabled'] ?? false ) ? '<span class="magneroseo-badge is-success">' . esc_html__( 'On', 'magnero-seo' ) . '</span>' : '<span class="magneroseo-badge is-neutral">' . esc_html__( 'Off', 'magnero-seo' ) . '</span>' ) . '</td></tr>';
		$this->row_check( 'module', 'enabled', __( 'Switch the technical module on', 'magnero-seo' ), '1' === $on, '' );
		$this->close();
	}

	/**
	 * The advanced robots directives of the site.
	 *
	 * @param array<string, mixed> $robots   The "robots" group.
	 * @param string               $revision The revision the form is built from.
	 */
	private function form_robots( array $robots, string $revision ): void {
		$this->open(
			'robots',
			$revision,
			__( 'Advanced robots directives of the whole site', 'magnero-seo' ),
			__( 'These restrict how a search engine shows your pages. A post or term can state its own choice in the box of its editor, which wins over the site for the fields it states. A directive is added to the one robots tag WordPress prints; it never removes a restriction that WordPress, your theme or another plugin has set, and where both set a number or a preview size the more restrictive one stays. A search engine can only follow a directive on a page it is allowed to fetch.', 'magnero-seo' ),
			__( 'Robots', 'magnero-seo' )
		);

		$labels = array(
			'nosnippet'    => __( 'nosnippet: no text or video snippet', 'magnero-seo' ),
			'noimageindex' => __( 'noimageindex: do not index images on the page', 'magnero-seo' ),
			'notranslate'  => __( 'notranslate: do not offer a translation', 'magnero-seo' ),
			'noarchive'    => __( 'noarchive: historical, Google does not use it', 'magnero-seo' ),
		);

		foreach ( $labels as $field => $label ) {
			$this->row_select(
				'robots',
				$field,
				$label,
				array(
					''  => __( 'Not chosen', 'magnero-seo' ),
					'1' => __( 'Yes, restrict', 'magnero-seo' ),
					'0' => __( 'No, do not ask for it', 'magnero-seo' ),
				),
				$this->typed( 'robots', $field ) ?? ( isset( $robots[ $field ] ) && is_bool( $robots[ $field ] ) ? ( $robots[ $field ] ? '1' : '0' ) : '' ),
				''
			);
		}

		foreach ( array(
			'max_snippet'       => __( 'max-snippet: the most characters of a text snippet', 'magnero-seo' ),
			'max_video_preview' => __( 'max-video-preview: the most seconds of a video preview', 'magnero-seo' ),
		) as $field => $label ) {
			/* translators: %d: the largest number that is accepted. */
			$help = sprintf( __( 'Leave empty for no choice. -1 means no limit, 0 means none, and a whole number up to %d is the limit.', 'magnero-seo' ), Directives::NUMBER_MAX );

			$this->row_text( 'robots', $field, $label, $this->typed( 'robots', $field ) ?? ( isset( $robots[ $field ] ) && is_int( $robots[ $field ] ) ? (string) $robots[ $field ] : '' ), $help, 'text', ' inputmode="numeric" size="10" maxlength="8"' );
		}

		$this->row_select(
			'robots',
			'max_image_preview',
			__( 'max-image-preview: the largest image preview', 'magnero-seo' ),
			array(
				'' => __( 'Not chosen', 'magnero-seo' ),
			) + array_combine( Directives::IMAGE_PREVIEWS, Directives::IMAGE_PREVIEWS ),
			$this->typed( 'robots', 'max_image_preview' ) ?? ( isset( $robots['max_image_preview'] ) && is_string( $robots['max_image_preview'] ) ? $robots['max_image_preview'] : '' ),
			__( 'none, standard (a thumbnail size) or large. When another source sets a size, the smaller one stays.', 'magnero-seo' )
		);

		$this->row_text(
			'robots',
			'unavailable_after',
			__( 'unavailable_after: the moment the page stops being shown', 'magnero-seo' ),
			$this->typed( 'robots', 'unavailable_after' ) ?? ( isset( $robots['unavailable_after'] ) && is_string( $robots['unavailable_after'] ) ? $robots['unavailable_after'] : '' ),
			__( 'Leave empty for no choice. A date and time with its zone, for example 2026-12-31T23:59:59Z or 2026-12-31T23:59:59+02:00. It is stored in UTC. A page is removed from results after this moment.', 'magnero-seo' ),
			'text',
			' size="28" maxlength="25"'
		);

		$this->close();
	}

	/**
	 * The prev and next links.
	 *
	 * @param array<string, mixed> $group    The "pagination" group.
	 * @param string               $revision The revision the form is built from.
	 */
	private function form_pagination( array $group, string $revision ): void {
		$on = $this->typed( 'pagination', 'links' ) ?? ( true === ( $group['links'] ?? false ) ? '1' : '0' );

		$this->open( 'pagination', $revision, __( 'Previous and next page links', 'magnero-seo' ), __( 'Off by default. When on, a page that is one page of a list of posts (an archive, the posts page, a search) or of a post split into pages gets a link to its real previous and next page in the head, and nothing else: never to the first or last page, never to a page that does not exist, nothing on a page that is noindex or whose canonical is another page. The links in the body of the page are not touched. They are navigation hints; no search engine is promised to use them.', 'magnero-seo' ), __( 'Page links', 'magnero-seo' ) );
		$this->row_check( 'pagination', 'links', __( 'Write the previous and next page links', 'magnero-seo' ), '1' === $on, '' );
		$this->close();
	}

	/**
	 * The text of images.
	 *
	 * @param array<string, mixed> $group    The "media" group.
	 * @param string               $revision The revision the form is built from.
	 */
	private function form_media( array $group, string $revision ): void {
		$this->open(
			'media',
			$revision,
			__( 'Text of images', 'magnero-seo' ),
			__( 'Off by default, and each part on its own. When on, an image on the page that has no alt text (or no title) gets one made from the template while the page is built. Nothing is saved: no attachment, post or block is changed, and switching it off puts every page back as it was. An alt text you wrote, and an alt text you deliberately left empty for a decorative image, are never changed: a stored empty alt text counts as your decision, and so does an alt attribute that is in the markup. Where nothing proves the alt text was left out (an image a theme prints through a function that hides whether the caller passed one) an empty alt text is kept; images in the text of a post and the featured image are checked more closely. An image that cannot be proved to belong to a public attachment of this site is left as it is.', 'magnero-seo' ),
			__( 'Image text', 'magnero-seo' )
		);

		$tokens = implode( ' ', array_map( static fn ( string $token ): string => '{' . $token . '}', MediaText::TOKENS ) );

		/* translators: 1: the placeholders, 2: the most characters. */
		$help = sprintf( __( 'Placeholders: %1$s ({title} is the title of the image in the media library, {filename} its file name as words). Use {{ and }} for a brace. At most %2$d characters.', 'magnero-seo' ), $tokens, Limits::MEDIA_TEMPLATE_CHARS );

		$this->row_check( 'media', 'alt', __( 'Make the alt text of images that have none', 'magnero-seo' ), '1' === ( $this->typed( 'media', 'alt' ) ?? ( true === ( $group['alt'] ?? false ) ? '1' : '0' ) ), '' );
		$this->row_text( 'media', 'alt_template', __( 'Template of the alt text', 'magnero-seo' ), $this->typed( 'media', 'alt_template' ) ?? (string) ( $group['alt_template'] ?? MediaText::DEFAULT_TEMPLATE ), $help, 'text', ' class="large-text" maxlength="' . (int) Limits::MEDIA_TEMPLATE_CHARS . '"', MediaText::TOKENS );
		$this->row_check( 'media', 'title', __( 'Make the title of images that have none', 'magnero-seo' ), '1' === ( $this->typed( 'media', 'title' ) ?? ( true === ( $group['title'] ?? false ) ? '1' : '0' ) ), '' );
		$this->row_text( 'media', 'title_template', __( 'Template of the title', 'magnero-seo' ), $this->typed( 'media', 'title_template' ) ?? (string) ( $group['title_template'] ?? MediaText::DEFAULT_TEMPLATE ), $help, 'text', ' class="large-text" maxlength="' . (int) Limits::MEDIA_TEMPLATE_CHARS . '"', MediaText::TOKENS );

		$this->close();
	}

	/**
	 * The attachment pages.
	 *
	 * @param array<string, mixed> $group    The "attachments" group.
	 * @param string               $revision The revision the form is built from.
	 */
	private function form_attachments( array $group, string $revision ): void {
		$this->open(
			'attachments',
			$revision,
			__( 'Attachment pages', 'magnero-seo' ),
			__( 'Off by default: WordPress and the settings of your post types decide as before. A redirect goes only to the page the file belongs to, and only when everybody can read that page (published, no password, a public site, an address on this site); never to a draft, a private or protected post, to the file itself or to another site. When there is no such page, the choice below decides. The sitemap never lists attachment pages; that is not changed here.', 'magnero-seo' ),
			__( 'Attachment pages', 'magnero-seo' )
		);

		// Since WordPress 6.4 a site may have attachment pages switched off in core (the option is "0"): core then sends every attachment page to its file, before any choice here that keeps the page.
		if ( '0' === (string) get_option( 'wp_attachment_pages_enabled', '1' ) ) {
			echo '<tr><td colspan="2"><p class="magneroseo-note">' . esc_html__( 'WordPress itself sends the attachment pages of this site to their file (its attachment pages are switched off), so the choices that keep the page have no effect here. Only "Redirect (301) to the page the file belongs to" changes where a visitor goes.', 'magnero-seo' ) . '</p></td></tr>';
		}

		$this->row_select(
			'attachments',
			'policy',
			__( 'What happens to an attachment page', 'magnero-seo' ),
			array(
				AttachmentPolicy::OFF      => __( 'Nothing: leave it as it is', 'magnero-seo' ),
				AttachmentPolicy::REDIRECT => __( 'Redirect (301) to the page the file belongs to', 'magnero-seo' ),
				AttachmentPolicy::NOINDEX  => __( 'Keep the page and ask search engines not to index it', 'magnero-seo' ),
			),
			$this->typed( 'attachments', 'policy' ) ?? (string) ( $group['policy'] ?? AttachmentPolicy::OFF ),
			''
		);
		$this->row_select(
			'attachments',
			'fallback',
			__( 'When there is no page to redirect to', 'magnero-seo' ),
			array(
				AttachmentPolicy::FALLBACK_NOINDEX   => __( 'Keep the page and make it noindex', 'magnero-seo' ),
				AttachmentPolicy::FALLBACK_NOT_FOUND => __( 'Answer "page not found" (404)', 'magnero-seo' ),
			),
			$this->typed( 'attachments', 'fallback' ) ?? (string) ( $group['fallback'] ?? AttachmentPolicy::FALLBACK_NOINDEX ),
			''
		);
		$this->close();
	}

	/**
	 * The verification codes.
	 *
	 * @param array<string, mixed> $codes    The "verification" group.
	 * @param string               $revision The revision the form is built from.
	 */
	private function form_verification( array $codes, string $revision ): void {
		$this->open(
			'verification',
			$revision,
			__( 'Site verification codes', 'magnero-seo' ),
			/* translators: %d: the most bytes of a code. */
			sprintf( __( 'Each code is written as a meta tag with the name that provider reads, on the home page only, and nowhere else. An empty field writes no tag. This only publishes the code you paste: it does not verify anything, and nothing here asks a provider anything. Google\'s HTML tag is for URL-prefix properties; a domain property needs a DNS record. A code may hold letters, digits and the characters . _ ~ + / = - and at most %d bytes.', 'magnero-seo' ), Limits::VERIFICATION_CODE_BYTES ),
			__( 'Verification', 'magnero-seo' )
		);

		$this->verification_rows( $codes );
		$this->close();
	}

	/**
	 * The rows of the verification form: one field for each provider, holding the saved code (or the text of a refused form).
	 *
	 * @param array<string, mixed> $codes The "verification" group.
	 */
	private function verification_rows( array $codes ): void {
		foreach ( Verification::PROVIDERS as $provider => $name ) {
			$this->row_text(
				'verification',
				$provider,
				Verification::LABELS[ $provider ],
				$this->typed( 'verification', $provider ) ?? (string) ( $codes[ $provider ] ?? '' ),
				/* translators: %s: the name of the meta tag. */
				sprintf( __( 'Written as the meta tag "%s".', 'magnero-seo' ), $name ),
				'text',
				' class="large-text" autocomplete="off" maxlength="' . (int) Limits::VERIFICATION_CODE_BYTES . '"'
			);
		}
	}

	/**
	 * The feeds.
	 *
	 * @param array<string, mixed> $group    The "feed" group.
	 * @param string               $revision The revision the form is built from.
	 * @param bool                 $owned    Whether the request came from this form: its notice is then printed first inside the drawer, and the marker opens the drawer.
	 */
	private function form_feed( array $group, string $revision, bool $owned ): void {
		// The detail drawer of the original design ("RSS & Feed preferences"): a card on the page without the script, a layer with it. The form is printed whole inside it, outside every other form.
		Ui::layer_open( self::FEED_LAYER, __( 'Feeds', 'magnero-seo' ), 'drawer' );

		if ( $owned ) {
			$this->print_notice();
		}

		echo '<p class="description">' . esc_html__( 'Off by default. The text goes before and after the content of each entry in your RSS and Atom feeds, only for published posts without a password; other entries and comment feeds are left as they are. It is plain text: HTML is not accepted, and the placeholders are filled with escaped text. The author is the public display name only; the address of the author page is given only when that page is one your site offers to search engines. The robots choice adds an X-Robots-Tag header to the feed response; it never removes a header another source set and does not change what your site says about itself.', 'magnero-seo' ) . '</p>';

		$this->open_form( 'feed', $revision );
		$this->feed_rows( $group );
		$this->close_form();

		Ui::layer_foot( 'drawer' );

		echo '<button type="button" class="button" data-magneroseo-close>' . esc_html__( 'Close', 'magnero-seo' ) . '</button>';

		Ui::layer_close( true );

		if ( $owned ) {
			echo '<span hidden data-magneroseo-initial-layer="' . esc_attr( self::FEED_LAYER ) . '"></span>';
		}
	}

	/**
	 * The feeds as a card of the general settings: the very form of the drawer of this screen (the same fields, nonce and revision), without the drawer.
	 *
	 * @param array<string, mixed> $group    The "feed" group.
	 * @param string               $revision The revision the form is built from.
	 */
	private function form_feed_card( array $group, string $revision ): void {
		$this->open( 'feed', $revision, __( 'Feeds', 'magnero-seo' ), '' );
		$this->feed_rows( $group );
		$this->close();
	}

	/**
	 * The rows of the feed form.
	 *
	 * @param array<string, mixed> $group The "feed" group.
	 */
	private function feed_rows( array $group ): void {
		$tokens = implode( ' ', array_map( static fn ( string $token ): string => '{' . $token . '}', FeedTemplate::TOKENS ) );

		/* translators: 1: the placeholders, 2: the most characters. */
		$help = sprintf( __( 'Placeholders: %1$s. Use {{ and }} for a brace. At most %2$d characters.', 'magnero-seo' ), $tokens, Limits::FEED_TEMPLATE_CHARS );

		$this->row_check( 'feed', 'content', __( 'Add the text to the entries of the feeds', 'magnero-seo' ), '1' === ( $this->typed( 'feed', 'content' ) ?? ( true === ( $group['content'] ?? false ) ? '1' : '0' ) ), '' );
		$this->row_text( 'feed', 'before', __( 'Text before the content', 'magnero-seo' ), $this->typed( 'feed', 'before' ) ?? (string) ( $group['before'] ?? '' ), $help, 'text', ' class="large-text" maxlength="' . (int) Limits::FEED_TEMPLATE_CHARS . '"', FeedTemplate::TOKENS );
		$this->row_text( 'feed', 'after', __( 'Text after the content', 'magnero-seo' ), $this->typed( 'feed', 'after' ) ?? (string) ( $group['after'] ?? '' ), $help, 'text', ' class="large-text" maxlength="' . (int) Limits::FEED_TEMPLATE_CHARS . '"', FeedTemplate::TOKENS );
		$this->row_select(
			'feed',
			'robots',
			__( 'Robots header of the feeds', 'magnero-seo' ),
			array(
				FeedTemplate::ROBOTS_INHERIT => __( 'Say nothing of its own', 'magnero-seo' ),
				FeedTemplate::ROBOTS_NOINDEX => __( 'Send X-Robots-Tag: noindex', 'magnero-seo' ),
			),
			$this->typed( 'feed', 'robots' ) ?? (string) ( $group['robots'] ?? FeedTemplate::ROBOTS_INHERIT ),
			''
		);
	}

	/**
	 * The links in the content of the pages: links to other sites in a new tab, nofollow on links to other sites, the paths that mark a sponsored link and the sites that are left as they are. Printed
	 * only when the stored settings have this group; the service judges every value.
	 *
	 * @param array<string, mixed> $group    The "links" group.
	 * @param string               $revision The revision the form is built from.
	 */
	private function form_links( array $group, string $revision ): void {
		$this->open( 'links', $revision, __( 'Links in the content', 'magnero-seo' ), __( 'Off by default, each part on its own. Applied while a page is built; nothing is saved to a post.', 'magnero-seo' ) );
		$this->row_check( 'links', 'external_new_tab', __( 'Open external links in a new tab', 'magnero-seo' ), '1' === ( $this->typed( 'links', 'external_new_tab' ) ?? ( true === ( $group['external_new_tab'] ?? false ) ? '1' : '0' ) ), __( 'Only a link without a target of its own; the author\'s choice is kept.', 'magnero-seo' ) );
		$this->row_check( 'links', 'external_nofollow', __( 'Automatic nofollow', 'magnero-seo' ), '1' === ( $this->typed( 'links', 'external_nofollow' ) ?? ( true === ( $group['external_nofollow'] ?? false ) ? '1' : '0' ) ), __( 'Adds nofollow to links to other sites; an author\'s rel is kept.', 'magnero-seo' ) );
		/* translators: %d: the most lines. */
		$prefixes = sprintf( __( 'A link whose path lies under one of them is marked sponsored. Whole path segments match: /go covers /go and /go/x, never /gone. At most %d lines, from the site root.', 'magnero-seo' ), Limits::LINK_PREFIXES );
		/* translators: %d: the most lines. */
		$hosts = sprintf( __( 'These domains and their subdomains get no automatic change at all: no nofollow, no new tab, no sponsored. www.example.com and example.com are different, so add each you use. At most %d lines.', 'magnero-seo' ), Limits::LINK_HOSTS );

		$this->row_area( 'links', 'sponsored_prefixes', __( 'Sponsored link prefixes', 'magnero-seo' ), $this->typed( 'links', 'sponsored_prefixes' ) ?? implode( "\n", array_map( 'strval', (array) ( $group['sponsored_prefixes'] ?? array() ) ) ), __( 'One path per line, for example /go/.', 'magnero-seo' ), $prefixes );
		$this->row_area( 'links', 'excluded_hosts', __( 'Excluded domains', 'magnero-seo' ), $this->typed( 'links', 'excluded_hosts' ) ?? implode( "\n", array_map( 'strval', (array) ( $group['excluded_hosts'] ?? array() ) ) ), __( 'One domain per line, for example example.com.', 'magnero-seo' ), $hosts );
		$this->close();
	}

	/**
	 * Opens a form: its card, its title and text, its nonce and the revision it was built from.
	 *
	 * @param string $group    The form.
	 * @param string $revision The revision the form is built from.
	 * @param string $title    The title of the card.
	 * @param string $intro    What the choice does and does not do.
	 * @param string $tab      The name of its tab when the card is one panel of a group of tabs; empty for a card that is not.
	 */
	private function open( string $group, string $revision, string $title, string $intro, string $tab = '' ): void {
		// In a section of the general settings a card is not a tab: that screen has its own navigation.
		$tab   = '' === $this->section ? $tab : '';
		$intro = '' === $this->section ? $intro : $this->general_intro( $group, $intro );

		echo '<div class="magneroseo-card" id="magneroseo-technical-' . esc_attr( $group ) . '"' . ( '' === $tab ? '' : ' data-magneroseo-tabpanel data-label="' . esc_attr( $tab ) . '"' ) . '><h3>' . esc_html( $title );
		Ui::tip( $intro, $title, 'magneroseo-technical-' . $group . '-about' );
		echo '</h3>';

		$this->open_form( $group, $revision );
	}

	/**
	 * The short text of a card in a section of the general settings (the full text stays on the screen of the module).
	 *
	 * @param string $group The form.
	 * @param string $full  The text of the screen of the module.
	 */
	private function general_intro( string $group, string $full ): string {
		return match ( $group ) {
			'module' => __( 'Off by default. While it is off, none of the choices below changes a page.', 'magnero-seo' ),
			'attachments' => __( 'Off by default. A redirect goes only to the public page the file belongs to; where there is none, the second choice applies.', 'magnero-seo' ),
			'media' => __( 'Off by default. Fills a missing alt text or title while the page is built; nothing is saved, and an alt text you wrote or left empty is kept.', 'magnero-seo' ),
			'feed' => __( 'Off by default. Adds plain text before and after each entry of your RSS and Atom feeds, for published posts without a password.', 'magnero-seo' ),
			'verification' => __( 'Each code is written as a meta tag on the home page only. This publishes the code you paste; it does not verify anything.', 'magnero-seo' ),
			default => $full,
		};
	}

	/**
	 * Opens the form of a group: its fields (the action, the group, the revision and the nonce of that group) and the table of its rows.
	 *
	 * @param string $group    The form.
	 * @param string $revision The revision the form is built from.
	 */
	private function open_form( string $group, string $revision ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
		echo '<input type="hidden" name="magneroseo_group" value="' . esc_attr( $group ) . '" />';
		echo '<input type="hidden" name="magneroseo_revision" value="' . esc_attr( $revision ) . '" />';
		echo wp_kses( AdminNavigation::return_field( $this->section ), Kses::admin() );

		wp_nonce_field( self::ACTION . '_' . $group, '_wpnonce_' . $group );

		echo '<table class="form-table" role="presentation"><tbody>';
	}

	/**
	 * Closes a form with its button.
	 */
	private function close(): void {
		$this->close_form();

		echo '</div>';
	}

	/**
	 * Closes the table of a form, with its button, and the form.
	 */
	private function close_form(): void {
		echo '</tbody></table><p><button type="submit" class="button button-primary">' . esc_html__( 'Save', 'magnero-seo' ) . '</button></p></form>';
	}

	/**
	 * One row with a switch.
	 *
	 * @param string $group   The form.
	 * @param string $field   The field.
	 * @param string $label   The label.
	 * @param bool   $checked Whether it is on.
	 * @param string $help    The help text.
	 */
	private function row_check( string $group, string $field, string $label, bool $checked, string $help ): void {
		$id = 'magneroseo-technical-' . $group . '-' . $field;

		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td><input type="hidden" name="' . esc_attr( self::FIELD . '[' . $field . ']' ) . '" value="0" /><label class="magneroseo-toggle-label" for="' . esc_attr( $id ) . '"><input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( self::FIELD . '[' . $field . ']' ) . '" value="1"' . checked( $checked, true, false ) . ' /> <span class="magneroseo-switch-on">' . esc_html__( 'On', 'magnero-seo' ) . '</span><span class="magneroseo-switch-off">' . esc_html__( 'Off', 'magnero-seo' ) . '</span></label>' . ( '' === $help ? '' : '<p class="description">' . esc_html( $help ) . '</p>' ) . '</td></tr>';
	}

	/**
	 * One row with a short text.
	 *
	 * @param string   $group  The form.
	 * @param string   $field  The field.
	 * @param string   $label  The label.
	 * @param string   $value  The value.
	 * @param string   $help   The help text.
	 * @param string   $type   The input type.
	 * @param string   $extras Fixed attributes of the input (never from a user).
	 * @param string[] $tokens The placeholder names of a template field, for the bar that puts one into it; none for another field.
	 */
	private function row_text( string $group, string $field, string $label, string $value, string $help, string $type = 'text', string $extras = '', array $tokens = array() ): void {
		$id = 'magneroseo-technical-' . $group . '-' . $field;

		echo wp_kses( '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td><input type="' . esc_attr( $type ) . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( self::FIELD . '[' . $field . ']' ) . '" value="' . esc_attr( $value ) . '"' . $extras . ' />', Kses::admin() );

		if ( array() !== $tokens ) {
			Ui::token_bar( $id, $tokens );
		}

		echo ( '' === $help ? '' : '<p class="description">' . esc_html( $help ) . '</p>' ) . '</td></tr>';
	}

	/**
	 * One row with a text area of one entry a line.
	 *
	 * @param string $group The form.
	 * @param string $field The field.
	 * @param string $label The label.
	 * @param string $value The lines.
	 * @param string $help  The short help text.
	 * @param string $more  The rules and limits, in a disclosure under the field; none when empty.
	 */
	private function row_area( string $group, string $field, string $label, string $value, string $help, string $more = '' ): void {
		$id = 'magneroseo-technical-' . $group . '-' . $field;

		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td><textarea id="' . esc_attr( $id ) . '" name="' . esc_attr( self::FIELD . '[' . $field . ']' ) . '" rows="4" class="large-text code" spellcheck="false">' . esc_textarea( $value ) . '</textarea>' . ( '' === $help ? '' : '<p class="description">' . esc_html( $help ) . '</p>' ) . ( '' === $more ? '' : '<details class="magneroseo-details"><summary>' . esc_html__( 'Rules', 'magnero-seo' ) . '</summary><p class="description">' . esc_html( $more ) . '</p></details>' ) . '</td></tr>';
	}

	/**
	 * One row with a list of words.
	 *
	 * @param string                    $group    The form.
	 * @param string                    $field    The field.
	 * @param string                    $label    The label.
	 * @param array<int|string, string> $options  The words and what they say.
	 * @param string                    $selected The word that is chosen.
	 * @param string                    $help     The help text.
	 */
	private function row_select( string $group, string $field, string $label, array $options, string $selected, string $help ): void {
		$id   = 'magneroseo-technical-' . $group . '-' . $field;
		$list = '';

		foreach ( $options as $value => $text ) {
			$list .= '<option value="' . esc_attr( (string) $value ) . '"' . selected( $selected, (string) $value, false ) . '>' . esc_html( $text ) . '</option>';
		}

		echo wp_kses( '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td><select id="' . esc_attr( $id ) . '" name="' . esc_attr( self::FIELD . '[' . $field . ']' ) . '">' . $list . '</select>' . ( '' === $help ? '' : '<p class="description">' . esc_html( $help ) . '</p>' ) . '</td></tr>', Kses::admin() );
	}
}
