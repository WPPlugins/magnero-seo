<?php
/**
 * Gathers the facts of the three topics.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Notifications;

use MagneroSEO\Domain\Notifications\Facts;
use MagneroSEO\Domain\Notifications\FactsSource;
use MagneroSEO\Domain\Notifications\Topic;
use MagneroSEO\Domain\Notifications\TopicFacts;
use Throwable;

/**
 * The FactsSource of the site: one callable per topic, each of which takes the time and answers the TopicFacts of its topic (AuditFacts, SitemapFacts and NotFoundFacts are such callables). A source that is not given,
 * answers anything else than TopicFacts of its own topic, or throws, is UNKNOWN for its topic ("not_measured" when it is not given, "unreadable" otherwise): a failing source never takes the others with it and never turns
 * into a number. Reading is read-only: no source makes a request, writes, schedules or runs anything.
 */
final class FactsReader implements FactsSource {

	/**
	 * Creates the reader.
	 *
	 * @param array<string, callable> $sources The sources by topic (a topic without one is unknown).
	 *
	 * @phpstan-param array<string, callable(int): TopicFacts> $sources
	 */
	public function __construct( private readonly array $sources ) {
	}

	/**
	 * The facts of every topic as they are now.
	 *
	 * @param int $now The Unix time of the measurement.
	 */
	public function read( int $now ): Facts {
		$given = array();

		foreach ( Topic::all() as $topic ) {
			$source = $this->sources[ $topic ] ?? null;

			if ( null === $source ) {
				$given[] = TopicFacts::unknown( $topic, 'not_measured', $now );

				continue;
			}

			try {
				$facts = $source( $now );
			} catch ( Throwable ) {
				$facts = null;
			}

			$given[] = $facts instanceof TopicFacts && $facts->topic === $topic ? $facts : TopicFacts::unknown( $topic, 'unreadable', $now );
		}

		return Facts::of( $given, $now );
	}
}
