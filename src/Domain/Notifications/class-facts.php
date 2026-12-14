<?php
/**
 * The facts of every topic, as measured at one moment.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Notifications;

/**
 * One value that holds the TopicFacts of the three topics. A topic the source did not give is UNKNOWN ("not_measured"), never an empty or a zero fact, so a message never says "0" for something that was not
 * looked at.
 */
final class Facts {

	/**
	 * Creates the value; of() is the way in.
	 *
	 * @param array<string, TopicFacts> $topics The facts by topic.
	 */
	private function __construct( private readonly array $topics ) {
	}

	/**
	 * Gathers the facts that a source gave.
	 *
	 * @param array<int, TopicFacts> $given The facts the source gave (a fact of another topic than the three is ignored, and the first of a topic wins).
	 * @param int                    $now   The time of the measurement.
	 *
	 * @phpstan-param list<TopicFacts> $given
	 */
	public static function of( array $given, int $now ): self {
		$topics = array();

		foreach ( $given as $facts ) {
			if ( Topic::is_known( $facts->topic ) && ! isset( $topics[ $facts->topic ] ) ) {
				$topics[ $facts->topic ] = $facts;
			}
		}

		foreach ( Topic::all() as $topic ) {
			$topics[ $topic ] ??= TopicFacts::unknown( $topic, 'not_measured', $now );
		}

		return new self( $topics );
	}

	/**
	 * The facts of one topic.
	 *
	 * @param string $topic The topic.
	 */
	public function get( string $topic ): TopicFacts {
		return $this->topics[ $topic ] ?? TopicFacts::unknown( $topic, 'not_measured', 0 );
	}

	/**
	 * Every topic's facts, in the fixed order of the topics.
	 *
	 * @return array<string, array{topic: string, state: string, source_at: int, measured_at: int, numbers: array<string, int>, codes: list<string>, complete: bool, note: string}>
	 */
	public function to_array(): array {
		$rows = array();

		foreach ( Topic::all() as $topic ) {
			$rows[ $topic ] = $this->get( $topic )->to_array();
		}

		return $rows;
	}
}
