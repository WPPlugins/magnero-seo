<?php
/**
 * The tools of the notifications.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\MCP;

use Closure;
use MagneroSEO\Domain\Issue;
use MagneroSEO\Domain\MCP\Outcome;
use MagneroSEO\Domain\Notifications\Result;
use MagneroSEO\Infrastructure\WordPress\Notifications\Management;

/**
 * Delegates to the notification management, which the composition hands over as a closure that builds it the first time a call that passed the Guard needs it (never at boot, never for a refused caller). The
 * management carries its own administrator authorization (the connections permission again, whatever the Guard said), the real revisions of the settings, the outbox and the history (compare-and-swap, STALE otherwise),
 * the confirmations of the writes that need one, and the checks at the moment a message is sent: the tools add no rule of their own, so the admin screen and the tools cannot disagree. Nothing here returns or logs a
 * webhook, an address in clear or the text of a message but the one the preview asks for; no tool takes an address of a server, a header or a text.
 */
final class NotificationsHandler implements Handler {

	/**
	 * The counters of a run that are records the call touched.
	 */
	private const SENT = array( 'taken', 'failed', 'unknown', 'skipped', 'retry' );

	/**
	 * Creates the handler.
	 *
	 * @param Closure $management Receives nothing and returns the management of this site, null when the family is not wired.
	 *
	 * @phpstan-param Closure(): (Management|null) $management
	 */
	public function __construct( private readonly Closure $management ) {
	}

	/**
	 * Runs one tool.
	 *
	 * @param string               $tool The tool name.
	 * @param array<string, mixed> $args The validated input.
	 * @param bool                 $dry  Whether the call is a dry run.
	 */
	public function call( string $tool, array $args, bool $dry ): Outcome {
		$management = ( $this->management )();

		if ( null === $management ) {
			return Outcome::refused( Outcome::UNAVAILABLE );
		}

		$revision = isset( $args['expected_revision'] ) ? (int) $args['expected_revision'] : 0;
		$confirm  = true === ( $args['confirm'] ?? false );

		return match ( $tool ) {
			'notifications-status' => $this->status( $management ),
			'notifications-preview' => $this->preview( $management, $args ),
			'notifications-outbox' => $this->outbox( $management, $args ),
			'notifications-history' => $this->history( $management, $args ),
			'notifications-configure' => self::result( $management->configure( self::flag( $args, 'enabled' ), self::flag( $args, 'email_enabled' ), self::flag( $args, 'slack_enabled' ), self::text( $args, 'detail' ), self::whole( $args, 'hour' ), self::whole( $args, 'weekday' ), $revision ) ),
			'notifications-recipient-add' => self::result( $management->recipient_add( (string) ( $args['address'] ?? '' ), $args['topics'] ?? null, (string) ( $args['frequency'] ?? '' ), $confirm, $revision ) ),
			'notifications-recipient-update' => self::result( $management->recipient_update( (string) ( $args['id'] ?? '' ), self::text( $args, 'address' ), $args['topics'] ?? null, self::text( $args, 'frequency' ), $confirm, $revision ) ),
			'notifications-recipient-remove' => self::result( $management->recipient_remove( (string) ( $args['id'] ?? '' ), $confirm, $revision ) ),
			'notifications-slack-configure' => self::result( $management->slack_choices( $args['topics'] ?? null, (string) ( $args['frequency'] ?? '' ), $revision ) ),
			'notifications-slack-remove' => self::result( $management->slack_remove( $confirm, $revision ) ),
			'notifications-schedule' => self::result( $management->schedule( self::text( $args, 'channel' ), (int) ( $args['at'] ?? 0 ), $dry ), $dry, 'planned' ),
			'notifications-cancel' => $confirm ? self::result( $management->cancel( (string) ( $args['delivery'] ?? '' ), $revision ) ) : Outcome::refused( Outcome::INVALID, array( new Issue( 'confirm', 'invalid', 'This field was refused.' ) ) ),
			'notifications-cancel-all' => self::result( $management->cancel_all( $confirm, $revision ), false, 'cancelled' ),
			'notifications-resend' => self::result( $management->resend( (string) ( $args['delivery'] ?? '' ), $confirm, $revision ) ),
			'notifications-lift' => self::result( $management->lift( (string) ( $args['channel'] ?? '' ), $revision ) ),
			'notifications-process' => $confirm ? self::result( $management->process(), false, 'sent' ) : Outcome::refused( Outcome::INVALID, array( new Issue( 'confirm', 'invalid', 'This field was refused.' ) ) ),
			'notifications-clear-history' => self::result( $management->clear_history( $confirm, $revision ) ),
			default => Outcome::refused( Outcome::UNAVAILABLE ),
		};
	}

