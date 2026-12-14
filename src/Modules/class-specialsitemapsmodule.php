<?php
/**
 * The special sitemaps module: the news sitemap, the video sitemap and the podcast feed.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Modules;

use MagneroSEO\Contracts\Module;
use MagneroSEO\Domain\SpecialSitemaps\Names;
use MagneroSEO\Infrastructure\Lazy;
use MagneroSEO\Infrastructure\WordPress\SpecialSitemaps\Services;

/**
 * The special sitemaps module (id "special-sitemaps"): registered only while at least one of its three outputs is switched on (every output is off by
 * default; the bootstrap hands the registry the stored switch, which is the configuration's "any family on", false unless the stored configuration is
 * readable and says so). register() hooks exactly one thing and builds nothing before it: the files themselves, the one template_redirect callback that
 * answers the addresses of the news sitemap, the video sitemap, their indexes and the podcast feed, and does nothing for any other request. While the module
 * is off nothing is hooked, no file is served and no query is made; it adds no cron event, no rewrite rule and no option of its own, and switching an output
 * on or off flushes nothing and schedules nothing.
 *
 * Deliberately NOT in the module: the settings screen and the editor box of the post screen. The settings screen carries the switches of the three outputs, so
 * it has to be reachable while the module is off; and an editor may prepare the data of a post (the news choice, the videos, the episode fields) while an
 * output is still off, so the box has to be there while the module is off too. Both are admin-only base services that the bootstrap registers on every admin
 * request, once each (SpecialSitemapsPanel::register() and SpecialSitemapsEditor::register(), both guarded against a second registration), like the other settings
 * screens and the SEO box; nothing of them runs on the front end. The services sit behind a handle that builds them on first use, so a request on which the
 * module is off and that is not an admin request never builds them.
 */
final class SpecialSitemapsModule implements Module {

	/**
	 * Creates the module.
	 *
	 * @param Lazy $services The handle of the services.
	 *
	 * @phpstan-param Lazy<Services> $services
	 */
	public function __construct( private readonly Lazy $services ) {
	}

	/**
	 * The stable id of the module.
	 */
	public function id(): string {
		return Names::MODULE;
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
	 * Hooks the files. Nothing else.
	 */
	public function register(): void {
		$services = $this->services->get();

		if ( ! $services instanceof Services ) {
			return;
		}

		$services->output->register();
	}
}
