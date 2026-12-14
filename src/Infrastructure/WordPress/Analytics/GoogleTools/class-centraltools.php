<?php
/**
 * The central Google backend of the Google tools: which backend is selected, the full identity of the actor's central session, and the local reads of the central results.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analytics\GoogleTools;

use Closure;
use MagneroSEO\Domain\Analytics\GoogleTools\Answer;
use MagneroSEO\Domain\Analytics\GoogleTools\CentralToolIdentity;
use MagneroSEO\Domain\Analytics\GoogleTools\History;
use MagneroSEO\Domain\Analytics\GoogleTools\Limits;
use MagneroSEO\Domain\Analytics\GoogleTools\Results;
use MagneroSEO\Domain\Analytics\GoogleTools\Settings;
use MagneroSEO\Domain\Analytics\GoogleTools\Trend;
use MagneroSEO\Domain\Analytics\GoogleTools\Watchlist;
use MagneroSEO\Domain\Connections\Result;
use MagneroSEO\Infrastructure\WordPress\Connections\Broker\BrokerStore;
use MagneroSEO\Infrastructure\WordPress\Connections\Broker\BrokerToolSession;
use MagneroSEO\Infrastructure\WordPress\Connections\Context;
use MagneroSEO\Infrastructure\WordPress\Connections\PrefsStore;

/**
 * Made by Services::for_site() from the SHARED broker store, module switch and named-user rights of the connections services (no second client, key, vault or option; nothing is read, written, hooked or scheduled
 * when it is built). It answers three things:
 *
 *  - mode(): the backend selected NOW, read from the row (never from a cache that a callback could outlive): "direct" (nothing stored, or "direct"), "central", or "blocked" (the row is damaged, newer or unreadable).
 *    A blocked or central mode never falls back to the direct Search Console token, report, inspection or cache: the callers refuse;
 *  - scope(): the FULL central identity (CentralToolIdentity: the binding and the store epoch, revision and pin revision) of one NAMED actor, from a local BrokerToolSession that is opened and read only (no HTTP, no
 *    status synchronization, no token, no write). Nothing is chosen for an actor without a positive id, and nothing is substituted when the request has no current user (a cron tick);
 *  - the stored reads of the central results (the same local reads as Management's, over the central buckets): exactly the current backend and the current full identity, nothing else; another identity, a direct
 *    result or an unknown namespace is invisible, and nothing is asked of Google, the broker or a token.
 *
 * The identity of a person is a snapshot of a moment: a read that returns something checks the identity and the rights again after it read the row (and answers "target_changed" when they moved). The guard of the
 * session used for these reads is a pure check of the actor's right to read reports. Residual limit: the check and the return are two steps, not one atomic action.
 */
final class CentralTools {

	public const DIRECT  = 'direct';
	public const CENTRAL = 'central';
	public const BLOCKED = 'blocked';

	/**
	 * Creates the helper.
	 *
	 * @param BrokerStore $broker    The shared explicit backend and the saved pin.
	 * @param PrefsStore  $prefs     The module switch.
	 * @param Closure     $allows    function ( int $user, string $permission ): bool, the named-user role policy.
	 * @param Authority   $authority The rights of the family.
	 * @param Targets     $targets   The judge of the objects.
	 * @param Store       $settings  The store of the settings.
	 * @param Store       $watchlist The store of the watchlist.
	 * @param Store       $results   The store of the results.
	 * @param Store       $history   The store of the history.
	 * @param Context     $context   The request facts.
	 *
	 * @phpstan-param Store<Settings>  $settings
	 * @phpstan-param Store<Watchlist> $watchlist
	 * @phpstan-param Store<Results>   $results
	 * @phpstan-param Store<History>   $history
	 */
	public function __construct(
		private readonly BrokerStore $broker,
		private readonly PrefsStore $prefs,
		private readonly Closure $allows,
		private readonly Authority $authority,
		private readonly Targets $targets,
		private readonly Store $settings,
		private readonly Store $watchlist,
		private readonly Store $results,
		private readonly Store $history,
		private readonly Context $context,
	) {
	}

