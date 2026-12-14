<?php
/**
 * Every setting, every stored read and every change of the Google tools that sends nothing to Google.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analytics\GoogleTools;

use MagneroSEO\Domain\Analytics\GoogleTools\Answer;
use MagneroSEO\Domain\Analytics\GoogleTools\History;
use MagneroSEO\Domain\Analytics\GoogleTools\Identity;
use MagneroSEO\Domain\Analytics\GoogleTools\Limits;
use MagneroSEO\Domain\Analytics\GoogleTools\PageSpeedRequest;
use MagneroSEO\Domain\Analytics\GoogleTools\QueueState;
use MagneroSEO\Domain\Analytics\GoogleTools\Results;
use MagneroSEO\Domain\Analytics\GoogleTools\Settings;
use MagneroSEO\Domain\Analytics\GoogleTools\Trend;
use MagneroSEO\Domain\Analytics\GoogleTools\UrlPolicy;
use MagneroSEO\Domain\Analytics\GoogleTools\WatchItem;
use MagneroSEO\Domain\Analytics\GoogleTools\Watchlist;
use MagneroSEO\Domain\Connections\Result;
use MagneroSEO\Infrastructure\Queue\Scheduler;
use MagneroSEO\Infrastructure\WordPress\Connections\Context;

/**
 * The service the screen, the tools and the schedule share for everything that never asks Google. Every method asks who is asking (a named person, never an administrator that was not asked for), reads
 * the stored rows it needs, and answers with an Answer (a fixed code and detail word, plain data, nobody's secret). Nothing here sends a request, asks for a token or refreshes one; a read never writes, never
 * fills a cache and never enqueues.
 *
 * Rights: reading and changing the watchlist, reading the stored results and the jobs need the REPORTS permission (and, for a result of a post or a term, the right to edit that very object, asked again at
 * every read); the settings, the key, the schedules, the configured addresses and the clearing of stored data need the CONNECTIONS permission (administrators only). A person who is not an administrator sees
 * no person's name (who added an item, whose rights a job runs under) and no configured address.
 *
 * Every change names the revision of the document it was made from and is refused as stale over another one (a compare-and-swap on the exact stored bytes, Store); a family switch that is off refuses the
 * work of its family (a stored result is not shown while its family is off); and a row that is newer, damaged or unavailable is never replaced: it is answered as blocked or failed with the state word.
 * The family switches are off until an administrator turns them on.
 */
final class Management {

	/**
	 * Creates the service.
	 *
	 * @param Store             $settings   The store of the settings.
	 * @param Store             $watchlist  The store of the watchlist.
	 * @param Store             $history    The store of the history.
	 * @param Store             $results    The store of the results.
	 * @param Queue             $queue      The queue.
	 * @param Authority         $authority  The rights.
	 * @param Connection        $connection The Search Console connection and the module switch.
	 * @param KeyStore          $keys       The PageSpeed key.
	 * @param Targets           $targets    The judge of the objects.
	 * @param Scheduler         $schedule   The scheduler of the next run.
	 * @param Worker            $worker     The run that processes the queue (for the next tick).
	 * @param Context           $context    The request facts.
	 * @param CentralTools|null $central    The central backend (none when the site has no broker parts: the stored reads are then the direct ones).
	 * @phpstan-param Store<Settings>  $settings
	 * @phpstan-param Store<Watchlist> $watchlist
	 * @phpstan-param Store<History>   $history
	 * @phpstan-param Store<Results>   $results
	 */
	public function __construct(
		private readonly Store $settings,
		private readonly Store $watchlist,
		private readonly Store $history,
		private readonly Store $results,
		private readonly Queue $queue,
		private readonly Authority $authority,
		private readonly Connection $connection,
		private readonly KeyStore $keys,
		private readonly Targets $targets,
		private readonly Scheduler $schedule,
		private readonly Worker $worker,
		private readonly Context $context,
		private readonly ?CentralTools $central = null,
	) {
	}

	/**
	 * The backend whose results the stored reads show, read from the row: "direct" (also when the site has no central parts), "central" or "blocked" (unreadable: no read falls back to the direct results).
	 *
	 * @param bool $fresh Whether to read the row itself (a decision) or the options cache (a screen).
	 */
	private function backend( bool $fresh = true ): string {
		return null === $this->central ? CentralTools::DIRECT : $this->central->mode( $fresh );
	}

	/**
	 * The final guard of a DIRECT Search Console read: the current person is still the one it was made for and the backend, read fresh, is still the direct one (a switch to the central or an unreadable backend during
	 * the callbacks of the reads gives none of the direct derived records). Local reads only; the check and the return are two steps, not one atomic action.
	 *
	 * @param int $user The person the read was made for.
	 */
	private function direct_holds( int $user ): bool {
		return $user > 0 && $this->authority->user() === $user && CentralTools::DIRECT === $this->backend();
	}

	/**
	 * What may be said about the tools, for a person who may read the reports; null for anybody else. Nothing is asked of Google and nothing is written; the rows are read from the options cache.
	 *
	 * @return array<string, mixed>|null
	 */
	public function snapshot(): ?array {
		$user = $this->authority->user();

		if ( ! $this->authority->may_read( $user ) ) {
			return null;
		}

		$manage  = $this->authority->may_manage( $user );
		$backend = $this->backend();
		$digest  = CentralTools::CENTRAL === $backend ? $this->central?->digest( $user ) : null;
		$read    = $this->settings->read( false );
		$doc     = $read['doc'];
		$queue   = $this->queue->read( false );
		$now     = $this->context->now();
		$state   = $queue['doc'];
		$cool    = array();
		$budget  = array();
		$counts  = array(
			'pending'     => 0,
			'active_jobs' => 0,
		);

		if ( null !== $state ) {
			$counts = $state->counts();

			foreach ( $state->cooldowns() as $cooling ) {
				if ( $cooling['until'] > $now ) {
					$cool[] = array(
						'endpoint' => $cooling['e'],
						'until'    => $cooling['until'],
						'word'     => $cooling['w'],
					);
				}
			}

			$day = QueueState::pacific_day( $now );

			foreach ( $state->buckets() as $bucket ) {
				$budget[] = array(
					'endpoint' => $bucket['e'],
					'minute'   => intdiv( $now, 60 ) === $bucket['m'] ? $bucket['mc'] : 0,
					'day'      => $day['label'] === $bucket['d'] ? $bucket['dc'] : 0,
				);
			}
		}

		$view = array(
			'state'      => $read['state'],
			'revision'   => $doc instanceof Settings ? $doc->revision() : 0,
			'manage'     => $manage,
			'enabled'    => array(
				Settings::INSPECTION => $doc instanceof Settings && $doc->enabled( Settings::INSPECTION ),
				Settings::WATCHLIST  => $doc instanceof Settings && $doc->enabled( Settings::WATCHLIST ),
				Settings::PAGESPEED  => $doc instanceof Settings && $doc->enabled( Settings::PAGESPEED ),
			),
			'disclosure' => $doc instanceof Settings ? $doc->ack() : 0,
			'backend'    => $backend,
			'connection' => CentralTools::DIRECT === $backend ? $this->connection->status() : (
				CentralTools::CENTRAL === $backend ? $this->central?->status( $user ) ?? array(
					'state'    => 'not_ready',
					'property' => '',
				) : array(
					'state'    => 'not_ready',
					'property' => '',
				)
			),
			'key'        => array( 'state' => $doc instanceof Settings && $doc->key()['stored'] ? KeyStore::STORED : KeyStore::NOT_STORED ),
			'schedules'  => array(),
			'urls'       => array(),
			'url_count'  => $doc instanceof Settings ? count( $doc->urls() ) : 0,
			'queue'      => array(
				'state'       => $queue['state'],
				'pending'     => $counts['pending'],
				'active_jobs' => $counts['active_jobs'],
				'cooldowns'   => $cool,
				'budget'      => $budget,
			),
			'cron'       => array(
				'next'      => $this->schedule->next(),
				'automatic' => $this->schedule->is_automatic(),
			),
			'limits'     => self::limits(),
		);

		// The limits shown are those of the backend selected now (the central buckets keep fewer inspections, series and snapshots than the direct ones; the items and the snapshots of an item are the same): read from the
		// domain constants, never written here. A direct or unreadable backend shows the direct figures.
		if ( CentralTools::CENTRAL === $backend ) {
			$view['limits']['stored']['inspections']    = Limits::MAX_CENTRAL_INSPECTIONS;
			$view['limits']['watchlist']['series']      = Limits::MAX_CENTRAL_SERIES;
			$view['limits']['watchlist']['snaps_total'] = Limits::MAX_CENTRAL_SNAPS;
		}

		if ( $doc instanceof Settings ) {
			foreach ( array( Settings::WATCHLIST, Settings::PAGESPEED ) as $service ) {
				$plan                          = $doc->schedule( $service );
				$view['schedules'][ $service ] = array(
					'on'       => true === ( $plan['on'] ?? false ),
					'interval' => (string) ( $plan['interval'] ?? '' ),
				) + ( Settings::PAGESPEED === $service ? array(
					'strategies' => (array) ( $plan['strategies'] ?? array() ),
					'categories' => (array) ( $plan['categories'] ?? array() ),
				) : array() );
			}

			if ( $manage ) {
				$view['key']  = $this->keys->status( $doc );
				$view['urls'] = array_map(
					static fn ( array $entry ): array => array(
						'id'  => $entry['id'],
						'url' => $entry['url'],
						'at'  => $entry['at'],
					),
					$doc->urls()
				);
			}
		}

		// The snapshot is built from several reads (the connection, the key, the scheduler, the queue) that run callbacks: it is handed out only if the SAME current person still holds the reports right (and the
		// connections right when manager-only data is in it), the selected backend is still the same and, under the central backend, the central identity is still the same one. Otherwise nothing of it is returned.
		// Local reads only; the checks and the return are two steps, not one atomic action.
		if ( $this->authority->user() !== $user || ! $this->authority->may_read( $user ) || $this->authority->may_manage( $user ) !== $manage || $this->backend() !== $backend || ( CentralTools::CENTRAL === $backend && $this->central?->digest( $user ) !== $digest ) ) {
			return null;
		}

		return $view;
	}

