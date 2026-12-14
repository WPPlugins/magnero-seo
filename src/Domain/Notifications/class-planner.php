<?php
/**
 * Decides which deliveries are due.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Notifications;

/**
 * A pure function of the settings, the outbox (only its marks and its alert counts), the facts and the time. It plans two things and nothing else:
 *
 *  - a SUMMARY (daily or weekly): for a target whose last due moment is not before it was confirmed, one delivery for that period, planned once (the mark holds the period name). Only the LAST due moment is
 *    planned, however many were missed while the site was down;
 *  - an ALERT (event): for a target that receives events, one delivery per topic whose facts changed in a way worth saying (see alert_fingerprint()), planned once per fingerprint, not before the cooldown since the last
 *    alert of that topic to that recipient has passed and not above the daily cap. Facts that are STALE or UNKNOWN never alert: an old number says nothing about now and a number that was not measured says nothing at all.
 *
 * A one-off summary (manual()) is planned on request, for the targets that are ready, with a period of its own ("m:" and eight hexadecimal characters of a fresh nonce), so asking twice is two summaries and an
 * accidental repeat of one request (the same nonce) is one.
 *
 * Nothing here reads a clock or a setting by itself, calls WordPress or writes anything: planning is the first half of a change that the outbox applies by compare-and-swap.
 */
final class Planner {

	/**
	 * The codes of the sitemap topic that are warnings (the others only describe).
	 */
	private const SITEMAP_WARNINGS = array( 'site_hidden', 'robots_file' );

	/**
	 * The deliveries that are due now.
	 *
	 * @param Settings $settings The settings.
	 * @param Outbox   $outbox   The outbox (its marks and alert counts are read).
	 * @param Facts    $facts    The facts of the topics now.
	 * @param int      $now      The time.
	 * @param int      $offset   Seconds the site's time is ahead of UTC now.
	 * @param int      $site     The ID of the site.
	 * @return list<Planned>
	 */
	public static function candidates( Settings $settings, Outbox $outbox, Facts $facts, int $now, int $offset, int $site ): array {
		$items  = array();
		$alerts = array();

		foreach ( $settings->targets() as $target ) {
			if ( Frequency::EVENT === $target['frequency'] ) {
				foreach ( $target['topics'] as $topic ) {
					$taken = $alerts[ $target['to'] ] ?? 0;
					$item  = self::alert( $target, $topic, $facts->get( $topic ), $outbox, $now, $site, $taken );

					if ( null !== $item ) {
						$items[] = $item;

						$alerts[ $target['to'] ] = $taken + 1;
					}
				}

				continue;
			}

			$summary = self::summary( $target, $settings, $outbox, $now, $offset, $site );

			if ( null !== $summary ) {
				$items[] = $summary;
			}
		}

		return $items;
	}

	/**
	 * The one-off summaries of the targets that are ready, due at a time.
	 *
	 * @param Settings    $settings The settings.
	 * @param string|null $channel  A channel to limit it to, null for every target.
	 * @param int         $due      The time they are due.
	 * @param int         $actor    The person who asks (the rights the deliveries run under).
	 * @param string      $nonce    Eight lower case hexadecimal characters, fresh for this request.
	 * @param int         $site     The ID of the site.
	 * @return list<Planned>
	 */
	public static function manual( Settings $settings, ?string $channel, int $due, int $actor, string $nonce, int $site ): array {
		if ( ! Shape::hex( $nonce, 8 ) || $actor < 1 ) {
			return array();
		}

		$items  = array();
		$period = 'm:' . $nonce;

		foreach ( $settings->targets() as $target ) {
			if ( null !== $channel && $target['channel'] !== $channel ) {
				continue;
			}

			$items[] = new Planned( $target['channel'], $target['to'], $target['rev'], $target['topics'], Delivery::MANUAL, $period, $due, $actor, DeliveryKey::of( $site, $target['channel'], $target['to'], $target['rev'], Delivery::MANUAL, $period, $target['topics'] ) );
		}

		return $items;
	}