	/**
	 * The backend selected now: "direct", "central" or "blocked". Read from the row (BrokerStore::state( true )).
	 *
	 * @param bool $fresh Whether to read the row itself (a decision) or the options cache (a screen).
	 */
	public function mode( bool $fresh = true ): string {
		$state = $this->broker->state( $fresh );

		if ( BrokerStore::DEFAULT !== $state['status'] && BrokerStore::PRESENT !== $state['status'] ) {
			return self::BLOCKED;
		}

		// The choice of verification codes (BrokerStore::CODES) is no source of Google data: neither the direct nor the central tools run under it, and it never falls back to the direct ones.
		if ( BrokerStore::CODES === $state['backend'] ) {
			return self::BLOCKED;
		}

		return BrokerStore::CENTRAL === $state['backend'] ? self::CENTRAL : self::DIRECT;
	}

	/**
	 * The session of one named actor (a positive user id), with the live guard of the trusted caller; null for an actor that is not one. Nothing is read or sent here.
	 *
	 * @param int          $actor The person.
	 * @param Closure|null $guard function (): bool, pure and live; none is closed.
	 */
	public function session( int $actor, ?Closure $guard ): ?BrokerToolSession {
		return BrokerToolSession::for_actor( $actor, $this->broker, $this->prefs, $this->allows, $guard );
	}

	/**
	 * The full central identity of one named actor now, and the chosen property: from a local session (open() reads the local installation and the saved Search Console scope; it sends nothing and writes nothing).
	 * Null when the backend is not central, the module is off, the person may not read reports, there is no installation or no saved Search Console scope.
	 *
	 * @param int $actor The person (a positive user id).
	 * @return array{identity: array<string, mixed>, property: string}|null
	 */
	public function scope( int $actor ): ?array {
		if ( $actor < 1 ) {
			return null;
		}

		$session = $this->session( $actor, fn (): bool => $this->authority->may_read( $actor ) );

		if ( null === $session || ! $session->open() ) {
			return null;
		}

		$snap = $session->snapshot();

		if ( null === $snap ) {
			return null;
		}

		$identity = CentralToolIdentity::of( $snap['binding']->to_array(), $snap['epoch'], $snap['revision'], $snap['pin_revision'] );

		return null === $identity ? null : array(
			'identity' => $identity,
			'property' => $snap['binding']->property,
		);
	}

	/**
	 * What a screen may say about the central connection: "ready" with the property, or "not_ready"; no identity, key or id.
	 *
	 * @param int $actor The person.
	 * @return array{state: string, property: string}
	 */
	public function status( int $actor ): array {
		$none = array(
			'state'    => 'not_ready',
			'property' => '',
		);

		// A manual read for the CURRENT person: judged at the entry and again after the session was read (a change of person or of the reports right while callbacks ran gives nothing).
		if ( ! $this->manual( $actor ) ) {
			return $none;
		}

		$scope = $this->scope( $actor );

		if ( null === $scope || ! $this->manual( $actor ) ) {
			return $none;
		}

		return array(
			'state'    => 'ready',
			'property' => $scope['property'],
		);
	}

	/**
	 * A digest of the full central identity of one named actor now, or null (a short comparable name for a caller that must see that the identity did not change between two reads; no identity leaves with it).
	 *
	 * @param int $actor The person.
	 */
	public function digest( int $actor ): ?string {
		$scope = $this->scope( $actor );

		return null === $scope ? null : CentralToolIdentity::digest( $scope['identity'] );
	}

	/**
	 * Whether a manual read is still made for the CURRENT authenticated person of the request, who still holds the reports right now (read fresh). It is the entry and the final guard of every manual read here (also of
	 * the offline branch that returns only authored data) and is deliberately NOT part of scope() or of the session, so a queued unit's named actor (a cron tick has no current user) still works.
	 * It reads the live current user and role state each time, and the callbacks that run between two asks can change both, so it is impure: the guard at the end is a real second question, never the first answer.
	 *
	 * @phpstan-impure
	 *
	 * @param int $user The person the read was started for.
	 */
	private function manual( int $user ): bool {
		return $user > 0 && $this->authority->user() === $user && $this->authority->may_read( $user );
	}

