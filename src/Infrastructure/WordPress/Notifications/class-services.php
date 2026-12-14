<?php
/**
 * Builds the notification services of a site.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Notifications;

use Closure;
use DateTimeImmutable;
use MagneroSEO\Domain\Connections\CredentialVault;
use MagneroSEO\Domain\Connections\KeyMaterial;
use MagneroSEO\Domain\Connections\ServiceCredential;
use MagneroSEO\Domain\Notifications\FactsSource;
use MagneroSEO\Domain\Notifications\History;
use MagneroSEO\Domain\Notifications\Limits;
use MagneroSEO\Domain\Notifications\Outbox;
use MagneroSEO\Domain\Notifications\Settings;
use MagneroSEO\Domain\Notifications\Shape;
use MagneroSEO\Infrastructure\Http\GuardedTransport;
use MagneroSEO\Infrastructure\Http\Transport;
use MagneroSEO\Infrastructure\Http\WordPressTransport;
use MagneroSEO\Infrastructure\Queue\CronScheduler;
use MagneroSEO\Infrastructure\Queue\Scheduler;
use MagneroSEO\Infrastructure\WordPress\Connections\CompositionScope;
use MagneroSEO\Infrastructure\WordPress\Connections\Context;
use MagneroSEO\Infrastructure\WordPress\Connections\KeySource;
use MagneroSEO\Infrastructure\WordPress\Connections\OptionDocuments;
use MagneroSEO\Infrastructure\WordPress\OptionRowFrame;

/**
 * The one place that puts the notification services together, so the bootstrap names the four stored rows (the registered option names), the cron hook, the permission closures and the source of the facts and gets the
 * services back. No owned row is read or written and nothing is sent here: every object is only built. What is read is the configured identity (the current site and the configured home address) when no scope is given, and
 * only under a site frame pinned before that read: the four stored rows are then bound to that very frame, so a graph made on one site and first used on another answers "cannot say" instead of mixing the two. A failed,
 * unknown or drifted identity read gives permanently closed row stores, never stores that bind later. The transport is the guarded WordPress one (held to the one Slack webhook rule of SlackPolicy, whatever transport is given); the mailer
 * is the WordPress one unless a test gives another; the key material comes from the server unless a test gives one. No storage name or hook name is written in this class: they are all arguments. This guards the four owned rows
 * only and the cron scheduler (which gets its own copy of the same frame and asks the cron nothing in another site: a check before and after each cron call, not a rollback), not the facts source, the mailer, the permission closures or any other callback.
 *
 * - management: every change and every read of the module, for administrators (the closure the bootstrap gives: the connections permission);
 * - worker: the run of the schedule (the cron callback) and of "send now";
 * - schedule: the scheduler of the next run;
 * - lifecycle: what a change of the settings does to the deliveries that wait.
 *
 * What the composition has to do (it is not done here): list the four rows (settings autoloaded, the others not) and the cron hook in the register of owned data, hook Worker::tick() to the cron hook while the module is
 * on, register the module under the id "notifications" with the switch that enabled() reads, and name the tools of NotificationsSpec in the MCP catalog with the handler that takes the management.
 */
final class Services {

	/**
	 * Creates the holder.
	 *
	 * @param Management $management The changes and the reads.
	 * @param Worker     $worker     The run that sends.
	 * @param Scheduler  $schedule   The scheduler of the run.
	 * @param Lifecycle  $lifecycle  What a change does to the deliveries that wait.
	 */
	public function __construct(
		public readonly Management $management,
		public readonly Worker $worker,
		public readonly Scheduler $schedule,
		public readonly Lifecycle $lifecycle,
	) {
	}

	/**
	 * The store of the settings: what the bootstrap reads once, from one autoloaded row, to give the module registry its choice. Nothing else of the module is built for it.
	 *
	 * @param string              $option The registered name of the settings row.
	 * @param OptionRowFrame|null $frame  The site frame the row is bound to (copied, never shared); the lazy binding of the first use when none is given.
	 * @return Store<Settings>
	 */
	public static function settings_store( string $option, ?OptionRowFrame $frame = null ): Store {
		return new Store(
			new OptionDocuments( $option, true, Limits::SETTINGS_BYTES, $frame ),
			static fn (): Settings => Settings::defaults(),
			static fn ( array $document ): ?Settings => Settings::from_stored( $document ),
			static fn ( array $document ): string => Shape::version_state( $document, Settings::VERSION )
		);
	}

