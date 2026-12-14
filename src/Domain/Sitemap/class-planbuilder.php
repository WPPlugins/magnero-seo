<?php
/**
 * Builds the one sitemap index plan of all sources, reading each source once.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Sitemap;

use InvalidArgumentException;

/**
 * The coordinator that turns a list of sources into ONE Plan in a single pass: every source is read once, from its start,
 * by SourceWalk, its accepted entries are cut into real child file windows by Partition (the exact XmlWriter byte
 * accounting, so the bytes of a window are the bytes of the file), and the windows of all the sources are merged by Plan
 * into the one sitemap index, whose real size XmlWriter measures once more at the end. There is no second query, no count
 * pass and no index snapshot: the windows are what the walk of each source saw at the time of its calls.
 *
 * The sources: an iterable of Source values, read in the order it yields them. The keys of the iterable mean nothing; a
 * source is known by Source::key(), called once, which has to be one of the names of the route layer ("posts:{type}",
 * "taxonomies:{taxonomy}", "users"). A value that is not a Source, a key that Route or Plan would refuse and a key that
 * an earlier source already has (an empty source included) raise an InvalidArgumentException with a fixed sentence that
 * holds no value, BEFORE that source is read. Nothing is replaced, merged, sorted or skipped.
 *
 * The global window limit: Limits::$max_windows counts the child files of ALL the sources together and is kept while the
 * plan is built, not only at its end. Every source is partitioned with the capacity that is left (the limit minus the
 * windows of the sources before it), so a window beyond the limit is refused when it would be opened:
 *  - a window the partition cannot open raises CapacityError::windows() with the global numbers (the windows of the
 *    earlier sources plus the one that is needed, and the global limit), at once: the entries after it, the batches
 *    after it and the sources after it are not read;
 *  - when nothing is left, a source that has no accepted entry is still accepted (it names no child file and keeps its
 *    key), while its first accepted entry raises that same error at once. This is not a partition with a limit of 0
 *    (Limits cannot be 0): the first entry still goes through a partition of one window, so an entry that is refused for
 *    itself (it cannot fit an empty file, it has images that were not declared) is refused for that reason, as it is
 *    everywhere else, before the window it would need is counted.
 * Every other CapacityError (an entry that cannot fit an empty file) and every error a source raises (SourceError, or
 * anything else) reaches the caller as the very same object: the only thing that is not passed on as it is, is the
 * partition's own window error, which is translated into the global one, and nothing is retried. No partial plan is ever
 * returned, and no later source is started.
 *
 * Failure of the finished index: Plan::create() builds the plan from the windows, checks them once more and measures the
 * real index, so an index over Limits::$max_index_bytes is the CapacityError of the writer (INDEX_BYTES), unchanged. A
 * build where no source has an accepted entry (or with no source at all) is a valid plan with 0 child files and 0 bytes,
 * and every source that was given keeps its key, with an empty list.
 *
 * What it holds while it works: the batch that SourceWalk reads, the open window counters of the Partition, the windows
 * built so far (at most Limits::$max_windows of them in all) and the keys of the sources it has seen, which are
 * metadata too: memory is O(sources + windows + batch). It holds no entry, no loc and no document of any source, and it
 * makes no claim of constant memory for an endless iterable of empty sources: there is no ceiling on the number of
 * sources.
 *
 * What it is not: a snapshot. It is a synchronous, complete scan of each source as the store is at the time of each
 * call; it makes no claim about an object that changes while it runs, about time, about asynchronous work or about HTTP.
 * It keeps no static state, no cache and no request state, reads no clock and knows no WordPress and no file: it only
 * calls the sources it is given, and a second build starts from nothing.
 */
final class PlanBuilder {