	/**
	 * The stored central inspection of one object for the current identity.
	 *
	 * @param int    $user The person.
	 * @param string $kind "post", "term" or "url".
	 * @param int    $id   The ID.
	 */
	public function inspection_stored( int $user, string $kind, int $id ): Answer {
		if ( ! $this->manual( $user ) || ! $this->authority->may_read_object( $user, $kind, $id ) ) {
			return Answer::no( Result::FORBIDDEN );
		}

		$set = $this->settings( Settings::INSPECTION );

		if ( $set instanceof Answer ) {
			return $set;
		}

		$scope = $this->scope( $user );

		if ( null === $scope ) {
			return Answer::no( Result::NOT_CONNECTED, 'central_not_ready' );
		}

		$found = $this->targets->resolve( $kind, $id, $set );

		if ( ! $found['ok'] ) {
			return Answer::no( Result::NOT_FOUND, $found['reason'] );
		}

		$store = $this->results->read( false );
		$res   = $store['doc'];

		if ( ! $res instanceof Results ) {
			return self::unreadable( $store['state'] );
		}

		$entry = $res->central_inspection( $scope['identity'], $found['url'] );
		$now   = $this->context->now();
		$again = $this->targets->resolve( $kind, $id, $set );

		// The identity, the person, the right and the object's public address are judged again after the row and the clock were read: nothing of a changed target is returned.
		if ( ! $this->still( $user, $scope ) || ! $this->authority->may_read_object( $user, $kind, $id ) || ! $again['ok'] || $again['url'] !== $found['url'] ) {
			return Answer::no( Result::STALE, 'target_changed' );
		}

		// An entry is for the exact object that was asked for: another object that shares (or reused) the same address is never returned under this object's label.
		if ( null === $entry || array(
			'kind' => $kind,
			'id'   => $id,
		) !== $entry['object'] ) {
			return Answer::no( Result::NOT_FOUND, 'not_stored' );
		}

		return Answer::ok( array( 'inspection' => Views::central_inspection( $entry, $found['label'], $now ) ) );
	}

	/**
	 * A page of the stored central inspections of the current identity, newest fetched first.
	 *
	 * @param int $user The person.
	 * @param int $page The page, from 1.
	 */
	public function inspection_list( int $user, int $page ): Answer {
		$rows = $this->inspection_rows( $user, Limits::PAGE_ROWS, max( 0, $page - 1 ) * Limits::PAGE_ROWS, false );

		return $rows instanceof Answer ? $rows : Answer::ok(
			array(
				'page'     => max( 1, $page ),
				'rows'     => $rows['rows'],
				'total'    => $rows['seen'],
				'per_page' => Limits::PAGE_ROWS,
			)
		);
	}

	/**
	 * The stored central inspections of POSTS of the current identity, by post ID (the counterpart of Management::inspection_posts()): the same rows as the list (the person's right on each object, the object still
	 * public at the inspected address, the identity and the person judged again after the row was read), filtered to the posts that are asked for, or to every stored post when no IDs are given.
	 *
	 * @param int            $user The person.
	 * @param list<int>|null $ids  The post IDs, null for every stored post.
	 */
	public function inspection_posts( int $user, ?array $ids ): Answer {
		$rows = $this->inspection_rows( $user, Limits::MAX_CENTRAL_INSPECTIONS, 0, false );

		if ( $rows instanceof Answer ) {
			return $rows;
		}

		$posts = array();

		foreach ( $rows['rows'] as $row ) {
			$id = $row['object']['id'];

			if ( 'post' === $row['object']['kind'] && ( null === $ids || in_array( $id, $ids, true ) ) && ! isset( $posts[ $id ] ) ) {
				$posts[ $id ] = $row;
			}
		}

		return Answer::ok( array( 'posts' => $posts ) );
	}

	/**
	 * A bounded export of the stored central inspections of the current identity: at most Limits::MAX_CENTRAL_INSPECTIONS records and Limits::EXPORT_BYTES bytes, with the provider's fetched_at and fresh_until.
	 *
	 * @param int $user The person.
	 */
	public function inspection_export( int $user ): Answer {
		$rows = $this->inspection_rows( $user, Limits::MAX_CENTRAL_INSPECTIONS, 0, true );

		return $rows instanceof Answer ? $rows : Answer::ok(
			array(
				'records'              => $rows['rows'],
				'truncated'            => $rows['cut'],
				'bytes'                => $rows['bytes'],
				'indexed_version_only' => true,
				'backend'              => 'central',
				'note'                 => 'Each record is the version of the page that Google has indexed as the central service fetched it (observed_at is its own fetched_at, fresh_until its freshness limit); it is no live test. A value that is not known is "unknown", never indexed or healthy.',
			)
		);
	}

