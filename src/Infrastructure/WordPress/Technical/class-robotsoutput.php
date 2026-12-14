<?php
/**
 * The advanced robots directives, merged into the one robots tag of the page.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Technical;

use MagneroSEO\Domain\Robots;
use MagneroSEO\Domain\Technical\Directives;
use MagneroSEO\Infrastructure\WordPress\HeadOutput;

/**
 * Adds the typed advanced robots directives (see Directives) to the directive map that WordPress passes through its "wp_robots" filter, so there is still ONE robots tag, the one
 * core prints. It prints nothing, removes no filter of any other code and adds no second tag or header.
 *
 * What is added is the object's own choice over the site's (Directives::over()): the site choice is a setting of the module, the object's is the "robots_*" fields of the SEO document
 * of the post or term that the head already resolved for this page (Resolution::$meta: empty for content that is not public, so the choices of a draft, a private post or a
 * password protected post are never read). The merge is the restrictive union of Robots::merge_directives(): nosnippet wins over the limits, the smaller number and the more
 * restrictive image preview and the earlier moment win, "false" never removes a restriction another source set, and every directive this class does not know passes through
 * untouched. The filter runs after the one of the head (priority 110 against 100) and answers the array unchanged unless Magnero SEO owns the head of this request (the same
 * answer the head asks), the module is on and something is chosen.
 *
 * This is not a promise about any search engine: a directive that a crawler can not read (a page it may not fetch) is not seen, and Google does not use noarchive.
 */
final class RobotsOutput {

	/**
	 * The priority of the filter: after the metadata half of the head output (100), before nothing of ours.
	 */
	public const PRIORITY = 110;

	/**
	 * Creates the output.
	 *
	 * @param SettingsStore $store The settings of the module.
	 * @param HeadOutput    $head  The shared head output, which owns the resolution of the page.
	 */
	public function __construct(
		private readonly SettingsStore $store,
		private readonly HeadOutput $head,
	) {
	}

	/**
	 * Hooks the filter.
	 */
	public function register(): void {
		add_filter( 'wp_robots', array( $this, 'robots' ), self::PRIORITY );
	}

	/**
	 * Merges the advanced directives into the wp_robots map.
	 *
	 * @param mixed $robots Directive map passed through the wp_robots filter.
	 */
	public function robots( mixed $robots ): mixed {
		if ( ! is_array( $robots ) || ! $this->head->should_run() ) {
			return $robots;
		}

		$settings = $this->store->settings();

		if ( null === $settings || ! $settings->enabled() ) {
			return $robots;
		}

		$resolution = $this->head->resolution();
		$object     = null === $resolution ? Directives::none() : Directives::from_meta( $resolution->meta );
		$chosen     = $object->over( $settings->robots() );

		return $chosen->is_empty() ? $robots : Robots::merge_directives( $robots, $chosen );
	}
}
