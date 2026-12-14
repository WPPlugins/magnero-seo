<?php
/**
 * One round of the judge, read so that an unknown answer is never taken for a refusal.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\IndexNow;

use MagneroSEO\Domain\IndexNow\Judge;
use MagneroSEO\Domain\IndexNow\Limits;
use MagneroSEO\Domain\IndexNow\Origin;
use Throwable;

/**
 * The one reader of the answer of the Judge for the queue (Intake) and the run (Worker). It asks the judge once for a bounded list and gives the
 * answer back only when it is the complete, well-formed map the Judge promises: one entry for every ID given and nothing else, each entry exactly an
 * address and a fixed word. Anything else (the judge threw, an ID has no answer, an answer is of another shape, a page could not be read at all) is
 * "unknown" and the whole round is null: an unknown page is never queued, never sent and never counted as refused.
 *
 * It adds no policy: the address is not checked again here (the Origin and the Payload still check it where they always did) and the fixed words of a
 * refusal are not listed, only their form. Pure besides the one call of the judge; no message or value of a failure is kept or passed on.
 */
final class Judgement {

	/**
	 * The fixed word a page that could not be read at all is refused with (Targets): that is not a decision about the page.
	 */
	private const UNREADABLE = 'unreadable';

	/**
	 * Judges one round.
	 *
	 * @param Judge           $judge  The judge of a page.
	 * @param array<int, int> $ids    The IDs: a list of distinct positive whole numbers, at most Limits::JUDGE_BATCH.
	 * @param Origin          $origin The site origin the addresses must be on.
	 * @return array<int, array{url: string|null, reason: string}>|null One answer for every ID given, by ID; null when any answer is unknown.
	 *
	 * @phpstan-param list<int> $ids
	 */
	public static function read( Judge $judge, array $ids, Origin $origin ): ?array {
		if ( ! array_is_list( $ids ) || count( $ids ) > Limits::JUDGE_BATCH ) {
			return null;
		}

		$seen = array();

		foreach ( $ids as $id ) {
			if ( ! is_int( $id ) || $id < 1 || isset( $seen[ $id ] ) ) {
				return null;
			}

			$seen[ $id ] = true;
		}

		if ( array() === $ids ) {
			return array();
		}

		try {
			// The interface returns a native array (a judge that answers anything else throws a TypeError, which is the null above); each entry is still proven one by one below.
			$answers = $judge->check_many( $ids, $origin );
		} catch ( Throwable ) {
			return null;
		}

		if ( count( $answers ) !== count( $ids ) ) {
			return null;
		}

		$read = array();

		foreach ( $ids as $id ) {
			if ( ! array_key_exists( $id, $answers ) ) {
				return null;
			}

			$entry = self::entry( $answers[ $id ] );

			if ( null === $entry ) {
				return null;
			}

			$read[ $id ] = $entry;
		}

		return $read;
	}

	/**
	 * One answer, when it is exactly an address with no reason or no address with a fixed reason that is a decision.
	 *
	 * @param mixed $answer The answer of the judge for one page.
	 * @return array{url: string|null, reason: string}|null
	 */
	private static function entry( mixed $answer ): ?array {
		if ( ! is_array( $answer ) || 2 !== count( $answer ) || ! array_key_exists( 'url', $answer ) || ! array_key_exists( 'reason', $answer ) ) {
			return null;
		}

		$url    = $answer['url'];
		$reason = $answer['reason'];

		if ( ! is_string( $reason ) || ( null !== $url && ! is_string( $url ) ) ) {
			return null;
		}

		if ( null === $url ) {
			return 1 === preg_match( '/\A[a-z0-9_]{1,40}\z/', $reason ) && self::UNREADABLE !== $reason ? array(
				'url'    => null,
				'reason' => $reason,
			) : null;
		}

		return '' !== $url && '' === $reason ? array(
			'url'    => $url,
			'reason' => '',
		) : null;
	}
}