	/**
	 * The watched items with their newest central snapshot and trend under the current identity.
	 *
	 * @param int $user The person.
	 */
	public function watch_view( int $user ): Answer {
		if ( ! $this->manual( $user ) ) {
			return Answer::no( Result::FORBIDDEN );
		}

		$set = $this->settings( Settings::WATCHLIST );

		if ( $set instanceof Answer ) {
			return $set;
		}

		$list = $this->watchlist->read( false );

		if ( ! $list['doc'] instanceof Watchlist ) {
			return self::unreadable( $list['state'] );
		}

		// The authored items stay listed whatever the connection or the derived history is: a central connection that is not ready, or a history row that cannot be read, shows NO derived figure (never a healthy
		// "no data"), and the answer says which of the two is missing.
		$scope  = $this->scope( $user );
		$read   = $this->history->read( false );
		$hist   = $read['doc'] instanceof History ? $read['doc'] : null;
		$usable = null !== $scope && null !== $hist;
		$why    = null === $scope ? 'central_not_ready' : 'history_unavailable';
		$admin  = $this->authority->may_manage( $user );
		$items  = array();

		foreach ( $list['doc']->items() as $item ) {
			$snaps   = $usable ? $hist->central_snaps( $item->id, $item->scope, $scope['identity'] ) : array();
			$latest  = array() === $snaps ? null : Views::central_snapshot( $snaps[ count( $snaps ) - 1 ], $item->days );
			$trend   = $usable ? Trend::of( self::legacy( $snaps, $item->days ) ) : array_merge(
				Trend::of( array() ),
				array(
					'state'  => 'unavailable',
					'reason' => $why,
				)
			);
			$items[] = Views::item( $item, $trend, count( $snaps ), $latest, $admin );
		}

		// The final guard holds in the offline branch too (no scope): the same current person with the reports right now, else not even the authored list is returned; with a scope the identity is compared as well.
		if ( ! $this->manual( $user ) || ( null !== $scope && ! $this->still( $user, $scope ) ) ) {
			return Answer::no( Result::STALE, 'target_changed' );
		}

		return Answer::ok(
			array(
				'revision'          => $list['doc']->revision(),
				'items'             => $items,
				'identity'          => null === $scope ? 'not_ready' : 'ready',
				'history_available' => null !== $hist,
				'history_state'     => $read['state'],
				'backend'           => 'central',
				'limits'            => array(
					'items'        => Limits::MAX_WATCHED_KEYWORDS,
					'snapshots'    => Limits::MAX_HISTORY_PER_ITEM,
					'history_days' => Limits::HISTORY_DAYS,
				),
			)
		);
	}

	/**
	 * The central snapshots of one watched item, newest first.
	 *
	 * @param int $user  The person.
	 * @param int $id    The id of the item.
	 * @param int $limit The most snapshots.
	 */
	public function watch_history( int $user, int $id, int $limit ): Answer {
		$loaded = $this->watch_data( $user );

		if ( $loaded instanceof Answer ) {
			return $loaded;
		}

		$item = $loaded['list']->item( $id );

		if ( null === $item ) {
			return Answer::no( Result::NOT_FOUND );
		}

		$snaps = array_reverse( $loaded['history']->central_snaps( $item->id, $item->scope, $loaded['scope']['identity'] ) );
		$rows  = array_map( static fn ( array $snap ): array => Views::central_snapshot( $snap, $item->days ), array_slice( $snaps, 0, max( 1, min( Limits::MAX_HISTORY_PER_ITEM, $limit ) ) ) );

		return $this->watch_done(
			$user,
			$loaded,
			array(
				'item'      => $item->id,
				'identity'  => 'ready',
				'backend'   => 'central',
				'snapshots' => $rows,
				'trend'     => Trend::of( self::legacy( array_reverse( $snaps ), $item->days ) ),
			)
		);
	}

