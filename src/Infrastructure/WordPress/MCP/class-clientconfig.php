<?php
/**
 * Example client configurations with placeholders.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\MCP;

/**
 * The text an administrator copies into an MCP client. It holds the public address of the endpoint and placeholders only: no password, no token and no
 * encoded credential is ever written into it or into the page that shows it. Authentication is the WordPress application password of a user, sent as HTTP
 * Basic authentication by the client; the person makes it on the profile screen and puts it into the client, not into this plugin.
 */
final class ClientConfig {

	/**
	 * The placeholder of the encoded credential: the Base64 of "username:application password", made by the person.
	 */
	public const PLACEHOLDER = '<BASE64 OF USERNAME:APPLICATION-PASSWORD>';

	/**
	 * A project file of an MCP client that connects over HTTP.
	 *
	 * @param string $endpoint The address of the endpoint.
	 */
	public static function json( string $endpoint ): string {
		$text = wp_json_encode(
			array(
				'mcpServers' => array(
					'magnero-seo' => array(
						'type'    => 'http',
						'url'     => $endpoint,
						'headers' => array( 'Authorization' => 'Basic ' . self::PLACEHOLDER ),
					),
				),
			),
			JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
		);

		return is_string( $text ) ? $text : '';
	}

	/**
	 * The command line of a client that adds a server from the terminal.
	 *
	 * @param string $endpoint The address of the endpoint.
	 */
	public static function command( string $endpoint ): string {
		return 'claude mcp add --transport http magnero-seo ' . escapeshellarg( $endpoint ) . ' --header ' . escapeshellarg( 'Authorization: Basic ' . self::PLACEHOLDER );
	}
}
