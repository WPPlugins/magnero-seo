<?php
/**
 * The address of the browser stylesheet of the sitemaps.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Sitemap;

/**
 * Names the static stylesheet that a browser applies to a sitemap, from the plugin URL API and the locale of the site.
 *
 * Two files ship with the plugin, assets/sitemap-en.xsl and assets/sitemap-tr.xsl, the same page in English and in Turkish; the
 * Turkish one is chosen for the language "tr" of the site locale and the English one for every other. The address is made by
 * plugins_url() from the main plugin file at the moment it is asked, so it follows wherever the plugin is installed and served from
 * (a different content directory, a Bedrock layout, a changed plugin URL) and no host, path or "/wp-content" is written here. The plugin version
 * is the query of the address, so a browser or a cache that kept an older file asks again after an update.
 *
 * The files are served by the web server as static files: it must send an XML type for them (application/xslt+xml, text/xsl or text/xml); a server that
 * does not, or a stylesheet that cannot be loaded, only means the browser shows the sitemap as plain XML, which it always is.
 */
final class StylesheetAddress {

	/**
	 * The English stylesheet, relative to the plugin directory.
	 */
	public const ENGLISH = 'assets/sitemap-en.xsl';

	/**
	 * The Turkish stylesheet, relative to the plugin directory.
	 */
	public const TURKISH = 'assets/sitemap-tr.xsl';

	/**
	 * Creates the address. Nothing is read here.
	 *
	 * @param string $plugin_file Path of the main plugin file, from which the address is made.
	 * @param string $version     The plugin version, the query of the address.
	 */
	public function __construct(
		private readonly string $plugin_file,
		private readonly string $version,
	) {
	}

	/**
	 * The file of a locale: the Turkish one for the language "tr", the English one for everything else.
	 *
	 * @param string $locale A locale such as tr_TR, en_US or tr.
	 */
	public static function file_for( string $locale ): string {
		$language = explode( '_', strtolower( $locale ), 2 )[0];

		return 'tr' === $language ? self::TURKISH : self::ENGLISH;
	}

	/**
	 * The absolute address of the stylesheet for the locale of the site now.
	 */
	public function href(): string {
		return plugins_url( self::file_for( determine_locale() ), $this->plugin_file ) . '?ver=' . rawurlencode( $this->version );
	}
}