	/**
	 * A bounded export of the central snapshots of the watched items under the current identity (Limits::EXPORT_RECORDS records, Limits::EXPORT_BYTES bytes), with the provider's times and the frozen window and lag.
	 *
	 * @param int $user The person.
	 */
	public function watch_export( int $user ): Answer {
		$loaded = $this->watch_data( $user );

		if ( $loaded instanceof Answer ) {
			return $loaded;
		}

		$rows  = array();
		$bytes = 0;
		$cut   = false;

		foreach ( $loaded['list']->items() as $item ) {
			foreach ( $loaded['history']->central_snaps( $item->id, $item->scope, $loaded['scope']['identity'] ) as $snap ) {
				$row  = array(
					'item_id'     => $item->id,
					'query'       => $item->query,
					'page'        => $item->page,
					'device'      => $item->device,
					'country'     => $item->country,
					'search_type' => $item->type,
				) + Views::central_snapshot( $snap, $item->days );
				$size = strlen( (string) wp_json_encode( $row ) );

				if ( count( $rows ) >= Limits::EXPORT_RECORDS || $bytes + $size > Limits::EXPORT_BYTES ) {
					$cut = true;

					break 2;
				}

				$bytes += $size;
				$rows[] = $row;
			}
		}

		return $this->watch_done(
			$user,
			$loaded,
			array(
				'records'   => $rows,
				'truncated' => $cut,
				'bytes'     => $bytes,
				'identity'  => 'ready',
				'backend'   => 'central',
				'note'      => 'Each record is the average position of one query under its scope in one Search Console window (Pacific Time days, with the lag the service used); observed_at is the service\'s own fetched_at; no data is a record with a null position, never 0.',
			)
		);
	}

