<?php
/**
 * The AI sections of the Connections screen: suggestions, the llms.txt guide and the brand sampling.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Admin;

use Closure;
use MagneroSEO\Domain\AI\ApplyResult;
use MagneroSEO\Domain\AI\Kind;
use MagneroSEO\Domain\AI\Limits;
use MagneroSEO\Domain\AI\PreviewImage;
use MagneroSEO\Domain\AI\Result;
use MagneroSEO\Domain\AI\VisionImage;
use MagneroSEO\Domain\AIVisibility\Group;
use MagneroSEO\Domain\AIVisibility\Limits as VisibilityLimits;
use MagneroSEO\Domain\Portability\Code;
use MagneroSEO\Domain\Portability\Operation;
use MagneroSEO\Infrastructure\WordPress\AI\Services as AiServices;
use MagneroSEO\Infrastructure\WordPress\AI\Suggestions;
use MagneroSEO\Infrastructure\WordPress\AIVisibility\Services as VisibilityServices;

/**
 * The content of the AI sections. It prints content only; the Connections screen calls render() (settings, key, budget, suggestions and drafts) and render_visibility() (the llms.txt guide and the brand sampling), and nothing
 * here sends anything: showing a section reads the stored state and nothing else (no request to any server, no model call, no write). The one thing a screen view builds is a preview that a person asked for with a link of
 * this screen (the exact payload, or the llms.txt guide as it would be served now), and a preview sends nothing and spends nothing.
 *
 * Every change is a POST to one action that names its operation, with its own nonce and the same capability closure as the Connections screen (administrators only, whatever the role policy delegates) for the settings, the
 * key, the budget, the guide and the sampling; the suggestions follow the closure the composition gives for them (and the right of WordPress on the post, which the services ask). A form carries the revision it was built
 * from, and the service refuses a change over another one. The API key is typed in a password field, goes to the credential store and is never put into a page, a field, a notice or a link. Sending text to the provider
 * needs the person to read the exact payload and its cost ceiling on the screen and to tick the box that says so, and the form hands the digest and the ceiling back: a payload that is not the one that was shown is not sent.
 * A draft is a suggestion: approving it is a second, separate confirmation, and when the way to write that kind of suggestion is not wired the screen says so and shows no control that pretends to write. A notice carries fixed
 * words and counters, never a value, an address, a request or an answer of the provider.
 *
 * Images (the kind "Image text") follow the same rules and add three of their own. The images switch is a separate choice of the settings, never implied by the module switch or by a type. A preview of an image shows the exact
 * prepared image the service returns for it (never the stored original, never a thumbnail), in this one preview only and never in a list; the box that agrees to send it is separate from the generic confirmation, hands back the
 * digest of those exact pixels, and is not offered at all when the image could not be shown. A batch of images is reviewed ONE image at a time: each step is a nonce-checked form that only reads (nothing is sent, written or stored)
 * and carries the acknowledgments given so far as identities and hashes (no byte), bound to the actor, the site, the batch, its digest and its expiry; a change of any of them restarts the review, and the consent form appears only
 * after every member was looked at. The service checks every row again, so what this screen carries is a convenience and never a proof. An acknowledgment is of those pixels, not proof of what a person physically saw.
 *
 * Layout (the original design). The AI suggestions are a provider card of the Connections grid (ConnectionsPanel::provider_card()) with two layers that follow it: the configuration dialog (settings, key, budget) and the
 * workspace drawer (asking for a suggestion, the previews and batches that wait for a consent, the drafts), and the llms.txt guide with the brand sampling are a second card with two drawers (the guide; the sampling). All of them are
 * cards in the flow of the page without the script. The page prints a marker for the layer a change returned to (the redirect names it from a closed list and ends with its id), and its notice is inside that layer. The two
 * confirmations of the suggestions, the exact payload, the cost ceiling and the digest, the image review and the separate approval of a draft are exactly what they were; only the place changed. Nothing here registers a menu, a
 * screen or an asset.
 */
final class AiPanel {

	/**
	 * The admin-post action of every change.
	 */
	public const ACTION = ConnectionsPanel::ACTION . '_ai';

	/**
	 * The prefix of the nonce action of an operation: the prefix and the operation.
	 */
	public const NONCE_PREFIX = self::ACTION . '_';

	/**
	 * The name of the posted array that holds the fields.
	 */
	public const FIELD = self::ACTION . '_input';

	/**
	 * The operations, each with its own nonce.
	 */
	private const OPERATIONS = array(
		'settings',
		'key_save',
		'key_remove',
		'key_discard',
		'budget',
		'prices',
		'preview',
		'run',
		'batch_preview',
		'batch_consent',
		'batch_run',
		'batch_cancel',
		'approve',
		'approve_batch',
		'reject',
		'llms',
		'llms_preview',
		'llms_download',
		'sampling',
		'sample_preview',
		'sample_run',
		'sample_forget',
		'samples_clear',
	);

	/**
	 * The query words of the notice after a change (what was done, the refusal, its detail word) and of the previews a link of the screen asks to see.
	 */
	private const DONE     = self::ACTION . '_done';
	private const ERROR    = self::ACTION . '_error';
	private const DETAIL   = self::ACTION . '_detail';
	private const SHOW     = self::ACTION . '_show';
	private const SAMPLE   = self::ACTION . '_sample';
	private const GUIDE    = self::ACTION . '_guide';
	private const WARNINGS = self::ACTION . '_warnings';
	private const BATCH    = self::ACTION . '_batch';
	private const BATCH_OP = self::ACTION . '_batch_op';

	/**
	 * The query word that opens the image review of a batch, and the field of the nonce of the review steps (their action is the prefix and "review"; the review is not an operation of handle()).
	 */
	private const REVIEW       = self::ACTION . '_review';
	private const REVIEW_NONCE = self::ACTION . '_review_nonce';

	/**
	 * The query word that names the layer a change was made in, so that the redirect returns to it with its notice there: "config", "workspace", "guide" or "sampling". A closed list, read as one word; anything else is
	 * ignored. Navigation only: it never decides what is done, only where the result is shown.
	 */
	private const LAYER = self::ACTION . '_layer';

	/**
	 * The element ids of the four layers: the configuration dialog (the settings, the key and the budget), the workspace drawer (asking for a suggestion, the previews and batches that wait for a consent, the drafts), and the
	 * drawers of the llms.txt guide and of the brand sampling.
	 */
	private const LAYER_CONFIG    = 'magneroseo-ai';
	private const LAYER_WORKSPACE = 'magneroseo-ai-workspace';
	private const LAYER_GUIDE     = 'magneroseo-ai-visibility';
	private const LAYER_SAMPLING  = 'magneroseo-ai-sampling';

	/**
	 * The layer each operation is made in.
	 */
	private const OPERATION_LAYERS = array(
		'settings'       => 'config',
		'key_save'       => 'config',
		'key_remove'     => 'config',
		'key_discard'    => 'config',
		'budget'         => 'config',
		'prices'         => 'config',
		'preview'        => 'workspace',
		'run'            => 'workspace',
		'batch_preview'  => 'workspace',
		'batch_consent'  => 'workspace',
		'batch_run'      => 'workspace',
		'batch_cancel'   => 'workspace',
		'approve'        => 'workspace',
		'approve_batch'  => 'workspace',
		'reject'         => 'workspace',
		'llms'           => 'guide',
		'llms_preview'   => 'guide',
		'llms_download'  => 'guide',
		'sampling'       => 'sampling',
		'sample_preview' => 'sampling',
		'sample_run'     => 'sampling',
		'sample_forget'  => 'sampling',
		'samples_clear'  => 'sampling',
	);

	/**
	 * The id of the one form that approves the checked drafts; the checkboxes of the table point at it with their form attribute.
	 */
	private const BATCH_FORM = 'magneroseo-ai-batch-approve-form';

	/**
	 * Returns whether the current user may manage the AI.
	 *
	 * @var Closure
	 */
	private Closure $can;

	/**
	 * The section of the general settings being printed, empty while the Connections screen is printed.
	 *
	 * @var string
	 */
	private string $section = '';

	/**
	 * Creates the panel.
	 *
	 * @param AiServices              $ai         The AI services (the settings, the key, the budget and the suggestions).
	 * @param VisibilityServices|null $visibility The AI visibility services (the guide and the sampling), null when that family is not wired.
	 * @param Closure|null            $can        Returns whether the current user may manage the AI (the connections permission); manage_options when none is given.
	 * @param string                  $slug       The slug of the screen the sections live on.
	 */
	public function __construct(
		private readonly AiServices $ai,
		private readonly ?VisibilityServices $visibility = null,
		?Closure $can = null,
		private readonly string $slug = AdminNavigation::SLUG_PREFIX . 'connections',
	) {
		$this->can = $can ?? static fn (): bool => current_user_can( 'manage_options' );
	}

	/**
	 * Hooks the form target.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * The address of the screen where the sections live (it ends with the id of the configuration dialog).
	 */
	public function screen_url(): string {
		return $this->layer_url( self::LAYER_CONFIG );
	}

	/**
	 * The address of the screen ending with the id of one of its layers: the layer opens when the address is visited (the fragment names it) and the links and forms that stay in a layer return to it.
	 *
	 * @param string $layer Element id of the layer.
	 */
	private function layer_url( string $layer ): string {
		return add_query_arg( 'page', $this->slug, admin_url( 'admin.php' ) ) . '#' . $layer;
	}

	/**
	 * The sentence for the answer of a call, for any screen that shows one.
	 *
	 * @param string $code   A code of Result.
	 * @param string $detail Its detail word.
	 */
	public static function message( string $code, string $detail = '' ): string {
		return match ( $code ) {
			Result::FORBIDDEN => __( 'You are not allowed to do that.', 'magnero-seo' ),
			Result::DISABLED => self::blocker_text( $detail ),
			Result::INVALID => self::invalid_text( $detail ),
			Result::STALE => self::stale_text( $detail ),
			Result::BLOCKED => __( 'A stored value was written by a newer version of this plugin, or it is damaged. Nothing was changed.', 'magnero-seo' ),
			Result::LOCKED => self::locked_text( $detail ),
			Result::NOT_FOUND => __( 'That is not there (any more). Nothing was changed.', 'magnero-seo' ),
			Result::NOTHING => __( 'Nothing changed.', 'magnero-seo' ),
			Result::FAILED => __( 'The result could not be confirmed. Check the page and its operation before trying again.', 'magnero-seo' ),
			Result::BUDGET => self::budget_text( $detail ),
			Result::CONSENT => self::consent_text( $detail ),
			Result::UNAVAILABLE => self::unavailable_text( $detail ),
			Result::PROVIDER => self::provider_text( $detail ),
			default => __( 'The request could not be completed. Nothing was changed.', 'magnero-seo' ),
		};
	}

	/**
	 * Prints the provider card of the AI suggestions and the two layers it opens: the configuration dialog (the settings, the key and the budget) and the workspace drawer (asking for a suggestion, the previews and batches
	 * that wait for a consent, and the drafts). The card says only what the snapshot of this request says. A change returns to the layer it was made in, with its notice there (the redirect names the layer; the page prints a
	 * marker for it). Every form, field name, id and nonce is the one it always was, and the services are read in the order they always were.
	 */
	public function render(): void {
		if ( true !== ( $this->can )() ) {
			return;
		}

		$snapshot = $this->ai->management->snapshot();

		if ( null === $snapshot ) {
			return;
		}

		$blocked = in_array( $snapshot['state'], array( 'newer', 'invalid', 'unavailable' ), true );
		$word    = $this->result_layer();
		$named   = in_array( $word, array( 'config', 'workspace' ), true );
		$target  = in_array( $word, array( 'guide', 'sampling' ), true ) ? '' : ( 'workspace' === $word && ! $blocked ? 'workspace' : 'config' );
		$badge   = $blocked
			? array( 'is-danger', __( 'Needs attention', 'magnero-seo' ) )
			: ( '' === $snapshot['blocker'] ? array( 'is-success', __( 'Ready', 'magnero-seo' ) ) : ( 'disabled' === $snapshot['blocker'] ? array( 'is-neutral', __( 'Off', 'magnero-seo' ) ) : array( 'is-warning', __( 'Needs setup', 'magnero-seo' ) ) ) );
		$links   = array( array( self::LAYER_CONFIG, __( 'Configure', 'magnero-seo' ) ) );

		if ( ! $blocked ) {
			$links[] = array( self::LAYER_WORKSPACE, __( 'Suggestions workspace', 'magnero-seo' ) );
		}

		ConnectionsPanel::provider_card( 'magneroseo-connections-ai', 'ai', __( 'AI suggestions', 'magnero-seo' ), __( 'Drafts of titles, descriptions, FAQ and how-to entries, made with your own Anthropic API key after you read exactly what is sent and the most it can cost.', 'magnero-seo' ), $badge, $links, 'is-neutral' === $badge[0] );

		// The layer that opens by itself: the one a change returned to, or the workspace when a link of it asked for a payload or for the image review (a navigation word that only chooses what is shown).
		$open = $named && '' !== $target ? $target : ( ! $blocked && ( $this->query_number( self::SHOW ) > 0 || $this->query_number( self::REVIEW ) > 0 ) ? 'workspace' : '' );

		if ( '' !== $open ) {
			ConnectionsPanel::layer_marker( self::layer_id( $open ) );
		}

		Ui::layer_open( self::LAYER_CONFIG, __( 'AI suggestions', 'magnero-seo' ) );

		echo '<p>' . esc_html__( 'The AI suggestions write drafts of an SEO title, an SEO description, the questions and answers of a FAQ entry and the steps of a how-to entry for the pages you choose. To make one, the text of the page is sent to Anthropic (the Claude API) with your own API key, and it costs tokens of your own account. This is off until you switch it on, and it sends nothing by itself.', 'magnero-seo' ) . '</p>';
		echo '<p class="magneroseo-note">' . esc_html__( 'Two separate confirmations stand between a page and a change: first you read the exact text that is sent and the most it can cost and agree to send it; later you read the draft that came back and agree to write it. A draft, a private or a password protected page is never sent. An answer of the model is only a suggestion: it is not checked for truth, and nothing is published by itself.', 'magnero-seo' ) . '</p>';

		$this->render_notice( 'config', $target );

		if ( $blocked ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( self::message( Result::BLOCKED ) ) . '</p></div>';

			ConnectionsPanel::layer_finish();

			return;
		}

		$this->render_settings( $snapshot );
		$this->render_key( $snapshot );
		$this->render_budget( $snapshot );

		ConnectionsPanel::layer_finish();

		Ui::layer_open( self::LAYER_WORKSPACE, __( 'AI suggestions workspace', 'magnero-seo' ), 'drawer' );

		$this->render_notice( 'workspace', $target );
		$this->render_suggestions();
		$this->render_drafts();

		ConnectionsPanel::layer_finish( 'drawer' );
	}

	/**
	 * Prints the provider card of the llms.txt guide and the brand sampling and the two drawers it opens: the guide (the switches, the texts, the groups, the address, the preview and the download) and the brand sampling (the
	 * choices, the prompts with their previews that wait for a consent, and the samples). Nothing is printed when that family is not wired. The card says only what the snapshot of this request says.
	 */
	public function render_visibility(): void {
		if ( true !== ( $this->can )() || null === $this->visibility ) {
			return;
		}

		$snapshot = $this->visibility->management->snapshot();

		if ( null === $snapshot ) {
			return;
		}

		$blocked = in_array( $snapshot['state'], array( 'newer', 'invalid', 'unavailable' ), true );
		$word    = $this->result_layer();
		$named   = in_array( $word, array( 'guide', 'sampling' ), true );
		$target  = $named ? ( 'sampling' === $word && ! $blocked ? 'sampling' : 'guide' ) : '';
		$badge   = $blocked ? array( 'is-danger', __( 'Needs attention', 'magnero-seo' ) ) : ( true === $snapshot['enabled'] ? array( 'is-success', __( 'On', 'magnero-seo' ) ) : array( 'is-neutral', __( 'Off', 'magnero-seo' ) ) );
		$links   = array( array( self::LAYER_GUIDE, __( 'llms.txt guide', 'magnero-seo' ) ) );

		if ( ! $blocked ) {
			$links[] = array( self::LAYER_SAMPLING, __( 'Brand sampling', 'magnero-seo' ) );
		}

		ConnectionsPanel::provider_card( 'magneroseo-connections-ai-visibility', 'ai-visibility', __( 'llms.txt and brand sampling', 'magnero-seo' ), __( 'A short guide to the public pages you choose, and one question about your brand put to the model of the AI suggestions, with its answer kept.', 'magnero-seo' ), $badge, $links, 'is-neutral' === $badge[0] );

		// The layer that opens by itself: the one a change returned to, or the one a link of it asked to show (a payload of the sampling, the guide as it would be served).
		$open = $named ? $target : ( ! $blocked && $this->query_number( self::SAMPLE ) > 0 ? 'sampling' : ( 1 === $this->query_number( self::GUIDE ) ? 'guide' : '' ) );

		if ( '' !== $open ) {
			ConnectionsPanel::layer_marker( self::layer_id( $open ) );
		}

		Ui::layer_open( self::LAYER_GUIDE, __( 'llms.txt guide', 'magnero-seo' ), 'drawer' );

		echo '<p>' . esc_html__( 'The llms.txt guide is a short Markdown page at the root of your site that names the public pages you choose, for the systems that read such a file. Brand sampling asks the model of the AI suggestions one question that you wrote and keeps the answer, so you can see what one model says at one moment.', 'magnero-seo' ) . '</p>';

		$this->render_notice( 'guide', $target );

		if ( $blocked ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( self::message( Result::BLOCKED ) ) . '</p></div>';

			ConnectionsPanel::layer_finish( 'drawer' );

			return;
		}

		$this->render_guide( $snapshot );

		ConnectionsPanel::layer_finish( 'drawer' );

		Ui::layer_open( self::LAYER_SAMPLING, __( 'Brand sampling', 'magnero-seo' ), 'drawer' );

		$this->render_notice( 'sampling', $target );
		$this->render_sampling( $snapshot );

		ConnectionsPanel::layer_finish( 'drawer' );
	}

	/**
	 * Prints the llms.txt guide in its section of the general settings: the very form of the drawer of the Connections screen (the same fields, operation, nonce, revision and service call) with its
	 * preview and download, printed outside every other form and without the drawer. Each form carries the section it stands in, so that its request returns there with its notice. It asks the
	 * connections permission, as the drawer does, and says so when it is not held; brand sampling stays on the Connections screen.
	 */
	public function render_general(): void {
		if ( true !== ( $this->can )() ) {
			Ui::state( 'locked', __( 'You are not allowed to manage the llms.txt guide', 'magnero-seo' ), __( 'It is managed with the connections permission. Ask an administrator for access.', 'magnero-seo' ), '', '', true );

			return;
		}

		$snapshot = null === $this->visibility ? null : $this->visibility->management->snapshot();

		if ( null === $snapshot ) {
			Ui::state( 'locked', __( 'The llms.txt guide is not available on this site', 'magnero-seo' ), '', '', '', true );

			return;
		}

		$previous      = $this->section;
		$this->section = 'llms';

		// The section is given back as it was found even when a part of the printing throws, so that a later form of the Connections screen never carries the return field of this section.
		try {
			$this->render_notice( 'guide', 'guide' === $this->result_layer() ? 'guide' : '' );

			if ( in_array( $snapshot['state'], array( 'newer', 'invalid', 'unavailable' ), true ) ) {
				echo '<div class="notice notice-error inline"><p>' . esc_html( self::message( Result::BLOCKED ) ) . '</p></div>';
			} else {
				if ( true !== $snapshot['enabled'] ) {
					echo '<p class="magneroseo-note" data-state="warning">' . esc_html__( 'This section is off: the guide is saved but not served until you switch it on in the form below.', 'magnero-seo' ) . '</p>';
				}

				echo '<div class="magneroseo-card"><p>' . esc_html__( 'A short Markdown page at the root of your site that names the public pages you choose, for the systems that read such a file.', 'magnero-seo' ) . '</p>';
				$this->render_guide( $snapshot );
				echo '</div>';
			}
		} finally {
			$this->section = $previous;
		}
	}

