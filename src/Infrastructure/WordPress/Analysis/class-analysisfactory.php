<?php
/**
 * Builds the queue, the analysis, link and audit services and their three panels.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis;

use Closure;
use LogicException;
use MagneroSEO\Admin\AdminNavigation;
use MagneroSEO\Admin\AnalysisPanel;
use MagneroSEO\Admin\AuditPanel;
use MagneroSEO\Admin\LinksPanel;
use MagneroSEO\Domain\Analysis\Links\LinkIndexer;
use MagneroSEO\Domain\Analysis\Policy\EffectivePolicy;
use MagneroSEO\Domain\Migration\Lock;
use MagneroSEO\Domain\PageDefaults;
use MagneroSEO\Infrastructure\Queue\CronScheduler;
use MagneroSEO\Infrastructure\Queue\Handler;
use MagneroSEO\Infrastructure\Queue\Job;
use MagneroSEO\Infrastructure\Queue\Jobs;
use MagneroSEO\Infrastructure\Queue\OptionJobStore;
use MagneroSEO\Infrastructure\Queue\QueueLockStore;
use MagneroSEO\Infrastructure\Queue\QueueService;
use MagneroSEO\Infrastructure\Queue\Runner;
use MagneroSEO\Infrastructure\Queue\StorageNames;
use MagneroSEO\Infrastructure\Queue\SystemClock;
use MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing\Candidates;
use MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing\ContentWriter;
use MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing\EditRunner;
use MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing\HtmlEditor;
use MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing\JournalStore;
use MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing\LedgerStore;
use MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing\LinkEditHandler;
use MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing\LinkEditNames;
use MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing\LinkEditService;
use MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing\LinkEditView;
use MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing\Planner;
use MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing\RenderLinker;
use MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing\RuleStore;
use MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing\TargetPolicy;
use MagneroSEO\Infrastructure\WordPress\Analysis\Policy\ContentLocale;
use MagneroSEO\Infrastructure\WordPress\Analysis\Policy\PolicyNames;
use MagneroSEO\Infrastructure\WordPress\Analysis\Policy\PolicyService;
use MagneroSEO\Infrastructure\WordPress\Analysis\Policy\PolicyStore;
use MagneroSEO\Infrastructure\WordPress\Analysis\Rendering\ContentSource;
use MagneroSEO\Infrastructure\WordPress\Analysis\Rendering\DiviRenderer;
use MagneroSEO\Infrastructure\WordPress\Analysis\Rendering\ElementorRenderer;
use MagneroSEO\Infrastructure\WordPress\Analysis\Rendering\StandardRenderer;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use MagneroSEO\Infrastructure\WordPress\Multilingual\LanguageService;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use MagneroSEO\Infrastructure\WordPress\PluginInspector;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use WP_Post;

/**
 * The one place that knows how the pieces of the analysis, links and audit modules fit together, so that the plugin's bootstrap
 * needs one object instead of forty. Construction is lazy and cached: asking for a panel builds only what the panel needs, and
 * building anything registers nothing and touches no storage.
 *
 * Link editing (LNK-05 and LNK-06: the preview, confirmation, batches, rollback and the automatic link rules, with their screen and their queue handler) is built here too, but only
 * when the names of its storage are given (the tenth argument, from the register of owned data): without them link_edit() is null, the screen shows nothing of it, no handler is
 * registered and register_render() hooks nothing, so a site that does not register the names never has a row, a job or a hook of it.
 *
 * The analysis policy (ANA-04) is built here too and is always present: it needs the name of its one option (the eleventh argument, from the register of owned data). Without it the
 * analysis runs with the default policy, a change of the policy answers "unavailable" and nothing is ever stored for it. The content that the analysis and the link scan read comes
 * from one ContentSource (ANA-02, ADM-10), and the locale of the content from one ContentLocale (the twelfth argument may route it to a multilingual integration).
 *
 * Registration is separate and explicit: register_cron() hooks the queue tick (it creates no work; a job exists only after someone with permission starts one) and the run of the
 * event of one post (that event exists only after a save of keyphrases or a listener asked for it); register_admin() hooks the form targets of the panels; register_events() hooks the
 * listeners of the re-analysis on save (PostEvents). Every hook this class adds is a closure that builds nothing until it is needed: a request that saves nothing builds nothing, and
 * the hooks that WordPress fires for every meta row look at the key before they build anything.
 */
