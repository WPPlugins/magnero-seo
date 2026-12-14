<?php
/**
 * The facts of the SEO audit topic, from the stored audit state.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Notifications;

use MagneroSEO\Domain\Notifications\Limits;
use MagneroSEO\Domain\Notifications\Topic;
use MagneroSEO\Domain\Notifications\TopicFacts;
use MagneroSEO\Infrastructure\WordPress\Analysis\AuditService;

/**
 * Reads what the site audit already stored (its state document: the counts of the last FINISHED run, when it ended, and the site-level findings of that moment) and nothing else. It starts no audit, scans no post,
 * makes no request and writes nothing. Every number is a count the audit itself made; the rule names (the fixed ids of the audit catalog, with the number of posts that break each) are added as numbers named
 * "r_<rule>" so that a message can name the most frequent ones when the level of detail allows; a post, its title or its address is never read.
 *
 * What it can say: UNKNOWN when the stored state cannot be read ("unreadable": damaged or of a newer version) or no run has finished ("never_run"); CURRENT when the last run ended within STALE_AUDIT seconds; STALE when it
 * is older (the numbers are exact for that moment and are said to be old). "complete" is false when the run lacked an input for some posts (no content analysis, no link scan, no complete link graph): the audit counted
 * what it could, and the message says what it could not.
 */
final class AuditFacts {

	/**
	 * Creates the source.
	 *
	 * @param AuditService $audit The audit service (only its stored state is read).
	 */
	public function __construct( private readonly AuditService $audit ) {
	}

	/**
	 * The facts of the topic.
	 *
	 * @param int $now The time.
	 */
	public function __invoke( int $now ): TopicFacts {
		$state = $this->audit->state();

		if ( null === $state ) {
			return TopicFacts::unknown( Topic::SEO_ALERT, 'unreadable', $now );
		}

		$last = $state->last;

		if ( null === $last ) {
			return TopicFacts::unknown( Topic::SEO_ALERT, 'never_run', $now );
		}

		$summary = $last['summary'];
		$totals  = $summary->severity_totals();
		$numbers = array(
			'posts'            => $summary->posts,
			'clean'            => $summary->clean,
			'critical'         => $totals['critical'],
			'warning'          => $totals['warning'],
			'info'             => $totals['info'],
			'ignored'          => $summary->ignored,
			'missing_analysis' => $summary->unavailable['analysis'] ?? 0,
			'missing_links'    => $summary->unavailable['links'] ?? 0,
			'missing_graph'    => $summary->unavailable['graph'] ?? 0,
		);

		foreach ( $summary->rules as $rule => $entry ) {
			$numbers[ 'r_' . $rule ] = $entry['count'];
		}

		$complete = 0 === $numbers['missing_analysis'] && 0 === $numbers['missing_links'] && 0 === $numbers['missing_graph'];

		return TopicFacts::make( Topic::SEO_ALERT, $last['end'], $now, $numbers, array_values( $last['site'] ), $complete, Limits::STALE_AUDIT, $last['id'] );
	}
}
