<?php
/**
 * Runs one outward step of the Google tools from the first look at the rights to the stored result.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analytics\GoogleTools;

use MagneroSEO\Domain\Analytics\GoogleTools\History;
use MagneroSEO\Domain\Analytics\GoogleTools\Identity;
use MagneroSEO\Domain\Analytics\GoogleTools\Limits;
use MagneroSEO\Domain\Analytics\GoogleTools\PageSpeedRequest;
use MagneroSEO\Domain\Analytics\GoogleTools\Results;
use MagneroSEO\Domain\Analytics\GoogleTools\UrlPolicy;
use MagneroSEO\Domain\Analytics\GoogleTools\WatchQuery;
use MagneroSEO\Domain\Connections\Result;
use MagneroSEO\Infrastructure\WordPress\Connections\AccessTokens;
use MagneroSEO\Infrastructure\WordPress\Connections\Context;
use MagneroSEO\Infrastructure\WordPress\Connections\GoogleClient;

/**
 * One unit of work, the same code for a person clicking, a tool and the schedule. The course of a unit (each look is the Boundary, read fresh):
 *
 *  1. the first look: rights of the actor, the switch of the family and of the connections module, the connection and its identity (for a queued unit: the very identity the job was made under),
 *     the object and its address (judged again), the key for PageSpeed. Any refusal is final for this unit ("skipped") and nothing was sent;
 *  2. the local budget of the endpoint is counted BEFORE anything leaves (a budget that is spent, or a cooldown after a provider problem, ends the unit as "wait" with the time it may be tried again;
 *     nothing was sent and no try is lost);
 *  3. the token (Search Console work): the look is made again IMMEDIATELY BEFORE it, right after the budget was counted (the count is a hookable compare-and-swap that can take time): a unit that was
 *     cancelled, or whose rights, switch, connection or property changed meanwhile, gets no token, sends nothing and is not attempted (the count stays spent). Then AccessTokens::token_for() with the
 *     identity of this very connection, so a token of another connection is never used and a grant that is not the same target is refused; the PageSpeed key is the one typed credential, opened only
 *     while it is paired with the settings (no token step, and its look comes right after the budget count). From the token step on the unit counts as attempted (the logical hand-over, not the
 *     proof of a request);
 *  4. the last look before the request leaves (for PageSpeed the key is proved too, so a replaced key is never sent), and then the request: a fixed address, a typed request, a bounded answer, no
 *     redirect followed. The key is proved against what the first look OPENED, not against the pair that stands now: the binding of the settings, the encryption key and the exact bytes of the sealed
 *     row (KeyStore::proves()), so a row written again, with another secret or with the very same one, is another key and the secret that was opened never reaches the transport;
 *  5. the look when the answer is back, and for PageSpeed the key is proved to be still the one it was opened with (the same pin): a person who lost a right, a switch turned off, a connection made again, another
 *     property, a replaced key or a post that is no longer public ends the unit as "skipped" and the answer is stored nowhere and shown to nobody;
 *  6. the answer is accepted (the cooldown of the endpoint is cleared, the clock is read, for PageSpeed the address it ended on is judged), and then the look is made ONCE MORE, as the very last thing
 *     before the write: those steps are hookable and can take time, and a look that was true before them is not the look of the moment of the write;
 *  7. the result is stored, by ONE compare-and-swap of its own row, with nothing read from the queue, a clock or a hook inside it (the callback of the store is pure and may be repeated); what the
 *     write proves is said ("written": yes, no or uncertain; not stored is said, never hidden). A Search Console result (URL Inspection, the watched keyword) is published under the PUBLICATION EPOCH of its
 *     row: the epoch is read right BEFORE the last look of step 6 and the write is accepted only while the row still has exactly it (Results::publish_inspection(), History::publish_snapshot(), through
 *     Store::guarded()). The cleanup of a disconnected grant removes the grant's entries and raises the epoch in the same document, so a write that comes after that cleanup is REFUSED by the row itself and
 *     ends as FAILED with the word "not_stored_fenced" (written "no", no view, never "unchanged" and never a success), whatever pause lay between the last look and the write; a write that came first is removed
 *     by the cleanup. A refused unit is not asked again of Google by anything here, and a request that has already left cannot be recalled. PageSpeed is not bound to an authorization and is not guarded;
 *  8. the look is made once more, right after the write and before the result is returned: the caller is handed a view only if everything still holds.
 *
 * A queued unit also carries a PERMIT (Permit): the token of the run, the job, the unit, the try that its mark counted and the actor, kind, origin and identity of its job as the queue document held
 * them at that mark. "Look" above is then two things, in this order: the Boundary read fresh and the permit proved against the queue document read fresh (Queue::authorizes(): the run still owns an
 * unexpired lease, the job exists and is not cancelled or finished, it is the same job, the unit is still sending and is still the very try this run counted). The permit is proved before the budget is
 * counted (a unit the queue no longer wants costs no count), again right after the count and immediately before the token is asked for (Search Console work; nothing is handed to the token service
 * for a unit that was cancelled in the meantime), again right before the request leaves (a count that was made and a request that was then not sent stays counted, so the local budget errs on the side of
 * fewer requests), when the answer is back, as the last thing before the write and right after it. A single call that
 * nobody queued has no permit and is judged by the Boundary alone, exactly as before. An unreadable, newer, damaged or missing queue document permits nothing: before the request leaves the unit waits
 * a minute with its try given back, after it the answer is discarded.
 *
 * What these checks are, and are not. The queue row and the row of the result are two rows: no step here makes a check and the write after it one atomic action, and a write and the settling of the unit
 * are not atomic either. What stays open is named: (a) between the last look and the write of step 7 (a cancel or a lease that runs out in that gap still lets the write happen; the same look right after
 * the write then withholds the view and fails the unit, but the row stays; a DISCONNECT in that gap is the one change the row itself decides, by the publication epoch, so a Search Console result of a
 * disconnected grant is either removed by the cleanup or refused, never left behind by a late write once the cleanup of its row has been made); (b) between the write and the look of step 8 (the same); (c) a request that has left cannot be recalled, and its answer can
 * only be discarded; (d) between the look before the token and the work of the token service itself (when the stored access token is no longer valid the token service refreshes it, a request of its own
 * to Google under a lock that cannot be recalled; the look after it, before the data request, still stops the data request). A result that was written and whose look after the write failed is NOT hidden or called "nothing stored": the unit ends as FAILED with a word that says "stored_" (proved written)
 * or "maybe_stored_" (the write failed in a way that does not say whether the row changed), no view is returned, and the row stays as it is: the results and the history have no way to remove one
 * entry again without taking the whole series or kind (and a concurrent result is never removed), so this class does not try. A reader that is entitled under the identity that is current sees such a row;
 * one whose identity changed does not.
 *
 * The provider's answers are told apart: a verdict that says a page is not indexed is a RESULT; a quota answer, a service problem, a rejected request, an answer this build cannot read and a key the
 * provider refuses are FAILURES with their own fixed word, and the first two set a cooldown of the endpoint (the Retry-After of the provider is honoured within its cap; that is a fact about the
 * endpoint and is not fenced by the lease of a run). Nothing here repeats a request by itself: a retry is the queue's decision, with its own try count and its growing wait. Once sent, a request cannot
 * be recalled; nothing here claims atomicity or exactly-once.
 *
 * What the PageSpeed key can reach is the one request address that carries it (the transport judges it against the allowlist and never follows a redirect); no failure, word, view or stored value holds
 * it. Third-party code that hooks the WordPress HTTP API can see every request that goes through it, this one included: that boundary cannot be sandboxed from here.
 */
