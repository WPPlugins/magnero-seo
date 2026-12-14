<?php
/**
 * Builds the connection services of a site.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections;

use Closure;
use MagneroSEO\Domain\Analytics\Reports;
use MagneroSEO\Domain\Connections\KeyMaterial;
use MagneroSEO\Domain\Connections\Vault;
use MagneroSEO\Infrastructure\WordPress\Connections\Broker\BrokerServices;
use MagneroSEO\Infrastructure\Http\GuardedTransport;
use MagneroSEO\Infrastructure\Http\HostPolicy;
use MagneroSEO\Infrastructure\Http\Transport;
use MagneroSEO\Infrastructure\Http\WordPressTransport;
use MagneroSEO\Infrastructure\WordPress\Analytics\GoogleTools\CleanupStore;
use MagneroSEO\Infrastructure\WordPress\Analytics\GoogleTools\Names as GoogleToolsNames;
use MagneroSEO\Infrastructure\WordPress\Analytics\GoogleTools\Services as GoogleToolsServices;
use MagneroSEO\Infrastructure\WordPress\Analytics\ReportCache;
use MagneroSEO\Infrastructure\WordPress\Analytics\ReportService;
use MagneroSEO\Infrastructure\WordPress\OptionRowFrame;
use Throwable;

/**
 * The one place that puts the connection services together, so the bootstrap names the five stored rows (the registered option names) and the two
 * capabilities and gets the services back. Nothing of the owned rows is read or written and nothing is sent here: every owned object is only built, with one exception that is not an owned row: the
 * configured identity is collected first. The site frame is pinned before the callback address and the configured home are read (OptionRowFrame::pinned()), the home setting is read in that frame
 * and the frame is checked again after it (CompositionScope), and only then are the stored rows built; each of them (the four documents and the lock of the connections, and the rows of the Google
 * tools and of the cleanup record when they exist) gets its own copy of the captured frame, so a graph made in one site works only there: a first use in another site is refused by every one of them, and the
 * original site works again when it is back. A callback address that cannot be built, an identity that cannot be collected or a site that moved while it was collected gives frames that stay closed for
 * good (they never bind another site later) and an empty callback address or scope. A supplied key or scope never skips the frame. This guards the stored rows of these services only: it does not guard
 * the permission closures, the transport, the cron hook or anything a callback does, and it does not make the frame a capability token. The transport is the guarded WordPress one unless a test gives
 * another (which is held to the same allowlist); the key comes from the server unless a test gives one.
 *
 * - prefs: the module switch (the only thing boot needs to read, from one autoloaded row);
 * - management: every change of the connections, for administrators (the closure the bootstrap gives, manage_options);
 * - reports: the reports (the Reports port; the direct ReportService here, or, when the caller registered the two broker row names, the ReportsRouter over it and the central BrokerReports), for whoever the second closure admits (manage_options when none is given);
 * - broker: optional (BrokerServices; it exists only when the caller gives the registered names of the backend row and the broker cache row). It adds NO read, write, request, hook or schedule at build time beyond the
 *   server-owned PlatformConfig and the site frame its dedicated authority factory collects (no option, no secret); the backend is resolved from its row at each use by the router, a missing row is the direct backend, and a damaged, newer or unreadable
 *   one fails closed with no fallback. The Google tools below share its backend store: URL Inspection and the keyword watchlist run centrally (queued, through the actor-bound BrokerToolSession) when the stored backend is "central",
 *   and refuse, with no direct fallback, when it is central or unreadable; PageSpeed always keeps its own key flow;
 * - google_tools: URL Inspection, the keyword watchlist and PageSpeed (optional: it exists only when the caller gives the registered names of its rows and its cron hook; it is built from the very same
 *   configuration store, module switch, access tokens, guarded transport, key material and captured frame as the rest, and none of its rows is read or written and nothing is sent when it is built). Its lifecycle (what it removes of the data
 *   derived from a disconnected Search Console authorization) is handed to the one connection management, which asks it after a disconnect, a discard or a replacement of an authorization; a site
 *   without the tools has none, and then those parts of a cleanup are "missing" in its answer, never "ok". The durable record of the disconnected identities whose cleanup is not finished (what lets the
 *   cleanup be repeated for exactly them) is one more row, and its name is HANDED IN by the caller that registered it (there is no default and no name in this class): without a valid name the record
 *   does not exist, nothing is written for it, a disconnect says "missing" for it and the retry of a cleanup is unavailable. It is one more row of the captured frame.
 */
