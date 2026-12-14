<?php
/**
 * The tools of the link checker.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\MCP;

use MagneroSEO\Domain\Crawler\Result;
use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\MCP\Outcome;
use MagneroSEO\Infrastructure\WordPress\Crawler\Management;

/**
 * Delegates to the one management service of the link checker, which is handed in (never found through a global, a request or an option): the very object
 * the admin screen uses. The management asks WHO is calling for every call (the permission of each operation, and the right to edit the source post of
 * every result or post a call names), carries the real revisions (compare-and-swap, STALE otherwise) and holds every rule; the tools add none of their own,
 * so the screen and the tools cannot disagree. A tool never takes an address, an option name, a query or a file: the answer carries counters, fixed words
 * and the addresses that were already in the content of the site, never a response body, a header or a message of another server.
 *
 * The Guard has already applied the server's switches (read-only mode, dry runs allowed) and the permission of the tool; this class only maps the answers.
 */
final class CrawlerHandler implements Handler {

	/**
	 * Creates the handler.
	 *
	 * @param Management $management The management service of the link checker.
	 */
	public function __construct( private readonly Management $management ) {
	}

	/**
	 * Runs one tool.
	 *
	 * @param string               $tool The tool name.
	 * @param array<string, mixed> $args The validated input.
	 * @param bool                 $dry  Whether the call is a dry run.
	 */
	public function call( string $tool, array $args, bool $dry ): Outcome {
		$revision = isset( $args['expected_revision'] ) && is_int( $args['expected_revision'] ) ? $args['expected_revision'] : 0;

		return match ( $tool ) {
			'crawler-status' => $this->status(),
			'crawler-results' => $this->results( $args ),
			'crawler-configure' => self::result( $this->management->configure( array_key_exists( 'enabled', $args ) ? (bool) $args['enabled'] : null, isset( $args['gap'] ) && is_int( $args['gap'] ) ? $args['gap'] : null, $revision ) ),
			'crawler-start-posts' => self::result( $this->management->start_posts( self::numbers( $args['post_ids'] ?? array() ), $dry ), $dry, 'added' ),
			'crawler-scan-step' => self::result( $this->management->scan_step( isset( $args['after_id'] ) && is_int( $args['after_id'] ) ? $args['after_id'] : 0, $dry ), $dry, 'added' ),
			'crawler-process' => self::result( $this->management->process(), false, 'finished' ),
			'crawler-cancel' => self::result( $this->management->cancel( $revision ) ),
			'crawler-resume' => self::result( $this->management->resume( $revision ) ),
			'crawler-ignore' => self::result( $this->management->ignore( self::texts( $args['ids'] ?? array() ), true, $revision ), false, 'changed' ),
			'crawler-unignore' => self::result( $this->management->ignore( self::texts( $args['ids'] ?? array() ), false, $revision ), false, 'changed' ),
			'crawler-recheck' => self::result( $this->management->recheck( self::texts( $args['ids'] ?? array() ), $dry ), $dry, 'added' ),
			'crawler-clear' => self::result( $this->management->clear( (string) ( $args['what'] ?? '' ), true === ( $args['confirm'] ?? false ), $revision ), false, 'cleared' ),
			'crawler-redirect-create' => $this->redirect( $args, $dry ),
			default => Outcome::refused( Outcome::UNAVAILABLE ),
		};
	}

	/**
	 * The state of the link checker, with the times as UTC text.
	 */
	private function status(): Outcome {
		$snapshot = $this->management->snapshot();

		if ( null === $snapshot ) {
			return Outcome::refused( Outcome::FORBIDDEN );
		}

		$snapshot['schedule']['next'] = null === $snapshot['schedule']['next'] ? null : Views::time( (int) $snapshot['schedule']['next'] );

		if ( isset( $snapshot['queue'] ) && is_array( $snapshot['queue'] ) ) {
			$queue             = $snapshot['queue'];
			$queue['next_due'] = null === $queue['next_due'] ? null : Views::time( (int) $queue['next_due'] );

			if ( is_array( $queue['halt'] ) ) {
				$queue['halt'] = array(
					'word' => $queue['halt']['c'],
					'at'   => Views::time( (int) $queue['halt']['at'] ),
				);
			}

			if ( is_array( $queue['intake'] ) ) {
				$queue['intake']['t'] = Views::time( (int) $queue['intake']['t'] );
			}

			$snapshot['queue'] = $queue;
		}

		return Outcome::read( array( 'crawler' => $snapshot ) );
	}