final class Runner {

	/**
	 * The outcomes of a unit.
	 */
	public const DONE    = 'done';
	public const RETRY   = 'retry';
	public const FAILED  = 'failed';
	public const SKIPPED = 'skipped';
	public const WAIT    = 'wait';

	/**
	 * Creates the runner.
	 *
	 * @param Boundary     $boundary The conditions, read fresh.
	 * @param Queue        $queue    The queue (the budgets, the cooldowns and the proof of a permit).
	 * @param Store        $results  The store of the results.
	 * @param Store        $history  The store of the history.
	 * @param AccessTokens $tokens   The access tokens of the connections module.
	 * @param GoogleClient $client   The calls to Google.
	 * @param KeyStore     $keys     The PageSpeed key.
	 * @param Targets      $targets  The judge of the objects (for the address that PageSpeed ends on).
	 * @param Context      $context  The request facts.
	 * @phpstan-param Store<Results> $results
	 * @phpstan-param Store<History> $history
	 */
	public function __construct(
		private readonly Boundary $boundary,
		private readonly Queue $queue,
		private readonly Store $results,
		private readonly Store $history,
		private readonly AccessTokens $tokens,
		private readonly GoogleClient $client,
		private readonly KeyStore $keys,
		private readonly Targets $targets,
		private readonly Context $context,
	) {
	}

