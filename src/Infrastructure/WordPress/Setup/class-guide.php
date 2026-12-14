<?php
/**
 * The service of the setup guide: answers, skips, review, apply and restart.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Setup;

use Closure;
use InvalidArgumentException;
use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\Setup\Defaults;
use MagneroSEO\Domain\Setup\Progress;
use MagneroSEO\Domain\Setup\Review;
use MagneroSEO\Domain\Setup\Steps;
use MagneroSEO\Domain\Setup\StepInput;
use MagneroSEO\Domain\SettingsSchema;
use MagneroSEO\Infrastructure\WordPress\Localization\SettingsIssueMessages;

/**
 * The setup guide as a transport-free service: it takes a capability closure and answers with plain arrays, so the screen of the guide and any later
 * REST or MCP route share one set of rules. The settings themselves stay in the one settings document and its repository (there is no second store
 * and no second schema); the guide only keeps its own progress (ProgressStore) and a draft of answers that wait for the review.
 *
 *  - Every call checks the capability first (the screen hands in the permission of the site settings through the gate, which today is
 *    manage_options), then the state of the progress document (a newer or damaged one is never written: "blocked"), then the revision the form was
 *    printed from (another tab moved the guide on: "stale"; nothing is written and the screen shows the saved progress).
 *  - Answering a step validates only the settings that were supplied, with the schema of the settings, and keeps nothing when any is refused. It writes
 *    no setting: the answers wait in the draft.
 *  - Skipping a step records that it was passed over and drops its answers from the draft. A skipped step is never reported as answered.
 *  - Applying is the one place settings are written, as one batch, and only after the review: every step must be answered or skipped, the fingerprint
 *    of the settings the review compared with must still be the fingerprint of the stored settings (otherwise "settings_changed": somebody changed
 *    them in between and the review is printed again), and settings that cannot be written ("settings_blocked": a newer or damaged settings document)
 *    stop it. Only the answered settings whose value really differs are patched, so every other setting is carried over untouched; the noindex
 *    choices, the sitemap details, the redirect hosts and the retention choice are not part of any step. The settings have no revision counter of their
 *    own, so the guide reads them ONCE (a snapshot: the document, its fingerprint and the basis of the write), compares the fingerprint of that read with
 *    the one of the review, derives the new document from that read and writes it by a conditional write on the exact bytes that were read: a setting that
 *    anybody changed after that read, however late and however unrelated to the steps (the redirect hosts, the deletion of the data on uninstall), makes
 *    the write a conflict that changes nothing ("settings_changed"), never an overwrite. A write that the database refused is "failed", told apart from a
 *    changed document by reading the settings again. If the settings were written but the progress could not be recorded the answer is "unrecorded" and
 *    says so: nothing is claimed that was not stored.
 *  - Restarting forgets the progress and the draft. It never touches the settings or any other SEO data.
 *  - The preflight (fill_defaults()) is the other place settings are written, and only on a posted request: it fills the identity settings that are still empty
 *    with the title of the site and the logo of the theme (Defaults::missing()), bound to the fingerprint the screen showed and written by the same conditional
 *    write, so a value that is set is never written over. The snapshot only proposes it ("defaults"); reading writes nothing.
 *
 * @phpstan-type Answer array{status: string, issues: Issue[], revision: int, fields: string[], pending: string[]}
 */
final class Guide {

	public const OK               = 'ok';
	public const FORBIDDEN        = 'forbidden';
	public const INVALID          = 'invalid_input';
	public const STALE            = 'stale';
	public const BLOCKED          = 'blocked';
	public const FINISHED         = 'finished';
	public const INCOMPLETE       = 'incomplete';
	public const SETTINGS_CHANGED = 'settings_changed';
	public const SETTINGS_BLOCKED = 'settings_blocked';
	public const UNRECORDED       = 'unrecorded';
	public const FAILED           = 'failed';

