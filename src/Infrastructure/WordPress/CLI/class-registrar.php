<?php
/**
 * The registration of the commands with WP-CLI.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\CLI;

use Closure;
use MagneroSEO\Domain\Portability\Provider;
use MagneroSEO\Domain\Settings;
use MagneroSEO\Domain\Sitemap\Source;
use MagneroSEO\Domain\MCP\AnalysisSpec;
use MagneroSEO\Infrastructure\WordPress\Access\Gate;
use MagneroSEO\Infrastructure\WordPress\Analysis\AnalysisFactory;
use MagneroSEO\Infrastructure\WordPress\Analysis\Gates as AnalysisGates;
use MagneroSEO\Infrastructure\WordPress\PluginInspector;
use MagneroSEO\Infrastructure\WordPress\Portability\Services;
use MagneroSEO\Infrastructure\WordPress\Sitemap\ObjectCachePlans;

/**
 * Registers "wp magnero-seo" and the commands below it, and only in a genuine WP-CLI run.
 *
 * NOTHING HAPPENS OUTSIDE THE COMMAND LINE. available() answers with the rule of the channel the MCP transport uses (the WP_CLI constant, the command line interface of PHP, no
 * HTTP request method) and the presence of the class of WP-CLI; hook() and register() do nothing and return false when it is not so. A web request, an MCP call and a cron run
 * therefore add no callback, build no command object, resolve no service and run no code of this folder. The caller (the central boot) is asked to test available() before it
 * builds the dependencies, so that not even those are made outside the command line.
 *
 * The dependencies are typed constructor arguments and closures, resolved by the command that needs them, the first time it needs them, never at registration:
 *
 *  - Gate                             the permission rule (the sitemap commands).
 *  - Closure(): Settings              the settings of the site now.
 *  - Closure(): array                 what became of every module (Modules\Registry::status()).
 *  - PluginInspector                  whether another SEO plugin owns the front end.
 *  - Closure(Settings): iterable      the sitemap sources for the settings (the very ones the sitemap output builds; objects only).
 *  - ObjectCachePlans|null            the keeper of the sitemap plans (null: the sitemap rebuild says "no_plan_keeper").
 *  - Closure(): ?AnalysisFactory      the analysis factory (null: the analysis commands say "analysis_unavailable").
 *  - Analysis\Gates                   who may read the analysis reports.
 *  - Closure(): ?Services             the Portability facade, whose register() the central boot has called (null: "portability_unavailable").
 *
 * Every command is registered one by one, with its synopsis (the typed list of its arguments, so that WP-CLI validates the closed words and reports a missing value), its
 * description and its examples, all written here; nothing is read from a comment, and a command's flags are the ones its method reads and no others.
 *
 * Registration is not proof that WP-CLI accepts it: that is a runtime fact, checked only when the commands are run (see the report of the task).
 */
final class Registrar {

	/**
	 * The name of the root command.
	 */
	public const ROOT = 'magnero-seo';

	/**
	 * Whether register() ran.
	 *
	 * @var bool
	 */
	private bool $registered = false;

	/**
	 * Creates the registrar.
	 *
	 * @param Console               $console        The host.
	 * @param Gate                  $gate           The permission rule.
	 * @param Closure               $settings       Gives the settings of the site now.
	 * @param Closure               $modules        Gives what became of every module.
	 * @param PluginInspector       $inspector      Tells whether another SEO plugin owns the front end.
	 * @param Closure               $sources        Gives the sitemap sources for settings.
	 * @param ObjectCachePlans|null $plans          The keeper of the sitemap plans, null while it is not wired.
	 * @param Closure               $analysis       Gives the analysis factory, or null while it is not wired.
	 * @param AnalysisGates         $analysis_gates Who may read the analysis reports.
	 * @param Closure               $portability    Gives the Portability facade, or null while it is not wired.
	 * @param Closure|null          $user           Gives the ID of the acting user; the current user of WordPress when null (the one WP-CLI set from --user).
	 * @param Stdin|null            $stdin          The reader of the standard input; the real one when null.
	 *
	 * @phpstan-param Closure(): Settings $settings
	 * @phpstan-param Closure(): array<string, array{enabled: bool, active: bool, reason: string, dependencies: string[]}> $modules
	 * @phpstan-param Closure(Settings): iterable<Source> $sources
	 * @phpstan-param Closure(): ?AnalysisFactory $analysis
	 * @phpstan-param Closure(): ?Services $portability
	 * @phpstan-param (Closure(): int)|null $user
	 */
	public function __construct(
		private readonly Console $console,
		private readonly Gate $gate,
		private readonly Closure $settings,
		private readonly Closure $modules,
		private readonly PluginInspector $inspector,
		private readonly Closure $sources,
		private readonly ?ObjectCachePlans $plans,
		private readonly Closure $analysis,
		private readonly AnalysisGates $analysis_gates,
		private readonly Closure $portability,
		private readonly ?Closure $user = null,
		private readonly ?Stdin $stdin = null,
	) {
	}