	/**
	 * The state of the notifications, with the addresses hidden, the webhook never shown and the times as UTC text.
	 *
	 * @param Management $management The management.
	 */
	private function status( Management $management ): Outcome {
		$snapshot = $management->snapshot( true );

		if ( null === $snapshot ) {
			return Outcome::refused( Outcome::FORBIDDEN );
		}

		$facts = array();

		foreach ( (array) ( $snapshot['facts'] ?? array() ) as $topic => $row ) {
			if ( is_array( $row ) ) {
				$facts[ $topic ] = self::facts_row( $row );
			}
		}

		return Outcome::read(
			array(
				'notifications' => array(
					'state'    => $snapshot['state'] ?? '',
					'enabled'  => true === ( $snapshot['enabled'] ?? false ),
					'revision' => (int) ( $snapshot['revision'] ?? 0 ),
					'detail'   => $snapshot['privacy'] ?? '',
					'schedule' => self::with_time( (array) ( $snapshot['schedule'] ?? array() ), 'next' ),
					'email'    => self::email_row( (array) ( $snapshot['email'] ?? array() ) ),
					'slack'    => is_array( $snapshot['slack'] ?? null ) ? self::slack_row( $snapshot['slack'] ) : null,
					'outbox'   => self::with_time( (array) ( $snapshot['outbox'] ?? array() ), 'next_ready_at' ),
					'history'  => self::history_summary( (array) ( $snapshot['history'] ?? array() ) ),
					'facts'    => $facts,
					'limits'   => $snapshot['limits'] ?? array(),
				),
			)
		);
	}

	/**
	 * The messages that would be made now (nothing is sent, planned or written).
	 *
	 * @param Management           $management The management.
	 * @param array<string, mixed> $args       The validated input.
	 */
	private function preview( Management $management, array $args ): Outcome {
		$result = $management->preview( self::text( $args, 'channel' ), self::text( $args, 'to' ), $args['topics'] ?? null );

		if ( ! $result->ok() ) {
			return self::result( $result );
		}

		$data  = $result->data;
		$facts = array();

		foreach ( (array) ( $data['facts'] ?? array() ) as $topic => $row ) {
			if ( is_array( $row ) ) {
				$facts[ $topic ] = self::facts_row( $row );
			}
		}

		$data['facts'] = $facts;

		return Outcome::read( array( 'preview' => $data ) );
	}

