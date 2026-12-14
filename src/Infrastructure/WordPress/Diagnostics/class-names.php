<?php
/**
 * The storage names of the diagnostics.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Diagnostics;

use InvalidArgumentException;

/**
 * The exact option names the diagnostics use, given by the one place that owns the list of stored names (OwnedData, through the composition), so that an uninstall that deletes
 * data deletes exactly what is written and nothing in the diagnostics names a row itself. The constructor refuses a name that is not a plain product name or is used twice.
 *
 *  - config: the configuration (switches, rate, breadcrumb choices): authored, the only autoloaded row;
 *  - rules: the authored virtual robots.txt rules and their revisions: authored;
 *  - state: the working state of the live phase (run, lease, last run, history, import preview): derived;
 *  - results: the latest served robots.txt and sitemap observations and the findings per object: derived;
 *  - membership: the digests of the sitemap files that were scanned: a derived cache.
 *
 * The queue itself (its job document, its lock and its cron hook) is the shared one of the analysis, link and audit work; the diagnostics add no cron event and no queue storage.
 */
final class Names {

	/**
	 * Creates the names.
	 *
	 * @param string $config     Option of the configuration.
	 * @param string $rules      Option of the authored rules and their revisions.
	 * @param string $state      Option of the live state.
	 * @param string $results    Option of the observations.
	 * @param string $membership Option of the sitemap digests.
	 * @throws InvalidArgumentException When a name is not a plain product name or is used twice.
	 */
	public function __construct(
		public readonly string $config,
		public readonly string $rules,
		public readonly string $state,
		public readonly string $results,
		public readonly string $membership,
	) {
		$all = array( $config, $rules, $state, $results, $membership );

		foreach ( $all as $name ) {
			if ( 1 !== preg_match( '/^magneroseo_[a-z0-9_]{1,50}$/D', $name ) ) {
				throw new InvalidArgumentException( 'A storage name is not a plain product name.' );
			}
		}

		if ( count( $all ) !== count( array_unique( $all ) ) ) {
			throw new InvalidArgumentException( 'A storage name is used twice.' );
		}
	}
}