	/**
	 * Changes the switches, the disclosure and the schedules. Needs the CONNECTIONS permission.
	 *
	 * The input holds only these fields, each optional: "inspection", "watchlist" and "pagespeed" (true or false), "ack" (true: the PageSpeed disclosure is accepted), "watchlist_schedule" and
	 * "pagespeed_schedule" (each: "on" true or false, "interval" "daily" or "weekly", and for PageSpeed "strategies" and "categories"). Turning PageSpeed on needs the disclosure accepted (now or before);
	 * a schedule can be switched on only while its family is on, the person who switches it on is the actor whose rights it runs under, and the PageSpeed schedule also needs a stored key and a configured address.
	 *
	 * @param array<string, mixed> $changes  The changes.
	 * @param int                  $revision The revision of the settings the caller saw.
	 */
	public function configure( array $changes, int $revision ): Answer {
		$denied = $this->deny_manage();

		if ( null !== $denied ) {
			return $denied;
		}

		$known = array( 'inspection', 'watchlist', 'pagespeed', 'ack', 'watchlist_schedule', 'pagespeed_schedule' );

		foreach ( $changes as $field => $value ) {
			if ( ! in_array( $field, $known, true ) ) {
				return Answer::no( Result::INVALID, 'field' );
			}

			if ( in_array( $field, array( 'inspection', 'watchlist', 'pagespeed', 'ack' ), true ) && ! is_bool( $value ) ) {
				return Answer::no( Result::INVALID, 'field' );
			}

			if ( in_array( $field, array( 'watchlist_schedule', 'pagespeed_schedule' ), true ) && ( ! is_array( $value ) || ! is_bool( $value['on'] ?? null ) ) ) {
				return Answer::no( Result::INVALID, 'schedule' );
			}
		}

		$user = $this->authority->user();
		$now  = $this->context->now();
		$word = '';
		$done = $this->settings->update(
			static function ( Settings $current ) use ( $changes, $revision, $user, $now, &$word ): ?Settings {
				if ( $current->revision() !== $revision ) {
					return null;
				}

				$next = $current->with_switches(
					array_key_exists( 'inspection', $changes ) ? (bool) $changes['inspection'] : null,
					array_key_exists( 'watchlist', $changes ) ? (bool) $changes['watchlist'] : null,
					array_key_exists( 'pagespeed', $changes ) ? (bool) $changes['pagespeed'] : null
				);

				if ( true === ( $changes['ack'] ?? false ) && $next->ack() < 1 ) {
					$next = $next->with_ack( $now );
				}

				if ( true === ( $changes['pagespeed'] ?? false ) && $next->ack() < 1 ) {
					$word = 'disclosure';

					return null;
				}

				foreach ( array(
					Settings::WATCHLIST => 'watchlist_schedule',
					Settings::PAGESPEED => 'pagespeed_schedule',
				) as $service => $field ) {
					if ( ! array_key_exists( $field, $changes ) ) {
						continue;
					}

					$plan  = (array) $changes[ $field ];
					$old   = $next->schedule( $service );
					$on    = true === $plan['on'];
					$every = $plan['interval'] ?? ( $old['interval'] ?? 'daily' );
					$sched = array(
						'on'       => $on,
						'actor'    => $on ? $user : 0,
						'interval' => $every,
						'since'    => $on ? $now : 0,
					);

					if ( Settings::PAGESPEED === $service ) {
						$sched['strategies'] = $plan['strategies'] ?? ( $old['strategies'] ?? array( 'MOBILE' ) );
						$sched['categories'] = $plan['categories'] ?? ( $old['categories'] ?? array( 'PERFORMANCE' ) );
					}

					if ( $on && ! $next->enabled( $service ) ) {
						$word = 'schedule_needs_family';

						return null;
					}

					if ( $on && Settings::PAGESPEED === $service && ( ! $next->key()['stored'] || array() === $next->urls() ) ) {
						$word = 'schedule_needs_key_and_url';

						return null;
					}

					$applied = $next->with_schedule( $service, $sched );

					// A schedule the document refuses (an unknown interval, strategy or category) leaves the document as it is: the change is refused with a word of its own.
					if ( $applied === $next && $on ) {
						$word = 'schedule';

						return null;
					}

					$next = $applied;
				}

				return $next;
			}
		);

		if ( Store::APPLIED !== $done['status'] || null === $done['doc'] ) {
			return '' !== $word && Store::UNCHANGED === $done['status'] ? Answer::no( Result::INVALID, $word ) : self::store_failure( $done );
		}

		$doc = $done['doc'];

		foreach ( array(
			Settings::INSPECTION => QueueState::INSPECTION,
			Settings::WATCHLIST  => QueueState::WATCHLIST,
			Settings::PAGESPEED  => QueueState::PAGESPEED,
		) as $service => $kind ) {
			if ( ! $doc->enabled( $service ) ) {
				$this->queue->cancel_all( $kind, 'disabled', $now );
			}
		}

		$this->schedule->schedule( 1 );
		$this->worker->reschedule();

		return Answer::ok( array( 'revision' => $doc->revision() ), true, $doc->revision() );
	}