	/**
	 * Whether this is a genuine WP-CLI run, with the class of WP-CLI loaded. The one question the central boot asks before it builds anything for the commands.
	 *
	 * @param Console|null $console The host; WP-CLI when null.
	 */
	public static function available( ?Console $console = null ): bool {
		return ( $console ?? new WpCliConsole() )->available();
	}

	/**
	 * Makes the registrar for WP-CLI with the dependencies of the site.
	 *
	 * @param Gate                  $gate           The permission rule.
	 * @param Closure               $settings       Gives the settings of the site now.
	 * @param Closure               $modules        Gives what became of every module.
	 * @param PluginInspector       $inspector      Tells whether another SEO plugin owns the front end.
	 * @param Closure               $sources        Gives the sitemap sources for settings.
	 * @param ObjectCachePlans|null $plans          The keeper of the sitemap plans, null while it is not wired.
	 * @param Closure               $analysis       Gives the analysis factory, or null while it is not wired.
	 * @param AnalysisGates         $analysis_gates Who may read the analysis reports.
	 * @param Closure               $portability    Gives the Portability facade, or null while it is not wired.
	 *
	 * @phpstan-param Closure(): Settings $settings
	 * @phpstan-param Closure(): array<string, array{enabled: bool, active: bool, reason: string, dependencies: string[]}> $modules
	 * @phpstan-param Closure(Settings): iterable<Source> $sources
	 * @phpstan-param Closure(): ?AnalysisFactory $analysis
	 * @phpstan-param Closure(): ?Services $portability
	 */
	public static function for_site( Gate $gate, Closure $settings, Closure $modules, PluginInspector $inspector, Closure $sources, ?ObjectCachePlans $plans, Closure $analysis, AnalysisGates $analysis_gates, Closure $portability ): self {
		return new self( new WpCliConsole(), $gate, $settings, $modules, $inspector, $sources, $plans, $analysis, $analysis_gates, $portability );
	}

	/**
	 * Hooks the registration to the WP-CLI action that announces the commands (or registers at once when that action has already run). Nothing is hooked outside the command line.
	 *
	 * @return bool Whether the registration was hooked or done.
	 */
	public function hook(): bool {
		if ( ! $this->console->available() ) {
			return false;
		}

		add_action( 'cli_init', array( $this, 'on_cli_init' ) );

		if ( did_action( 'cli_init' ) > 0 ) {
			return $this->register();
		}

		return true;
	}

	/**
	 * The callback of the WP-CLI action that announces the commands: it registers them (an action has no use for the answer of register()).
	 */
	public function on_cli_init(): void {
		$this->register();
	}

	/**
	 * Registers the root, the groups and every command. It does it once, and does nothing outside the command line.
	 *
	 * @return bool Whether every registration was accepted.
	 */
	public function register(): bool {
		if ( $this->registered ) {
			return true;
		}

		if ( ! $this->console->available() ) {
			return false;
		}

		$this->registered = true;

		$runner = new Runner(
			$this->console,
			new Presenter(
				$this->console,
				static fn (): array => array(
					'blog_id'   => get_current_blog_id(),
					'multisite' => is_multisite(),
				)
			),
			$this->user ?? static fn (): int => get_current_user_id()
		);

		$gateway = new PortabilityGateway( $this->portability, $this->stdin ?? new Stdin() );

		$sitemap   = new SitemapCommand( $runner, $this->gate, $this->settings, $this->modules, $this->inspector, $this->sources, $this->plans );
		$analysis  = new AnalysisCommand( $runner, $this->analysis, $this->analysis_gates );
		$import    = new ImportCommand( $runner, $gateway );
		$export    = new ExportCommand( $runner, $gateway );
		$redirects = new RedirectsCommand( $runner, $gateway );
		$root      = new RootCommand( $runner );
		$ok        = true;

		foreach ( self::groups() as $name => $short ) {
			$ok = $this->console->add_command(
				$name,
				new Group(),
				array(
					'shortdesc' => $short,
					'longdesc'  => $short . "\n\nEvery command takes --format=json|table|csv (json is the default and prints exactly one document), needs --user=<id|login|email> (nobody is denied), and ends with an exit code that tells its status; see \"wp " . self::ROOT . ' contract".',
				)
			) && $ok;
		}

		foreach ( $this->commands( $sitemap, $analysis, $import, $export, $redirects, $root ) as $command ) {
			$ok = $this->console->add_command(
				$command['name'],
				$command['callable'],
				array(
					'shortdesc' => $command['short'],
					'longdesc'  => self::longdesc( $command['about'], $command['synopsis'], $command['examples'] ),
					'synopsis'  => $command['synopsis'],
				)
			) && $ok;
		}

		return $ok;
	}

