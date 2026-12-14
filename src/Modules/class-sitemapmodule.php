<?php
/**
 * The sitemap module: the post sitemaps over HTTP and their robots.txt line.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Modules;

use MagneroSEO\Contracts\Module;
use MagneroSEO\Infrastructure\WordPress\Sitemap\HttpOutput;
use MagneroSEO\Infrastructure\WordPress\Sitemap\ObjectCachePlans;

/**
 * Adapter of the sitemap output (the index and the child files of the post types, the /sitemap.xml alias and the
 * robots.txt line) to the module registry. It depends on no other module: the privacy decision and the ownership of the
 * front end live in shared base services. It is off unless a stored value says true, and while it is off nothing of the
 * sitemap is hooked. Constructing it does nothing; the registry calls register() once, only when the module is on.
 *
 * The optional second collaborator is the keeper of the windows of the sitemap sources (ObjectCachePlans, the WordPress object
 * cache): only while this module is on its meta actions are hooked, which is what moves its generation when a stored choice that
 * WordPress does not announce changes. Without it (null) nothing is hooked besides the sitemap output. Its hooks are added in
 * the same register() call as the output's, so a module that is off hooks none of them.
 *
 * The one thing that is not decided here is the HTML sitemap, the shortcode "magneroseo_sitemap" that Bootstrap wires with its own
 * HtmlOutput: its tag is reserved at boot even while this module is off, as an inert entry of the shortcode table (no hook,
 * no source, no query), so that a page does not show the literal shortcode text to a visitor. While the module is off the
 * shortcode answers an empty text. Nothing of the XML sitemap changes: its hooks, its ownership and its answers are those above.
 */
final class SitemapModule implements Module {

	/**
	 * Creates the module.
	 *
	 * @param HttpOutput            $output The sitemap output.
	 * @param ObjectCachePlans|null $plans  The keeper of the windows of the sources whose meta actions are hooked with the output, null for none.
	 */
	public function __construct(
		private readonly HttpOutput $output,
		private readonly ?ObjectCachePlans $plans = null,
	) {
	}

	/**
	 * The stable id of the module.
	 */
	public function id(): string {
		return 'sitemap';
	}

	/**
	 * The module needs no other module.
	 *
	 * @return string[]
	 */
	public function dependencies(): array {
		return array();
	}

	/**
	 * Hooks the sitemap output and, when there is one, the meta actions of the keeper of its windows. Nothing else.
	 */
	public function register(): void {
		$this->output->register();
		$this->plans?->register();
	}
}