	/**
	 * Creates the service.
	 *
	 * @param ProgressStore $progress The store of the progress.
	 * @param SettingsPort  $settings The settings document, through the settings repository.
	 * @param Closure       $can      Gives true while the current person may run the guide (it changes site settings).
	 * @param Closure|null  $clock    Gives the Unix time; time() when null.
	 * @param Closure|null  $actor    Gives the ID of the current user; get_current_user_id() when null.
	 * @param Closure|null  $facts    Gives what the site knows about itself for the preflight (see Defaults::missing() and local_facts()); without it the preflight proposes and fills nothing.
	 */
	public function __construct(
		private readonly ProgressStore $progress,
		private readonly SettingsPort $settings,
		private readonly Closure $can,
		private readonly ?Closure $clock = null,
		private readonly ?Closure $actor = null,
		private readonly ?Closure $facts = null,
	) {
	}

	/**
	 * What the screen needs: the progress, the stored settings, the review of the draft and the fingerprint the review is bound to. Nothing is written.
	 *
	 * @return array<string, mixed>
	 */
	public function snapshot(): array {
		if ( true !== ( $this->can )() ) {
			return array( 'status' => self::FORBIDDEN );
		}

		$read     = $this->progress->inspect();
		$progress = $read['progress'];
		$taken    = $this->settings->snapshot();
		$settings = $taken->settings->to_array();

		return array(
			'status'           => self::OK,
			'state'            => $read['state'],
			'blocked'          => $this->progress->blocker(),
			'revision'         => $progress->revision(),
			'progress'         => $progress,
			'settings'         => $settings,
			'settings_blocked' => $taken->blocker,
			'fingerprint'      => $taken->fingerprint(),
			'changes'          => Review::changes( $settings, $progress->draft() ),
			'defaults'         => $this->proposed( $settings, $progress ),
		);
	}

	/**
	 * The preflight: fills the settings that are still empty with what the site knows about itself (Defaults::missing()), as one conditional write over ONE read of
	 * the settings. It is bound to the fingerprint of the settings the screen showed, like the apply step: if they changed in between nothing is written
	 * ("settings_changed"), and the write itself is a conditional write on the exact bytes that were read, so a value somebody stored after that read is never
	 * written over. A setting the draft already answers is left to the review (the owner's answer wins), and the progress is not changed: the guide stays where it was.
	 * Nothing is sent anywhere.
	 *
	 * @param int    $revision    The revision of the progress the form was printed from.
	 * @param string $fingerprint The fingerprint of the settings the screen showed.
	 * @return array<string, mixed>
	 * @phpstan-return Answer
	 */
	public function fill_defaults( int $revision, string $fingerprint ): array {
		$gate = $this->gate( $revision );

		if ( null !== $gate ) {
			return $gate;
		}

		$progress = $this->progress->get();
		$taken    = $this->settings->snapshot();

		if ( null !== $taken->blocker ) {
			return self::answer( self::SETTINGS_BLOCKED, array(), $progress->revision() );
		}

		if ( '' === $fingerprint || ! hash_equals( $taken->fingerprint(), $fingerprint ) ) {
			return self::answer( self::SETTINGS_CHANGED, array(), $progress->revision() );
		}

		$patch = $this->proposed( $taken->settings->to_array(), $progress );

		if ( array() === $patch ) {
			return self::answer( self::OK, array(), $progress->revision() );
		}

		$saved = $this->settings->save_from( $taken, $taken->settings->with_patch( $patch ) );

		if ( SettingsPort::SAVED !== $saved ) {
			return self::answer( $this->unsaved( $saved, $taken ), array(), $progress->revision() );
		}

		return self::answer( self::OK, array(), $progress->revision(), array_keys( $patch ) );
	}

	/**
	 * What the preflight would fill in these settings: the missing defaults, without the settings the draft already answers.
	 *
	 * @param array<string, mixed> $settings The settings document.
	 * @param Progress             $progress The progress, with its draft.
	 * @return array<string, mixed>
	 */
	private function proposed( array $settings, Progress $progress ): array {
		return array_diff_key( Defaults::missing( $settings, $this->site_facts() ), $progress->draft() );
	}

	/**
	 * The facts the closure of the constructor gives; none (so the preflight proposes nothing) when no closure was given.
	 *
	 * @return array<string, mixed>
	 */
	private function site_facts(): array {
		$facts = null === $this->facts ? array() : ( $this->facts )();

		return is_array( $facts ) ? $facts : array();
	}