final class AnalysisFactory {

	/**
	 * Built objects by name.
	 *
	 * @var array<string, object>
	 */
	private array $built = array();

	/**
	 * Creates the factory.
	 *
	 * @param SettingsRepository   $settings        Site settings.
	 * @param MetaRepository       $post_meta       Magnero SEO meta of posts.
	 * @param ObjectSupport        $support         Supported post types.
	 * @param PluginInspector      $inspector       Facts about other SEO plugins.
	 * @param StorageNames         $names           The storage names (from the register of owned data).
	 * @param AdminNavigation      $navigation      The screens.
	 * @param Gates                $gates           Who may do what (defaults to manage_options; the object's own edit right is always asked first).
	 * @param Closure|null         $redirect_claims Receives an absolute path and returns whether an own redirect rule claims it; null to leave redirects unchecked.
	 * @param PageDefaults|null    $defaults        The defaults of single pages that optional modules know (the shop's own pages): the same object the head and the sitemaps ask, so an analysis or a link target never calls a page indexable that the head and the sitemaps call noindex; null for none.
	 * @param LinkEditNames|null   $link_names      The storage names of link editing (from the register of owned data); null leaves link editing unwired.
	 * @param PolicyNames|null     $policy_names    The option name of the analysis policy (from the register of owned data); null leaves the policy unwired: the analysis runs with the defaults, the policy cannot be stored, and every change of it answers "unavailable".
	 * @param Closure|null         $locale          Gives the locale of the content of a post for a multilingual integration (receives the post or null, returns a locale or null); null for the site locale.
	 * @param LanguageService|null $language        The multilingual layer, used only when no closure was given: the locale of a post is then the locale it names for that post. Null for none.
	 *
	 * @phpstan-param (Closure(WP_Post|null): (string|null))|null $locale
	 */
	public function __construct(
		private readonly SettingsRepository $settings,
		private readonly MetaRepository $post_meta,
		private readonly ObjectSupport $support,
		private readonly PluginInspector $inspector,
		private readonly StorageNames $names,
		private readonly AdminNavigation $navigation,
		private readonly Gates $gates = new Gates(),
		private readonly ?Closure $redirect_claims = null,
		private readonly ?PageDefaults $defaults = null,
		private readonly ?LinkEditNames $link_names = null,
		private readonly ?PolicyNames $policy_names = null,
		private readonly ?Closure $locale = null,
		private readonly ?LanguageService $language = null,
	) {
	}

	/**
	 * The queue service (start, cancel, retry, tick, status).
	 */
	public function queue(): QueueService {
		return $this->once(
			'queue',
			function (): QueueService {
				$jobs     = $this->jobs();
				$clock    = $this->clock();
				$handlers = $this->handlers();
				$runner   = new Runner( $jobs, $clock, $this->new_lock(), $handlers );

				return new QueueService( $jobs, $runner, $this->scheduler(), $clock, $handlers, Job::new_id( ... ) );
			}
		);
	}

	/**
	 * The scheduler of the queue tick (one WP-Cron event).
	 */
	public function scheduler(): CronScheduler {
		return $this->once( 'scheduler', fn (): CronScheduler => new CronScheduler( $this->names->tick_hook ) );
	}

	/**
	 * The content analysis service.
	 */
	public function analysis(): AnalysisService {
		return $this->once(
			'analysis',
			fn (): AnalysisService => new AnalysisService(
				$this->subjects(),
				$this->analysis_store(),
				$this->focus_store(),
				$this->gates,
				$this->support,
				$this->clock(),
				$this->policy(),
				// A save only asks for a background run of the post, for the person who saved: the event is built when it is asked for, not when the service is built.
				fn ( int $post_id, int $user_id ): bool => $this->post_events()->schedule( $post_id, $user_id, PostEvents::KIND_ASKED ),
				$this->content_locale()
			)
		);
	}

	/**
	 * The analysis policy (ANA-04): what an analysis runs with, and the one way to change it. It is always built (without the storage name it reads the defaults and refuses every
	 * change as "unavailable"); building it reads nothing.
	 */
	public function policy(): PolicyService {
		return $this->once( 'policy', fn (): PolicyService => new PolicyService( new PolicyStore( $this->options(), $this->policy_names ), $this->gates ) );
	}

