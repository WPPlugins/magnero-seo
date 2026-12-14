<?php
/**
 * Plain-array views of what the Google tools store, for a screen and for a tool.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analytics\GoogleTools;

use MagneroSEO\Domain\Analytics\GoogleTools\InspectionResult;
use MagneroSEO\Domain\Analytics\GoogleTools\Limits;
use MagneroSEO\Domain\Analytics\GoogleTools\PageSpeedResult;
use MagneroSEO\Domain\Analytics\GoogleTools\WatchItem;

/**
 * Small static builders that copy fixed fields only: a view never holds a stored document as a whole, a key, a token, an identity digest, an option name or the text of an exception. The times
 * are Unix times (a screen and a tool format them in their own way), the texts are the cleaned, cut texts the domain values keep (they are escaped wherever they are printed and are never fetched),
 * and an administrator sees the people (who added an item, whose rights a job runs under) while anybody else does not: that is the whole of the role filter of the projections.
 */
final class Views {

	/**
	 * One stored URL Inspection result with its age. It says what it is: the indexed version Google holds, no live test.
	 *
	 * @param array{key: string, object: array{kind: string, id: int}, url: string, at: int, result: InspectionResult} $entry The stored entry.
	 * @param string                                                                                                   $label The title or name of the object (cleaned), empty when unknown.
	 * @param int                                                                                                      $now   The time.
	 * @return array<string, mixed>
	 */
	public static function inspection( array $entry, string $label, int $now ): array {
		$age = max( 0, $now - $entry['at'] );

		return array(
			'object'               => array(
				'kind'  => $entry['object']['kind'],
				'id'    => $entry['object']['id'],
				'label' => $label,
			),
			'url'                  => $entry['url'],
			'observed_at'          => $entry['at'],
			'age_seconds'          => $age,
			'stale'                => $age >= Limits::INSPECTION_FRESH,
			'indexed_version_only' => true,
			'result'               => $entry['result']->to_array(),
		);
	}

	/**
	 * One stored PageSpeed measurement with its age. The lab result and the field data stay apart inside it; it is one Lighthouse run of one strategy and one category.
	 *
	 * @param array{key: string, object: array{kind: string, id: int}, url: string, at: int, result: PageSpeedResult} $entry The stored entry.
	 * @param string                                                                                                  $label The title or name of the object (cleaned), empty when unknown.
	 * @param int                                                                                                     $now   The time.
	 * @return array<string, mixed>
	 */
	public static function measurement( array $entry, string $label, int $now ): array {
		$age = max( 0, $now - $entry['at'] );

		return array(
			'object'      => array(
				'kind'  => $entry['object']['kind'],
				'id'    => $entry['object']['id'],
				'label' => $label,
			),
			'url'         => $entry['url'],
			'strategy'    => $entry['result']->strategy,
			'category'    => $entry['result']->category,
			'state'       => $entry['result']->state(),
			'observed_at' => $entry['at'],
			'age_seconds' => $age,
			'stale'       => $age >= Limits::PAGESPEED_FRESH,
			'single_run'  => true,
			'result'      => $entry['result']->to_array(),
		);
	}

	/**
	 * One stored CENTRAL inspection as a record: observed_at is the provider's own fetched_at (never a poll time), and whether it is old is judged from the provider's fresh_until (not from the local threshold of
	 * the direct results). No identity, key, permit or operation id is part of it.
	 *
	 * @param array{key: string, object: array{kind: string, id: int}, url: string, operation_id: string, fetched_at: int, fresh_until: int, result: InspectionResult} $entry The entry (Results::central_inspection()).
	 * @param string                                                                                                                                                   $label The label of the object now.
	 * @param int                                                                                                                                                      $now   The time.
	 * @return array<string, mixed>
	 */
	public static function central_inspection( array $entry, string $label, int $now ): array {
		return array(
			'object'               => array(
				'kind'  => $entry['object']['kind'],
				'id'    => $entry['object']['id'],
				'label' => $label,
			),
			'url'                  => $entry['url'],
			'observed_at'          => $entry['fetched_at'],
			'fresh_until'          => $entry['fresh_until'],
			'age_seconds'          => max( 0, $now - $entry['fetched_at'] ),
			'stale'                => $now >= $entry['fresh_until'],
			'indexed_version_only' => true,
			'backend'              => 'central',
			'result'               => $entry['result']->to_array(),
		);
	}

