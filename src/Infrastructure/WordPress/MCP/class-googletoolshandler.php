<?php
/**
 * The tools of URL Inspection, the keyword watchlist and PageSpeed.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\MCP;

use MagneroSEO\Domain\Analytics\GoogleTools\Answer;
use MagneroSEO\Domain\Connections\Result;
use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\MCP\Outcome;
use MagneroSEO\Infrastructure\WordPress\Analytics\GoogleTools\Services as GoogleToolsServices;

/**
 * Delegates to the Google tools facade: the management (settings, stored reads, the watchlist, the configured addresses, the key) and the actions (run, queue, process). The facade is the one the screen and the
 * schedule use: every rule (the rights of the caller and of the object, the switches, the identity of the connection, the judged address, the budgets) lives there, so the tools add no rule of their own and the
 * screen and the tools cannot disagree. This handler holds no credential and no client of Google and asks no token: the key is written through the facade and is never read back, and nothing here returns,
 * logs or keeps it.
 *
 * What an answer means for the audit. A read, a dry run and a refusal before the service was handed the work are never attempted. A write that was handed to a service and ended well is done (with the number of
 * records it touched: the units queued, the units processed, the items changed); a write that was handed to a service and did not end well is a failed attempt and is audited as failed, whatever the reason (a quota
 * answer, a service problem, a refused request, a stale revision after the hand-over). A call that queues work is done when the job was queued, and says nothing about a request: nothing is sent by it. A call
 * that processes the queue is done with the number of units it processed (a processed unit may have sent a request that could not be called back); one that processed nothing is not an attempt. Nothing here claims
 * that a request was received, indexed or measured beyond what the answer of the provider said, and nothing is exactly once.
 *
 * What a failed attempt says about what it left behind. The failure of a call that ran a request (the run of one inspection, the run of the queue) carries a receipt (see refused()): whether the result row was
 * written (yes, no, uncertain) and, for a run, the units it executed and the counters it kept (including the units that ran and that the queue did not record). The data of the failed answer is never handed on
 * beyond that: no result, no object, no address, no property or account, no time, no word of the provider. A run of one inspection whose answer was proved not stored is a PARTIAL success (done, with "written": "no" and
 * "stored": false in its data, and the answer of Google); one whose storing is not known, or whose check right after storing failed, is a FAILURE (a stored result is never reported as "nothing happened").
 */
final class GoogleToolsHandler implements Handler {

	/**
	 * The keys of an answer that hold a Unix time (they are answered as UTC text, null for none).
	 */
	private const TIME_KEYS = array( 'observed_at', 'created_at', 'ended_at', 'added_at', 'next_at', 'until', 'next', 'retry_at', 'at', 'disclosure', 'last_crawl', 'fetched_at', 'analyzed_at', 'fresh_until' );

	/**
	 * Creates the handler.
	 *
	 * @param GoogleToolsServices $tools The Google tools facade.
	 */
	public function __construct( private readonly GoogleToolsServices $tools ) {
	}

