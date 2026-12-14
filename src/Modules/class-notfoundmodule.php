<?php
/**
 * The 404 monitor module: counts the paths that visitors asked for and that do not exist, and cleans the log up.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Modules;

use MagneroSEO\Contracts\Module;
use MagneroSEO\Infrastructure\WordPress\NotFound\Cleanup;
use MagneroSEO\Infrastructure\WordPress\NotFound\HttpRecorder;
use MagneroSEO\Infrastructure\WordPress\NotFound\Schedule;

/**
 * The 404 monitor module (id "notfound"): registers only while its switch is on (the bootstrap hands the registry the stored switch; off unless
 * exactly true). register() hooks exactly three callbacks: the recorder (template_redirect 99), the cleanup (Schedule::HOOK) and the schedule repair
 * (init 20). While the module is off nothing is hooked, and the settings store has cleared the cleanup event.
 */
final class NotFoundModule implements Module {

	/**
	 * Creates the module.
	 *
	 * @param HttpRecorder $recorder The front end recorder.
	 * @param Cleanup      $cleanup  The cleanup the cron event runs.
	 * @param Schedule     $schedule The schedule of the cleanup.
	 */
	public function __construct(
		private readonly HttpRecorder $recorder,
		private readonly Cleanup $cleanup,
		private readonly Schedule $schedule,
	) {
	}

	/**
	 * The stable id of the module.
	 */
	public function id(): string {
		return 'notfound';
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
	 * Hooks the recorder, the cleanup and the repair of the schedule. Nothing else.
	 */
	public function register(): void {
		$this->recorder->register();

		add_action( Schedule::HOOK, array( $this->cleanup, 'scheduled' ) );
		add_action( 'init', array( $this->schedule, 'ensure' ), 20 );
	}
}