	/**
	 * The rows of the stored central inspections the person may still see.
	 *
	 * @param int  $user   The person.
	 * @param int  $take   The most rows kept.
	 * @param int  $skip   The rows skipped first.
	 * @param bool $export Whether the rows are flat export records (bounded by bytes) or views.
	 * @return array{rows: list<array<string, mixed>>, seen: int, cut: bool, bytes: int}|Answer
	 */
	private function inspection_rows( int $user, int $take, int $skip, bool $export ): array|Answer {
		if ( ! $this->manual( $user ) ) {
			return Answer::no( Result::FORBIDDEN );
		}

		$set = $this->settings( Settings::INSPECTION );

		if ( $set instanceof Answer ) {
			return $set;
		}

		$scope = $this->scope( $user );

		if ( null === $scope ) {
			return Answer::no( Result::NOT_CONNECTED, 'central_not_ready' );
		}

		$store = $this->results->read( false );
		$res   = $store['doc'];

		if ( ! $res instanceof Results ) {
			return self::unreadable( $store['state'] );
		}

		$now   = $this->context->now();
		$rows  = array();
		$seen  = 0;
		$bytes = 0;
		$cut   = false;

		foreach ( $res->central_inspections( $scope['identity'] ) as $entry ) {
			if ( ! $this->authority->may_read_object( $user, $entry['object']['kind'], $entry['object']['id'] ) ) {
				continue;
			}

			$found = $this->targets->resolve( $entry['object']['kind'], $entry['object']['id'], $set );

			if ( ! $found['ok'] || $found['url'] !== $entry['url'] ) {
				continue;
			}

			++$seen;

			if ( ! $export ) {
				if ( $seen > $skip && count( $rows ) < $take ) {
					$rows[] = Views::central_inspection( $entry, $found['label'], $now );
				}

				continue;
			}

			$r    = $entry['result'];
			$row  = array(
				'object_kind'      => $entry['object']['kind'],
				'object_id'        => $entry['object']['id'],
				'url'              => $entry['url'],
				'observed_at'      => $entry['fetched_at'],
				'fresh_until'      => $entry['fresh_until'],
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

			if ( count( $rows ) >= $take || $bytes + $size > Limits::EXPORT_BYTES ) {
				$cut = true;

				break;
			}

			$bytes += $size;
			$rows[] = $row;
		}

		if ( ! $this->still( $user, $scope ) ) {
			return Answer::no( Result::STALE, 'target_changed' );
		}

		return array(
			'rows'  => $rows,
			'seen'  => $seen,
			'cut'   => $cut,
			'bytes' => $bytes,
		);
	}

	/**
	 * The watchlist and the central history for the current identity, after the rights, the family switch and the identity were checked.
	 *
	 * @param int $user The person.
	 * @return array{list: Watchlist, history: History, state: string, scope: array{identity: array<string, mixed>, property: string}}|Answer
	 */
	private function watch_data( int $user ): array|Answer {
		if ( ! $this->manual( $user ) ) {
			return Answer::no( Result::FORBIDDEN );
		}

		$set = $this->settings( Settings::WATCHLIST );

		if ( $set instanceof Answer ) {
			return $set;
		}

		$list = $this->watchlist->read( false );

		if ( ! $list['doc'] instanceof Watchlist ) {
			return self::unreadable( $list['state'] );
		}

		$scope = $this->scope( $user );

		if ( null === $scope ) {
			return Answer::no( Result::NOT_CONNECTED, 'central_not_ready' );
		}

		$read = $this->history->read( false );

		// An absent row is an empty history (the store gives the empty document); a row that cannot be read is never an empty history: the strict reads (history, export) fail closed.
		if ( ! $read['doc'] instanceof History ) {
			return self::unreadable( $read['state'] );
		}

		return array(
			'list'    => $list['doc'],
			'history' => $read['doc'],
			'state'   => $read['state'],
			'scope'   => $scope,
		);
	}

	/**
	 * The answer of a watch read, after the identity and the right were checked again.
	 *
	 * @param int                  $user   The person.
	 * @param array<string, mixed> $loaded What watch_data() gave.
	 * @param array<string, mixed> $data   The answer data.
	 */
	private function watch_done( int $user, array $loaded, array $data ): Answer {
		return $this->still( $user, $loaded['scope'] ) && $this->authority->may_read( $user ) ? Answer::ok( $data ) : Answer::no( Result::STALE, 'target_changed' );
	}

	/**
	 * Whether the identity of the person is still the one that was read, and the backend is still the central one.
	 *
	 * @param int                                                     $user  The person.
	 * @param array{identity: array<string, mixed>, property: string} $scope The scope that was read.
	 */
	private function still( int $user, array $scope ): bool {
		// The manual guard (current person, reports right now) first, then the identity (scheduled work never reads through here).
		if ( ! $this->manual( $user ) ) {
			return false;
		}

		$now = $this->scope( $user );

		return null !== $now && $now['identity'] === $scope['identity'];
	}

	/**
	 * The settings when they are readable and the family is on, else the answer that says why not. The backend must be central.
	 *
	 * @param string $service Settings::INSPECTION or Settings::WATCHLIST.
	 * @return Settings|Answer
	 */
	private function settings( string $service ): Settings|Answer {
		$read = $this->settings->read( false );
		$set  = $read['doc'];

		if ( ! $set instanceof Settings ) {
			return self::unreadable( $read['state'] );
		}

		if ( ! $set->enabled( $service ) ) {
			return Answer::no( Result::DISABLED );
		}

		return self::CENTRAL === $this->mode( false ) ? $set : Answer::no( Result::BLOCKED, 'backend_changed' );
	}

	/**
	 * The snapshots of a series in the shape the trend of the direct history reads (the provider's fetched_at as the time).
	 *
	 * @param list<array<string, mixed>> $snaps The central snapshots, oldest first.
	 * @param int                        $days  The days of the series' request.
	 * @return list<array<string, mixed>>
	 */
	private static function legacy( array $snaps, int $days ): array {
		return array_map(
			static fn ( array $snap ): array => array(
				't'  => $snap['fa'],
				'i'  => '',
				'ws' => $snap['ws'],
				'we' => $snap['we'],
				'd'  => $days,
				's'  => $snap['s'],
				'c'  => $snap['c'],
				'm'  => $snap['m'],
				'r'  => $snap['r'],
				'p'  => $snap['p'],
				'n'  => $snap['n'],
			),
			$snaps
		);
	}

	/**
	 * The answer for a row that cannot be read.
	 *
	 * @param string $state The state of the store.
	 */
	private static function unreadable( string $state ): Answer {
		return Store::UNAVAILABLE === $state ? Answer::no( Result::FAILED, 'unavailable' ) : Answer::no( Result::BLOCKED, $state );
	}
}