	/**
	 * The one source of the text of a post that the content analysis and the link scan read (ANA-02, ADM-10): the standard blocks-and-shortcodes render, the builders' adapters,
	 * or the saved text when the policy asks for it. Building it renders nothing.
	 */
	public function content_source(): ContentSource {
		return $this->once( 'content_source', fn (): ContentSource => new ContentSource( fn (): string => $this->render_mode(), array( new ElementorRenderer(), new DiviRenderer(), new StandardRenderer() ) ) );
	}

	/**
	 * The locale of the content of a post (see ContentLocale). It is made once and handed to every consumer of this factory (the subject of a post, the service, the link suggestions, the link
	 * editing), so that none of them asks the multilingual layer on its own.
	 */
	public function content_locale(): ContentLocale {
		return $this->once( 'content_locale', fn (): ContentLocale => ContentLocale::for_language( $this->locale, $this->language ) );
	}

	/**
	 * The link and image scan service.
	 */
	public function links(): LinkService {
		return $this->once(
			'links',
			fn (): LinkService => new LinkService( new LinkIndexer( $this->link_store() ), $this->link_store(), $this->targets(), $this->options(), $this->names->links_option, $this->support, $this->focus_store(), $this->clock(), $this->content_source(), $this->content_locale() )
		);
	}

	/**
	 * The site audit service.
	 */
	public function audit(): AuditService {
		return $this->once(
			'audit',
			fn (): AuditService => new AuditService(
				new PostFactsReader( $this->subjects(), $this->analysis_store(), $this->links() ),
				new SiteFactsReader( $this->settings, $this->inspector ),
				new AuditStore( $this->documents(), $this->names->audit_meta ),
				$this->options(),
				$this->names->audit_option,
				$this->names->ignored_option,
				$this->clock()
			)
		);
	}

	/**
	 * The permission-checked operations (analyse or scan a post, keyphrases, ignore a finding, start, cancel, retry or run a job,
	 * clear the queue). This is the only door for a request: the forms use it, and REST, WP-CLI and MCP must too. The services that
	 * queue() and the other accessors return have batch and storage operations that never ask who is calling.
	 */
	public function actions(): Actions {
		return $this->once( 'actions', fn (): Actions => new Actions( $this->analysis(), $this->links(), $this->audit(), $this->queue(), $this->gates, $this->new_lock(), $this->clock(), $this->scheduler(), $this->link_edit(), $this->policy() ) );
	}

	/**
	 * The link editing service (internal: the door of the requests is actions()), null while the names of its storage are not given.
	 */
	public function link_edit(): ?LinkEditService {
		if ( null === $this->link_names ) {
			return null;
		}

		return $this->once(
			'link_edit',
			fn (): LinkEditService => new LinkEditService( $this->ledger_store(), $this->rule_store(), $this->journal_store(), $this->planner(), $this->edit_runner(), $this->queue(), $this->gates, $this->support, $this->clock() )
		);
	}

	/**
	 * The job box shared by the three panels.
	 */
	public function controls(): JobControls {
		return $this->once(
			'controls',
			fn (): JobControls => new JobControls(
				$this->queue(),
				$this->actions(),
				array(
					ContentAnalysisHandler::TYPE => $this->navigation->slug( 'content' ),
					LinkScanHandler::TYPE        => $this->navigation->slug( 'links' ),
					SiteAuditHandler::TYPE       => $this->navigation->slug( 'audit' ),
				),
				$this->gates
			)
		);
	}

	/**
	 * The panel of the "content" screen; call render() inside that screen.
	 */
	public function analysis_panel(): AnalysisPanel {
		return $this->once( 'analysis_panel', fn (): AnalysisPanel => new AnalysisPanel( $this->controls(), $this->analysis(), $this->navigation, $this->support, $this->names, $this->gates, $this->actions() ) );
	}

	/**
	 * The panel of the "links" screen; call render() inside that screen.
	 */
	public function links_panel(): LinksPanel {
		return $this->once( 'links_panel', fn (): LinksPanel => new LinksPanel( $this->controls(), $this->links(), $this->navigation, $this->support, $this->names, null !== $this->redirect_claims, $this->gates, $this->actions(), $this->link_edit_view() ) );
	}

	/**
	 * The panel of the "audit" screen; call render() inside that screen.
	 */
	public function audit_panel(): AuditPanel {
		return $this->once( 'audit_panel', fn (): AuditPanel => new AuditPanel( $this->controls(), $this->audit(), $this->navigation, $this->support, $this->names, $this->gates, $this->actions() ) );
	}