	/**
	 * One URL Inspection.
	 *
	 * @param int                       $actor  The person whose rights the unit runs under.
	 * @param string                    $kind   "post", "term" or "url".
	 * @param int                       $id     The ID of the object.
	 * @param array<string, mixed>|null $ident  The identity the job was made under, null for a single call.
	 * @param Permit|null               $permit The permit of the queued run for this unit (see the class), null for a single call that is not queued.
	 * @return array{outcome: string, word: string, attempted: bool, retry_after: int, retry_at: int, stored: bool, view: array<string, mixed>|null, written: string}
	 */
	public function inspect( int $actor, string $kind, int $id, ?array $ident, ?Permit $permit = null ): array {
		$first = $this->boundary->inspection( $actor, $kind, $id, $ident );

		if ( '' !== $first['word'] || null === $first['binding'] ) {
			return self::out( self::SKIPPED, '' === $first['word'] ? 'connection_blocked' : $first['word'] );
		}

		$bar = $this->barred( $permit );

		if ( '' !== $bar ) {
			return $this->held_back( $bar, false );
		}

		// The one look the unit keeps asking for: the Boundary read fresh, and then (the last thing before what it guards) the permit against the queue read fresh.
		$gate = function ( string $word ) use ( $actor, $kind, $id, $ident, $first, $permit ): string {
			$look = $this->boundary->inspection( $actor, $kind, $id, $ident );

			if ( ! self::same_inspection( $look, $first ) ) {
				return '' === $look['word'] ? $word : $look['word'];
			}

			return $this->barred( $permit );
		};

		$binding = $first['binding'];
		$scope   = Identity::target( $binding->to_array() );
		$grant   = Identity::grant( $binding->to_array() );
		$now     = $this->context->now();
		$refusal = $this->queue->reserve( Limits::ENDPOINT_INSPECTION, $scope, $now, Limits::INSPECTION_MINUTE, Limits::INSPECTION_DAY );

		if ( null !== $refusal ) {
			return self::out( self::WAIT, $refusal['word'], false, 0, $refusal['retry_at'] );
		}

		// The look made right after the budget was counted (a hookable compare-and-swap that can take time) and right before the token service is handed anything: a unit that was cancelled or whose
		// rights, switch, connection or property changed meanwhile gets no token and sends nothing. The count stays spent (the local budget errs on the side of fewer requests); the unit is not attempted.
		$bar = $gate( 'changed_before_token' );

		if ( '' !== $bar ) {
			return $this->held_back( $bar, false );
		}

		// From here on the unit counts as attempted: the token service has been handed the work.
		$token = $this->tokens->token_for( $binding );

		if ( null === $token['token'] ) {
			return self::token_failure( $token['result'] );
		}

		if ( null === $token['grant'] || ! $token['grant']->same_target( $binding ) ) {
			return self::out( self::SKIPPED, 'identity_changed', true );
		}

		$bar = $gate( 'changed_before_sending' );

		if ( '' !== $bar ) {
			return $this->held_back( $bar, true );
		}

		$call = $this->client->inspect_url( $token['token'], $first['property'], $first['url'] );
		$bar  = $gate( 'changed_while_sending' );

		if ( '' !== $bar ) {
			return self::out( self::SKIPPED, $bar, true );
		}

		$inspection = $call['inspection'];

		if ( null === $inspection ) {
			return $this->provider_failure( $call['result'], $call['retry_after'], Limits::ENDPOINT_INSPECTION, $scope, $now, false );
		}

		$this->queue->warm( Limits::ENDPOINT_INSPECTION, $scope );

		$at     = $this->context->now();
		$object = array(
			'kind' => $kind,
			'id'   => $id,
		);

		// The publication epoch of the row is read BEFORE the last look at the connection, never after it: a cleanup of a disconnected grant raises the epoch in the very document that it removes the
		// grant's results from, only after the configuration lost the connection, so a look that still holds was made before that change and a write that is still allowed finds the epoch it read.
		$epoch = self::epoch_of( $this->results );
		$bar   = $gate( 'changed_before_storing' );

		if ( '' !== $bar ) {
			return self::out( self::SKIPPED, $bar, true );
		}

		// The only write of the unit: nothing is read from the queue, a clock or a hook inside it. It is accepted only while the row still has the epoch that was read; a refusal (a cleanup was made
		// meanwhile) is its own receipt, never "unchanged", and never a stored result.
		$done = $this->results->guarded(
			static fn ( Results $found ): Results|string => $found->publish_inspection( $epoch, $scope, $object, $first['url'], $at, $inspection, $at, $grant )
		);

		if ( Store::REFUSED === $done['status'] ) {
			return self::after_write( 'no', $done['reason'] );
		}

		$written = self::written( $done['status'] );
		$bar     = $gate( 'changed_after_write' );

		if ( '' !== $bar ) {
			return self::after_write( $written, $bar );
		}

		return self::out(
			self::DONE,
			self::write_word( $written ),
			true,
			0,
			0,
			'yes' === $written,
			array(
				'object'      => $object,
				'label'       => $first['label'],
				'url'         => $first['url'],
				'observed_at' => $at,
				'result'      => $inspection->to_array(),
			),
			$written
		);
	}

