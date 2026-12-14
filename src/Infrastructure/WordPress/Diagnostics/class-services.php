<?php
/**
 * Builds the diagnostics of a site.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Diagnostics;

use Closure;
use MagneroSEO\Domain\Crawler\HostResolver;
use MagneroSEO\Domain\Crawler\Limits as CrawlerLimits;
use MagneroSEO\Domain\Crawler\RateState;
use MagneroSEO\Domain\Diagnostics\Config;
use MagneroSEO\Domain\Diagnostics\Limits;
use MagneroSEO\Domain\Diagnostics\LiveState;
use MagneroSEO\Domain\Diagnostics\Membership;
use MagneroSEO\Domain\Diagnostics\Results;
use MagneroSEO\Domain\Diagnostics\RulesDocument;
use MagneroSEO\Domain\PageDefaults;
use MagneroSEO\Infrastructure\Http\Crawler\Fetcher;
use MagneroSEO\Infrastructure\Http\Crawler\PhpDnsSource;
use MagneroSEO\Infrastructure\Http\Crawler\SafeFetcher;
use MagneroSEO\Infrastructure\Http\Crawler\WordPressPinnedTransport;
use MagneroSEO\Infrastructure\Queue\StorageNames;
use MagneroSEO\Infrastructure\WordPress\Analysis\AuditService;
use MagneroSEO\Infrastructure\WordPress\Analysis\PostScanner;
use MagneroSEO\Infrastructure\WordPress\Connections\Context;
use MagneroSEO\Infrastructure\WordPress\Connections\OptionDocuments;
use MagneroSEO\Infrastructure\WordPress\ContextFactory;
use MagneroSEO\Infrastructure\WordPress\Crawler\PostWalker;
use MagneroSEO\Infrastructure\WordPress\Crawler\Rights;
use MagneroSEO\Infrastructure\WordPress\Crawler\Store;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use MagneroSEO\Infrastructure\WordPress\PluginInspector;
use MagneroSEO\Infrastructure\WordPress\Schema\PageOptions;
use MagneroSEO\Infrastructure\WordPress\Schema\VisibleBreadcrumbs;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;

/**
 * The one place that puts the diagnostics together, so that the composition names the five stored rows (the registered option names), the rows the link checker already owns
 * (the host rate), the names of the shared queue and the person's rights, and gets the services back. Nothing is read, written, scheduled, hooked or sent here: every object is only
 * built. The fetcher is the safe one of the link checker (name resolution judged address by address, a connection pinned to the judged address, TLS verified, bounded) unless a
 * contract check gives another one, which is held to the same interface. No storage name or hook name is written in this class: they are all arguments.
 *
 *  - management: every operation and every read of the module, for the screen and the tools (it asks who is asking, for every call);
 *  - robots: the one "robots_txt" callback of the module;
 *  - queue: the live phase inside the shared queue (the handler, the runner over the shared job document and lock, the tick callback);
 *  - breadcrumbs: the visible breadcrumb (shortcode, block, PHP filter), one service;
 *  - config: the stored configuration (the module switch, the opt-in, the breadcrumb choices).
 */
final class Services {

	/**
	 * Creates the holder.
	 *
	 * @param Store              $config      The stored configuration.
	 * @param Management         $management  The operations and the reads.
	 * @param RobotsOutput       $robots      The robots.txt callback.
	 * @param LiveQueue          $queue       The live phase in the shared queue.
	 * @param VisibleBreadcrumbs $breadcrumbs The visible breadcrumb.
	 *
	 * @phpstan-param Store<Config> $config
	 */
	public function __construct(
		public readonly Store $config,
		public readonly Management $management,
		public readonly RobotsOutput $robots,
		public readonly LiveQueue $queue,
		public readonly VisibleBreadcrumbs $breadcrumbs,
	) {
	}