	/**
	 * Whether the module switch is on, from the options cache (the row is autoloaded). A row that cannot be read, is damaged or is of a newer version is off: the module is on only for a document that says exactly so.
	 *
	 * @param string $option The registered name of the settings row.
	 */
	public static function enabled( string $option ): bool {
		$doc = self::settings_store( $option )->read( false )['doc'];

		return null !== $doc && true === $doc->enabled();
	}

	/**
	 * The services of the running site.
	 *
	 * @param Names            $names      The registered names of the rows and the cron hook.
	 * @param Closure          $can_manage Returns whether the current person may manage the notifications (the connections permission).
	 * @param FactsSource      $facts      The facts of the topics (stored data only).
	 * @param Closure|null     $allows     Takes a user ID and a Permission constant and returns whether that person holds it (the role policy); only administrators when none is given.
	 * @param Transport|null   $transport  The transport that really sends; the WordPress one when none is given (held to the Slack rule either way).
	 * @param Mailer|null      $mailer     The mail system; wp_mail() when none is given.
	 * @param KeyMaterial|null $key        The key material of the server; read from the server when none is given.
	 * @param string|null      $scope      The installation scope the key store is bound to; the blog ID and the configured origin when none is given (collected under the pinned frame; a given scope never skips the frame, the rows stay bound to the site this was called on).
	 * @param Closure|null     $offset     Takes the Unix time and returns the seconds the site's time is ahead of UTC then; the time zone of the site when none is given.
	 * @param Closure|null     $site_name  Returns the name of the site; the blog name when none is given.
	 *
	 * @phpstan-param Closure(): bool $can_manage
	 * @phpstan-param (Closure(int, string): bool)|null $allows
	 * @phpstan-param (Closure(int): int)|null $offset
	 * @phpstan-param (Closure(): string)|null $site_name
	 */
	public static function for_site( Names $names, Closure $can_manage, FactsSource $facts, ?Closure $allows = null, ?Transport $transport = null, ?Mailer $mailer = null, ?KeyMaterial $key = null, ?string $scope = null, ?Closure $offset = null, ?Closure $site_name = null ): self {
		$pinned    = OptionRowFrame::pinned();
		$context   = Context::for_request( '' );
		$source    = new KeySource();
		$captured  = CompositionScope::capture( $pinned, $scope );
		$frame     = $captured->frame;
		$scope     = $captured->scope;
		$allows    = $allows ?? static fn ( int $user ): bool => user_can( $user, 'manage_options' );
		$offset    = $offset ?? static fn ( int $at ): int => (int) wp_timezone()->getOffset( new DateTimeImmutable( '@' . $at ) );
		$site_name = $site_name ?? static fn (): string => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$settings  = self::settings_store( $names->settings, $frame );
		$outbox    = new Store(
			new OptionDocuments( $names->outbox, false, Limits::OUTBOX_BYTES, $frame ),
			static fn (): Outbox => Outbox::defaults(),
			static fn ( array $document ): ?Outbox => Outbox::from_stored( $document ),
			static fn ( array $document ): string => Shape::version_state( $document, Outbox::VERSION )
		);
		$history   = new Store(
			new OptionDocuments( $names->history, false, Limits::HISTORY_BYTES, $frame ),
			static fn (): History => History::defaults(),
			static fn ( array $document ): ?History => History::from_stored( $document ),
			static fn ( array $document ): string => Shape::version_state( $document, History::VERSION )
		);
		$vault     = new CredentialVault( new OptionDocuments( $names->key, false, OptionDocuments::SECRET_MAX_BYTES, $frame ), $key ?? $source->material( $scope ), ServiceCredential::SLACK_WEBHOOK, $names->key, $scope );
		$keys      = new KeyStore( $vault, $settings, $context );
		$schedule  = new CronScheduler( $names->cron, $frame );
		$intake    = new Intake( $settings, $outbox, $facts, $context, $offset );
		$slack     = new SlackSender( new GuardedTransport( $transport ?? new WordPressTransport(), SlackPolicy::policy() ) );
		$worker    = new Worker( $settings, $outbox, $history, $keys, $intake, $facts, $mailer ?? new WpMailer(), $slack, $schedule, $context, $allows, $offset, $site_name );
		$lifecycle = new Lifecycle( $outbox, $context );

		return new self(
			new Management( $settings, $outbox, $history, $keys, $intake, $worker, $lifecycle, $facts, $schedule, $context, $can_manage, $site_name, $offset ),
			$worker,
			$schedule,
			$lifecycle
		);
	}
}
