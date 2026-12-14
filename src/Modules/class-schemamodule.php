<?php
/**
 * The schema module: JSON-LD structured data output.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Modules;

use MagneroSEO\Contracts\Module;
use MagneroSEO\Infrastructure\WordPress\SchemaHeadOutput;
use MagneroSEO\Infrastructure\WordPress\Schema\Advanced\EntryShortcode;

/**
 * Adapter of the schema output (one JSON-LD script in the head) to the module registry. It does not depend on the
 * metadata or the social module: the URL and the privacy decision it relies on live in the shared resolution, a base
 * service. Constructing it does nothing; the registry calls register() once, only when the module is on.
 *
 * The shortcode of the advanced schema entries (EntryShortcode) belongs to the module: it is registered only while the module is on, so with the schema
 * switch off nothing of the advanced schema is printed, in the head or in the content. The editor box and the template screen are admin services and are
 * hooked by the bootstrap whatever the switch says (an editor can prepare entries while the module is off; nothing is printed until it is on).
 */
final class SchemaModule implements Module {

	/**
	 * Creates the module.
	 *
	 * @param SchemaHeadOutput    $output    The schema output.
	 * @param EntryShortcode|null $shortcode The shortcode that prints a saved advanced schema entry; null for none.
	 */
	public function __construct(
		private readonly SchemaHeadOutput $output,
		private readonly ?EntryShortcode $shortcode = null,
	) {
	}

	/**
	 * The stable id of the module.
	 */
	public function id(): string {
		return 'schema';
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
	 * Hooks the schema output and the shortcode of the advanced entries, and nothing else.
	 */
	public function register(): void {
		$this->output->register();

		if ( null !== $this->shortcode ) {
			$this->shortcode->register();
		}
	}
}
