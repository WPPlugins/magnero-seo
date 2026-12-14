<?php
/**
 * The tools of IndexNow.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\MCP;

use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\IndexNow\Result;
use MagneroSEO\Domain\MCP\Outcome;
use MagneroSEO\Infrastructure\WordPress\IndexNow\Management;

/**
 * Delegates to the IndexNow management, which Services builds lazily the first time a call that passed the Guard needs it (never at boot, never for a
 * refused caller). The management carries its own administrator authorization (the connections permission again, whatever the Guard said), the real
 * revisions of the configuration, the queue and the history (compare-and-swap, STALE otherwise), the lock around the key, the check of each named page
 * against the caller's own right to edit it, and the judge that decides which pages may be announced: the tools add no rule of their own, so the
 * admin screen and the tools cannot disagree. Nothing here returns or logs the key, its reference or the address of the key file (whose name is the
 * key); no tool takes an address.
 */
final class IndexNowHandler implements Handler {

	/**
	 * Creates the handler.
	 *
	 * @param Services $services The services.
	 */
	public function __construct( private readonly Services $services ) {
	}

	/**
	 * Runs one tool.
	 *
	 * @param string               $tool The tool name.
	 * @param array<string, mixed> $args The validated input.
	 * @param bool                 $dry  Whether the call is a dry run.
	 */
	public function call( string $tool, array $args, bool $dry ): Outcome {
		$indexnow = $this->services->indexnow();

		if ( null === $indexnow ) {
			return Outcome::refused( Outcome::UNAVAILABLE );
		}

		$management = $indexnow->management;
		$revision   = isset( $args['expected_revision'] ) ? (int) $args['expected_revision'] : 0;
		$confirmed  = true === ( $args['confirm'] ?? false );

		return match ( $tool ) {
			'indexnow-status' => $this->status( $management ),
			'indexnow-configure' => self::result( $management->configure( array_key_exists( 'enabled', $args ) ? (bool) $args['enabled'] : null, array_key_exists( 'auto', $args ) ? (bool) $args['auto'] : null, $revision ) ),
			'indexnow-key-generate' => self::result( $management->generate_key( $revision ) ),
			'indexnow-key-rotate' => self::result( $management->rotate_key( $revision, $confirmed ) ),
			'indexnow-key-discard' => self::result( $management->discard_key( $revision, $confirmed ) ),
			'indexnow-check-key' => self::result( $management->check_key() ),
			'indexnow-enqueue' => $this->enqueue( $management, $args, $dry ),
			'indexnow-enqueue-scan' => $this->scan( $management, $args, $dry ),
			'indexnow-queue' => $this->queue( $management, $args ),
			'indexnow-history' => $this->history( $management, $args ),
			'indexnow-process' => self::result( $management->process() ),
			'indexnow-retry' => self::result( $management->retry( $revision ) ),
			'indexnow-clear' => self::result( $management->clear( (string) ( $args['what'] ?? '' ), $confirmed, $revision ) ),
			default => Outcome::refused( Outcome::UNAVAILABLE ),
		};
	}

	/**
	 * The state of IndexNow, without the key, its reference or the address of the key file, with the times as UTC text.
	 *
	 * @param Management $management The management.
	 */
	private function status( Management $management ): Outcome {
		$snapshot = $management->snapshot();

		if ( null === $snapshot ) {
			return Outcome::refused( Outcome::FORBIDDEN );
		}

		$queue = $snapshot['queue'];

		if ( null !== $queue['retry'] ) {
			$queue['retry'] = array(
				'attempts' => $queue['retry']['attempts'],
				'next_at'  => Views::time( (int) $queue['retry']['next_at'] ),
				'word'     => $queue['retry']['word'],
			);
		}

		if ( null !== $queue['halt'] ) {
			$queue['halt'] = array(
				'word' => $queue['halt']['word'],
				'at'   => Views::time( (int) $queue['halt']['at'] ),
			);
		}

		$key            = $snapshot['key'];
		$key['made_at'] = Views::time( (int) $key['generated_at'] );

		unset( $key['generated_at'] );

		$history         = $snapshot['history'];
		$history['last'] = null === $history['last'] ? null : self::row( $history['last'] );

		return Outcome::read(
			array(
				'indexnow' => array(
					'enabled'  => $snapshot['enabled'],
					'auto'     => $snapshot['auto'],
					'revision' => $snapshot['revision'],
					'state'    => $snapshot['config_state'],
					'key'      => $key,
					'origin'   => $snapshot['origin'],
					'queue'    => $queue,
					'history'  => $history,
					'schedule' => array(
						'next'      => null === $snapshot['schedule']['next'] ? null : Views::time( (int) $snapshot['schedule']['next'] ),
						'automatic' => $snapshot['schedule']['automatic'],
					),
					'limits'   => $snapshot['limits'],
				),
			)
		);
	}