	/**
	 * One stored CENTRAL watch snapshot as a record: the provider's fetched_at and fresh_until, the frozen window with its real lag, and the figures exactly as stored (int, float or null).
	 *
	 * @param array<string, mixed> $snap The snapshot (History::central_snaps()).
	 * @param int                  $days The days of the series' request.
	 * @return array<string, mixed>
	 */
	public static function central_snapshot( array $snap, int $days ): array {
		return array(
			'observed_at'  => $snap['fa'],
			'fresh_until'  => $snap['fu'],
			'window_start' => $snap['ws'],
			'window_end'   => $snap['we'],
			'window_days'  => $days,
			'lag_days'     => $snap['lag'],
			'time_zone'    => 'America/Los_Angeles',
			'state'        => $snap['s'],
			'clicks'       => $snap['c'],
			'impressions'  => $snap['m'],
			'ctr'          => $snap['r'],
			'position'     => $snap['p'],
			'notes'        => $snap['n'],
			'backend'      => 'central',
		);
	}

	/**
	 * A snapshot with readable keys.
	 *
	 * @param array<string, mixed> $snap A snapshot of History.
	 * @return array<string, mixed>
	 */
	public static function snapshot( array $snap ): array {
		return array(
			'observed_at'  => $snap['t'],
			'window_start' => $snap['ws'],
			'window_end'   => $snap['we'],
			'window_days'  => $snap['d'],
			'time_zone'    => 'America/Los_Angeles',
			'state'        => $snap['s'],
			'clicks'       => $snap['c'],
			'impressions'  => $snap['m'],
			'ctr'          => $snap['r'],
			'position'     => $snap['p'],
			'notes'        => $snap['n'],
		);
	}

	/**
	 * A watched item with its newest snapshot and its trend.
	 *
	 * @param WatchItem                 $item    The item.
	 * @param array<string, mixed>      $trend   The trend of its snapshots (Trend::of()).
	 * @param int                       $count   The snapshots of the current identity.
	 * @param array<string, mixed>|null $latest  The newest snapshot of the current identity (the view of snapshot()), null for none.
	 * @param bool                      $admin   Whether the person sees who added it.
	 * @return array<string, mixed>
	 */
	public static function item( WatchItem $item, array $trend, int $count, ?array $latest, bool $admin ): array {
		$view = array(
			'id'          => $item->id,
			'query'       => $item->query,
			'page'        => $item->page,
			'device'      => $item->device,
			'country'     => $item->country,
			'search_type' => $item->type,
			'days'        => $item->days,
			'enabled'     => $item->enabled,
			'label'       => $item->label,
			'added_at'    => $item->created_at,
			'snapshots'   => $count,
			'latest'      => $latest,
			'trend'       => $trend,
			'what'        => 'The average position of this query under this scope in the selected Search Console report (Pacific Time days, finalized data), not a live rank.',
		);

		if ( $admin ) {
			$view['added_by'] = $item->created_by;
		}

		return $view;
	}

	/**
	 * A job with its units.
	 *
	 * @param array<string, mixed> $job   The job of the queue.
	 * @param bool                 $admin Whether the person sees whose rights it runs under.
	 * @return array<string, mixed>
	 */
	public static function job( array $job, bool $admin ): array {
		$counts = array(
			'pending'   => 0,
			'sending'   => 0,
			'done'      => 0,
			'failed'    => 0,
			'skipped'   => 0,
			'cancelled' => 0,
		);
		$units  = array();

		foreach ( $job['units'] as $unit ) {
			$counts[ $unit['st'] ] = ( $counts[ $unit['st'] ] ?? 0 ) + 1;
			$units[]               = array(
				'n'        => $unit['n'],
				'state'    => $unit['st'],
				'kind'     => $unit['k'],
				'id'       => $unit['id'],
				'strategy' => $unit['sg'],
				'category' => $unit['cg'],
				'attempts' => $unit['a'],
				'next_at'  => $unit['nx'],
				'word'     => $unit['w'],
			);
		}

		$view = array(
			'id'         => $job['id'],
			'kind'       => $job['kind'],
			'origin'     => $job['origin'],
			'state'      => $job['state'],
			'created_at' => $job['at'],
			'ended_at'   => $job['end'],
			'counts'     => $counts,
			'units'      => $units,
		);

		if ( $admin ) {
			$view['actor'] = $job['actor'];
		}

		return $view;
	}
}