	/**
	 * One read of a watched keyword.
	 *
	 * @param int                       $actor  The person whose rights the unit runs under.
	 * @param int                       $item   The id of the watched item.
	 * @param array<string, mixed>|null $ident  The identity the job was made under, null for a single call.
	 * @param string                    $origin QueueState::MANUAL or QueueState::SCHEDULE.
	 * @param Permit|null               $permit The permit of the queued run for this unit (see the class), null for a single call that is not queued.
	 * @return array{outcome: string, word: string, attempted: bool, retry_after: int, retry_at: int, stored: bool, view: array<string, mixed>|null, written: string}
	 */
	public function watch( int $actor, int $item, ?array $ident, string $origin, ?Permit $permit = null ): array {
		$first = $this->boundary->watch( $actor, $item, $ident, $origin );

		if ( '' !== $first['word'] || null === $first['binding'] || null === $first['item'] ) {
			return self::out( self::SKIPPED, '' === $first['word'] ? 'connection_blocked' : $first['word'] );
		}

		$bar = $this->barred( $permit );

		if ( '' !== $bar ) {
			return $this->held_back( $bar, false );
		}

		// The one look the unit keeps asking for: the Boundary read fresh, and then (the last thing before what it guards) the permit against the queue read fresh.
		$gate = function ( string $word ) use ( $actor, $item, $ident, $origin, $first, $permit ): string {
			$look = $this->boundary->watch( $actor, $item, $ident, $origin );

			if ( ! self::same_watch( $look, $first ) ) {
				return '' === $look['word'] ? $word : $look['word'];
			}

			return $this->barred( $permit );
		};

		$binding = $first['binding'];
		$watched = $first['item'];
		$scope   = Identity::target( $binding->to_array() );
		$grant   = Identity::grant( $binding->to_array() );
		$now     = $this->context->now();
		$refusal = $this->queue->reserve( Limits::ENDPOINT_SEARCH, $scope, $now, Limits::SEARCH_MINUTE, Limits::SEARCH_DAY );

		if ( null !== $refusal ) {
			return self::out( self::WAIT, $refusal['word'], false, 0, $refusal['retry_at'] );
		}

		// The look made right after the budget was counted (a hookable compare-and-swap that can take time) and right before the token service is handed anything: a unit that was cancelled or whose
		// rights, switch, connection or property changed meanwhile gets no token and sends nothing. The count stays spent (the local budget errs on the side of fewer requests); the unit is not attempted.
		$bar = $gate( 'changed_before_token' );

		if ( '' !== $bar ) {
			return $this->held_back( $bar, false );
		}

		$token = $this->tokens->token_for( $binding );

		if ( null === $token['token'] ) {
			return self::token_failure( $token['result'] );
		}

		if ( null === $token['grant'] || ! $token['grant']->same_target( $binding ) ) {
			return self::out( self::SKIPPED, 'identity_changed', true );
		}

		$bar = $gate( 'changed_before_sending' );

		if ( '' !== $bar ) {
			return $this->held_back( $bar, true );
		}

		$query = WatchQuery::for_item( $watched, $now );
		$call  = $this->client->watch_report( $token['token'], $first['property'], $query );
		$bar   = $gate( 'changed_while_sending' );

		if ( '' !== $bar ) {
			return self::out( self::SKIPPED, $bar, true );
		}

		$observation = $call['observation'];

		if ( null === $observation ) {
			return $this->provider_failure( $call['result'], $call['retry_after'], Limits::ENDPOINT_SEARCH, $scope, $now, false );
		}

		$this->queue->warm( Limits::ENDPOINT_SEARCH, $scope );

		$at       = $this->context->now();
		$snapshot = History::snapshot( $observation, $query, $scope, $at, $grant );

		// The publication epoch of the row is read BEFORE the last look at the connection (see inspect()): the write below is accepted only while the row still has it.
		$epoch = self::epoch_of( $this->history );
		$bar   = $gate( 'changed_before_storing' );

		if ( '' !== $bar ) {
			return self::out( self::SKIPPED, $bar, true );
		}

		// The only write of the unit: nothing is read from the queue, a clock or a hook inside it. A refusal (a cleanup was made meanwhile) is its own receipt, never "unchanged", and never a stored snapshot.
		$done = $this->history->guarded(
			static fn ( History $found ): History|string => $found->publish_snapshot( $epoch, $watched->id, $watched->scope, $snapshot, $at )
		);

		if ( Store::REFUSED === $done['status'] ) {
			return self::after_write( 'no', $done['reason'] );
		}

		$written = self::written( $done['status'] );
		$bar     = $gate( 'changed_after_write' );

		if ( '' !== $bar ) {
			return self::after_write( $written, $bar );
		}

		return self::out(
			self::DONE,
			self::write_word( $written ),
			true,
			0,
			0,
			'yes' === $written,
			array(
				'item'     => $watched->id,
				'snapshot' => $snapshot,
			),
			$written
		);
	}

