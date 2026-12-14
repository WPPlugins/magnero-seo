<?php
/**
 * Puts the Google tools together: their registered names, the rights they ask, the one callback of their cron hook and the part of the Analytics screen that holds them.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Integration;

use Closure;
use MagneroSEO\Admin\AnalyticsPanel;
use MagneroSEO\Admin\GoogleToolsPanel;
use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Infrastructure\WordPress\Access;
use MagneroSEO\Infrastructure\WordPress\Access\Gate;
use MagneroSEO\Infrastructure\WordPress\Analytics\GoogleTools\Names;
use MagneroSEO\Infrastructure\WordPress\Analytics\GoogleTools\Services;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use Throwable;
use WP_Post;
use WP_Term;

/**
 * The one place that connects the Google tools (URL Inspection, the keyword watchlist and PageSpeed) to the plugin, so that the bootstrap names the objects it already has and gets back what it registers.
 * It builds no service of its own: the tools are ONE optional facade of the one connections facade (Connections\Services::for_site(), which gives them the very configuration store, module switch, access tokens,
 * guarded client, request facts, key material and installation scope that the Search Console and Analytics reports use: no second OAuth flow, no second vault, no second transport). What this class
 * adds is what that factory is given and what is hooked:
 *
 *  - names: the six stored rows (settings, watchlist, history, results, queue, key) and the one cron hook, taken from the register of owned data (OwnedData), checked by Names::of(). There is no fallback: a
 *    set of names that is not valid makes names() null, the factory is then given no names, the facade does not exist, every tool of the family answers "unavailable" and the screen says so. No row is
 *    ever written under a name that the register does not list, and no name of a row is written in this class.
 *  - rights: two closures given to the factory, so that the person whose rights are asked is always the one the question names (the person who clicks, the person a tool acts for, the actor of a queued job):
 *      allows( int $user_id, string $permission ): bool      the role policy for that person (Gate::allows_user()): REPORTS for reading and running the tools, CONNECTIONS (an administrator, never delegated)
 *                                                            for the settings, the key, the schedules and the configured addresses; no permission is ever answered by another one.
 *      can_edit( int $user_id, string $kind, int $id ): bool the right on one object: "post" or "term" that still exists, is of a type the product supports now (ObjectSupport) and that WordPress itself
 *                                                            lets that person edit (Access::user_can_edit_post(), user_can_edit_term(), the check of edit_post and edit_term for that user). Never true
 *                                                            for nobody, for an object that is gone or of a type that is not supported, and no administrator is substituted for anybody.
 *    A closure that throws answers no. Neither closure reads the current person: the cron run, which has none, asks about the actor each job was made by.
 *  - cron: register_cron() adds ONE callback to the registered hook, on every request, and nothing else: no event is scheduled, no row is read and no facade is built until the event fires. The callback
 *    resolves the facade (the same object as the admin screen and the tools) and calls the run of the queue (Worker::on_tick()), which looks at the switches, the connection and the rights of the person each
 *    job was made by before every step. The event itself is requested only by the shared scheduler of the family (a single event, never a periodic one): after somebody queued work, asked to run the queue or
 *    saved the settings, and after a run for as long as work waits or an administrator switched a schedule on. A site where nobody did any of that has no event, and the hook then does nothing.
 *  - admin: register_admin() hooks the form target of the Google tools panel once and returns it, on admin requests only; body() prints the Analytics screen (the reports, unchanged) and then that panel (outside
 *    the settings form, from the data of its own services), or says why the panel is not there. The panel belongs to the Analytics screen because that screen is opened by the reports permission, which is what
 *    reading and running the tools needs; the settings, the key, the schedules and the addresses inside it are shown and accepted only for the connections permission (an administrator). Showing the screen
 *    reads stored state only: no request to Google, no token, no write.
 *
 * What stays outside this class and is said in the report: the tools of the MCP server (they are already part of the connections family and resolve through its handler to the facade), the deletion of the
 * rows (the uninstaller, by the exact names of the register) and the clearing of the hook (the deactivation and the uninstall, by the exact name of the register).
 */
final class GoogleToolsComposition {

	/**
	 * What unavailable() says when the names of the rows are not valid, so the facade does not exist.
	 */
	public const NO_NAMES = 'names';