	/**
	 * What this site knows about itself, read locally from WordPress: the title of the site and the logo of the theme (only an attachment that is an image). The
	 * closure the screen hands to the constructor; nothing is sent anywhere.
	 *
	 * @return array{site_name: string, logo_id: int}
	 */
	public static function local_facts(): array {
		$name = get_option( 'blogname' );
		$logo = (int) get_theme_mod( 'custom_logo', 0 );

		return array(
			'site_name' => is_string( $name ) ? $name : '',
			'logo_id'   => $logo > 0 && wp_attachment_is_image( $logo ) ? $logo : 0,
		);
	}

	/**
	 * Records the answers of one step. Nothing is written to the settings.
	 *
	 * @param string                  $step     The step id.
	 * @param array<array-key, mixed> $fields   The posted answers by setting key, as text.
	 * @param int                     $revision The revision of the progress the form was printed from.
	 * @return array<string, mixed>
	 * @phpstan-return Answer
	 */
	public function save_step( string $step, array $fields, int $revision ): array {
		$gate = $this->gate( $revision );

		if ( null !== $gate ) {
			return $gate;
		}

		$progress = $this->progress->get();

		if ( $progress->is_finished() ) {
			return self::answer( self::FINISHED, array(), $progress->revision() );
		}

		// The answers are judged against the settings as they are now, so that a template may use the variables of the registered ACF mappings (and only those). The settings of this ONE snapshot
		// are also the basis the refusals are presented against.
		$current = $this->settings->snapshot()->settings;
		$parsed  = StepInput::parse( $step, $fields, $current );

		if ( array() !== $parsed['issues'] ) {
			$projected = SettingsIssueMessages::project( $parsed['issues'], self::presentation_input( $step, $fields ), null, null, $current );

			return self::answer( self::INVALID, self::presented( $projected ), $progress->revision() );
		}

		try {
			$next = $progress->with_saved( $step, $parsed['patch'], $this->now(), $this->user() );
		} catch ( InvalidArgumentException ) {
			return self::answer( self::INVALID, array( new Issue( 'step', 'unknown_step', __( 'This step takes no answers.', 'magnero-seo' ) ) ), $progress->revision() );
		}

		return $this->store( $next, $revision );
	}

	/**
	 * Records that one step was skipped: its answers leave the draft and nothing of it is applied.
	 *
	 * @param string $step     The step id.
	 * @param int    $revision The revision of the progress the form was printed from.
	 * @return array<string, mixed>
	 * @phpstan-return Answer
	 */
	public function skip_step( string $step, int $revision ): array {
		$gate = $this->gate( $revision );

		if ( null !== $gate ) {
			return $gate;
		}

		$progress = $this->progress->get();

		if ( $progress->is_finished() ) {
			return self::answer( self::FINISHED, array(), $progress->revision() );
		}

		try {
			$next = $progress->with_skipped( $step, $this->now(), $this->user() );
		} catch ( InvalidArgumentException ) {
			return self::answer( self::INVALID, array( new Issue( 'step', 'unknown_step', __( 'This step takes no answers.', 'magnero-seo' ) ) ), $progress->revision() );
		}

		return $this->store( $next, $revision );
	}

