<?php
/**
 * Adds the authored virtual rules to the generated robots.txt.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Diagnostics;

use MagneroSEO\Domain\Diagnostics\RobotsComposer;
use MagneroSEO\Domain\Diagnostics\RulesDocument;
use MagneroSEO\Infrastructure\WordPress\Crawler\Store;

/**
 * The one "robots_txt" callback of the diagnostics. It adds the block of the authored rules (RobotsComposer) to the text WordPress and other code generated, and nothing else: it
 * never writes the file, an .htaccess or any option, never reads anything from the request and never makes a request. Hooked only while the module is registered, so while the module
 * is off no line of it is ever added, and WordPress's own lines and the lines of every other plugin are untouched either way (the safety lines of core, such as the admin path,
 * stay: this module has no way to remove or weaken them).
 *
 * The stored document is read through the options cache (one read per request, no database query of its own); a document that is damaged or was written by a newer version is
 * never used: the text goes out exactly as it came in. The priority puts the block after the usual default callbacks and before the Sitemap lines of the sitemap outputs (100), and
 * the composition itself places the block before the first Sitemap line of whatever text it is given, so the order does not depend on who else filters.
 *
 * A physical robots.txt file of the web server is served as it is and this callback is not reached then: the diagnosis says so.
 */
final class RobotsOutput {

	/**
	 * The priority of the callback.
	 */
	public const PRIORITY = 99;

	/**
	 * Creates the output.
	 *
	 * @param Store $rules The stored rules.
	 *
	 * @phpstan-param Store<RulesDocument> $rules
	 */
	public function __construct( private readonly Store $rules ) {
	}

	/**
	 * Hooks the callback. Hooking it again changes nothing.
	 */
	public function register(): void {
		add_filter( 'robots_txt', array( $this, 'robots_txt' ), self::PRIORITY, 2 );
	}

	/**
	 * The robots_txt filter: the text with the block of the authored rules, or exactly the incoming text.
	 *
	 * @param mixed $text        The robots.txt text computed so far.
	 * @param mixed $site_public Whether WordPress considers the site public.
	 */
	public function robots_txt( mixed $text, mixed $site_public = true ): mixed {
		if ( ! is_string( $text ) ) {
			return $text;
		}

		$document = $this->rules->read( false )['document'];

		if ( ! $document instanceof RulesDocument ) {
			return $text;
		}

		return RobotsComposer::compose( $text, $document->current(), (bool) $site_public );
	}
}
