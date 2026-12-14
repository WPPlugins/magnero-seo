<?php
/**
 * The sitemap commands: what is served, and the invalidation of what is kept.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\CLI;

use Closure;
use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\CLI\Answer;
use MagneroSEO\Domain\CLI\Input;
use MagneroSEO\Domain\Settings;
use MagneroSEO\Domain\Sitemap\Source;
use MagneroSEO\Infrastructure\WordPress\Access\Gate;
use MagneroSEO\Infrastructure\WordPress\PluginInspector;
use MagneroSEO\Infrastructure\WordPress\Sitemap\ObjectCachePlans;

/**
 * The sitemaps of this product are lazy: no file is written and nothing is built ahead. An address builds its answer from the site when it is asked, and the only thing kept
 * between requests is the plan of the windows of a source in the object cache (ObjectCachePlans), under a generation that moves when content, terms, users, the settings or the
 * rewrite state change. So these commands are honest about exactly that and nothing more:
 *
 *  - status reads the module, the settings, the public state of the site, whether another SEO plugin owns the front end, the families of sources the sitemap lists (the keys the
 *    sources give; objects only, no query, no scan of the site) and whether a plan keeper and a persistent object cache exist. It writes nothing, enqueues nothing and flushes
 *    nothing. It never states a count of generated sitemaps, because none is generated.
 *  - rebuild moves the generation of the plan keeper (ObjectCachePlans::forget()), which makes every kept plan a miss; the sitemaps are built again by the next request for them.
 *    It is refused with its own word when the module is not active, the sitemap is switched off, the site is not public, another plugin owns the front end, or no plan keeper is
 *    wired; it changes nothing (status "unchanged") when no persistent object cache exists, because then nothing is kept between requests and a write to the cache of this
 *    process would only look like work done. --dry-run says what it would do and does not touch the cache. No XML is written by these commands.
 *
 * Both need the settings right (the sitemap controls are administration today), asked for the acting user.
 */
final class SitemapCommand {

	/**
	 * The module of the sitemaps.
	 */
	private const MODULE = 'sitemap';

	/**
	 * Creates the command.
	 *
	 * @param Runner                $runner    The runner.
	 * @param Gate                  $gate      The permission rule.
	 * @param Closure               $settings  Gives the settings of the site now.
	 * @param Closure               $modules   Gives what became of every module (Registry::status()).
	 * @param PluginInspector       $inspector Tells whether another SEO plugin owns the front end.
	 * @param Closure               $sources   Gives the sources of the sitemap for settings (objects only, no query), as the sitemap output builds them.
	 * @param ObjectCachePlans|null $plans     The keeper of the plans, null while it is not wired.
	 *
	 * @phpstan-param Closure(): Settings $settings
	 * @phpstan-param Closure(): array<string, array{enabled: bool, active: bool, reason: string, dependencies: string[]}> $modules
	 * @phpstan-param Closure(Settings): iterable<Source> $sources
	 */
	public function __construct(
		private readonly Runner $runner,
		private readonly Gate $gate,
		private readonly Closure $settings,
		private readonly Closure $modules,
		private readonly PluginInspector $inspector,
		private readonly Closure $sources,
		private readonly ?ObjectCachePlans $plans,
	) {
	}

	/**
	 * Shows what is served and what is kept.
	 *
	 * @param array<mixed> $args  The positional arguments.
	 * @param array<mixed> $assoc The associative arguments.
	 */
	public function status( array $args, array $assoc ): void {
		$this->runner->run( 'sitemap status', $args, $assoc, array(), 0, fn ( Input $in, int $user ): Closure => fn (): Answer => $this->shown( 'sitemap status', $user ) );
	}

	/**
	 * Invalidates the kept plans, so that the sitemaps are built again on their next request.
	 *
	 * @param array<mixed> $args  The positional arguments.
	 * @param array<mixed> $assoc The associative arguments.
	 */
	public function rebuild( array $args, array $assoc ): void {
		$this->runner->run(
			'sitemap rebuild',
			$args,
			$assoc,
			array( 'dry-run' ),
			0,
			function ( Input $in, int $user ): Closure {
				$dry = $in->flag( 'dry-run' );

				return fn (): Answer => $this->rebuilt( 'sitemap rebuild', $user, $dry );
			}
		);
	}

	/**
	 * The state of the sitemaps.
	 *
	 * @param string $command The command.
	 * @param int    $user    The acting user.
	 */
	private function shown( string $command, int $user ): Answer {
		if ( ! $this->gate->allows_user( $user, Permission::SETTINGS ) ) {
			return Answer::denied( $command );
		}

		$facts = $this->facts();

		$rows = array(
			array(
				'fact'  => 'module_active',
				'value' => $facts['module_active'],
			),
			array(
				'fact'  => 'module_reason',
				'value' => $facts['module_reason'],
			),
			array(
				'fact'  => 'sitemap_enabled',
				'value' => $facts['sitemap_enabled'],
			),
			array(
				'fact'  => 'site_public',
				'value' => $facts['site_public'],
			),
			array(
				'fact'  => 'front_end_free',
				'value' => $facts['front_end_free'],
			),
			array(
				'fact'  => 'served',
				'value' => '' === $facts['not_served'],
			),
			array(
				'fact'  => 'not_served_reason',
				'value' => $facts['not_served'],
			),
			array(
				'fact'  => 'families',
				'value' => $facts['families'],
			),
			array(
				'fact'  => 'plan_keeper',
				'value' => $facts['plan_keeper'],
			),
			array(
				'fact'  => 'persistent_object_cache',
				'value' => $facts['persistent_cache'],
			),
		);

		return Answer::of(
			$command,
			Answer::OK,
			'ok',
			'The sitemaps are built per request from the site; nothing is generated ahead and no count of generated sitemaps exists. Only the plans of the windows are kept, in the object cache.',
			array(
				'data' => array(
					'served'     => '' === $facts['not_served'],
					'not_served' => $facts['not_served'],
					'lazy'       => true,
					'module'     => array(
						'id'     => self::MODULE,
						'active' => $facts['module_active'],
						'reason' => $facts['module_reason'],
					),
					'settings'   => array( 'sitemap_enabled' => $facts['sitemap_enabled'] ),
					'site'       => array(
						'public'         => $facts['site_public'],
						'front_end_free' => $facts['front_end_free'],
					),
					'families'   => $facts['families'],
					'cache'      => array(
						'plan_keeper' => $facts['plan_keeper'],
						'persistent'  => $facts['persistent_cache'],
					),
				),
			)
		)->with_rows( array( 'fact', 'value' ), $rows );
	}

