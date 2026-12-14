<?php
/**
 * Front end adapter of the 404 monitor: counts the path of a request that WordPress answers with a 404.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\NotFound;

use Closure;
use MagneroSEO\Domain\NotFound\Policy;
use MagneroSEO\Infrastructure\WordPress\PluginInspector;
use Throwable;
use WP_Query;

/**
 * Counts the canonical path of a front end request that WordPress answered with a 404 (template_redirect at priority 99, after the redirect output
 * and the canonical redirect of core). NotFoundModule hooks it only while the monitor is on; the constructor reads and hooks nothing.
 *
 * The method serve() does nothing unless the request is a plain front end page view and is_404(). The method run() takes Policy::observe() and the store. Only the path is
 * stored: no IP address, cookie, referrer or user agent (the user agent is judged and dropped). No other full SEO plugin may own the front end. Any
 * failure is swallowed and nothing is logged.
 */
final class HttpRecorder {

	/**
	 * The priority of the template_redirect callback.
	 */
	public const PRIORITY = 99;

	/**
	 * Creates the recorder. Nothing is read, hooked or called here.
	 *
	 * @param PluginInspector $inspector Detector of other SEO plugins.
	 * @param SettingsStore   $settings  The monitor settings.
	 * @param Store           $store     The 404 store.
	 * @param Closure|null    $clock     Gives the current UTC time as an exact "Y-m-d H:i:s" text; null for gmdate().
	 */
	public function __construct(
		private readonly PluginInspector $inspector,
		private readonly SettingsStore $settings,
		private readonly Store $store,
		private readonly ?Closure $clock = null,
	) {
	}

	/**
	 * Hooks the callback. Hooking it again changes nothing.
	 */
	public function register(): void {
		add_action( 'template_redirect', array( $this, 'serve' ), self::PRIORITY );
	}

	/**
	 * Counts the request when it is a 404 of a plain front end page view, or does nothing at all.
	 */
	public function serve(): void {
		if ( ! isset( $_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI'] ) || ! self::is_front_request() || ! is_404() ) {
			return;
		}

		$method = sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) );
		$uri    = esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) );
		$agent  = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : null;

		$this->run( $method, $uri, home_url( '/' ), rest_get_url_prefix(), $agent, fn (): bool => $this->inspector->owns_frontend() );
	}

	/**
	 * Judges the request and counts its path: the whole of serve() after the facts are collected. Public so that a verification can give the
	 * facts itself.
	 *
	 * @param mixed   $method      The request method as received, any type.
	 * @param mixed   $uri         The request target as received, any type.
	 * @param string  $home_url    The absolute home URL with its path.
	 * @param string  $rest_prefix The REST prefix of the site, "" for none.
	 * @param mixed   $user_agent  The user agent as received, any type; judged and dropped.
	 * @param Closure $owns        Gives true when no other full SEO plugin owns the front end; called only when the decision gets that far.
	 * @return array{recorded: bool, reason: string}
	 */
	public function run( mixed $method, mixed $uri, string $home_url, string $rest_prefix, mixed $user_agent, Closure $owns ): array {
		try {
			$settings = $this->settings->get();

			if ( ! $settings->enabled() ) {
				return self::answer( false, 'off' );
			}

			$observation = Policy::observe( $method, $uri, $home_url, $rest_prefix, $user_agent, $settings );

			if ( ! $observation->record ) {
				return self::answer( false, $observation->reason );
			}

			if ( true !== $owns() ) {
				return self::answer( false, 'other_plugin' );
			}

			$now = null === $this->clock ? gmdate( 'Y-m-d H:i:s' ) : ( $this->clock )();
			$put = $this->store->record( $observation->hash, $observation->path, $now, $settings->max_rows() );

			// A new path that found the admission turnstile taken is not recorded (the request does not wait): "busy" is not a count.
			$counted = Store::OK === $put['status'] && Store::ACTION_BUSY !== $put['action'];

			return self::answer( $counted, Store::OK === $put['status'] ? (string) $put['action'] : (string) $put['status'] );
		} catch ( Throwable ) {
			return self::answer( false, 'failed' );
		}
	}

	/**
	 * The answer of run().
	 *
	 * @param bool   $recorded Whether the path was counted.
	 * @param string $reason   The reason word, or what the store did when the path was counted.
	 * @return array{recorded: bool, reason: string}
	 */
	private static function answer( bool $recorded, string $reason ): array {
		return array(
			'recorded' => $recorded,
			'reason'   => $reason,
		);
	}

	/**
	 * Whether the request is a plain front end page view: not an admin, ajax, cron, REST, XML-RPC or WP-CLI request, and not a feed, a
	 * trackback, a preview or a customizer preview.
	 */
	private static function is_front_request(): bool {
		global $wp_query;

		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ! $wp_query instanceof WP_Query ) {
			return false;
		}

		foreach ( array( 'REST_REQUEST', 'XMLRPC_REQUEST', 'WP_CLI' ) as $constant ) {
			if ( defined( $constant ) && constant( $constant ) ) {
				return false;
			}
		}

		return ! ( is_feed() || is_trackback() || is_preview() || is_customize_preview() );
	}
}
