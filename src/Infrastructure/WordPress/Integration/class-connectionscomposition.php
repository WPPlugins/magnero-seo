<?php
/**
 * The connections facade and the Google tools of ONE composed site graph.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Integration;

use LogicException;
use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Infrastructure\WordPress\Access;
use MagneroSEO\Infrastructure\WordPress\Access\Gate;
use MagneroSEO\Infrastructure\WordPress\Analytics\GoogleTools\Services as GoogleToolsServices;
use MagneroSEO\Infrastructure\WordPress\Analytics\RankTracker\ScheduledReadPermit;
use MagneroSEO\Infrastructure\WordPress\Connections\Services;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use Throwable;

/**
 * Owns the one GoogleToolsComposition and the one connections facade (Connections\Services) of a single graph, so that nothing of them is kept in a static field of the request. The Google tools
 * are the optional part of that one facade and the facade is built with the names and the closures of the tools, so the two close a cycle: the composition of the tools is made first, with a closure
 * that asks this object for the facade, and the facade is made later by get(). The closure is only called when the cron hook fires or an admin request needs the panel, never while this object or the
 * composition of the tools is made, so the cycle is closed before anybody can use it.
 *
 * The factory for_site() observes the site through the gate (the context checks read the current site of WordPress, nothing more), but it reads no configured identity, no owned row, no policy and builds no service; it
 * writes, registers, hooks, schedules and sends nothing. The facade factory does collect the configured home and the callback address (settings that the product does not own), so it runs only in get(), and only
 * while WordPress is on the site the gate was made for; it reads no owned row and sends no request. A foreign, closed or unobserved site, a recursive get() and a build that failed are all refused with the one fixed
 * error below; a refused or failed build keeps nothing and promises no rollback of whatever the factory had done, and the same original site may ask again. A facade that was built is never handed out on another site. Two
 * compositions share no state, so two graphs share no facade and no Google tools.
 */
final class ConnectionsComposition {

	/**
	 * The facade, null until get() built it on the site of the gate.
	 *
	 * @var Services|null
	 */
	private ?Services $services = null;

	/**
	 * Whether the facade is being built right now (a recursive get() is refused).
	 *
	 * @var bool
	 */
	private bool $building = false;

	/**
	 * Holds the parts; use for_site().
	 *
	 * @param GoogleToolsComposition $google     The composition of the Google tools of this graph.
	 * @param Gate                   $gate       The one gate of this graph (its site is the only one the facade is built or given on).
	 * @param ScheduledReadPermit    $permit     The permit of the rank tracker's own scheduled run: the report permission of the facade is "the current person may read reports OR this permit is open", and it is open only inside the tracker's run.
	 */
	private function __construct(
		private readonly GoogleToolsComposition $google,
		private readonly Gate $gate,
		private readonly ScheduledReadPermit $permit = new ScheduledReadPermit(),
	) {
	}

	/**
	 * The permit of the rank tracker's scheduled run (the very object the report permission of the facade consults). Asking for it builds nothing.
	 */
	public function read_permit(): ScheduledReadPermit {
		return $this->permit;
	}

	/**
	 * Builds the composition of the graph of the gate: its Google tools composition (names and closures only) and the empty slot of the facade. The gate is asked whether WordPress is on its site (before and after);
	 * no configured identity, owned row or policy is read, no service is built, and nothing is registered, hooked, scheduled or sent.
	 *
	 * @param Gate          $gate    The one gate of the graph; it must be bound to the site that is current now.
	 * @param Access        $access  The object rights (the right of WordPress on a post or a term).
	 * @param ObjectSupport $support The post types and taxonomies the product supports.
	 *
	 * @throws LogicException When the gate is not bound or WordPress is not on its site, now or after the parts were made.
	 */
	public static function for_site( Gate $gate, Access $access, ObjectSupport $support ): self {
		self::require_site( $gate );

		// The closure reaches the composition through this typed slot (an object, so the closure shares it, not a copy of a variable). It is filled below, before the composition is returned; a closure that is
		// asked before that finds it empty and is refused.
		$slot = new class() {
			/**
			 * The composition of the graph, null until for_site() has made it.
			 *
			 * @var ConnectionsComposition|null
			 */
			public ?ConnectionsComposition $composition = null;
		};

		$google = GoogleToolsComposition::for_site(
			$gate,
			$access,
			$support,
			static function () use ( $slot ): ?GoogleToolsServices {
				$composition = $slot->composition;

				if ( null === $composition ) {
					throw new LogicException( 'The connection composition is unavailable.' );
				}

				return $composition->get()->google_tools;
			}
		);

		$composition       = new self( $google, $gate );
		$slot->composition = $composition;

		self::require_site( $gate );

		return $composition;
	}