	/**
	 * One PageSpeed measurement: one object, one strategy, one category.
	 *
	 * @param int                       $actor    The person whose rights the unit runs under.
	 * @param string                    $kind     "post", "term" or "url".
	 * @param int                       $id       The ID of the object.
	 * @param string                    $strategy One of PageSpeedRequest::STRATEGIES.
	 * @param string                    $category One of PageSpeedRequest::CATEGORIES.
	 * @param array<string, mixed>|null $ident    The identity the job was made under, null for a single call.
	 * @param string                    $origin   QueueState::MANUAL or QueueState::SCHEDULE.
	 * @param Permit|null               $permit   The permit of the queued run for this unit (see the class), null for a single call that is not queued.
	 * @return array{outcome: string, word: string, attempted: bool, retry_after: int, retry_at: int, stored: bool, view: array<string, mixed>|null, written: string}
	 */
	public function pagespeed( int $actor, string $kind, int $id, string $strategy, string $category, ?array $ident, string $origin, ?Permit $permit = null ): array {
		$first = $this->boundary->pagespeed( $actor, $kind, $id, $ident, $origin );

		if ( '' !== $first['word'] || null === $first['credential'] || null === $first['settings'] ) {
			return self::out( self::SKIPPED, '' === $first['word'] ? 'key_missing' : $first['word'] );
		}

		$request = PageSpeedRequest::of( $first['url'], $strategy, $category );

		if ( null === $request ) {
			return self::out( self::SKIPPED, 'invalid_url' );
		}

		$bar = $this->barred( $permit );

		if ( '' !== $bar ) {
			return $this->held_back( $bar, false );
		}

		$scope   = $first['target'];
		$now     = $this->context->now();
		$refusal = $this->queue->reserve( Limits::ENDPOINT_PAGESPEED, $scope, $now, Limits::PAGESPEED_MINUTE, Limits::PAGESPEED_DAY );

		if ( null !== $refusal ) {
			return self::out( self::WAIT, $refusal['word'], false, 0, $refusal['retry_at'] );
		}

		// What the key was opened with is pinned: the binding of the settings, the encryption key and the exact bytes of the sealed row of the first look. A row that is written again (another secret, or the
		// very same one sealed once more) is another row, and the secret that was opened is neither sent nor its answer stored, whatever pairs with the settings now.
		$pin = array(
			'credential' => $first['credential'],
			'key_id'     => $first['key_id'],
			'binding'    => $first['binding'],
			'raw'        => $first['raw'],
		);

		// The one look the unit keeps asking for: the Boundary read fresh, the key proved to be still the one that was opened (the pin), and then (the last thing before what it guards) the permit against the
		// queue read fresh. Before the request leaves the key is proved too, so a key that was replaced is never sent.
		$gate = function ( string $word ) use ( $actor, $kind, $id, $ident, $origin, $first, $pin, $permit ): string {
			$look = $this->boundary->pagespeed( $actor, $kind, $id, $ident, $origin );

			if ( ! self::same_pagespeed( $look, $first ) || null === $look['settings'] || ! $this->keys->proves( $look['settings'], $pin ) ) {
				return '' === $look['word'] ? $word : $look['word'];
			}

			return $this->barred( $permit );
		};

		$bar = $gate( 'changed_before_sending' );

		if ( '' !== $bar ) {
			return $this->held_back( $bar, true );
		}

		$call = $this->client->pagespeed( $first['credential']->secret(), $request );
		$bar  = $gate( 'changed_while_sending' );

		if ( '' !== $bar ) {
			return self::out( self::SKIPPED, $bar, true );
		}

		$measurement = $call['measurement'];

		if ( null === $measurement ) {
			return $this->provider_failure( $call['result'], $call['retry_after'], Limits::ENDPOINT_PAGESPEED, $scope, $now, true );
		}

		// The address Google says it ended on is judged before anything is accepted: it has to be a public address of this very site, so a redirect can never widen what was measured.
		$final = '' === $measurement->final_url ? null : UrlPolicy::inspect( $measurement->final_url );

		if ( null === $final ) {
			return self::out( self::FAILED, 'final_url_unknown', true );
		}

		if ( ! $final['ok'] || ! UrlPolicy::on_site( $final, $this->targets->home(), $this->targets->places() ) ) {
			return self::out( self::FAILED, 'scope_changed', true );
		}

		$this->queue->warm( Limits::ENDPOINT_PAGESPEED, $scope );

		$at     = $this->context->now();
		$object = array(
			'kind' => $kind,
			'id'   => $id,
		);
		$url    = $first['url'];
		$bar    = $gate( 'changed_before_storing' );

		if ( '' !== $bar ) {
			return self::out( self::SKIPPED, $bar, true );
		}

		// The only write of the unit: nothing is read from the queue, a clock or a hook inside it.
		$done    = $this->results->update(
			static fn ( Results $found ): Results => $found->with_measurement( $scope, $object, $url, $at, $measurement, $at )
		);
		$written = self::written( $done['status'] );
		$bar     = $gate( 'changed_after_write' );

		if ( '' !== $bar ) {
			return self::after_write( $written, $bar );
		}

		return self::out(
			self::DONE,
			self::write_word( $written ),
			true,
			0,
			0,
			'yes' === $written,
			array(
				'object'      => $object,
				'label'       => $first['label'],
				'url'         => $url,
				'observed_at' => $at,
				'result'      => $measurement->to_array(),
			),
			$written
		);
	}

