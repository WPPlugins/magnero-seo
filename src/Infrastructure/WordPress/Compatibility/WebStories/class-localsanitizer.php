<?php
/**
 * The head sanitizer of the Web Stories plugin's own AMP pipeline.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Compatibility\WebStories;

use Google\Web_Stories_Dependencies\AMP_Base_Sanitizer;

/**
 * Runs the shared head editor on the document of a story that the Web Stories plugin sanitizes itself (its output buffer, without the official AMP plugin).
 *
 * This class extends the base sanitizer that the Web Stories plugin bundles under its own dependency namespace, so it can only be loaded once that class can be resolved. It is never named at boot and never
 * loaded by anything but the bridge, which asks class_exists() of the parent (the plugin's own autoloader may resolve it) first, inside the plugin's own "web_stories_amp_sanitizers" filter, when the plugin
 * has just listed its own story sanitizer for this very response. Without the plugin, for a request that is not a story, or when the parent cannot be resolved, this file is not read.
 *
 * The snapshot arrives in the arguments of the sanitizer; the work is the editor's (HeadEditor::run()), which never throws into the plugin's pipeline.
 */
final class LocalSanitizer extends AMP_Base_Sanitizer {

	/**
	 * Edits the head of the document.
	 */
	public function sanitize(): void {
		HeadEditor::run( $this->dom, $this->args );
	}
}