	/**
	 * The composition of the Google tools of this graph (the very object the facade is built over); it is not registered or hooked by asking for it.
	 */
	public function google(): GoogleToolsComposition {
		return $this->google;
	}

	/**
	 * The connections facade of this graph, built on the first call on the site of the gate and kept: the admin screens, the MCP tools and the cron callback of the graph share this one object. The
	 * facade is built with the registered names of the five stored rows, the closure of the connections permission and of the reports permission, the names, the rights and the cleanup row of the
	 * Google tools, and the two registered names of the central broker rows (OwnedData::OPTION_CONNECTIONS_BROKER and OPTION_ANALYTICS_BROKER_CACHE, which become the facade's reports router and broker management; the
	 * Google tools stay direct). The factory collects the configured home and the callback address (not owned settings) and, for the broker, the server-owned configuration and the frame of its dedicated authority (no
	 * option, no secret); it reads no owned row and sends no request. The memoization and the site guards above are unchanged.
	 *
	 * @throws LogicException When the site is not the gate's, before or after the build, when a build is already running or when the build failed.
	 */
	public function get(): Services {
		if ( $this->building || ! $this->in_site() ) {
			throw new LogicException( 'The connection composition is unavailable.' );
		}

		if ( null !== $this->services ) {
			return $this->services;
		}

		$this->building = true;

		try {
			// The report permission is "the current person may read reports" or, inside the rank tracker's own scheduled run only, the permit that run holds open (see ScheduledReadPermit).
			$reports_right = $this->gate->closure( Permission::REPORTS );
			$permit        = $this->permit;
			$can_read      = fn (): bool => true === $reports_right() || ( $this->in_site() && $permit->open() );
			$services      = Services::for_site(
				array(
					'prefs'  => OwnedData::OPTION_CONNECTIONS_PREFS,
					'config' => OwnedData::OPTION_CONNECTIONS_CONFIG,
					'vault'  => OwnedData::OPTION_CONNECTIONS_VAULT,
					'lock'   => OwnedData::OPTION_CONNECTIONS_LOCK,
					'cache'  => OwnedData::OPTION_ANALYTICS_CACHE,
				),
				$this->gate->closure( Permission::CONNECTIONS ),
				$can_read,
				google_names: $this->google->names,
				google_allows: $this->google->allows,
				google_can_edit: $this->google->can_edit,
				google_cleanup: GoogleToolsComposition::cleanup_name(),
				broker_names: array(
					'connections' => OwnedData::OPTION_CONNECTIONS_BROKER,
					'cache'       => OwnedData::OPTION_ANALYTICS_BROKER_CACHE,
					'sitemap'     => OwnedData::OPTION_SITEMAP_GOOGLE,
				)
			);

			if ( ! $this->in_site() ) {
				throw new LogicException( 'The connection composition is unavailable.' );
			}
		} catch ( Throwable ) {
			// No message of the failure is kept: it may carry a value of the environment.
			throw new LogicException( 'The connection composition is unavailable.' );
		} finally {
			$this->building = false;
		}

		$this->services = $services;

		return $services;
	}

	/**
	 * Whether the facade was built already; it only looks at the kept object and resolves nothing.
	 */
	public function is_built(): bool {
		return null !== $this->services;
	}

	/**
	 * Whether the gate is bound and WordPress is on its site now.
	 */
	public function in_site(): bool {
		return $this->gate->is_bound() && $this->gate->in_site();
	}

	/**
	 * Refuses a gate that is not bound or whose site is not the current one.
	 *
	 * @param Gate $gate The gate to check.
	 *
	 * @throws LogicException When the gate is not usable here.
	 */
	private static function require_site( Gate $gate ): void {
		if ( ! $gate->is_bound() || ! $gate->in_site() ) {
			throw new LogicException( 'The connection composition is unavailable.' );
		}
	}
}