	/**
	 * The outcome of a unit whose provider answer was a failure: the fixed word and what the queue should do. The quota answer and a service problem set the cooldown of the endpoint.
	 *
	 * @param Result $result      The failure.
	 * @param int    $retry_after The seconds the provider asked to wait, 0 for none.
	 * @param string $endpoint    One of the Limits::ENDPOINT constants.
	 * @param string $scope       The scope of the budget and the cooldown.
	 * @param int    $now         The time.
	 * @param bool   $key         Whether the request carried the PageSpeed key (a refused authorization is then a refused key).
	 * @return array{outcome: string, word: string, attempted: bool, retry_after: int, retry_at: int, stored: bool, view: array<string, mixed>|null, written: string}
	 */
	private function provider_failure( Result $result, int $retry_after, string $endpoint, string $scope, int $now, bool $key ): array {
		switch ( $result->code ) {
			case Result::QUOTA:
				$this->queue->cool( $endpoint, $scope, $now, $retry_after, 'quota' );

				return self::out( self::RETRY, 'quota', true, $retry_after );
			case Result::UNAVAILABLE:
				$this->queue->cool( $endpoint, $scope, $now, $retry_after, 'unavailable' );

				return self::out( self::RETRY, 'unavailable', true, $retry_after );
			case Result::AUTH:
				return $key ? self::out( self::FAILED, 'key_rejected', true ) : self::out( self::SKIPPED, 'reauthorize', true );
			case Result::PERMISSION:
				return self::out( self::FAILED, $key ? 'key_rejected' : 'permission', true );
			case Result::NOT_FOUND:
				return self::out( self::FAILED, 'not_found', true );
			case Result::INVALID:
				return self::out( self::FAILED, 'rejected', true );
			case Result::MALFORMED:
				return self::out( self::FAILED, 'malformed', true );
			default:
				return self::out( self::FAILED, 'blocked', true );
		}
	}