	/**
	 * Stores the PageSpeed API key (write-only). Needs the CONNECTIONS permission.
	 *
	 * @param string $key      The key.
	 * @param int    $revision The revision of the settings the caller saw.
	 */
	public function key_save( #[\SensitiveParameter] string $key, int $revision ): Answer {
		$denied = $this->deny_manage();

		if ( null !== $denied ) {
			return $denied;
		}

		$result = $this->keys->save( $key, $revision, $this->context->now() );

		if ( $result->ok() ) {
			$this->queue->cancel_all( QueueState::PAGESPEED, 'key_changed', $this->context->now() );
		}

		return self::from_result( $result );
	}

	/**
	 * Removes the PageSpeed API key. Needs the CONNECTIONS permission and a confirmation.
	 *
	 * @param int  $revision The revision of the settings the caller saw.
	 * @param bool $confirm  Whether the caller confirmed.
	 */
	public function key_remove( int $revision, bool $confirm ): Answer {
		$denied = $this->deny_manage();

		if ( null !== $denied ) {
			return $denied;
		}

		if ( ! $confirm ) {
			return Answer::no( Result::INVALID, 'confirm' );
		}

		$result = $this->keys->remove( $revision );

		if ( $result->ok() ) {
			$this->queue->cancel_all( QueueState::PAGESPEED, 'key_changed', $this->context->now() );
		}

		return self::from_result( $result );
	}

	/**
	 * Deletes a key row that can never be opened again. Needs the CONNECTIONS permission and a confirmation.
	 *
	 * @param int  $revision The revision of the settings the caller saw.
	 * @param bool $confirm  Whether the caller confirmed.
	 */
	public function key_discard( int $revision, bool $confirm ): Answer {
		$denied = $this->deny_manage();

		return null !== $denied ? $denied : self::from_result( $this->keys->discard( $revision, $confirm ) );
	}

	/**
	 * Entitles a public address of this site for URL Inspection and PageSpeed. Needs the CONNECTIONS permission.
	 *
	 * @param string $url      The address.
	 * @param int    $revision The revision of the settings the caller saw.
	 */
	public function url_add( string $url, int $revision ): Answer {
		$denied = $this->deny_manage();

		if ( null !== $denied ) {
			return $denied;
		}

		$judged = UrlPolicy::inspect( $url );

		if ( ! $judged['ok'] ) {
			return Answer::no( Result::INVALID, $judged['reason'] );
		}

		$home = $this->targets->home();

		if ( ! $home['ok'] ) {
			return Answer::no( Result::INVALID, Targets::HOME );
		}

		if ( ! UrlPolicy::on_site( $judged, $home, $this->targets->places() ) ) {
			return Answer::no( Result::INVALID, Targets::OUTSIDE_SITE );
		}

		$user = $this->authority->user();
		$now  = $this->context->now();
		$word = '';
		$norm = $judged['url'];
		$done = $this->settings->update(
			static function ( Settings $current ) use ( $norm, $revision, $user, $now, &$word ): ?Settings {
				if ( $current->revision() !== $revision ) {
					return null;
				}

				$next = $current->with_url_added( $norm, $user, $now );

				if ( is_string( $next ) ) {
					$word = $next;

					return null;
				}

				return $next;
			}
		);

		if ( Store::APPLIED !== $done['status'] || null === $done['doc'] ) {
			return '' !== $word && Store::UNCHANGED === $done['status'] ? Answer::no( Result::INVALID, $word ) : self::store_failure( $done );
		}

		$entries = $done['doc']->urls();
		$added   = $entries[ count( $entries ) - 1 ];

		return Answer::ok(
			array(
				'revision' => $done['doc']->revision(),
				'id'       => $added['id'],
				'url'      => $added['url'],
			),
			true,
			$done['doc']->revision()
		);
	}

	/**
	 * Withdraws a configured address; what waits for it in the queue is cancelled. Needs the CONNECTIONS permission and a confirmation.
	 *
	 * @param int  $id       The id of the configured address.
	 * @param int  $revision The revision of the settings the caller saw.
	 * @param bool $confirm  Whether the caller confirmed.
	 */
	public function url_remove( int $id, int $revision, bool $confirm ): Answer {
		$denied = $this->deny_manage();

		if ( null !== $denied ) {
			return $denied;
		}

		if ( ! $confirm ) {
			return Answer::no( Result::INVALID, 'confirm' );
		}

		$found = false;
		$done  = $this->settings->update(
			static function ( Settings $current ) use ( $id, $revision, &$found ): ?Settings {
				$found = null !== $current->url( $id );

				return $current->revision() === $revision && $found ? $current->with_url_removed( $id ) : null;
			}
		);

		if ( Store::APPLIED !== $done['status'] || null === $done['doc'] ) {
			return Store::UNCHANGED === $done['status'] && ! $found && null !== $done['doc'] && $done['doc']->revision() === $revision ? Answer::no( Result::NOT_FOUND ) : self::store_failure( $done );
		}

		$now = $this->context->now();

		$this->queue->cancel_units( QueueState::INSPECTION, 'url', $id, 'url_removed', $now );
		$this->queue->cancel_units( QueueState::PAGESPEED, 'url', $id, 'url_removed', $now );

		return Answer::ok( array( 'revision' => $done['doc']->revision() ), true, $done['doc']->revision() );
	}

	/**
	 * Adds a keyword to the watchlist (or only checks it, for a dry run). Needs the REPORTS permission and the watchlist switch on.
	 *
	 * @param array<string, mixed> $input    The fields: query, page, device, country, search_type, days, label.
	 * @param int                  $revision The revision of the watchlist the caller saw.
	 * @param bool                 $dry      Whether to only check and preview.
	 */
	public function watch_add( array $input, int $revision, bool $dry ): Answer {
		$denied = $this->deny_read();

		if ( null !== $denied ) {
			return $denied;
		}

		$off = $this->deny_family( Settings::WATCHLIST );

		if ( null !== $off ) {
			return $off;
		}

		$read = $this->watchlist->read( true );
		$list = $read['doc'];

		if ( ! $list instanceof Watchlist ) {
			return self::unreadable( $read['state'] );
		}

		if ( $list->revision() !== $revision ) {
			return Answer::no( Result::STALE );
		}

		$made = WatchItem::from_input( $input, $list->next_id(), $this->authority->user(), $this->context->now() );
		$item = $made['item'];

		if ( null === $item ) {
			return Answer::no( Result::INVALID, $made['issues'][0] ?? 'input' );
		}

		$checked = $list->with_added( $item );

		if ( is_string( $checked ) ) {
			return Answer::no( Result::INVALID, $checked );
		}

		if ( $dry ) {
			return Answer::ok( array( 'item' => Views::item( $item, Trend::of( array() ), 0, null, $this->authority->may_manage( $this->authority->user() ) ) ), false );
		}

		$word = '';
		$done = $this->watchlist->update(
			static function ( Watchlist $current ) use ( $item, $revision, &$word ): ?Watchlist {
				if ( $current->revision() !== $revision ) {
					return null;
				}

				$next = $current->with_added( $item );

				if ( is_string( $next ) ) {
					$word = $next;

					return null;
				}

				return $next;
			}
		);

		if ( Store::APPLIED !== $done['status'] || null === $done['doc'] ) {
			return '' !== $word && Store::UNCHANGED === $done['status'] ? Answer::no( Result::INVALID, $word ) : self::store_failure( $done );
		}

		// The rank tracker (the daily series) hears that a keyword was added: it reads nothing and sends nothing here, it only asks for its own run to be scheduled.
		do_action( 'magneroseo_watch_added', $item->id );

		return Answer::ok(
			array(
				'revision' => $done['doc']->revision(),
				'id'       => $item->id,
			),
			true,
			$done['doc']->revision()
		);
	}