	/**
	 * Hooks the queue tick to its cron event, and the run of the event of one post (what a save of keyphrases, or a listener of register_events(), asked for). It creates no work, and
	 * the run builds nothing until the event fires.
	 */
	public function register_cron(): void {
		add_action( $this->names->tick_hook, array( $this, 'on_tick' ) );
		add_action( $this->names->post_hook, array( $this, 'on_post_event' ), 10, 4 );
	}

	/**
	 * Hooks the optional output-time linking (it changes what is sent to a visitor, never what is stored, and does nothing unless the owner switched it on in the rules).
	 * Called on every request by whoever boots the plugin; it hooks one filter, and only when link editing is wired.
	 */
	public function register_render(): void {
		if ( null !== $this->link_names ) {
			$this->render_linker()->register();
		}
	}

	/**
	 * The cron callback: one bounded batch of the oldest runnable job, and a request for the next tick while work remains.
	 */
	public function on_tick(): void {
		$this->queue()->tick();
	}

	/**
	 * The cron callback of the event of one post: for the person it was asked for, its analysis and then its links, or the system's link cleanup (see PostEvents::run()). An event of an
	 * older build carries the post ID only: it has no person, so it can only be the cleanup. Anything that is not exactly the shape of the arguments is not run.
	 *
	 * @param mixed $post_id The post id that the event was scheduled with.
	 * @param mixed $actor   The person it was asked for (a user ID), 0 for none.
	 * @param mixed $kind    The kind of the event (PostEvents::KIND_*).
	 * @param mixed $attempt How many times the run was put off.
	 */
	public function on_post_event( mixed $post_id = 0, mixed $actor = 0, mixed $kind = PostEvents::KIND_CLEAN, mixed $attempt = 0 ): void {
		if ( is_int( $post_id ) && $post_id > 0 && is_int( $actor ) && $actor >= 0 && is_string( $kind ) && is_int( $attempt ) && $attempt >= 0 ) {
			$this->post_events()->run( $post_id, $actor, $kind, $attempt );
		}
	}

	/**
	 * Hooks the listeners of the re-analysis on save (ANA-07): a save of a post, a post that stops being published, a post that is deleted, a change of the meta rows that the
	 * analysis depends on, and the save hooks of Elementor. Every listener is a closure that builds nothing until it has something to do, and none of them reads, renders or writes
	 * anything: an event only asks for the background event of one post (see PostEvents), and only while the policy allows an automatic analysis.
	 *
	 * Call it once, on every request (a save can come from any of them), behind no preference of its own: the preference is the policy ("auto"), asked when an event happens.
	 */
	public function register_events(): void {
		// The listeners that ask for an analysis look at the policy FIRST (one stored row, read once per request and only when something is saved) and build nothing while it does not allow an
		// automatic analysis, which is the default. The two that keep the link lists true (a post that stops being published, a post that is deleted) ask no policy: they render and analyse nothing.
		add_action(
			'save_post',
			function ( mixed $post_id = 0, mixed $post = null ): void {
				if ( is_int( $post_id ) && $post instanceof WP_Post && $this->auto_enabled() ) {
					$this->post_events()->on_save( $post_id, $post );
				}
			},
			20,
			2
		);

		add_action(
			'transition_post_status',
			function ( mixed $new_status = '', mixed $old_status = '', mixed $post = null ): void {
				if ( is_string( $new_status ) && is_string( $old_status ) && $post instanceof WP_Post && 'publish' === $old_status && 'publish' !== $new_status ) {
					$this->post_events()->on_transition( $new_status, $old_status, $post );
				}
			},
			20,
			3
		);

		add_action(
			'before_delete_post',
			function ( mixed $post_id = 0 ): void {
				if ( is_int( $post_id ) && $post_id > 0 ) {
					$this->post_events()->on_delete( $post_id );
				}
			},
			10,
			1
		);

		// WordPress fires these for every meta row of every object: the key is looked at before anything is built.
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action(
				$hook,
				function ( mixed $meta_id = 0, mixed $object_id = 0, mixed $meta_key = '' ): void {
					if ( PostEvents::watches( $meta_key ) && $this->auto_enabled() ) {
						$this->post_events()->on_meta( $meta_id, $object_id, $meta_key );
					}
				},
				20,
				3
			);
		}

		add_action(
			'elementor/document/after_save',
			function ( mixed $document = null ): void {
				if ( $this->auto_enabled() ) {
					$this->post_events()->on_document( $document );
				}
			},
			20,
			1
		);