	/**
	 * Whether the module is switched on, from the options cache: what the bootstrap reads once, from one small autoloaded row, to give the module registry its choice. Nothing else
	 * of the module is built for it. Off when nothing is stored or the value cannot be read.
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
	 * @param Names              $names        The registered names of the five stored rows.
	 * @param string             $rates        The registered name of the host rate row of the link checker (shared: the same row, the same gap, the same holds).
	 * @param StorageNames       $queue_names  The registered names of the shared queue (job document, lock, tick hook).
	 * @param SettingsRepository $settings     The site settings.
	 * @param MetaRepository     $post_meta    The stored SEO document of a post.
	 * @param ObjectSupport      $support      The post types the product manages.
	 * @param PluginInspector    $inspector    Facts about other SEO plugins.
	 * @param PageDefaults|null  $defaults     The defaults of single pages that optional modules know, null for none.
	 * @param ContextFactory     $contexts     The describer of the main query (the one the head uses).
	 * @param PageOptions        $page_options The reader of the per page choice and of the ancestors of the trail (the one the structured data uses).
	 * @param Rights             $rights       Who may do what.
	 * @param Closure            $audit        Returns the audit service (the one the audit screen uses).
	 * @param Closure|null       $special      Asks the public bridge of the news and video outputs for addresses; null for none.
	 * @param Fetcher|null       $fetcher      The fetcher; the safe one when none is given.
	 * @param Context|null       $context      The request facts (time, random); those of the request when none is given.
	 *
	 * @phpstan-param Closure(): AuditService $audit
	 * @phpstan-param (Closure(string, string, bool): array<int, string>)|null $special
	 */
	public static function for_site( Names $names, string $rates, StorageNames $queue_names, SettingsRepository $settings, MetaRepository $post_meta, ObjectSupport $support, PluginInspector $inspector, ?PageDefaults $defaults, ContextFactory $contexts, PageOptions $page_options, Rights $rights, Closure $audit, ?Closure $special = null, ?Fetcher $fetcher = null, ?Context $context = null ): self {
		$context ??= Context::for_request( '' );
		$fetcher ??= new SafeFetcher( new HostResolver( new PhpDnsSource() ), new WordPressPinnedTransport() );

		$config  = new Store( new OptionDocuments( $names->config, true ), Config::class );
		$rules   = new Store( new OptionDocuments( $names->rules ), RulesDocument::class, Limits::RULES_DOC_BYTES );
		$state   = new Store( new OptionDocuments( $names->state ), LiveState::class, Limits::STATE_DOC_BYTES );
		$results = new Store( new OptionDocuments( $names->results ), Results::class, Limits::RESULT_DOC_BYTES );
		$members = new Store( new OptionDocuments( $names->membership ), Membership::class, Limits::MEMBERSHIP_DOC + 65536 );
		$rate    = new Store( new OptionDocuments( $rates ), RateState::class, CrawlerLimits::RATE_DOC_BYTES );

		$requester = new Requester( $config, $state, $rate, new PageFetcher( $fetcher ), $context );
		$observer  = new Observer( $requester );
		$preview   = new RobotsPreview();
		$inventory = new Inventory( $settings, $inspector, $special );
		$probes    = new Probes( $observer, $preview, $inventory, $context );
		$expected  = new ExpectedReader( $settings, $post_meta, $support, $inspector, $defaults );
		$service   = $audit();

		$handler = new LiveHandler(
			$config,
			$state,
			$results,
			$members,
			$rules,
			$requester,
			$probes,
			$observer,
			$expected,
			$inventory,
			new PostWalker( $support ),
			$service,
			$rights,
			$context,
			static fn (): int => ( new PostScanner() )->count( $support->post_types() )
		);
		$queue   = new LiveQueue( $queue_names, $handler );
		$crumbs  = new VisibleBreadcrumbs(
			$settings,
			$contexts,
			$page_options,
			$support,
			static function () use ( $config ): ?Config {
				$read = $config->read( false )['document'];

				return $read instanceof Config ? $read : null;
			}
		);

		$management = new Management(
			$config,
			$rules,
			$state,
			$results,
			$members,
			$requester,
			$observer,
			$probes,
			$preview,
			$inventory,
			$expected,
			new NoindexConflicts( $service ),
			$queue,
			$service,
			$rights,
			$context,
			static fn ( int $user ): bool => user_can( $user, 'manage_options' ),
			static fn (): VisibleBreadcrumbs => $crumbs
		);

		return new self( $config, $management, new RobotsOutput( $rules ), $queue, $crumbs );
	}
}