	/**
	 * Applies the reviewed answers to the settings as one batch and finishes the guide; with nothing to change it only finishes the guide.
	 *
	 * @param int    $revision    The revision of the progress the review was printed from.
	 * @param string $fingerprint The fingerprint of the settings the review compared the answers with.
	 * @return array<string, mixed>
	 * @phpstan-return Answer
	 */
	public function apply( int $revision, string $fingerprint ): array {
		$gate = $this->gate( $revision );

		if ( null !== $gate ) {
			return $gate;
		}

		$progress = $this->progress->get();
		$pending  = $progress->pending();

		if ( $progress->is_finished() ) {
			return self::answer( self::FINISHED, array(), $progress->revision() );
		}

		if ( array() !== $pending ) {
			return self::answer( self::INCOMPLETE, array(), $progress->revision(), array(), $pending );
		}

		// ONE read of the settings: the blocker, the document the fingerprint is made of, the document the answers are applied to and the basis the write is bound to are all of it. A later read
		// (another question to the port, a cache that was refreshed) can not change which settings were reviewed and which are written over.
		$taken = $this->settings->snapshot();

		if ( null !== $taken->blocker ) {
			return self::answer( self::SETTINGS_BLOCKED, array(), $progress->revision() );
		}

		if ( '' === $fingerprint || ! hash_equals( $taken->fingerprint(), $fingerprint ) ) {
			return self::answer( self::SETTINGS_CHANGED, array(), $progress->revision() );
		}

		$current = $taken->settings;
		$fields  = Review::fields( $current->to_array(), $progress->draft() );

		if ( array() === $fields ) {
			return $this->store( $progress->with_finished_unchanged( $this->now(), $this->user() ), $revision );
		}

		$patch = array_intersect_key( $progress->draft(), array_flip( $fields ) );

		// The registry may have lost a mapping since the step was answered: the answers are judged once more against the very settings they are applied to, and a template that
		// would now name an unregistered variable is refused whole (nothing is written, the progress stays).
		$again = SettingsSchema::parse( $patch, null, null, $current );

		if ( array() !== $again['issues'] ) {
			return self::answer( self::INVALID, SettingsIssueMessages::project( $again['issues'], $patch, null, null, $current ), $progress->revision() );
		}

		$saved = $this->settings->save_from( $taken, $current->with_patch( $patch ) );

		if ( SettingsPort::SAVED !== $saved ) {
			return self::answer( $this->unsaved( $saved, $taken ), array(), $progress->revision() );
		}

		$recorded = $this->store( $progress->with_applied( $fields, $this->now(), $this->user() ), $revision );

		if ( self::OK === $recorded['status'] ) {
			$recorded['fields'] = $fields;

			return $recorded;
		}

		// The settings were written and the progress was not: say exactly that.
		return self::answer( self::UNRECORDED, array(), $this->progress->get()->revision(), $fields );
	}

	/**
	 * What a write that did not save came to, as the guide words it. A conflict is "settings_changed" and a newer or damaged document is "settings_blocked", as the port said. Anything else is told
	 * apart by reading the settings again: if they are no longer the ones that were reviewed (their fingerprint is not the fingerprint of the snapshot) somebody changed them, which is "settings_changed"
	 * whatever the port could tell; if they are exactly what was reviewed the write itself failed, which is "failed". Nothing is written either way.
	 *
	 * @param string           $saved The answer of the port.
	 * @param SettingsSnapshot $taken The snapshot that was reviewed and written over.
	 */
	private function unsaved( string $saved, SettingsSnapshot $taken ): string {
		if ( SettingsPort::CONFLICT === $saved ) {
			return self::SETTINGS_CHANGED;
		}

		if ( SettingsPort::BLOCKED === $saved ) {
			return self::SETTINGS_BLOCKED;
		}

		return hash_equals( $taken->fingerprint(), $this->settings->snapshot()->fingerprint() ) ? self::FAILED : self::SETTINGS_CHANGED;
	}

	/**
	 * Forgets the progress and the draft so that the guide can be done again. The settings and every other SEO value stay as they are.
	 *
	 * @param int $revision The revision of the progress the form was printed from.
	 * @return array<string, mixed>
	 * @phpstan-return Answer
	 */
	public function restart( int $revision ): array {
		$gate = $this->gate( $revision );

		if ( null !== $gate ) {
			return $gate;
		}

		return $this->store( $this->progress->get()->with_restart( $this->now(), $this->user() ), $revision );
	}

	/**
	 * The checks every change starts with: the capability, a progress document that may be written, and the revision of the form. The answer of the
	 * first one that fails, null when all pass.
	 *
	 * @param int $revision The revision of the progress the form was printed from.
	 * @return array<string, mixed>|null
	 * @phpstan-return Answer|null
	 */
	private function gate( int $revision ): ?array {
		if ( true !== ( $this->can )() ) {
			return self::answer( self::FORBIDDEN, array(), 0 );
		}

		$progress = $this->progress->get();

		if ( null !== $this->progress->blocker() ) {
			return self::answer( self::BLOCKED, array(), $progress->revision() );
		}

		if ( $progress->revision() !== $revision ) {
			return self::answer( self::STALE, array(), $progress->revision() );
		}

		return null;
	}