	/**
	 * One page of the outbox.
	 *
	 * @param Management           $management The management.
	 * @param array<string, mixed> $args       The validated input.
	 */
	private function outbox( Management $management, array $args ): Outcome {
		$page = $management->outbox_page( isset( $args['page'] ) ? (int) $args['page'] : 1 );

		if ( null === $page ) {
			return Outcome::refused( Outcome::FORBIDDEN );
		}

		$rows = array();

		foreach ( (array) ( $page['rows'] ?? array() ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			foreach ( array( 'due', 'created', 'at', 'sent', 'retry', 'lease_until' ) as $field ) {
				$row = self::with_time( $row, $field );
			}

			$rows[] = $row;
		}

		$page['rows'] = $rows;

		return Outcome::read( array( 'outbox' => $page ) );
	}

	/**
	 * One page of the history.
	 *
	 * @param Management           $management The management.
	 * @param array<string, mixed> $args       The validated input.
	 */
	private function history( Management $management, array $args ): Outcome {
		$page = $management->history_page( isset( $args['page'] ) ? (int) $args['page'] : 1 );

		if ( null === $page ) {
			return Outcome::refused( Outcome::FORBIDDEN );
		}

		$page['rows'] = array_map( static fn ( mixed $row ): array => is_array( $row ) ? self::history_row( $row ) : array(), (array) ( $page['rows'] ?? array() ) );

		return Outcome::read( array( 'history' => $page ) );
	}

	/**
	 * A row with one time field written as UTC text (null for "never").
	 *
	 * @param array<array-key, mixed> $row   The row.
	 * @param string                  $field The field.
	 * @return array<array-key, mixed>
	 */
	private static function with_time( array $row, string $field ): array {
		$row[ $field ] = is_int( $row[ $field ] ?? null ) ? Views::time( $row[ $field ] ) : null;

		return $row;
	}

	/**
	 * The email channel of the snapshot with the confirmation times as UTC text.
	 *
	 * @param array<array-key, mixed> $email The email part of the snapshot.
	 * @return array<array-key, mixed>
	 */
	private static function email_row( array $email ): array {
		$rows = array();

		foreach ( (array) ( $email['recipients'] ?? array() ) as $row ) {
			if ( is_array( $row ) ) {
				$rows[] = self::renamed( self::with_time( $row, 'since' ), 'since', 'confirmed_at' );
			}
		}

		$email['recipients'] = $rows;

		return $email;
	}

	/**
	 * The Slack channel of the snapshot: the choices, the state of the webhook (never the webhook) and the stop, with the times as UTC text.
	 *
	 * @param array<array-key, mixed> $slack The Slack part of the snapshot.
	 * @return array<array-key, mixed>
	 */
	private static function slack_row( array $slack ): array {
		$webhook = (array) ( $slack['webhook'] ?? array() );
		$halt    = is_array( $slack['halt'] ?? null ) ? $slack['halt'] : null;

		return array(
			'on'           => true === ( $slack['on'] ?? false ),
			'topics'       => $slack['topics'] ?? array(),
			'frequency'    => $slack['frequency'] ?? '',
			'rev'          => $slack['rev'] ?? 0,
			'confirmed_at' => is_int( $slack['since'] ?? null ) ? Views::time( $slack['since'] ) : null,
			'webhook'      => array(
				'state'    => (string) ( $webhook['state'] ?? '' ),
				'vault'    => (string) ( $webhook['vault'] ?? '' ),
				'saved_at' => is_int( $webhook['saved_at'] ?? null ) ? Views::time( $webhook['saved_at'] ) : null,
			),
			'halt'         => null === $halt ? null : array(
				'word' => (string) ( $halt['w'] ?? '' ),
				'at'   => is_int( $halt['at'] ?? null ) ? Views::time( $halt['at'] ) : null,
			),
		);
	}

	/**
	 * The history summary of the snapshot with the time of the newest row as UTC text.
	 *
	 * @param array<array-key, mixed> $history The history part of the snapshot.
	 * @return array<array-key, mixed>
	 */
	private static function history_summary( array $history ): array {
		$last = $history['last'] ?? null;

		$history['last'] = is_array( $last ) ? self::history_row( $last ) : null;

		return $history;
	}

	/**
	 * One history row with the time as UTC text and readable names.
	 *
	 * @param array<array-key, mixed> $row The row.
	 * @return array<string, mixed>
	 */
	private static function history_row( array $row ): array {
		return array(
			'time'       => is_int( $row['t'] ?? null ) ? Views::time( $row['t'] ) : null,
			'delivery'   => $row['d'] ?? '',
			'channel'    => $row['c'] ?? '',
			'kind'       => $row['k'] ?? '',
			'state'      => $row['s'] ?? '',
			'word'       => $row['w'] ?? '',
			'try'        => $row['a'] ?? 0,
			'started_by' => $row['o'] ?? '',
		);
	}

	/**
	 * The facts of a topic with the times as UTC text.
	 *
	 * @param array<array-key, mixed> $facts The facts.
	 * @return array<array-key, mixed>
	 */
	private static function facts_row( array $facts ): array {
		$facts['source_time']   = is_int( $facts['source_at'] ?? null ) ? Views::time( $facts['source_at'] ) : null;
		$facts['measured_time'] = is_int( $facts['measured_at'] ?? null ) ? Views::time( $facts['measured_at'] ) : null;

		unset( $facts['source_at'], $facts['measured_at'] );

		return $facts;
	}

	/**
	 * A row with one field written under another name.
	 *
	 * @param array<array-key, mixed> $row  The row.
	 * @param string                  $from The field.
	 * @param string                  $to   The new name.
	 * @return array<array-key, mixed>
	 */
	private static function renamed( array $row, string $from, string $to ): array {
		$row[ $to ] = $row[ $from ] ?? null;

		unset( $row[ $from ] );

		return $row;
	}

	/**
	 * A boolean argument, null when it was not given.
	 *
	 * @param array<string, mixed> $args The input.
	 * @param string               $name The field.
	 */
	private static function flag( array $args, string $name ): ?bool {
		return array_key_exists( $name, $args ) && is_bool( $args[ $name ] ) ? $args[ $name ] : null;
	}

	/**
	 * A text argument, null when it was not given.
	 *
	 * @param array<string, mixed> $args The input.
	 * @param string               $name The field.
	 */
	private static function text( array $args, string $name ): ?string {
		return array_key_exists( $name, $args ) && is_string( $args[ $name ] ) ? $args[ $name ] : null;
	}

	/**
	 * A whole number argument, null when it was not given.
	 *
	 * @param array<string, mixed> $args The input.
	 * @param string               $name The field.
	 */
	private static function whole( array $args, string $name ): ?int {
		return array_key_exists( $name, $args ) && is_int( $args[ $name ] ) ? $args[ $name ] : null;
	}

	/**
	 * How many records a call touched, from the counter of its data that says so.
	 *
	 * @param array<string, mixed> $data    The data of the answer.
	 * @param string               $counted The counter ("sent" is the sum of what a run settled).
	 */
	private static function touched( array $data, string $counted ): int {
		if ( '' === $counted ) {
			return 1;
		}

		if ( 'sent' !== $counted ) {
			return is_int( $data[ $counted ] ?? null ) ? $data[ $counted ] : 0;
		}

		$sum = 0;

		foreach ( self::SENT as $name ) {
			$sum += is_int( $data[ $name ] ?? null ) ? $data[ $name ] : 0;
		}

		return $sum;
	}

	/**
	 * The outcome of a call: counters and fixed words, never an address, a webhook or a message of another server.
	 *
	 * @param Result $result  What the management answered.
	 * @param bool   $dry     Whether the call was a dry run (a preview is not an attempted write).
	 * @param string $counted The counter of the data that is the number of records the call touched (otherwise one record).
	 */
	private static function result( Result $result, bool $dry = false, string $counted = '' ): Outcome {
		$data   = array( 'revision' => $result->revision ) + $result->data;
		$reason = '' !== $result->detail ? $result->detail : $result->code;

		if ( '' !== $result->detail ) {
			$data['note'] = $result->detail;
		}

		return match ( $result->code ) {
			Result::OK => $dry ? Outcome::preview( $data ) : Outcome::done( $data, self::touched( $result->data, $counted ) ),
			Result::NOTHING => Outcome::done( $data, 0 ),
			Result::FORBIDDEN => Outcome::refused( Outcome::FORBIDDEN ),
			Result::NOT_FOUND => Outcome::refused( Outcome::NOT_FOUND ),
			Result::INVALID => self::invalid( $result->detail ),
			Result::STALE => Outcome::refused( Outcome::STALE, array(), true ),
			Result::BLOCKED, Result::LOCKED => Outcome::refused( Outcome::BLOCKED, array(), true, $reason ),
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
			'confirm' => 'confirm',
			'address', 'duplicate', 'full' => 'address',
			'topics' => 'topics',
			'frequency' => 'frequency',
			'channel' => 'channel',
			'at' => 'at',
			'slack_on' => 'slack_enabled',
			'privacy' => 'detail',
			'schedule' => 'hour',
			'nothing' => 'enabled',
			default => '',
		};

		return Outcome::refused( Outcome::INVALID, '' === $field ? array() : array( new Issue( $field, 'invalid', 'This field was refused.' ) ), false, '' === $field ? $detail : '' );
	}
}
