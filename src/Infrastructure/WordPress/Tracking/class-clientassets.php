<?php
/**
 * The one script of the browser and the bootstrap it is given.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Tracking;

use MagneroSEO\Domain\Tracking\Limits;

/**
 * Registers and enqueues the one script of the family, assets/tracking/consent.js, from the plugin's own folder (no external address, no package, no build step), in the footer and deferred, with the bootstrap of the page
 * (ClientPlan) as the only data it is given: set as a global before the script, with the tag, ampersand and quote characters escaped so that nothing inside the data can end the script element. The script holds no business
 * fact and no secret; it asks no provider for anything until the consent source of the visitor's own browser says the category of that provider is allowed.
 *
 * The address carries the plugin version and the start of the SHA-256 of the file's own content, as the address of every asset of the product does. A file that is not a readable file is not registered, and neither is a
 * bootstrap that cannot be encoded or is larger than its bound: nothing is printed then, which is "no measurement", never a half measurement. The script has no translated text (it prints nothing a person reads) and no
 * dependency: it reads the consent source through the browser's own cookie jar and its documented events, so a site without that source simply never grants.
 */
final class ClientAssets {

	/**
	 * Handle of the script.
	 */
	public const SCRIPT = 'magnero-seo-tracking';

	/**
	 * The name of the global the bootstrap is set as.
	 */
	public const CONFIG_GLOBAL = 'magneroSeoTrackingConfig';

	/**
	 * The script below the plugin folder.
	 */
	private const SCRIPT_FILE = 'assets/tracking/consent.js';

	/**
	 * How many characters of the SHA-256 digest of the file are added to its version.
	 */
	private const DIGEST_LENGTH = 12;

	/**
	 * Creates the loader. Nothing is read or hooked here.
	 *
	 * @param string $plugin_file Path of the main plugin file, from which the address is made.
	 * @param string $version     Version that is added to the address, so that a new release is fetched again.
	 */
	public function __construct(
		private readonly string $plugin_file,
		private readonly string $version,
	) {
	}

	/**
	 * Registers the script with the bootstrap and enqueues it.
	 *
	 * @param array<string, mixed> $plan The bootstrap (ClientPlan::of()).
	 * @return bool Whether the script was enqueued; false (and nothing printed) for an unreadable file or a bootstrap that cannot be encoded within its bound.
	 */
	public function enqueue( array $plan ): bool {
		$json = wp_json_encode( $plan, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );

		if ( ! is_string( $json ) || strlen( $json ) > Limits::BOOTSTRAP_BYTES || ! $this->readable() ) {
			return false;
		}

		wp_register_script(
			self::SCRIPT,
			plugins_url( self::SCRIPT_FILE, $this->plugin_file ),
			array(),
			$this->version_of(),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);

		wp_add_inline_script( self::SCRIPT, 'window.' . self::CONFIG_GLOBAL . ' = ' . $json . ';', 'before' );
		wp_enqueue_script( self::SCRIPT );

		return true;
	}

	/**
	 * Whether the file of the script is a regular, readable file.
	 */
	private function readable(): bool {
		$path = dirname( $this->plugin_file ) . '/' . self::SCRIPT_FILE;

		return is_file( $path ) && is_readable( $path );
	}

	/**
	 * The version of the file: the plugin version and the start of the SHA-256 of the file's content. When the file cannot be hashed the plugin version alone is used.
	 */
	private function version_of(): string {
		$path   = dirname( $this->plugin_file ) . '/' . self::SCRIPT_FILE;
		$digest = is_file( $path ) && is_readable( $path ) ? hash_file( 'sha256', $path ) : false;

		return is_string( $digest ) ? $this->version . '-' . substr( $digest, 0, self::DIGEST_LENGTH ) : $this->version;
	}
}