final class Services {

	/**
	 * The admin-post action Google's callback is sent to.
	 */
	public const CALLBACK_ACTION = 'magneroseo_google_callback';

	/**
	 * Creates the holder.
	 *
	 * @param PrefsStore               $prefs        The module switch.
	 * @param ConnectionManagement     $management   The changes of the connections.
	 * @param Reports                  $reports      The reports (the port; for_site() gives the direct ReportService, and no other implementation is wired).
	 * @param GoogleToolsServices|null $google_tools URL Inspection, the keyword watchlist and PageSpeed; null when the caller registered no names for them (nothing of them exists then).
	 * @param BrokerServices|null      $broker       The central broker parts (store, cache, central reports, management); null when the caller registered no names for them. When present, $reports is the ReportsRouter over the direct service and the central one.
	 */
	public function __construct(
		public readonly PrefsStore $prefs,
		public readonly ConnectionManagement $management,
		public readonly Reports $reports,
		public readonly ?GoogleToolsServices $google_tools = null,
		public readonly ?BrokerServices $broker = null,
	) {
	}

	/**
	 * The services of the running site.
	 *
	 * @param array{prefs: string, config: string, vault: string, lock: string, cache: string} $options    The registered names of the five stored rows.
	 * @param Closure                                                                          $can_manage Returns whether the caller may manage the connections (manage_options).
	 * @param Closure|null                                                                     $can_view   Returns whether the caller may read reports; manage_options when none is given.
	 * @param Transport|null                                                                   $transport  The transport that really sends; the WordPress one when none is given.
	 * @param KeyMaterial|null                                                                 $key        The key material; read from the server when none is given.
	 * @param string|null                                                                      $scope      The installation scope the key and the ciphertext are bound to; the blog ID of the pinned frame and the configured origin when none is given (a supplied one skips the read of the origin, never the frame).
	 * @param GoogleToolsNames|null                                                            $google_names     The registered names of the six rows and the cron hook of the Google tools; none: the Google tools are not built at all (there is no fallback name).
	 * @param Closure|null                                                                     $google_allows    Takes a user ID and a Permission constant and returns whether the person holds it (the role policy, for the actor of a queued job too); only administrators when none is given.
	 * @param Closure|null                                                                     $google_can_edit  Takes a user ID, "post" or "term" and an ID and returns whether the person may edit it; the WordPress right when none is given.
	 * @param string|null                                                                      $google_cleanup   The registered name of the one row of the cleanup record (the disconnected identities whose cleanup is not finished); none, or a name that is not valid: there is no record.
	 * @param array{connections: string, cache: string, sitemap?: string}|null                 $broker_names      The registered names of the rows of the central broker (the backend row and its report cache, and optionally the sitemap submission record), handed in by the integration; none, or a name that is not valid: no broker parts exist and the facade is exactly the direct one. The rows are built with their own copy of the captured frame, never autoloaded and with the exact bound of their stores; none is read or written here.
	 */
	public static function for_site( array $options, Closure $can_manage, ?Closure $can_view = null, ?Transport $transport = null, ?KeyMaterial $key = null, ?string $scope = null, ?GoogleToolsNames $google_names = null, ?Closure $google_allows = null, ?Closure $google_can_edit = null, ?string $google_cleanup = null, ?array $broker_names = null ): self {
		// The frame is pinned before anything of the environment is read (the callback address, the configured home), so the vault scope and every owned row are of one site.
		$frame = OptionRowFrame::pinned();

		try {
			$context = Context::for_request( add_query_arg( 'action', self::CALLBACK_ACTION, admin_url( 'admin-post.php' ) ) );
		} catch ( Throwable ) {
			// A callback that cannot be built closes the local frame (no owned row works) and leaves the address empty.
			$frame->invalidate();
			$context = Context::for_request( '' );
		}

		// The scope (the supplied one, or the configured home read in the entered frame) is collected and checked before any owned store exists; every owned row gets its own copy of the captured frame.
		$captured = CompositionScope::capture( $frame, $scope );
		$frame    = $captured->frame;
		$scope    = $captured->scope;
		$policy   = HostPolicy::google();
		$prefs    = new PrefsStore( new OptionDocuments( $options['prefs'], true, null, $frame ) );
		$config   = new ConfigStore( new OptionDocuments( $options['config'], false, null, $frame ) );
		$source   = new KeySource();
		$vault    = new Vault( new OptionDocuments( $options['vault'], false, null, $frame ), $key ?? $source->material( $scope ), $options['vault'], $scope );
		$client   = new GoogleClient( new GuardedTransport( $transport ?? new WordPressTransport(), $policy ), $policy );
		$lock     = new MutationLock( new TokenLockStore( $options['lock'], $frame ), $context );
		$tokens   = new AccessTokens( $config, $vault, $prefs, $client, $lock, $context );
		$cache    = new ReportCache( new OptionDocuments( $options['cache'], false, null, $frame ) );

		// The order is direct reports, then the broker parts, then the Google tools (which share the broker's backend store, the module switch and the named-user rights), then the management: the central tools never build a second store, client, key or vault.
		$direct = new ReportService( $config, $prefs, $tokens, $client, $cache, $context, $can_view );
		$broker = self::broker( $broker_names, $frame, $direct, $prefs, $can_manage, $can_view ?? static fn (): bool => current_user_can( 'manage_options' ), $google_allows ?? static fn ( int $user, string $permission ): bool => user_can( $user, 'manage_options' ) ); // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- The default of the named-user rights check asks one capability for every permission word; the closure type is fixed by the caller.
		$tools  = null === $google_names ? null : GoogleToolsServices::for_site( $google_names, $config, $prefs, $tokens, $client, $context, $key ?? $source->material( $scope ), $scope, $google_allows, $google_can_edit, frame: $frame, broker: $broker?->store );
		$record = null === $google_cleanup ? null : CleanupStore::named( $google_cleanup, $frame );

		return new self(
			$prefs,
			new ConnectionManagement( $config, $vault, $prefs, $client, $tokens, $lock, $context, $can_manage, $cache, $tools?->lifecycle, $record ),
			null === $broker ? $direct : $broker->router,
			$tools,
			$broker
		);
	}