	/**
	 * The form target: checks the capability, the operation and its nonce, then makes the one change and goes back to the screen.
	 */
	public function handle(): void {
		if ( true !== ( $this->can )() ) {
			wp_die( esc_html__( 'You are not allowed to manage the AI settings.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		// A nonce in the address of a GET must never be enough: only a posted form runs.
		if ( ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' !== $_SERVER['REQUEST_METHOD'] ) || ( ! isset( $_SERVER['REQUEST_METHOD'] ) && array() === $_POST ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Method check precedes nonce verification.
			wp_die( esc_html__( 'Only POST requests are accepted.', 'magnero-seo' ), '', array( 'response' => 405 ) );
		}

		$operation = $this->posted_operation();

		if ( null === $operation ) {
			wp_die( esc_html__( 'The link you followed has expired.', 'magnero-seo' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::NONCE_PREFIX . $operation );

		$input    = $this->posted_fields( $operation );
		$revision = $this->posted_number( 'revision', $operation );
		$confirm  = isset( $input['confirm'] );

		if ( 'llms_download' === $operation ) {
			$this->download();

			return;
		}

		$result = $this->dispatch( $operation, $input, $revision, $confirm );

		$this->back( $result, $operation );
	}

	/**
	 * Makes the one change an operation names.
	 *
	 * @param string                  $operation The operation.
	 * @param array<array-key, mixed> $input     The posted fields.
	 * @param int                     $revision  The revision the form was built from.
	 * @param bool                    $confirm   Whether the confirmation box was ticked.
	 */
	private function dispatch( string $operation, array $input, int $revision, bool $confirm ): Result {
		$ai          = $this->ai->management;
		$suggestions = $this->ai->suggestions;
		$unconfirmed = new Result( Result::INVALID, 'confirm' );
		$digest      = $this->text_of( $input, 'digest' );
		$ceiling     = $this->number_of( $input, 'ceiling' );

		if ( in_array( $operation, array( 'llms', 'llms_preview', 'sampling', 'sample_preview', 'sample_run', 'sample_forget', 'samples_clear' ), true ) ) {
			return $this->dispatch_visibility( $operation, $input, $revision, $confirm );
		}

		return match ( $operation ) {
			'settings' => $ai->configure( isset( $input['enabled'] ), $this->text_of( $input, 'model' ), $this->number_of( $input, 'max_tokens' ), $this->types_of( $input ), $this->number_of( $input, 'retention' ), $revision, self::images_choice( $input ) ),
			'key_save' => $ai->key_save( $this->text_of( $input, 'key' ), $revision ),
			'key_remove' => $confirm ? $ai->key_remove( $revision ) : $unconfirmed,
			'key_discard' => $ai->key_discard( $revision, $confirm ),
			'budget' => $ai->set_budget( $this->number_of( $input, 'day' ), $this->number_of( $input, 'month' ), $revision ),
			'prices' => $ai->set_prices( $this->text_of( $input, 'input' ), $this->text_of( $input, 'output' ), $revision ),
			'preview' => $suggestions->preview( $this->text_of( $input, 'kind' ), $this->number_of( $input, 'post' ) ),
			'run' => $confirm ? self::run_preview( $suggestions, $input, $this->number_of( $input, 'preview' ), $digest, $ceiling ) : $unconfirmed,
			'batch_preview' => $suggestions->batch_prepare( $this->text_of( $input, 'kind' ), self::parse_generation_ids( $this->text_of( $input, 'ids' ) ) ),
			'batch_consent' => $confirm ? self::consent_batch( $suggestions, $input, $this->number_of( $input, 'batch' ), $digest, $ceiling ) : $unconfirmed,
			'batch_run' => $confirm ? $suggestions->batch_run( $this->number_of( $input, 'batch' ) ) : $unconfirmed,
			'batch_cancel' => $confirm && self::batch_confirmed( $input ) ? $suggestions->batch_cancel( $this->number_of( $input, 'batch' ) ) : $unconfirmed,
			'approve' => $confirm ? $suggestions->approve( $this->number_of( $input, 'draft' ), $digest ) : $unconfirmed,
			'approve_batch' => self::approve_batch( $this->ai, $input ),
			default => $suggestions->reject( $this->number_of( $input, 'draft' ) ),
		};
	}

	/**
	 * Makes the one change an operation of the visibility family names.
	 *
	 * @param string                  $operation The operation.
	 * @param array<array-key, mixed> $input     The posted fields.
	 * @param int                     $revision  The revision the form was built from.
	 * @param bool                    $confirm   Whether the confirmation box was ticked.
	 */
	private function dispatch_visibility( string $operation, array $input, int $revision, bool $confirm ): Result {
		if ( null === $this->visibility ) {
			return new Result( Result::UNAVAILABLE, 'not_wired' );
		}

		$management  = $this->visibility->management;
		$sampling    = $this->visibility->sampling;
		$unconfirmed = new Result( Result::INVALID, 'confirm' );

		if ( 'llms' === $operation ) {
			return $management->set_llms( isset( $input['llms_enabled'] ), $this->text_of( $input, 'title' ), $this->text_of( $input, 'summary' ), self::parse_groups( $this->text_of( $input, 'groups' ) ), $revision, isset( $input['enabled'] ) );
		}

		return match ( $operation ) {
			'llms_preview' => new Result( Result::OK, '', 0, array( 'guide' => 1 ) ),
			'sampling' => $management->set_sampling( self::parse_lines( $this->text_of( $input, 'brands' ) ), self::parse_lines( $this->text_of( $input, 'prompts' ) ), $this->number_of( $input, 'max_tokens' ), $this->number_of( $input, 'retention' ), $revision ),
			'sample_preview' => $sampling->preview( $this->number_of( $input, 'prompt' ) ),
			'sample_run' => $confirm ? $sampling->run( $this->number_of( $input, 'preview' ), $this->text_of( $input, 'digest' ), $this->number_of( $input, 'ceiling' ) ) : $unconfirmed,
			'sample_forget' => $confirm ? $sampling->forget( $this->number_of( $input, 'sample' ) ) : $unconfirmed,
			default => $confirm ? $sampling->clear() : $unconfirmed,
		};
	}

	/**
	 * Sends the guide as a download: the very text the endpoint would serve now, or a refusal that says why there is none.
	 */
	private function download(): void {
		$guide = null === $this->visibility ? null : $this->visibility->management->llms_download();

		if ( null === $guide || 'ok' !== $guide['state'] ) {
			wp_die( esc_html__( 'There is no guide to download: it cannot be made right now (it is off, has no public page to name, or the site is not public). Open the preview to see why.', 'magnero-seo' ), '', array( 'response' => 409 ) );
		}

		nocache_headers();
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="llms.txt"' );
		header( 'X-Content-Type-Options: nosniff' );

		echo $guide['text']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A text/plain llms.txt attachment with nosniff, never a page: HTML escaping would rewrite "&" in its URLs.

		exit;
	}

	/**
	 * The lines of a typed list: one text for each non-empty line, trimmed.
	 *
	 * @param string $text The typed text.
	 * @return list<string>
	 */
	public static function parse_lines( string $text ): array {
		$lines = array();
		$split = preg_split( '/\R/u', $text );

		foreach ( false === $split ? array() : $split as $line ) {
			$line = trim( $line );

			if ( '' !== $line ) {
				$lines[] = $line;
			}
		}

		return $lines;
	}

	/**
	 * The rows a person ticked for the batch approval, read strictly: a list of one to the batch bound of texts "draft:digest" (a plain whole draft number up to the largest integer, then 64 lower case hexadecimal
	 * characters), each draft once. Anything else (a missing, malformed, repeated, extra or too many row) makes the whole selection null; nothing is dropped, cut, fixed or coerced.
	 *
	 * @param mixed $selected The posted rows.
	 * @return list<array{draft: int, digest: string}>|null
	 */
	public static function parse_batch( mixed $selected ): ?array {
		if ( ! is_array( $selected ) || ! array_is_list( $selected ) || array() === $selected || count( $selected ) > Limits::BATCH_ITEMS ) {
			return null;
		}

		$items = array();
		$seen  = array();

		foreach ( $selected as $row ) {
			if ( ! is_string( $row ) || 1 !== preg_match( '/\A([1-9][0-9]{0,9}):([0-9a-f]{64})\z/D', $row, $found ) ) {
				return null;
			}

			$draft = (int) $found[1];

			if ( $draft > 2147483647 || isset( $seen[ $draft ] ) ) {
				return null;
			}

			$seen[ $draft ] = true;
			$items[]        = array(
				'draft'  => $draft,
				'digest' => $found[2],
			);
		}

		return $items;
	}

	/**
	 * Whether the form carries the explicit confirmation of the batch approval: the box ticked with its one value. A missing, empty, false or array value is not a consent.
	 *
	 * @param array<array-key, mixed> $input The posted fields.
	 */
	public static function batch_confirmed( array $input ): bool {
		return '1' === ( $input['confirm'] ?? null );
	}

	/**
	 * The explicit choice of the images switch the settings form made, null when the form did not carry it (a form that was built without the choice, or replayed without it, keeps the stored choice). The form always
	 * prints the hidden marker beside the box, so an unticked box is an explicit "off", never a missing field.
	 *
	 * @param array<array-key, mixed> $input The posted fields.
	 */
	public static function images_choice( array $input ): ?bool {
		return '1' === ( $input['images_choice'] ?? null ) ? '1' === ( $input['images'] ?? null ) : null;
	}

	/**
	 * The run of a previewed suggestion. A text preview keeps the three old arguments. A form that carries an image digest needs its own box ticked (the acknowledgment of those pixels is never the generic
	 * confirmation) and a digest of 64 lower case hexadecimal characters; anything else refuses before the service is asked.
	 *
	 * @param Suggestions             $suggestions The suggestions.
	 * @param array<array-key, mixed> $input       The posted fields.
	 * @param int                     $preview     The preview.
	 * @param string                  $digest      The digest the person was shown.
	 * @param int                     $ceiling     The ceiling the person was shown.
	 */
	public static function run_preview( Suggestions $suggestions, array $input, int $preview, string $digest, int $ceiling ): Result {
		if ( ! array_key_exists( 'image_digest', $input ) ) {
			return $suggestions->run( $preview, $digest, $ceiling );
		}

		if ( '1' !== ( $input['image_ack'] ?? null ) ) {
			return new Result( Result::INVALID, 'image_ack' );
		}

		$image = $input['image_digest'];

		if ( ! is_string( $image ) || 1 !== preg_match( '/\A[0-9a-f]{64}\z/D', $image ) ) {
			return new Result( Result::INVALID, 'image_digest' );
		}

		return $suggestions->run( $preview, $digest, $ceiling, $image );
	}

	/**
	 * The consent to a batch. A batch of text keeps the three old arguments; a form that carries acknowledged images hands them over strictly and in order, and one that is not strict never reaches the service.
	 *
	 * @param Suggestions             $suggestions The suggestions.
	 * @param array<array-key, mixed> $input       The posted fields.
	 * @param int                     $batch       The batch.
	 * @param string                  $digest      The digest the person was shown.
	 * @param int                     $ceiling     The ceiling the person was shown.
	 */
	public static function consent_batch( Suggestions $suggestions, array $input, int $batch, string $digest, int $ceiling ): Result {
		if ( ! array_key_exists( 'image_reviews', $input ) ) {
			return $suggestions->batch_consent( $batch, $digest, $ceiling );
		}

		$rows = self::parse_image_reviews( $input['image_reviews'] );

		if ( null === $rows ) {
			return new Result( Result::INVALID, 'image_reviews' );
		}

		return $suggestions->batch_consent( $batch, $digest, $ceiling, $rows );
	}

	/**
	 * The acknowledgments of a batch of images as the consent form posts them, read strictly: a list of one to the size of a generation job of texts "preview:image_digest" (a plain positive whole preview number up to the
	 * largest integer, then 64 lower case hexadecimal characters), each preview once. Anything else makes the whole list null; nothing is dropped, cut, fixed or coerced. The order is kept: it is the order of the batch.
	 *
	 * @param mixed $selected The posted rows.
	 * @return list<array{preview: int, image_digest: string}>|null
	 */
	public static function parse_image_reviews( mixed $selected ): ?array {
		if ( ! is_array( $selected ) || ! array_is_list( $selected ) || array() === $selected || count( $selected ) > Limits::GENERATION_ITEMS ) {
			return null;
		}

		$rows = array();
		$seen = array();

		foreach ( $selected as $row ) {
			$found = is_string( $row ) ? self::parse_identity( $row ) : null;

			if ( null === $found || isset( $seen[ $found['preview'] ] ) ) {
				return null;
			}

			$seen[ $found['preview'] ] = true;
			$rows[]                    = $found;
		}

		return $rows;
	}

	/**
	 * One identity of an image, "preview:image_digest", read strictly.
	 *
	 * @param string $text The text.
	 * @return array{preview: int, image_digest: string}|null
	 */
	public static function parse_identity( string $text ): ?array {
		if ( 1 !== preg_match( '/\A([1-9][0-9]{0,9}):([0-9a-f]{64})\z/D', $text, $found ) || (int) $found[1] > 2147483647 ) {
			return null;
		}

		return array(
			'preview'      => (int) $found[1],
			'image_digest' => $found[2],
		);
	}

	/**
	 * The acknowledgments a review step carries, read strictly: texts "page:preview:image_digest", the page from 1 to the number of members, each page once and each preview once. An empty list is valid (nothing acknowledged yet);
	 * anything else makes the whole list null, which restarts the review. The result is keyed by page.
	 *
	 * @param mixed $selected The posted rows.
	 * @param int   $total    The number of members of the batch.
	 * @return array<int, array{preview: int, image_digest: string}>|null
	 */
	public static function parse_review_rows( mixed $selected, int $total ): ?array {
		if ( null === $selected ) {
			return array();
		}

		if ( ! is_array( $selected ) || ! array_is_list( $selected ) || count( $selected ) > $total || $total > Limits::GENERATION_ITEMS ) {
			return null;
		}

		$rows     = array();
		$previews = array();

		foreach ( $selected as $row ) {
			if ( ! is_string( $row ) || 1 !== preg_match( '/\A([1-9][0-9]{0,2}):(.+)\z/D', $row, $found ) ) {
				return null;
			}

			$page     = (int) $found[1];
			$identity = self::parse_identity( $found[2] );

			if ( $page > $total || null === $identity || isset( $rows[ $page ] ) || isset( $previews[ $identity['preview'] ] ) ) {
				return null;
			}

			$previews[ $identity['preview'] ] = true;
			$rows[ $page ]                    = $identity;
		}

		return $rows;
	}

	/**
	 * The rows for the consent form of a reviewed batch: one for each member, in the order of the batch, or null while any page is missing (a summary of metadata never makes a row).
	 *
	 * @param array<int, array{preview: int, image_digest: string}> $rows  The acknowledgments, keyed by page.
	 * @param int                                                   $total The number of members of the batch.
	 * @return list<array{preview: int, image_digest: string}>|null
	 */
	public static function complete_reviews( array $rows, int $total ): ?array {
		$list = array();

		for ( $page = 1; $page <= $total; ++$page ) {
			if ( ! isset( $rows[ $page ] ) ) {
				return null;
			}

			$list[] = $rows[ $page ];
		}

		return $total > 0 ? $list : null;
	}

	/**
	 * Whether the batch approval is wired on this site (without it the screen shows no control for it).
	 *
	 * @param AiServices $ai The AI services.
	 */
	public static function batch_available( AiServices $ai ): bool {
		return null !== $ai->batch;
	}

	/**
	 * The posted texts "draft:digest" of a read group selection, in the order read (the form of the group posts exactly what the journal holds).
	 *
	 * @param list<array{draft: int, digest: string}> $items The rows of the original selection.
	 * @return list<string>
	 */
	public static function batch_selected( array $items ): array {
		$values = array();

		foreach ( $items as $row ) {
			$values[] = $row['draft'] . ':' . $row['digest'];
		}

		return $values;
	}

	/**
	 * What the screen may show for a draft that claims an operation: "group" (the whole original selection of a batch approval was read, nothing was written), "single" (the operation is proven to be a one-draft
	 * approval) or "closed" (anything else: no control, only fixed words). A read creates, claims and writes nothing.
	 *
	 * @param AiServices $ai        The AI services.
	 * @param string     $operation The operation identifier of the claim.
	 * @return array{mode: string, operation: string, items: list<array{draft: int, digest: string}>}
	 */
	public static function batch_group( AiServices $ai, string $operation ): array {
		$closed = array(
			'mode'      => 'closed',
			'operation' => $operation,
			'items'     => array(),
		);

		if ( null === $ai->batch ) {
			return $closed;
		}

		$result = $ai->batch->recovery_selection( $operation );

		if ( Result::UNAVAILABLE === $result->code && 'not_batch' === $result->detail ) {
			$closed['mode'] = 'single';

			return $closed;
		}

		$items = $result->ok() ? self::parse_batch( self::batch_rows( $result->data['items'] ?? null ) ) : null;

		if ( null === $items || ( $result->data['operation'] ?? null ) !== $operation ) {
			return $closed;
		}

		return array(
			'mode'      => 'group',
			'operation' => $operation,
			'items'     => $items,
		);
	}

	/**
	 * The "draft:digest" texts of rows of an answer, or null when it is not a list of such rows (so the strict parser refuses it).
	 *
	 * @param mixed $items The rows of an answer.
	 * @return list<string>|null
	 */
	private static function batch_rows( mixed $items ): ?array {
		if ( ! is_array( $items ) || ! array_is_list( $items ) ) {
			return null;
		}

		$texts = array();

		foreach ( $items as $row ) {
			if ( ! is_array( $row ) || ! is_int( $row['draft'] ?? null ) || ! is_string( $row['digest'] ?? null ) ) {
				return null;
			}

			$texts[] = $row['draft'] . ':' . $row['digest'];
		}

		return $texts;
	}

	/**
	 * The batch approval of the ticked rows: ONE call of the shared service for the whole selection (never one approval per draft). Not wired answers unavailable; no explicit confirmation or a selection that is not
	 * strict never reaches the service.
	 *
	 * @param AiServices              $ai    The AI services.
	 * @param array<array-key, mixed> $input The posted fields.
	 */
	public static function approve_batch( AiServices $ai, array $input ): Result {
		if ( null === $ai->batch ) {
			return new Result( Result::UNAVAILABLE, 'not_wired' );
		}

		if ( ! self::batch_confirmed( $input ) ) {
			return new Result( Result::INVALID, 'confirm' );
		}

		$items = self::parse_batch( $input['selected'] ?? null );

		if ( null === $items ) {
			return new Result( Result::INVALID, 'items' );
		}

		return $ai->batch->approve( $items, true );
	}

	/**
	 * The class of an answer of the batch approval, as a fixed word: done (this call recorded results), repeat (it only read an earlier approval back), noop, busy, partial, unrecorded (written, results not recorded),
	 * uncertain, failed (nothing written) or refused (the answer is one of the usual refusals).
	 *
	 * @param Result $result What the batch approval answered.
	 */
	private static function batch_outcome( Result $result ): string {
		$written = $result->data['written'] ?? '';

		return match ( $result->code ) {
			Result::OK => match ( true ) {
				( $result->data['unchanged'] ?? 0 ) > 0 && 0 === ( $result->data['processed'] ?? 0 ) => 'checked_repeat',
				( $result->data['unchanged'] ?? 0 ) > 0 && ( $result->data['applied'] ?? 0 ) > 0 => 'mixed',
				( $result->data['unchanged'] ?? 0 ) > 0 => 'same',
				0 === ( $result->data['processed'] ?? 0 ) => 'repeat',
				default => 'done',
			},
			Result::NOTHING => 'applying' === $result->detail ? 'busy' : 'noop',
			Result::FAILED => match ( true ) {
				'partial' === $result->detail => 'no' === $written ? 'partial_unwritten' : 'partial',
				'applied_not_recorded' === $result->detail => 'unrecorded',
				'unchanged_not_recorded' === $result->detail => 'unchanged_unrecorded',
				'no' === $written => 'failed',
				default => 'uncertain',
			},
			default => 'refused',
		};
	}

	/**
	 * The fixed words of a class of answer of the batch approval.
	 *
	 * @param string $outcome The class (batch_outcome()).
	 */
	private static function batch_text( string $outcome ): string {
		return match ( $outcome ) {
			'same' => __( 'The selected suggestions already match the saved values. Nothing was written.', 'magnero-seo' ),
			'mixed' => __( 'Changed suggestions were written; matching suggestions needed no change.', 'magnero-seo' ),
			'checked_repeat' => __( 'This approval was already recorded. Nothing new was written.', 'magnero-seo' ),
			'unchanged_unrecorded' => __( 'Nothing was written, but the matching results could not be recorded. Check the drafts and the operation before trying again.', 'magnero-seo' ),
			'done' => __( 'The ticked suggestions were written to their pages in one operation.', 'magnero-seo' ),
			'repeat' => __( 'These suggestions were already written by an earlier approval. Nothing new was written.', 'magnero-seo' ),
			'noop' => __( 'Nothing was written. Check the state and saved values of the selected drafts before approving them again.', 'magnero-seo' ),
			'busy' => __( 'An approval of these drafts is still running. Nothing new was started. Wait a moment and check the drafts again.', 'magnero-seo' ),
			'partial' => __( 'Only some of the ticked suggestions were written. The others were left as they were. Check the state of each draft below.', 'magnero-seo' ),
			'partial_unwritten' => __( 'Some matching suggestions were recorded without changing content. Other suggestions still need review.', 'magnero-seo' ),
			'unrecorded' => __( 'The pages were written, but the result could not be recorded on the drafts. Check the drafts below before trying again.', 'magnero-seo' ),
			'failed' => __( 'The approval could not be completed and nothing was written.', 'magnero-seo' ),
			'uncertain' => __( 'The result of this approval could not be confirmed. Some pages may already be changed. Check the drafts and the operation before trying again.', 'magnero-seo' ),
			default => '',
		};
	}

	/**
	 * The sentence for an answer of the batch approval: fixed words, never a value, an address, an exception or an identifier of the answer.
	 *
	 * @param Result $result What the batch approval answered.
	 */
	public static function batch_message( Result $result ): string {
		$outcome = self::batch_outcome( $result );

		return 'refused' === $outcome ? self::message( $result->code, $result->detail ) : self::batch_text( $outcome );
	}

	/**
	 * The code of a refusal as it may travel: one of the known codes of the answer, else a fixed word. A raw code never travels.
	 *
	 * @param string $code The code of the answer.
	 */
	private static function batch_known_code( string $code ): string {
		return in_array(
			$code,
			array(
				Result::FORBIDDEN,
				Result::DISABLED,
				Result::INVALID,
				Result::STALE,
				Result::BLOCKED,
				Result::LOCKED,
				Result::NOT_FOUND,
				Result::NOTHING,
				Result::BUDGET,
				Result::CONSENT,
				Result::UNAVAILABLE,
				Result::PROVIDER,
				Result::FAILED,
			),
			true
		) ? $code : 'unknown';
	}

	/**
	 * Whether the detail of a refusal is one of the fixed words of the shared batch approval (or a known word of the operation engine). A raw detail never travels.
	 *
	 * @param string $detail The detail of the answer.
	 */
	private static function batch_known_detail( string $detail ): bool {
		return in_array(
			$detail,
			array(
				'applier_unavailable',
				'applied_not_recorded',
				'unchanged_not_recorded',
				'applying',
				'confirm',
				'content',
				'conflict',
				'digest',
				'disabled',
				'draft',
				'expired',
				'invalid',
				'items',
				'model',
				'needs_reconciliation',
				'newer',
				'no_change',
				'not_confirmed',
				'not_wired',
				'operation_changed',
				'partial',
				'pending',
				'preparation_failed',
				'prompt',
				'read_failed',
				'revision',
				'selection',
				'settings',
				'state',
				'unavailable',
			),
			true
		) || Code::is_known( $detail );
	}

	/**
	 * The words that travel in the address after a batch approval: the class of the answer (or the refusal and its detail word), the fixed audit warning words and the operation reference only when it is a valid
	 * operation slot identifier.
	 *
	 * @param Result $result What the batch approval answered.
	 * @return array<string, string>
	 */
	public static function batch_query( Result $result ): array {
		$args     = array();
		$warnings = $result->data['warnings'] ?? array();
		$warnings = is_array( $warnings ) ? ApplyResult::known_warnings( $warnings ) : array();
		$outcome  = self::batch_outcome( $result );
		$op       = $result->data['operation'] ?? '';

		if ( array() !== $warnings ) {
			$args[ self::WARNINGS ] = implode( ',', $warnings );
		}

		if ( 'refused' === $outcome ) {
			$args[ self::ERROR ] = self::batch_known_code( $result->code );

			if ( self::batch_known_detail( $result->detail ) ) {
				$args[ self::DETAIL ] = $result->detail;
			}
		} else {
			$args[ self::BATCH ] = $outcome;
		}

		if ( is_string( $op ) && null !== Operation::slot_of( $op ) ) {
			$args[ self::BATCH_OP ] = $op;
		}

		return $args;
	}

	/**
	 * The numbers of a list of post IDs typed by a person: every run of digits separated by commas, semicolons or white space that is a plain positive whole number, each once, at most one more than the batch bound (so that a
	 * list that is too long is refused, never cut).
	 *
	 * @param string $text The typed text.
	 * @return list<int>
	 */
	public static function parse_ids( string $text ): array {
		$ids   = array();
		$seen  = array();
		$split = preg_split( '/[\s,;]+/', trim( $text ), -1, PREG_SPLIT_NO_EMPTY );

		foreach ( false === $split ? array() : $split as $part ) {
			if ( 1 !== preg_match( '/\A[1-9][0-9]{0,14}\z/', $part ) ) {
				continue;
			}

			$id = (int) $part;

			if ( ! isset( $seen[ $id ] ) ) {
				$seen[ $id ] = true;
				$ids[]       = $id;
			}

			if ( count( $ids ) > Limits::BATCH_ITEMS ) {
				break;
			}
		}

		return $ids;
	}

	/**
	 * Reads a generation selection exactly; one overflow ID is retained for explicit refusal.
	 *
	 * @param string $text The typed IDs.
	 * @return list<int>
	 */
	public static function parse_generation_ids( string $text ): array {
		$ids   = array();
		$split = preg_split( '/[\s,;]+/', trim( $text ), -1, PREG_SPLIT_NO_EMPTY );
		foreach ( false === $split ? array() : $split as $part ) {
			if ( 1 !== preg_match( '/\A[1-9][0-9]{0,9}\z/', $part ) || (int) $part > 2147483647 || in_array( (int) $part, $ids, true ) ) {
				return array();
			}
			$ids[] = (int) $part;
			if ( count( $ids ) > Limits::GENERATION_ITEMS ) {
				break;
			}
		}
		return $ids;
	}

	/**
	 * Reads explicit post IDs for an llms.txt group strictly up to VisibilityLimits::GROUP_IDS; one overflow ID is retained for explicit refusal and any invalid or duplicate token returns an empty list so Group::make() refuses it.
	 *
	 * @param string $text The typed IDs.
	 * @return list<int>
	 */
	private static function parse_group_ids( string $text ): array {
		$ids   = array();
		$seen  = array();
		$split = preg_split( '/[\s,;]+/', trim( $text ), -1, PREG_SPLIT_NO_EMPTY );

		foreach ( false === $split ? array() : $split as $part ) {
			if ( 1 !== preg_match( '/\A[1-9][0-9]{0,9}\z/', $part ) ) {
				return array();
			}

			$id = (int) $part;

			if ( $id > 2147483647 || isset( $seen[ $id ] ) ) {
				return array();
			}

			$seen[ $id ] = true;
			$ids[]       = $id;

			if ( count( $ids ) > VisibilityLimits::GROUP_IDS ) {
				break;
			}
		}

		return $ids;
	}

	/**
	 * The groups of the guide as they are typed: one group a line, "name :: ids :: 12, 15, 20" for an explicit list of posts and "name :: type :: post :: 20" for the first pages of a post type. A line that is not one of
	 * these is kept as a group that the service refuses, so that nothing is silently dropped.
	 *
	 * @param string $text The typed text.
	 * @return list<array<string, mixed>>
	 */
	public static function parse_groups( string $text ): array {
		$groups = array();

		foreach ( self::parse_lines( $text ) as $line ) {
			$parts = array_map( 'trim', explode( '::', $line ) );
			$title = $parts[0];
			$kind  = $parts[1] ?? '';

			if ( Group::IDS === $kind ) {
				$groups[] = array(
					'title' => $title,
					'kind'  => Group::IDS,
					'ids'   => self::parse_group_ids( $parts[2] ?? '' ),
				);

				continue;
			}

			$groups[] = array(
				'title' => $title,
				'kind'  => Group::TYPE === $kind ? Group::TYPE : $kind,
				'type'  => $parts[2] ?? '',
				'limit' => 1 === preg_match( '/\A[1-9][0-9]{0,3}\z/', $parts[3] ?? '' ) ? (int) $parts[3] : 0,
			);
		}

		return $groups;
	}

	/**
	 * The settings of the suggestions: the switch, the model, the ceiling of an answer, the post types and the days a draft is kept.
	 *
	 * @param array<string, mixed> $snapshot What the management gave.
	 */
	private function render_settings( array $snapshot ): void {
		$types = get_post_types( array( 'public' => true ), 'objects' );

		echo '<section class="magneroseo-layer-section" id="magneroseo-ai-settings-section"><h4>' . esc_html__( 'Settings', 'magnero-seo' ) . '</h4>';
		echo '<form id="magneroseo-ai-settings-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( 'settings', (int) $snapshot['revision'] );
		echo '<p><label class="magneroseo-toggle-label" for="magneroseo-ai-enabled"><input type="checkbox" id="magneroseo-ai-enabled" name="' . esc_attr( self::FIELD . '[enabled]' ) . '" value="1"' . checked( true === $snapshot['enabled'], true, false ) . ' /> ' . esc_html__( 'Switch the AI suggestions on', 'magnero-seo' ) . '</label></p>';
		echo '<p><label for="magneroseo-ai-model">' . esc_html__( 'Model', 'magnero-seo' ) . '</label> <select id="magneroseo-ai-model" name="' . esc_attr( self::FIELD . '[model]' ) . '"><option value="">' . esc_html__( 'None chosen', 'magnero-seo' ) . '</option>';

		foreach ( $snapshot['model']['options'] as $option ) {
			echo '<option value="' . esc_attr( $option['id'] ) . '"' . selected( $snapshot['model']['id'], $option['id'], false ) . '>' . esc_html( $option['id'] ) . '</option>';
		}

		echo '</select></p>';
		echo '<p><label for="magneroseo-ai-max-tokens">' . esc_html__( 'Most tokens of an answer', 'magnero-seo' ) . '</label> <input type="number" id="magneroseo-ai-max-tokens" name="' . esc_attr( self::FIELD . '[max_tokens]' ) . '" value="' . esc_attr( (string) $snapshot['answer']['max_tokens'] ) . '" min="' . esc_attr( (string) $snapshot['answer']['min'] ) . '" max="' . esc_attr( (string) $snapshot['answer']['max'] ) . '" class="small-text" /></p>';
		echo '<fieldset><legend>' . esc_html__( 'Post types whose pages may be sent', 'magnero-seo' ) . '</legend>';

		foreach ( $types as $name => $object ) {
			if ( 'attachment' === $name ) {
				continue;
			}

			echo '<p><label><input type="checkbox" name="' . esc_attr( self::FIELD . '[types][]' ) . '" value="' . esc_attr( (string) $name ) . '"' . checked( in_array( $name, $snapshot['types'], true ), true, false ) . ' /> ' . esc_html( (string) $object->labels->name ) . '</label></p>';
		}

		echo '</fieldset>';

		$images = $snapshot['images'] ?? null;

		if ( is_array( $images ) ) {
			echo '<fieldset id="magneroseo-ai-images"><legend>' . esc_html__( 'Images', 'magnero-seo' ) . '</legend>';
			echo '<input type="hidden" name="' . esc_attr( self::FIELD . '[images_choice]' ) . '" value="1" />';
			echo '<p><label class="magneroseo-toggle-label" for="magneroseo-ai-images-enabled"><input type="checkbox" id="magneroseo-ai-images-enabled" name="' . esc_attr( self::FIELD . '[images]' ) . '" value="1"' . checked( true === ( $images['enabled'] ?? false ), true, false ) . ' /> ' . esc_html__( 'Allow images to be sent to Anthropic', 'magnero-seo' ) . '</label></p>';
			echo '<p><label><input type="checkbox" name="' . esc_attr( self::FIELD . '[types][]' ) . '" value="attachment"' . checked( in_array( 'attachment', (array) $snapshot['types'], true ), true, false ) . ' /> ' . esc_html__( 'Also allow images that are not attached to any page (unattached media)', 'magnero-seo' ) . '</label></p>';
			echo '<p class="magneroseo-note">' . esc_html__( 'Suggesting the alternative text of an image sends the image itself, not only text, so it is a separate choice: it is off until you switch it on, switching the AI suggestions on does not imply it, and each image is shown to you in full before you agree to send it. An image that belongs to a page follows the page types chosen above; an image that belongs to no page is used only when the box above for unattached media is ticked. Only public images that you may edit can be used.', 'magnero-seo' ) . '</p>';

			if ( true !== ( $images['available'] ?? false ) ) {
				echo '<p class="magneroseo-note">' . esc_html__( 'Image suggestions are currently unavailable. Your image preference is saved.', 'magnero-seo' ) . '</p>';
			}

			echo '</fieldset>';
		}
		echo '<p><label for="magneroseo-ai-retention">' . esc_html__( 'Days a draft is kept', 'magnero-seo' ) . '</label> <input type="number" id="magneroseo-ai-retention" name="' . esc_attr( self::FIELD . '[retention]' ) . '" value="' . esc_attr( (string) $snapshot['retention'] ) . '" min="' . esc_attr( (string) $snapshot['limits']['retention'][0] ) . '" max="' . esc_attr( (string) $snapshot['limits']['retention'][1] ) . '" class="small-text" /></p>';

		if ( '' !== $snapshot['blocker'] && 'disabled' !== $snapshot['blocker'] ) {
			echo '<p class="magneroseo-note">' . esc_html( self::blocker_text( (string) $snapshot['blocker'] ) ) . '</p>';
		}

		echo '<p>';
		submit_button( __( 'Save', 'magnero-seo' ), 'secondary', 'submit', false, array( 'id' => 'magneroseo-ai-settings-submit' ) );
		echo '</p></form>';
		echo '<p class="magneroseo-note">' . esc_html__( 'What this build knows of the provider comes from its documentation as read on 13 October 2026 and has not been run against a real account: the first real call is the test. A key that belongs to several workspaces is not supported.', 'magnero-seo' ) . '</p></section>';
	}

	/**
	 * The key: its state and the forms that store or remove it.
	 *
	 * @param array<string, mixed> $snapshot What the management gave.
	 */
	private function render_key( array $snapshot ): void {
		$key      = (array) $snapshot['key'];
		$state    = (string) ( $key['state'] ?? 'not_stored' );
		$revision = (int) $snapshot['revision'];
		$badge    = match ( $state ) {
			'stored' => array( 'is-success', __( 'Stored', 'magnero-seo' ) ),
			'not_stored' => array( 'is-neutral', __( 'No key yet', 'magnero-seo' ) ),
			default => array( 'is-danger', __( 'Needs attention', 'magnero-seo' ) ),
		};

		echo '<section class="magneroseo-layer-section" id="magneroseo-ai-key-section"><h4>' . esc_html__( 'API key', 'magnero-seo' ) . ' <span class="magneroseo-badge ' . esc_attr( $badge[0] ) . '">' . esc_html( $badge[1] ) . '</span>';
		Ui::tip( __( 'Use an API key of your own Anthropic account (a Claude subscription is not an API key). The key is encrypted before it is stored, is never shown again and is used only for the two requests the preview shows.', 'magnero-seo' ), __( 'API key', 'magnero-seo' ), 'magneroseo-ai-key-about' );
		echo '</h4>';

		if ( 'locked' === $state ) {
			echo '<p class="magneroseo-note">' . esc_html( self::locked_text( (string) ( $key['vault'] ?? '' ) ) ) . '</p>';
		} elseif ( 'mismatch' === $state || 'unpaired' === $state ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'The stored key does not match the settings (a change did not finish). It is not used. Type the key again to repair it.', 'magnero-seo' ) . '</p>';
		}

		echo '<form id="magneroseo-ai-key-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( 'key_save', $revision );
		echo '<p><label for="magneroseo-ai-key">' . esc_html( 'stored' === $state ? __( 'Replace the key', 'magnero-seo' ) : __( 'API key', 'magnero-seo' ) ) . '</label> <input type="password" id="magneroseo-ai-key" name="' . esc_attr( self::FIELD . '[key]' ) . '" value="" autocomplete="off" class="regular-text" /></p>';
		echo '<p>';
		submit_button( __( 'Store the key', 'magnero-seo' ), 'secondary', 'submit', false, array( 'id' => 'magneroseo-ai-key-submit' ) );
		echo '</p></form>';

		if ( 'stored' === $state || 'mismatch' === $state || 'unpaired' === $state ) {
			echo '<form id="magneroseo-ai-key-remove-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			$this->hidden( 'key_remove', $revision );
			echo '<p><label><input type="checkbox" name="' . esc_attr( self::FIELD . '[confirm]' ) . '" value="1" /> ' . esc_html__( 'Remove the stored key (the AI suggestions are switched off with it)', 'magnero-seo' ) . '</label> ';
			submit_button( __( 'Remove the key', 'magnero-seo' ), 'delete', 'submit', false, array( 'id' => 'magneroseo-ai-key-remove-submit' ) );
			echo '</p></form>';
		}

		if ( 'locked' === $state ) {
			echo '<form id="magneroseo-ai-key-discard-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			$this->hidden( 'key_discard', $revision );
			echo '<p><label><input type="checkbox" name="' . esc_attr( self::FIELD . '[confirm]' ) . '" value="1" /> ' . esc_html__( 'Delete the unreadable key row (only when its encryption key is lost for good)', 'magnero-seo' ) . '</label> ';
			submit_button( __( 'Delete the unreadable key', 'magnero-seo' ), 'delete', 'submit', false, array( 'id' => 'magneroseo-ai-key-discard-submit' ) );
			echo '</p></form>';
		}

		echo '</section>';
	}

	/**
	 * The budget: what is used and what is left, and the forms for the caps and the typed prices.
	 *
	 * @param array<string, mixed> $snapshot What the management gave.
	 */
	private function render_budget( array $snapshot ): void {
		$budget   = (array) $snapshot['budget'];
		$revision = (int) $snapshot['revision'];

		echo '<section class="magneroseo-layer-section" id="magneroseo-ai-budget-section"><h4>' . esc_html__( 'Token budget', 'magnero-seo' );
		Ui::tip( __( 'The budget is counted in tokens, the unit the provider charges in. Before every call the most it can take is held here, and a call that does not fit is refused. A cap of 0 means that nothing may be spent: a new site spends nothing until you set one. A call whose result is not known (a timeout, an error) stays counted and is never treated as free.', 'magnero-seo' ), __( 'Token budget', 'magnero-seo' ), 'magneroseo-ai-budget-about' );
		echo '</h4>';

		foreach ( array(
			'day'   => __( 'Today (UTC)', 'magnero-seo' ),
			'month' => __( 'This month (UTC)', 'magnero-seo' ),
		) as $name => $label ) {
			$window = (array) ( $budget[ $name ] ?? array() );

			echo '<dl class="magneroseo-facts"><dt>' . esc_html( $label ) . '</dt><dd>' . esc_html(
				sprintf(
					/* translators: 1: cap, 2: used, 3: spent, 4: unknown, 5: room (tokens) */
					__( 'cap %1$s; used %2$s (spent %3$s, unknown %4$s); room %5$s', 'magnero-seo' ),
					number_format_i18n( (int) ( $window['cap'] ?? 0 ) ),
					number_format_i18n( (int) ( $window['used'] ?? 0 ) ),
					number_format_i18n( (int) ( $window['spent'] ?? 0 ) ),
					number_format_i18n( (int) ( $window['unknown'] ?? 0 ) ),
					number_format_i18n( (int) ( $window['room'] ?? 0 ) )
				)
			) . '</dd></dl>';
		}

		echo '<form id="magneroseo-ai-budget-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( 'budget', $revision );
		echo '<p><label for="magneroseo-ai-day">' . esc_html__( 'Tokens a day', 'magnero-seo' ) . '</label> <input type="number" id="magneroseo-ai-day" name="' . esc_attr( self::FIELD . '[day]' ) . '" value="' . esc_attr( (string) ( $budget['day']['cap'] ?? 0 ) ) . '" min="0" max="' . esc_attr( (string) $snapshot['limits']['cap_max'] ) . '" class="regular-text" /> ';
		echo '<label for="magneroseo-ai-month">' . esc_html__( 'Tokens a month', 'magnero-seo' ) . '</label> <input type="number" id="magneroseo-ai-month" name="' . esc_attr( self::FIELD . '[month]' ) . '" value="' . esc_attr( (string) ( $budget['month']['cap'] ?? 0 ) ) . '" min="0" max="' . esc_attr( (string) $snapshot['limits']['cap_max'] ) . '" class="regular-text" /></p>';
		echo '<p>';
		submit_button( __( 'Save the caps', 'magnero-seo' ), 'secondary', 'submit', false, array( 'id' => 'magneroseo-ai-budget-submit' ) );
		echo '</p></form>';

		$prices = (array) $snapshot['prices'];

		echo '<form id="magneroseo-ai-prices-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( 'prices', $revision );
		echo '<p class="magneroseo-note">' . esc_html__( 'Optional: type the dollars for a million input tokens and for a million output tokens from your own price list. The plugin knows no price; these only make an estimate of the worst case of a call, shown as an estimate, and never decide whether a call may be made.', 'magnero-seo' ) . '</p>';
		echo '<p><label for="magneroseo-ai-price-in">' . esc_html__( 'Input, dollars per million tokens', 'magnero-seo' ) . '</label> <input type="text" id="magneroseo-ai-price-in" name="' . esc_attr( self::FIELD . '[input]' ) . '" value="' . esc_attr( self::dollars( (int) ( $prices['input_micro'] ?? 0 ) ) ) . '" class="small-text" /> ';
		echo '<label for="magneroseo-ai-price-out">' . esc_html__( 'Output, dollars per million tokens', 'magnero-seo' ) . '</label> <input type="text" id="magneroseo-ai-price-out" name="' . esc_attr( self::FIELD . '[output]' ) . '" value="' . esc_attr( self::dollars( (int) ( $prices['output_micro'] ?? 0 ) ) ) . '" class="small-text" /></p>';
		echo '<p>';
		submit_button( __( 'Save the prices', 'magnero-seo' ), 'secondary', 'submit', false, array( 'id' => 'magneroseo-ai-prices-submit' ) );
		echo '</p></form></section>';
	}

	/**
	 * The suggestions: the form that makes a preview, the previews that wait (with the exact payload of the one that is open) and the batches.
	 */
	private function render_suggestions(): void {
		$status = $this->ai->suggestions->status();

		echo '<section class="magneroseo-layer-section" id="magneroseo-ai-suggest"><h4>' . esc_html__( 'Ask for a suggestion', 'magnero-seo' ) . '</h4>';

		if ( null === $status ) {
			echo '</section>';

			return;
		}

		if ( true !== $status['ready'] ) {
			echo '<p class="magneroseo-note">' . esc_html( self::blocker_text( (string) $status['blocker'] ) ) . '</p>';
			$lists = $this->ai->suggestions->drafts( 1 );
			if ( null !== $lists ) {
				$this->render_generation_batches( (array) $lists['batches'], false );
			}
			echo '</section>';
			return;
		}

		echo '<form id="magneroseo-ai-preview-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( 'preview', 0 );
		echo '<p><label for="magneroseo-ai-kind">' . esc_html__( 'Suggest', 'magnero-seo' ) . '</label> <select id="magneroseo-ai-kind" name="' . esc_attr( self::FIELD . '[kind]' ) . '">';

		foreach ( $status['kinds'] as $row ) {
			if ( true === $row['askable'] ) {
				echo '<option value="' . esc_attr( $row['kind'] ) . '">' . esc_html( self::kind_text( (string) $row['kind'] ) ) . '</option>';
			}
		}

		echo '</select> <label for="magneroseo-ai-post">' . esc_html__( 'for the page (or image) with the ID', 'magnero-seo' ) . '</label> <input type="number" id="magneroseo-ai-post" name="' . esc_attr( self::FIELD . '[post]' ) . '" value="" min="1" class="small-text" required="required" /></p>';
		echo '<p class="magneroseo-note">' . esc_html__( 'This only shows what would be sent. Nothing leaves your site and nothing is spent until you confirm on the next step.', 'magnero-seo' ) . '</p>';
		echo '<p class="magneroseo-note">' . esc_html( $this->image_note( $status ) ) . '</p>';
		echo '<p>';
		submit_button( __( 'Show what would be sent', 'magnero-seo' ), 'secondary', 'submit', false, array( 'id' => 'magneroseo-ai-preview-submit' ) );
		echo '</p></form>';

		echo '<form id="magneroseo-ai-batch-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( 'batch_preview', 0 );
		echo '<p><label for="magneroseo-ai-batch-kind">' . esc_html__( 'Several pages at once: suggest', 'magnero-seo' ) . '</label> <select id="magneroseo-ai-batch-kind" name="' . esc_attr( self::FIELD . '[kind]' ) . '">';

		foreach ( $status['kinds'] as $row ) {
			if ( true === $row['askable'] ) {
				echo '<option value="' . esc_attr( $row['kind'] ) . '">' . esc_html( self::kind_text( (string) $row['kind'] ) ) . '</option>';
			}
		}

		echo '</select> <label for="magneroseo-ai-batch-ids">' . esc_html( sprintf( /* translators: %d: most pages in a batch */ __( 'for these page IDs (at most %d)', 'magnero-seo' ), Limits::GENERATION_ITEMS ) ) . '</label> <input type="text" id="magneroseo-ai-batch-ids" name="' . esc_attr( self::FIELD . '[ids]' ) . '" value="" class="regular-text" /></p>';
		echo '<p>';
		submit_button( __( 'Show what would be sent', 'magnero-seo' ), 'secondary', 'submit', false, array( 'id' => 'magneroseo-ai-batch-submit' ) );
		echo '</p></form>';

		$lists = $this->ai->suggestions->drafts( 1 );

		if ( null !== $lists ) {
			$this->render_waiting( $lists );
		}

		echo '</section>';
	}

	/**
	 * The previews and the batches that wait for a consent, the exact payload of the one a link asked to see, and the forms that consent.
	 *
	 * @param array<string, mixed> $lists What the suggestions gave (drafts() of the first page).
	 */
	private function render_waiting( array $lists ): void {
		$show = $this->query_number( self::SHOW );

		foreach ( (array) $lists['previews'] as $preview ) {
			if ( 'open' !== ( $preview['state'] ?? 'open' ) ) {
				continue;
			}

			$open = (int) $preview['preview'] === $show;

			echo '<section class="magneroseo-layer-section" id="magneroseo-ai-preview-' . esc_attr( (string) $preview['preview'] ) . '"><h5>' . esc_html( sprintf( /* translators: 1: kind, 2: page ID */ __( '%1$s for page %2$d', 'magnero-seo' ), self::kind_text( (string) $preview['kind'] ), (int) $preview['object'] ) ) . '</h5>';
			echo '<p class="magneroseo-note">' . esc_html( sprintf( /* translators: 1: time, 2: tokens */ __( 'Waiting until %1$s. The most it can cost is %2$s tokens.', 'magnero-seo' ), self::time_text( (int) $preview['expires'] ), number_format_i18n( (int) $preview['ceiling'] ) ) ) . '</p>';

			if ( ! $open ) {
				echo '<p><a class="button" href="' . esc_url( add_query_arg( self::SHOW, (int) $preview['preview'], $this->layer_url( self::LAYER_WORKSPACE ) ) ) . '">' . esc_html__( 'Show the exact payload', 'magnero-seo' ) . '</a></p></section>';

				continue;
			}

			$shown = $this->ai->suggestions->show( (int) $preview['preview'] );

			if ( ! $shown->ok() ) {
				echo '<div class="notice notice-error inline"><p>' . esc_html( self::message( $shown->code, $shown->detail ) ) . '</p></div></section>';

				continue;
			}

			$this->render_payload( $shown->data );

			// An image preview shows the exact prepared image of this one preview. When it cannot be shown there is no form that could send it.
			$image_digest = null;

			if ( Kind::needs_image( (string) $preview['kind'] ) ) {
				$image_digest = $this->render_prepared_image( $this->ai->suggestions->image( (int) $preview['preview'], (string) $shown->data['digest'] ), (int) $preview['preview'], (string) $shown->data['digest'] );

				if ( null === $image_digest ) {
					echo '</section>';

					continue;
				}
			}

			echo '<form id="magneroseo-ai-run-form-' . esc_attr( (string) $preview['preview'] ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			$this->hidden( 'run', 0 );
			echo '<input type="hidden" name="' . esc_attr( self::FIELD . '[preview]' ) . '" value="' . esc_attr( (string) $preview['preview'] ) . '" /><input type="hidden" name="' . esc_attr( self::FIELD . '[digest]' ) . '" value="' . esc_attr( (string) $shown->data['digest'] ) . '" /><input type="hidden" name="' . esc_attr( self::FIELD . '[ceiling]' ) . '" value="' . esc_attr( (string) $shown->data['ceiling'] ) . '" />';

			if ( null !== $image_digest ) {
				echo '<input type="hidden" name="' . esc_attr( self::FIELD . '[image_digest]' ) . '" value="' . esc_attr( $image_digest ) . '" />';
				echo '<p><label><input type="checkbox" name="' . esc_attr( self::FIELD . '[image_ack]' ) . '" value="1" /> ' . esc_html__( 'I have looked at this exact image and I agree that it is sent to the provider.', 'magnero-seo' ) . '</label></p>';
			}

			echo '<p><label><input type="checkbox" name="' . esc_attr( self::FIELD . '[confirm]' ) . '" value="1" /> ' . esc_html__( 'I have read exactly what is sent to the provider and the most it can cost, and I agree to send it once.', 'magnero-seo' ) . '</label></p>';
			echo '<p>';
			submit_button( __( 'Send it and make a draft', 'magnero-seo' ), 'primary', 'submit', false );
			echo '</p></form></section>';
		}

		$this->render_generation_batches( (array) $lists['batches'], true );
	}

	/**
	 * Renders persisted jobs even when new paid requests are unavailable.
	 *
	 * @param array<array-key, mixed> $batches The caller-owned jobs.
	 * @param bool                    $ready Whether new provider requests are permitted by the settings.
	 */
	private function render_generation_batches( array $batches, bool $ready ): void {
		foreach ( $batches as $batch ) {
			$progress  = (array) ( $batch['progress'] ?? array() );
			$total     = (int) $batch['items'];
			$open      = (int) ( $progress['open'] ?? 0 );
			$pending   = (int) ( $progress['pending'] ?? 0 );
			$running   = (int) ( $progress['running'] ?? 0 );
			$missing   = (int) ( $progress['incomplete'] ?? 0 );
			$cancelled = true === ( $batch['cancelled'] ?? false );
			echo '<section class="magneroseo-layer-section" id="magneroseo-ai-batch-' . esc_attr( (string) $batch['batch'] ) . '"><h5>' . esc_html( sprintf( /* translators: 1: kind, 2: number of pages */ __( '%1$s for %2$d pages', 'magnero-seo' ), self::kind_text( (string) $batch['kind'] ), $total ) ) . '</h5>';
			echo '<p class="magneroseo-note">' . esc_html( sprintf( /* translators: 1: time, 2: tokens */ __( 'Available until %1$s. The total cost ceiling is %2$s tokens.', 'magnero-seo' ), self::time_text( (int) $batch['expires'] ), number_format_i18n( (int) $batch['ceiling'] ) ) ) . '</p>';
			echo '<p>' . esc_html( sprintf( /* translators: 1: generated, 2: pending, 3: running, 4: failed, 5: cancelled */ __( 'Drafts: %1$d · Waiting: %2$d · Running: %3$d · Failed: %4$d · Cancelled: %5$d', 'magnero-seo' ), (int) ( $progress['generated'] ?? 0 ), $open + $pending, $running, (int) ( $progress['failed'] ?? 0 ), (int) ( $progress['cancelled'] ?? 0 ) ) ) . '</p>';
			if ( $cancelled ) {
				echo '<p class="magneroseo-note">' . esc_html__( 'Cancelled. Existing drafts are kept. A request already running may still finish.', 'magnero-seo' ) . '</p>';
			}
			if ( $missing > 0 ) {
				echo '<p class="magneroseo-note">' . esc_html__( 'Some earlier results are unavailable. Check the job before continuing.', 'magnero-seo' ) . '</p>';
			}
			$consent = $ready && ! $cancelled && $total > 0 && $open === $total && 0 === $missing;
			$run     = $ready && ! $cancelled && $pending > 0 && 0 === $missing;
			if ( $consent && Kind::needs_image( (string) $batch['kind'] ) ) {
				// A batch of images is agreed to only after every image was looked at, one at a time; there is no generic consent form for it.
				$this->render_image_review( $batch );
			} elseif ( $consent || $run ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
				$this->hidden( $consent ? 'batch_consent' : 'batch_run', 0 );
				echo '<input type="hidden" name="' . esc_attr( self::FIELD . '[batch]' ) . '" value="' . esc_attr( (string) $batch['batch'] ) . '" />';
				if ( $consent ) {
					echo '<input type="hidden" name="' . esc_attr( self::FIELD . '[digest]' ) . '" value="' . esc_attr( (string) $batch['digest'] ) . '" /><input type="hidden" name="' . esc_attr( self::FIELD . '[ceiling]' ) . '" value="' . esc_attr( (string) $batch['ceiling'] ) . '" />';
				}
				echo '<p><label><input type="checkbox" name="' . esc_attr( self::FIELD . '[confirm]' ) . '" value="1" /> ' . esc_html( $consent ? __( 'I have reviewed these exact payloads and the total cost ceiling, and agree to send them.', 'magnero-seo' ) : __( 'Send the next pages now under the existing consent.', 'magnero-seo' ) ) . '</label></p><p>';
				submit_button( $consent ? __( 'Consent to this batch', 'magnero-seo' ) : __( 'Send the next pages', 'magnero-seo' ), 'primary', 'submit', false );
				echo '</p></form>';
			}
			if ( ! $cancelled && $open + $pending + $running + $missing > 0 ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
				$this->hidden( 'batch_cancel', 0 );
				echo '<input type="hidden" name="' . esc_attr( self::FIELD . '[batch]' ) . '" value="' . esc_attr( (string) $batch['batch'] ) . '" />';
				echo '<p><label><input type="checkbox" name="' . esc_attr( self::FIELD . '[confirm]' ) . '" value="1" /> ' . esc_html__( 'Cancel all unstarted suggestions. Keep existing drafts and requests already running.', 'magnero-seo' ) . '</label></p><p>';
				submit_button( __( 'Cancel remaining suggestions', 'magnero-seo' ), 'secondary', 'submit', false );
				echo '</p></form>';
			}
			echo '</section>';
		}
	}

	/**
	 * What the screen may show of the prepared image the service returned, or null when it may show nothing: the image must be the one of this very preview and digest, in one of the closed formats, its bytes must decode
	 * (strictly), match the size and the SHA-256 of its own descriptor, and be an image again when read by the header parser. Only then is the data address made (the media type and the base64 text are both internal values
	 * at that point). Nothing here stores, logs or links the bytes.
	 *
	 * @param PreviewImage|Result $found   What the suggestions answered.
	 * @param int                 $preview The preview that was asked for.
	 * @param string              $digest  The digest of that preview.
	 * @return array{uri: string, sha256: string, mime: string, bytes: int, width: int, height: int}|null
	 */
	public static function image_view( PreviewImage|Result $found, int $preview, string $digest ): ?array {
		if ( ! $found instanceof PreviewImage || $found->preview !== $preview || ! hash_equals( $digest, $found->digest ) ) {
			return null;
		}

		$descriptor = $found->image->descriptor();
		$text       = $found->image->base64();
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decodes image transport bytes only; strict decoding plus the regex above, then byte length, MIME, digest and image-header checks, still gate the result.
		$raw = 1 === preg_match( '/\A[A-Za-z0-9+\/]+={0,2}\z/D', $text ) ? base64_decode( $text, true ) : false;

		if ( ! is_string( $raw ) || '' === $raw || strlen( $raw ) !== $descriptor['bytes'] || ! in_array( $descriptor['mime'], VisionImage::mimes(), true ) || ! hash_equals( $descriptor['sha256'], hash( 'sha256', $raw ) ) ) {
			return null;
		}

		$again = VisionImage::make( $raw );

		if ( ! $again instanceof VisionImage || $again->descriptor() !== $descriptor ) {
			return null;
		}

		return array(
			'uri'    => 'data:' . $descriptor['mime'] . ';base64,' . $text,
			'sha256' => $descriptor['sha256'],
			'mime'   => $descriptor['mime'],
			'bytes'  => $descriptor['bytes'],
			'width'  => $descriptor['width'],
			'height' => $descriptor['height'],
		);
	}

	/**
	 * Prints the exact prepared image of one preview with its descriptor and the short note, and returns the SHA-256 of those exact pixels (the digest the agreement hands back). When the image cannot be shown it prints the
	 * reason in fixed words and returns null: nothing that sends is then offered.
	 *
	 * @param PreviewImage|Result $found   What the suggestions answered for the preview.
	 * @param int                 $preview The preview.
	 * @param string              $digest  The digest of the preview.
	 */
	private function render_prepared_image( PreviewImage|Result $found, int $preview, string $digest ): ?string {
		$view = self::image_view( $found, $preview, $digest );

		if ( null === $view ) {
			$words = $found instanceof Result ? self::message( $found->code, $found->detail ) : __( 'The image could not be checked.', 'magnero-seo' );

			echo '<div class="notice notice-error inline"><p>' . esc_html( $words ) . ' ' . esc_html__( 'The image cannot be shown, so it cannot be sent from this screen. Nothing was sent.', 'magnero-seo' ) . '</p></div>';

			return null;
		}

		echo '<div class="magneroseo-image-review"><p><strong>' . esc_html__( 'The exact image that would be sent', 'magnero-seo' ) . '</strong></p>';
		echo '<p><img src="' . esc_url( $view['uri'], array( 'data' ) ) . '" width="' . esc_attr( (string) $view['width'] ) . '" height="' . esc_attr( (string) $view['height'] ) . '" alt="' . esc_attr( sprintf( /* translators: %d: number of the preview */ __( 'The prepared image of preview %d', 'magnero-seo' ), $preview ) ) . '" style="max-width:100%;height:auto;border:1px solid #c3c4c7;background:#f6f7f7" /></p>';
		echo '<p class="magneroseo-note">' . esc_html( sprintf( /* translators: 1: media type, 2: width, 3: height, 4: bytes */ __( '%1$s, %2$d × %3$d pixels, %4$s bytes.', 'magnero-seo' ), $view['mime'], $view['width'], $view['height'], number_format_i18n( $view['bytes'] ) ) ) . ' <code>' . esc_html( $view['sha256'] ) . '</code></p>';
		echo '<p class="magneroseo-note">' . esc_html( sprintf( /* translators: %d: most pixels of each edge */ __( 'This is the prepared image, not the original upload: it is at most %d pixels on each side and may be smaller than the original. If the file is animated, one still frame is prepared. Only these pixels are sent, and your agreement below is to this exact image.', 'magnero-seo' ), VisionImage::MAX_EDGE ) ) . '</p></div>';

		return $view['sha256'];
	}

	/**
	 * What the form of a preview says about images: whether the kind is offered and what it needs.
	 *
	 * @param array<string, mixed> $status What the suggestions gave (status()).
	 */
	private function image_note( array $status ): string {
		foreach ( (array) ( $status['kinds'] ?? array() ) as $row ) {
			if ( Kind::ALT === ( $row['kind'] ?? null ) && true === ( $row['askable'] ?? false ) ) {
				return __( 'Image text sends the image itself: the next step shows you the exact image, and you agree to it separately from the text and the cost.', 'magnero-seo' );
			}
		}

		return __( 'Image suggestions are currently unavailable. Your image preference in the configuration of the AI suggestions is saved.', 'magnero-seo' );
	}

	/**
	 * The review of a batch of images, one image at a time. Nothing in it sends, writes or stores: each step is a form with its own nonce that carries the acknowledgments given so far (identities and hashes, never a byte)
	 * to the next step; the screen shows the entry link until the person opens the review.
	 *
	 * @param array<array-key, mixed> $batch The batch of the list of the suggestions.
	 */
	private function render_image_review( array $batch ): void {
		$state = $this->review_state( $batch );
		$id    = (int) $batch['batch'];

		if ( true !== $state['active'] ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'These suggestions need the images themselves. Look at each image, one at a time, and acknowledge it; only then can you agree to send the batch.', 'magnero-seo' ) . '</p>';
			echo '<p><a class="button button-primary" href="' . esc_url( add_query_arg( self::REVIEW, $id, $this->layer_url( self::LAYER_WORKSPACE ) ) ) . '">' . esc_html__( 'Review the images one at a time', 'magnero-seo' ) . '</a></p>';

			return;
		}

		$total = (int) $batch['items'];
		$page  = (int) $state['page'];
		$rows  = (array) $state['rows'];

		echo '<section class="magneroseo-layer-section" id="magneroseo-ai-review-' . esc_attr( (string) $id ) . '"><h5>' . esc_html__( 'Image review', 'magnero-seo' ) . '</h5>';

		if ( 'restarted' === $state['note'] ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The review was restarted because the batch, its digest or its time changed, or the review could not be read. Nothing was sent.', 'magnero-seo' ) . '</p></div>';
		}

		if ( $page > $total ) {
			echo '<p class="magneroseo-note">' . esc_html( sprintf( /* translators: 1: acknowledged images, 2: all images */ __( 'Acknowledged: %1$d of %2$d images. Nothing is sent while you review.', 'magnero-seo' ), count( $rows ), $total ) ) . '</p>';
			$this->render_review_summary( $batch, $rows );
			echo '</section>';

			return;
		}

		echo '<p class="magneroseo-note">' . esc_html( sprintf( /* translators: 1: this image, 2: all images, 3: acknowledged images */ __( 'Image %1$d of %2$d. Acknowledged: %3$d of %2$d. Nothing is sent while you review.', 'magnero-seo' ), $page, $total, count( $rows ) ) ) . '</p>';

		$view = $this->ai->suggestions->batch_payloads( $id, (string) $batch['digest'], $page );
		$item = $view->ok() && is_array( $view->data['item'] ?? null ) && (int) ( $view->data['expires'] ?? 0 ) === (int) $batch['expires'] ? (array) $view->data['item'] : null;

		if ( null === $item || ! is_int( $item['preview'] ?? null ) || ! is_string( $item['digest'] ?? null ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $view->ok() ? self::message( Result::STALE, 'changed' ) : self::message( $view->code, $view->detail ) ) . '</p></div>';
			unset( $rows[ $page ] );
			$this->render_review_form( $batch, $page, $rows, null, array() );
			echo '</section>';

			return;
		}

		$preview = (int) $item['preview'];
		$digest  = (string) $item['digest'];

		echo '<p>' . esc_html( sprintf( /* translators: 1: ID of the image, 2: its title */ __( 'Image %1$d: %2$s', 'magnero-seo' ), (int) ( $item['object'] ?? 0 ), (string) get_the_title( (int) ( $item['object'] ?? 0 ) ) ) ) . '</p>';
		echo '<p class="magneroseo-note">' . esc_html__( 'This page checks the batch as a whole (its owner, state, time and digest) and prepares and checks only the image below. The complete selection is checked again when you agree to send it, and every image is checked again when it is sent.', 'magnero-seo' ) . '</p>';

		// The text and the cost of this member are shown with its pixels, so what is agreed to is the text, the cost and the image together. The ceiling is the member's own; the whole job's is on the consent form.
		if ( is_array( $view->data['payload'] ?? null ) ) {
			$this->render_payload(
				array(
					'payload'  => $view->data['payload'],
					'ceiling'  => (int) ( $item['ceiling'] ?? 0 ),
					'estimate' => $view->data['estimate'] ?? null,
					'cut'      => $view->data['cut'] ?? array(),
				)
			);
		}

		$identity = $this->render_prepared_image( $this->ai->suggestions->image( $preview, $digest ), $preview, $digest );

		if ( isset( $rows[ $page ] ) && ( null === $identity || array(
			'preview'      => $preview,
			'image_digest' => $identity,
		) !== $rows[ $page ] ) ) {
			unset( $rows[ $page ] );
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'This image is not the one you acknowledged before, so that acknowledgment was dropped.', 'magnero-seo' ) . '</p></div>';
		}

		$this->render_review_form(
			$batch,
			$page,
			$rows,
			null === $identity ? null : array(
				'preview'      => $preview,
				'image_digest' => $identity,
			),
			array()
		);
		echo '</section>';
	}

	/**
	 * The step form of one image: the identities and the scope it carries, the box of the acknowledgment of the image on show (only when the image could be shown) and the buttons that move between images. It posts to the
	 * screen itself with the nonce of the review.
	 *
	 * @param array<array-key, mixed>                               $batch    The batch.
	 * @param int                                                   $page     The image on show (the member number from 1; the number of members plus one for the summary).
	 * @param array<int, array{preview: int, image_digest: string}> $rows     The acknowledgments so far, keyed by page.
	 * @param array{preview: int, image_digest: string}|null        $identity The image on show, null when none could be shown.
	 * @param array<string, string>                                 $extra    Further hidden fields (name => value), under the posted array.
	 */
	private function render_review_form( array $batch, int $page, array $rows, ?array $identity, array $extra ): void {
		$total = (int) $batch['items'];

		echo '<form method="post" action="' . esc_url( $this->layer_url( self::LAYER_WORKSPACE ) ) . '">';
		wp_nonce_field( self::NONCE_PREFIX . 'review', self::REVIEW_NONCE );

		foreach ( array(
			'review_batch'   => (string) (int) $batch['batch'],
			'review_digest'  => (string) $batch['digest'],
			'review_expires' => (string) (int) $batch['expires'],
			'review_page'    => (string) $page,
			'review_scope'   => self::review_scope(),
		) + $extra as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( self::FIELD . '[' . $name . ']' ) . '" value="' . esc_attr( $value ) . '" />';
		}

		foreach ( $rows as $at => $row ) {
			echo '<input type="hidden" name="' . esc_attr( self::FIELD . '[review_rows][]' ) . '" value="' . esc_attr( $at . ':' . $row['preview'] . ':' . $row['image_digest'] ) . '" />';
		}

		if ( null !== $identity ) {
			echo '<input type="hidden" name="' . esc_attr( self::FIELD . '[review_current]' ) . '" value="' . esc_attr( $identity['preview'] . ':' . $identity['image_digest'] ) . '" />';
			echo '<p><label><input type="checkbox" name="' . esc_attr( self::FIELD . '[ack]' ) . '" value="1"' . checked( ( $rows[ $page ] ?? null ) === $identity, true, false ) . ' /> ' . esc_html__( 'I have looked at this exact image and I acknowledge it for this batch.', 'magnero-seo' ) . '</label></p>';
		}

		echo '<p>';
		echo '<button type="submit" class="button" name="' . esc_attr( self::FIELD . '[step]' ) . '" value="prev"' . disabled( $page <= 1, true, false ) . '>' . esc_html__( 'Previous image', 'magnero-seo' ) . '</button> ';

		if ( $page <= $total ) {
			echo '<button type="submit" class="button button-primary" name="' . esc_attr( self::FIELD . '[step]' ) . '" value="next">' . esc_html( $page >= $total ? __( 'Save and finish the review', 'magnero-seo' ) : __( 'Save and next image', 'magnero-seo' ) ) . '</button>';
		}

		if ( isset( $extra['review_goto'] ) ) {
			echo ' <button type="submit" class="button" name="' . esc_attr( self::FIELD . '[step]' ) . '" value="goto">' . esc_html( sprintf( /* translators: %d: number of the image */ __( 'Go to image %d', 'magnero-seo' ), (int) $extra['review_goto'] ) ) . '</button>';
		}

		echo '</p></form>';
	}

	/**
	 * The end of the review: the pages that are still not acknowledged, or, when every image was, the form that agrees to send the batch. The consent form hands back one row for each member in the order of the batch, made
	 * only from acknowledgments given on the steps; the service checks every row again.
	 *
	 * @param array<array-key, mixed>                               $batch The batch.
	 * @param array<int, array{preview: int, image_digest: string}> $rows  The acknowledgments, keyed by page.
	 */
	private function render_review_summary( array $batch, array $rows ): void {
		$total    = (int) $batch['items'];
		$complete = self::complete_reviews( $rows, $total );

		if ( null === $complete ) {
			$missing       = array();
			$missing_count = 0;

			for ( $page = 1; $page <= $total && $missing_count < 20; ++$page ) {
				if ( ! isset( $rows[ $page ] ) ) {
					$missing[] = $page;
					++$missing_count;
				}
			}

			echo '<p class="magneroseo-note">' . esc_html( sprintf( /* translators: %s: the numbers of the images, separated by commas */ __( 'Not acknowledged yet (first ones): %s. Go back and look at them before you can agree to send the batch.', 'magnero-seo' ), implode( ', ', $missing ) ) ) . '</p>';
			$this->render_review_form( $batch, $total + 1, $rows, null, array( 'review_goto' => (string) ( $missing[0] ?? 1 ) ) );

			return;
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( 'batch_consent', 0 );
		echo '<input type="hidden" name="' . esc_attr( self::FIELD . '[batch]' ) . '" value="' . esc_attr( (string) $batch['batch'] ) . '" /><input type="hidden" name="' . esc_attr( self::FIELD . '[digest]' ) . '" value="' . esc_attr( (string) $batch['digest'] ) . '" /><input type="hidden" name="' . esc_attr( self::FIELD . '[ceiling]' ) . '" value="' . esc_attr( (string) $batch['ceiling'] ) . '" />';

		foreach ( $complete as $row ) {
			echo '<input type="hidden" name="' . esc_attr( self::FIELD . '[image_reviews][]' ) . '" value="' . esc_attr( $row['preview'] . ':' . $row['image_digest'] ) . '" />';
		}

		echo '<p><label><input type="checkbox" name="' . esc_attr( self::FIELD . '[confirm]' ) . '" value="1" /> ' . esc_html( sprintf( /* translators: %s: tokens */ __( 'I have looked at every image of this batch and I agree to send these exact images, and the text of their requests, to the provider. The total cost ceiling is %s tokens.', 'magnero-seo' ), number_format_i18n( (int) $batch['ceiling'] ) ) ) . '</label></p><p>';
		submit_button( __( 'Consent to this batch', 'magnero-seo' ), 'primary', 'submit', false );
		echo '</p></form>';

		$this->render_review_form( $batch, $total + 1, $rows, null, array( 'review_goto' => '1' ) );
	}

	/**
	 * The scope a review step is bound to: the site and the person.
	 */
	private static function review_scope(): string {
		return get_current_blog_id() . ':' . get_current_user_id();
	}

	/**
	 * Where the review of one batch stands for this request. The entry link (a query word) opens it at the first image with nothing acknowledged. A step is a POST with the nonce of the review; it only counts when its batch,
	 * digest, expiry and scope are the current ones and its acknowledgments read strictly, and otherwise the review restarts from the first image with nothing carried over. A step may add or remove the acknowledgment of the image it
	 * showed (only from the identity that very form printed) and then moves; nothing is read from the storage, sent or written.
	 *
	 * @param array<array-key, mixed> $batch The batch of the list of the suggestions.
	 * @return array{active: bool, page: int, rows: array<int, array{preview: int, image_digest: string}>, note: string}
	 */
	private function review_state( array $batch ): array {
		$id    = (int) $batch['batch'];
		$total = (int) $batch['items'];
		$start = array(
			'active' => false,
			'page'   => 1,
			'rows'   => array(),
			'note'   => '',
		);
		$input = $this->posted_review();

		if ( null === $input ) {
			$start['active'] = $this->query_number( self::REVIEW ) === $id;

			return $start;
		}

		if ( $this->number_of( $input, 'review_batch' ) !== $id ) {
			return $start;
		}

		$start['active'] = true;
		$rows            = self::parse_review_rows( $input['review_rows'] ?? null, $total );
		$page            = $this->number_of( $input, 'review_page' );

		if ( null === $rows || $page < 1 || $page > $total + 1 || self::review_scope() !== $this->text_of( $input, 'review_scope' ) || (string) $batch['digest'] !== $this->text_of( $input, 'review_digest' ) || (int) $batch['expires'] !== $this->number_of( $input, 'review_expires' ) ) {
			$start['note'] = 'restarted';

			return $start;
		}

		if ( $page <= $total ) {
			unset( $rows[ $page ] );

			if ( '1' === ( $input['ack'] ?? null ) ) {
				$current = $this->text_of( $input, 'review_current' );
				$found   = self::parse_identity( $current );

				if ( null === $found ) {
					$start['note'] = 'restarted';

					return $start;
				}

				foreach ( $rows as $row ) {
					if ( $row['preview'] === $found['preview'] ) {
						$start['note'] = 'restarted';

						return $start;
					}
				}

				$rows[ $page ] = $found;
			}
		}

		$next = match ( $this->text_of( $input, 'step' ) ) {
			'next' => $page + 1,
			'prev' => $page - 1,
			'goto' => $this->number_of( $input, 'review_goto' ),
			default => $page,
		};

		return array(
			'active' => true,
			'page'   => max( 1, min( $total + 1, $next ) ),
			'rows'   => $rows,
			'note'   => '',
		);
	}

	/**
	 * The posted fields of a review step, or null when the request carries no step of the review or its nonce does not hold. A step only reads; the nonce binds it to this person's session.
	 *
	 * @return array<array-key, mixed>|null
	 */
	private function posted_review(): ?array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The nonce is verified right here before anything of the step is read.
		$nonce = isset( $_POST[ self::REVIEW_NONCE ] ) && is_string( $_POST[ self::REVIEW_NONCE ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::REVIEW_NONCE ] ) ) : '';

		if ( '' === $nonce || false === wp_verify_nonce( $nonce, self::NONCE_PREFIX . 'review' ) ) {
			return null;
		}

		return $this->posted_fields( 'review', self::REVIEW_NONCE );
	}

	/**
	 * Prints the exact payload of a preview: the two requests as text, what is cut, and the cost lines.
	 *
	 * @param array<string, mixed> $data The data of a preview that was shown.
	 */
	private function render_payload( array $data ): void {
		$payload = (array) $data['payload'];

		if ( is_array( $payload['image'] ?? null ) ) {
			echo '<p>' . esc_html( sprintf( /* translators: 1: model, 2: tokens */ __( 'Model %1$s. The most this call can take is %2$s tokens (every byte of the request counted as a token, including the image as text, plus a separate reserve for the image itself, plus the answer); the real use is usually far lower.', 'magnero-seo' ), (string) $payload['model'], number_format_i18n( (int) $data['ceiling'] ) ) ) . '</p>';
		} else {
			echo '<p>' . esc_html( sprintf( /* translators: 1: model, 2: tokens */ __( 'Model %1$s. The most this call can take is %2$s tokens (every byte of the request counted as a token, plus the answer); the real use is usually far lower.', 'magnero-seo' ), (string) $payload['model'], number_format_i18n( (int) $data['ceiling'] ) ) ) . '</p>';
		}

		if ( is_array( $data['estimate'] ?? null ) ) {
			echo '<p class="magneroseo-note">' . esc_html( sprintf( /* translators: %s: dollars */ __( 'An estimate of the worst case from the prices you typed: about %s dollars. It is an estimate, not a limit and not a bill.', 'magnero-seo' ), self::dollars( (int) $data['estimate']['micro_dollars'] ) ) ) . '</p>';
		}

		if ( array() !== ( $data['cut'] ?? array() ) ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'Some parts of the page were cut to their bound before they were put into the request.', 'magnero-seo' ) . '</p>';
		}

		// The readable form of an image request holds the texts and descriptors and deliberately no request body (the body would carry the image as base64 text), so it is shown as what it is.
		if ( is_array( $payload['image'] ?? null ) ) {
			Ui::code( (string) ( $payload['system'] ?? '' ), __( 'The instruction (system text) of the message request', 'magnero-seo' ) );
			Ui::code( (string) ( $payload['user'] ?? '' ), __( 'The text of the message request', 'magnero-seo' ) );
			Ui::code( (string) ( $payload['schema'] ?? '' ), __( 'The shape the answer must have', 'magnero-seo' ) );
		}

		foreach ( (array) $payload['requests'] as $request ) {
			echo '<p><strong>' . esc_html( 'count' === $request['purpose'] ? __( 'Request 1: count the input tokens', 'magnero-seo' ) : __( 'Request 2: ask for the message', 'magnero-seo' ) ) . '</strong> <code>' . esc_html( $request['method'] . ' ' . $request['url'] ) . '</code></p>';

			if ( isset( $request['body'] ) ) {
				Ui::code( (string) $request['body'], 'count' === $request['purpose'] ? __( 'The exact body of the count request', 'magnero-seo' ) : __( 'The exact body of the message request', 'magnero-seo' ) );

				continue;
			}

			echo '<p class="magneroseo-note">' . esc_html( sprintf( /* translators: %s: bytes */ __( 'The body of this request is %s bytes. It holds the texts above and the image shown below as base64 text; that text is not printed here, and this summary is not the raw body of the request.', 'magnero-seo' ), number_format_i18n( (int) ( $request['bytes'] ?? 0 ) ) ) ) . '</p>';
		}
	}

	/**
	 * The drafts: each with its suggestion, its flags and the forms that approve or reject it.
	 */
	private function render_drafts(): void {
		$lists = $this->ai->suggestions->drafts( max( 1, $this->query_number( self::SHOW . '_page' ) ) );

		echo '<section class="magneroseo-layer-section" id="magneroseo-ai-drafts"><h4>' . esc_html__( 'Drafts', 'magnero-seo' ) . '</h4>';

		if ( null === $lists || array() === $lists['rows'] ) {
			Ui::state( 'empty', __( 'No drafts yet', 'magnero-seo' ), __( 'A draft appears here after you send a previewed payload.', 'magnero-seo' ), '', '', true );
			echo '</section>';

			return;
		}

		$status = $this->ai->suggestions->status();

		echo '<p class="magneroseo-note">' . esc_html__( 'Review each suggestion before approval. The state below shows whether it is pending, written, already matching or waiting for its result to be checked.', 'magnero-seo' ) . '</p>';
		Ui::table_open( __( 'Drafts', 'magnero-seo' ), 'magneroseo-ai-drafts-table' );
		$bulk     = null !== $this->ai->batch;
		$selected = 0;
		$groups   = array();

		echo '<thead><tr>' . ( $bulk ? '<th>' . esc_html__( 'Select', 'magnero-seo' ) . '</th>' : '' ) . '<th>' . esc_html__( 'Draft', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Page', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Suggestion', 'magnero-seo' ) . '</th><th>' . esc_html__( 'State', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Actions', 'magnero-seo' ) . '</th></tr></thead><tbody>';

		foreach ( $lists['rows'] as $row ) {
			$writable  = false;
			$resumable = false;

			foreach ( (array) ( $status['kinds'] ?? array() ) as $kind ) {
				$writable  = $writable || ( $kind['kind'] === $row['kind'] && true === $kind['writable'] );
				$resumable = $resumable || ( $kind['kind'] === $row['kind'] && true === ( $kind['resumable'] ?? false ) );
			}

			echo '<tr>';

			if ( $bulk ) {
				echo '<td>';

				if ( 'pending' === $row['state'] && $writable && $selected < Limits::BATCH_ITEMS ) {
					++$selected;
					echo '<input type="checkbox" form="' . esc_attr( self::BATCH_FORM ) . '" name="' . esc_attr( self::FIELD . '[selected][]' ) . '" value="' . esc_attr( $row['draft'] . ':' . $row['digest'] ) . '" aria-label="' . esc_attr( sprintf( /* translators: %d: draft number */ __( 'Select draft %d', 'magnero-seo' ), (int) $row['draft'] ) ) . '" />';
				}

				echo '</td>';
			}

			echo '<td>' . esc_html( '#' . $row['draft'] . ' ' . self::kind_text( (string) $row['kind'] ) ) . '<br /><small>' . esc_html( self::time_text( (int) $row['created'] ) ) . '</small></td>';
			echo '<td><a href="' . esc_url( (string) get_edit_post_link( (int) $row['object']['id'], 'raw' ) ) . '">' . esc_html( (string) get_the_title( (int) $row['object']['id'] ) ) . '</a></td>';
			echo '<td>';
			$this->render_suggestion( (array) $row['suggestion'] );
			echo '</td><td>' . esc_html( self::state_text( (string) $row['state'] ) ) . '</td><td>';

			if ( 'pending' === $row['state'] ) {
				if ( $writable ) {
					echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
					$this->hidden( 'approve', 0 );
					echo '<input type="hidden" name="' . esc_attr( self::FIELD . '[draft]' ) . '" value="' . esc_attr( (string) $row['draft'] ) . '" /><input type="hidden" name="' . esc_attr( self::FIELD . '[digest]' ) . '" value="' . esc_attr( (string) $row['digest'] ) . '" />';
					echo '<label><input type="checkbox" name="' . esc_attr( self::FIELD . '[confirm]' ) . '" value="1" /> ' . esc_html__( 'Write this suggestion to the page', 'magnero-seo' ) . '</label> ';
					submit_button( __( 'Approve', 'magnero-seo' ), 'primary small', 'submit', false );
					echo '</form>';
				} else {
					echo '<p class="magneroseo-note">' . esc_html__( 'Writing this kind of suggestion is not available yet, so it cannot be approved. Copy it by hand if you want it.', 'magnero-seo' ) . '</p>';
				}

				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
				$this->hidden( 'reject', 0 );
				echo '<input type="hidden" name="' . esc_attr( self::FIELD . '[draft]' ) . '" value="' . esc_attr( (string) $row['draft'] ) . '" />';
				submit_button( __( 'Reject', 'magnero-seo' ), 'small', 'submit', false );
				echo '</form>';
			} elseif ( 'applying' === $row['state'] ) {
				echo '<p class="magneroseo-note">' . esc_html__( 'The previous write has not been confirmed. The page may already be changed.', 'magnero-seo' ) . '</p>';

				$claim = $row['applied']['op'] ?? '';
				$group = is_string( $claim ) && null !== Operation::slot_of( $claim ) ? ( $groups[ $claim ] ??= self::batch_group( $this->ai, $claim ) ) : null;

				if ( null !== $group && 'group' === $group['mode'] ) {
					echo '<p class="magneroseo-note">' . esc_html__( 'This draft belongs to a group approval. The whole group is checked together in the group section below this table.', 'magnero-seo' ) . '</p>';
				} elseif ( null === $group || 'closed' === $group['mode'] ) {
					echo '<p class="magneroseo-note">' . esc_html__( 'The previous operation cannot be verified safely now, so its write cannot be checked here. Nothing was changed by looking at it.', 'magnero-seo' ) . '</p>';
				} elseif ( 'single' === $group['mode'] && $resumable ) {
					echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
					$this->hidden( 'approve', 0 );
					echo '<input type="hidden" name="' . esc_attr( self::FIELD . '[draft]' ) . '" value="' . esc_attr( (string) $row['draft'] ) . '" /><input type="hidden" name="' . esc_attr( self::FIELD . '[digest]' ) . '" value="' . esc_attr( (string) $row['digest'] ) . '" />';
					echo '<label><input type="checkbox" name="' . esc_attr( self::FIELD . '[confirm]' ) . '" value="1" /> ' . esc_html__( 'Check this operation and continue it if needed', 'magnero-seo' ) . '</label> ';
					submit_button( __( 'Check write result', 'magnero-seo' ), 'secondary small', 'submit', false );
					echo '</form>';
				}
			}

			$operation = $row['applied']['op'] ?? '';

			if ( is_string( $operation ) && 1 === preg_match( '/^[0-9a-f]{32}$/D', $operation ) ) {
				echo '<p class="magneroseo-note">' . esc_html__( 'Operation', 'magnero-seo' ) . ': <code>' . esc_html( $operation ) . '</code></p>';
			}

			echo '</td></tr>';
		}

		Ui::table_close();

		$draft_pages = (int) ( $lists['pages'] ?? 1 );
		$draft_page  = max( 1, min( (int) ( $lists['page'] ?? 1 ), $draft_pages ) );

		if ( $draft_pages > 1 ) {
			echo '<p class="magneroseo-inline-actions">' . esc_html( sprintf( /* translators: 1: page, 2: pages */ __( 'Page %1$d of %2$d', 'magnero-seo' ), $draft_page, $draft_pages ) ) . ' ';

			if ( $draft_page > 1 ) {
				echo '<a class="button button-small" href="' . esc_url( add_query_arg( self::SHOW . '_page', $draft_page - 1, $this->layer_url( self::LAYER_WORKSPACE ) ) ) . '">' . esc_html__( 'Previous', 'magnero-seo' ) . '</a> ';
			}

			if ( $draft_page < $draft_pages ) {
				echo '<a class="button button-small" href="' . esc_url( add_query_arg( self::SHOW . '_page', $draft_page + 1, $this->layer_url( self::LAYER_WORKSPACE ) ) ) . '">' . esc_html__( 'Next', 'magnero-seo' ) . '</a>';
			}

			echo '</p>';
		}

		if ( $selected > 0 ) {
			echo '<form id="' . esc_attr( self::BATCH_FORM ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			$this->hidden( 'approve_batch', 0 );
			echo '<p class="magneroseo-note">' . esc_html( sprintf( /* translators: %d: most drafts of one approval */ __( 'Tick the drafts above that you have read, at most %d at a time (this table lists the first page). They are written to their pages together, in one operation. Different suggestion kinds can share a page. Suggestions that already match are recorded separately without changing the page.', 'magnero-seo' ), Limits::BATCH_ITEMS ) ) . '</p>';
			echo '<p><label><input type="checkbox" name="' . esc_attr( self::FIELD . '[confirm]' ) . '" value="1" /> ' . esc_html__( 'I have read the ticked suggestions and I agree to write them all to their pages.', 'magnero-seo' ) . '</label> ';
			submit_button( __( 'Approve the ticked drafts', 'magnero-seo' ), 'primary', 'submit', false, array( 'id' => 'magneroseo-ai-batch-approve-submit' ) );
			echo '</p></form>';
		}

		foreach ( $groups as $group ) {
			if ( 'group' === $group['mode'] ) {
				$this->render_group( $group );
			}
		}

		echo '</section>';
	}

	/**
	 * The whole original selection of an interrupted batch approval, ONCE, outside every table and form: the suggestions the person may read, and one form that hands back exactly the stored rows with the explicit
	 * confirmation. The form posts to the same batch approval as the ticked rows; looking at the group changes nothing.
	 *
	 * @param array{mode: string, operation: string, items: list<array{draft: int, digest: string}>} $group The group read by batch_group().
	 */
	private function render_group( array $group ): void {
		$count = count( $group['items'] );
		$views = array();

		foreach ( $group['items'] as $row ) {
			$view   = $this->ai->suggestions->draft( $row['draft'] );
			$digest = $view->data['digest'] ?? null;

			if ( ! $view->ok() || ! is_array( $view->data['suggestion'] ?? null ) || ! is_string( $digest ) || ! hash_equals( $row['digest'], $digest ) ) {
				echo '<p class="magneroseo-note">' . esc_html__( 'This group cannot be shown safely now. Reload the drafts before checking its result.', 'magnero-seo' ) . '</p>';

				return;
			}

			$views[] = $view->data['suggestion'];
		}

		// The initial group read does not authorize a later render: rights or stored drafts may change while the views are read.
		$fresh = self::batch_group( $this->ai, $group['operation'] );

		if ( 'group' !== $fresh['mode'] || $fresh['items'] !== $group['items'] ) {
			echo '<p class="magneroseo-note">' . esc_html__( 'This group cannot be shown safely now. Reload the drafts before checking its result.', 'magnero-seo' ) . '</p>';

			return;
		}

		echo '<section class="magneroseo-layer-section" id="magneroseo-ai-batch-group-' . esc_attr( $group['operation'] ) . '"><h5>' . esc_html__( 'Group approval to check', 'magnero-seo' ) . '</h5>';
		echo '<p class="magneroseo-note">' . esc_html( sprintf( /* translators: %d: number of drafts in the group */ _n( 'This group holds %d suggestion.', 'This group holds %d suggestions.', $count, 'magnero-seo' ), $count ) ) . ' ' . esc_html__( 'Operation', 'magnero-seo' ) . ': <code>' . esc_html( $group['operation'] ) . '</code></p>';
		echo '<p class="magneroseo-note">' . esc_html__( 'This checks an approval that you already confirmed earlier. It does not approve anything new. Read the whole group below, then check the result of the group as one.', 'magnero-seo' ) . '</p>';

		foreach ( $group['items'] as $position => $row ) {
			echo '<details><summary>' . esc_html( '#' . $row['draft'] ) . '</summary>';
			$this->render_suggestion( $views[ $position ] );
			echo '</details>';
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( 'approve_batch', 0 );

		foreach ( self::batch_selected( $group['items'] ) as $text ) {
			echo '<input type="hidden" name="' . esc_attr( self::FIELD . '[selected][]' ) . '" value="' . esc_attr( $text ) . '" />';
		}

		echo '<p><label><input type="checkbox" name="' . esc_attr( self::FIELD . '[confirm]' ) . '" value="1" /> ' . esc_html__( 'I have read the whole group and I agree to check and continue its write.', 'magnero-seo' ) . '</label> ';
		submit_button( __( 'Check this group', 'magnero-seo' ), 'primary', 'submit', false );
		echo '</p></form></section>';
	}

	/**
	 * Prints a suggestion as plain text: its values and its flags.
	 *
	 * @param array<string, mixed> $suggestion The validated suggestion.
	 */
	private function render_suggestion( array $suggestion ): void {
		$values = (array) ( $suggestion['values'] ?? array() );

		foreach ( $values as $name => $value ) {
			if ( is_string( $value ) ) {
				echo '<p>' . esc_html( $value ) . '</p>';

				continue;
			}

			echo '<p><strong>' . esc_html( (string) $name ) . '</strong></p><ul>';

			foreach ( (array) $value as $item ) {
				if ( is_array( $item ) ) {
					echo '<li>' . esc_html( implode( ' — ', array_map( 'strval', array_values( $item ) ) ) ) . '</li>';
				} else {
					echo '<li>' . esc_html( (string) $item ) . '</li>';
				}
			}

			echo '</ul>';
		}

		foreach ( (array) ( $suggestion['flags'] ?? array() ) as $flag ) {
			echo '<span class="magneroseo-badge is-warning">' . esc_html( self::flag_text( (string) $flag ) ) . '</span> ';
		}
	}

	/**
	 * The llms.txt guide: the switches, the texts, the groups, the address and the preview.
	 *
	 * @param array<string, mixed> $snapshot What the visibility management gave.
	 */
	private function render_guide( array $snapshot ): void {
		$llms     = (array) $snapshot['llms'];
		$revision = (int) $snapshot['revision'];
		$lines    = array();

		foreach ( (array) $llms['groups'] as $group ) {
			$lines[] = Group::IDS === $group['kind']
				? $group['title'] . ' :: ids :: ' . implode( ', ', array_map( 'strval', (array) $group['ids'] ) )
				: $group['title'] . ' :: type :: ' . $group['type'] . ' :: ' . $group['limit'];
		}

		echo '<form id="magneroseo-llms-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( 'llms', $revision );
		echo '<p><label class="magneroseo-toggle-label"><input type="checkbox" name="' . esc_attr( self::FIELD . '[enabled]' ) . '" value="1"' . checked( true === $snapshot['enabled'], true, false ) . ' /> ' . esc_html__( 'Switch this section on', 'magnero-seo' ) . '</label></p>';
		echo '<p><label class="magneroseo-toggle-label"><input type="checkbox" name="' . esc_attr( self::FIELD . '[llms_enabled]' ) . '" value="1"' . checked( true === $llms['on'], true, false ) . ' /> ' . esc_html__( 'Serve the llms.txt guide', 'magnero-seo' ) . '</label></p>';
		echo '<p><label for="magneroseo-llms-title">' . esc_html__( 'Title (empty: the name of the site)', 'magnero-seo' ) . '</label> <input type="text" id="magneroseo-llms-title" name="' . esc_attr( self::FIELD . '[title]' ) . '" value="' . esc_attr( (string) $llms['title'] ) . '" maxlength="' . esc_attr( (string) VisibilityLimits::TITLE_CHARS ) . '" class="regular-text" /></p>';
		echo '<p><label for="magneroseo-llms-summary">' . esc_html__( 'Short summary (plain text, empty for none)', 'magnero-seo' ) . '</label> <textarea id="magneroseo-llms-summary" name="' . esc_attr( self::FIELD . '[summary]' ) . '" rows="2" maxlength="' . esc_attr( (string) VisibilityLimits::SUMMARY_CHARS ) . '" class="large-text">' . esc_textarea( (string) $llms['summary'] ) . '</textarea></p>';
		echo '<p><label for="magneroseo-llms-groups">' . esc_html__( 'Groups, one a line', 'magnero-seo' ) . '</label> <textarea id="magneroseo-llms-groups" name="' . esc_attr( self::FIELD . '[groups]' ) . '" rows="5" class="large-text code">' . esc_textarea( implode( "\n", $lines ) ) . '</textarea></p>';
		echo '<p class="magneroseo-note">' . esc_html( sprintf( /* translators: 1: groups, 2: pages, 3: entries */ __( 'A line is "Name :: ids :: 12, 15, 20" (exactly these pages, in this order) or "Name :: type :: post :: 20" (the first pages of a post type, at most %2$d). At most %1$d groups and %3$d pages in all. Only pages that are public and indexable at the time of each request are named.', 'magnero-seo' ), VisibilityLimits::GROUPS_MAX, VisibilityLimits::GROUP_ITEMS, VisibilityLimits::TOTAL_ENTRIES ) ) . '</p>';
		echo '<p>';
		submit_button( __( 'Save', 'magnero-seo' ), 'secondary', 'submit', false, array( 'id' => 'magneroseo-llms-submit' ) );
		echo '</p></form>';

		echo '<dl class="magneroseo-facts"><dt>' . esc_html__( 'Address', 'magnero-seo' ) . '</dt><dd><code>' . esc_html( (string) $llms['address'] ) . '</code></dd>';
		echo '<dt>' . esc_html__( 'A physical llms.txt file', 'magnero-seo' ) . '</dt><dd>' . esc_html( self::file_text( (string) $llms['file'] ) ) . '</dd></dl>';
		echo '<p class="magneroseo-note">' . esc_html( (string) $llms['google'] ) . '</p>';

		echo '<div class="magneroseo-inline-actions">';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( 'llms_preview', $revision );
		submit_button( __( 'Preview the guide', 'magnero-seo' ), 'secondary', 'submit', false, '' === $this->section ? array() : array( 'id' => 'magneroseo-llms-preview-submit' ) );
		echo '</form>';
		// The answer to this one is a file, not a page: the admin script leaves it out of the unsaved-changes guard (nothing is saved, nothing is lost, and the page stays).
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-magneroseo-download="1">';
		$this->hidden( 'llms_download', $revision );
		submit_button( __( 'Download the guide', 'magnero-seo' ), 'secondary', 'submit', false, '' === $this->section ? array() : array( 'id' => 'magneroseo-llms-download-submit' ) );
		echo '</form></div>';

		if ( 1 === $this->query_number( self::GUIDE ) && null !== $this->visibility ) {
			$guide = $this->visibility->management->llms_preview();

			if ( null !== $guide ) {
				echo '<p><strong>' . esc_html( self::guide_text( (string) $guide['state'] ) ) . '</strong> ' . esc_html( sprintf( /* translators: 1: entries, 2: bytes */ __( '%1$d entries, %2$s bytes.', 'magnero-seo' ), (int) $guide['entries'], number_format_i18n( (int) $guide['bytes'] ) ) ) . ( true === $guide['partial'] ? ' ' . esc_html__( 'A group could not be completed inside what may be scanned; the guide lists what was found.', 'magnero-seo' ) : '' ) . '</p>';

				if ( '' !== $guide['text'] ) {
					Ui::code( (string) $guide['text'], __( 'The llms.txt guide', 'magnero-seo' ) );
				}
			}
		}
	}

	/**
	 * The brand sampling: the choices, the prompts with their preview forms, the previews that wait and the samples.
	 *
	 * @param array<string, mixed> $snapshot What the visibility management gave.
	 */
	private function render_sampling( array $snapshot ): void {
		if ( null === $this->visibility ) {
			return;
		}

		$sampling = (array) $snapshot['sampling'];
		$revision = (int) $snapshot['revision'];
		$prompts  = array();

		foreach ( (array) $sampling['prompts'] as $row ) {
			$prompts[] = (string) $row['text'];
		}

		echo '<section class="magneroseo-layer-section" id="magneroseo-ai-sampling-settings">';
		echo '<p class="magneroseo-note">' . esc_html( (string) $sampling['meaning'] ) . '</p>';
		echo '<form id="magneroseo-sampling-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( 'sampling', $revision );
		echo '<p><label for="magneroseo-sampling-brands">' . esc_html( sprintf( /* translators: %d: most brand names */ __( 'Brand names to look for, one a line (at most %d)', 'magnero-seo' ), VisibilityLimits::BRANDS_MAX ) ) . '</label> <textarea id="magneroseo-sampling-brands" name="' . esc_attr( self::FIELD . '[brands]' ) . '" rows="3" class="large-text">' . esc_textarea( implode( "\n", array_map( 'strval', (array) $sampling['brands'] ) ) ) . '</textarea></p>';
		echo '<p><label for="magneroseo-sampling-prompts">' . esc_html( sprintf( /* translators: 1: most prompts, 2: most characters */ __( 'Prompts, one a line (at most %1$d, each up to %2$d characters)', 'magnero-seo' ), VisibilityLimits::PROMPTS_MAX, VisibilityLimits::PROMPT_CHARS ) ) . '</label> <textarea id="magneroseo-sampling-prompts" name="' . esc_attr( self::FIELD . '[prompts]' ) . '" rows="5" class="large-text">' . esc_textarea( implode( "\n", $prompts ) ) . '</textarea></p>';
		echo '<p><label for="magneroseo-sampling-tokens">' . esc_html__( 'Most tokens of an answer', 'magnero-seo' ) . '</label> <input type="number" id="magneroseo-sampling-tokens" name="' . esc_attr( self::FIELD . '[max_tokens]' ) . '" value="' . esc_attr( (string) $sampling['max_tokens'] ) . '" min="' . esc_attr( (string) VisibilityLimits::TOKENS_MIN ) . '" max="' . esc_attr( (string) VisibilityLimits::TOKENS_MAX ) . '" class="small-text" /> ';
		echo '<label for="magneroseo-sampling-days">' . esc_html__( 'Days a sample is kept', 'magnero-seo' ) . '</label> <input type="number" id="magneroseo-sampling-days" name="' . esc_attr( self::FIELD . '[retention]' ) . '" value="' . esc_attr( (string) $sampling['retention'] ) . '" min="' . esc_attr( (string) VisibilityLimits::RETENTION_MIN ) . '" max="' . esc_attr( (string) VisibilityLimits::RETENTION_MAX ) . '" class="small-text" /></p>';
		echo '<p>';
		submit_button( __( 'Save', 'magnero-seo' ), 'secondary', 'submit', false, array( 'id' => 'magneroseo-sampling-submit' ) );
		echo '</p></form>';

		foreach ( (array) $sampling['prompts'] as $row ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			$this->hidden( 'sample_preview', 0 );
			echo '<input type="hidden" name="' . esc_attr( self::FIELD . '[prompt]' ) . '" value="' . esc_attr( (string) $row['id'] ) . '" /><p>' . esc_html( (string) $row['text'] ) . ' ';
			submit_button( __( 'Show what would be sent', 'magnero-seo' ), 'small', 'submit', false );
			echo '</p></form>';
		}

		$list = $this->visibility->sampling->samples( max( 1, $this->query_number( self::SAMPLE . '_page' ) ) );

		if ( null !== $list ) {
			$this->render_sample_previews( $list );
			$this->render_samples( $list );
		}

		echo '</section>';
	}

	/**
	 * The sample previews that wait: the exact payload of the one a link asked to see and the form that consents.
	 *
	 * @param array<string, mixed> $page What the sampling gave (samples() of the first page).
	 */
	private function render_sample_previews( array $page ): void {
		if ( null === $this->visibility ) {
			return;
		}

		$show = $this->query_number( self::SAMPLE );

		foreach ( (array) $page['previews'] as $preview ) {
			echo '<section class="magneroseo-layer-section" id="magneroseo-ai-sample-preview-' . esc_attr( (string) $preview['preview'] ) . '"><h5>' . esc_html( sprintf( /* translators: %d: number of the prompt */ __( 'Sample of prompt %d', 'magnero-seo' ), (int) $preview['prompt'] ) ) . '</h5>';

			if ( (int) $preview['preview'] !== $show ) {
				echo '<p><a class="button" href="' . esc_url( add_query_arg( self::SAMPLE, (int) $preview['preview'], $this->layer_url( self::LAYER_SAMPLING ) ) ) . '">' . esc_html__( 'Show the exact payload', 'magnero-seo' ) . '</a></p></section>';

				continue;
			}

			$shown = $this->visibility->sampling->show( (int) $preview['preview'] );

			if ( ! $shown->ok() ) {
				echo '<div class="notice notice-error inline"><p>' . esc_html( self::message( $shown->code, $shown->detail ) ) . '</p></div></section>';

				continue;
			}

			$this->render_payload( $shown->data );
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			$this->hidden( 'sample_run', 0 );
			echo '<input type="hidden" name="' . esc_attr( self::FIELD . '[preview]' ) . '" value="' . esc_attr( (string) $preview['preview'] ) . '" /><input type="hidden" name="' . esc_attr( self::FIELD . '[digest]' ) . '" value="' . esc_attr( (string) $shown->data['digest'] ) . '" /><input type="hidden" name="' . esc_attr( self::FIELD . '[ceiling]' ) . '" value="' . esc_attr( (string) $shown->data['ceiling'] ) . '" />';
			echo '<p><label><input type="checkbox" name="' . esc_attr( self::FIELD . '[confirm]' ) . '" value="1" /> ' . esc_html__( 'I have read exactly what is sent to the provider and the most it can cost, and I agree to send it once.', 'magnero-seo' ) . '</label></p>';
			echo '<p>';
			submit_button( __( 'Send it and keep the answer', 'magnero-seo' ), 'primary', 'submit', false );
			echo '</p></form></section>';
		}
	}

	/**
	 * The samples that were taken.
	 *
	 * @param array<string, mixed> $page What the sampling gave (samples() of the first page).
	 */
	private function render_samples( array $page ): void {
		if ( array() === $page['rows'] ) {
			Ui::state( 'empty', __( 'No samples yet', 'magnero-seo' ), __( 'A sample appears here after you send a previewed prompt.', 'magnero-seo' ), '', '', true );

			return;
		}

		echo '<p class="magneroseo-note">' . esc_html( sprintf( /* translators: %d: days */ __( 'Samples are kept for %d days and then dropped.', 'magnero-seo' ), (int) $page['kept_days'] ) ) . '</p>';
		Ui::table_open( __( 'Brand samples', 'magnero-seo' ), 'magneroseo-samples-table' );
		echo '<thead><tr><th>' . esc_html__( 'Date and model', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Prompt and answer', 'magnero-seo' ) . '</th><th>' . esc_html__( 'Brand words that occur', 'magnero-seo' ) . '</th><th></th></tr></thead><tbody>';

		foreach ( $page['rows'] as $row ) {
			$words = array();

			foreach ( (array) $row['mentions'] as $mention ) {
				$words[] = $mention['brand'] . ': ' . $mention['count'];
			}

			echo '<tr><td>' . esc_html( self::time_text( (int) $row['at'] ) ) . '<br /><small>' . esc_html( $row['model'] . ' / ' . $row['version'] ) . '</small></td>';
			echo '<td><p><strong>' . esc_html( (string) $row['text'] ) . '</strong></p><p>' . esc_html( (string) $row['answer'] ) . ( true === $row['cut'] ? ' …' : '' ) . '</p>';

			if ( array() !== $row['urls'] ) {
				echo '<p><small>' . esc_html__( 'Addresses the model named (unverified, never opened):', 'magnero-seo' ) . ' ' . esc_html( implode( ' ', array_map( 'strval', (array) $row['urls'] ) ) ) . '</small></p>';
			}

			echo '</td><td>' . esc_html( array() === $words ? __( 'No brand name chosen', 'magnero-seo' ) : implode( '; ', $words ) ) . '</td><td>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			$this->hidden( 'sample_forget', 0 );
			echo '<input type="hidden" name="' . esc_attr( self::FIELD . '[sample]' ) . '" value="' . esc_attr( (string) $row['id'] ) . '" /><label><input type="checkbox" name="' . esc_attr( self::FIELD . '[confirm]' ) . '" value="1" /> ' . esc_html__( 'Delete', 'magnero-seo' ) . '</label> ';
			submit_button( __( 'Delete', 'magnero-seo' ), 'small', 'submit', false );
			echo '</form></td></tr>';
		}

		Ui::table_close();

		$sample_pages = (int) ( $page['pages'] ?? 1 );
		$sample_page  = max( 1, min( (int) ( $page['page'] ?? 1 ), $sample_pages ) );

		if ( $sample_pages > 1 ) {
			echo '<p class="magneroseo-inline-actions">' . esc_html( sprintf( /* translators: 1: page, 2: pages */ __( 'Page %1$d of %2$d', 'magnero-seo' ), $sample_page, $sample_pages ) ) . ' ';

			if ( $sample_page > 1 ) {
				echo '<a class="button button-small" href="' . esc_url( add_query_arg( self::SAMPLE . '_page', $sample_page - 1, $this->layer_url( self::LAYER_SAMPLING ) ) ) . '">' . esc_html__( 'Previous', 'magnero-seo' ) . '</a> ';
			}

			if ( $sample_page < $sample_pages ) {
				echo '<a class="button button-small" href="' . esc_url( add_query_arg( self::SAMPLE . '_page', $sample_page + 1, $this->layer_url( self::LAYER_SAMPLING ) ) ) . '">' . esc_html__( 'Next', 'magnero-seo' ) . '</a>';
			}

			echo '</p>';
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		$this->hidden( 'samples_clear', 0 );
		echo '<p><label><input type="checkbox" name="' . esc_attr( self::FIELD . '[confirm]' ) . '" value="1" /> ' . esc_html__( 'Delete every sample', 'magnero-seo' ) . '</label> ';
		submit_button( __( 'Delete every sample', 'magnero-seo' ), 'delete small', 'submit', false );
		echo '</p></form>';
	}


	/**
	 * A fixed message for an audit warning; adapter text never becomes display text.
	 *
	 * @param string $code The fixed warning code.
	 */
	public static function warning_message( string $code ): string {
		return match ( $code ) {
			ApplyResult::HISTORY_WARNING => __( 'The page was written, but its operation history could not be confirmed. The operation journal still keeps its rollback.', 'magnero-seo' ),
			ApplyResult::ANNOUNCEMENT_WARNING => __( 'The page was written, but some change notifications did not complete.', 'magnero-seo' ),
			ApplyResult::REVISION_WARNING => __( 'The page was written, but its field revision could not be recorded.', 'magnero-seo' ),
			ApplyResult::AUDIT_UNVERIFIED => __( 'The stored write was recovered. Its earlier history and notification results could not be confirmed.', 'magnero-seo' ),
			default => '',
		};
	}

	/**
	 * The layer the result of this request belongs to, so that its notice is printed in a layer that opens: the fixed word the redirect carries (a closed list: config, workspace, guide or sampling), else, for an address
	 * that carries a result but no such word (an older link), the layer of the operation the result names (a batch approval is the workspace; the configuration dialog when it names none). An unknown word is not read as a
	 * layer; without a result it selects nothing. Navigation only.
	 */
	private function result_layer(): string {
		$word = $this->query_word( self::LAYER );

		if ( in_array( $word, array( 'config', 'workspace', 'guide', 'sampling' ), true ) ) {
			return $word;
		}

		if ( '' !== $this->query_word( self::BATCH ) ) {
			return 'workspace';
		}

		$done = $this->query_word( self::DONE );

		if ( '' === $done && '' === $this->query_word( self::ERROR ) ) {
			return '';
		}

		return self::OPERATION_LAYERS[ $done ] ?? 'config';
	}

	/**
	 * The notice after a change or a refusal, from the fixed words of the query string. It is printed once, in the layer the change was made in (the redirect names it).
	 *
	 * @param string $layer  The layer that is asking: config, workspace, guide or sampling.
	 * @param string $target The layer the notice belongs to on this request, an empty text when it belongs to a layer of the other half of the section.
	 */
	private function render_notice( string $layer, string $target ): void {
		if ( $layer !== $target ) {
			return;
		}

		$done   = $this->query_word( self::DONE );
		$error  = $this->query_word( self::ERROR );
		$detail = $this->query_word( self::DETAIL );

		if ( '' !== $error ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( self::message( $error, $detail ) ) . '</p></div>';
			$this->render_write_warnings();

			return;
		}

		$batch = self::batch_text( $this->query_word( self::BATCH ) );

		if ( '' !== $batch ) {
			$class = match ( $this->query_word( self::BATCH ) ) {
				'done', 'mixed' => 'notice-success',
				'repeat', 'noop', 'same', 'checked_repeat' => 'notice-info',
				'failed', 'unchanged_unrecorded' => 'notice-error',
				default => 'notice-warning',
			};
			$operation = $this->query_word( self::BATCH_OP );

			echo '<div class="notice ' . esc_attr( $class ) . ' inline"><p>' . esc_html( $batch ) . '</p>';

			if ( 1 === preg_match( '/^[0-9a-f]{32}$/D', $operation ) && null !== Operation::slot_of( $operation ) ) {
				echo '<p class="magneroseo-note">' . esc_html__( 'Operation', 'magnero-seo' ) . ': <code>' . esc_html( $operation ) . '</code></p>';
			}

			echo '</div>';
			$this->render_write_warnings();

			return;
		}

		$text = match ( $done ) {
			'settings' => __( 'The AI settings were saved.', 'magnero-seo' ),
			'key_save' => __( 'The key was stored. It is never shown again.', 'magnero-seo' ),
			'key_remove', 'key_discard' => __( 'The key was removed and the AI suggestions were switched off.', 'magnero-seo' ),
			'budget' => __( 'The caps were saved.', 'magnero-seo' ),
			'prices' => __( 'The prices were saved. They only make an estimate.', 'magnero-seo' ),
			'preview', 'batch_preview', 'sample_preview' => __( 'This is what would be sent. Nothing was sent and nothing was spent. Read it below, then confirm if you agree.', 'magnero-seo' ),
			'run' => __( 'The text was sent once and a draft was made. Read it in the drafts below: nothing was written to your page.', 'magnero-seo' ),
			'batch_consent' => __( 'You agreed to the whole batch. Nothing was sent yet: send the next pages when you are ready.', 'magnero-seo' ),
			'batch_cancel' => __( 'Unstarted suggestions were cancelled. Existing drafts and any request already running are kept.', 'magnero-seo' ),
			'batch_run' => __( 'The next pages were handled. What was made is kept as drafts; nothing was written to a page.', 'magnero-seo' ),
			'approve' => __( 'The suggestion was written to the page.', 'magnero-seo' ),
			'nothing' => __( 'No new action was taken. Check the current state before trying again.', 'magnero-seo' ),
			'reject' => __( 'The draft was rejected.', 'magnero-seo' ),
			'llms' => __( 'The settings were saved.', 'magnero-seo' ),
			'llms_preview' => __( 'The guide as it would be served now is shown below.', 'magnero-seo' ),
			'sampling' => __( 'The sampling choices were saved. Nothing was sent.', 'magnero-seo' ),
			'sample_run' => __( 'The prompt was sent once and the answer was kept as a sample.', 'magnero-seo' ),
			'sample_forget', 'samples_clear' => __( 'Deleted.', 'magnero-seo' ),
			default => '',
		};

		if ( '' !== $text ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html( $text ) . '</p></div>';
		}

		$this->render_write_warnings();
	}

	/**
	 * Displays only bounded, fixed audit warning words carried by navigation.
	 */
	private function render_write_warnings(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation notices only: no state changes, and the words are restricted again to a fixed list.
		$raw = isset( $_GET[ self::WARNINGS ] ) && is_string( $_GET[ self::WARNINGS ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::WARNINGS ] ) ) : '';

		if ( strlen( $raw ) > 200 ) {
			return;
		}

		foreach ( ApplyResult::known_warnings( explode( ',', $raw ) ) as $code ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( self::warning_message( $code ) ) . '</p></div>';
		}
	}

	/**
	 * Redirects back to the screen with the fixed words of the answer, and ends the request.
	 *
	 * @param Result $result    What the facade answered.
	 * @param string $operation The operation that was made.
	 */
	private function back( Result $result, string $operation ): void {
		$args     = array();
		$warnings = $result->data['warnings'] ?? array();
		$warnings = is_array( $warnings ) ? ApplyResult::known_warnings( $warnings ) : array();

		// The person returns to the layer the operation was made in, with its notice there: the redirect names it (a closed list) and ends with its id. screen_url() itself is the address of the configuration dialog.
		// The guide forms of the general settings (the llms.txt save and preview, and only they) return to their section there instead, when the posted marker names exactly that section.
		$layer   = self::OPERATION_LAYERS[ $operation ] ?? 'config';
		$general = in_array( $operation, array( 'llms', 'llms_preview' ), true ) ? AdminNavigation::general_return() : null;
		$base    = null !== $general && AdminNavigation::general_url( 'llms' ) === $general ? $general : $this->layer_url( self::layer_id( $layer ) );

		if ( 'approve_batch' === $operation ) {
			wp_safe_redirect( add_query_arg( array( self::LAYER => $layer ) + self::batch_query( $result ), $base ) );
			exit;
		}

		if ( array() !== $warnings ) {
			$args[ self::WARNINGS ] = implode( ',', $warnings );
		}

		if ( Result::NOTHING === $result->code ) {
			$args[ self::DONE ] = 'nothing';
		} elseif ( $result->ok() ) {
			$args[ self::DONE ] = $operation;

			if ( in_array( $operation, array( 'preview', 'batch_preview' ), true ) && isset( $result->data['preview'] ) ) {
				$args[ self::SHOW ] = (int) $result->data['preview'];
			}

			if ( 'sample_preview' === $operation && isset( $result->data['preview'] ) ) {
				$args[ self::SAMPLE ] = (int) $result->data['preview'];
			}

			if ( 'llms_preview' === $operation ) {
				$args[ self::GUIDE ] = 1;
			}

			if ( 'batch_preview' === $operation ) {
				$args[ self::DONE ] = 'batch_preview';
			}
		} else {
			$args[ self::ERROR ] = $result->code;

			if ( '' !== $result->detail && 1 === preg_match( '/^[a-z_0-9:]{1,60}$/D', $result->detail ) ) {
				$args[ self::DETAIL ] = str_replace( ':', '_', $result->detail );
			}
		}

		$args[ self::LAYER ] = $layer;

		wp_safe_redirect( add_query_arg( $args, $base ) );
		exit;
	}

	/**
	 * The element id of a layer, from its fixed word.
	 *
	 * @param string $word config, workspace, guide or sampling.
	 */
	private static function layer_id( string $word ): string {
		return match ( $word ) {
			'workspace' => self::LAYER_WORKSPACE,
			'guide' => self::LAYER_GUIDE,
			'sampling' => self::LAYER_SAMPLING,
			default => self::LAYER_CONFIG,
		};
	}

	/**
	 * Prints the hidden fields of a form: the action, the operation, the revision and the nonce of the operation.
	 *
	 * @param string $operation The operation.
	 * @param int    $revision  The revision the form was built from.
	 */
	private function hidden( string $operation, int $revision ): void {
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" /><input type="hidden" name="operation" value="' . esc_attr( $operation ) . '" /><input type="hidden" name="revision" value="' . esc_attr( (string) $revision ) . '" />';
		echo wp_kses( AdminNavigation::return_field( $this->section ), Kses::admin() );
		if ( '' === $this->section ) {
			wp_nonce_field( self::NONCE_PREFIX . $operation );

			return;
		}

		// The same field wp_nonce_field() prints (name, value, referer), with a DOM id of its own: several forms of one page (the general settings) must not all be "_wpnonce".
		echo '<input type="hidden" id="' . esc_attr( 'magneroseo-ai-nonce-' . $operation ) . '" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::NONCE_PREFIX . $operation ) ) . '" />';
		wp_referer_field();
	}

	/**
	 * The operation the request names, or null when it names none that exists.
	 */
	private function posted_operation(): ?string {
		// The operation is the one whose nonce the request carries: the posted operation field is not read before a nonce is verified.
		foreach ( self::OPERATIONS as $operation ) {
			if ( isset( $_POST['_wpnonce'] ) && false !== wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::NONCE_PREFIX . $operation ) ) {
				return $operation;
			}
		}

		return null;
	}

	/**
	 * The posted fields, unslashed; empty unless the nonce of the operation verifies.
	 *
	 * @param string $operation The operation whose nonce was accepted.
	 * @param string $field     The name of the field that carries the nonce.
	 * @return array<array-key, mixed>
	 */
	private function posted_fields( string $operation, string $field = '_wpnonce' ): array {
		if ( ! isset( $_POST[ $field ] ) || false === wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ $field ] ) ), self::NONCE_PREFIX . $operation ) ) {
			return array();
		}

		// Tags are stripped while percent-encoding and line breaks stay intact; the service still judges every value strictly.
		$posted = isset( $_POST[ self::FIELD ] ) && is_array( $_POST[ self::FIELD ] ) ? map_deep( wp_unslash( $_POST[ self::FIELD ] ), 'wp_strip_all_tags' ) : array();

		return is_array( $posted ) ? $posted : array();
	}

