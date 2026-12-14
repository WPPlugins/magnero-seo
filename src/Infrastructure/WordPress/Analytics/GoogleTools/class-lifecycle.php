<?php
/**
 * What the Google tools remove when the Search Console connection they were made under is disconnected.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analytics\GoogleTools;

use MagneroSEO\Domain\Analytics\GoogleTools\History;
use MagneroSEO\Domain\Analytics\GoogleTools\Identity;
use MagneroSEO\Domain\Analytics\GoogleTools\QueueState;
use MagneroSEO\Domain\Analytics\GoogleTools\Results;
use MagneroSEO\Domain\Connections\ReportBinding;
use MagneroSEO\Domain\Connections\Service;

/**
 * The data of the Google tools that is derived from ONE Search Console authorization, and what happens to it when that authorization is disconnected (or discarded with the secret store it
 * lived in, or replaced by a newer consent). It is a holder of the three stored rows that are bound to a connection (the queue, the history and the results), asked by the connections service AFTER the
 * configuration was changed, so the connection is already unusable and nothing new can start under it. It asks nobody, sends nothing, reads no clock of its own and schedules nothing.
 *
 * What it removes, and only that, each part by the pure change of its own document applied by the compare-and-swap of its own store (Store::update(): the change is repeated from a fresh read when
 * it loses a race, and it holds no request, no clock and no other store):
 *
 *  - queue: the waiting units of every active job whose identity has exactly this service, site, client, authorization and scope (QueueState::with_grant_cancelled()), whatever property it was
 *    made for, are cancelled with the word "disconnected"; a run that holds one finds its job closed at its next look and records nothing. The finished and cancelled jobs stay as the bounded,
 *    non-secret record of what happened until their own retention (seven days). A job of PageSpeed and a job of another grant are not touched;
 *  - history: the snapshots of the keyword watchlist that carry this grant (Results/History: the grant identity "g"), and the ones of the older spelling whose target identity is exactly one that
 *    this grant makes for a property it named (History::without_grant_fenced()). The watched items (authored definitions) are never touched;
 *  - results: the URL Inspection results, in the same way (Results::without_grant_fenced()). The PageSpeed measurements are never touched.
 *
 * The publication fence. The history and the results are removed AND their publication epoch is raised in the same document, by the same compare-and-swap, even when the document holds nothing of the
 * grant (a row that was absent is then created, holding only the epoch: an authorized change of the row that the disconnect owns, and the reason a publisher that saw it empty is fenced too). A publisher
 * of a result of this grant reads the epoch of the row before its last look at the connection and publishes only while the row still has it (Results::publish_inspection(), History::publish_snapshot()),
 * so the order is decided by the one row: published first, the entry is removed by this cleanup; published later, the epoch has moved and the publisher is refused with the word "fenced". What
 * this does NOT do: it cannot recall a request to Google that has already left (its answer is discarded, or refused at the publication), it does not stop a publisher that never reads an epoch (the
 * PageSpeed measurements, deliberately, and the reports of the legacy report cache, which have their own store), and an epoch that has reached its bound cannot be raised any more (the part says
 * "exhausted" instead of "ok"). A cleanup of an old grant may fence a publisher of a newer grant that read the same epoch; that publisher is refused (nothing it holds is stored, nothing of the newer
 * grant is removed) and its unit fails without a new request.
 *
 * Every part answers a fixed word (Result::CLEANUP_WORDS), never a value: "ok" is the document without them with the fence raised, "unattributed" is that plus entries that carry no grant identity and
 * cannot be proved to be this grant's (older data) and stay, "newer", "invalid" and "unavailable" are a row that was not written because it is not a document of this build or could not be read (a row
 * that could not be read is never empty, and then the fence is NOT raised), "conflict" is a write that kept losing its race, "failed" is a write that did not end as given, "exhausted" is the fence
 * that cannot be raised. Nothing is reset: no document is replaced by defaults and no unrelated entry is cut, and a newer, damaged or unreadable row is preserved and reported.
 *
 * What this class does NOT do, and says so: the parts are separate writes of separate rows, never one transaction; an answer of "ok" is what each document said at the moment of its own write; and no
 * entry of the older spelling is ever attributed by a guess. The identity it works for is handed to it as plain parts (a captured connection, or the entry of the cleanup record that the connections
 * service wrote BEFORE the change), so the same parts can be repeated at any later time, for exactly that grant and no other, with no help of the configuration that lost it.
 */
final class Lifecycle {

	/**
	 * The word the cancelled work is marked with.
	 */
	public const WORD = 'disconnected';

	/**
	 * The parts this class makes, in the order they are made (the queue first, so that no new unit starts, then the rows that carry the fence).
	 */
	public const PARTS = array( 'queue', 'history', 'results' );

	/**
	 * Creates the holder.
	 *
	 * @param Store $results The store of the results.
	 * @param Store $history The store of the history.
	 * @param Store $queue   The store of the queue.
	 *
	 * @phpstan-param Store<Results> $results
	 * @phpstan-param Store<History> $history
	 * @phpstan-param Store<QueueState> $queue
	 */
	public function __construct(
		private readonly Store $results,
		private readonly Store $history,
		private readonly Store $queue,
	) {
	}