	/**
	 * The groups, parents first, with their descriptions.
	 *
	 * @return array<string, string>
	 */
	private static function groups(): array {
		return array(
			self::ROOT                => 'Magnero SEO: sitemap, analysis, import, export and redirect commands.',
			self::ROOT . ' sitemap'   => 'Shows what the sitemaps serve and invalidates the plans kept for them.',
			self::ROOT . ' analysis'  => 'Starts, steps, resumes and cancels the site-wide analysis jobs of the queue.',
			self::ROOT . ' import'    => 'Previews, confirms, resumes, rolls back and releases imports from other SEO plugins, CSV files and settings files.',
			self::ROOT . ' export'    => 'Makes the settings file and the CSV file.',
			self::ROOT . ' redirects' => 'Previews the import of redirect rules, handles their CSV file and exports them.',
		);
	}

	/**
	 * The commands: the name, what runs, the descriptions, the typed arguments and the examples.
	 *
	 * @param SitemapCommand   $sitemap   The sitemap commands.
	 * @param AnalysisCommand  $analysis  The analysis commands.
	 * @param ImportCommand    $import    The import commands.
	 * @param ExportCommand    $export    The export commands.
	 * @param RedirectsCommand $redirects The redirect commands.
	 * @param RootCommand      $root      The root command.
	 * @return list<array{name: string, callable: array{0: object, 1: string}, short: string, about: string, synopsis: list<array<string, mixed>>, examples: array<string, string>}>
	 */
	private function commands( SitemapCommand $sitemap, AnalysisCommand $analysis, ImportCommand $import, ExportCommand $export, RedirectsCommand $redirects, RootCommand $root ): array {
		$operation = self::positional( 'operation', 'The identifier of the operation (32 lowercase hexadecimal characters), as a preview or a status gave it.' );
		$job       = 'The identifier of the job (16 lowercase hexadecimal characters).';
		$provider  = self::assoc( 'provider', 'The source plugin.', false, Provider::ALL );
		$mode      = self::assoc( 'mode', 'What happens to a value the site already has: keep it (default) or overwrite it.', true, Provider::MODES, Provider::KEEP );
		$input     = self::assoc( 'input', 'Where the file is read from. Only the standard input, "-", is accepted (never a path or an address).', false, array( '-' ) );
		$prefix    = self::ROOT . ' ';

		$rebuild_examples = array(
			'Check first' => 'wp ' . $prefix . 'sitemap rebuild --dry-run --user=admin',
			'Invalidate'  => 'wp ' . $prefix . 'sitemap rebuild --user=admin',
		);

		$preview_synopsis = array(
			$provider,
			self::assoc( 'scope', 'What to preview.', false, array( Provider::SCOPE_POSTS, Provider::SCOPE_TERMS, Provider::SCOPE_SETTINGS ) ),
			$mode,
			self::assoc( 'targets', 'The documents to import, separated by commas, from seo, focus and schema (default seo,focus).', true ),
			self::flag( 'accept-semantic', 'Accept values whose meaning only converts approximately.' ),
			self::assoc( 'taxonomy', 'The taxonomy of the terms (for --scope=terms).', true ),
			self::assoc( 'after', 'The object ID the part continues after (default 0).', true ),
		);

		$step_synopsis = array(
			$operation,
			self::assoc( 'digest', 'The digest of the finished operation (32 lowercase hexadecimal characters), as "import status" showed it.', false ),
			self::assoc( 'revision', 'The revision of the finished operation, as "import status" showed it.', false ),
			self::flag( 'acknowledge-unresolved', 'Acknowledge that the entries of that operation that were not written, or were refused when it was planned, stay unresolved and are not revisited.' ),
		);

		$step_examples = array(
			'Preview the next part'            => 'wp ' . $prefix . 'import step 0123456789abcdef0123456789abcdef --digest=0123456789abcdef0123456789abcdef --revision=2 --user=admin',
			'Continue past unresolved entries' => 'wp ' . $prefix . 'import step 0123456789abcdef0123456789abcdef --digest=0123456789abcdef0123456789abcdef --revision=2 --acknowledge-unresolved --user=admin',
		);

		$csv_preview_synopsis = array(
			self::assoc( 'upload', 'The identifier of the upload (32 lowercase hexadecimal characters).', false ),
			self::assoc( 'offset', 'The row the part starts at (default 0).', true ),
			$mode,
		);

		$confirm_synopsis = array(
			$operation,
			self::assoc( 'digest', 'The digest of the preview (32 lowercase hexadecimal characters).', false ),
			self::assoc( 'revision', 'The revision of the preview.', false ),
		);

		$settings_examples = array(
			'Save the first file' => 'wp ' . $prefix . 'export settings --raw --user=admin > settings.json',
			'The next file'       => 'wp ' . $prefix . 'export settings --raw --continue-after=90 --user=admin > settings-2.json',
		);

		$csv_export_synopsis = array(
			self::assoc( 'type', 'post or term.', false, array( 'post', 'term' ) ),
			self::assoc( 'taxonomy', 'The taxonomy of the terms (for --type=term).', true ),
			self::assoc( 'after', 'The object ID the file continues after (default 0).', true ),
			self::assoc( 'limit', 'The most rows, 1 to 1000 (default 100).', true ),
		);

		return array(
			$this->command( $root, $prefix . 'contract', 'contract', 'Prints the formats, the keys of the JSON document and the exit codes.', 'Prints what a script can rely on. It asks no service and needs no acting user.', array(), array( 'Print the exit codes as a table' => 'wp ' . $prefix . 'contract --format=table' ) ),
			$this->command( $sitemap, $prefix . 'sitemap status', 'status', 'Shows what the sitemaps serve and what is kept.', 'Reads the module, the settings, the public state of the site, the families of sources and whether a plan keeper and a persistent object cache exist. It writes, queues and flushes nothing, and states no count of generated sitemaps because none is generated.', array(), array( 'Show the state of the sitemaps' => 'wp ' . $prefix . 'sitemap status --user=admin' ) ),
			$this->command( $sitemap, $prefix . 'sitemap rebuild', 'rebuild', 'Invalidates the kept sitemap plans.', 'The sitemaps are built per request. This moves the generation of the plan keeper so that every kept plan is built again by its next request. With no persistent object cache nothing is kept and nothing changes. No file is written.', array( self::flag( 'dry-run', 'Say what would be done and touch nothing.' ) ), $rebuild_examples ),
			$this->command( $analysis, $prefix . 'analysis start', 'start', 'Queues a site-wide analysis job.', 'Queues one job of the type unless one of that type is already active. Work it off with "analysis step".', array( self::assoc( 'type', 'The job type.', false, AnalysisSpec::JOB_TYPES ) ), array( 'Start the content analysis' => 'wp ' . $prefix . 'analysis start --type=content-analysis --user=admin' ) ),
			$this->command( $analysis, $prefix . 'analysis status', 'status', 'Shows the queue, or one job.', 'A read: it queues, runs and flushes nothing.', array( self::assoc( 'job', $job, true ) ), array( 'Show the queue' => 'wp ' . $prefix . 'analysis status --user=admin --format=table' ) ),
			$this->command( $analysis, $prefix . 'analysis step', 'step', 'Runs one bounded batch of the oldest runnable job.', 'One batch per call, under the lock and the budget of the queue. Exit code 10 means the job has more to do: call again. The checkpoint is stored after every batch, so another call continues from it and never repeats a batch.', array(), array( 'Work one batch' => 'wp ' . $prefix . 'analysis step --user=admin' ) ),
			$this->command( $analysis, $prefix . 'analysis resume', 'resume', 'Continues a failed job from its stored checkpoint.', 'Only a failed job, within the retry limit of the queue.', array( self::assoc( 'job', $job, false ) ), array( 'Resume a failed job' => 'wp ' . $prefix . 'analysis resume --job=0123456789abcdef --user=admin' ) ),
			$this->command( $analysis, $prefix . 'analysis cancel', 'cancel', 'Cancels a job.', 'A queued job is cancelled at once; a running one stops after the batch in flight (exit code 10 until it has).', array( self::assoc( 'job', $job, false ) ), array( 'Cancel a job' => 'wp ' . $prefix . 'analysis cancel --job=0123456789abcdef --user=admin' ) ),
			$this->command( $import, $prefix . 'import providers', 'providers', 'Lists the source plugins the site has data from.', 'A read.', array(), array( 'List the sources' => 'wp ' . $prefix . 'import providers --user=admin --format=table' ) ),
			$this->command( $import, $prefix . 'import mapping', 'mapping', 'Shows what each stored value of a source becomes.', 'A read: the documented mapping, including what is not imported.', array( $provider ), array( 'Show the Yoast mapping' => 'wp ' . $prefix . 'import mapping --provider=yoast --user=admin --format=table' ) ),
			$this->command( $import, $prefix . 'import preview', 'preview', 'Stores a preview of one part of a source. Nothing is imported.', 'Stores a durable, authorised preview (an identifier, a digest and a revision, and the field-loss report of its items). It never writes to the site: "import confirm" writes exactly the preview whose digest and revision it is given. A large scope is previewed in parts: this command is the explicit first part (--after chooses the place); once a part is confirmed and finished, "import step" asks the server for the next one from it, and nothing is typed again.', $preview_synopsis, array( 'Preview the SEO fields of the posts' => 'wp ' . $prefix . 'import preview --provider=yoast --scope=posts --user=admin' ) ),
			$this->command( $import, $prefix . 'import step', 'step', 'Stores a preview of the next part of a job, made from the finished operation before it.', 'Asks the server for the next part of a source import, a redirect import or a CSV file. What to import, the mode and the place to continue from are what the finished operation recorded: none of them is taken from the command line, so no part can be skipped or asked with other settings. The operation must have been confirmed and finished (a preview, a running, cancelled, rolled back or released one is refused); give its digest and its revision exactly as "import status" showed them. A part with entries that were not written, or that were looked at and refused when it was planned, is refused (exit code 4, reason unresolved_rows) until --acknowledge-unresolved is given; the next part does not go back to those entries. A stretch with nothing to write is stored as a scan-only preview: "import confirm" records it (it writes nothing) so that the job can go on. Each call that gets as far as the planner stores one more preview, so calling it again is not idempotent; each part has its own preview, digest and revision and is confirmed on its own.', $step_synopsis, $step_examples ),
			$this->command( $import, $prefix . 'import csv-upload', 'csv-upload', 'Keeps the rows of a CSV file, read from the standard input, for a preview.', 'Nothing is written to the site. At most 512 KiB and 1000 rows; a bigger file is refused whole, never cut.', array( $input, self::assoc( 'name', 'A plain name for the file (letters, digits, dots, hyphens, underscores, spaces; default stdin.csv).', true ) ), array( 'Upload a file' => 'wp ' . $prefix . 'import csv-upload --input=- --user=admin < seo.csv' ) ),
			$this->command( $import, $prefix . 'import csv-status', 'csv-status', 'Shows what upload waits.', 'A read; it shows no value of a row.', array(), array( 'Show the waiting upload' => 'wp ' . $prefix . 'import csv-status --user=admin' ) ),
			$this->command( $import, $prefix . 'import csv-preview', 'csv-preview', 'Stores a preview of a part of the waiting CSV file.', 'Nothing is written to the site. This command is the explicit first part (--offset chooses the row); once a part is confirmed and finished, "import step" asks the server for the next one from it.', $csv_preview_synopsis, array( 'Preview the first rows' => 'wp ' . $prefix . 'import csv-preview --upload=0123456789abcdef0123456789abcdef --user=admin' ) ),
			$this->command( $import, $prefix . 'import csv-discard', 'csv-discard', 'Drops the waiting CSV upload.', 'Only an upload that is yours (or any, for an administrator).', array( self::assoc( 'upload', 'The identifier of the upload (32 lowercase hexadecimal characters).', false ) ), array( 'Drop the upload' => 'wp ' . $prefix . 'import csv-discard --upload=0123456789abcdef0123456789abcdef --user=admin' ) ),
			$this->command( $import, $prefix . 'import settings-preview', 'settings-preview', 'Stores a preview of a settings file, read from the standard input.', 'Nothing is written to the site. At most 512 KiB; the file is checked by the same reader as the Data screen.', array( $input, $mode ), array( 'Preview a file' => 'wp ' . $prefix . 'import settings-preview --input=- --user=admin < settings.json' ) ),
			$this->command( $import, $prefix . 'import status', 'status', 'Shows one operation, or the operations you may manage.', 'A read. With an identifier it shows the operation as you may see it (counts, items, the cursor, what you may do next).', array( self::positional( 'operation', 'The identifier of the operation; leave it out to list them.', true ) ), array( 'List the operations' => 'wp ' . $prefix . 'import status --user=admin --format=table' ) ),
			$this->command( $import, $prefix . 'import history', 'history', 'Shows the short history of finished operations.', 'A read.', array(), array( 'Show the history' => 'wp ' . $prefix . 'import history --user=admin --format=table' ) ),
			$this->command( $import, $prefix . 'import confirm', 'confirm', 'Writes exactly one stored preview.', 'The digest and the revision of the preview you saw must be given; a preview that changed is refused. The exit code tells the result: 0 finished clean, 10 stopped and can be resumed, 11 finished with objects that were not written, conflict, are uncertain or failed.', $confirm_synopsis, array( 'Apply a preview' => 'wp ' . $prefix . 'import confirm 0123456789abcdef0123456789abcdef --digest=0123456789abcdef0123456789abcdef --revision=1 --user=admin' ) ),
			$this->command( $import, $prefix . 'import resume', 'resume', 'Continues a run that stopped.', 'What was written is not written twice.', array( $operation ), array( 'Resume' => 'wp ' . $prefix . 'import resume 0123456789abcdef0123456789abcdef --user=admin' ) ),
			$this->command( $import, $prefix . 'import cancel', 'cancel', 'Stops an operation.', 'A preview is dropped; a run is stopped, and what it wrote can still be taken back.', array( $operation ), array( 'Cancel' => 'wp ' . $prefix . 'import cancel 0123456789abcdef0123456789abcdef --user=admin' ) ),
			$this->command( $import, $prefix . 'import rollback-preview', 'rollback-preview', 'Shows what a rollback would do now.', 'A read: nothing is changed, and no object you may not edit is named.', array( $operation ), array( 'Look before rolling back' => 'wp ' . $prefix . 'import rollback-preview 0123456789abcdef0123456789abcdef --user=admin' ) ),
			$this->command( $import, $prefix . 'import rollback', 'rollback', 'Takes back what an operation wrote, field by field.', 'Destructive: it fails with exit code 1 unless --yes is given, and it never asks. A field changed since is left as it is (exit code 11).', array( $operation, self::flag( 'yes', 'Confirm the rollback.' ) ), array( 'Roll back' => 'wp ' . $prefix . 'import rollback 0123456789abcdef0123456789abcdef --yes --user=admin' ) ),
			$this->command( $import, $prefix . 'import release', 'release', 'Gives up the rollback of an operation on purpose.', 'Destructive: it fails with exit code 1 unless --yes is given, and it never asks. Afterwards the operation can no longer be rolled back.', array( $operation, self::flag( 'yes', 'Confirm giving up the rollback.' ) ), array( 'Release' => 'wp ' . $prefix . 'import release 0123456789abcdef0123456789abcdef --yes --user=admin' ) ),
			$this->command( $export, $prefix . 'export settings', 'settings', 'Makes the settings file.', 'The first file holds the documents and the first redirect rules; "next" (continue_after) gives the cursor of the next file of redirect rules, which --continue-after takes. A read: nothing is changed.', array( self::assoc( 'continue-after', 'The rule ID the next file continues after.', true ) ), $settings_examples, true ),
			$this->command( $export, $prefix . 'export csv', 'csv', 'Makes a CSV file of the SEO fields of posts or terms.', 'Cells that a spreadsheet could read as a formula are escaped reversibly by the shared codec. "next" (after) is the cursor of the next file, which --after takes. A read: nothing is changed.', $csv_export_synopsis, array( 'Save posts as CSV' => 'wp ' . $prefix . 'export csv --type=post --raw --user=admin > posts.csv' ), true ),
			$this->command( $redirects, $prefix . 'redirects preview-import', 'preview_import', 'Stores a preview of the redirect rules of a source plugin.', 'Each rule is converted by the same validator as the editor. What cannot be carried (a pattern, a status, a match type, a conflict, the order) is in the field-loss report or skipped, never turned into a label-only alias. Nothing is written: confirm the preview with "import confirm", follow it with "import status".', array( $provider, self::assoc( 'after', 'The rule ID the part continues after (default 0).', true ) ), array( 'Preview the Rank Math redirects' => 'wp ' . $prefix . 'redirects preview-import --provider=rankmath --user=admin' ) ),
			$this->command( $redirects, $prefix . 'redirects preview-file', 'preview_file', 'Stores a preview of the rules of a redirects-only settings file, read from the standard input.', 'The file is the one "redirects export" makes. A file with other sections is refused (use "import settings-preview"). Nothing is written.', array( $input, $mode ), array( 'Preview the rules' => 'wp ' . $prefix . 'redirects preview-file --input=- --user=admin < redirects.json' ) ),
			$this->command( $redirects, $prefix . 'redirects export', 'export', 'Makes the settings file of the redirect rules alone.', 'In parts: "next" (after) is the cursor of the next file, which --after takes. A read: nothing is changed.', array( self::assoc( 'after', 'The rule ID the file continues after (default 0).', true ) ), array( 'Save the rules' => 'wp ' . $prefix . 'redirects export --raw --user=admin > redirects.json' ), true ),
			$this->command( $redirects, $prefix . 'redirects csv-upload', 'csv-upload', 'Keeps a CSV file of redirect rules, read from the standard input, for a preview.', 'Nothing is written to the site and no rule is imported. At most 512 KiB and 1000 rows; a bigger file is refused whole, never cut. The right of the redirects is needed before the input is read.', array( $input, self::assoc( 'name', 'A plain name for the file (letters, digits, dots, hyphens, underscores, spaces; default stdin.csv).', true ) ), array( 'Upload a file' => 'wp ' . $prefix . 'redirects csv-upload --input=- --user=admin < rules.csv' ) ),
			$this->command( $redirects, $prefix . 'redirects csv-status', 'csv-status', 'Shows the waiting redirect rule file.', 'A read; it shows no rule and no cell of the file.', array(), array( 'Show the waiting file' => 'wp ' . $prefix . 'redirects csv-status --user=admin' ) ),
			$this->command( $redirects, $prefix . 'redirects csv-preview', 'csv-preview', 'Stores a preview of the first part of the waiting redirect rule file.', 'Nothing is written to the site. Confirm the preview with "import confirm" and follow it with "import status"; a file of more rules than one part holds continues with "import step" (digest and revision of the finished part, server-chosen rows).', array( self::assoc( 'upload', 'The identifier of the upload (32 lowercase hexadecimal characters).', false ) ), array( 'Preview the file' => 'wp ' . $prefix . 'redirects csv-preview --upload=0123456789abcdef0123456789abcdef --user=admin' ) ),
			$this->command( $redirects, $prefix . 'redirects csv-discard', 'csv-discard', 'Drops one waiting redirect rule file.', 'Destructive for the upload only (no rule is touched): it fails with exit code 1 unless --yes is given, and it never asks.', array( self::assoc( 'upload', 'The identifier of the upload (32 lowercase hexadecimal characters).', false ), self::flag( 'yes', 'Confirm dropping the upload.' ) ), array( 'Drop the file' => 'wp ' . $prefix . 'redirects csv-discard --upload=0123456789abcdef0123456789abcdef --yes --user=admin' ) ),
			$this->command( $redirects, $prefix . 'redirects csv-export', 'csv-export', 'Makes a CSV file of the redirect rules.', 'In parts: "next" (after) is the cursor of the next file, which --after takes. A read: nothing is changed.', array( self::assoc( 'after', 'The rule ID the file continues after (default 0).', true ), self::assoc( 'limit', 'The most rules in the file, 1 to 100 (default 100).', true ) ), array( 'Save the rules' => 'wp ' . $prefix . 'redirects csv-export --raw --user=admin > rules.csv' ), true ),
		);
	}