	/**
	 * One field of the posted array as text; empty when it is missing or not a text.
	 *
	 * @param array<array-key, mixed> $input The posted fields.
	 * @param string                  $key   The name of the field.
	 */
	private function text_of( array $input, string $key ): string {
		return is_string( $input[ $key ] ?? null ) ? $input[ $key ] : '';
	}

	/**
	 * One field of the posted array as a whole number from zero up; zero when it is missing or not plain digits.
	 *
	 * @param array<array-key, mixed> $input The posted fields.
	 * @param string                  $key   The name of the field.
	 */
	private function number_of( array $input, string $key ): int {
		$text = is_string( $input[ $key ] ?? null ) ? trim( $input[ $key ] ) : '';

		return 1 === preg_match( '/\A(?:0|[1-9][0-9]{0,15})\z/', $text ) ? (int) $text : 0;
	}

	/**
	 * The post types the form ticked: a list of names; an empty list when none was.
	 *
	 * @param array<array-key, mixed> $input The posted fields.
	 * @return list<string>
	 */
	private function types_of( array $input ): array {
		$types = array();

		foreach ( is_array( $input['types'] ?? null ) ? $input['types'] : array() as $type ) {
			if ( is_string( $type ) ) {
				$types[] = $type;
			}
		}

		return $types;
	}