	/**
	 * Reads every source once and builds the plan of all of them.
	 *
	 * The batch and the address (home URL, token, form) are checked before the first source is asked for, so a bad one
	 * does not start the iterable.
	 *
	 * @param Source[]|\Traversable<mixed, Source> $sources  The sources, in the order of the index.
	 * @param string                               $home_url The absolute home URL, with its port and path as they are.
	 * @param Limits                               $limits   The limits of a child file and of the index, the global window limit included.
	 * @param bool                                 $images   Whether the child files are written for images; only then may an entry carry images.
	 * @param int                                  $batch    The most rows asked of a source in one call, at least 1 (a database batch, not a protocol limit).
	 * @param string|null                          $token    The generation token of the child routes, null for none.
	 * @param bool                                 $pretty   True for the path form of the URLs, false for the flat query form.
	 * @return Plan The plan of all the sources.
	 * @throws InvalidArgumentException When the batch, the home URL or the token is not valid, a value is not a Source, a key is not a source name of the route layer or is used twice, an entry has images that were not declared, or a source yields what a walk cannot take.
	 * @throws CapacityError            When an entry cannot fit an empty file, the child files of all the sources are more than an index may name, or the index is over its byte limit.
	 * @throws SourceError              When a source breaks its contract or fails: the very error it raised.
	 */
	public static function build( iterable $sources, string $home_url, Limits $limits, bool $images = false, int $batch = 500, ?string $token = null, bool $pretty = true ): Plan {
		if ( $batch < 1 ) {
			$error = new InvalidArgumentException( 'A plan is built with batches of at least 1 row.' );

			throw $error;
		}

		Plan::create( array(), $home_url, $limits, $token, $pretty );

		$windows = array();
		$total   = 0;

		foreach ( $sources as $source ) {
			if ( ! $source instanceof Source ) {
				$error = new InvalidArgumentException( 'A plan is built from Source values only.' );

				throw $error;
			}

			$key = self::new_key( $source, $windows, $home_url, $limits, $token, $pretty );
			$own = self::windows_of( $source, $limits, $images, $batch, $total );

			$windows[ $key ] = $own;

			$total += count( $own );
		}

		return Plan::create( $windows, $home_url, $limits, $token, $pretty );
	}

	/**
	 * The key of a source, checked before the source is read: a source name of the route layer that no earlier source has.
	 *
	 * @param Source                  $source   The source.
	 * @param array<string, Window[]> $windows  The sources that were read, by key.
	 * @param string                  $home_url The absolute home URL.
	 * @param Limits                  $limits   The limits.
	 * @param string|null             $token    The generation token, null for none.
	 * @param bool                    $pretty   True for the path form, false for the flat query form.
	 * @throws InvalidArgumentException When the key is not a source name of the route layer or is already used.
	 */
	private static function new_key( Source $source, array $windows, string $home_url, Limits $limits, ?string $token, bool $pretty ): string {
		$key = $source->key();

		Plan::create( array( $key => array() ), $home_url, $limits, $token, $pretty );

		if ( array_key_exists( $key, $windows ) ) {
			$error = new InvalidArgumentException( 'Two sources of a plan cannot have the same key.' );

			throw $error;
		}

		return $key;
	}

	/**
	 * The windows of one source, partitioned with the window capacity that is left, from its first row to its last.
	 *
	 * Two more failures leave this function as they are and are not thrown by it: the partition raises an
	 * InvalidArgumentException when an entry has images that were not declared, and the source raises a SourceError when it
	 * breaks its contract or fails (the very error it raised, passed on by the walk).
	 *
	 * @param Source $source The source, read once by SourceWalk.
	 * @param Limits $limits The limits of the whole plan.
	 * @param bool   $images Whether the child files are written for images.
	 * @param int    $batch  The most rows asked of the source in one call.
	 * @param int    $total  The windows of the sources before this one.
	 * @return Window[] The windows of the source, empty when it has no accepted entry.
	 * @throws CapacityError When an entry cannot fit an empty file or the child files of all the sources outgrow the index.
	 */
	private static function windows_of( Source $source, Limits $limits, bool $images, int $batch, int $total ): array {
		$left      = $limits->max_windows - $total;
		$partition = new Partition( Limits::custom( $limits->max_entries, $limits->max_bytes, max( 1, $left ), $limits->max_index_bytes ), $images );

		foreach ( SourceWalk::entries( $source, 0, PHP_INT_MAX, $batch ) as $entry ) {
			try {
				$partition->add( $entry );
			} catch ( CapacityError $error ) {
				if ( CapacityError::WINDOWS !== $error->reason ) {
					throw $error;
				}

				$whole = CapacityError::windows( $total + $error->needed, $limits->max_windows );

				throw $whole;
			}

			if ( 0 === $left ) {
				$whole = CapacityError::windows( $total + 1, $limits->max_windows );

				throw $whole;
			}
		}

		return $partition->finish();
	}
}
