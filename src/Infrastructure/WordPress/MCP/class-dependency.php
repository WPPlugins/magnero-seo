<?php
/**
 * Whether the official MCP Adapter plugin and the Abilities API are there.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\MCP;

use ArgumentCountError;
use Closure;
use ValueError;

/**
 * The plugin never bundles the MCP Adapter and never writes an MCP protocol server of its own: it registers abilities with the Abilities API of
 * WordPress and one server with the canonical "MCP Adapter" plugin (WordPress.org, version 0.7.0 or newer). This class only looks, once, at what is
 * installed and says exactly what is missing, so the screen can tell an administrator the real reason and the steps; nothing is registered, loaded or
 * downloaded here. The facts can be given as a closure so the check can be tested without the adapter.
 */
final class Dependency {

	/**
	 * The oldest adapter version this build was written for.
	 */
	public const MINIMUM = '0.7.0';

	/**
	 * The class that identifies the adapter, and the transport the one server uses.
	 */
	public const ADAPTER   = 'WP\MCP\Core\McpAdapter';
	public const TRANSPORT = 'WP\MCP\Transport\HttpTransport';

	/**
	 * The problem words.
	 */
	public const NO_ABILITIES = 'no_abilities_api';
	public const NO_ADAPTER   = 'adapter_missing';
	public const TOO_OLD      = 'adapter_too_old';
	public const NO_TRANSPORT = 'transport_missing';

	/**
	 * Creates the check.
	 *
	 * @param Closure|null $facts Gives array{abilities: bool, adapter: bool, transport: bool, version: string}; looked up when null.
	 */
	public function __construct( private readonly ?Closure $facts = null ) {
	}

	/**
	 * What is installed.
	 *
	 * @return array{abilities: bool, adapter: bool, transport: bool, version: string, minimum: string, ready: bool, problem: string}
	 */
	public function status(): array {
		$facts   = null === $this->facts ? self::look() : ( $this->facts )();
		$problem = match ( true ) {
			! $facts['abilities'] => self::NO_ABILITIES,
			! $facts['adapter'] => self::NO_ADAPTER,
			version_compare( $facts['version'], self::MINIMUM, '<' ) => self::TOO_OLD,
			! $facts['transport'] => self::NO_TRANSPORT,
			default => '',
		};

		return array(
			'abilities' => $facts['abilities'],
			'adapter'   => $facts['adapter'],
			'transport' => $facts['transport'],
			'version'   => $facts['version'],
			'minimum'   => self::MINIMUM,
			'ready'     => '' === $problem,
			'problem'   => $problem,
		);
	}

	/**
	 * Whether the abilities and the server can be registered.
	 */
	public function ready(): bool {
		return $this->status()['ready'];
	}

	/**
	 * The sentence of a problem word for the screen, in the language of the moment (literal gettext at call time, nothing is cached). A problem word that is not one of the four gives an empty text and asks no translation.
	 *
	 * @param string $problem One of the problem words, or an empty text.
	 */
	public static function describe( string $problem ): string {
		return match ( $problem ) {
			self::NO_ABILITIES => __( 'This WordPress has no Abilities API. It is part of WordPress 6.9 and newer; update WordPress.', 'magnero-seo' ),
			self::NO_ADAPTER => __( 'The MCP Adapter plugin is not active. Install and activate it (steps below); Magnero SEO does not bundle it.', 'magnero-seo' ),
			self::TOO_OLD => self::with_minimum(
				/* translators: %s: the oldest version of the MCP Adapter plugin that Magnero SEO supports */
				__( 'The MCP Adapter plugin is older than %s. Update it from the Plugins screen.', 'magnero-seo' ),
				'The MCP Adapter plugin is older than ' . self::MINIMUM . '. Update it from the Plugins screen.'
			),
			self::NO_TRANSPORT => __( 'The MCP Adapter plugin is active but its HTTP transport is not available. Reinstall the plugin.', 'magnero-seo' ),
			default => '',
		};
	}

	/**
	 * What an administrator does to install the adapter, in the language of the moment (literal gettext at call time, nothing is cached).
	 *
	 * @return list<string>
	 */
	public static function steps(): array {
		return array(
			__( 'WordPress 6.9 or newer (the Abilities API is part of WordPress itself).', 'magnero-seo' ),
			self::with_minimum(
				/* translators: %s: the oldest version of the MCP Adapter plugin that Magnero SEO supports */
				__( 'Plugins, Add New: search for "MCP Adapter" (published on WordPress.org), install it and activate it. Version %s or newer.', 'magnero-seo' ),
				'Plugins, Add New: search for "MCP Adapter" (published on WordPress.org), install it and activate it. Version ' . self::MINIMUM . ' or newer.'
			),
			__( 'Come back to this screen to check the dependency. The adapter registers the endpoint during a REST request while the server is switched on; this admin page cannot verify registration or a client connection.', 'magnero-seo' ),
			__( 'Create an application password for the account that will connect (Users, Profile, Application Passwords). WordPress normally offers application passwords over HTTPS, with a local-environment exception. Magnero SEO still requires HTTPS for HTTP requests in every environment.', 'magnero-seo' ),
		);
	}

	/**
	 * A translated format filled with the typed MINIMUM. A translation whose format cannot take that one text (a stray percent sign, a missing or numbered argument that does not exist) gives the English sentence instead; no version is guessed from any rendered text.
	 *
	 * @param string $format  The translated format with one placeholder.
	 * @param string $english The English sentence built from MINIMUM.
	 */
	private static function with_minimum( string $format, string $english ): string {
		try {
			return sprintf( $format, self::MINIMUM );
		} catch ( ArgumentCountError | ValueError ) {
			return $english;
		}
	}

	/**
	 * Looks at the installation.
	 *
	 * @return array{abilities: bool, adapter: bool, transport: bool, version: string}
	 */
	private static function look(): array {
		$adapter = class_exists( self::ADAPTER );
		$version = '';

		if ( defined( 'WP_MCP_VERSION' ) ) {
			$version = (string) constant( 'WP_MCP_VERSION' );
		} elseif ( $adapter && defined( self::ADAPTER . '::VERSION' ) ) {
			$version = (string) constant( self::ADAPTER . '::VERSION' );
		}

		return array(
			'abilities' => function_exists( 'wp_register_ability' ) && function_exists( 'wp_register_ability_category' ),
			'adapter'   => $adapter,
			'transport' => class_exists( self::TRANSPORT ),
			'version'   => $version,
		);
	}
}
