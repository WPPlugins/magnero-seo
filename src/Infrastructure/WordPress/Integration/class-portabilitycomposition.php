<?php
/**
 * Puts the portability family together: its one facade behind a handle, the early listeners that never lose a first event, the panel of the Data screen and the handle of the MCP tools.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Integration;

use Closure;
use MagneroSEO\Domain\AI\Applier;
use MagneroSEO\Infrastructure\WordPress\AI\BatchApprovals;
use MagneroSEO\Admin\PortabilityPanel;
use MagneroSEO\Domain\Portability\Names;
use MagneroSEO\Domain\Portability\TypedRevisionLog;
use MagneroSEO\Infrastructure\Lazy;
use MagneroSEO\Infrastructure\Queue\Clock;
use MagneroSEO\Infrastructure\WordPress\Access;
use MagneroSEO\Infrastructure\WordPress\Access\Gate;
use MagneroSEO\Infrastructure\WordPress\Analysis\Policy\ContentLocale;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use MagneroSEO\Infrastructure\WordPress\Portability\Services;
use MagneroSEO\Infrastructure\WordPress\Portability\Wiring;
use MagneroSEO\Infrastructure\WordPress\Portability\WxrFilters;
use MagneroSEO\Infrastructure\WordPress\Redirects\Repository;
use MagneroSEO\Infrastructure\WordPress\Redirects\SchemaVersionStore;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\Management as SchemaManagement;
use Throwable;

/**
 * The one place that connects the portability family (imports from other SEO plugins, the settings file, CSV, the bulk editor, the field revisions and the journal of their operations) to the plugin, so
 * that the bootstrap names the objects it already has and gets back what it registers:
 *
 *  - facade: the ONE Portability\Services of the site, built by Wiring::services() from the very objects of the boot (the object support, the object rights, the gate, the system clock, the repository of the
 *    redirect rules, the marker of the schema of the redirect tables, the one service of the typed schema entries of a post that the advanced schema owns, the ID of this site and its home address as the
 *    option "home" stores it). It sits behind a handle (Lazy) and is built when somebody asks, once: the panel of the Data screen (an admin request), the MCP tools (after their Guard) and the listeners below
 *    share it. Building it reads, writes, hooks and schedules nothing (every constructor of the graph only keeps its collaborators; the one computation is the short hash of the home address that identifies the
 *    site of an operation), and no admin is impersonated: every call of the facade carries the user it acts for and asks that user's rights;
 *  - listeners: the revision recorder (the actions of the SEO document, and of the focus and the schema documents, that are fired only after a change was really written and read back) and the skip filters
 *    of the core export. Services::register() hooks both and has no flag against being called twice, so it is called from exactly ONE place, wake(), behind a flag that is set before the call. Until the
 *    first event the boot only adds four trampolines at priority 9 (two actions, two filters) that hold nothing but this object: a request that is not an admin request and has no write and no export (a page
 *    view, a feed, a sitemap, a REST read) builds no facade, reads nothing, queries nothing, hashes nothing and sends nothing because of this module (an admin request builds the facade for its panel, and building it
 *    is object construction only). The first event (a successful write by the editor box, the
 *    REST fields, the core meta API, the MCP tools, the focus store or the schema service, or the first meta row of an export) builds the facade and calls Services::register(), which adds the real listeners at
 *    priority 10. WordPress runs a callback that is added at a LATER priority while a hook is being dispatched in that very dispatch (WP_Hook::resort_active_iterations(), read in the core source, not run), so the
 *    event that woke the family is delivered to the real recorder by WordPress itself: it is neither lost nor replayed, no earlier write is recorded afterwards, no trampoline is removed while its hook is being
 *    iterated, and the recorder is never attached twice. The trampolines stay and do nothing once the family is awake (one flag read). If the facade cannot be built the event is counted as a revision that
 *    was not recorded (the action "magneroseo_revision_not_recorded", exactly as the recorder reports its own failures) and a row of the export is skipped by the very list of the family; the next event tries
 *    again, and Services::register() is called at most once. Registering the listeners cannot make the write that happened before the event and the revision recorded after it one transaction: a request that
 *    stops between the two leaves a change without a revision, and nothing here claims otherwise;
 *  - panel: the controls of the Data screen over the facade, built on admin requests only (DataPanel hooks its form targets and prints it; it is the one place that does);
 *  - mcp: the closure the MCP services are given, which answers the facade (or null, which the handler answers as unavailable) and is called only by a tool that already passed the Guard.
 *
 * A multisite network gets none of it (nothing is hooked, no panel, no tool is wired): the Data screen says that it supports single-site installs only, the plugin refuses to delete anything of a network, and no
 * claim about a network is made. The family has no cron hook, no transient, no table and no user row, and nothing here reaches the network. No name of a stored row is written in this class: the names are those
 * of Domain\Portability\Names, which the register of owned data lists.
 */
final class PortabilityComposition {

	/**
	 * What unavailable() says on a multisite network.
	 */
	public const UNSUPPORTED = 'multisite';