	/**
	 * Runs one tool.
	 *
	 * @param string               $tool The tool name.
	 * @param array<string, mixed> $args The validated input.
	 * @param bool                 $dry  Whether the call is a dry run.
	 */
	public function call( string $tool, array $args, bool $dry ): Outcome {
		$management = $this->tools->management;
		$actions    = $this->tools->actions;
		$revision   = isset( $args['expected_revision'] ) ? (int) $args['expected_revision'] : 0;
		$confirm    = true === ( $args['confirm'] ?? false );
		$kind       = isset( $args['kind'] ) ? (string) $args['kind'] : '';
		$id         = isset( $args['id'] ) ? (int) $args['id'] : 0;
		$item       = isset( $args['item_id'] ) ? (int) $args['item_id'] : 0;
		$page       = isset( $args['page'] ) ? (int) $args['page'] : 1;

		return match ( $tool ) {
			'google-tools-status' => $this->status(),
			'google-tools-configure' => $this->write( $management->configure( array_diff_key( $args, array( 'expected_revision' => true ) ), $revision ) ),
			'google-tools-url-add' => $this->write( $management->url_add( (string) ( $args['url'] ?? '' ), $revision ) ),
			'google-tools-url-remove' => $this->write( $management->url_remove( $id, $revision, $confirm ) ),
			'pagespeed-key-save' => $this->write( $management->key_save( (string) ( $args['api_key'] ?? '' ), $revision ) ),
			'pagespeed-key-remove' => $this->write( $management->key_remove( $revision, $confirm ) ),
			'inspection-stored' => $this->read( $management->inspection_stored( $kind, $id ) ),
			'inspection-list' => $this->read( $management->inspection_list( $page ) ),
			'inspection-export' => $this->read( $management->inspection_export() ),
			'inspection-run' => $this->run( $actions->inspect( $kind, $id, $dry ), $dry ),
			'inspection-enqueue' => $this->queued( $actions->enqueue_inspections( self::targets( $args ), $dry ), $dry ),
			'watchlist-list' => $this->read( $management->watchlist_view() ),
			'watchlist-history' => $this->read( $management->watchlist_history( $item, isset( $args['limit'] ) ? (int) $args['limit'] : 20 ) ),
			'watchlist-export' => $this->read( $management->watchlist_export() ),
			'watchlist-add' => $this->write( $management->watch_add( array_intersect_key( $args, array_flip( array( 'query', 'page', 'device', 'country', 'search_type', 'days', 'label' ) ) ), $revision, $dry ), $dry ),
			'watchlist-update' => $this->write( $management->watch_update( $item, array_key_exists( 'enabled', $args ) ? (bool) $args['enabled'] : null, array_key_exists( 'label', $args ) ? (string) $args['label'] : null, $revision ) ),
			'watchlist-remove' => $this->write( $management->watch_remove( $item, $revision, $confirm ) ),
			'watchlist-refresh' => $this->queued( $actions->watch_refresh( $item, $dry ), $dry ),
			'pagespeed-stored' => $this->read( $management->pagespeed_stored( $kind, $id ) ),
			'pagespeed-list' => $this->read( $management->pagespeed_list( $page ) ),
			'pagespeed-run' => $this->queued( $actions->pagespeed_run( $kind, $id, self::words( $args['strategies'] ?? array() ), self::words( $args['categories'] ?? array() ), $dry ), $dry ),
			'google-tools-jobs' => $this->read( $management->jobs( $page ) ),
			'google-tools-process' => $this->processed( $actions->process() ),
			'google-tools-cancel' => $this->write( $management->cancel( isset( $args['job_id'] ) ? (int) $args['job_id'] : 0, $confirm ) ),
			'google-tools-clear' => $this->write( $management->clear( (string) ( $args['what'] ?? '' ), $confirm ) ),
			default => Outcome::refused( Outcome::UNAVAILABLE ),
		};
	}

	/**
	 * The state of the tools, without any key and with the times as UTC text.
	 */
	private function status(): Outcome {
		$snapshot = $this->tools->management->snapshot();

		return null === $snapshot ? Outcome::refused( Outcome::FORBIDDEN ) : Outcome::read( array( 'google_tools' => self::times( $snapshot ) ) );
	}

	/**
	 * A read: the data of the answer, or the reason there is none. A read never attempts anything.
	 *
	 * @param Answer $answer What the facade answered.
	 */
	private function read( Answer $answer ): Outcome {
		return $answer->is_ok() ? Outcome::read( self::times( $answer->data ) ) : self::refused( $answer );
	}

	/**
	 * A write of a setting, the key, an address, the watchlist or a job: done when it was handed to the store and ended well, a preview for a dry run, a read when nothing was handed over.
	 *
	 * @param Answer $answer What the facade answered.
	 * @param bool   $dry    Whether the call was a dry run.
	 */
	private function write( Answer $answer, bool $dry = false ): Outcome {
		if ( ! $answer->is_ok() ) {
			return self::refused( $answer );
		}

		if ( $dry ) {
			return Outcome::preview( self::times( $answer->data ) );
		}

		return $answer->attempted ? Outcome::done( self::times( $answer->data ), 1 ) : Outcome::read( self::times( $answer->data ) );
	}

	/**
	 * A call that runs one request now (or only checks it): done when the unit was handed to the token and fetch steps and ended well, a failed attempt when it was and did not.
	 *
	 * @param Answer $answer What the facade answered.
	 * @param bool   $dry    Whether the call was a dry run.
	 */
	private function run( Answer $answer, bool $dry ): Outcome {
		if ( ! $answer->is_ok() ) {
			return self::refused( $answer );
		}

		return $dry ? Outcome::preview( self::times( $answer->data ) ) : Outcome::done( self::times( $answer->data ), 1 );
	}

	/**
	 * A call that queues work: done with the number of units queued, a preview for a dry run, a read when nothing new was queued (the units were waiting already).
	 *
	 * @param Answer $answer What the facade answered.
	 * @param bool   $dry    Whether the call was a dry run.
	 */
	private function queued( Answer $answer, bool $dry ): Outcome {
		if ( ! $answer->is_ok() ) {
			return self::refused( $answer );
		}

		if ( $dry ) {
			return Outcome::preview( self::times( $answer->data ) );
		}

		return $answer->attempted ? Outcome::done( self::times( $answer->data ), max( 1, (int) ( $answer->data['queued'] ?? 1 ) ) ) : Outcome::read( self::times( $answer->data ) );
	}