		add_action(
			'elementor/editor/after_save',
			function ( mixed $post_id = 0 ): void {
				if ( $this->auto_enabled() ) {
					$this->post_events()->on_editor( $post_id );
				}
			},
			20,
			1
		);
	}

	/**
	 * Hooks the form targets of the three panels (admin requests only).
	 */
	public function register_admin(): void {
		$this->analysis_panel()->register();
		$this->links_panel()->register();
		$this->audit_panel()->register();
	}

	/**
	 * The re-analysis on save, built but not registered (register_events() and register_cron() hook it). A save asks for a background run only while the policy allows an automatic
	 * analysis (OFF by default) and only with a person signed in: the run is made as that person, through the permission-checked door (actions()), with their rights and the policy asked
	 * again when it runs. The policy is asked when the event happens, never when this object is built, and an unreadable stored policy asks for nothing.
	 */
	public function post_events(): PostEvents {
		return $this->once(
			'post_events',
			fn (): PostEvents => new PostEvents(
				$this->links(),
				$this->support,
				$this->scheduler(),
				$this->names->post_hook,
				fn (): bool => $this->auto_enabled(),
				$this->actions()
			)
		);
	}

	/**
	 * Whether the policy allows an automatic analysis on save now. Off by default (nothing stored reads as the default policy, which has it off), and off while the stored policy cannot be read:
	 * only a policy that was stored and says "auto" switches it on. The policy is read once per request.
	 */
	private function auto_enabled(): bool {
		return true === $this->policy()->effective()?->auto();
	}

	/**
	 * The way the text is chosen now: the one of the policy, and the saved text while the stored policy cannot be read (the analysis is blocked then anyway, and no render runs for a
	 * policy that nobody can read).
	 */
	private function render_mode(): string {
		return $this->policy()->effective()?->render_mode() ?? EffectivePolicy::RENDER_STORED;
	}

	/**
	 * The maker of handles of the queue lock: one closure for the runner and for the door of the requests, so that a batch of the queue and a scan that
	 * somebody asked for take the same stored lock and never overlap.
	 *
	 * @return Closure
	 * @phpstan-return Closure(): Lock
	 */
	private function new_lock(): Closure {
		return $this->once( 'new_lock', fn (): Closure => fn (): Lock => new Lock( new QueueLockStore( $this->names->lock_option ), bin2hex( random_bytes( 16 ) ) ) );
	}

	/**
	 * The handlers by job type.
	 *
	 * @return array<string, Handler>
	 */
	private function handlers(): array {
		$scanner  = new PostScanner();
		$handlers = array(
			ContentAnalysisHandler::TYPE => new ContentAnalysisHandler( $this->analysis(), $scanner, $this->support, $this->gates, $this->policy() ),
			LinkScanHandler::TYPE        => new LinkScanHandler( $this->links(), $scanner, $this->support ),
			SiteAuditHandler::TYPE       => new SiteAuditHandler( $this->audit(), $scanner, $this->support ),
		);

		// The job type of link editing exists only when its storage is wired, and can only be started by confirming a stored preview (the handler refuses any other start).
		if ( null !== $this->link_names ) {
			$handlers[ LinkEditHandler::TYPE ] = new LinkEditHandler( $this->edit_runner(), $this->ledger_store() );
		}

		return $handlers;
	}

	/**
	 * The storage names of link editing, for a builder that is only reached when they are given.
	 *
	 * @throws LogicException When they are not.
	 */
	private function edit_names(): LinkEditNames {
		if ( null === $this->link_names ) {
			throw new LogicException( 'Link editing is not wired.' );
		}

		return $this->link_names;
	}

	/**
	 * The stored ledger of link editing operations.
	 */
	private function ledger_store(): LedgerStore {
		return $this->once( 'ledger_store', fn (): LedgerStore => new LedgerStore( $this->options(), $this->edit_names()->ledger_option ) );
	}

	/**
	 * The stored automatic link rules.
	 */
	private function rule_store(): RuleStore {
		return $this->once( 'rule_store', fn (): RuleStore => new RuleStore( $this->options(), $this->edit_names()->rules_option ) );
	}

	/**
	 * The journals of posts (what was changed in them and how to take it back).
	 */
	private function journal_store(): JournalStore {
		return $this->once( 'journal_store', fn (): JournalStore => new JournalStore( $this->documents(), $this->edit_names()->journal_meta ) );
	}

	/**
	 * Which posts a link may be written to.
	 */
	private function target_policy(): TargetPolicy {
		return $this->once( 'target_policy', fn (): TargetPolicy => new TargetPolicy( $this->support, $this->settings, $this->post_meta, $this->redirect_claims, $this->defaults ) );
	}

	/**
	 * The planner of link changes in post text.
	 */
	private function html_editor(): HtmlEditor {
		return $this->once( 'html_editor', fn (): HtmlEditor => new HtmlEditor() );
	}

	/**
	 * Builds the previews of link changes.
	 */
	private function planner(): Planner {
		return $this->once( 'planner', fn (): Planner => new Planner( $this->html_editor(), $this->target_policy(), $this->journal_store(), new Candidates( $this->links(), $this->support ), $this->gates, $this->support, $this->content_locale() ) );
	}

	/**
	 * Runs the batches of link changes.
	 */
	private function edit_runner(): EditRunner {
		return $this->once( 'edit_runner', fn (): EditRunner => new EditRunner( $this->ledger_store(), $this->rule_store(), $this->journal_store(), $this->planner(), new ContentWriter( $this->clock() ), $this->links(), $this->gates, $this->clock() ) );
	}

	/**
	 * The output-time linking.
	 */
	private function render_linker(): RenderLinker {
		return $this->once( 'render_linker', fn (): RenderLinker => new RenderLinker( $this->rule_store(), $this->target_policy(), $this->html_editor(), $this->content_locale() ) );
	}

	/**
	 * The forms and lists of link editing for the links screen, null while link editing is not wired.
	 */
	private function link_edit_view(): ?LinkEditView {
		if ( null === $this->link_names ) {
			return null;
		}

		return $this->once( 'link_edit_view', fn (): LinkEditView => new LinkEditView( $this->actions(), $this->navigation->slug( 'links' ), $this->gates ) );
	}

	/**
	 * The queue document helper.
	 */
	private function jobs(): Jobs {
		return $this->once( 'jobs', fn (): Jobs => new Jobs( new OptionJobStore( $this->names->jobs_option ) ) );
	}

	/**
	 * The clock.
	 */
	private function clock(): SystemClock {
		return $this->once( 'clock', fn (): SystemClock => new SystemClock() );
	}

	/**
	 * Meta document access.
	 */
	private function documents(): MetaDocuments {
		return $this->once( 'documents', fn (): MetaDocuments => new MetaDocuments() );
	}

	/**
	 * Option document access.
	 */
	private function options(): OptionDocuments {
		return $this->once( 'options', fn (): OptionDocuments => new OptionDocuments() );
	}

	/**
	 * Stored focus keyphrases.
	 */
	private function focus_store(): FocusStore {
		return $this->once( 'focus_store', fn (): FocusStore => new FocusStore( $this->documents(), $this->names->focus_meta ) );
	}

	/**
	 * Stored analysis results.
	 */
	private function analysis_store(): AnalysisStore {
		return $this->once( 'analysis_store', fn (): AnalysisStore => new AnalysisStore( $this->documents(), $this->names->analysis_meta ) );
	}

	/**
	 * Stored link documents.
	 */
	private function link_store(): WpLinkStore {
		return $this->once( 'link_store', fn (): WpLinkStore => new WpLinkStore( $this->documents(), $this->names->links_meta ) );
	}

	/**
	 * The builder of analysis subjects.
	 */
	private function subjects(): PostSubjects {
		return $this->once( 'subjects', fn (): PostSubjects => new PostSubjects( $this->settings, $this->post_meta, $this->focus_store(), $this->defaults, $this->content_source(), $this->content_locale() ) );
	}

	/**
	 * The local target resolver of internal links.
	 */
	private function targets(): LocalTargets {
		return $this->once( 'targets', fn (): LocalTargets => new LocalTargets( $this->support, $this->settings, $this->post_meta, $this->redirect_claims, $this->defaults ) );
	}

	/**
	 * Builds an object once.
	 *
	 * @template T of object
	 * @param string  $name  Cache name.
	 * @param Closure $build Builds the object.
	 * @phpstan-param Closure(): T $build
	 * @return object
	 * @phpstan-return T
	 */
	private function once( string $name, Closure $build ): object {
		$this->built[ $name ] ??= $build();

		return $this->built[ $name ];
	}
}
