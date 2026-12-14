<?php
/**
 * Builds the Google tools services of a site.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analytics\GoogleTools;

use Closure;
use MagneroSEO\Domain\Analytics\GoogleTools\History;
use MagneroSEO\Domain\Analytics\GoogleTools\Limits;
use MagneroSEO\Domain\Analytics\GoogleTools\QueueState;
use MagneroSEO\Domain\Analytics\GoogleTools\Results;
use MagneroSEO\Domain\Analytics\GoogleTools\Settings;
use MagneroSEO\Domain\Analytics\GoogleTools\Shape;
use MagneroSEO\Domain\Analytics\GoogleTools\Watchlist;
use MagneroSEO\Domain\Connections\CredentialVault;
use MagneroSEO\Domain\Connections\KeyMaterial;
use MagneroSEO\Domain\Connections\ServiceCredential;
use MagneroSEO\Infrastructure\Queue\CronScheduler;
use MagneroSEO\Infrastructure\Queue\Scheduler;
use MagneroSEO\Infrastructure\WordPress\Connections\AccessTokens;
use MagneroSEO\Infrastructure\WordPress\Connections\Broker\BrokerStore;
use MagneroSEO\Infrastructure\WordPress\Connections\CompositionScope;
use MagneroSEO\Infrastructure\WordPress\Connections\ConfigStore;
use MagneroSEO\Infrastructure\WordPress\Connections\Context;
use MagneroSEO\Infrastructure\WordPress\Connections\GoogleClient;
use MagneroSEO\Infrastructure\WordPress\Connections\OptionDocuments;
use MagneroSEO\Infrastructure\WordPress\Connections\PrefsStore;
use MagneroSEO\Infrastructure\WordPress\OptionRowFrame;

/**
 * The one place that puts the Google tools services together. It is built by the connections services (Connections\Services::for_site(), only when the caller of that factory passes the registered names),
 * from the very objects of the connections module: the same configuration store, module switch, access tokens, guarded transport (through the one GoogleClient), request facts, and the same key material and
 * installation scope as the secret stores. There is no second OAuth flow, no second token, no second vault and no second HTTP engine here. None of the six rows is read or written and nothing is sent when the
 * services are built: every object is only constructed (reads happen when an operation is called), and the six rows and the cron hook are the names the caller gave (Names), never names of this family. What is
 * read when they are built is the identity only: the borrowed site frame (or one pinned now) is copied and checked with the scope that is given (CompositionScope; the home setting is not read again), and each
 * of the six rows and the cron scheduler get their own copy of the result, so they work only in the site the frame belongs to and a closed frame stays closed (the scheduler asks the cron nothing in another site;
 * that is a check before and after each cron call, not a rollback). The permission closures and the transport are not guarded by it.
 *
 * - management: the settings, the key, the configured addresses, the watchlist, every stored read, the clearing of data (nothing here asks Google);
 * - actions: run, queue and process (the operations that can lead to a request to Google);
 * - worker: the run of the schedule (the cron callback on_tick()) and of "process now"; it also holds the local cleanup of the stored results and history by age (Retention, over the very stores of the results and the
 *   history that the rest of the family uses: no second row, no second scheduler, no request to Google);
 * - schedule: the scheduler of the next run;
 * - lifecycle: what the tools remove of the data derived from one Search Console authorization when it is disconnected (the connections service asks it after it changed the configuration; it holds the
 *   very stores of the queue, the history and the results that the rest of the family uses, and nothing else).
 */
final class Services {

	/**
	 * Creates the holder.
	 *
	 * @param Management      $management  The changes and the stored reads.
	 * @param Actions         $actions     The operations that can lead to a request.
	 * @param Worker          $worker      The run of the queue.
	 * @param Scheduler       $schedule    The scheduler of the next run.
	 * @param Lifecycle|null  $lifecycle   The cleanup of the data derived from a disconnected authorization; none for a holder made by hand (a disconnect then cleans nothing of the tools, and says so by having no part for them).
	 * @param RankInputs|null $rank_inputs The read-only door of the rank tracker (the watched keywords and the watchlist switch); none for a holder made by hand (the tracker then has nothing to read).
	 */
	public function __construct(
		public readonly Management $management,
		public readonly Actions $actions,
		public readonly Worker $worker,
		public readonly Scheduler $schedule,
		public readonly ?Lifecycle $lifecycle = null,
		public readonly ?RankInputs $rank_inputs = null,
	) {
	}