	/**
	 * What unavailable() says while the facade could not be built on this request.
	 */
	public const UNAVAILABLE = 'unavailable';

	/**
	 * The priority of the trampolines: earlier than the 10 of the real listeners, so that the real listeners, added while the very first event is being dispatched, are still ahead of that dispatch.
	 */
	private const EARLY = 9;

	/**
	 * Whether the trampolines were added (register() adds them once).
	 *
	 * @var bool
	 */
	private bool $hooked = false;

	/**
	 * Whether Services::register() was called (set before the call, so that it is never called a second time, whatever happens in it).
	 *
	 * @var bool
	 */
	private bool $woken = false;

	/**
	 * Whether the real listeners were registered without an exception.
	 *
	 * @var bool
	 */
	private bool $working = false;

	/**
	 * What kept the panel from being built on this request, an empty text while nothing did.
	 *
	 * @var string
	 */
	private string $problem = '';

	/**
	 * Holds the parts; use for_site().
	 *
	 * @param Lazy          $services  The handle of the one facade.
	 * @param ObjectSupport $support   The post types and taxonomies that carry the data (the panel lists them).
	 * @param bool          $supported Whether this site may use the family (false on a multisite network).
	 *
	 * @phpstan-param Lazy<Services> $services
	 */
	private function __construct(
		private readonly Lazy $services,
		private readonly ObjectSupport $support,
		private readonly bool $supported,
	) {
	}

	/**
	 * Builds the parts for the running site. Nothing is read, written, hooked or queried.
	 *
	 * @param Gate                    $gate     The one gate (the permissions of the role policy).
	 * @param Access                  $access   The object rights (the WordPress right on a post or a term).
	 * @param ObjectSupport           $support  The post types and taxonomies that carry Magnero SEO data.
	 * @param Repository              $rules    The repository of the redirect rules of this site (only an object: nothing of it is read here).
	 * @param SchemaVersionStore      $marker   The marker of the schema of the redirect tables.
	 * @param Clock                   $clock    The clock of the family.
	 * @param Lazy                    $schema   The handle of the one management of the advanced schema, whose service of the entries of a post the facade is given (built only when the facade is).
	 * @param SettingsRepository|null $settings The settings of the boot, which the registered ACF variables of every template written by the family are read from (a repository over this site when null).
	 * @param ContentLocale|null      $locale   The locale of the content of a post (the one resolver of the analysis), handed as the very same object to the facade when it is built (the focus targets of an import and of a restore, and the content reader of the AI basis); it is not asked here, nothing is built early, and null leaves the site locale, as before.
	 *
	 * @phpstan-param Lazy<SchemaManagement> $schema
	 */
	public static function for_site( Gate $gate, Access $access, ObjectSupport $support, Repository $rules, SchemaVersionStore $marker, Clock $clock, Lazy $schema, ?SettingsRepository $settings = null, ?ContentLocale $locale = null ): self {
		$services = new Lazy(
			static fn (): Services => Wiring::services(
				$support,
				$access,
				$gate,
				$clock,
				$rules,
				$marker,
				$schema->get()->posts,
				get_current_blog_id(),
				self::home(),
				$settings,
				$locale
			)
		);

		return new self( $services, $support, ! is_multisite() );
	}

	/**
	 * The home address that identifies this site for an operation: the option that stores it, as the site owner set it. It is not home_url(), whose scheme follows the request (an SSL request or not),
	 * so an operation that is previewed on one kind of request and confirmed on another still belongs to the same site.
	 */
	private static function home(): string {
		$home = get_option( 'home', '' );

		return is_string( $home ) ? $home : '';
	}

	/**
	 * The handle of the one facade: the panel, the MCP tools and the listeners share the object behind it.
	 *
	 * @return Lazy<Services>
	 */
	public function handle(): Lazy {
		return $this->services;
	}

	/**
	 * The one facade, built on the first call and kept; a build that throws keeps nothing, so the next call builds again. Asking is not permission: every method of it asks the rights of the user it is given.
	 */
	public function services(): Services {
		return $this->services->get();
	}


	/**
	 * The same engine's approved AI writer, built only when a guarded AI service first asks for it.
	 */
	public function applier(): ?Applier {
		if ( ! $this->supported ) {
			return null;
		}

		try {
			return $this->services->get()->ai_applier;
		} catch ( Throwable ) {
			$this->problem = self::UNAVAILABLE;

			return null;
		}
	}

	/**
	 * The batch approval of the same facade (the very engine, planners, stores and rights of the single writer), built only when a guarded AI service first asks for it. Null when the family is not supported or the
	 * facade cannot be built; asking never reads or writes anything beyond building the objects.
	 */
	public function batch(): ?BatchApprovals {
		if ( ! $this->supported ) {
			return null;
		}

		try {
			return $this->services->get()->ai_batch;
		} catch ( Throwable ) {
			$this->problem = self::UNAVAILABLE;

			return null;
		}
	}

	/**
	 * Whether this site may use the family at all (false on a multisite network).
	 */
	public function supported(): bool {
		return $this->supported;
	}

