<?php
/**
 * Builds the plans of the sitemaps, reading a source only when no valid kept list of its windows exists.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\Sitemap;

use InvalidArgumentException;
use MagneroSEO\Domain\Sitemap\CapacityError;
use MagneroSEO\Domain\Sitemap\Limits;
use MagneroSEO\Domain\Sitemap\Plan;
use MagneroSEO\Domain\Sitemap\PlanBuilder;
use MagneroSEO\Domain\Sitemap\PlanStore;
use MagneroSEO\Domain\Sitemap\Source;

/**
 * The one place that decides whether a plan comes from a keeper (a PlanStore) or from a walk of the sources (PlanBuilder). It
 * adds nothing to what a plan is: a plan built here is exactly a plan PlanBuilder would give for the same sources, limits and
 * store, because the windows of a source come from one of two places that give the same value for an unchanged store: a kept
 * list that passed PlanRecord's checks, or a fresh walk. Whether a kept list still describes the store is not decided here; the
 * keeper forgets what it knows changed, and the window renderer refuses a window that is not the planned one.
 *
 * Without a keeper (null) or without a scope text (empty) nothing is kept or asked for: every call is the plan builder's, as it
 * always was. The same holds for a list of sources that is not a list of distinct Source keys: it goes to the plan builder,
 * which refuses it with its own fixed sentence, before anything is asked of the keeper.
 *
 * The index: one source at a time, in the order of the list. A source with a kept list is not read at all; a source without one
 * is walked alone (so a change of one kind of content walks that kind only) and its windows are kept. The windows are then merged
 * into one plan by Plan::create(), which applies the limits of the whole index and measures the real document, so a kept list can
 * never take the index over a limit unnoticed. A child file: the plan of its one source, kept or fresh; $fresh skips the keeper
 * for the read (the caller found that a kept list was stale) and the fresh list is kept again.
 *
 * It reads no setting, request, clock or global, makes no query of its own and keeps nothing between calls: the keeper is the
 * only memory there is, and it is the caller's.
 */
final class CachedPlans {

	/**
	 * The plan of the index over every source.
	 *
	 * @param array<int, mixed> $sources  The sources as a list, in the order of the index (anything else in the list is refused by the plan builder). It is a list, not a one-pass iterator: it may be read twice.
	 * @param string            $home_url The absolute home URL.
	 * @param Limits            $limits   The limits of a child file and of the index.
	 * @param bool              $images   Whether the child files are written for images.
	 * @param int               $batch    The most rows a source is asked to scan in one call, at least 1.
	 * @param bool              $pretty   True for the path form of the URLs, false for the flat query form.
	 * @param PlanStore|null    $store    The keeper of the windows, null for none.
	 * @param string            $scope    The description of the request facts that decide the windows, empty for none.
	 * @throws InvalidArgumentException When the plan builder or the plan refuses the sources or the address.
	 * @throws CapacityError            When the plan does not fit the limits.
	 */
	public static function index( array $sources, string $home_url, Limits $limits, bool $images, int $batch, bool $pretty, ?PlanStore $store, string $scope ): Plan {
		$list = self::distinct( $sources );

		if ( null === $store || '' === $scope || null === $list ) {
			return PlanBuilder::build( $sources, $home_url, $limits, $images, $batch, null, $pretty );
		}

		$windows = array();

		foreach ( $list as [$key, $source] ) {
			$kept = $store->windows( $key, $scope );

			if ( null === $kept ) {
				$kept = self::walk( $source, $key, $home_url, $limits, $images, $batch, $pretty );

				$store->remember( $key, $scope, $kept );
			}

			$windows[ $key ] = $kept;
		}

		return Plan::create( $windows, $home_url, $limits, null, $pretty );
	}