	/**
	 * One page of the results the caller may see.
	 *
	 * @param array<string, mixed> $args The validated input.
	 */
	private function results( array $args ): Outcome {
		$page = $this->management->results_page(
			isset( $args['page'] ) && is_int( $args['page'] ) ? $args['page'] : 1,
			isset( $args['view'] ) && is_string( $args['view'] ) ? $args['view'] : 'open',
			isset( $args['category'] ) && is_string( $args['category'] ) ? $args['category'] : '',
			isset( $args['post_id'] ) && is_int( $args['post_id'] ) ? $args['post_id'] : 0
		);

		if ( null === $page ) {
			return Outcome::refused( Outcome::FORBIDDEN );
		}

		foreach ( $page['rows'] as $index => $row ) {
			$page['rows'][ $index ]['checked_at'] = Views::time( (int) $row['checked_at'] );
			$page['rows'][ $index ]['next_at']    = null === $row['next_at'] ? null : Views::time( (int) $row['next_at'] );
		}

		return Outcome::read( array( 'results' => $page ) );
	}

	/**
	 * Builds the redirect rule of a broken result (a dry run) or creates it.
	 *
	 * @param array<string, mixed> $args The validated input.
	 * @param bool                 $dry  Whether the call is a dry run.
	 */
	private function redirect( array $args, bool $dry ): Outcome {
		$id     = isset( $args['result_id'] ) && is_string( $args['result_id'] ) ? $args['result_id'] : '';
		$target = isset( $args['target'] ) && is_string( $args['target'] ) ? $args['target'] : '';
		$status = isset( $args['status'] ) && is_int( $args['status'] ) ? $args['status'] : 0;

		$confirmed = true === ( $args['confirm'] ?? false );

		return $dry
			? self::result( $this->management->redirect_preview( $id, $target, $status ), true )
			: self::result( $this->management->redirect_create( $id, $target, $status, $confirmed ) );
	}

	/**
	 * The whole numbers of a list that the validator accepted.
	 *
	 * @param mixed $values The list.
	 * @return list<int>
	 */
	private static function numbers( mixed $values ): array {
		$out = array();

		foreach ( is_array( $values ) ? $values : array() as $value ) {
			if ( is_int( $value ) ) {
				$out[] = $value;
			}
		}

		return $out;
	}

	/**
	 * The texts of a list that the validator accepted.
	 *
	 * @param mixed $values The list.
	 * @return list<string>
	 */
	private static function texts( mixed $values ): array {
		$out = array();

		foreach ( is_array( $values ) ? $values : array() as $value ) {
			if ( is_string( $value ) ) {
				$out[] = $value;
			}
		}

		return $out;
	}

	/**
	 * The outcome of a call: counters and fixed words, never an address a client chose, a body or a message of another server.
	 *
	 * @param Result $result  What the management answered.
	 * @param bool   $dry     Whether the call was a dry run (a preview is not an attempted write).
	 * @param string $counted The counter of the data that the audit counts for the call (otherwise one record).
	 */
	private static function result( Result $result, bool $dry = false, string $counted = '' ): Outcome {
		$data = array( 'revision' => $result->revision ) + $result->data;

		if ( '' !== $result->detail ) {
			$data['note'] = $result->detail;
		}

		$reason = '' !== $result->detail ? $result->detail : $result->code;

		return match ( $result->code ) {
			Result::OK => $dry || 'preview' === $result->detail ? Outcome::preview( $data ) : Outcome::done( $data, '' === $counted ? 1 : (int) ( $result->data[ $counted ] ?? 0 ) ),
			Result::NOTHING => Outcome::done( $data, 0 ),
			Result::FORBIDDEN => Outcome::refused( Outcome::FORBIDDEN ),
			Result::NOT_FOUND => Outcome::refused( Outcome::NOT_FOUND ),
			Result::INVALID => self::invalid( $result->detail ),
			Result::STALE => Outcome::refused( Outcome::STALE, array(), true, $result->detail ),
			Result::BLOCKED => Outcome::refused( Outcome::BLOCKED, array(), true, $reason ),
			Result::BUSY => Outcome::refused( Outcome::BUSY, array(), true ),
			Result::DISABLED, Result::UNAVAILABLE => Outcome::refused( Outcome::UNAVAILABLE, array(), false, $reason ),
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
			'ids' => 'ids',
			'confirm' => 'confirm',
			'nothing' => 'enabled',
			'gap' => 'gap',
			'what' => 'what',
			default => '',
		};

		return Outcome::refused( Outcome::INVALID, '' === $field ? array() : array( new Issue( $field, 'invalid', 'This field was refused.' ) ), false, '' === $field ? $detail : '' );
	}
}
