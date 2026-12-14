<?php
/**
 * Looks for pages that are noindex and are kept away from crawlers by a robots.txt rule at the same time.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Diagnostics;

use MagneroSEO\Domain\Diagnostics\RobotsReader;
use MagneroSEO\Infrastructure\WordPress\Analysis\AuditService;
use MagneroSEO\Infrastructure\WordPress\ObjectFacts;
use WP_Post;

/**
 * A page that asks not to be indexed (noindex) and is also disallowed in robots.txt cannot be seen by the crawler that would have to read that noindex: the two choices work
 * against each other. This warns about it for a robots.txt text (the one that would be served after a change, or the one that was served), and keeps three answers apart on
 * purpose, because "no conflict found" and "could not look" are not the same thing:
 *
 *  - CONFLICT: at least one noindex page of the sample is kept away from a neutral crawler or from Googlebot by a rule of the text;
 *  - NONE_FOUND: every page of the sample was checked against a text that could be read completely, and none is kept away (this says nothing about the pages outside the sample);
 *  - UNKNOWN: it could not be decided: there is no stored audit to take the noindex pages from yet, no noindex page was found by it, or the text could not be read completely.
 *
 * The sample is the one the LAST STORED audit keeps for the rule "noindex_published" (a few example pages: the stored audit decides indexing with the same resolver as the head, so
 * this class decides nothing itself, and it asks no query of its own). The live audit checks EVERY page it observes against the robots.txt that was really served; this check is the
 * early warning for a text that has not been served yet. Nothing is requested from any server and nothing is written. It never weakens a rule and never says that robots.txt blocks
 * indexing: it only says that a noindex cannot be read where a rule keeps the crawler away.
 */
final class NoindexConflicts {

	public const CONFLICT   = 'conflict';
	public const NONE_FOUND = 'none_found';
	public const UNKNOWN    = 'unknown';

	/**
	 * Creates the scanner.
	 *
	 * @param AuditService $audit The audit service (the example pages of the last stored audit).
	 */
	public function __construct( private readonly AuditService $audit ) {
	}

	/**
	 * What the text says about the noindex pages of the sample.
	 *
	 * @param string $robots The robots.txt text.
	 * @return array{state: string, checked: int, total: int, ids: int[]}
	 */
	public function scan( string $robots ): array {
		$state = $this->audit->state();

		if ( null === $state || null === $state->last ) {
			return self::answer( self::UNKNOWN );
		}

		$entry = $state->last['summary']->rules['noindex_published'] ?? null;

		if ( null === $entry ) {
			return self::answer( self::UNKNOWN );
		}

		$ids       = array();
		$checked   = 0;
		$undecided = false;

		foreach ( $entry['samples'] as $id ) {
			$post = get_post( (int) $id );
			$url  = $post instanceof WP_Post ? ObjectFacts::post_url( $post ) : null;

			if ( null === $url ) {
				continue;
			}

			$path = (string) wp_parse_url( $url, PHP_URL_PATH );
			$qs   = wp_parse_url( $url, PHP_URL_QUERY );
			$kept = RobotsReader::blocked_for( $robots, ( '' === $path ? '/' : $path ) . ( is_string( $qs ) && '' !== $qs ? '?' . $qs : '' ) );

			++$checked;

			if ( true === $kept['any'] || true === $kept['googlebot'] ) {
				$ids[] = (int) $id;
			} elseif ( null === $kept['any'] || null === $kept['googlebot'] ) {
				$undecided = true;
			}
		}

		if ( array() !== $ids ) {
			return self::answer( self::CONFLICT, $checked, $entry['count'], $ids );
		}

		return self::answer( $undecided || 0 === $checked ? self::UNKNOWN : self::NONE_FOUND, $checked, $entry['count'] );
	}

	/**
	 * The answer.
	 *
	 * @param string $state   CONFLICT, NONE_FOUND or UNKNOWN.
	 * @param int    $checked How many pages were checked.
	 * @param int    $total   How many noindex pages the stored audit found in all.
	 * @param int[]  $ids     The pages that are in conflict.
	 * @return array{state: string, checked: int, total: int, ids: int[]}
	 */
	private static function answer( string $state, int $checked = 0, int $total = 0, array $ids = array() ): array {
		return array(
			'state'   => $state,
			'checked' => $checked,
			'total'   => $total,
			'ids'     => $ids,
		);
	}
}