	/**
	 * Changes the switch and the label of a watched item (its scope never changes: remove it and add another). Needs the REPORTS permission and the watchlist switch on.
	 *
	 * @param int         $id       The id of the item.
	 * @param bool|null   $enabled  The switch, null keeps it.
	 * @param string|null $label    The label, null keeps it.
	 * @param int         $revision The revision of the watchlist the caller saw.
	 */
	public function watch_update( int $id, ?bool $enabled, ?string $label, int $revision ): Answer {
		$denied = $this->deny_read();

		if ( null !== $denied ) {
			return $denied;
		}

		$off = $this->deny_family( Settings::WATCHLIST );

		if ( null !== $off ) {
			return $off;
		}

		$word = '';
		$done = $this->watchlist->update(
			static function ( Watchlist $current ) use ( $id, $enabled, $label, $revision, &$word ): ?Watchlist {
				if ( $current->revision() !== $revision ) {
					return null;
				}

				$next = $current->with_updated( $id, $enabled, $label );

				if ( is_string( $next ) ) {
					$word = $next;

					return null;
				}

				return $next;
			}
		);

		if ( Store::APPLIED !== $done['status'] || null === $done['doc'] ) {
			return 'not_found' === $word && Store::UNCHANGED === $done['status'] ? Answer::no( Result::NOT_FOUND ) : self::store_failure( $done );
		}

		if ( false === $enabled ) {
			$this->queue->cancel_units( QueueState::WATCHLIST, 'item', $id, 'item_off', $this->context->now() );
		}

		return Answer::ok( array( 'revision' => $done['doc']->revision() ), true, $done['doc']->revision() );
	}

	/**
	 * Removes a watched item with its history, and cancels what waits for it in the queue. Needs the REPORTS permission and a confirmation (it works while the family is off too: data can always be removed).
	 *
	 * @param int  $id       The id of the item.
	 * @param int  $revision The revision of the watchlist the caller saw.
	 * @param bool $confirm  Whether the caller confirmed.
	 */
	public function watch_remove( int $id, int $revision, bool $confirm ): Answer {
		$denied = $this->deny_read();

		if ( null !== $denied ) {
			return $denied;
		}

		if ( ! $confirm ) {
			return Answer::no( Result::INVALID, 'confirm' );
		}

		$word = '';
		$done = $this->watchlist->update(
			static function ( Watchlist $current ) use ( $id, $revision, &$word ): ?Watchlist {
				if ( $current->revision() !== $revision ) {
					return null;
				}

				$next = $current->with_removed( $id );

				if ( is_string( $next ) ) {
					$word = $next;

					return null;
				}

				return $next;
			}
		);

		if ( Store::APPLIED !== $done['status'] || null === $done['doc'] ) {
			return 'not_found' === $word && Store::UNCHANGED === $done['status'] ? Answer::no( Result::NOT_FOUND ) : self::store_failure( $done );
		}

		$this->queue->cancel_units( QueueState::WATCHLIST, 'item', $id, 'item_removed', $this->context->now() );
		$this->history->update( static fn ( History $found ): ?History => $found->without_item( $id ) === $found ? null : $found->without_item( $id ) );

		// The rank tracker removes the daily series of the keyword with it (its own table; the history above is the older window snapshots).
		do_action( 'magneroseo_watch_removed', $id );

		return Answer::ok( array( 'revision' => $done['doc']->revision() ), true, $done['doc']->revision() );
	}

	/**
	 * The watched items with their newest snapshot and their trend under the current connection. A snapshot read under another identity (another authorization or property) is not shown. Nothing is asked of
	 * Google. Needs the REPORTS permission and the watchlist switch on.
	 */
	public function watchlist_view(): Answer {
		$mode = $this->backend();

		if ( CentralTools::DIRECT !== $mode ) {
			return CentralTools::CENTRAL === $mode && null !== $this->central ? $this->central->watch_view( $this->authority->user() ) : Answer::no( Result::BLOCKED, 'backend_unavailable' );
		}

		$denied = $this->deny_read();

		if ( null !== $denied ) {
			return $denied;
		}

		$off = $this->deny_family( Settings::WATCHLIST );

		if ( null !== $off ) {
			return $off;
		}

		$list = $this->watchlist->read( false );

		if ( ! $list['doc'] instanceof Watchlist ) {
			return self::unreadable( $list['state'] );
		}

		$conn     = $this->connection->search_console();
		$target   = $conn instanceof Result ? '' : Identity::target( $conn['binding']->to_array() );
		$read     = $this->history->read( false );
		$hist     = $read['doc'] instanceof History ? $read['doc'] : History::defaults();
		$user_now = $this->authority->user();
		$admin    = $this->authority->may_manage( $user_now );
		$items    = array();

		foreach ( $list['doc']->items() as $item ) {
			$snaps   = '' === $target ? array() : $hist->snaps( $item->id, $item->scope, $target );
			$latest  = array() === $snaps ? null : Views::snapshot( $snaps[ count( $snaps ) - 1 ] );
			$items[] = Views::item( $item, Trend::of( $snaps ), count( $snaps ), $latest, $admin );
		}

		// The connection is read again after the stored history was read: a connection that changed meanwhile gives no snapshots of the old one.
		$again = $this->connection->search_console();

		if ( ( $again instanceof Result ) !== ( $conn instanceof Result ) || ( ! $again instanceof Result && ! $conn instanceof Result && ! $again['binding']->same_target( $conn['binding'] ) ) || ! $this->direct_holds( $user_now ) || ! $this->authority->may_read( $user_now ) ) {
			return Answer::no( Result::STALE, 'target_changed' );
		}

		return Answer::ok(
			array(
				'revision'      => $list['doc']->revision(),
				'items'         => $items,
				'identity'      => $conn instanceof Result ? 'not_ready' : 'ready',
				'history_state' => $read['state'],
				'limits'        => array(
					'items'        => Limits::MAX_WATCHED_KEYWORDS,
					'snapshots'    => Limits::MAX_HISTORY_PER_ITEM,
					'history_days' => Limits::HISTORY_DAYS,
				),
			)
		);
	}