	/**
	 * One command.
	 *
	 * @param object                     $target   The command object.
	 * @param string                     $name     The full name.
	 * @param string                     $method   The method that runs it.
	 * @param string                     $short    The one line description.
	 * @param string                     $about    The description.
	 * @param list<array<string, mixed>> $synopsis The typed arguments of the command; --format (and --raw for an export) are added.
	 * @param array<string, string>      $examples The examples, by comment.
	 * @param bool                       $exports  Whether the command can print a file alone (--raw).
	 * @return array{name: string, callable: array{0: object, 1: string}, short: string, about: string, synopsis: list<array<string, mixed>>, examples: array<string, string>}
	 */
	private function command( object $target, string $name, string $method, string $short, string $about, array $synopsis, array $examples, bool $exports = false ): array {
		$synopsis[] = self::assoc( 'format', 'The format of the answer: one JSON document, a table, or CSV.', true, array( 'json', 'table', 'csv' ), 'json' );

		if ( $exports ) {
			$synopsis[] = self::flag( 'raw', 'Print only the bytes of the file on the output stream (the status goes to the error stream).' );
		}

		return array(
			'name'     => $name,
			'callable' => array( $target, str_replace( '-', '_', $method ) ),
			'short'    => $short,
			'about'    => $about,
			'synopsis' => $synopsis,
			'examples' => $examples,
		);
	}

