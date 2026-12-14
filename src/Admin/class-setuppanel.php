<?php
/**
 * The setup guide screen: three steps, a review, and the progress that makes it resumable.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use Closure;
use MagneroSEO\Admin\Setup\GoogleStep;
use MagneroSEO\Admin\Setup\WizardFlow;
use MagneroSEO\Admin\Setup\WizardPage;
use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\Connections\Service;
use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Domain\Settings;
use MagneroSEO\Domain\Setup\GoogleReadiness;
use MagneroSEO\Domain\Setup\Progress;
use MagneroSEO\Domain\Setup\Steps;
use MagneroSEO\Domain\TemplateEngine;
use MagneroSEO\Infrastructure\WordPress\Access\Gate;
use MagneroSEO\Infrastructure\WordPress\PluginInspector;
use MagneroSEO\Infrastructure\WordPress\Setup\Guide;
use MagneroSEO\Infrastructure\WordPress\Setup\ProgressStore;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;

/**
 * The setup guide over Guide: the site identity, the look of titles and descriptions, the choice of modules, then a review that applies the answers as one
 * batch. run() reads one posted form and words the result.
 *
 * - Only a person who holds the permission of the site settings (the gate; an administrator today) sees the guide or changes anything with it. Every change is a
 *   POST to admin-post.php (action "magneroseo_setup"): the permission, POST only (a GET with a nonce is refused), the nonce, then only the fields of the step,
 *   as text. The answer is a settings message and a redirect back; opening the screen, or a step of it, changes no setting and no progress. The one thing a
 *   page view does write is the dropping of the answers kept after a refused form: they are shown once, on the step the refusal came from, and deleted as they are read (see recall()).
 * - Answering a step changes no setting: the answers wait in the draft until the review. Skipping says so, and a skipped step is never shown as done. The
 *   review lists what would change, and applying needs the fingerprint of the settings that were compared: if they changed meanwhile, nothing is written and the
 *   review is shown again with the answers kept.
 * - The guide never changes what is kept out of search results, never the sitemap details, redirect hosts or data retention, and never switches another SEO
 *   plugin on or off. It does not connect any account.
 * - Before the guide is finished, a preflight card offers to fill the identity settings that are still empty with the title of the site and the logo of the theme
 *   (Guide::fill_defaults()): one posted form ("defaults"), bound to the fingerprint the page showed; a setting that holds a value is never written over.
 * - Search Console and Google Analytics are shown as a status only (GoogleReadiness over the snapshot of the connection management, read locally): setup needed,
 *   consent needed, connect again or connected. Where only the consent is missing, a plain link opens the drawer of the service on the Connections screen, whose
 *   own posted Connect button starts the consent; this screen starts no consent, sends nothing and never says "connected" for a state it could not read.
 * - Nothing is locked: no SEO step waits for a license, a plan or a connection. When a PlatformConnectionPanel is given, an optional Magnero service step (AccountStep) offers the connection of the
 *   site to the online service (Google through the panel, rank tracking, AdSense); its operations are posted forms of their own (platform:connect, check, renew, disconnect, reset), and the guide, its
 *   steps and its review work the same whatever the connection is.
 * - The progress is read only on this screen (it is a page that reads its own data: the script opens it by a full page load).
 * - Layout (the original design): the stepper above one card for the step, whose head carries the state of the step, whose rows are form rows and whose actions are Back (a plain link to the
 *   earlier step), Save and Skip. The original has five steps; the real guide has three answered steps and the review, and "ready" is the finished state of the review. The original's site type,
 *   short description and content-type choices have no setting behind them in this guide, so none is drawn.
 * - The full screen wizard (serve_wizard(), from the load hook of the setup page): the same forms, the same handler and the same rules, one focused step at a
 *   time in a document of its own (WizardPage) without the admin menu, the admin bar or the screens of the plugin. Its order is WizardFlow: the
 *   three steps, the optional Magnero service step, the optional Google page (with a GoogleStep: the consent, the property and a first report through the services of the Connections screen, each
 *   by its own posted form; without one, a status and links only; it keeps no answer of the guide either way), then the review and the finished page. Opening
 *   any step writes nothing; resuming shows the first open step. A finished guide may hide its menu entry (menu_hidden()), never its address or its permission.
 *
 * @phpstan-type Snapshot array{status: string, state: string, blocked: string|null, revision: int, progress: Progress, settings: array<string, mixed>, settings_blocked: string|null, fingerprint: string, changes: list<array{field: string, step: string, from: mixed, to: mixed}>, defaults: array<string, mixed>}
 */
final class SetupPanel {

	/**
	 * The admin-post action, which is also the action of the nonce.
	 */
	public const ACTION = 'magneroseo_setup';

	/**
	 * The most bytes of one posted field kept for the form that is shown again after a refusal.
	 */
	private const REMEMBER_BYTES = 9000;

	/**
	 * The screens and their page slugs.
	 *
	 * @var AdminNavigation
	 */
	private AdminNavigation $navigation;

	/**
	 * Creates the panel.
	 *
	 * @param Guide                        $guide       The service of the guide.
	 * @param PluginInspector              $inspector   Detector of other SEO plugins, only to show them.
	 * @param Gate                         $gate        The gate of the role policy.
	 * @param Closure|null                 $google      Gives the snapshot of the connection management (ConnectionManagement::snapshot(): no secret in it, null without the permission); null when the site has none, and the Google status then says it cannot be read.
	 * @param ProgressStore|null           $progress    The store of the progress, read by menu_hidden() only (from the option cache); the one of this site when null.
	 * @param GoogleStep|null              $google_step The Google step of the wizard (connect, choose the property, read a first report); null keeps the status-only Google page.
	 * @param PlatformConnectionPanel|null $platform    The account connection of the optional Magnero service step (connect, check, renew, disconnect, reset); null leaves the guide without that step.
	 */
	public function __construct( private readonly Guide $guide, private readonly PluginInspector $inspector, private readonly Gate $gate, private readonly ?Closure $google = null, private readonly ?ProgressStore $progress = null, private readonly ?GoogleStep $google_step = null, private readonly ?PlatformConnectionPanel $platform = null ) {
		$this->navigation = new AdminNavigation();
	}

