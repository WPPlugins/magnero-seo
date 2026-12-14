<?php
/**
 * Builds the IndexNow services of a site.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\IndexNow;

use Closure;
use MagneroSEO\Domain\Connections\KeyMaterial;
use MagneroSEO\Domain\IndexNow\KeyVault;
use MagneroSEO\Domain\PageDefaults;
use MagneroSEO\Infrastructure\Http\Transport;
use MagneroSEO\Infrastructure\Http\WordPressTransport;
use MagneroSEO\Infrastructure\Queue\CronScheduler;
use MagneroSEO\Infrastructure\Queue\Scheduler;
use MagneroSEO\Infrastructure\WordPress\Connections\CompositionScope;
use MagneroSEO\Infrastructure\WordPress\Connections\Context;
use MagneroSEO\Infrastructure\WordPress\Connections\KeySource;
use MagneroSEO\Infrastructure\WordPress\Connections\MutationLock;
use MagneroSEO\Infrastructure\WordPress\Connections\OptionDocuments;
use MagneroSEO\Infrastructure\WordPress\Connections\TokenLockStore;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use MagneroSEO\Infrastructure\WordPress\OptionRowFrame;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use MagneroSEO\Infrastructure\WordPress\Sitemap\MetaRows;
use WP_Post;

/**
 * The one place that puts the IndexNow services together, so the bootstrap names the five stored rows (the registered option names), the cron hook
 * and the one permission closure and gets the services back. No owned row is read or written and nothing is sent here: every object is only built. What is read is the configured identity (the current site and the
 * configured home address) when no scope is given, and only under a site frame pinned before that read: the four option documents and the lock row are then bound to that very frame, and the cron scheduler gets its own copy of it (it asks the cron nothing in another site: a check before and after each cron call, not a rollback), so a graph made on one site
 * and first used on another answers "cannot say" instead of mixing the two. A failed, unknown or drifted identity read gives permanently closed row stores, never stores that bind later. The metadata reader of the
 * pages is MetaRows::pinned(), taken before anything else here (before the option frame is pinned and before the configured home address or any scope is read, so that none of them can move the site first): its metadata reader
 * refuses with a fixed error when it is reached on another site (the preparation of a page turns that error into an unreadable page and may go on), and a site that cannot be proven gives a reader that is closed for good. A path that never reaches the reader is not refused. The settings, the page meta and the object support that are handed in, the home and
 * permission closures and the transport are not guarded by that frame, and a missing database object is a TypeError of the MetaRows factory instead of a fully closed graph. The transport is the
 * guarded WordPress one unless a test gives another (which is held to the same allowlist); the key material comes from the server unless a test gives
 * one. No storage name or hook name is written in this class: they are all arguments.
 *
 * - management: every change and every read of the module, for administrators (the closure the bootstrap gives, the connections permission);
 * - worker: the run of the schedule (the cron callback) and of "send now";
 * - watcher: the event side (the actions of a save), hooked by the module only while it is on;
 * - route: the key file, hooked by the module only while it is on.
 */
final class Services {

	/**
	 * Creates the holder.
	 *
	 * @param ConfigStore   $config     The stored configuration (the switch).
	 * @param Management    $management The changes and the reads.
	 * @param Worker        $worker     The run that sends.
	 * @param ChangeWatcher $watcher    The watcher of the saves.
	 * @param KeyRoute      $route      The key file.
	 * @param Scheduler     $schedule   The scheduler of the run.
	 */
	public function __construct(
		public readonly ConfigStore $config,
		public readonly Management $management,
		public readonly Worker $worker,
		public readonly ChangeWatcher $watcher,
		public readonly KeyRoute $route,
		public readonly Scheduler $schedule,
	) {
	}

	/**
	 * The store of the switch alone: what the bootstrap reads once, from one autoloaded row, to give the module registry its choice. Nothing else of
	 * the module is built for it.
	 *
	 * @param string              $option The registered name of the configuration row.
	 * @param OptionRowFrame|null $frame  The site frame the row is bound to (copied, never shared); the lazy binding of the first use when none is given.
	 */
	public static function config_store( string $option, ?OptionRowFrame $frame = null ): ConfigStore {
		return new ConfigStore( new OptionDocuments( $option, true, null, $frame ) );
	}