	/**
	 * An argument that takes a value.
	 *
	 * @param string             $name        The name, without the dashes.
	 * @param string             $description What it is.
	 * @param bool               $optional    Whether it may be left out.
	 * @param array<int, string> $options     The closed words, empty for none.
	 * @param string|null        $fallback    The word when it is left out.
	 * @return array<string, mixed>
	 *
	 * @phpstan-param list<string> $options
	 */
	private static function assoc( string $name, string $description, bool $optional = true, array $options = array(), ?string $fallback = null ): array {
		$item = array(
			'type'        => 'assoc',
			'name'        => $name,
			'description' => $description,
			'optional'    => $optional,
		);

		if ( array() !== $options ) {
			$item['options'] = $options;
		}

		if ( null !== $fallback ) {
			$item['default'] = $fallback;
		}

		return $item;
	}

	/**
	 * A flag.
	 *
	 * @param string $name        The name, without the dashes.
	 * @param string $description What it does.
	 * @return array<string, mixed>
	 */
	private static function flag( string $name, string $description ): array {
		return array(
			'type'        => 'flag',
			'name'        => $name,
			'description' => $description,
			'optional'    => true,
		);
	}

	/**
	 * A positional argument.
	 *
	 * @param string $name        The name.
	 * @param string $description What it is.
	 * @param bool   $optional    Whether it may be left out.
	 * @return array<string, mixed>
	 */
	private static function positional( string $name, string $description, bool $optional = false ): array {
		return array(
			'type'        => 'positional',
			'name'        => $name,
			'description' => $description,
			'optional'    => $optional,
		);
	}