	/**
	 * The snapshots of one watched item under the current connection, newest first.
	 *
	 * @param int $id    The id of the item.
	 * @param int $limit The most snapshots (at most Limits::MAX_HISTORY_PER_ITEM).
	 */
	public function watchlist_history( int $id, int $limit ): Answer {
		$mode = $this->backend();

		if ( CentralTools::DIRECT !== $mode ) {
			return CentralTools::CENTRAL === $mode && null !== $this->central ? $this->central->watch_history( $this->authority->user(), $id, $limit ) : Answer::no( Result::BLOCKED, 'backend_unavailable' );
		}

		$entry_user = $this->authority->user();

		$denied = $this->deny_read();

		if ( null !== $denied ) {
			return $denied;
		}

		$off = $this->deny_family( Settings::WATCHLIST );

		if ( null !== $off ) {
			return $off;
		}

		$list = $this->watchlist->read( false );
		$doc  = $list['doc'];

		if ( ! $doc instanceof Watchlist ) {
			return self::unreadable( $list['state'] );
		}

		$item = $doc->item( $id );

		if ( null === $item ) {
			return Answer::no( Result::NOT_FOUND );
		}

		$conn   = $this->connection->search_console();
		$target = $conn instanceof Result ? '' : Identity::target( $conn['binding']->to_array() );
		$read   = $this->history->read( false );
		$hist   = $read['doc'] instanceof History ? $read['doc'] : History::defaults();
		$snaps  = '' === $target ? array() : array_reverse( $hist->snaps( $item->id, $item->scope, $target ) );
		$rows   = array_map( static fn ( array $snap ): array => Views::snapshot( $snap ), array_slice( $snaps, 0, max( 1, min( Limits::MAX_HISTORY_PER_ITEM, $limit ) ) ) );
		$again  = $this->connection->search_console();

		// Final guard: the same current person with the reports right, the backend still the direct one and the connection still the same target; otherwise nothing of the direct derived records is returned.
		if ( ! $this->direct_holds( $entry_user ) || ! $this->authority->may_read( $entry_user ) || ( $again instanceof Result ) !== ( $conn instanceof Result ) || ( ! $again instanceof Result && ! $conn instanceof Result && ! $again['binding']->same_target( $conn['binding'] ) ) ) {
			return Answer::no( Result::STALE, 'target_changed' );
		}

		return Answer::ok(
			array(
				'item'      => $item->id,
				'identity'  => $conn instanceof Result ? 'not_ready' : 'ready',
				'snapshots' => $rows,
				'trend'     => Trend::of( array() === $snaps ? array() : array_reverse( $snaps ) ),
			)
		);
	}

	/**
	 * A bounded export of the snapshots of the watched items under the current connection: at most Limits::EXPORT_RECORDS records and Limits::EXPORT_BYTES bytes (the answer says when it was cut). Only
	 * what the person may see (no person's name unless an administrator asks).
	 */
	public function watchlist_export(): Answer {
		$mode = $this->backend();

		if ( CentralTools::DIRECT !== $mode ) {
			return CentralTools::CENTRAL === $mode && null !== $this->central ? $this->central->watch_export( $this->authority->user() ) : Answer::no( Result::BLOCKED, 'backend_unavailable' );
		}

		$entry_user = $this->authority->user();

		$denied = $this->deny_read();

		if ( null !== $denied ) {
			return $denied;
		}

		$off = $this->deny_family( Settings::WATCHLIST );

		if ( null !== $off ) {
			return $off;
		}

		$list = $this->watchlist->read( false );
		$doc  = $list['doc'];

		if ( ! $doc instanceof Watchlist ) {
			return self::unreadable( $list['state'] );
		}

		$conn   = $this->connection->search_console();
		$target = $conn instanceof Result ? '' : Identity::target( $conn['binding']->to_array() );
		$read   = $this->history->read( false );
		$hist   = $read['doc'] instanceof History ? $read['doc'] : History::defaults();
		$rows   = array();
		$bytes  = 0;
		$cut    = false;

		foreach ( $doc->items() as $item ) {
			$snaps = '' === $target ? array() : $hist->snaps( $item->id, $item->scope, $target );

			foreach ( $snaps as $snap ) {
				$row  = array(
					'item_id'     => $item->id,
					'query'       => $item->query,
					'page'        => $item->page,
					'device'      => $item->device,
					'country'     => $item->country,
					'search_type' => $item->type,
				) + Views::snapshot( $snap );
				$size = strlen( (string) wp_json_encode( $row ) );

				if ( count( $rows ) >= Limits::EXPORT_RECORDS || $bytes + $size > Limits::EXPORT_BYTES ) {
					$cut = true;

					break 2;
				}

				$bytes += $size;
				$rows[] = $row;
			}
		}

		$again = $this->connection->search_console();

		// Final guard (see watchlist_history()): the same current person, the direct backend and the same connection target, else nothing is returned.
		if ( ! $this->direct_holds( $entry_user ) || ! $this->authority->may_read( $entry_user ) || ( $again instanceof Result ) !== ( $conn instanceof Result ) || ( ! $again instanceof Result && ! $conn instanceof Result && ! $again['binding']->same_target( $conn['binding'] ) ) ) {
			return Answer::no( Result::STALE, 'target_changed' );
		}

		return Answer::ok(
			array(
				'records'   => $rows,
				'truncated' => $cut,
				'bytes'     => $bytes,
				'identity'  => $conn instanceof Result ? 'not_ready' : 'ready',
				'note'      => 'Each record is the average position of one query under its scope in one Search Console window (Pacific Time days); no data is a record with a null position, never 0.',
			)
		);
	}

	/**
	 * The stored URL Inspection result of one object, for the connection that is current now; "not_found" when none is stored for exactly this address under this connection. The person needs the REPORTS
	 * permission and the right on the object (asked again after the stored row was read); the object must still be public. Nothing is asked of Google.
	 *
	 * @param string $kind "post", "term" or "url".
	 * @param int    $id   The ID.
	 */
	public function inspection_stored( string $kind, int $id ): Answer {
		$user = $this->authority->user();

		if ( ! $this->authority->may_read_object( $user, $kind, $id ) ) {
			return Answer::no( Result::FORBIDDEN );
		}

		$mode = $this->backend();

		if ( CentralTools::DIRECT !== $mode ) {
			return CentralTools::CENTRAL === $mode && null !== $this->central ? $this->central->inspection_stored( $user, $kind, $id ) : Answer::no( Result::BLOCKED, 'backend_unavailable' );
		}

		$read = $this->settings->read( false );
		$set  = $read['doc'];

		if ( ! $set instanceof Settings ) {
			return self::unreadable( $read['state'] );
		}

		if ( ! $set->enabled( Settings::INSPECTION ) ) {
			return Answer::no( Result::DISABLED );
		}

		$conn = $this->connection->search_console();

		if ( $conn instanceof Result ) {
			return Answer::from( $conn );
		}

		$found = $this->targets->resolve( $kind, $id, $set );

		if ( ! $found['ok'] ) {
			return Answer::no( Result::NOT_FOUND, $found['reason'] );
		}

		$scope = Identity::target( $conn['binding']->to_array() );
		$store = $this->results->read( false );
		$res   = $store['doc'];

		if ( ! $res instanceof Results ) {
			return self::unreadable( $store['state'] );
		}

		$entry = $res->inspection( Identity::inspection_key( $scope, $found['url'] ), $scope );
		$now   = $this->context->now();
		$again = $this->connection->search_console();

		// The rights and the connection are read again after the stored row was read: nothing of a changed target is returned.
		if ( ! $this->direct_holds( $user ) || ! $this->authority->may_read_object( $user, $kind, $id ) || $again instanceof Result || ! $again['binding']->same_target( $conn['binding'] ) ) {
			return Answer::no( Result::STALE, 'target_changed' );
		}

		if ( null === $entry || ( $entry['object'] ?? null ) !== array(
			'kind' => $kind,
			'id'   => $id,
		) ) {
			return Answer::no( Result::NOT_FOUND, 'not_stored' );
		}

		return Answer::ok( array( 'inspection' => Views::inspection( $entry, $found['label'], $now ) ) );
	}