	/**
	 * Writes the next progress and words the outcome.
	 *
	 * @param Progress $next     The progress to store.
	 * @param int      $revision The revision it is based on.
	 * @return array<string, mixed>
	 * @phpstan-return Answer
	 */
	private function store( Progress $next, int $revision ): array {
		return match ( $this->progress->save( $next, $revision ) ) {
			ProgressStore::SAVED => self::answer( self::OK, array(), $next->revision() ),
			ProgressStore::STALE => self::answer( self::STALE, array(), $this->progress->get()->revision() ),
			ProgressStore::BLOCKED => self::answer( self::BLOCKED, array(), $this->progress->get()->revision() ),
			default => self::answer( self::FAILED, array(), $this->progress->get()->revision() ),
		};
	}

	/**
	 * The Unix time.
	 */
	private function now(): int {
		return null === $this->clock ? time() : (int) ( $this->clock )();
	}

	/**
	 * The ID of the current user.
	 */
	private function user(): int {
		return null === $this->actor ? get_current_user_id() : (int) ( $this->actor )();
	}

	/**
	 * The context the shared presentation of the settings issues needs: the input StepInput::parse hands to SettingsSchema::parse() (the coerced form) when it reaches the schema, built only from the keys the step takes whose values are
	 * text. A value that is not text was refused by StepInput itself and is never coerced, cast or read here, and a key of another step is never in it. When StepInput refused early (a step, an empty form, a key or a value that does
	 * not fit) the schema never judged this input; the shared presentation then finds no genuine report for those issues and leaves them as the objects they were. Nothing is read or written; it is no second validation (StepInput
	 * still decides the refusal), only the context SettingsIssueMessages checks the issues against.
	 *
	 * @param string                  $step   The step id.
	 * @param array<array-key, mixed> $fields What the form posted for the step, by setting key.
	 * @return array<array-key, mixed>
	 */
	private static function presentation_input( string $step, array $fields ): array {
		$allowed = Steps::fields( $step );
		$clean   = array();

		foreach ( $fields as $key => $value ) {
			if ( is_string( $key ) && is_string( $value ) && in_array( $key, $allowed, true ) ) {
				$clean[ $key ] = $value;
			}
		}

		return SettingsSchema::coerce_form( $clean );
	}

	/**
	 * The issues StepInput::parse just returned (after the shared presentation of the settings issues, which leaves any issue it does not know as the object it was), with the four fixed sentences of StepInput's own
	 * refusals asked from gettext at the moment they are shown. An issue is recognised by its exact path (or, for a refused answer, the setting it names), code and English sentence; anything else stays the object it was,
	 * and so does a recognised issue whose sentence gettext leaves as it is (English). Nothing is parsed, read or written again, keys and order are kept, and no text of the form is translated.
	 *
	 * @param Issue[] $issues The issues of the form StepInput::parse has just refused.
	 * @return Issue[]
	 */
	private static function presented( array $issues ): array {
		$presented = array();

		foreach ( $issues as $key => $issue ) {
			$message = match ( true ) {
				'step' === $issue->path && 'unknown_step' === $issue->code && 'This step takes no answers.' === $issue->message => __( 'This step takes no answers.', 'magnero-seo' ),
				'step' === $issue->path && 'empty' === $issue->code && 'The form sent no answer.' === $issue->message => __( 'The form sent no answer.', 'magnero-seo' ),
				'step' === $issue->path && 'unknown_key' === $issue->code && 'The form sent a setting that this step does not take.' === $issue->message => __( 'The form sent a setting that this step does not take.', 'magnero-seo' ),
				'invalid_type' === $issue->code && 'An answer was not text.' === $issue->message => __( 'An answer was not text.', 'magnero-seo' ),
				default => null,
			};

			$presented[ $key ] = null === $message || $message === $issue->message ? $issue : new Issue( $issue->path, $issue->code, $message );
		}

		return $presented;
	}

	/**
	 * Builds an answer.
	 *
	 * @param string   $status   The status word.
	 * @param Issue[]  $issues   The issues of a refused form.
	 * @param int      $revision The revision of the progress after the call.
	 * @param string[] $fields   The settings that were written.
	 * @param string[] $pending  The steps that still wait for an answer or a skip.
	 * @return array<string, mixed>
	 * @phpstan-return Answer
	 */
	private static function answer( string $status, array $issues, int $revision, array $fields = array(), array $pending = array() ): array {
		return array(
			'status'   => $status,
			'issues'   => $issues,
			'revision' => $revision,
			'fields'   => $fields,
			'pending'  => $pending,
		);
	}
}