	/**
	 * The services of the running site.
	 *
	 * @param Names               $names       The registered names of the rows and the cron hook.
	 * @param ConfigStore         $config      The stored configuration of the connections module.
	 * @param PrefsStore          $prefs       The switch of the connections module.
	 * @param AccessTokens        $tokens      The access tokens of the module.
	 * @param GoogleClient        $client      The calls to Google (over the guarded transport of the module).
	 * @param Context             $context     The request facts.
	 * @param KeyMaterial         $key         The key material of the secret stores of the installation.
	 * @param string              $scope       The installation scope the ciphertext is bound to.
	 * @param Closure|null        $allows      Takes a user ID and a Permission constant and returns whether the person holds it (the role policy); only administrators when none is given.
	 * @param Closure|null        $can_edit    Takes a user ID, "post" or "term" and an ID and returns whether the person may edit it; the WordPress right when none is given.
	 * @param Closure|null        $home        Returns the configured home address; home_url( '/' ) when none is given.
	 * @param Closure|null        $site_public Returns whether the site lets search engines in; the visibility setting when none is given.
	 * @param OptionRowFrame|null $frame       The site frame the rows are bound to (the connections services give the one they captured); borrowed, never kept: a copy is checked and copied to every row. When none is given, the frame is pinned now.
	 * @param BrokerStore|null    $broker      The SHARED explicit backend store of the central broker (BrokerServices::$store, built before the tools by the connections services); none: the site has no central parts, there is no central
	 *                                         helper, boundary or runner and every path is the direct one. The central parts only wrap what is shared (this store, the module switch, the named-user rights, the stores of this family): no second client, key or vault.
	 */
	public static function for_site( Names $names, ConfigStore $config, PrefsStore $prefs, AccessTokens $tokens, GoogleClient $client, Context $context, KeyMaterial $key, string $scope, ?Closure $allows = null, ?Closure $can_edit = null, ?Closure $home = null, ?Closure $site_public = null, ?OptionRowFrame $frame = null, ?BrokerStore $broker = null ): self {
		// The scope is already given, so only the frame is collected and checked (on a copy of the borrowed one); a closed copy stays closed, and every row below gets its own copy of the result.
		$frame     = CompositionScope::capture( $frame ?? OptionRowFrame::pinned(), $scope )->frame;
		$settings  = new Store(
			new OptionDocuments( $names->settings, false, Limits::SETTINGS_BYTES, $frame ),
			static fn (): Settings => Settings::defaults(),
			static fn ( array $document ): ?Settings => Settings::from_stored( $document ),
			static fn ( array $document ): string => Shape::version_state( $document, Settings::VERSION )
		);
		$watchlist = new Store(
			new OptionDocuments( $names->watchlist, false, Limits::WATCHLIST_BYTES, $frame ),
			static fn (): Watchlist => Watchlist::defaults(),
			static fn ( array $document ): ?Watchlist => Watchlist::from_stored( $document ),
			static fn ( array $document ): string => Watchlist::state_of( $document )
		);
		$history   = new Store(
			new OptionDocuments( $names->history, false, Limits::HISTORY_BYTES, $frame ),
			static fn (): History => History::defaults(),
			static fn ( array $document ): ?History => History::from_stored( $document ),
			static fn ( array $document ): string => History::state_of( $document )
		);
		$results   = new Store(
			new OptionDocuments( $names->results, false, Limits::RESULTS_BYTES, $frame ),
			static fn (): Results => Results::defaults(),
			static fn ( array $document ): ?Results => Results::from_stored( $document ),
			static fn ( array $document ): string => Results::state_of( $document )
		);
		$jobs      = new Store(
			new OptionDocuments( $names->queue, false, Limits::QUEUE_BYTES, $frame ),
			static fn (): QueueState => QueueState::defaults(),
			static fn ( array $document ): ?QueueState => QueueState::from_stored( $document ),
			static fn ( array $document ): string => QueueState::state_of( $document )
		);
		$vault     = new CredentialVault( new OptionDocuments( $names->key, false, OptionDocuments::SECRET_MAX_BYTES, $frame ), $key, ServiceCredential::PAGESPEED, $names->key, $scope );
		$authority = new Authority( $allows, $can_edit, $context );
		$link      = new Connection( $config, $prefs, $context );
		$targets   = new Targets( $home ?? static fn (): string => home_url( '/' ), $site_public ?? static fn (): bool => (bool) get_option( 'blog_public' ) );
		$keys      = new KeyStore( $vault, $settings, $context );
		$queue     = new Queue( $jobs );
		$schedule  = new CronScheduler( $names->cron, $frame );
		$central   = null === $broker ? null : new CentralTools( $broker, $prefs, $allows ?? static fn ( int $user, string $permission ): bool => user_can( $user, 'manage_options' ), $authority, $targets, $settings, $watchlist, $results, $history, $context ); // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- The default of the named-user rights check asks one capability for every permission word; the closure type is fixed by the caller.
		$boundary  = new Boundary( $settings, $watchlist, $authority, $link, $keys, $targets, $central );
		$runner    = new Runner( $boundary, $queue, $results, $history, $tokens, $client, $keys, $targets, $context );
		$retention = new Retention( $results, $history );
		$cbound    = null === $central ? null : new CentralBoundary( $settings, $watchlist, $authority, $link, $central, $targets );
		$crunner   = null === $central || null === $cbound ? null : new CentralRunner( $cbound, $central, $queue, $results, $history, $context );
		$worker    = new Worker( $settings, $watchlist, $queue, $runner, $authority, $link, $schedule, $context, $retention, $crunner, $central );

		return new self(
			new Management( $settings, $watchlist, $history, $results, $queue, $authority, $link, $keys, $targets, $schedule, $worker, $context, $central ),
			new Actions( $watchlist, $queue, $boundary, $runner, $authority, $link, $worker, $schedule, $context, $central, $cbound ),
			$worker,
			$schedule,
			new Lifecycle( $results, $history, $jobs ),
			new RankInputs( $settings, $watchlist )
		);
	}
}