	/**
	 * The outcome of a unit whose token could not be had.
	 *
	 * @param Result $result The answer of the token service.
	 * @return array{outcome: string, word: string, attempted: bool, retry_after: int, retry_at: int, stored: bool, view: array<string, mixed>|null, written: string}
	 */
	private static function token_failure( Result $result ): array {
		return match ( $result->code ) {
			Result::AUTH => self::out( self::SKIPPED, 'reauthorize', true ),
			Result::STALE => self::out( self::SKIPPED, 'identity_changed', true ),
			Result::DISABLED => self::out( self::SKIPPED, 'module_off', true ),
			Result::LOCKED => self::out( self::SKIPPED, 'credentials_locked', true ),
			Result::BLOCKED, Result::NOT_CONFIGURED, Result::NOT_CONNECTED, Result::INVALID => self::out( self::SKIPPED, 'connection_blocked', true ),
			Result::BUSY => self::out( self::RETRY, 'busy', true, 30 ),
			Result::UNAVAILABLE, Result::QUOTA => self::out( self::RETRY, 'unavailable', true ),
			default => self::out( self::FAILED, 'token_failed', true ),
		};
	}

	/**
	 * Whether a later look at a URL Inspection is the very work of the first look: it holds, and it is the same address, property and identity.
	 *
	 * @param array{word: string, binding: \MagneroSEO\Domain\Connections\ReportBinding|null, property: string, url: string, label: string} $now   The later look.
	 * @param array{word: string, binding: \MagneroSEO\Domain\Connections\ReportBinding|null, property: string, url: string, label: string} $first The first look.
	 */
	private static function same_inspection( array $now, array $first ): bool {
		return '' === $now['word'] && null !== $now['binding'] && null !== $first['binding'] && $now['binding']->same_target( $first['binding'] ) && $now['property'] === $first['property'] && $now['url'] === $first['url'];
	}

	/**
	 * Whether a later look at a watched keyword is the very work of the first look: it holds, and it is the same item (the same scope) under the same identity.
	 *
	 * @param array{word: string, binding: \MagneroSEO\Domain\Connections\ReportBinding|null, property: string, item: \MagneroSEO\Domain\Analytics\GoogleTools\WatchItem|null} $now   The later look.
	 * @param array{word: string, binding: \MagneroSEO\Domain\Connections\ReportBinding|null, property: string, item: \MagneroSEO\Domain\Analytics\GoogleTools\WatchItem|null} $first The first look.
	 */
	private static function same_watch( array $now, array $first ): bool {
		return '' === $now['word'] && null !== $now['binding'] && null !== $first['binding'] && null !== $now['item'] && null !== $first['item']
			&& $now['binding']->same_target( $first['binding'] ) && $now['property'] === $first['property'] && $now['item']->scope === $first['item']->scope;
	}

	/**
	 * Whether a later look at a PageSpeed measurement is the very work of the first look: it holds, and it is the same address under the same key identity and the same encryption key.
	 *
	 * @param array{word: string, settings: \MagneroSEO\Domain\Analytics\GoogleTools\Settings|null, url: string, label: string, credential: \MagneroSEO\Domain\Connections\ServiceCredential|null, key_id: string, binding: string, raw: string|null, target: string} $now   The later look.
	 * @param array{word: string, settings: \MagneroSEO\Domain\Analytics\GoogleTools\Settings|null, url: string, label: string, credential: \MagneroSEO\Domain\Connections\ServiceCredential|null, key_id: string, binding: string, raw: string|null, target: string} $first The first look.
	 */
	private static function same_pagespeed( array $now, array $first ): bool {
		return '' === $now['word'] && $now['url'] === $first['url'] && $now['target'] === $first['target'] && $now['key_id'] === $first['key_id'];
	}

	/**
	 * Why the unit of a queued run may not go on right now, as the queue says it at this very moment (read fresh, the clock read here); empty when it may, or when the unit is not queued (a single call has
	 * no permit and is judged by the Boundary alone).
	 *
	 * @param Permit|null $permit The permit of the run, null for a single call.
	 */
	private function barred( ?Permit $permit ): string {
		return null === $permit ? '' : $this->queue->authorizes( $permit, $this->context->now() );
	}

	/**
	 * The outcome of a unit that was stopped BEFORE its request left: skipped with the word of the check, except a queue that could not be read (that says nothing of the unit): then it waits a minute
	 * with its try given back (nothing was sent), as it does when the budget cannot be counted.
	 *
	 * @param string $word      The word of the check that failed.
	 * @param bool   $attempted Whether the work was handed to the token step.
	 * @return array{outcome: string, word: string, attempted: bool, retry_after: int, retry_at: int, stored: bool, view: array<string, mixed>|null, written: string}
	 */
	private function held_back( string $word, bool $attempted ): array {
		return Queue::UNREADABLE === $word
			? self::out( self::WAIT, $word, $attempted, 0, $this->context->now() + 60 )
			: self::out( self::SKIPPED, $word, $attempted );
	}