	/**
	 * Invalidates the kept plans.
	 *
	 * @param string $command The command.
	 * @param int    $user    The acting user.
	 * @param bool   $dry     Whether nothing may be touched.
	 */
	private function rebuilt( string $command, int $user, bool $dry ): Answer {
		if ( ! $this->gate->allows_user( $user, Permission::SETTINGS ) ) {
			return Answer::denied( $command );
		}

		$facts = $this->facts();

		if ( '' !== $facts['not_served'] ) {
			return Answer::unavailable( $command, $facts['not_served'], 'The sitemaps are not served on this site, so there is nothing to rebuild. Nothing was changed.', array( 'data' => array( 'served' => false ) ) );
		}

		if ( null === $this->plans ) {
			return Answer::unavailable( $command, 'no_plan_keeper', 'The keeper of the sitemap plans is not wired. Nothing was changed.' );
		}

		if ( ! $facts['persistent_cache'] ) {
			return Answer::of(
				$command,
				Answer::UNCHANGED,
				'nothing_kept',
				'There is no persistent object cache, so no plan is kept between requests: every request builds its sitemap anew and there is nothing to invalidate.',
				array(
					'data' => array(
						'lazy'       => true,
						'persistent' => false,
					),
				)
			);
		}

		if ( $dry ) {
			return Answer::of(
				$command,
				Answer::OK,
				'dry_run',
				'Dry run: the generation of the plan keeper would move, which makes every kept plan a miss. Nothing was changed.',
				array(
					'data' => array(
						'dry_run'          => true,
						'would_invalidate' => true,
						'lazy'             => true,
					),
				)
			);
		}

		$this->plans->forget();

		return Answer::of(
			$command,
			Answer::OK,
			'invalidated',
			'The kept sitemap plans were invalidated. The sitemaps are built again by the next request for them; no file was written and no count of generated sitemaps is known.',
			array(
				'data' => array(
					'invalidated' => true,
					'lazy'        => true,
					'families'    => $facts['families'],
				),
			)
		);
	}

	/**
	 * The facts of the sitemaps now. Objects and options kept in memory only: no query, no scan of the site.
	 *
	 * @return array{module_active: bool, module_reason: string, sitemap_enabled: bool, site_public: bool, front_end_free: bool, not_served: string, families: list<string>, plan_keeper: bool, persistent_cache: bool}
	 */
	private function facts(): array {
		$settings = ( $this->settings )();
		$module   = ( $this->modules )()[ self::MODULE ] ?? null;
		$active   = is_array( $module ) && true === $module['active'];
		$reason   = is_array( $module ) ? $module['reason'] : 'module_missing';
		$enabled  = $settings->sitemap_enabled();
		$public   = (bool) get_option( 'blog_public' );
		$free     = $this->inspector->owns_frontend();

		return array(
			'module_active'    => $active,
			'module_reason'    => $reason,
			'sitemap_enabled'  => $enabled,
			'site_public'      => $public,
			'front_end_free'   => $free,
			'not_served'       => $this->not_served( $active, $enabled, $public, $free ),
			'families'         => $this->families( $settings ),
			'plan_keeper'      => null !== $this->plans,
			'persistent_cache' => wp_using_ext_object_cache(),
		);
	}

	/**
	 * The word of the first reason the sitemaps are not served, empty when they are.
	 *
	 * @param bool $active  Whether the module is active.
	 * @param bool $enabled Whether the settings switch the sitemap on.
	 * @param bool $exposed Whether the site is public.
	 * @param bool $free    Whether no other plugin owns the front end.
	 */
	private function not_served( bool $active, bool $enabled, bool $exposed, bool $free ): string {
		return match ( true ) {
			! $active => 'module_not_active',
			! $enabled => 'sitemap_disabled',
			! $exposed => 'site_not_public',
			! $free => 'front_end_owned_by_other_plugin',
			default => '',
		};
	}

	/**
	 * The keys of the families of sources the sitemap lists (posts:type, taxonomies:name, users), as the sources give them. Building them reads no row.
	 *
	 * @param Settings $settings The settings.
	 * @return list<string>
	 */
	private function families( Settings $settings ): array {
		$keys = array();

		foreach ( ( $this->sources )( $settings ) as $source ) {
			$keys[] = $source->key();
		}

		return $keys;
	}
}