	/**
	 * A page of the stored URL Inspection results of the connection that is current now, newest first: only the objects the person may still work on and that are still public. Nothing is asked of Google.
	 *
	 * @param int $page The page, from 1.
	 */
	public function inspection_list( int $page ): Answer {
		$user = $this->authority->user();

		if ( ! $this->authority->may_read( $user ) ) {
			return Answer::no( Result::FORBIDDEN );
		}

		$mode = $this->backend();

		if ( CentralTools::DIRECT !== $mode ) {
			return CentralTools::CENTRAL === $mode && null !== $this->central ? $this->central->inspection_list( $user, $page ) : Answer::no( Result::BLOCKED, 'backend_unavailable' );
		}

		$read = $this->settings->read( false );
		$set  = $read['doc'];

		if ( ! $set instanceof Settings ) {
			return self::unreadable( $read['state'] );
		}

		if ( ! $set->enabled( Settings::INSPECTION ) ) {
			return Answer::no( Result::DISABLED );
		}

		$conn = $this->connection->search_console();

		if ( $conn instanceof Result ) {
			return Answer::from( $conn );
		}

		$scope = Identity::target( $conn['binding']->to_array() );
		$store = $this->results->read( false );
		$res   = $store['doc'];

		if ( ! $res instanceof Results ) {
			return self::unreadable( $store['state'] );
		}

		$now  = $this->context->now();
		$rows = array();
		$seen = 0;
		$skip = max( 0, $page - 1 ) * Limits::PAGE_ROWS;

		foreach ( $res->inspections( $scope ) as $entry ) {
			if ( ! $this->authority->may_read_object( $user, $entry['object']['kind'], $entry['object']['id'] ) ) {
				continue;
			}

			$found = $this->targets->resolve( $entry['object']['kind'], $entry['object']['id'], $set );

			if ( ! $found['ok'] || $found['url'] !== $entry['url'] ) {
				continue;
			}

			++$seen;

			if ( $seen > $skip && count( $rows ) < Limits::PAGE_ROWS ) {
				$rows[] = Views::inspection( $entry, $found['label'], $now );
			}
		}

		$again = $this->connection->search_console();

		// Final guard: the same current person with the reports right, the backend still the direct one and the connection still the same target; otherwise none of the direct records is returned.
		if ( ! $this->direct_holds( $user ) || ! $this->authority->may_read( $user ) || $again instanceof Result || ! $again['binding']->same_target( $conn['binding'] ) ) {
			return Answer::no( Result::STALE, 'target_changed' );
		}

		return Answer::ok(
			array(
				'page'     => max( 1, $page ),
				'rows'     => $rows,
				'total'    => $seen,
				'per_page' => Limits::PAGE_ROWS,
			)
		);
	}

	/**
	 * The stored URL Inspection results of POSTS of the connection that is current now, by post ID, for the "Google index" column of the post lists and the box of the editor: one read of the stored row for
	 * all the posts that are asked (or for every stored post when no IDs are given, to sort a list), never a read per post. The person needs the REPORTS permission and the right on each post (asked for every
	 * entry), the post must still be public at the address that was inspected, and the connection and the right are read again after the row was read. Nothing is asked of Google. A post without a stored
	 * result is simply not in the answer. Under the central backend the central entries are read the same way.
	 *
	 * @param list<int>|null $ids The post IDs (at most Limits::MAX_INSPECTIONS of them are looked at), null for every stored post.
	 */
	public function inspection_posts( ?array $ids ): Answer {
		$user = $this->authority->user();

		if ( ! $this->authority->may_read( $user ) ) {
			return Answer::no( Result::FORBIDDEN );
		}

		$mode = $this->backend();

		if ( CentralTools::DIRECT !== $mode ) {
			return CentralTools::CENTRAL === $mode && null !== $this->central ? $this->central->inspection_posts( $user, $ids ) : Answer::no( Result::BLOCKED, 'backend_unavailable' );
		}

		$read = $this->settings->read( false );
		$set  = $read['doc'];

		if ( ! $set instanceof Settings ) {
			return self::unreadable( $read['state'] );
		}

		if ( ! $set->enabled( Settings::INSPECTION ) ) {
			return Answer::no( Result::DISABLED );
		}

		$conn = $this->connection->search_console();

		if ( $conn instanceof Result ) {
			return Answer::from( $conn );
		}

		$scope = Identity::target( $conn['binding']->to_array() );
		$store = $this->results->read( false );
		$res   = $store['doc'];

		if ( ! $res instanceof Results ) {
			return self::unreadable( $store['state'] );
		}

		$wanted = null === $ids ? null : array_flip( array_slice( $ids, 0, Limits::MAX_INSPECTIONS ) );
		$now    = $this->context->now();
		$rows   = array();

		foreach ( $res->inspections( $scope ) as $entry ) {
			$id = $entry['object']['id'];

			if ( 'post' !== $entry['object']['kind'] || ( null !== $wanted && ! isset( $wanted[ $id ] ) ) || isset( $rows[ $id ] ) || ! $this->authority->may_read_object( $user, 'post', $id ) ) {
				continue;
			}

			$found = $this->targets->resolve( 'post', $id, $set );

			if ( $found['ok'] && $found['url'] === $entry['url'] ) {
				$rows[ $id ] = Views::inspection( $entry, $found['label'], $now );
			}
		}

		$again = $this->connection->search_console();

		// Final guard (see inspection_list()): the same current person with the reports right, the direct backend and the same connection target; otherwise none of the records is returned.
		if ( ! $this->direct_holds( $user ) || ! $this->authority->may_read( $user ) || $again instanceof Result || ! $again['binding']->same_target( $conn['binding'] ) ) {
			return Answer::no( Result::STALE, 'target_changed' );
		}

		return Answer::ok( array( 'posts' => $rows ) );
	}

	/**
	 * A bounded export of the stored URL Inspection results of the connection that is current now, as flat records: at most Limits::MAX_INSPECTIONS records and Limits::EXPORT_BYTES bytes (the answer says when it
	 * was cut). The entitlement is asked anew for every record (the person's right on the object, the object still public at the address that was inspected) and the connection and the right are read again after
	 * the stored row was read. Nothing is asked of Google. Needs the reports permission and the URL Inspection switch on.
	 */
	public function inspection_export(): Answer {
		$user = $this->authority->user();

		if ( ! $this->authority->may_read( $user ) ) {
			return Answer::no( Result::FORBIDDEN );
		}

		$mode = $this->backend();

		if ( CentralTools::DIRECT !== $mode ) {
			return CentralTools::CENTRAL === $mode && null !== $this->central ? $this->central->inspection_export( $user ) : Answer::no( Result::BLOCKED, 'backend_unavailable' );
		}

		$read = $this->settings->read( false );
		$set  = $read['doc'];

		if ( ! $set instanceof Settings ) {
			return self::unreadable( $read['state'] );
		}

		if ( ! $set->enabled( Settings::INSPECTION ) ) {
			return Answer::no( Result::DISABLED );
		}

		$conn = $this->connection->search_console();

		if ( $conn instanceof Result ) {
			return Answer::from( $conn );
		}

		$scope = Identity::target( $conn['binding']->to_array() );
		$store = $this->results->read( false );
		$res   = $store['doc'];

		if ( ! $res instanceof Results ) {
			return self::unreadable( $store['state'] );
		}

		$rows  = array();
		$bytes = 0;
		$cut   = false;

		foreach ( $res->inspections( $scope ) as $entry ) {
			if ( ! $this->authority->may_read_object( $user, $entry['object']['kind'], $entry['object']['id'] ) ) {
				continue;
			}

			$found = $this->targets->resolve( $entry['object']['kind'], $entry['object']['id'], $set );

			if ( ! $found['ok'] || $found['url'] !== $entry['url'] ) {
				continue;
			}

			$r    = $entry['result'];
			$row  = array(
				'object_kind'      => $entry['object']['kind'],
				'object_id'        => $entry['object']['id'],
				'url'              => $entry['url'],
				'observed_at'      => $entry['at'],
				'verdict'          => $r->verdict,
				'coverage'         => $r->coverage,
				'robots'           => $r->robots,
				'indexing'         => $r->indexing,
				'fetch'            => $r->fetch,
				'crawled_as'       => $r->crawled_as,
				'last_crawl'       => $r->last_crawl,
				'google_canonical' => $r->google_canon,
				'user_canonical'   => $r->user_canon,
				'amp'              => $r->amp,
				'rich_verdict'     => $r->rich['verdict'],
				'rich_items'       => $r->rich['items'],
			);
			$size = strlen( (string) wp_json_encode( $row ) );

			if ( count( $rows ) >= Limits::MAX_INSPECTIONS || $bytes + $size > Limits::EXPORT_BYTES ) {
				$cut = true;

				break;
			}

			$bytes += $size;
			$rows[] = $row;
		}

		$again = $this->connection->search_console();

		if ( ! $this->direct_holds( $user ) || $again instanceof Result || ! $again['binding']->same_target( $conn['binding'] ) || ! $this->authority->may_read( $user ) ) {
			return Answer::no( Result::STALE, 'target_changed' );
		}

		return Answer::ok(
			array(
				'records'              => $rows,
				'truncated'            => $cut,
				'bytes'                => $bytes,
				'indexed_version_only' => true,
				'note'                 => 'Each record is the version of the page that Google has indexed, as of its observed time; it is no live test. A value that is not known is "unknown", never indexed or healthy.',
			)
		);
	}

