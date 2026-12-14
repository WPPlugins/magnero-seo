<?php
/**
 * Puts the deliveries that are due into the outbox.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Notifications;

use Closure;
use MagneroSEO\Domain\Notifications\FactsSource;
use MagneroSEO\Domain\Notifications\Outbox;
use MagneroSEO\Domain\Notifications\Planner;
use MagneroSEO\Domain\Notifications\Settings;
use MagneroSEO\Infrastructure\WordPress\Connections\Context;

/**
 * The only writer of new deliveries. It reads the settings (fresh, from the row itself), the facts of the topics (stored data only: no request is made, nothing is run) and the time, asks the Planner what is due, and
 * puts it into the outbox in ONE compare-and-swap (Outbox::planned(): a delivery whose key is already there is not added again, a period that was planned is not planned again, nothing that has not finished is ever
 * dropped to make room). Planning sends nothing and calls no other server. A run that finds nothing due changes nothing; one that finds the room gone says "full" and leaves the rest for a later run.
 *
 * It does nothing while the module is off and plans nothing for a target that is not ready (a channel that is off, a webhook that is not stored, a recipient that was not confirmed).
 */
final class Intake {

	/**
	 * Creates the intake.
	 *
	 * @param Store       $settings The store of the settings.
	 * @param Store       $outbox   The store of the outbox.
	 * @param FactsSource $facts    The facts of the topics.
	 * @param Context     $context  The time, the site and the random source.
	 * @param Closure     $offset   Takes the Unix time and returns the seconds the site's time is ahead of UTC then.
	 *
	 * @phpstan-param Store<Settings> $settings
	 * @phpstan-param Store<Outbox> $outbox
	 * @phpstan-param Closure(int): int $offset
	 */
	public function __construct(
		private readonly Store $settings,
		private readonly Store $outbox,
		private readonly FactsSource $facts,
		private readonly Context $context,
		private readonly Closure $offset,
	) {
	}

	/**
	 * Plans what is due (the summaries of a period and the alerts that the facts ask for).
	 *
	 * @param int $now The time.
	 * @return array{status: string, added: int, existing: int, refused: string} The status is "planned", "unchanged", "disabled", "blocked", "conflict" or "failed".
	 */
	public function plan( int $now ): array {
		$read     = $this->settings->read( true );
		$settings = $read['doc'];

		if ( null === $settings ) {
			return self::answer( 'blocked' );
		}

		if ( ! $settings->enabled() ) {
			return self::answer( 'disabled' );
		}

		if ( array() === $settings->targets() ) {
			return self::answer( 'unchanged' );
		}

		$facts  = $this->facts->read( $now );
		$offset = (int) ( $this->offset )( $now );
		$site   = $this->context->site();
		$report = self::answer( 'unchanged' );
		$done   = $this->outbox->update(
			static function ( Outbox $outbox ) use ( $settings, $facts, $now, $offset, $site, &$report ): ?Outbox {
				$plan   = $outbox->planned( Planner::candidates( $settings, $outbox, $facts, $now, $offset, $site ), $now );
				$report = array(
					'status'   => 'planned',
					'added'    => $plan['added'],
					'existing' => $plan['existing'],
					'refused'  => $plan['refused'],
				);

				return $plan['outbox'] === $outbox ? null : $plan['outbox'];
			}
		);

		return self::settled( $done['status'], $report );
	}

	/**
	 * Plans one-off summaries for the targets that are ready, due at a time, for a person. With $dry nothing is written: the answer says how many would be planned.
	 *
	 * @param Settings    $settings The settings the caller judged the request against.
	 * @param string|null $channel  A channel to limit it to, null for every target.
	 * @param int         $due      The time they are due.
	 * @param int         $actor    The person whose rights the deliveries run under.
	 * @param bool        $dry      Whether to only count.
	 * @return array{status: string, added: int, existing: int, refused: string}
	 */
	public function plan_manual( Settings $settings, ?string $channel, int $due, int $actor, bool $dry ): array {
		$items = Planner::manual( $settings, $channel, $due, $actor, $this->context->random( 4 ), $this->context->site() );

		if ( array() === $items ) {
			return self::answer( 'unchanged' );
		}

		if ( $dry ) {
			return array(
				'status'   => 'planned',
				'added'    => count( $items ),
				'existing' => 0,
				'refused'  => '',
			);
		}

		$now    = $this->context->now();
		$report = self::answer( 'unchanged' );
		$done   = $this->outbox->update(
			static function ( Outbox $outbox ) use ( $items, $now, &$report ): ?Outbox {
				$plan   = $outbox->planned( $items, $now );
				$report = array(
					'status'   => 'planned',
					'added'    => $plan['added'],
					'existing' => $plan['existing'],
					'refused'  => $plan['refused'],
				);

				return $plan['outbox'] === $outbox ? null : $plan['outbox'];
			}
		);

		return self::settled( $done['status'], $report );
	}

	/**
	 * The report of a write that ended with this outcome.
	 *
	 * @param string               $status The outcome of Store::update().
	 * @param array<string, mixed> $report What the change reported.
	 * @return array{status: string, added: int, existing: int, refused: string}
	 *
	 * @phpstan-param array{status: string, added: int, existing: int, refused: string} $report
	 */
	private static function settled( string $status, array $report ): array {
		if ( Store::APPLIED === $status ) {
			return $report;
		}

		if ( Store::UNCHANGED === $status ) {
			return array_replace( $report, array( 'status' => 'unchanged' ) );
		}

		return self::answer( Store::BLOCKED === $status ? 'blocked' : ( Store::CONFLICT === $status ? 'conflict' : 'failed' ) );
	}

	/**
	 * A report of nothing.
	 *
	 * @param string $status The status word.
	 * @return array{status: string, added: int, existing: int, refused: string}
	 */
	private static function answer( string $status ): array {
		return array(
			'status'   => $status,
			'added'    => 0,
			'existing' => 0,
			'refused'  => '',
		);
	}
}
