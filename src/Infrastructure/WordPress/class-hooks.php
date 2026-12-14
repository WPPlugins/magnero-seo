<?php
/**
 * Small hook helper.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress;

/**
 * Small hook helper.
 */
final class Hooks {

	/**
	 * Runs $callback on $hook, or immediately when that action has already fired and is not running
	 * right now. This keeps registration correct when the plugin is loaded after the hook (for example by
	 * a WP-CLI verification script) without a second code path in production.
	 *
	 * @param string   $hook     Action name.
	 * @param callable $callback Callback to run.
	 * @param int      $priority Priority used when the callback is added instead of run now.
	 */
	public static function on_action( string $hook, callable $callback, int $priority = 10 ): void {
		if ( did_action( $hook ) > 0 && ! doing_action( $hook ) ) {
			$callback();

			return;
		}

		add_action( $hook, $callback, $priority );
	}
}
