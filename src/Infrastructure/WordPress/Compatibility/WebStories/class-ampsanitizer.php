<?php
/**
 * The head sanitizer of the official AMP plugin's pipeline for stories.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Compatibility\WebStories;

use AMP_Base_Sanitizer;

/**
 * Runs the shared head editor on the document of a story that the official AMP plugin sanitizes (the Web Stories plugin hands the story to it when a sufficient AMP version is active).
 *
 * This class extends the global base sanitizer of the AMP plugin, so it can only be loaded once that class can be resolved. It is never named at boot and never loaded by anything but the bridge, which
 * asks class_exists() of the parent (the AMP plugin's autoloader may resolve it) first, inside the AMP plugin's own "amp_content_sanitizers" filter, when the Web Stories plugin has just listed its own AMP
 * story sanitizer for this very response. Without the AMP plugin, when the story is not given to it, or when the parent cannot be resolved, this file is not read.
 *
 * The snapshot arrives in the arguments of the sanitizer; the work is the editor's (HeadEditor::run()), the same code as the other path, which never throws into the AMP plugin's pipeline.
 */
final class AmpSanitizer extends AMP_Base_Sanitizer {

	/**
	 * Edits the head of the document.
	 */
	public function sanitize(): void {
		HeadEditor::run( $this->dom, $this->args );
	}
}