	/**
	 * Why the family is not offered on this request, as a code for the screen to say in words: UNSUPPORTED on a multisite network, UNAVAILABLE when the panel could not be built, an empty text while it is.
	 */
	public function unavailable(): string {
		if ( ! $this->supported ) {
			return self::UNSUPPORTED;
		}

		return $this->problem;
	}

	/**
	 * Adds the four trampolines, once (a second call adds nothing). Called by the boot on every request: it only adds hooks.
	 */
	public function register(): void {
		if ( ! $this->supported || $this->hooked ) {
			return;
		}

		$this->hooked = true;

		add_action( Names::EVENT_META_WRITTEN, array( $this, 'on_meta_written' ), self::EARLY, 2 );
		add_action( Names::EVENT_DOCUMENT_WRITTEN, array( $this, 'on_document_written' ), self::EARLY, 2 );
		add_filter( 'wxr_export_skip_postmeta', array( $this, 'on_export_row' ), self::EARLY, 2 );
		add_filter( 'wxr_export_skip_termmeta', array( $this, 'on_export_row' ), self::EARLY, 2 );
	}

	/**
	 * Trampoline of the action of the SEO document: wakes the family. The recorder that Services::register() adds at priority 10 receives this very event.
	 *
	 * @param mixed $type The object type, "post" or "term".
	 * @param mixed $id   The post or term ID.
	 */
	public function on_meta_written( mixed $type = null, mixed $id = null ): void {
		if ( ! $this->wake() ) {
			$this->lost( $type, $id );
		}
	}

	/**
	 * Trampoline of the action of the focus and the schema documents of a post: wakes the family.
	 *
	 * @param mixed $document The document name, "focus" or "schema".
	 * @param mixed $id       The post ID.
	 */
	public function on_document_written( mixed $document = null, mixed $id = null ): void {
		if ( ! $this->wake() && is_string( $document ) && in_array( $document, TypedRevisionLog::DOCUMENTS, true ) ) {
			$this->lost( 'post', $id );
		}
	}

	/**
	 * Trampoline of the two skip filters of the core export. A decision that was made before is kept as it is; otherwise the family is woken, and the real filter (priority 10) decides in this very pass.
	 * Only when the family cannot be woken the row is judged here by the same exact list of keys (a private journal is never exported because a facade could not be built).
	 *
	 * @param mixed $skip     What the core and the filters before this one decided (true leaves the row out).
	 * @param mixed $meta_key The key of the row.
	 * @return mixed The decision.
	 */
	public function on_export_row( mixed $skip = false, mixed $meta_key = '' ): mixed {
		if ( $skip || $this->wake() ) {
			return $skip;
		}

		return is_string( $meta_key ) && in_array( $meta_key, WxrFilters::SKIPPED, true ) ? true : $skip;
	}

	/**
	 * Registers the real listeners, once: builds the facade and calls Services::register() behind a flag that is set before the call. A build that fails registers nothing and is tried again by the next
	 * event; a registration that fails after the flag was set is final for this request (the real listeners are never added a second time).
	 */
	private function wake(): bool {
		if ( $this->woken ) {
			return $this->working;
		}

		try {
			$services = $this->services->get();
		} catch ( Throwable ) {
			return false;
		}

		$this->woken = true;

		try {
			$services->register();

			$this->working = true;
		} catch ( Throwable ) {
			$this->working = false;
		}

		return $this->working;
	}

	/**
	 * Says that a change could not be recorded because the facade could not be built, the way the recorder says it for its own failures. A malformed event says nothing.
	 *
	 * @param mixed $type The object type.
	 * @param mixed $id   The object ID.
	 */
	private function lost( mixed $type, mixed $id ): void {
		if ( ! in_array( $type, array( 'post', 'term' ), true ) || ! is_int( $id ) || $id < 1 ) {
			return;
		}

		try {
			do_action( 'magneroseo_revision_not_recorded', $type, $id );
		} catch ( Throwable ) {
			return;
		}
	}

	/**
	 * The controls of the Data screen over the facade, or null when the family is not offered (a multisite network, or a facade that cannot be built: unavailable() says which). Built on admin requests only.
	 * DataPanel hooks the form targets and prints it; this class hooks and prints nothing of it.
	 */
	public function panel(): ?PortabilityPanel {
		if ( ! $this->supported ) {
			return null;
		}

		try {
			return new PortabilityPanel( $this->services->get(), $this->support );
		} catch ( Throwable ) {
			$this->problem = self::UNAVAILABLE;

			return null;
		}
	}

	/**
	 * The closure the MCP services are given: it answers the very facade of the Data screen, or null (the handler answers a refusal as unavailable) while the family is not offered or cannot be built. It is
	 * called only by a tool that already passed the Guard, and null (no closure at all) on a multisite network, where the tools are listed as not wired.
	 *
	 * @return Closure|null
	 *
	 * @phpstan-return (Closure(): ?Services)|null
	 */
	public function mcp(): ?Closure {
		if ( ! $this->supported ) {
			return null;
		}

		return function (): ?Services {
			try {
				return $this->services->get();
			} catch ( Throwable ) {
				return null;
			}
		};
	}
}