	/**
	 * The publication epoch of the row of the results or of the history, read from the row itself (not from a cache): the number a Search Console publication has to find again when it writes (Results and
	 * History: publish_inspection(), publish_snapshot()). Null when the row cannot be read as a document of this build (absent is an empty document with the epoch 0, never null): a publication that
	 * carries null is refused by the document ("fenced") when the row can be read at the time of the write, and blocked by the store when it cannot.
	 *
	 * @param Store $store The store of the results or of the history.
	 * @phpstan-param Store<Results>|Store<History> $store
	 */
	private static function epoch_of( Store $store ): ?int {
		$doc = $store->read( true )['doc'];

		return $doc instanceof Results || $doc instanceof History ? $doc->epoch() : null;
	}

	/**
	 * What a write of a result proves, from the status of the store: "yes" (the compare-and-swap was applied), "uncertain" (the write failed in a way that does not say whether the row changed) or "no"
	 * (nothing of this unit was written: the document could not be read, the change had nothing to do, or every try lost its race).
	 *
	 * @param string $status A status of Store.
	 */
	private static function written( string $status ): string {
		return match ( $status ) {
			Store::APPLIED => 'yes',
			Store::FAILED => 'uncertain',
			default => 'no',
		};
	}

	/**
	 * The word of a unit whose answer was written (or not): empty for a write that was applied.
	 *
	 * @param string $written "yes", "uncertain" or "no".
	 */
	private static function write_word( string $written ): string {
		return match ( $written ) {
			'yes' => '',
			'uncertain' => 'write_unproven',
			default => 'not_stored',
		};
	}

	/**
	 * The outcome of a unit whose check, made right AFTER its result was written, failed: the result is on its row (or may be: see $written) but it is NOT published to the caller (no view) and the unit
	 * did not succeed. Its word says what the row is ("stored_" or "maybe_stored_", then why), never that nothing was stored, and no word of it is a success word. The unit is failed, not retried: nothing is
	 * asked of Google again.
	 *
	 * @param string $written "yes", "uncertain" or "no" (a write that was not applied is not claimed as stored).
	 * @param string $reason  The word of the check that failed.
	 * @return array{outcome: string, word: string, attempted: bool, retry_after: int, retry_at: int, stored: bool, view: array<string, mixed>|null, written: string}
	 */
	private static function after_write( string $written, string $reason ): array {
		$prefix = match ( $written ) {
			'yes' => 'stored_',
			'uncertain' => 'maybe_stored_',
			default => 'not_stored_',
		};

		return self::out( self::FAILED, substr( $prefix . $reason, 0, 40 ), true, 0, 0, false, null, $written );
	}

	/**
	 * One outcome.
	 *
	 * @param string                    $outcome     One of the outcome constants.
	 * @param string                    $word        The fixed word of what happened, empty for a plain success.
	 * @param bool                      $attempted   Whether the work was handed to the token or the fetch step.
	 * @param int                       $retry_after The seconds the provider asked to wait, 0 for none.
	 * @param int                       $retry_at    The time the unit may be tried again after a local wait, 0 for none.
	 * @param bool                      $stored      Whether the result was written AND the unit succeeded with it (never true for an outcome other than DONE).
	 * @param array<string, mixed>|null $view        What the caller may show.
	 * @param string                    $written     What is known of the row of the result: "no" (nothing of this unit was written), "yes" (written, proved by the compare-and-swap) or "uncertain" (a write was tried and not proved).
	 * @return array{outcome: string, word: string, attempted: bool, retry_after: int, retry_at: int, stored: bool, view: array<string, mixed>|null, written: string}
	 */
	private static function out( string $outcome, string $word, bool $attempted = false, int $retry_after = 0, int $retry_at = 0, bool $stored = false, ?array $view = null, string $written = 'no' ): array {
		return array(
			'outcome'     => $outcome,
			'word'        => $word,
			'attempted'   => $attempted,
			'retry_after' => max( 0, $retry_after ),
			'retry_at'    => max( 0, $retry_at ),
			'stored'      => $stored,
			'view'        => $view,
			'written'     => $written,
		);
	}
}