	/**
	 * Judges and queues the named pages (or only judges them, for a dry run).
	 *
	 * @param Management           $management The management.
	 * @param array<string, mixed> $args       The validated input.
	 * @param bool                 $dry        Whether the call is a dry run.
	 */
	private function enqueue( Management $management, array $args, bool $dry ): Outcome {
		$ids = array();

		foreach ( (array) ( $args['post_ids'] ?? array() ) as $id ) {
			if ( is_int( $id ) ) {
				$ids[] = $id;
			}
		}

		return self::result( $dry ? $management->preview( $ids ) : $management->enqueue( $ids ), $dry, true );
	}

	/**
	 * One step of the walk over the public pages.
	 *
	 * @param Management           $management The management.
	 * @param array<string, mixed> $args       The validated input.
	 * @param bool                 $dry        Whether the call is a dry run.
	 */
	private function scan( Management $management, array $args, bool $dry ): Outcome {
		return self::result( $management->scan( isset( $args['after_id'] ) ? (int) $args['after_id'] : 0, $dry ), $dry, true );
	}

	/**
	 * One page of the queue: the IDs of the pages that wait.
	 *
	 * @param Management           $management The management.
	 * @param array<string, mixed> $args       The validated input.
	 */
	private function queue( Management $management, array $args ): Outcome {
		$page = $management->queue_page( isset( $args['page'] ) ? (int) $args['page'] : 1 );

		return null === $page ? Outcome::refused( Outcome::FORBIDDEN ) : Outcome::read( array( 'queue' => $page ) );
	}

	/**
	 * One page of the history, newest first.
	 *
	 * @param Management           $management The management.
	 * @param array<string, mixed> $args       The validated input.
	 */
	private function history( Management $management, array $args ): Outcome {
		$page = $management->history_page( isset( $args['page'] ) ? (int) $args['page'] : 1 );

		if ( null === $page ) {
			return Outcome::refused( Outcome::FORBIDDEN );
		}

		$page['rows'] = array_map( static fn ( array $row ): array => self::row( $row ), $page['rows'] );

		return Outcome::read( array( 'history' => $page ) );
	}

	/**
	 * One history row with the time as UTC text.
	 *
	 * @param array{t: int, k: string, s: int, n: int, a: int, c: string, o: string} $row The row.
	 * @return array<string, mixed>
	 */
	private static function row( array $row ): array {
		return array(
			'time'       => Views::time( $row['t'] ),
			'result'     => $row['k'],
			'status'     => $row['s'],
			'urls'       => $row['n'],
			'try'        => $row['a'],
			'word'       => $row['c'],
			'started_by' => $row['o'],
		);
	}

	/**
	 * The outcome of a call: counters and fixed words, never a key, an address or a message of another server.
	 *
	 * @param Result $result  What the management answered.
	 * @param bool   $dry     Whether the call was a dry run (a preview is not an attempted write).
	 * @param bool   $counted Whether the number of pages that were queued is what the audit counts (otherwise one record).
	 */
	private static function result( Result $result, bool $dry = false, bool $counted = false ): Outcome {
		$data = array( 'revision' => $result->revision ) + $result->data;

		if ( '' !== $result->detail ) {
			$data['note'] = $result->detail;
		}

		$reason = '' !== $result->detail ? $result->detail : $result->code;

		return match ( $result->code ) {
			Result::OK => $dry ? Outcome::preview( $data ) : Outcome::done( $data, $counted ? (int) ( $result->data['added'] ?? 0 ) : 1 ),
			Result::NOTHING => Outcome::done( $data, 0 ),
			Result::FORBIDDEN => Outcome::refused( Outcome::FORBIDDEN ),
			Result::INVALID => self::invalid( $result->detail ),
			Result::STALE => Outcome::refused( Outcome::STALE, array(), true ),
			Result::BLOCKED, Result::LOCKED => Outcome::refused( Outcome::BLOCKED, array(), true, $reason ),
			Result::BUSY => Outcome::refused( Outcome::BUSY, array(), true ),
			Result::DISABLED, Result::NO_KEY, Result::ORIGIN => Outcome::refused( Outcome::UNAVAILABLE, array(), false, $reason ),
			Result::UNAVAILABLE => Outcome::refused( Outcome::UNAVAILABLE, array(), true, $reason ),
			default => Outcome::refused( Outcome::FAILED, array(), true, $reason ),
		};
	}

	/**
	 * The refusal of an input: the name of the field when the detail names one, a fixed word otherwise.
	 *
	 * @param string $detail The detail word of the answer.
	 */
	private static function invalid( string $detail ): Outcome {
		$field = match ( $detail ) {
			'too_many' => 'post_ids',
			'confirm' => 'confirm',
			'nothing' => 'enabled',
			'what' => 'what',
			'after' => 'after_id',
			default => '',
		};

		return Outcome::refused( Outcome::INVALID, '' === $field ? array() : array( new Issue( $field, 'invalid', 'This field was refused.' ) ), false, '' === $field ? $detail : '' );
	}
}