	/**
	 * The long description WP-CLI shows with --help: the text, the options written from the typed arguments, and the examples.
	 *
	 * @param string                     $about    The description.
	 * @param list<array<string, mixed>> $synopsis The typed arguments.
	 * @param array<string, string>      $examples The examples, by comment.
	 */
	private static function longdesc( string $about, array $synopsis, array $examples ): string {
		$text = $about . "\n\n## OPTIONS\n";

		foreach ( $synopsis as $item ) {
			$name     = is_string( $item['name'] ?? null ) ? $item['name'] : '';
			$optional = true === ( $item['optional'] ?? false );
			$label    = match ( $item['type'] ?? '' ) {
				'positional' => $optional ? '[<' . $name . '>]' : '<' . $name . '>',
				'assoc' => $optional ? '[--' . $name . '=<' . $name . '>]' : '--' . $name . '=<' . $name . '>',
				default => '[--' . $name . ']',
			};

			$text .= "\n" . $label . "\n: " . ( is_string( $item['description'] ?? null ) ? $item['description'] : '' ) . "\n";

			$block = '';

			if ( is_string( $item['default'] ?? null ) ) {
				$block .= 'default: ' . $item['default'] . "\n";
			}

			if ( is_array( $item['options'] ?? null ) ) {
				$block .= "options:\n";

				foreach ( $item['options'] as $option ) {
					$block .= '  - ' . ( is_string( $option ) ? $option : '' ) . "\n";
				}
			}

			if ( '' !== $block ) {
				$text .= "---\n" . $block . "---\n";
			}
		}

		$text .= "\n## EXAMPLES\n";

		foreach ( $examples as $comment => $line ) {
			$text .= "\n    # " . $comment . "\n    " . $line . "\n";
		}

		return $text;
	}
}