	/**
	 * The services of the running site.
	 *
	 * @param array{config: string, key: string, queue: string, history: string, lock: string} $options    The registered names of the five stored rows.
	 * @param string                                                                           $tick_hook  The registered cron hook of the run.
	 * @param Closure                                                                          $can_manage Returns whether the caller may manage the connections (the connections permission).
	 * @param SettingsRepository                                                               $settings   The site settings.
	 * @param MetaRepository                                                                   $post_meta  The per-page SEO documents.
	 * @param ObjectSupport                                                                    $support    The post types that carry Magnero SEO data.
	 * @param PageDefaults|null                                                                $defaults   The defaults of the pages of the optional modules (the very object the head and the sitemaps ask).
	 * @param Closure|null                                                                     $redirected Takes an absolute path and returns whether a redirect rule of the product claims it; null when none is asked.
	 * @param Closure|null                                                                     $can_edit   Takes a post ID and returns whether the current person may edit it (null: it does not exist); the WordPress right when none is given.
	 * @param Transport|null                                                                   $transport  The transport that really sends; the WordPress one when none is given.
	 * @param KeyMaterial|null                                                                 $key        The key material of the server; read from the server when none is given.
	 * @param string|null                                                                      $scope      The installation scope the key store is bound to; the blog ID and the configured origin when none is given (collected under the pinned frame; a given scope never skips the frame, the rows stay bound to the site this was called on).
	 * @param Closure|null                                                                     $home       Returns the configured home address; home_url( '/' ) when none is given.
	 * @param Closure|null                                                                     $finish     Ends the request after the key file was served; exit when none is given.
	 */
	public static function for_site( array $options, string $tick_hook, Closure $can_manage, SettingsRepository $settings, MetaRepository $post_meta, ObjectSupport $support, ?PageDefaults $defaults = null, ?Closure $redirected = null, ?Closure $can_edit = null, ?Transport $transport = null, ?KeyMaterial $key = null, ?string $scope = null, ?Closure $home = null, ?Closure $finish = null ): self {
		global $wpdb;

		$meta_rows = MetaRows::pinned( $wpdb );

		$pinned     = OptionRowFrame::pinned();
		$context    = Context::for_request( '' );
		$home     ??= static fn (): string => home_url( '/' );
		$can_edit ??= static fn ( int $post_id ): ?bool => get_post( $post_id ) instanceof WP_Post ? current_user_can( 'edit_post', $post_id ) : null;
		$warm       = static function ( array $ids ): void {
			// The rows of the named pages with one query; no meta and no terms (the right to edit a page needs the row, not its meta).
			if ( function_exists( '_prime_post_caches' ) ) {
				_prime_post_caches( $ids, false, false );
			}
		};
		$source     = new KeySource();
		$captured   = CompositionScope::capture( $pinned, $scope );
		$frame      = $captured->frame;
		$scope      = $captured->scope;
		$config     = self::config_store( $options['config'], $frame );
		$queue      = new QueueStore( new OptionDocuments( $options['queue'], false, null, $frame ) );
		$history    = new HistoryStore( new OptionDocuments( $options['history'], false, null, $frame ) );
		$vault      = new KeyVault( new OptionDocuments( $options['key'], false, null, $frame ), $key ?? $source->material( $scope ), $options['key'], $scope );
		$judge      = new Targets( $settings, $post_meta, $meta_rows, $support, $defaults, $redirected );
		$schedule   = new CronScheduler( $tick_hook, $frame );
		$intake     = new Intake( $config, $queue, $judge, $schedule, $support, $home );
		$submitter  = new Submitter( $transport ?? new WordPressTransport() );
		$worker     = new Worker( $config, $queue, $history, $vault, $judge, $submitter, $schedule, $context, $home );
		$lock       = new MutationLock( new TokenLockStore( $options['lock'], $frame ), $context );

		return new self(
			$config,
			new Management( $config, $queue, $history, $vault, $intake, $worker, $submitter, $schedule, $lock, $context, $can_manage, $home, $can_edit, $warm ),
			$worker,
			new ChangeWatcher( $config, $intake, $support ),
			new KeyRoute( $config, $vault, $home, $finish ),
			$schedule
		);
	}
}