	/**
	 * One posted whole number from zero up; zero when it is missing or not plain digits.
	 *
	 * @param string $key       The name of the field.
	 * @param string $operation The operation whose nonce handle() accepted.
	 */
	private function posted_number( string $key, string $operation ): int {
		if ( ! isset( $_POST['_wpnonce'] ) || false === wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::NONCE_PREFIX . $operation ) ) {
			return 0;
		}

		$text = isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';

		return 1 === preg_match( '/\A(?:0|[1-9][0-9]{0,15})\z/', $text ) ? (int) $text : 0;
	}

	/**
	 * A word of the query string, cleaned. Navigation only: nothing is changed by a request that carries it.
	 *
	 * @param string $key The query word.
	 */
	private function query_word( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only: the notice after a change changes nothing, and the value is read as one word of a fixed list.
		return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_key( wp_unslash( $_GET[ $key ] ) ) : '';
	}

	/**
	 * A whole number of the query string, zero when it is missing or not plain digits.
	 *
	 * @param string $key The query word.
	 */
	private function query_number( string $key ): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only: the number only chooses which preview is shown again; the preview is shown to its owner only, and nothing is changed by a request that carries it.
		$text = isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';

		return 1 === preg_match( '/\A(?:0|[1-9][0-9]{0,15})\z/', $text ) ? (int) $text : 0;
	}

	/**
	 * The time as the site shows it.
	 *
	 * @param int $time The Unix time.
	 */
	private static function time_text( int $time ): string {
		return (string) wp_date( get_option( 'date_format', 'Y-m-d' ) . ' ' . get_option( 'time_format', 'H:i' ), $time );
	}

	/**
	 * Dollars as text from micro dollars (up to six decimals, no trailing zeros); an empty text for none.
	 *
	 * @param int $micro The micro dollars.
	 */
	private static function dollars( int $micro ): string {
		if ( $micro < 1 ) {
			return '';
		}

		return rtrim( rtrim( number_format( $micro / 1000000, 6, '.', '' ), '0' ), '.' );
	}

	/**
	 * The words of a kind of suggestion.
	 *
	 * @param string $kind A kind.
	 */
	private static function kind_text( string $kind ): string {
		return match ( $kind ) {
			Kind::TITLE => __( 'SEO title', 'magnero-seo' ),
			Kind::DESCRIPTION => __( 'SEO description', 'magnero-seo' ),
			Kind::FAQ => __( 'FAQ entry', 'magnero-seo' ),
			Kind::HOWTO => __( 'How-to entry', 'magnero-seo' ),
			Kind::ALT => __( 'Image text', 'magnero-seo' ),
			default => $kind,
		};
	}

	/**
	 * The words of the state of a draft.
	 *
	 * @param string $state A state.
	 */
	private static function state_text( string $state ): string {
		return match ( $state ) {
			'pending' => __( 'Waiting for your decision', 'magnero-seo' ),
			'applying' => __( 'Write result awaiting confirmation', 'magnero-seo' ),
			'applied' => __( 'Written', 'magnero-seo' ),
			'unchanged' => __( 'Already matches; nothing written', 'magnero-seo' ),
			'rejected' => __( 'Rejected', 'magnero-seo' ),
			'stale' => __( 'Out of date (the page, the model or the prompts changed)', 'magnero-seo' ),
			default => $state,
		};
	}

	/**
	 * The words of a flag of a suggestion.
	 *
	 * @param string $flag A flag.
	 */
	private static function flag_text( string $flag ): string {
		if ( 1 === preg_match( '/^(answer|step)_([0-9]+)_not_in_page$/D', $flag, $found ) ) {
			return 'answer' === $found[1]
				? sprintf( /* translators: %d: number of the answer */ __( 'Answer %d is not word for word in the page', 'magnero-seo' ), (int) $found[2] )
				: sprintf( /* translators: %d: number of the step */ __( 'Step %d is not word for word in the page', 'magnero-seo' ), (int) $found[2] );
		}

		return match ( $flag ) {
			'same_as_current' => __( 'Same as it is now', 'magnero-seo' ),
			'review_required' => __( 'Read it before you use it', 'magnero-seo' ),
			'needs_visible_content' => __( 'Only shown to visitors when its content is on the page', 'magnero-seo' ),
			default => $flag,
		};
	}

	/**
	 * The words of the state of the guide.
	 *
	 * @param string $state A state of the guide.
	 */
	private static function guide_text( string $state ): string {
		return match ( $state ) {
			'ok' => __( 'The guide can be served.', 'magnero-seo' ),
			'disabled' => __( 'The guide is off, or no group is chosen.', 'magnero-seo' ),
			'site_private' => __( 'The site asks search engines not to index it, so no guide is published.', 'magnero-seo' ),
			'subpath_home' => __( 'The address of the site has a path; the guide is only offered at the root of the site.', 'magnero-seo' ),
			'no_content' => __( 'No public page was left to name, so there is no guide.', 'magnero-seo' ),
			'over_budget' => __( 'The guide would be larger than its limits, so it is not served.', 'magnero-seo' ),
			'scan_limit' => __( 'A group could not be completed inside what may be scanned, so there is no guide.', 'magnero-seo' ),
			default => __( 'The guide could not be made right now.', 'magnero-seo' ),
		};
	}

	/**
	 * The words about a physical llms.txt file.
	 *
	 * @param string $state present, absent or unknown.
	 */
	private static function file_text( string $state ): string {
		return match ( $state ) {
			'present' => __( 'A file was found. The web server answers it before WordPress, so the guide of this plugin is not seen at that address.', 'magnero-seo' ),
			'absent' => __( 'No file was found in the folders this plugin can look at. That does not prove that the address is served by WordPress.', 'magnero-seo' ),
			default => __( 'Unknown: the folders could not be looked at. Open the address in a browser to see what is served.', 'magnero-seo' ),
		};
	}

	/**
	 * The sentence for a reason a call cannot be made.
	 *
	 * @param string $word The reason word.
	 */
	private static function blocker_text( string $word ): string {
		return match ( $word ) {
			'disabled' => __( 'This is switched off. Nothing was sent.', 'magnero-seo' ),
			'no_model' => __( 'Choose a model first.', 'magnero-seo' ),
			'no_key' => __( 'Store an API key first.', 'magnero-seo' ),
			'no_budget' => __( 'Set a token cap for the day and for the month first (0 means nothing may be spent).', 'magnero-seo' ),
			'key_missing' => __( 'There is no usable key.', 'magnero-seo' ),
			'images_disabled' => __( 'Sending images is switched off in the settings. Nothing was sent.', 'magnero-seo' ),
			'ai_disabled' => __( 'The AI suggestions are switched off. Switch them on first.', 'magnero-seo' ),
			'ai_no_model', 'ai_no_key', 'ai_no_budget' => __( 'The AI suggestions are not set up yet (a model, a key and a budget are needed).', 'magnero-seo' ),
			default => __( 'This cannot be used right now. Nothing was sent.', 'magnero-seo' ),
		};
	}

	/**
	 * The sentence for a field that was refused.
	 *
	 * @param string $field The detail word of the answer.
	 */
	private static function invalid_text( string $field ): string {
		return match ( $field ) {
			'confirm' => __( 'Tick the box to confirm.', 'magnero-seo' ),
			'key' => __( 'That is not the shape of an API key. Nothing was stored.', 'magnero-seo' ),
			'model' => __( 'That is not a model of the list.', 'magnero-seo' ),
			'max_tokens' => __( 'That number of tokens is out of bounds.', 'magnero-seo' ),
			'types' => __( 'Those post types were refused.', 'magnero-seo' ),
			'retention' => __( 'That number of days is out of bounds.', 'magnero-seo' ),
			'budget' => __( 'Those caps were refused.', 'magnero-seo' ),
			'prices' => __( 'Those prices were refused: use dollars with at most six decimals.', 'magnero-seo' ),
			'nothing' => __( 'Nothing was chosen.', 'magnero-seo' ),
			'text', 'groups', 'brands', 'prompts', 'sampling', 'part' => __( 'Something you typed was refused: texts must be plain (no angle brackets), within their length, and lists within their limits. Nothing was changed.', 'magnero-seo' ),
			'forbidden', 'not_public', 'type_not_chosen', 'empty', 'kind', 'not_found' => __( 'That page cannot be sent: it has to be public (not a draft, private or password protected), of a chosen post type, with some text, and one you may edit.', 'magnero-seo' ),
			'items' => __( 'The ticked drafts could not be read (tick between one and twenty drafts, each once). Nothing was changed.', 'magnero-seo' ),
			'image_ack' => __( 'Tick the box that says you looked at the exact image. Nothing was sent.', 'magnero-seo' ),
			'image_digest', 'image_reviews', 'image' => __( 'The acknowledgment of the images is missing or is not for the images as they are now. Look at each image again. Nothing was sent.', 'magnero-seo' ),
			'images' => __( 'The choice about images was refused. Nothing was changed.', 'magnero-seo' ),
			'no_items', 'ids', 'id' => __( 'None of those pages can be sent. Check the IDs.', 'magnero-seo' ),
			default => __( 'The request was refused. Nothing was changed.', 'magnero-seo' ),
		};
	}

	/**
	 * The sentence for a change that was based on something that is no longer so.
	 *
	 * @param string $word The detail word.
	 */
	private static function stale_text( string $word ): string {
		return match ( $word ) {
			'changed', 'content' => __( 'The page, the model, the ceiling or the prompts changed since this was shown, so nothing was sent. Show it again.', 'magnero-seo' ),
			'model', 'key', 'prompt' => __( 'The model, the key or the prompts changed, so this is out of date. Nothing was sent or written.', 'magnero-seo' ),
			'digest', 'conflict' => __( 'What you approved is not what is stored now. Nothing was written. Open the draft again.', 'magnero-seo' ),
			'selection' => __( 'The ticked drafts do not match an approval that is already under way. Nothing new was written. Reload the page and check the drafts.', 'magnero-seo' ),
			'object_conflict', 'stale_field' => __( 'Two ticked suggestions are for the same page and field, or the page changed since the draft was made. Nothing was written. Tick one suggestion for each page, or make the draft again.', 'magnero-seo' ),
			default => __( 'The data changed after this page was opened, so nothing was changed. Reload the page and try again.', 'magnero-seo' ),
		};
	}

	/**
	 * The sentence for a key store that cannot be opened.
	 *
	 * @param string $state The state word of the store.
	 */
	private static function locked_text( string $state ): string {
		return match ( $state ) {
			'no_key' => __( 'The key store is locked: no encryption key is available, so nothing can be read or saved. Define MAGNERO_SEO_SECRET_KEY or the six salts in wp-config.php.', 'magnero-seo' ),
			'key_changed' => __( 'The stored key was encrypted with a different server key or for another site address. Put the previous key or address back to unlock it. Nothing was changed or deleted.', 'magnero-seo' ),
			'corrupt' => __( 'The stored key is damaged and cannot be opened. It was left as it is.', 'magnero-seo' ),
			'newer' => __( 'The stored key was written by a newer version of this plugin. It was left as it is.', 'magnero-seo' ),
			'no_cipher' => __( 'This PHP has no libsodium, so the key cannot be stored.', 'magnero-seo' ),
			default => __( 'The key store cannot be used right now. Nothing was changed.', 'magnero-seo' ),
		};
	}

	/**
	 * The sentence for a call the budget does not allow.
	 *
	 * @param string $word The detail word.
	 */
	private static function budget_text( string $word ): string {
		return match ( $word ) {
			'no_budget' => __( 'A cap is 0, so nothing may be spent. Set the caps first.', 'magnero-seo' ),
			'day_cap' => __( 'The budget of today has no room for this call. Nothing was sent.', 'magnero-seo' ),
			'month_cap' => __( 'The budget of this month has no room for this call. Nothing was sent.', 'magnero-seo' ),
			'over_ceiling' => __( 'The provider counted more input than the worst case that was shown, so the call was not made.', 'magnero-seo' ),
			default => __( 'The budget does not allow this call. Nothing was sent.', 'magnero-seo' ),
		};
	}

	/**
	 * The sentence for a consent that is missing or does not apply.
	 *
	 * @param string $word The detail word.
	 */
	private static function consent_text( string $word ): string {
		return match ( $word ) {
			'mismatch' => __( 'The numbers you confirmed are not the ones that were shown. Nothing was sent. Show it again.', 'magnero-seo' ),
			'spent' => __( 'This agreement was used already (one agreement pays for one call), or it is not open. Nothing was sent.', 'magnero-seo' ),
			'expired' => __( 'This agreement expired. Show what would be sent again.', 'magnero-seo' ),
			default => __( 'There is no valid agreement for this. Nothing was sent.', 'magnero-seo' ),
		};
	}

	/**
	 * The sentence for something that is not there yet.
	 *
	 * @param string $word The detail word.
	 */
	private static function unavailable_text( string $word ): string {
		return match ( $word ) {
			'applier_unavailable', 'not_wired' => __( 'Writing this kind of suggestion to a page is not available yet, so nothing was written. The draft stays as it is.', 'magnero-seo' ),
			'image_unverified', 'images_closed' => __( 'Image suggestions are currently unavailable. Nothing was sent.', 'magnero-seo' ),
			'images_disabled', 'image_disabled', 'no_images' => __( 'Sending images is switched off in the settings. Nothing was sent.', 'magnero-seo' ),
			default => self::blocker_text( $word ),
		};
	}

	/**
	 * The sentence for a call the provider did not answer in a usable way.
	 *
	 * @param string $word The detail word.
	 */
	private static function provider_text( string $word ): string {
		if ( str_starts_with( $word, 'invalid_' ) ) {
			return __( 'The model answered, but the answer did not pass the checks (it must be plain text of the right shape, with no markup or links). No draft was made; the tokens it used are counted.', 'magnero-seo' );
		}

		return match ( $word ) {
			'rate_limit_error', 'overloaded_error', 'timeout_error', 'api_error' => __( 'The provider could not take the request right now. Nothing was made. Do not assume it was free: it is counted until the ledger says otherwise. It is not tried again by itself.', 'magnero-seo' ),
			'authentication_error', 'permission_error', 'billing_error' => __( 'The provider refused the key or the account (authentication, permission or billing). Check the key in your account.', 'magnero-seo' ),
			'invalid_request_error', 'request_too_large', 'not_found_error' => __( 'The provider refused the request as it was made. Nothing was made.', 'magnero-seo' ),
			'refusal' => __( 'The model declined to answer. No draft was made; the tokens it used are counted.', 'magnero-seo' ),
			'max_tokens', 'unexpected' => __( 'The answer was incomplete or not usable. No draft was made; the tokens it used are counted.', 'magnero-seo' ),
			'timeout', 'transport', 'unknown' => __( 'No answer arrived in time. The call may or may not have been processed, so its tokens stay counted and it is not tried again by itself.', 'magnero-seo' ),
			default => str_starts_with( $word, 'count_' )
				? __( 'The provider could not count the input, so the call was not made. Nothing was spent.', 'magnero-seo' )
				: __( 'The call did not give a usable answer. Nothing was made, and what it may have cost is counted.', 'magnero-seo' ),
		};
	}
}