	/**
	 * What unavailable() says when the facade could not be built on this request.
	 */
	public const UNAVAILABLE = 'unavailable';

	/**
	 * Whether the callback of the cron hook was added (register_cron() adds it once).
	 *
	 * @var bool
	 */
	private bool $hooked = false;

	/**
	 * What kept the panel from being built on this request, an empty text while nothing did.
	 *
	 * @var string
	 */
	private string $problem = '';

	/**
	 * Holds the parts; use for_site().
	 *
	 * @param Names|null $names    The registered names of the rows and the hook, null when they are not valid.
	 * @param Closure    $allows   Takes a user ID and a Permission constant, answers whether that person holds it (the role policy).
	 * @param Closure    $can_edit Takes a user ID, "post" or "term" and an ID, answers whether that person may edit the object (the right of WordPress, for a supported object).
	 * @param Closure    $facade   Answers the Google tools facade of the one connections facade, or null when it does not exist; called only when something needs it.
	 * @param Gate       $gate     The one gate (for the closures of the panel).
	 */
	private function __construct(
		public readonly ?Names $names,
		public readonly Closure $allows,
		public readonly Closure $can_edit,
		private readonly Closure $facade,
		private readonly Gate $gate,
	) {
	}

	/**
	 * Builds the parts for the running site. Nothing is read, written, scheduled, hooked or sent.
	 *
	 * @param Gate          $gate    The one gate (the permissions of the role policy).
	 * @param Access        $access  The object rights (the right of WordPress on a post or a term).
	 * @param ObjectSupport $support The post types and taxonomies the product supports.
	 * @param Closure       $facade  Gives the Google tools facade (the optional part of the one connections facade) or null; it is called only when the cron hook fires or an admin request needs the panel.
	 *
	 * @phpstan-param Closure(): (Services|null) $facade
	 */
	public static function for_site( Gate $gate, Access $access, ObjectSupport $support, Closure $facade ): self {
		return new self(
			self::names(),
			static function ( int $user_id, string $permission ) use ( $gate ): bool {
				try {
					return $user_id > 0 && $gate->allows_user( $user_id, $permission );
				} catch ( Throwable ) {
					return false;
				}
			},
			static function ( int $user_id, string $kind, int $id ) use ( $access, $support ): bool {
				if ( $user_id < 1 || $id < 1 ) {
					return false;
				}

				try {
					if ( 'post' === $kind ) {
						$post = get_post( $id );

						return $post instanceof WP_Post && $support->supports_post_type( $post->post_type ) && $access->user_can_edit_post( $user_id, $id );
					}

					if ( 'term' === $kind ) {
						$term = get_term( $id );

						return $term instanceof WP_Term && $support->supports_taxonomy( $term->taxonomy ) && $access->user_can_edit_term( $user_id, $id );
					}
				} catch ( Throwable ) {
					return false;
				}

				return false;
			},
			$facade,
			$gate
		);
	}

	/**
	 * The registered names of the six rows and the cron hook, from the register of owned data; null when they are not valid (Names::of() checks their shape and that the six differ). Nothing is read.
	 */
	public static function names(): ?Names {
		return Names::of(
			array(
				'settings'  => OwnedData::OPTION_GOOGLE_TOOLS_SETTINGS,
				'watchlist' => OwnedData::OPTION_GOOGLE_TOOLS_WATCHLIST,
				'history'   => OwnedData::OPTION_GOOGLE_TOOLS_HISTORY,
				'results'   => OwnedData::OPTION_GOOGLE_TOOLS_RESULTS,
				'queue'     => OwnedData::OPTION_GOOGLE_TOOLS_QUEUE,
				'key'       => OwnedData::OPTION_GOOGLE_TOOLS_KEY,
			),
			OwnedData::CRON_GOOGLE_TOOLS_TICK
		);
	}

	/**
	 * The registered name of the one row of the cleanup record (the disconnected Google connections whose cleanup is not finished), from the register of owned data. It is handed to the connections services,
	 * which build the record over it only when it is a valid name of the plugin (CleanupStore::named()); nothing is read, written or hooked here, and no other code names the row.
	 */
	public static function cleanup_name(): string {
		return OwnedData::OPTION_GOOGLE_CLEANUP;
	}