	/**
	 * The fingerprint of the facts of a topic that is worth an alert, null when there is nothing to alert about (or the facts are not current). For the audit it is the facts of a run that finished with at least one
	 * critical finding; for the sitemap it is the set of its warning codes. The 404 summary never alerts.
	 *
	 * @param TopicFacts $facts The facts.
	 */
	public static function alert_fingerprint( TopicFacts $facts ): ?string {
		if ( TopicFacts::CURRENT !== $facts->state ) {
			return null;
		}

		if ( Topic::SEO_ALERT === $facts->topic ) {
			return ( $facts->number( 'critical' ) ?? 0 ) > 0 ? $facts->fingerprint() : null;
		}

		if ( Topic::SITEMAP_ALERT === $facts->topic ) {
			$warnings = array_values( array_intersect( self::SITEMAP_WARNINGS, $facts->codes ) );

			return array() === $warnings ? null : substr( hash( 'sha256', 'sitemap_alert' . "\0" . implode( ',', $warnings ) ), 0, 16 );
		}

		return null;
	}

	/**
	 * One alert, when one is due for a target and a topic.
	 *
	 * @param array<string, mixed> $target The target (see Settings::targets()).
	 * @param string               $topic  The topic.
	 * @param TopicFacts           $facts  The facts of the topic.
	 * @param Outbox               $outbox The outbox.
	 * @param int                  $now    The time.
	 * @param int                  $site   The ID of the site.
	 * @param int                  $taken  The alerts already planned for this target in this pass.
	 *
	 * @phpstan-param array{channel: string, to: string, rev: int, since: int, actor: int, topics: list<string>, frequency: string} $target
	 */
	private static function alert( array $target, string $topic, TopicFacts $facts, Outbox $outbox, int $now, int $site, int $taken ): ?Planned {
		$fp = self::alert_fingerprint( $facts );

		// An event is something that happened after the person asked to hear about it.
		if ( null === $fp || ( $facts->source_at > 0 && $facts->source_at < $target['since'] ) ) {
			return null;
		}

		$mark = $outbox->mark( $target['to'], $topic );

		if ( null !== $mark && ( $mark['fp'] === $fp || $now - $mark['at'] < Limits::ALERT_COOLDOWN ) ) {
			return null;
		}

		if ( $outbox->alerts_since( $target['to'], $now - 86400 ) + $taken >= Limits::ALERT_DAILY_CAP ) {
			return null;
		}

		$period = 'e:' . substr( $fp, 0, 8 );

		return new Planned(
			$target['channel'],
			$target['to'],
			$target['rev'],
			array( $topic ),
			Delivery::ALERT,
			$period,
			$now,
			$target['actor'],
			DeliveryKey::of( $site, $target['channel'], $target['to'], $target['rev'], Delivery::ALERT, $period, array( $topic ) ),
			array(
				'topic' => $topic,
				'fp'    => $fp,
			)
		);
	}

	/**
	 * One summary, when one is due for a target.
	 *
	 * @param array<string, mixed> $target   The target (see Settings::targets()).
	 * @param Settings             $settings The settings (the hour and the weekday).
	 * @param Outbox               $outbox   The outbox.
	 * @param int                  $now      The time.
	 * @param int                  $offset   Seconds the site's time is ahead of UTC.
	 * @param int                  $site     The ID of the site.
	 *
	 * @phpstan-param array{channel: string, to: string, rev: int, since: int, actor: int, topics: list<string>, frequency: string} $target
	 */
	private static function summary( array $target, Settings $settings, Outbox $outbox, int $now, int $offset, int $site ): ?Planned {
		$last = Frequency::latest_due( $target['frequency'], $now, $offset, $settings->hour(), $settings->weekday() );

		// A summary that was due before the address or the channel was confirmed is not for this recipient: the first one is the next.
		if ( null === $last || $last['due'] < $target['since'] ) {
			return null;
		}

		$mark = $outbox->mark( $target['to'], $target['frequency'] );

		if ( null !== $mark && $mark['fp'] === $last['period'] ) {
			return null;
		}

		return new Planned(
			$target['channel'],
			$target['to'],
			$target['rev'],
			$target['topics'],
			Delivery::DIGEST,
			$last['period'],
			$last['due'],
			$target['actor'],
			DeliveryKey::of( $site, $target['channel'], $target['to'], $target['rev'], Delivery::DIGEST, $last['period'], $target['topics'] ),
			array(
				'topic' => $target['frequency'],
				'fp'    => $last['period'],
			)
		);
	}
}