	/**
	 * The central broker parts, or null when no valid names were handed in (then nothing of them is built and the facade is the direct one). Names are only checked for their shape: the registration is the caller's.
	 *
	 * @param array{connections: string, cache: string, sitemap?: string}|null $names      The registered names of the backend row, the broker cache row and (optional) the sitemap submission record.
	 * @param OptionRowFrame                                                   $frame      The captured frame.
	 * @param ReportService                                                    $direct     The direct reports.
	 * @param PrefsStore                                                       $prefs      The module switch.
	 * @param Closure                                                          $can_manage The connections right.
	 * @param Closure                                                          $can_view   The report right.
	 * @param Closure                                                          $allows     function ( int $user, string $permission ): bool.
	 */
	private static function broker( ?array $names, OptionRowFrame $frame, ReportService $direct, PrefsStore $prefs, Closure $can_manage, Closure $can_view, Closure $allows ): ?BrokerServices {
		$store = $names['connections'] ?? null;
		$cache = $names['cache'] ?? null;
		$valid = is_string( $store ) && is_string( $cache ) && $store !== $cache
			&& 1 === preg_match( '/^[a-z0-9_]{1,191}$/D', $store ) && 1 === preg_match( '/^[a-z0-9_]{1,191}$/D', $cache );

		// The optional third name is the row of the sitemap submission record (its absence leaves that service out; a name that is not of the same shape or repeats another is no name).
		$sitemap = $names['sitemap'] ?? null;
		$sitemap = is_string( $sitemap ) && $sitemap !== $store && $sitemap !== $cache && 1 === preg_match( '/^[a-z0-9_]{1,191}$/D', $sitemap ) ? $sitemap : null;

		return $valid ? BrokerServices::for_site( (string) $store, (string) $cache, $frame, $direct, $prefs, $can_manage, $can_view, $allows, $sitemap ) : null;
	}
}