	/**
	 * Hooks the form target, and the one of the Google step when there is one.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );

		$this->google_step?->register();
	}

	// ---------------------------------------------------------------- the form target

	/**
	 * The form target: one change, then back to the screen with a message. The one exception is "platform:connect": when it started a pairing (or one already waits), the browser goes straight to the
	 * approval page of the portal in the same request (see portal_after()), and the return from the portal completes the connection (see finish_platform_return()).
	 */
	public function handle(): void {
		if ( ! $this->gate->allows( Permission::SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to use the setup guide.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		// A nonce in the address of a GET must never be enough: only a posted form changes anything.
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			wp_die( esc_html__( 'The setup guide is changed with its own forms only.', 'magnero-seo' ), '', array( 'response' => 405 ) );
		}

		check_admin_referer( self::ACTION );

		$posted    = map_deep( wp_unslash( $_POST ), 'sanitize_text_field' );
		$outcome   = $this->run( $posted );
		$operation = is_array( $posted ) && isset( $posted['magneroseo_op'] ) && is_string( $posted['magneroseo_op'] ) ? $posted['magneroseo_op'] : '';

		// "Connect your account" is one click: a started (or already waiting) pairing sends the browser straight to the approval page of the portal, which sends the person back here (see
		// finish_platform_return()). No message is left for that trip. Whenever the browser cannot be sent, the code below shows the sentence of the answer on the same screen as before.
		$portal = $this->portal_after( $operation, $outcome );

		if ( null !== $portal && null !== $this->platform && $this->platform->send_to_portal( $portal ) ) {
			exit;
		}

		add_settings_error( SettingsRepository::OPTION, 'magneroseo_setup_' . $outcome['code'], $outcome['message'], $outcome['ok'] ? 'success' : 'error' );
		set_transient( 'settings_errors', get_settings_errors(), 30 );

		$args = array( 'settings-updated' => 'true' );

		if ( null !== $outcome['remember'] ) {
			set_transient( OwnedData::FORM_TRANSIENT_PREFIX . get_current_user_id(), $outcome['remember'], 120 );

			$args['magneroseo_retry'] = '1';
		}

		// The wizard's order decides where the browser lands (the module step goes on to the Google page); the earlier screen reads an address it does not know as its own open step.
		// An account operation always lands on the Magnero service step (the code and the state are there).
		$landing = WizardFlow::landing( $operation, $outcome['ok'], $outcome['step'], null !== $this->platform );

		wp_safe_redirect( add_query_arg( $args, $this->screen_url( $landing ) ) );
		exit;
	}

	/**
	 * The portal approval page the browser goes to after a posted operation, or null when it stays on the screen: only "platform:connect" with an answer that started a pairing (or found one that
	 * waits) has one, and it is the address the account card opens, made for the Magnero service step this form is printed on (see PlatformConnectionPanel::connect_redirect()).
	 *
	 * @param string                                                                                            $operation The posted operation.
	 * @param array{ok: bool, code: string, message: string, step: string, remember: array<string, mixed>|null} $outcome   What run() answered.
	 */
	public function portal_after( string $operation, array $outcome ): ?string {
		if ( 'platform:connect' !== $operation || null === $this->platform ) {
			return null;
		}

		return $this->platform->connect_redirect( $outcome['code'], $this->screen_url( WizardFlow::ACCOUNT ) );
	}

	/**
	 * Does what the posted form asks and says what happened. The posted array is whatever the browser sent; only the fields below are read.
	 *
	 * @param array<array-key, mixed> $post The posted fields, without the slashes WordPress added.
	 * @return array{ok: bool, code: string, message: string, step: string, remember: array<string, mixed>|null}
	 */
	public function run( array $post ): array {
		$operation = isset( $post['magneroseo_op'] ) && is_string( $post['magneroseo_op'] ) ? $post['magneroseo_op'] : '';
		$form      = is_array( $post['magneroseo_setup'] ?? null ) ? $post['magneroseo_setup'] : array();
		$revision  = RolesPanel::posted_number( $form['revision'] ?? null );
		$step      = Steps::IDENTITY;

		// The account connection is its own record and has no revision of the guide: its operations are posted forms of this handler (nonce, POST and the settings permission are checked in front of it; the service asks again).
		if ( null !== $this->platform && 1 === preg_match( '/^platform:(connect|check|renew|disconnect|reset)$/D', $operation, $found ) ) {
			$answer = $this->platform->run( $found[1] );

			return self::result( $answer['ok'], $answer['code'], $answer['message'], Steps::IDENTITY );
		}

		if ( null === $revision ) {
			return self::result( false, 'invalid_input', __( 'Nothing was changed: the form is not valid.', 'magnero-seo' ), Steps::REVIEW );
		}

		if ( 1 === preg_match( '/^(save|skip):(identity|appearance|modules)$/D', $operation, $found ) ) {
			$step = $found[2];

			return 'save' === $found[1] ? $this->run_save( $step, $form, $revision ) : $this->run_skip( $step, $revision );
		}

		if ( 'apply' === $operation ) {
			return $this->run_apply( $form, $revision );
		}

		if ( 'defaults' === $operation ) {
			return $this->run_defaults( $form, $revision );
		}

		if ( 'restart' === $operation ) {
			$answer = $this->guide->restart( $revision );

			return Guide::OK === $answer['status']
				? self::result( true, 'restarted', __( 'The guide was restarted. Your settings and SEO data were not touched.', 'magnero-seo' ), Steps::IDENTITY )
				: self::failure( $answer, Steps::IDENTITY );
		}

		return self::result( false, 'unknown', __( 'Nothing was changed: the form did not say what to do.', 'magnero-seo' ), $step );
	}

	/**
	 * Saves the answers of one step.
	 *
	 * @param string                  $step     The step id.
	 * @param array<array-key, mixed> $form     The posted form.
	 * @param int                     $revision The revision the form was printed from.
	 * @return array{ok: bool, code: string, message: string, step: string, remember: array<string, mixed>|null}
	 */
	private function run_save( string $step, array $form, int $revision ): array {
		$fields = array();

		foreach ( is_array( $form['fields'] ?? null ) ? $form['fields'] : array() as $key => $value ) {
			if ( is_string( $key ) && is_string( $value ) ) {
				$fields[ $key ] = $value;
			} elseif ( is_string( $key ) ) {
				return self::result( false, 'invalid_input', __( 'Nothing was changed: an answer was not text.', 'magnero-seo' ), $step );
			}
		}

		$answer = $this->guide->save_step( $step, $fields, $revision );

		if ( Guide::OK === $answer['status'] ) {
			return self::result( true, 'saved', __( 'The answers of this step were saved. They are not applied yet: you review them before anything is changed.', 'magnero-seo' ), self::next_after( $step ) );
		}

		$outcome = self::failure( $answer, $step );

		if ( Guide::INVALID === $answer['status'] ) {
			$outcome['remember'] = array(
				'step'   => $step,
				'fields' => array_map( static fn ( string $value ): string => function_exists( 'mb_strcut' ) ? mb_strcut( $value, 0, self::REMEMBER_BYTES, 'UTF-8' ) : substr( $value, 0, self::REMEMBER_BYTES ), $fields ),
			);
		}

		return $outcome;
	}

	/**
	 * Skips one step.
	 *
	 * @param string $step     The step id.
	 * @param int    $revision The revision the form was printed from.
	 * @return array{ok: bool, code: string, message: string, step: string, remember: array<string, mixed>|null}
	 */
	private function run_skip( string $step, int $revision ): array {
		$answer = $this->guide->skip_step( $step, $revision );

		return Guide::OK === $answer['status']
			? self::result( true, 'skipped', __( 'The step was skipped. Nothing of it will be applied.', 'magnero-seo' ), self::next_after( $step ) )
			: self::failure( $answer, $step );
	}

	/**
	 * Applies the reviewed answers.
	 *
	 * @param array<array-key, mixed> $form     The posted form.
	 * @param int                     $revision The revision the review was printed from.
	 * @return array{ok: bool, code: string, message: string, step: string, remember: array<string, mixed>|null}
	 */
	private function run_apply( array $form, int $revision ): array {
		$fingerprint = isset( $form['fingerprint'] ) && is_string( $form['fingerprint'] ) && 1 === preg_match( '/^[0-9a-f]{32}$/D', $form['fingerprint'] ) ? $form['fingerprint'] : '';
		$answer      = $this->guide->apply( $revision, $fingerprint );

		if ( Guide::OK !== $answer['status'] ) {
			return self::failure( $answer, Steps::REVIEW );
		}

		$count = count( $answer['fields'] );

		return self::result(
			true,
			'applied',
			0 === $count
				? __( 'The guide is finished. No setting needed a change.', 'magnero-seo' )
				: sprintf(
					/* translators: %d: number of settings that were changed */
					_n( 'The reviewed answers were applied: %d setting was changed. The guide is finished.', 'The reviewed answers were applied: %d settings were changed. The guide is finished.', $count, 'magnero-seo' ),
					$count
				),
			Steps::REVIEW
		);
	}

	/**
	 * Fills the settings that are still empty (the preflight), bound to the fingerprint of the settings the page showed.
	 *
	 * @param array<array-key, mixed> $form     The posted form.
	 * @param int                     $revision The revision the form was printed from.
	 * @return array{ok: bool, code: string, message: string, step: string, remember: array<string, mixed>|null}
	 */
	private function run_defaults( array $form, int $revision ): array {
		$fingerprint = isset( $form['fingerprint'] ) && is_string( $form['fingerprint'] ) && 1 === preg_match( '/^[0-9a-f]{32}$/D', $form['fingerprint'] ) ? $form['fingerprint'] : '';
		$answer      = $this->guide->fill_defaults( $revision, $fingerprint );

		if ( Guide::SETTINGS_CHANGED === $answer['status'] ) {
			return self::result( false, Guide::SETTINGS_CHANGED, __( 'The settings were changed after this page was opened. Nothing was filled in. Check the suggested values again.', 'magnero-seo' ), Steps::IDENTITY );
		}

		if ( Guide::OK !== $answer['status'] ) {
			return self::failure( $answer, Steps::IDENTITY );
		}

		$count = count( $answer['fields'] );

		return self::result(
			true,
			'defaults',
			0 === $count
				? __( 'Nothing was missing: no setting was changed.', 'magnero-seo' )
				: sprintf(
					/* translators: %d: number of empty settings that were filled in */
					_n( '%d empty setting was filled in. No setting that already had a value was changed.', '%d empty settings were filled in. No setting that already had a value was changed.', $count, 'magnero-seo' ),
					$count
				),
			Steps::IDENTITY
		);
	}

	/**
	 * The step that follows an answered or skipped one: the next data step, then the review.
	 *
	 * @param string $step The step id.
	 */
	private static function next_after( string $step ): string {
		$order = Steps::all();
		$at    = array_search( $step, $order, true );

		return false === $at ? Steps::REVIEW : ( $order[ $at + 1 ] ?? Steps::REVIEW );
	}

	/**
	 * The step before a step in the order of the guide, null for the first: where the Back link of the original design goes. It is only the address of a screen.
	 *
	 * @param string $step The step id.
	 */
	private static function previous_step( string $step ): ?string {
		$order = Steps::all();
		$at    = array_search( $step, $order, true );

		return false === $at || 0 === $at ? null : $order[ $at - 1 ];
	}

	/**
	 * The outcome of an answer of the service that did not work.
	 *
	 * @param array<string, mixed> $answer The answer of the service.
	 * @param string               $step   The step the browser returns to.
	 * @return array{ok: bool, code: string, message: string, step: string, remember: array<string, mixed>|null}
	 */
	private static function failure( array $answer, string $step ): array {
		$status = (string) ( $answer['status'] ?? '' );
		$issues = is_array( $answer['issues'] ?? null ) ? $answer['issues'] : array();
		$names  = array_map( static fn ( string $id ): string => self::step_label( $id ), is_array( $answer['pending'] ?? null ) ? array_values( array_filter( $answer['pending'], 'is_string' ) ) : array() );

		$message = match ( $status ) {
			Guide::FORBIDDEN => __( 'You are not allowed to use the setup guide. Nothing was changed.', 'magnero-seo' ),
			Guide::BLOCKED => __( 'The stored progress of the guide was written by a newer version of the plugin, or is damaged, so it was left unchanged and the guide cannot continue until that is resolved. Nothing was changed.', 'magnero-seo' ),
			Guide::STALE => __( 'The guide was changed in another tab after this page was opened. Nothing was saved. The page now shows the saved progress.', 'magnero-seo' ),
			Guide::FINISHED => __( 'The guide is finished. Restart it to change an answer. Nothing was changed.', 'magnero-seo' ),
			Guide::INCOMPLETE => sprintf(
				/* translators: %s: the names of the steps that are not answered or skipped yet */
				__( 'Answer or skip every step before you apply. Still open: %s. Nothing was changed.', 'magnero-seo' ),
				implode( ', ', $names )
			),
			Guide::SETTINGS_CHANGED => __( 'The settings were changed after this review was opened (in another tab, by another administrator or through the REST API). Nothing was applied and your answers are kept. Check the review again.', 'magnero-seo' ),
			Guide::SETTINGS_BLOCKED => __( 'The stored settings were written by a newer version of the plugin, or are damaged, so they cannot be changed. Nothing was applied.', 'magnero-seo' ),
			Guide::UNRECORDED => __( 'The settings were applied, but the guide could not record that. Reload this page: applying again changes nothing.', 'magnero-seo' ),
			Guide::INVALID => self::refusal( $issues ),
			default => __( 'The change could not be saved. Nothing was changed. Try again in a moment.', 'magnero-seo' ),
		};

		return self::result( false, '' === $status ? 'failed' : $status, $message, $step );
	}

	/**
	 * The sentence of a refused step: the fixed words of the schema, which never carry the rejected value.
	 *
	 * @param array<int|string, mixed> $issues The issues.
	 */
	private static function refusal( array $issues ): string {
		$texts = array();

		foreach ( $issues as $issue ) {
			if ( is_object( $issue ) && isset( $issue->message ) && is_string( $issue->message ) ) {
				$texts[] = $issue->message;
			}
		}

		return __( 'The answers were not saved.', 'magnero-seo' ) . ' ' . implode( ' ', $texts ) . ' ' . __( 'Nothing was changed.', 'magnero-seo' );
	}

	/**
	 * Builds an outcome.
	 *
	 * @param bool   $ok      Whether the change worked.
	 * @param string $code    A short code of the outcome.
	 * @param string $message The sentence for the administrator.
	 * @param string $step    The step the browser returns to.
	 * @return array{ok: bool, code: string, message: string, step: string, remember: array<string, mixed>|null}
	 */
	private static function result( bool $ok, string $code, string $message, string $step ): array {
		return array(
			'ok'       => $ok,
			'code'     => $code,
			'message'  => $message,
			'step'     => $step,
			'remember' => null,
		);
	}

	// ---------------------------------------------------------------- the page

	/**
	 * The address of the screen, at one step; at the step the guide is at when none is given.
	 *
	 * @param string|null $step The step id.
	 */
	public function screen_url( ?string $step = null ): string {
		$args = array( 'page' => $this->navigation->slug( 'setup' ) );

		if ( null !== $step && WizardFlow::is_step( $step, null !== $this->platform ) ) {
			$args['magneroseo_step'] = $step;
		}

		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Whether the menu entry of the guide may be hidden: only once the guide is finished (read from the option cache, nothing is written). It says nothing
	 * about the address or the permission: a finished guide is still opened by its address, the plugin row link and the restart.
	 */
	public function menu_hidden(): bool {
		return ( $this->progress ?? new ProgressStore() )->get()->is_finished();
	}

	// ---------------------------------------------------------------- the full screen wizard

	/**
	 * Serves the setup page as the full screen wizard and ends the request; meant for the load hook of the setup page (after admin_init and the access
	 * check of the admin menu, before any admin markup is printed). Only a page view (GET or HEAD) of a person who may use the guide is served this way;
	 * anything else returns, and WordPress goes on as before. Opening the wizard changes no setting and no progress. The one exception is the return from the portal of the account
	 * connection (finish_platform_return()): a GET with the return flag, a valid nonce, the permission and a pending pairing runs the one "check" of the card and redirects to the screen without the arguments.
	 *
	 * @param AdminAssets $assets The assets of the plugin: only the files of the wizard are enqueued and printed.
	 */
	public function serve_wizard( AdminAssets $assets ): void {
		if ( ! $this->gate->allows( Permission::SETTINGS ) ) {
			return;
		}

		$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';

		if ( 'GET' !== $method && 'HEAD' !== $method ) {
			return;
		}

		// The person comes back from the portal after approving this site: the one "check" of the account card runs here, before any output, and the browser is sent to the same screen without
		// the arguments of the return, so that a reload does not run it again. Only a GET does this (never a HEAD), and only with the nonce, the permission and a pending pairing (see PlatformConnectionPanel::complete_return()).
		if ( 'GET' === $method ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The nonce of the return is verified by PlatformConnectionPanel::complete_return(); the values are only compared, never printed.
			$query = wp_unslash( $_GET );
			$back  = is_array( $query ) ? $this->finish_platform_return( $query ) : null;

			if ( null !== $back ) {
				wp_safe_redirect( $back );
				exit;
			}
		}

		nocache_headers();
		$this->render_wizard( $assets );
		exit;
	}

	/**
	 * Handles the return from the portal: when the query is a valid return (flag, nonce, permission, pending pairing), runs the one "check" of the account card, leaves its sentence as a settings
	 * message the way a posted account operation does, and gives the address to go to without the arguments of the return.
	 *
	 * - The check says connected: the guide goes on to the step after the Magnero service step; nothing else is stored, and the sentence of the success is shown on that step.
	 * - A valid return that finds the site already connected (a reload, a second tab, a late return): the same step, with no check and no message.
	 * - Any other answer (not approved yet, a wait, an error): the Magnero service step at the card, with the sentence of the answer.
	 *
	 * Null when nothing was done.
	 *
	 * @param array<array-key, mixed> $query The query of the request, without the slashes WordPress added.
	 * @return string|null The address to redirect to.
	 */
	public function finish_platform_return( array $query ): ?string {
		if ( null === $this->platform || ! $this->gate->allows( Permission::SETTINGS ) ) {
			return null;
		}

		$outcome = $this->platform->complete_return( $query );
		$next    = WizardFlow::next( WizardFlow::ACCOUNT, true );

		if ( null === $outcome ) {
			return null !== $next && PlatformConnectionPanel::is_return( $query ) && $this->platform->connected() ? $this->screen_url( $next ) : null;
		}

		add_settings_error( SettingsRepository::OPTION, 'magneroseo_setup_' . $outcome['code'], $outcome['message'], $outcome['ok'] ? 'success' : 'error' );
		set_transient( 'settings_errors', get_settings_errors(), 30 );

		if ( null !== $next && $outcome['ok'] && 'platform_connected' === $outcome['code'] && $this->platform->connected() ) {
			return add_query_arg( array( 'settings-updated' => 'true' ), $this->screen_url( $next ) );
		}

		return add_query_arg( array( 'settings-updated' => 'true' ), $this->screen_url( WizardFlow::ACCOUNT ) ) . '#' . PlatformConnectionPanel::CARD_ID;
	}

	/**
	 * Prints the whole document of the wizard at the step the address asks for (or the first open one). Printing writes nothing but the dropping of the
	 * answers kept after a refused form, as on the earlier screen (see recall()).
	 *
	 * With $assets the files of the wizard are enqueued here, once the step is known: the media library of WordPress is asked for only on an identity
	 * step that takes answers (AdminAssets adds it only for a user who may upload files), so no other step and no other page loads it.
	 *
	 * @param AdminAssets|null $assets The assets of the plugin, or null when the caller enqueued them (or prints without them).
	 */
	public function render_wizard( ?AdminAssets $assets = null ): void {
		$snapshot = $this->guide->snapshot();
		$progress = $snapshot['progress'] ?? null;
		$exit     = $this->exit_link();

		$view = array(
			'title'      => __( 'Setup guide', 'magnero-seo' ),
			'step_title' => __( 'Setup guide', 'magnero-seo' ),
			'position'   => 1,
			'total'      => 1,
			'rail'       => array(),
			'exit_url'   => $exit[0],
			'exit_label' => $exit[1],
			'notices'    => self::wizard_notices(),
		);

		if ( Guide::OK !== $snapshot['status'] || ! $progress instanceof Progress ) {
			$assets?->enqueue_setup_wizard();
			WizardPage::document(
				$view,
				static function (): void {
					Ui::state( 'locked', __( 'You are not allowed to use the setup guide', 'magnero-seo' ), __( 'Ask an administrator for access, or open another screen.', 'magnero-seo' ) );
				}
			);

			return;
		}

		$has_account = null !== $this->platform;

		$asked = isset( $_GET['magneroseo_step'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['magneroseo_step'] ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only read to choose what to show and compared with a closed list; a change is never made from the address.
		$step  = WizardFlow::current( $asked, $has_account, $progress->pending(), $progress->is_finished() );

		$view['step_title'] = $this->wizard_label( $step );
		$view['position']   = WizardFlow::position( $step, $has_account );
		$view['total']      = count( WizardFlow::steps( $has_account ) );
		$view['rail']       = $this->wizard_rail( $step, $progress, $has_account );

		// The logo picker of render_step() is printed for the same step only: one that takes answers (neither blocked nor finished).
		$assets?->enqueue_setup_wizard( Steps::IDENTITY === $step && null === $snapshot['blocked'] && ! $progress->is_finished() );

		WizardPage::document(
			$view,
			function () use ( $step, $snapshot, $progress ): void {
				$this->wizard_body( $step, $snapshot, $progress );
			}
		);
	}

	/**
	 * Prints one step of the wizard.
	 *
	 * @param string                    $step     The step id (WizardFlow).
	 * @param array<string, mixed>      $snapshot What the service answered.
	 * @param Progress                  $progress The progress.
	 * @phpstan-param Snapshot $snapshot
	 */
	private function wizard_body( string $step, array $snapshot, Progress $progress ): void {
		if ( null !== $snapshot['blocked'] ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'The stored progress of the guide was written by a newer version of the plugin, or is damaged. It is left as it is and the guide cannot continue until that is resolved.', 'magnero-seo' ) . '</p></div>';
		}

		if ( WizardFlow::ACCOUNT === $step && null !== $this->platform ) {
			echo '<h1 class="screen-reader-text" id="' . esc_attr( WizardPage::TITLE_ID ) . '" tabindex="-1">' . esc_html( $this->wizard_label( $step ) ) . '</h1>';
			AccountStep::render( $this->platform, $this->screen_url( WizardFlow::ACCOUNT ), self::ACTION );

			echo '<p class="magneroseo-actions magneroseo-wizard-actions"><a class="button magneroseo-button-quiet" href="' . esc_url( (string) $this->back_url( $step, true ) ) . '">' . esc_html__( 'Back', 'magnero-seo' ) . '</a> ';
			$this->continue_link( $step );
			echo '</p>';

			return;
		}

		if ( WizardFlow::GOOGLE === $step ) {
			if ( null === $this->google_step ) {
				$this->render_google( true );
			} else {
				$this->google_step->render();
			}

			echo '<p class="magneroseo-actions magneroseo-wizard-actions"><a class="button magneroseo-button-quiet" href="' . esc_url( (string) $this->back_url( $step, true ) ) . '">' . esc_html__( 'Back', 'magnero-seo' ) . '</a> ';
			$this->continue_link( $step );
			echo '</p>';

			return;
		}

		if ( Steps::REVIEW === $step ) {
			$this->render_review( $snapshot, $progress, true );
			$this->render_restart( $snapshot, $progress );

			return;
		}

		if ( Steps::IDENTITY === $step && ! $progress->is_finished() && null === $snapshot['blocked'] && null === $snapshot['settings_blocked'] && array() !== $snapshot['defaults'] ) {
			$this->render_defaults( $snapshot );
		}

		$this->render_step( $step, $snapshot, $progress, true );
	}

	/**
	 * The rail of the wizard: each step with what is true of it and its address (no step is ever locked).
	 *
	 * @param string   $current     The step that is shown.
	 * @param Progress $progress    The progress.
	 * @param bool     $has_account Whether the guide has the optional Magnero service step.
	 * @return list<array{id: string, label: string, state: string, class: string, url: string|null, current: bool}>
	 */
	private function wizard_rail( string $current, Progress $progress, bool $has_account ): array {
		$rail = array();

		foreach ( WizardFlow::steps( $has_account ) as $step ) {
			[$word, $class] = match ( true ) {
				// The step stays optional and never holds the review; it shows as done once the site is connected.
				WizardFlow::ACCOUNT === $step => true === $this->platform?->connected() ? array( __( 'Done', 'magnero-seo' ), 'is-success' ) : array( __( 'Optional', 'magnero-seo' ), 'is-neutral' ),
				// The step stays optional and never holds the review; it shows as done once a verification code or the GA4 measurement ID is saved.
				WizardFlow::GOOGLE === $step => true === $this->google_step?->codes_saved() ? array( __( 'Done', 'magnero-seo' ), 'is-success' ) : array( __( 'Optional', 'magnero-seo' ), 'is-neutral' ),
				default => $this->step_state( $step, $progress ),
			};

			$rail[] = array(
				'id'      => $step,
				'label'   => $this->wizard_label( $step ),
				'state'   => $word,
				'class'   => $class,
				'url'     => $this->screen_url( $step ),
				'current' => $step === $current,
			);
		}

		return $rail;
	}

	/**
	 * The name of a step of the wizard.
	 *
	 * @param string $step The step id (WizardFlow).
	 */
	private function wizard_label( string $step ): string {
		return match ( $step ) {
			WizardFlow::ACCOUNT => __( 'Magnero service', 'magnero-seo' ),
			WizardFlow::GOOGLE => __( 'Connections', 'magnero-seo' ),
			default => self::step_label( $step ),
		};
	}

	/**
	 * Where the exit of the wizard leads: the overview of the plugin for a person who may open it, else the dashboard of WordPress.
	 *
	 * @return array{0: string, 1: string}
	 */
	private function exit_link(): array {
		$url = $this->gate->allows( Permission::REPORTS ) ? add_query_arg( 'page', $this->navigation->slug( 'dashboard' ), admin_url( 'admin.php' ) ) : admin_url();

		return array( $url, __( 'Exit to the dashboard', 'magnero-seo' ) );
	}

	/**
	 * The messages the form target left for this page (only those of the guide).
	 *
	 * @return list<array{ok: bool, message: string}>
	 */
	private static function wizard_notices(): array {
		$notices = array();

		foreach ( get_settings_errors( SettingsRepository::OPTION ) as $error ) {
			if ( is_array( $error ) && is_string( $error['code'] ?? null ) && str_starts_with( $error['code'], 'magneroseo_setup_' ) && is_string( $error['message'] ?? null ) ) {
				$notices[] = array(
					'ok'      => 'success' === ( $error['type'] ?? '' ),
					'message' => $error['message'],
				);
			}
		}

		return $notices;
	}

	/**
	 * Prints the content of the screen. Only the screen that is the page reads the progress; any other page of the document says where it is.
	 *
	 * @param bool $active Whether the setup screen is the page that was asked for.
	 */
	public function render( bool $active ): void {
		if ( ! $active ) {
			Ui::state( 'empty', __( 'The guide shows its progress when you open it', 'magnero-seo' ), __( 'Open the setup guide from the menu to see where you are.', 'magnero-seo' ), __( 'Open the setup guide', 'magnero-seo' ), $this->screen_url() );

			return;
		}

		$snapshot = $this->guide->snapshot();

		if ( Guide::OK !== $snapshot['status'] ) {
			Ui::state( 'locked', __( 'You are not allowed to use the setup guide', 'magnero-seo' ), __( 'Ask an administrator for access, or open another screen.', 'magnero-seo' ) );

			return;
		}

		$progress = $snapshot['progress'];

		if ( ! $progress instanceof Progress ) {
			return;
		}

		$current = $this->current_step( $progress );

		// The head of the original setup: what the guide is and what it never does (no card, no heading of its own: the title of the screen is the page's).
		echo '<p class="description">' . esc_html__( 'Three short steps, then a review. Nothing is changed until you review your answers and apply them together. You can leave at any time and come back: your answers and the progress are kept. Skipping a step is fine and is shown as skipped.', 'magnero-seo' ) . '</p>';
		echo '<p class="magneroseo-note">' . esc_html__( 'This guide never changes what is kept out of search results, the sitemap details, the redirect hosts or the data retention, and it never switches another SEO plugin on or off. Connecting to the Magnero service is optional and never holds a step.', 'magnero-seo' ) . '</p>';

		if ( null !== $snapshot['blocked'] ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'The stored progress of the guide was written by a newer version of the plugin, or is damaged. It is left as it is and the guide cannot continue until that is resolved.', 'magnero-seo' ) . '</p></div>';
		}

		if ( ! $progress->is_finished() && null === $snapshot['blocked'] && null === $snapshot['settings_blocked'] && array() !== $snapshot['defaults'] ) {
			$this->render_defaults( $snapshot );
		}

		$this->render_steps( $progress, $current );

		if ( Steps::REVIEW === $current ) {
			$this->render_review( $snapshot, $progress );
		} else {
			$this->render_step( $current, $snapshot, $progress );
		}

		// The optional connection to the Magnero service comes after the SEO steps and never holds them.
		if ( null !== $this->platform ) {
			AccountStep::render( $this->platform, $this->screen_url(), self::ACTION );
		}

		$this->render_google();
		$this->render_restart( $snapshot, $progress );
	}

	/**
	 * The preflight card: the empty settings the site can fill by itself, each with the value it would get, and one button. Printing it writes nothing.
	 *
	 * @param array<string, mixed> $snapshot The snapshot of the guide.
	 * @phpstan-param Snapshot $snapshot
	 */
	private function render_defaults( array $snapshot ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="magneroseo-card" id="magneroseo-setup-defaults">';
		echo '<header><h3>' . esc_html__( 'Fill in what is missing', 'magnero-seo' ) . '</h3></header>';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" /><input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::ACTION ) ) . '" />';
		echo '<input type="hidden" name="magneroseo_setup[revision]" value="' . esc_attr( (string) $snapshot['revision'] ) . '" /><input type="hidden" name="magneroseo_setup[fingerprint]" value="' . esc_attr( $snapshot['fingerprint'] ) . '" />';
		echo '<p>' . esc_html__( 'These settings are still empty. WordPress already knows a value for them, taken from this site only (its title and the logo of its theme). Only empty settings are filled; nothing that has a value is changed, and nothing is sent anywhere.', 'magnero-seo' ) . '</p><ul>';

		foreach ( $snapshot['defaults'] as $field => $value ) {
			echo '<li>' . esc_html( self::field_label( (string) $field ) ) . ': <strong>' . esc_html( self::show( (string) $field, $value ) ) . '</strong></li>';
		}

		echo '</ul><p class="magneroseo-actions"><button type="submit" class="button button-secondary" name="magneroseo_op" value="defaults">' . esc_html__( 'Fill in the empty settings', 'magnero-seo' ) . '</button></p></form>';
	}

	/**
	 * The status of Search Console and Google Analytics: words only, read from the connection management of this site. A link to the drawer of the service on the
	 * Connections screen is offered where only the consent is missing (the Connect button there is the one that starts it), and to the Connections screen where the
	 * client must be set up first. Nothing is started, stored or sent from here.
	 *
	 * @param bool $wizard Whether the card is the step of the full screen wizard (its heading is the heading of the page).
	 */
	private function render_google( bool $wizard = false ): void {
		$snapshot = null;

		if ( null !== $this->google && $this->gate->allows( Permission::CONNECTIONS ) ) {
			$read     = ( $this->google )();
			$snapshot = is_array( $read ) ? $read : null;
		}

		$screen = add_query_arg( 'page', $this->navigation->slug( 'connections' ), admin_url( 'admin.php' ) );

		echo wp_kses( '<div class="magneroseo-card" id="magneroseo-setup-google"><header>' . self::heading( __( 'Google Search Console and Analytics', 'magnero-seo' ), $wizard ) . '</header>', Kses::admin() );
		echo '<p class="description">' . esc_html__( 'Optional. The guide only shows where each connection stands. Connecting always happens on the Connections screen, with your own consent on Google.', 'magnero-seo' ) . '</p><ul>';

		foreach ( GoogleReadiness::of( $snapshot ) as $service => $status ) {
			[$word, $class, $text] = self::google_words( $status['state'], $status['property'] );

			echo '<li><strong>' . esc_html( ConnectionsPanel::service_label( $service ) ) . '</strong> <span class="magneroseo-badge ' . esc_attr( $class ) . '">' . esc_html( $word ) . '</span> ' . esc_html( $text );

			if ( null !== $snapshot && GoogleReadiness::can_consent( $status['state'] ) ) {
				echo ' <a class="button button-small" href="' . esc_url( $screen . '#magneroseo-connections-service-' . $service ) . '">' . esc_html( Service::SEARCH_CONSOLE === $service ? __( 'Connect Search Console', 'magnero-seo' ) : __( 'Connect Google Analytics', 'magnero-seo' ) ) . '</a>';
			} elseif ( null !== $snapshot && in_array( $status['state'], array( GoogleReadiness::SETUP, GoogleReadiness::OFF, GoogleReadiness::ATTENTION ), true ) ) {
				echo ' <a href="' . esc_url( $screen ) . '">' . esc_html__( 'Open the Connections screen', 'magnero-seo' ) . '</a>';
			}

			echo '</li>';
		}

		echo '</ul></div>';
	}

	/**
	 * The badge, its class and the sentence of one Google state.
	 *
	 * @param string $state    A state of GoogleReadiness.
	 * @param bool   $property Whether a connected service has a property chosen.
	 * @return array{0: string, 1: string, 2: string}
	 */
	private static function google_words( string $state, bool $property ): array {
		return match ( $state ) {
			GoogleReadiness::CONNECTED => array( __( 'Connected', 'magnero-seo' ), 'is-success', $property ? __( 'Reports are read from the chosen property.', 'magnero-seo' ) : __( 'Choose a property on the Connections screen to read reports.', 'magnero-seo' ) ),
			GoogleReadiness::CONSENT => array( __( 'Needs your consent', 'magnero-seo' ), 'is-warning', __( 'The Google client is ready. Connecting asks for your consent on Google.', 'magnero-seo' ) ),
			GoogleReadiness::RECONNECT => array( __( 'Connect again', 'magnero-seo' ), 'is-warning', __( 'Google asks for the consent again before reports can be read.', 'magnero-seo' ) ),
			GoogleReadiness::SETUP => array( __( 'Setup needed', 'magnero-seo' ), 'is-neutral', __( 'Add the Google OAuth client ID and secret on the Connections screen first.', 'magnero-seo' ) ),
			GoogleReadiness::OFF => array( __( 'Off', 'magnero-seo' ), 'is-neutral', __( 'The Google connections module is off. Nothing is sent to Google.', 'magnero-seo' ) ),
			GoogleReadiness::ATTENTION => array( __( 'Needs attention', 'magnero-seo' ), 'is-danger', __( 'The stored connection cannot be used as it is. See the Connections screen.', 'magnero-seo' ) ),
			default => array( __( 'Unknown', 'magnero-seo' ), 'is-neutral', __( 'The state of this connection cannot be read here. It is not counted as connected.', 'magnero-seo' ) ),
		};
	}

	/**
	 * The step the page shows: the one the address asks for, else the first that is still open, else the review.
	 *
	 * @param Progress $progress The progress.
	 */
	private function current_step( Progress $progress ): string {
		$asked = isset( $_GET['magneroseo_step'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['magneroseo_step'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only read to choose what to show and compared with a closed list; a change is never made from the address.

		if ( is_string( $asked ) && Steps::is_step( $asked ) ) {
			return $asked;
		}

		$pending = $progress->pending();

		return $progress->is_finished() || array() === $pending ? Steps::REVIEW : $pending[0];
	}

	/**
	 * Prints the list of steps with what is true of each.
	 *
	 * @param Progress $progress The progress.
	 * @param string   $current  The step that is open.
	 */
	private function render_steps( Progress $progress, string $current ): void {
		$questions = array_values( array_filter( Steps::all(), static fn ( string $step ): bool => Steps::REVIEW !== $step ) );
		$answered  = count( array_filter( $questions, static fn ( string $step ): bool => Progress::PENDING !== $progress->state_of( $step ) ) );

		// The stepper of the original design stands above the form without a heading of its own; the name of the list is kept for screen readers. The count and the bar are the real progress of the guide.
		echo '<div class="magneroseo-card"><h3 class="screen-reader-text">' . esc_html__( 'Steps', 'magnero-seo' ) . '</h3>';
		echo '<p class="magneroseo-small">' . esc_html(
			sprintf(
				/* translators: 1: number of steps that have an answer or were skipped, 2: number of steps */
				__( '%1$d of %2$d steps answered or skipped', 'magnero-seo' ),
				$answered,
				count( $questions )
			)
		) . '</p><progress max="' . esc_attr( (string) count( $questions ) ) . '" value="' . esc_attr( (string) $answered ) . '" aria-label="' . esc_attr__( 'Progress of the setup guide', 'magnero-seo' ) . '"></progress><ol class="magneroseo-steps">';

		foreach ( Steps::all() as $step ) {
			[$word, $class] = $this->step_state( $step, $progress );

			echo '<li' . ( $step === $current ? ' aria-current="step"' : '' ) . '><a class="magneroseo-link" href="' . esc_url( $this->screen_url( $step ) ) . '">' . esc_html( self::step_label( $step ) ) . '</a> <span class="magneroseo-badge ' . esc_attr( $class ) . '">' . esc_html( $word ) . '</span></li>';
		}

		echo '</ol></div>';
	}

	/**
	 * The words and the badge class of one step: what is true of it, never more.
	 *
	 * @param string   $step     The step id.
	 * @param Progress $progress The progress.
	 * @return array{0: string, 1: string}
	 */
	private function step_state( string $step, Progress $progress ): array {
		if ( Steps::REVIEW === $step ) {
			if ( $progress->is_finished() ) {
				return array( __( 'Finished', 'magnero-seo' ), 'is-success' );
			}

			return array() === $progress->pending() ? array( __( 'Ready to review', 'magnero-seo' ), 'is-warning' ) : array( __( 'Waiting for the steps above', 'magnero-seo' ), 'is-neutral' );
		}

		return match ( $progress->state_of( $step ) ) {
			Progress::SAVED => array( __( 'Answered, not applied yet', 'magnero-seo' ), 'is-warning' ),
			Progress::SKIPPED => array( __( 'Skipped', 'magnero-seo' ), 'is-neutral' ),
			Progress::APPLIED => array( __( 'Applied', 'magnero-seo' ), 'is-success' ),
			default => array( __( 'Not started', 'magnero-seo' ), 'is-neutral' ),
		};
	}

	/**
	 * Prints the form of one step.
	 *
	 * @param string               $step     The step id.
	 * @param array<string, mixed> $snapshot What the service answered.
	 * @param Progress             $progress The progress.
	 * @param bool                 $wizard   Whether the form is the step of the full screen wizard (its heading is the heading of the page, Back follows the wizard).
	 * @phpstan-param Snapshot $snapshot
	 */
	private function render_step( string $step, array $snapshot, Progress $progress, bool $wizard = false ): void {
		$blocked = null !== $snapshot['blocked'] || $progress->is_finished();
		$kept    = $this->recall( $step );

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="magneroseo-card" id="magneroseo-setup-form">';
		echo wp_kses( '<header>' . self::heading( self::step_label( $step ), $wizard ), Kses::admin() );
		[$word, $class] = $this->step_state( $step, $progress );
		echo '<span class="magneroseo-badge ' . esc_attr( $class ) . '">' . esc_html( $word ) . '</span></header>';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" /><input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::ACTION ) ) . '" />';
		echo '<input type="hidden" name="magneroseo_setup[revision]" value="' . esc_attr( (string) $snapshot['revision'] ) . '" />';

		if ( $progress->is_finished() ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'The guide is finished. Restart it below to change an answer.', 'magnero-seo' ) . '</p>';
		} elseif ( Progress::SKIPPED === $progress->state_of( $step ) ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'This step was skipped. Saving answers here replaces that; nothing of it is applied while it stays skipped.', 'magnero-seo' ) . '</p>';
		}

		echo '<p>' . esc_html( self::step_intro( $step ) ) . '</p><table class="form-table" role="presentation">';

		$value = fn ( string $key ): mixed => $this->value( $key, $snapshot, $kept );

		if ( Steps::IDENTITY === $step ) {
			$types = array(
				'none'         => __( 'Not stated', 'magnero-seo' ),
				'Organization' => __( 'Organization', 'magnero-seo' ),
				'Person'       => __( 'Person', 'magnero-seo' ),
			);

			$this->select_row( 'schema_site_type', __( 'Identity type', 'magnero-seo' ), (string) $value( 'schema_site_type' ), $types, $blocked );
			$this->text_row( 'schema_site_name', __( 'Public name', 'magnero-seo' ), (string) $value( 'schema_site_name' ), __( 'The name of the organization or person as visitors should know it, written out in full. Empty states no name, except that an Organization is then named after the site title.', 'magnero-seo' ), $blocked );

			// The wizard chooses the logo in the media library; the earlier screen keeps the field of the ID.
			if ( $wizard ) {
				$this->logo_row( (string) $value( 'schema_site_logo_id' ), $blocked );
			} else {
				$this->number_row( 'schema_site_logo_id', __( 'Logo image ID', 'magnero-seo' ), (string) $value( 'schema_site_logo_id' ), __( 'The Media Library ID of the logo image: open the image in the Media Library and read the number after post= in the address bar. Empty means no logo.', 'magnero-seo' ), $blocked );
			}
		} elseif ( Steps::APPEARANCE === $step ) {
			// The seven names and the variables of the ACF mappings that the settings register now (these templates are those of the whole site).
			$names = array_merge( TemplateEngine::TOKENS, Settings::from_stored( $snapshot['settings'] )->acf_tokens() );

			echo '<tr><td colspan="2"><p class="description">' . esc_html__( 'Templates may use these tokens:', 'magnero-seo' ) . ' ';

			foreach ( $names as $token ) {
				echo '<code>{' . esc_html( $token ) . '}</code> ';
			}

			echo '</p></td></tr>';

			$this->select_row( 'separator', __( 'Separator', 'magnero-seo' ), (string) $value( 'separator' ), array_combine( Settings::SEPARATORS, Settings::SEPARATORS ), $blocked );
			$this->text_row( 'title_template', __( 'Title template', 'magnero-seo' ), (string) $value( 'title_template' ), '', $blocked, true, $names );
			$this->text_row( 'description_template', __( 'Description template', 'magnero-seo' ), (string) $value( 'description_template' ), '', $blocked, true, $names );
			$this->text_row( 'home_title_template', __( 'Home page title template', 'magnero-seo' ), (string) $value( 'home_title_template' ), '', $blocked, true, $names );
			$this->text_row( 'home_description_template', __( 'Home page description template', 'magnero-seo' ), (string) $value( 'home_description_template' ), '', $blocked, true, $names );
			$this->check_row( 'description_from_content', __( 'Summarise content', 'magnero-seo' ), true === $value( 'description_from_content' ), __( 'Use the start of the content for {excerpt} when a post has no excerpt.', 'magnero-seo' ), '', $blocked );
			$this->select_row( 'twitter_card', __( 'Twitter card', 'magnero-seo' ), (string) $value( 'twitter_card' ), array_combine( Settings::TWITTER_CARDS, Settings::TWITTER_CARDS ), $blocked );
		} else {
			$this->check_row( 'metadata_enabled', __( 'Metadata', 'magnero-seo' ), true === $value( 'metadata_enabled' ), __( 'Print the page title, meta description, robots directives and canonical link.', 'magnero-seo' ), '', $blocked );
			$this->check_row( 'social_enabled', __( 'Social', 'magnero-seo' ), true === $value( 'social_enabled' ), __( 'Print the Open Graph and Twitter card tags.', 'magnero-seo' ), '', $blocked );
			$this->check_row( 'schema_enabled', __( 'Schema', 'magnero-seo' ), true === $value( 'schema_enabled' ), __( 'Print structured data (JSON-LD) that describes the site and its public pages.', 'magnero-seo' ), '', $blocked );
			$this->check_row( 'sitemap_enabled', __( 'Sitemap', 'magnero-seo' ), true === $value( 'sitemap_enabled' ), __( 'Serve the XML sitemap of the public content of the site.', 'magnero-seo' ), '', $blocked );
			$this->check_row( 'redirects_enabled', __( 'Redirects', 'magnero-seo' ), true === $value( 'redirects_enabled' ), __( 'Answer visits with the redirect rules stored on this site.', 'magnero-seo' ), __( 'Switching it on creates no rule and watches no address.', 'magnero-seo' ), $blocked );
		}

		echo '</table>';

		if ( Steps::MODULES === $step ) {
			$this->render_facts();
		}

		// In the wizard the module step is followed by the Google page, not by the review.
		$last = Steps::MODULES === $step && ! $wizard ? __( 'Save and go to the review', 'magnero-seo' ) : __( 'Save and continue', 'magnero-seo' );
		$back = $this->back_url( $step, $wizard );

		// The actions of the original step: back on the left (a plain link to the earlier step, which changes nothing), the answers on the right. The first submit button stays "save", so that Enter in a field saves.
		echo '<p class="magneroseo-actions">';

		if ( null !== $back ) {
			echo '<a class="button magneroseo-button-quiet" href="' . esc_url( $back ) . '">' . esc_html__( 'Back', 'magnero-seo' ) . '</a> ';
		}

		echo '<button type="submit" class="button button-primary" name="magneroseo_op" value="save:' . esc_attr( $step ) . '"' . ( $blocked ? ' disabled="disabled"' : '' ) . '>' . esc_html( $last ) . '</button> ';
		echo '<button type="submit" class="button button-secondary" name="magneroseo_op" value="skip:' . esc_attr( $step ) . '"' . ( $blocked ? ' disabled="disabled"' : '' ) . '>' . esc_html__( 'Skip this step', 'magnero-seo' ) . '</button>';

		// A finished guide takes no answer: the wizard still walks on, by a plain link that changes nothing.
		if ( $wizard && $blocked ) {
			$this->continue_link( $step );
		}

		echo '</p>';
		echo '<p class="description">' . esc_html__( 'Saving keeps your answers for the review; it changes no setting yet.', 'magnero-seo' ) . '</p></form>';
	}

	/**
	 * Prints the facts about this site that the choice of modules is read with: other SEO plugins and the search visibility. They are only shown.
	 */
	private function render_facts(): void {
		$labels = array_map( static fn ( array $conflict ): string => $conflict['label'], $this->inspector->conflicts() );

		echo '<div class="magneroseo-facts-box"><dl class="magneroseo-facts">';
		echo '<div><dt>' . esc_html__( 'Other SEO plugins', 'magnero-seo' ) . '</dt><dd>' . esc_html( array() === $labels ? __( 'None found.', 'magnero-seo' ) : implode( ', ', $labels ) ) . '</dd></div>';
		echo '<div><dt>' . esc_html__( 'Search engines', 'magnero-seo' ) . '</dt><dd>' . esc_html( (bool) get_option( 'blog_public' ) ? __( 'The site is visible to search engines.', 'magnero-seo' ) : __( 'The site asks search engines not to index it (Settings → Reading).', 'magnero-seo' ) ) . '</dd></div>';
		echo '</dl></div>';

		if ( array() !== $labels ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'Another SEO plugin is active, so Magnero SEO prints no head tags while it is, whatever you choose here. This guide never switches that plugin off.', 'magnero-seo' ) . '</p>';
		}
	}

	/**
	 * Prints the review: what applying would change, and the button that applies it. Or, when the guide is finished, what happened.
	 *
	 * @param array<string, mixed> $snapshot What the service answered.
	 * @param Progress             $progress The progress.
	 * @param bool                 $wizard   Whether the review is the step of the full screen wizard.
	 * @phpstan-param Snapshot $snapshot
	 */
	private function render_review( array $snapshot, Progress $progress, bool $wizard = false ): void {
		if ( $progress->is_finished() ) {
			$this->render_finished( $progress, $wizard );

			return;
		}

		$pending  = $progress->pending();
		$changes  = $snapshot['changes'];
		$can_save = null === $snapshot['blocked'] && null === $snapshot['settings_blocked'] && array() === $pending;

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="magneroseo-card" id="magneroseo-setup-review">';
		[$word, $class] = $this->step_state( Steps::REVIEW, $progress );

		echo wp_kses( '<header>' . self::heading( __( 'Review and finish', 'magnero-seo' ), $wizard ) . '<span class="magneroseo-badge ' . esc_attr( $class ) . '">' . esc_html( $word ) . '</span></header>', Kses::admin() );
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" /><input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::ACTION ) ) . '" />';
		echo '<input type="hidden" name="magneroseo_setup[revision]" value="' . esc_attr( (string) $snapshot['revision'] ) . '" /><input type="hidden" name="magneroseo_setup[fingerprint]" value="' . esc_attr( $snapshot['fingerprint'] ) . '" />';

		if ( array() !== $pending ) {
			echo '<p class="magneroseo-note">' . esc_html(
				sprintf(
					/* translators: %s: the names of the steps that are not answered or skipped yet */
					__( 'Answer or skip every step first. Still open: %s.', 'magnero-seo' ),
					implode( ', ', array_map( array( self::class, 'step_label' ), $pending ) )
				)
			) . '</p>';
		}

		if ( null !== $snapshot['settings_blocked'] ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'The stored settings were written by a newer version of the plugin, or are damaged, so they cannot be changed. Nothing can be applied.', 'magnero-seo' ) . '</p></div>';
		}

		if ( array() === $changes ) {
			echo '<p>' . esc_html__( 'Nothing would change: your answers match the settings that are saved now. You can finish the guide without a change.', 'magnero-seo' ) . '</p>';
		} else {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: %d: number of settings the answers would change */
					_n( 'Applying changes %d setting. Everything else stays exactly as it is.', 'Applying changes %d settings. Everything else stays exactly as it is.', count( $changes ), 'magnero-seo' ),
					count( $changes )
				)
			) . '</p>';
			Ui::table_open( __( 'Settings the guide would change', 'magnero-seo' ) );
			echo '<thead><tr><th scope="col">' . esc_html__( 'Setting', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'Now', 'magnero-seo' ) . '</th><th scope="col">' . esc_html__( 'After', 'magnero-seo' ) . '</th></tr></thead><tbody>';

			foreach ( $changes as $change ) {
				echo '<tr><th scope="row">' . esc_html( self::field_label( $change['field'] ) ) . '</th><td>' . esc_html( self::show( $change['field'], $change['from'] ) ) . '</td><td>' . esc_html( self::show( $change['field'], $change['to'] ) ) . '</td></tr>';
			}

			echo '</tbody>';
			Ui::table_close();
		}