	/**
	 * The stored PageSpeed measurements of one object under the current key (each strategy and category is a run of its own). Nothing is asked of Google.
	 *
	 * @param string $kind "post", "term" or "url".
	 * @param int    $id   The ID.
	 */
	public function pagespeed_stored( string $kind, int $id ): Answer {
		$user = $this->authority->user();

		if ( ! $this->authority->may_read_object( $user, $kind, $id ) ) {
			return Answer::no( Result::FORBIDDEN );
		}

		$read = $this->settings->read( false );
		$set  = $read['doc'];

		if ( ! $set instanceof Settings ) {
			return self::unreadable( $read['state'] );
		}

		if ( ! $set->enabled( Settings::PAGESPEED ) ) {
			return Answer::no( Result::DISABLED );
		}

		$pair = $set->key();

		if ( ! $pair['stored'] ) {
			return Answer::no( Result::NOT_CONNECTED, 'key_missing' );
		}

		$found = $this->targets->resolve( $kind, $id, $set );

		if ( ! $found['ok'] ) {
			return Answer::no( Result::NOT_FOUND, $found['reason'] );
		}

		$scope = Identity::key_target( $this->connection->site(), $pair['binding'] );
		$store = $this->results->read( false );
		$res   = $store['doc'];

		if ( ! $res instanceof Results ) {
			return self::unreadable( $store['state'] );
		}

		$now  = $this->context->now();
		$rows = array();

		foreach ( PageSpeedRequest::STRATEGIES as $strategy ) {
			foreach ( PageSpeedRequest::CATEGORIES as $category ) {
				$entry = $res->measurement( Identity::pagespeed_key( $scope, $strategy, $category, $found['url'] ), $scope );

				if ( null !== $entry ) {
					$rows[] = Views::measurement( $entry, $found['label'], $now );
				}
			}
		}

		$fresh = $this->settings->read( true )['doc'];

		// The rights and the key pairing are read again after the stored row was read.
		if ( ! $this->authority->may_read_object( $user, $kind, $id ) || ! $fresh instanceof Settings || $fresh->key()['binding'] !== $pair['binding'] || ! $fresh->enabled( Settings::PAGESPEED ) ) {
			return Answer::no( Result::STALE, 'target_changed' );
		}

		return Answer::ok(
			array(
				'url'          => $found['url'],
				'measurements' => $rows,
				'note'         => 'Each measurement is one Lighthouse run of one strategy and one category, observed at its own time; they are never one atomic measurement.',
			)
		);
	}

	/**
	 * A page of the stored PageSpeed measurements under the current key, newest first: only the objects the person may still work on and that are still public.
	 *
	 * @param int $page The page, from 1.
	 */
	public function pagespeed_list( int $page ): Answer {
		$user = $this->authority->user();

		if ( ! $this->authority->may_read( $user ) ) {
			return Answer::no( Result::FORBIDDEN );
		}

		$read = $this->settings->read( false );
		$set  = $read['doc'];

		if ( ! $set instanceof Settings ) {
			return self::unreadable( $read['state'] );
		}

		if ( ! $set->enabled( Settings::PAGESPEED ) ) {
			return Answer::no( Result::DISABLED );
		}

		$pair = $set->key();

		if ( ! $pair['stored'] ) {
			return Answer::no( Result::NOT_CONNECTED, 'key_missing' );
		}

		$scope = Identity::key_target( $this->connection->site(), $pair['binding'] );
		$store = $this->results->read( false );
		$res   = $store['doc'];

		if ( ! $res instanceof Results ) {
			return self::unreadable( $store['state'] );
		}

		$now  = $this->context->now();
		$rows = array();
		$seen = 0;
		$skip = max( 0, $page - 1 ) * Limits::PAGE_ROWS;

		foreach ( $res->measurements( $scope ) as $entry ) {
			if ( ! $this->authority->may_read_object( $user, $entry['object']['kind'], $entry['object']['id'] ) ) {
				continue;
			}

			$found = $this->targets->resolve( $entry['object']['kind'], $entry['object']['id'], $set );

			if ( ! $found['ok'] || $found['url'] !== $entry['url'] ) {
				continue;
			}

			++$seen;

			if ( $seen > $skip && count( $rows ) < Limits::PAGE_ROWS ) {
				$rows[] = Views::measurement( $entry, $found['label'], $now );
			}
		}

		$after = $this->settings->read( false )['doc'];

		if ( ! $this->authority->may_read( $user ) || ! $after instanceof Settings || ! $after->enabled( Settings::PAGESPEED ) || ! $after->key()['stored'] || $after->key()['binding'] !== $pair['binding'] ) {
			return Answer::no( Result::STALE, 'target_changed' );
		}

		return Answer::ok(
			array(
				'page'     => max( 1, $page ),
				'rows'     => $rows,
				'total'    => $seen,
				'per_page' => Limits::PAGE_ROWS,
			)
		);
	}

	/**
	 * A page of the jobs: the person's own, or every job for an administrator.
	 *
	 * @param int $page The page, from 1.
	 */
	public function jobs( int $page ): Answer {
		$user = $this->authority->user();

		if ( ! $this->authority->may_read( $user ) ) {
			return Answer::no( Result::FORBIDDEN );
		}

		$read = $this->queue->read( false );

		if ( null === $read['doc'] ) {
			return Answer::no( Result::BLOCKED, $read['state'] );
		}

		$admin = $this->authority->may_manage( $user );
		$jobs  = array_reverse( $read['doc']->jobs() );
		$mine  = array_values( array_filter( $jobs, static fn ( array $job ): bool => $admin || $job['actor'] === $user ) );
		$rows  = array_map( static fn ( array $job ): array => Views::job( $job, $admin ), array_slice( $mine, max( 0, $page - 1 ) * Limits::PAGE_ROWS, Limits::PAGE_ROWS ) );

		return Answer::ok(
			array(
				'page'     => max( 1, $page ),
				'rows'     => $rows,
				'total'    => count( $mine ),
				'per_page' => Limits::PAGE_ROWS,
			)
		);
	}