	/**
	 * Adds the callback of the cron hook of the run, once (a second call adds nothing); none when the names are not valid. Called on every request and it only adds a hook: no event is scheduled, nothing is
	 * read and no facade is built before the event fires.
	 */
	public function register_cron(): void {
		if ( $this->hooked || null === $this->names ) {
			return;
		}

		$this->hooked = true;

		add_action( $this->names->cron, array( $this, 'on_tick' ) );
	}

	/**
	 * The callback of the cron hook: resolves the facade (the very object of the screen and the tools) and runs the queue once (Worker::on_tick(): bounded, fenced by a lease, each job under the rights of its own actor,
	 * every step judged again). It never throws, and it substitutes nobody: the person of a cron run is nobody, and the worker asks about the person each job was made by.
	 */
	public function on_tick(): void {
		try {
			$tools = ( $this->facade )();

			if ( $tools instanceof Services ) {
				$tools->worker->on_tick();
			}
		} catch ( Throwable ) {
			return;
		}
	}

	/**
	 * Hooks the form target of the panel once and returns it, or null when the Google tools do not exist on this request (unavailable() says why). Called on admin requests only, whatever any switch says: the
	 * switches are controls of the panel itself.
	 *
	 * @param AnalyticsPanel $analytics The Analytics panel (its address is where the panel's changes go back to).
	 */
	public function register_admin( AnalyticsPanel $analytics ): ?GoogleToolsPanel {
		if ( null === $this->names ) {
			$this->problem = self::NO_NAMES;

			return null;
		}

		try {
			$tools = ( $this->facade )();
		} catch ( Throwable ) {
			$tools = null;
		}

		if ( ! $tools instanceof Services ) {
			$this->problem = self::UNAVAILABLE;

			return null;
		}

		$panel = new GoogleToolsPanel( $tools, $this->gate->closure( Permission::REPORTS ), $this->gate->closure( Permission::CONNECTIONS ), static fn (): string => $analytics->screen_url() );

		$panel->register();

		return $panel;
	}

	/**
	 * The Google tools services of this request, or null when they do not exist (no valid names, or the facade could not be built). Nothing is read, written or sent by asking: the facade is built on the first call
	 * and is the very object of the cron hook, the Analytics screen and the tools. The "Google index" column of the post lists and the box of the editor ask for it through the IndexStatusService.
	 */
	public function services(): ?Services {
		if ( null === $this->names ) {
			return null;
		}

		try {
			$tools = ( $this->facade )();
		} catch ( Throwable ) {
			return null;
		}

		return $tools instanceof Services ? $tools : null;
	}

	/**
	 * Why the Google tools are not offered on this request: NO_NAMES, UNAVAILABLE, or an empty text while they are.
	 */
	public function unavailable(): string {
		return null === $this->names ? self::NO_NAMES : $this->problem;
	}

	/**
	 * What prints the Analytics screen: the reports (unchanged), then the Google tools panel outside any settings form, or the plain reason it is not there. Called only while that screen is the page.
	 *
	 * @param AnalyticsPanel        $analytics The reports.
	 * @param GoogleToolsPanel|null $panel     The Google tools panel, null when it does not exist on this request.
	 */
	public function body( AnalyticsPanel $analytics, ?GoogleToolsPanel $panel ): Closure {
		return function () use ( $analytics, $panel ): void {
			$analytics->render();

			if ( null !== $panel ) {
				$panel->render();

				return;
			}

			echo '<div class="magneroseo-card" id="magneroseo-gtools"><h3>' . esc_html__( 'Google tools: URL Inspection, keyword watchlist and PageSpeed', 'magnero-seo' ) . '</h3><p>';
			echo esc_html(
				self::NO_NAMES === $this->unavailable()
				? __( 'The Google tools are not available on this site: the names of the stored rows they need are not registered, so nothing of them is built, stored or sent.', 'magnero-seo' )
				: __( 'The Google tools could not be built on this request, so nothing of them is shown, stored or sent. Nothing was changed.', 'magnero-seo' )
			);
			echo '</p></div>';
		};
	}
}