	/**
	 * The plan of one source, for one of its child files.
	 *
	 * @param Source         $source   The source.
	 * @param string         $home_url The absolute home URL.
	 * @param Limits         $limits   The limits of a child file and of the index.
	 * @param bool           $images   Whether the child files are written for images.
	 * @param int            $batch    The most rows the source is asked to scan in one call, at least 1.
	 * @param bool           $pretty   True for the path form of the URLs, false for the flat query form.
	 * @param PlanStore|null $store    The keeper of the windows, null for none.
	 * @param string         $scope    The description of the request facts that decide the windows, empty for none.
	 * @param bool           $fresh    True to skip the keeper for the read: the kept list is known to be stale.
	 * @param bool           $kept     Set to true when the plan was made from a kept list, false when the source was walked.
	 * @throws InvalidArgumentException When the plan builder or the plan refuses the source or the address.
	 * @throws CapacityError            When the plan does not fit the limits.
	 */
	public static function source( Source $source, string $home_url, Limits $limits, bool $images, int $batch, bool $pretty, ?PlanStore $store, string $scope, bool $fresh, bool &$kept ): Plan {
		$kept = false;

		if ( null === $store || '' === $scope ) {
			return PlanBuilder::build( array( $source ), $home_url, $limits, $images, $batch, null, $pretty );
		}

		$key = $source->key();

		$from_kept = $fresh ? null : self::from_kept( $store->windows( $key, $scope ), $key, $home_url, $limits, $pretty );

		if ( null !== $from_kept ) {
			$kept = true;

			return $from_kept;
		}

		$plan = PlanBuilder::build( array( $source ), $home_url, $limits, $images, $batch, null, $pretty );

		$store->remember( $key, $scope, $plan->sources()[ $key ] ?? array() );

		return $plan;
	}

	/**
	 * The sources with their keys, in order, when the list is nothing but Source values with distinct keys; null otherwise (the
	 * plan builder then refuses the list with its own sentence).
	 *
	 * @param array<int, mixed> $sources The candidate sources.
	 * @return list<array{string, Source}>|null
	 */
	private static function distinct( array $sources ): ?array {
		$pairs = array();
		$seen  = array();

		foreach ( $sources as $source ) {
			if ( ! $source instanceof Source ) {
				return null;
			}

			$key = $source->key();

			if ( in_array( $key, $seen, true ) ) {
				return null;
			}

			$seen[]  = $key;
			$pairs[] = array( $key, $source );
		}

		return $pairs;
	}

	/**
	 * The plan of one source made from a kept list, or null when there is no list or it does not make a plan under these limits
	 * (a miss: the caller walks the source).
	 *
	 * @param \MagneroSEO\Domain\Sitemap\Window[]|null $windows  What the keeper gave.
	 * @param string                                   $key      The key of the source.
	 * @param string                                   $home_url The absolute home URL.
	 * @param Limits                                   $limits   The limits of the plan.
	 * @param bool                                     $pretty   True for the path form of the URLs.
	 */
	private static function from_kept( ?array $windows, string $key, string $home_url, Limits $limits, bool $pretty ): ?Plan {
		if ( null === $windows ) {
			return null;
		}

		try {
			return Plan::create( array( $key => $windows ), $home_url, $limits, null, $pretty );
		} catch ( InvalidArgumentException | CapacityError ) {
			return null;
		}
	}

	/**
	 * The windows of one source from a walk of it alone.
	 *
	 * @param Source $source   The source.
	 * @param string $key      Its key.
	 * @param string $home_url The absolute home URL.
	 * @param Limits $limits   The limits of the plan.
	 * @param bool   $images   Whether the child files are written for images.
	 * @param int    $batch    The most rows the source is asked to scan in one call.
	 * @param bool   $pretty   True for the path form of the URLs.
	 * @return \MagneroSEO\Domain\Sitemap\Window[]
	 */
	private static function walk( Source $source, string $key, string $home_url, Limits $limits, bool $images, int $batch, bool $pretty ): array {
		return PlanBuilder::build( array( $source ), $home_url, $limits, $images, $batch, null, $pretty )->sources()[ $key ] ?? array();
	}
}