	/**
	 * A call that processes the queue: done with the number of units processed, a read when none was.
	 *
	 * @param Answer $answer What the facade answered.
	 */
	private function processed( Answer $answer ): Outcome {
		if ( ! $answer->is_ok() ) {
			return self::refused( $answer );
		}

		return $answer->attempted ? Outcome::done( self::times( $answer->data ), max( 1, (int) ( $answer->data['processed'] ?? 1 ) ) ) : Outcome::read( self::times( $answer->data ) );
	}

	/**
	 * The refusal or the failure of an answer: a fixed status, and the fixed word of the service as the reason; never a value, a key or a message of Google. A failure that was handed to a service is an attempt.
	 *
	 * An attempted failure carries the RECEIPT of the answer (see receipt()): whether a result row was written (yes, no, uncertain) and the units a run executed with its counters, so that "failed" does not read
	 * as "nothing happened" when a row was written, or may have been, or when units ran that the queue did not record. A refusal that was not attempted carries none and reads exactly as before.
	 *
	 * @param Answer $answer What the facade answered.
	 */
	private static function refused( Answer $answer ): Outcome {
		$result  = $answer->result;
		$word    = '' !== $result->detail ? $result->detail : $result->code;
		$receipt = self::receipt( $answer );

		return match ( $result->code ) {
			Result::FORBIDDEN => Outcome::refused( Outcome::FORBIDDEN ),
			Result::INVALID => Outcome::refused( Outcome::INVALID, '' === $result->detail ? array() : array( new Issue( $result->detail, 'invalid', 'This field or object was refused.' ) ) ),
			Result::NOT_FOUND => Outcome::refused( Outcome::NOT_FOUND, array(), false, $word ),
			Result::STALE => Outcome::refused_with_receipt( Outcome::STALE, $answer->attempted, $word, $receipt ),
			Result::BLOCKED, Result::LOCKED, Result::INSECURE => Outcome::refused_with_receipt( Outcome::BLOCKED, $answer->attempted, $word, $receipt ),
			Result::BUSY => Outcome::refused_with_receipt( Outcome::BUSY, $answer->attempted, $word, $receipt ),
			Result::DISABLED, Result::NOT_CONFIGURED, Result::NOT_CONNECTED => Outcome::refused( Outcome::UNAVAILABLE, array(), false, $word ),
			default => Outcome::refused_with_receipt( Outcome::FAILED, $answer->attempted, $word, $receipt ),
		};
	}

	/**
	 * The receipt an attempted failure may carry: ONLY the four closed keys of the answer ("written", "stored", "processed", "counts"), and only when the answer was handed to a service; the rest of the data of the
	 * answer (a result, an object, an address, a property, a time, anything) is never handed on, whatever it holds. Outcome closes the values again (closed words, bounded numbers, known counters).
	 *
	 * @param Answer $answer What the facade answered.
	 * @return array<string, mixed>
	 */
	private static function receipt( Answer $answer ): array {
		if ( ! $answer->attempted ) {
			return array();
		}

		return array_intersect_key( $answer->data, array_flip( array( 'written', 'stored', 'processed', 'counts' ) ) );
	}

	/**
	 * The objects of a bulk call.
	 *
	 * @param array<string, mixed> $args The validated input.
	 * @return list<array{kind: string, id: int}>
	 */
	private static function targets( array $args ): array {
		$list = array();

		foreach ( is_array( $args['targets'] ?? null ) ? $args['targets'] : array() as $target ) {
			if ( is_array( $target ) ) {
				$list[] = array(
					'kind' => (string) ( $target['kind'] ?? '' ),
					'id'   => (int) ( $target['id'] ?? 0 ),
				);
			}
		}

		return $list;
	}

	/**
	 * A list of fixed words.
	 *
	 * @param mixed $value The list.
	 * @return list<string>
	 */
	private static function words( mixed $value ): array {
		return is_array( $value ) ? array_values( array_map( 'strval', $value ) ) : array();
	}

	/**
	 * The data of an answer with its Unix times written as UTC text (null for none), at any depth.
	 *
	 * @param array<array-key, mixed> $data The data.
	 * @return array<array-key, mixed>
	 */
	private static function times( array $data ): array {
		$out = array();

		foreach ( $data as $key => $value ) {
			if ( is_string( $key ) && in_array( $key, self::TIME_KEYS, true ) && ( is_int( $value ) || null === $value ) ) {
				$out[ $key ] = null === $value ? null : Views::time( $value );
			} elseif ( is_array( $value ) ) {
				$out[ $key ] = self::times( $value );
			} else {
				$out[ $key ] = $value;
			}
		}

		return $out;
	}
}
