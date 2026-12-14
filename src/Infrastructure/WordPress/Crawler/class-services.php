<?php
/**
 * Builds the link checker's services of a site.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Crawler;

use Closure;
use MagneroSEO\Domain\Crawler\Config;
use MagneroSEO\Domain\Crawler\HostResolver;
use MagneroSEO\Domain\Crawler\Limits;
use MagneroSEO\Domain\Crawler\QueueState;
use MagneroSEO\Domain\Crawler\RateState;
use MagneroSEO\Domain\Crawler\ResultState;
use MagneroSEO\Domain\Crawler\RobotsLibrary;
use MagneroSEO\Infrastructure\Http\Crawler\Fetcher;
use MagneroSEO\Infrastructure\Http\Crawler\PhpDnsSource;
use MagneroSEO\Infrastructure\Http\Crawler\SafeFetcher;
use MagneroSEO\Infrastructure\Http\Crawler\WordPressPinnedTransport;
use MagneroSEO\Infrastructure\Queue\CronScheduler;
use MagneroSEO\Infrastructure\Queue\Scheduler;
use MagneroSEO\Infrastructure\WordPress\Connections\Context;
use MagneroSEO\Infrastructure\WordPress\Connections\OptionDocuments;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use WP_Post;

/**
 * The one place that puts the link checker together, so the bootstrap names the five stored rows (the registered option names), the cron hook and the
 * person's rights and gets the services back. Nothing is read, written, scheduled or sent here: every object is only built. The fetcher is the safe one
 * (name resolution judged address by address, a connection pinned to the judged address, TLS verified, bounded) unless a contract check gives another one,
 * which is held to the same interface. No storage name or hook name is written in this class: they are all arguments.
 *
 * - management: every operation and every read of the module, for the screen and the tools (it asks who is asking, for every call);
 * - worker: the run of the schedule (the cron callback) and of "process now";
 * - config: the stored configuration (the switch);
 * - schedule: the scheduler of the run.
 *
 * Wiring owed to the integrator (not done here): the five option names and the cron hook in the register of owned data, the module in the registry with
 * its stored switch (Services::is_enabled()), the services behind a lazy handle, the handler for the tool family and the section in a panel.
 */
final class Services {

	/**
	 * Creates the holder.
	 *
	 * @param Store      $config     The stored configuration.
	 * @param Management $management The operations and the reads.
	 * @param Worker     $worker     The run.
	 * @param Scheduler  $schedule   The scheduler of the run.
	 *
	 * @phpstan-param Store<Config> $config
	 */
	public function __construct(
		public readonly Store $config,
		public readonly Management $management,
		public readonly Worker $worker,
		public readonly Scheduler $schedule,
	) {
	}

	/**
	 * Whether the module is switched on, from the options cache: what the bootstrap reads once, from one small autoloaded row, to give the module registry
	 * its choice. Nothing else of the module is built for it. Off when nothing is stored or the value cannot be read.
	 *
	 * @param string $option The registered name of the configuration row.
	 */
	public static function is_enabled( string $option ): bool {
		$read = ( new Store( new OptionDocuments( $option, true ), Config::class ) )->read( false );

		return $read['document'] instanceof Config && $read['document']->enabled;
	}

	/**
	 * The services of the running site.
	 *
	 * @param array<string, string> $options   The registered names of the five stored rows.
	 * @param string                $tick_hook The registered cron hook of the run.
	 * @param Rights                $rights    Who may do what.
	 * @param ObjectSupport         $support   The post types that carry Magnero SEO data.
	 * @param Closure               $redirects Returns the redirect management service (the very object the rule screen uses).
	 * @param Closure               $running   Returns whether the redirects module is running on this site.
	 * @param Fetcher|null          $fetcher   The fetcher; the safe one when none is given.
	 * @param Closure|null          $home      Returns the configured home address; home_url( '/' ) when none is given.
	 * @param Context|null          $context   The request facts (time, random); those of the request when none is given.
	 * @phpstan-param array{config: string, queue: string, results: string, robots: string, rates: string} $options
	 */
	public static function for_site( array $options, string $tick_hook, Rights $rights, ObjectSupport $support, Closure $redirects, Closure $running, ?Fetcher $fetcher = null, ?Closure $home = null, ?Context $context = null ): self {
		$context ??= Context::for_request( '' );
		$home    ??= static fn (): string => home_url( '/' );
		$fetcher ??= new SafeFetcher( new HostResolver( new PhpDnsSource() ), new WordPressPinnedTransport() );

		$config   = new Store( new OptionDocuments( $options['config'], true ), Config::class );
		$queue    = new Store( new OptionDocuments( $options['queue'] ), QueueState::class, Limits::QUEUE_DOC_BYTES );
		$results  = new Store( new OptionDocuments( $options['results'] ), ResultState::class, Limits::RESULT_DOC_BYTES );
		$robots   = new Store( new OptionDocuments( $options['robots'] ), RobotsLibrary::class, Limits::ROBOTS_DOC_BYTES );
		$rates    = new Store( new OptionDocuments( $options['rates'] ), RateState::class, Limits::RATE_DOC_BYTES );
		$schedule = new CronScheduler( $tick_hook );
		$sources  = new SourceReader( $support, $home );
		$gate     = new RobotsGate( $robots );
		$intake   = new Intake( $config, $queue, $results, $sources, $schedule, $context, new PostWalker( $support ) );
		$worker   = new Worker( $config, $queue, $results, $rates, $gate, $sources, $fetcher, $schedule, $context, $rights );
		$redirect = new RedirectAction( $results, $sources, $rights, $redirects, $running );

		$exists = static fn ( int $post_id ): bool => get_post( $post_id ) instanceof WP_Post;
		$title  = static fn ( int $post_id ): string => wp_strip_all_tags( get_the_title( $post_id ) );
		$warm   = static function ( array $ids ): void {
			// The rows of the named posts with one query; no meta and no terms (the right to edit a post needs the row, not its meta).
			if ( function_exists( '_prime_post_caches' ) ) {
				_prime_post_caches( $ids, false, false );
			}
		};

		return new self(
			$config,
			new Management( $config, $queue, $results, $robots, $rates, $intake, $worker, $redirect, $schedule, $rights, $context, $exists, $title, $warm ),
			$worker,
			$schedule
		);
	}
}