	/**
	 * Removes what one disconnected Search Console grant made, part by part, and says what came of each part. It is called once per grant, after the configuration lost it, and never makes a request.
	 *
	 * @param ReportBinding      $grant      The identity of the connection that was disconnected, from one fresh reading of the configuration taken before it was changed (a Search Console binding without a property).
	 * @param array<int, string> $properties The properties that connection named (the one that was chosen and the ones its list offered), the only way an entry of the older spelling is attributed to it.
	 * @param int                $now        The time.
	 * @return array<string, string> The word of "queue", "history" and "results"; empty for a grant that is not a Search Console grant (a connection of another service owns none of this).
	 *
	 * @phpstan-param list<string> $properties
	 */
	public function release( ReportBinding $grant, array $properties, int $now ): array {
		$parts = array(
			'service'       => $grant->service,
			'site'          => $grant->site,
			'client'        => $grant->client,
			'authorization' => $grant->authorization,
			'scope'         => $grant->scope,
		);

		return $this->release_parts( $parts, Identity::targets( $parts, $properties ), $now );
	}

	/**
	 * The same cleanup for an identity given as plain parts and as the target identities its connection made (the entry of the cleanup record has exactly these), for all the parts or only for the
	 * parts that are asked for (a repeat does not make a part again that is done: a part that is repeated is made again from a fresh read, and the fence of the history and of the results is raised again,
	 * which fences a concurrent publisher again). It reads nothing about the connection: whether the cleanup may be made is the caller's check, made outside every compare-and-swap.
	 *
	 * @param array              $parts   The grant (the parts of a report binding without its property).
	 * @param array<int, string> $targets The target identities the grant made for the properties its connection named (Identity::targets()).
	 * @param int                $now     The time.
	 * @param array<int, string> $only    The parts to make, of self::PARTS; all of them when it is not given.
	 * @return array<string, string> The word of each part that was made; empty for a grant that is not a Search Console grant.
	 *
	 * @phpstan-param array{service: string, site: int, client: string, authorization: string, scope: string} $parts
	 * @phpstan-param list<string> $targets
	 * @phpstan-param list<string> $only
	 */
	public function release_parts( array $parts, array $targets, int $now, array $only = self::PARTS ): array {
		if ( Service::SEARCH_CONSOLE !== $parts['service'] ) {
			return array();
		}

		$wanted = array_values( array_intersect( self::PARTS, $only ) );
		$digest = Identity::grant( $parts );
		$words  = array();

		foreach ( $wanted as $part ) {
			if ( null === $digest ) {
				$words[ $part ] = 'unidentified';

				continue;
			}

			$words[ $part ] = match ( $part ) {
				'queue' => $this->cancel( $parts, $now ),
				'history' => $this->forget_history( $digest, $targets ),
				default => $this->forget_results( $digest, $targets ),
			};
		}

		return $words;
	}

	/**
	 * Cancels the active jobs of the grant.
	 *
	 * @param array $parts The grant.
	 * @param int   $now   The time.
	 *
	 * @phpstan-param array{service: string, site: int, client: string, authorization: string, scope: string} $parts
	 */
	private function cancel( array $parts, int $now ): string {
		$done = $this->queue->update(
			static fn ( QueueState $queue ): ?QueueState => $queue->with_grant_cancelled( $parts, self::WORD, $now )
		);

		return self::word( $done, 0, 'raised' );
	}

	/**
	 * Removes the snapshots of the grant and raises the publication epoch of the history in the same document.
	 *
	 * @param string             $digest  The grant identity.
	 * @param array<int, string> $targets The target identities the grant makes for the properties it named.
	 *
	 * @phpstan-param list<string> $targets
	 */
	private function forget_history( string $digest, array $targets ): string {
		$left  = 0;
		$fence = 'raised';
		$done  = $this->history->update(
			static function ( History $found ) use ( $digest, $targets, &$left, &$fence ): ?History {
				$out   = $found->without_grant_fenced( $digest, $targets );
				$left  = $out['unattributed'];
				$fence = $out['fence'];

				return $out['history'] === $found ? null : $out['history'];
			}
		);

		return self::word( $done, $left, $fence );
	}

	/**
	 * Removes the inspection results of the grant and raises the publication epoch of the results in the same document.
	 *
	 * @param string             $digest  The grant identity.
	 * @param array<int, string> $targets The target identities the grant makes for the properties it named.
	 *
	 * @phpstan-param list<string> $targets
	 */
	private function forget_results( string $digest, array $targets ): string {
		$left  = 0;
		$fence = 'raised';
		$done  = $this->results->update(
			static function ( Results $found ) use ( $digest, $targets, &$left, &$fence ): ?Results {
				$out   = $found->without_grant_fenced( $digest, $targets );
				$left  = $out['unattributed'];
				$fence = $out['fence'];

				return $out['results'] === $found ? null : $out['results'];
			}
		);

		return self::word( $done, $left, $fence );
	}

	/**
	 * The word of one store update: what the stored row said and whether the change was applied. An unchanged row (nothing of the grant in it, with the fence raised, would be a write: unchanged means
	 * the fence cannot be raised, or the queue had nothing of the grant) is "ok" unless the fence is exhausted; a row that could not be used is never empty and never written.
	 *
	 * @param array{status: string, state: string, doc: object|null} $done         What Store::update() answered.
	 * @param int                                                    $unattributed The entries without a grant identity that stay in the document the change was made from.
	 * @param string                                                 $fence        "raised", or "exhausted" when the epoch of the document could not be raised.
	 */
	private static function word( array $done, int $unattributed, string $fence ): string {
		return match ( $done['status'] ) {
			Store::APPLIED, Store::UNCHANGED => 'exhausted' === $fence ? 'exhausted' : ( 0 === $unattributed ? 'ok' : 'unattributed' ),
			Store::BLOCKED => match ( $done['state'] ) {
				Store::NEWER => 'newer',
				Store::INVALID => 'invalid',
				default => 'unavailable',
			},
			Store::CONFLICT => 'conflict',
			default => 'failed',
		};
	}
}