		foreach ( Steps::data_steps() as $step ) {
			if ( Progress::SKIPPED === $progress->state_of( $step ) ) {
				echo '<p class="description">' . esc_html(
					sprintf(
						/* translators: %s: the name of a step that was skipped */
						__( '%s was skipped: nothing of it is applied.', 'magnero-seo' ),
						self::step_label( $step )
					)
				) . '</p>';
			}
		}

		echo '<p class="description">' . esc_html__( 'Not changed by this guide: what is kept out of search results, the sitemap details, the redirect hosts, the data retention and other SEO plugins.', 'magnero-seo' ) . '</p>';
		echo '<p class="magneroseo-actions"><a class="button magneroseo-button-quiet" href="' . esc_url( (string) $this->back_url( Steps::REVIEW, $wizard ) ) . '">' . esc_html__( 'Back', 'magnero-seo' ) . '</a> <button type="submit" class="button button-primary" name="magneroseo_op" value="apply"' . ( $can_save ? '' : ' disabled="disabled"' ) . '>' . esc_html( array() === $changes ? __( 'Finish without changes', 'magnero-seo' ) : __( 'Apply these settings and finish', 'magnero-seo' ) ) . '</button></p></form>';
	}

	/**
	 * Prints what happened when the guide was finished, truthfully: what was applied, what was skipped and what was answered without a change.
	 *
	 * @param Progress $progress The progress.
	 * @param bool     $wizard   Whether the page is the finished step of the full screen wizard.
	 */
	private function render_finished( Progress $progress, bool $wizard = false ): void {
		$done    = $progress->completed();
		$applied = $progress->applied();
		$when    = null === $done ? 0 : $done['at'];
		$who     = null === $done ? false : get_userdata( $done['by'] );

		echo wp_kses( '<div class="magneroseo-card"><header>' . self::heading( __( 'The guide is finished', 'magnero-seo' ), $wizard ) . '<span class="magneroseo-badge is-success">' . esc_html__( 'Finished', 'magnero-seo' ) . '</span></header>', Kses::admin() );

		if ( $when > 0 ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: 1: date and time, 2: name of the person */
					__( 'Finished %1$s by %2$s.', 'magnero-seo' ),
					wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $when ),
					false === $who ? __( 'a person who no longer exists', 'magnero-seo' ) : $who->display_name
				)
			) . '</p>';
		}

		if ( null !== $applied && array() !== $applied['fields'] ) {
			echo '<p>' . esc_html__( 'Settings that were changed:', 'magnero-seo' ) . '</p><ul class="magneroseo-list">';

			foreach ( $applied['fields'] as $field ) {
				echo '<li>' . esc_html( self::field_label( $field ) ) . '</li>';
			}

			echo '</ul>';
		} else {
			echo '<p>' . esc_html__( 'No setting was changed.', 'magnero-seo' ) . '</p>';
		}

		echo '<p class="description">' . esc_html__( 'Skipped steps stay marked as skipped in the list above; nothing of them was applied.', 'magnero-seo' ) . '</p>';

		// Finishing hides nothing but, once wired, the menu entry: the address and the permission stay, and the plugin row keeps its link.
		if ( $wizard ) {
			echo '<p class="description">' . esc_html__( 'You can open this guide again at any time with the Setup guide link of Magnero SEO on the Plugins screen. Opening it changes nothing.', 'magnero-seo' ) . '</p>';
		}

		// The "ready" step of the original design leads back to the overview: a plain link to that screen, shown only to a person who may open it.
		if ( $this->gate->allows( Permission::REPORTS ) ) {
			echo '<p class="magneroseo-actions"><a class="button button-primary" href="' . esc_url( add_query_arg( 'page', $this->navigation->slug( 'dashboard' ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Back to the overview', 'magnero-seo' ) . '</a></p>';
		}

		echo '</div>';
	}

	/**
	 * Prints the form that starts the guide again, with what that does and does not do.
	 *
	 * @param array<string, mixed> $snapshot What the service answered.
	 * @param Progress             $progress The progress.
	 * @phpstan-param Snapshot $snapshot
	 */
	private function render_restart( array $snapshot, Progress $progress ): void {
		$started = null !== $progress->started() || $progress->is_finished();

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="magneroseo-card" id="magneroseo-setup-restart"><header><h3>' . esc_html__( 'Start over', 'magnero-seo' ) . '</h3></header>';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" /><input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::ACTION ) ) . '" />';
		echo '<input type="hidden" name="magneroseo_setup[revision]" value="' . esc_attr( (string) $snapshot['revision'] ) . '" />';
		echo '<p>' . esc_html__( 'Starting over clears only the progress of this guide and the answers that are not applied yet. Your settings and all SEO data stay as they are.', 'magnero-seo' ) . '</p>';
		echo '<p class="magneroseo-actions"><button type="submit" class="button button-secondary" name="magneroseo_op" value="restart"' . ( null !== $snapshot['blocked'] || ! $started ? ' disabled="disabled"' : '' ) . ' data-magneroseo-confirm="' . esc_attr__( 'Start the guide over? The progress and the answers that are not applied are cleared. Your settings are not changed.', 'magnero-seo' ) . '">' . esc_html__( 'Restart the guide', 'magnero-seo' ) . '</button></p></form>';
	}

	// ---------------------------------------------------------------- the fields

	/**
	 * What a field shows: what a refused form had when there is one, else the answer that waits in the draft, else the setting that is saved.
	 *
	 * @param string                     $key      The setting key.
	 * @param array<string, mixed>       $snapshot What the service answered.
	 * @param array<string, string>|null $kept     What was typed in a refused form, or null.
	 * @phpstan-param Snapshot $snapshot
	 */
	private function value( string $key, array $snapshot, ?array $kept ): mixed {
		$defaults = Settings::defaults();
		$draft    = $snapshot['progress']->draft();
		$saved    = $snapshot['settings'][ $key ] ?? $defaults[ $key ] ?? null;
		$value    = array_key_exists( $key, $draft ) ? ( $draft[ $key ] ?? $defaults[ $key ] ?? null ) : $saved;

		if ( null !== $kept && array_key_exists( $key, $kept ) ) {
			return is_bool( $defaults[ $key ] ?? null ) ? '1' === $kept[ $key ] : $kept[ $key ];
		}

		if ( 'schema_site_logo_id' === $key ) {
			return is_int( $value ) && $value > 0 ? $value : '';
		}

		return $value;
	}

	/**
	 * What a refused form had in it, once: only when the address says that a refusal sent the browser here, and dropped as it is read.
	 *
	 * @param string $step The step the page shows.
	 * @return array<string, string>|null
	 */
	private function recall( string $step ): ?array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A flag in the address that only asks the page to show the form again; nothing is changed by it.
		if ( ! isset( $_GET['magneroseo_retry'] ) ) {
			return null;
		}

		$key  = OwnedData::FORM_TRANSIENT_PREFIX . get_current_user_id();
		$kept = get_transient( $key );

		if ( ! is_array( $kept ) || ( $kept['step'] ?? null ) !== $step || ! is_array( $kept['fields'] ?? null ) ) {
			return null;
		}

		delete_transient( $key );

		$values = array();

		foreach ( $kept['fields'] as $field => $text ) {
			if ( is_string( $field ) && is_string( $text ) ) {
				$values[ $field ] = $text;
			}
		}

		return $values;
	}

	/**
	 * The input name of a field of the step form.
	 *
	 * @param string $key The setting key.
	 */
	private static function name( string $key ): string {
		return 'magneroseo_setup[fields][' . $key . ']';
	}

	/**
	 * A select row.
	 *
	 * @param string                $key      The setting key.
	 * @param string                $label    The row label.
	 * @param string                $current  The current value.
	 * @param array<string, string> $choices  Value to label map.
	 * @param bool                  $disabled Whether the field is disabled.
	 */
	private function select_row( string $key, string $label, string $current, array $choices, bool $disabled ): void {
		$id = 'magneroseo-setup-' . $key;

		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td><select id="' . esc_attr( $id ) . '" name="' . esc_attr( self::name( $key ) ) . '"' . ( $disabled ? ' disabled="disabled"' : '' ) . '>';

		foreach ( $choices as $value => $words ) {
			echo '<option value="' . esc_attr( (string) $value ) . '"' . ( (string) $value === $current ? ' selected="selected"' : '' ) . '>' . esc_html( $words ) . '</option>';
		}

		echo '</select></td></tr>';
	}

	/**
	 * A text row.
	 *
	 * @param string   $key      The setting key.
	 * @param string   $label    The row label.
	 * @param string   $value    The current value.
	 * @param string   $help     The note under the field, empty for none.
	 * @param bool     $disabled Whether the field is disabled.
	 * @param bool     $tokens   Whether the bar of template tokens is printed under the field (it holds a template).
	 * @param string[] $names    The token names of the bar; the seven names of the template engine when empty.
	 */
	private function text_row( string $key, string $label, string $value, string $help, bool $disabled, bool $tokens = false, array $names = array() ): void {
		$id = 'magneroseo-setup-' . $key;

		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td><input type="text" class="large-text" id="' . esc_attr( $id ) . '" name="' . esc_attr( self::name( $key ) ) . '" value="' . esc_attr( $value ) . '"' . ( $disabled ? ' disabled="disabled"' : '' ) . ' />';

		if ( $tokens && ! $disabled ) {
			Ui::token_bar( $id, array() === $names ? TemplateEngine::TOKENS : $names );
		}

		echo ( '' === $help ? '' : '<p class="description">' . esc_html( $help ) . '</p>' ) . '</td></tr>';
	}

	/**
	 * A whole number row (an attachment ID).
	 *
	 * @param string $key      The setting key.
	 * @param string $label    The row label.
	 * @param string $value    The current value, empty for none.
	 * @param string $help     The note under the field.
	 * @param bool   $disabled Whether the field is disabled.
	 */
	private function number_row( string $key, string $label, string $value, string $help, bool $disabled ): void {
		$id = 'magneroseo-setup-' . $key;

		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td>';
		Ui::media_picker( $id, self::name( $key ), $value, 'id', $disabled );
		echo '<p class="description">' . esc_html( $help ) . '</p></td></tr>';
	}

	/**
	 * The logo row of the identity step in the wizard: the picture of the logo and what it is, the buttons of the media library of WordPress and the
	 * attachment ID in a hidden field of the form, which is the only writer of the value and is posted, saved and checked like every other answer. The
	 * script (setup-wizard.js) shows the buttons only where the library is loaded; choosing an image fills the field, Remove empties it, and closing the
	 * library without choosing changes nothing. The buttons are printed only for a user who may upload files (AdminAssets loads the library for that user
	 * only); any other user, and a page without the script, keeps the logo that is saved and sees it. An ID that is not an image of the Media Library is
	 * said, never hidden, and stays in the field until it is replaced or removed.
	 *
	 * @param string $value    The attachment ID, empty for none.
	 * @param bool   $disabled Whether the form takes no answer (nothing can be chosen, so no button is printed).
	 */
	private function logo_row( string $value, bool $disabled ): void {
		$id     = 'magneroseo-setup-schema_site_logo_id';
		$image  = (int) $value;
		$picker = ! $disabled && current_user_can( 'upload_files' );
		$url    = '';
		$bad    = false;
		$word   = __( 'No image chosen.', 'magnero-seo' );

		if ( $image > 0 ) {
			$url   = wp_attachment_is_image( $image ) ? (string) wp_get_attachment_image_url( $image, 'medium' ) : '';
			$bad   = '' === $url;
			$title = $bad ? '' : trim( (string) get_post_field( 'post_title', $image, 'raw' ) );
			$word  = match ( true ) {
				/* translators: %d: ID of the saved logo, which is not an image of the Media Library */
				$bad => sprintf( __( 'The saved logo (ID %d) is not an image of the Media Library. Choose another image or remove it.', 'magnero-seo' ), $image ),
				'' !== $title => $title,
				/* translators: %d: ID of the image in the Media Library */
				default => sprintf( __( 'Image %d from the Media Library.', 'magnero-seo' ), $image ),
			};
		}

		$help = match ( true ) {
			$picker => __( 'Choose the logo from the Media Library, or upload a new image there. Closing the library without choosing keeps the logo as it is; nothing is applied before the review.', 'magnero-seo' ),
			$disabled => '',
			default => __( 'Your account may not open the Media Library, so the logo stays as it is here. Ask someone who may upload files to change it.', 'magnero-seo' ),
		};

		echo '<tr><th scope="row"><span id="' . esc_attr( $id . '-label' ) . '">' . esc_html__( 'Logo image', 'magnero-seo' ) . '</span></th><td>';
		echo '<div class="magneroseo-wizard-logo' . ( '' !== $url ? ' has-image' : '' ) . '" role="group" aria-labelledby="' . esc_attr( $id . '-label' ) . '"' . ( '' === $help ? '' : ' aria-describedby="' . esc_attr( $id . '-help' ) . '"' ) . ' data-magneroseo-logo="' . esc_attr( $id ) . '"';
		echo ' data-magneroseo-logo-title="' . esc_attr__( 'Choose an image', 'magnero-seo' ) . '" data-magneroseo-logo-use="' . esc_attr__( 'Use this image', 'magnero-seo' ) . '" data-magneroseo-logo-none="' . esc_attr__( 'No image chosen.', 'magnero-seo' ) . '"';
		/* translators: %d: ID of the image in the Media Library */
		echo ' data-magneroseo-logo-chosen="' . esc_attr__( 'Image %d from the Media Library.', 'magnero-seo' ) . '" data-magneroseo-logo-choose="' . esc_attr__( 'Choose image', 'magnero-seo' ) . '" data-magneroseo-logo-change="' . esc_attr__( 'Change image', 'magnero-seo' ) . '">';
		echo '<div class="magneroseo-wizard-logo-frame"><img class="magneroseo-wizard-logo-image" data-magneroseo-logo-image alt=""' . ( '' === $url ? ' hidden' : ' src="' . esc_url( $url ) . '"' ) . ' /></div>';
		echo '<div class="magneroseo-wizard-logo-main"><p class="magneroseo-wizard-logo-label' . ( $bad ? ' is-error' : '' ) . '" data-magneroseo-logo-label aria-live="polite">' . esc_html( $word ) . '</p>';

		if ( $picker ) {
			echo '<p class="magneroseo-wizard-logo-actions" data-magneroseo-logo-ui hidden><button type="button" class="button button-small" data-magneroseo-logo-pick>' . esc_html( '' !== $url ? __( 'Change image', 'magnero-seo' ) : __( 'Choose image', 'magnero-seo' ) ) . '</button> ';
			echo '<button type="button" class="button button-small button-link-delete" data-magneroseo-logo-remove' . ( $image > 0 ? '' : ' hidden' ) . '>' . esc_html__( 'Remove image', 'magnero-seo' ) . '</button></p>';
			echo '<noscript><p class="description">' . esc_html__( 'The Media Library needs JavaScript. Without it the logo stays as it is.', 'magnero-seo' ) . '</p></noscript>';
		}

		echo '</div><input type="hidden" id="' . esc_attr( $id ) . '" name="' . esc_attr( self::name( 'schema_site_logo_id' ) ) . '" value="' . esc_attr( $image > 0 ? (string) $image : '' ) . '"' . ( $disabled ? ' disabled="disabled"' : '' ) . ' /></div>';

		if ( '' !== $help ) {
			echo '<p class="description" id="' . esc_attr( $id . '-help' ) . '">' . esc_html( $help ) . '</p>';
		}

		echo '</td></tr>';
	}

	/**
	 * A checkbox row with a hidden zero, so that an unticked box is posted as false.
	 *
	 * @param string $key      The setting key.
	 * @param string $label    The row label.
	 * @param bool   $checked  Whether the box is ticked.
	 * @param string $words    The words beside the box.
	 * @param string $help     The note under it, empty for none.
	 * @param bool   $disabled Whether the field is disabled.
	 */
	private function check_row( string $key, string $label, bool $checked, string $words, string $help, bool $disabled ): void {
		$name = self::name( $key );

		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td><input type="hidden" name="' . esc_attr( $name ) . '" value="0"' . ( $disabled ? ' disabled="disabled"' : '' ) . ' /><label class="magneroseo-toggle-label"><input type="checkbox" name="' . esc_attr( $name ) . '" value="1"' . ( $checked ? ' checked="checked"' : '' ) . ( $disabled ? ' disabled="disabled"' : '' ) . ' /> ' . esc_html( $words ) . '</label>' . ( '' === $help ? '' : '<p class="description">' . esc_html( $help ) . '</p>' ) . '</td></tr>';
	}

	/**
	 * The heading of a card: the heading of the page in the wizard (where the script moves the focus), a card heading on the earlier screen. Escaped.
	 *
	 * @param string $text   The words.
	 * @param bool   $wizard Whether the card is the step of the wizard.
	 */
	private static function heading( string $text, bool $wizard ): string {
		return $wizard
			? '<h1 id="' . esc_attr( WizardPage::TITLE_ID ) . '" tabindex="-1">' . esc_html( $text ) . '</h1>'
			: '<h3>' . esc_html( $text ) . '</h3>';
	}

	/**
	 * The address of the Back link of a step: the step before it in the wizard, or in the earlier screen; null for the first.
	 *
	 * @param string $step   The step id.
	 * @param bool   $wizard Whether the page is the wizard.
	 */
	private function back_url( string $step, bool $wizard ): ?string {
		$back = $wizard ? WizardFlow::previous( $step, null !== $this->platform ) : self::previous_step( $step );

		return null === $back ? null : $this->screen_url( $back );
	}

	/**
	 * Prints the plain link to the step after a step of the wizard (it changes nothing), when there is one.
	 *
	 * @param string $step The step id.
	 */
	private function continue_link( string $step ): void {
		$next = WizardFlow::next( $step, null !== $this->platform );

		if ( null !== $next ) {
			echo '<a class="button button-primary" href="' . esc_url( $this->screen_url( $next ) ) . '">' . esc_html__( 'Continue', 'magnero-seo' ) . '</a>';
		}
	}

	// ---------------------------------------------------------------- the words

	/**
	 * The name of a step.
	 *
	 * @param string $step The step id.
	 */
	public static function step_label( string $step ): string {
		return match ( $step ) {
			Steps::IDENTITY => __( 'Site identity', 'magnero-seo' ),
			Steps::APPEARANCE => __( 'Titles & descriptions', 'magnero-seo' ),
			Steps::MODULES => __( 'Modules', 'magnero-seo' ),
			Steps::REVIEW => __( 'Review & finish', 'magnero-seo' ),
			default => '',
		};
	}

	/**
	 * What a step asks, in a sentence or two.
	 *
	 * @param string $step The step id.
	 */
	private static function step_intro( string $step ): string {
		return match ( $step ) {
			Steps::IDENTITY => __( 'Who is behind this site, for structured data. What you enter is stored as it is: nothing is taken from an account or an author profile. An Organization without a public name is named after the site title.', 'magnero-seo' ),
			Steps::APPEARANCE => __( 'How the title and the description of a page are built, and how the site looks when it is shared. An empty template puts the setting back to its default.', 'magnero-seo' ),
			Steps::MODULES => __( 'Which parts of Magnero SEO are on. A module that is off prints and serves nothing.', 'magnero-seo' ),
			default => '',
		};
	}

	/**
	 * The name of a setting the guide may change.
	 *
	 * @param string $field The setting key.
	 */
	private static function field_label( string $field ): string {
		return match ( $field ) {
			'schema_site_type' => __( 'Identity type', 'magnero-seo' ),
			'schema_site_name' => __( 'Public name', 'magnero-seo' ),
			'schema_site_logo_id' => __( 'Logo image ID', 'magnero-seo' ),
			'separator' => __( 'Separator', 'magnero-seo' ),
			'title_template' => __( 'Title template', 'magnero-seo' ),
			'description_template' => __( 'Description template', 'magnero-seo' ),
			'home_title_template' => __( 'Home page title template', 'magnero-seo' ),
			'home_description_template' => __( 'Home page description template', 'magnero-seo' ),
			'description_from_content' => __( 'Summarise content', 'magnero-seo' ),
			'twitter_card' => __( 'Twitter card', 'magnero-seo' ),
			'metadata_enabled' => __( 'Metadata module', 'magnero-seo' ),
			'social_enabled' => __( 'Social module', 'magnero-seo' ),
			'schema_enabled' => __( 'Schema module', 'magnero-seo' ),
			'sitemap_enabled' => __( 'Sitemap module', 'magnero-seo' ),
			'redirects_enabled' => __( 'Redirects module', 'magnero-seo' ),
			default => '',
		};
	}

	/**
	 * A stored value as words for the review.
	 *
	 * @param string $field The setting key.
	 * @param mixed  $value The value.
	 */
	private static function show( string $field, mixed $value ): string {
		if ( is_bool( $value ) ) {
			return $value ? __( 'On', 'magnero-seo' ) : __( 'Off', 'magnero-seo' );
		}

		if ( 'schema_site_type' === $field ) {
			return 'none' === $value || ! is_string( $value ) ? __( 'Not stated', 'magnero-seo' ) : $value;
		}

		if ( 'schema_site_logo_id' === $field ) {
			return is_int( $value ) && $value > 0 ? (string) $value : __( 'None', 'magnero-seo' );
		}

		return is_scalar( $value ) && '' !== (string) $value ? (string) $value : __( '(empty)', 'magnero-seo' );
	}
}
