<?php
/**
 * The AI module: suggestions for titles, descriptions, FAQ, how-to steps and image texts, written only after two consents.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Modules;

use MagneroSEO\Contracts\Module;

/**
 * The AI module (id "ai"): registered only while its own switch is on (off by default; the bootstrap hands the registry the stored switch, which MagneroSEO\Infrastructure\WordPress\AI\Services::enabled() reads from one
 * autoloaded row, off unless exactly true). The family has no front end output, no hook of its own and no background job: a suggestion is made when a person asks for it (the screen, a tool or a command), after the
 * consent of that person to the exact payload and its cost, and it is written only after a second consent to the exact suggestion. So register() hooks nothing; what the switch decides is whether the services answer at
 * all (every call checks the module, the model, the key, the budget and the consent again at the moment it is made), and it is the module the dashboard shows, switches and counts.
 *
 * Nothing is built here: the services sit behind a handle of the composition that builds them on first use, so a request on which the module is off never builds them. Switching the module on sends nothing: a call
 * needs a model, a stored key, a post type, a budget with room and the consent of a person to the exact payload.
 */
final class AiModule implements Module {

	/**
	 * The stable id of the module.
	 */
	public function id(): string {
		return 'ai';
	}

	/**
	 * The module needs no other module: it reads the stored objects it is asked about, whatever module made them.
	 *
	 * @return string[]
	 */
	public function dependencies(): array {
		return array();
	}

	/**
	 * Hooks nothing (see the class comment).
	 */
	public function register(): void {
	}
}