	/**
	 * Cancels a job (or every job of the person; of everybody for an administrator, with job 0). What is being sent cannot be called back, and the cancellation is not atomic with a write already in progress: the queue
	 * never records that unit as settled by the run that sends it, and the run does not write its result when its look before the write sees the job closed, but a result written just before the cancel was seen can
	 * stay in the stored results (the queue row and the result row are two rows; see the Runner). Needs the REPORTS permission, the
	 * person's own job unless an administrator asks, and a confirmation.
	 *
	 * @param int  $job     The id of the job, 0 for every job the person may cancel.
	 * @param bool $confirm Whether the caller confirmed.
	 */
	public function cancel( int $job, bool $confirm ): Answer {
		$denied = $this->deny_read();

		if ( null !== $denied ) {
			return $denied;
		}

		if ( ! $confirm ) {
			return Answer::no( Result::INVALID, 'confirm' );
		}

		$user  = $this->authority->user();
		$only  = $this->authority->may_manage( $user ) ? null : $user;
		$now   = $this->context->now();
		$moved = $job > 0 ? $this->queue->cancel( $job, 'cancelled', $now, $only ) : $this->queue->cancel_all( null, 'cancelled', $now, $only );

		return $moved ? Answer::ok( array(), true ) : Answer::no( Result::NOT_FOUND );
	}

	/**
	 * Removes stored data: "inspection" or "pagespeed" results, the watchlist "history", the "finished_jobs". Needs the CONNECTIONS permission and a confirmation. The watched items themselves are never removed here.
	 *
	 * @param string $what    "inspection", "pagespeed", "history" or "finished_jobs".
	 * @param bool   $confirm Whether the caller confirmed.
	 */
	public function clear( string $what, bool $confirm ): Answer {
		$denied = $this->deny_manage();

		if ( null !== $denied ) {
			return $denied;
		}

		if ( ! $confirm ) {
			return Answer::no( Result::INVALID, 'confirm' );
		}

		$now = $this->context->now();

		switch ( $what ) {
			case 'inspection':
			case 'pagespeed':
				// Clearing the inspections clears the bucket of the backend that is selected NOW: the central one under the central backend (the direct one is left as it is, and the other way round); an unreadable
				// backend clears neither. PageSpeed is the same under every backend. "history" clears every series of the history (direct and central).
				$mode = $this->backend();

				if ( 'inspection' === $what && CentralTools::BLOCKED === $mode ) {
					return Answer::no( Result::BLOCKED, 'backend_unavailable' );
				}

				$bucket = 'inspection' === $what && CentralTools::CENTRAL === $mode ? 'central' : $what;
				$done   = $this->results->update( static fn ( Results $found ): ?Results => $found->cleared( $bucket ) === $found ? null : $found->cleared( $bucket ) );
				break;
			case 'history':
				$done = $this->history->update( static fn ( History $found ): ?History => 0 === $found->count() ? null : $found->cleared() );
				break;
			case 'finished_jobs':
				return $this->queue->clear_finished( $now ) ? Answer::ok( array(), true ) : Answer::no( Result::NOT_FOUND );
			default:
				return Answer::no( Result::INVALID, 'what' );
		}

		return Store::APPLIED === $done['status'] ? Answer::ok( array(), true ) : ( Store::UNCHANGED === $done['status'] ? Answer::no( Result::NOT_FOUND ) : self::store_failure( $done ) );
	}

	/**
	 * The bounds the code enforces, for a screen and a tool.
	 *
	 * @return array<string, mixed>
	 */
	public static function limits(): array {
		return array(
			'inspection' => array(
				'provider_day'    => Limits::INSPECTION_PROVIDER_DAY,
				'provider_minute' => Limits::INSPECTION_PROVIDER_MINUTE,
				'budget_day'      => Limits::INSPECTION_DAY,
				'budget_minute'   => Limits::INSPECTION_MINUTE,
				'bulk'            => Limits::MAX_BULK,
			),
			'search'     => array(
				'provider_minute' => Limits::SEARCH_PROVIDER_MINUTE,
				'budget_day'      => Limits::SEARCH_DAY,
				'budget_minute'   => Limits::SEARCH_MINUTE,
			),
			'pagespeed'  => array(
				'budget_day'    => Limits::PAGESPEED_DAY,
				'budget_minute' => Limits::PAGESPEED_MINUTE,
			),
			'queue'      => array(
				'jobs'          => Limits::MAX_JOBS,
				'active_jobs'   => Limits::MAX_ACTIVE_JOBS,
				'units_per_job' => Limits::MAX_UNITS_PER_JOB,
				'pending_units' => Limits::MAX_PENDING_UNITS,
				'attempts'      => Limits::MAX_ATTEMPTS,
				'finished_days' => Limits::FINISHED_JOB_DAYS,
			),
			'watchlist'  => array(
				'items'        => Limits::MAX_WATCHED_KEYWORDS,
				'snapshots'    => Limits::MAX_HISTORY_PER_ITEM,
				'history_days' => Limits::HISTORY_DAYS,
				'export_rows'  => Limits::EXPORT_RECORDS,
				'export_bytes' => Limits::EXPORT_BYTES,
				'lag_days'     => Limits::LAG_DAYS,
				'series'       => Limits::MAX_WATCHED_KEYWORDS,
				'snaps_total'  => Limits::MAX_HISTORY_TOTAL,
			),
			'stored'     => array(
				'inspections' => Limits::MAX_INSPECTIONS,
				'pagespeed'   => Limits::MAX_PAGESPEED,
				'days'        => Limits::RESULT_DAYS,
				'urls'        => Limits::MAX_URLS,
			),
		);
	}

	/**
	 * Refuses a person who may not read the reports.
	 */
	private function deny_read(): ?Answer {
		return $this->authority->may_read( $this->authority->user() ) ? null : Answer::no( Result::FORBIDDEN );
	}

	/**
	 * Refuses a person who may not manage the connections.
	 */
	private function deny_manage(): ?Answer {
		return $this->authority->may_manage( $this->authority->user() ) ? null : Answer::no( Result::FORBIDDEN );
	}

	/**
	 * Refuses work of a family whose switch is off (or whose settings cannot be read).
	 *
	 * @param string $service Settings::INSPECTION, Settings::WATCHLIST or Settings::PAGESPEED.
	 */
	private function deny_family( string $service ): ?Answer {
		$read = $this->settings->read( true );
		$set  = $read['doc'];

		if ( ! $set instanceof Settings ) {
			return self::unreadable( $read['state'] );
		}

		return $set->enabled( $service ) ? null : Answer::no( Result::DISABLED );
	}

	/**
	 * The answer for a row that cannot be read or written.
	 *
	 * @param string $state The state of the row.
	 */
	private static function unreadable( string $state ): Answer {
		return Store::UNAVAILABLE === $state ? Answer::no( Result::FAILED, 'unavailable' ) : Answer::no( Result::BLOCKED, $state );
	}

	/**
	 * The answer for a change that was not applied.
	 *
	 * @param array{status: string, state: string, doc: mixed} $done What Store::update() answered.
	 */
	private static function store_failure( array $done ): Answer {
		return match ( $done['status'] ) {
			Store::UNCHANGED, Store::CONFLICT => Answer::no( Result::STALE ),
			Store::BLOCKED => self::unreadable( $done['state'] ),
			default => Answer::no( Result::FAILED, 'store' ),
		};
	}

	/**
	 * The answer for a result of the key store.
	 *
	 * @param Result $result The result.
	 */
	private static function from_result( Result $result ): Answer {
		$reached = ! in_array( $result->code, array( Result::FORBIDDEN, Result::INVALID, Result::DISABLED ), true );

		return $result->ok() ? Answer::ok( array( 'revision' => $result->revision ), true, $result->revision, $result->detail ) : Answer::from( $result, $reached );
	}
}
