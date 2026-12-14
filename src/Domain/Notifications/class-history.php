<?php
/**
 * The bounded history of what the notifications did.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Notifications;

/**
 * The versioned document of the last HISTORY_ROWS settled deliveries within HISTORY_DAYS days, as plain data. A row holds the time, the id of the delivery, the channel, the kind, the state it ended in, a fixed word,
 * the number of the try and who started the run (the schedule, or a person asking to send now). It holds no address, no message text, no topic list, no secret and nothing a server answered but the fixed word the
 * product chose: so it can be shown, exported to a support request or read by a tool without asking who may see it.
 *
 * A row says what the product KNOWS: "handed_off" (the mail function took it), "accepted" (the webhook took it), "failed" (provably not sent), "unknown" (maybe sent, never repeated by itself), "skipped" (something
 * no longer held) and "cancelled". It never says "delivered" or "read".
 *
 * The document is a ring: a new row pushes the oldest out once the bound is reached, and rows older than the limit of days are dropped when a row is added. Clearing it removes only what the history says; nothing
 * about the outbox or the idempotency of a delivery depends on it (that is the outbox's own marks and keys).
 */
final class History implements Document {

	/**
	 * The version of the document.
	 */
	public const VERSION = 1;

	/**
	 * Who started a run.
	 */
	public const CRON   = 'cron';
	public const MANUAL = 'manual';

	/**
	 * Creates the value; defaults() and from_stored() are the way in.
	 *
	 * @param int   $revision The revision.
	 * @param array $rows     The rows, oldest first.
	 *
	 * @phpstan-param list<array<string, int|string>> $rows
	 */
	private function __construct( private readonly int $revision, private readonly array $rows ) {
	}

	/**
	 * The history of a site where nothing was settled yet.
	 */
	public static function defaults(): self {
		return new self( 0, array() );
	}

	/**
	 * Reads a stored document; null when it is not exactly what to_array() writes.
	 *
	 * @param array<array-key, mixed> $document The decoded document.
	 */
	public static function from_stored( array $document ): ?self {
		if ( ! Shape::exact( $document, array( 'version', 'revision', 'rows' ) ) || self::VERSION !== $document['version'] || ! Shape::whole( $document['revision'], 0, 2147483647 ) || ! Shape::list_of( $document['rows'], Limits::HISTORY_ROWS ) ) {
			return null;
		}

		$rows = array();
		$last = 0;

		foreach ( $document['rows'] as $row ) {
			if ( ! self::row_ok( $row ) || $row['t'] < $last ) {
				return null;
			}

			$last   = $row['t'];
			$rows[] = $row;
		}

		return new self( $document['revision'], $rows );
	}

	/**
	 * The document that is stored.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'version'  => self::VERSION,
			'revision' => $this->revision,
			'rows'     => $this->rows,
		);
	}

	/**
	 * The revision: grows by one with every change.
	 */
	public function revision(): int {
		return $this->revision;
	}

	/**
	 * How many rows there are.
	 */
	public function count(): int {
		return count( $this->rows );
	}

	/**
	 * The newest row, null when there is none.
	 *
	 * @return array<string, int|string>|null
	 */
	public function last(): ?array {
		return $this->rows[ count( $this->rows ) - 1 ] ?? null;
	}

	/**
	 * The same history with one more row (rows older than the limit are dropped, and the oldest goes when the bound is reached). A row that is not valid leaves the history as it is.
	 *
	 * @param int    $time     The time.
	 * @param string $delivery The id of the delivery.
	 * @param string $channel  The channel.
	 * @param string $kind     The kind of the delivery.
	 * @param string $state    The state it ended in.
	 * @param string $word     The fixed word.
	 * @param int    $attempt  The number of the try.
	 * @param string $origin   CRON or MANUAL.
	 */
	public function with_row( int $time, string $delivery, string $channel, string $kind, string $state, string $word, int $attempt, string $origin ): self {
		$last = $this->last();
		$t    = ( null === $last || $time < 1 ) ? $time : max( $time, (int) $last['t'] );
		$row  = array(
			't' => $t,
			'd' => $delivery,
			'c' => $channel,
			'k' => $kind,
			's' => $state,
			'w' => $word,
			'a' => $attempt,
			'o' => $origin,
		);

		if ( ! self::row_ok( $row ) ) {
			return $this;
		}

		$rows   = array_values( array_filter( $this->rows, static fn ( array $kept ): bool => $kept['t'] >= $t - Limits::HISTORY_DAYS * 86400 ) );
		$rows[] = $row;

		return new self( $this->revision + 1, array_slice( $rows, -Limits::HISTORY_ROWS ) );
	}

	/**
	 * The history with no row.
	 */
	public function cleared(): self {
		return array() === $this->rows ? $this : new self( $this->revision + 1, array() );
	}

	/**
	 * One page of rows, newest first.
	 *
	 * @param int $page The page number, from 1.
	 * @return array{rows: list<array<string, int|string>>, total: int, pages: int, page: int}
	 */
	public function page( int $page ): array {
		$total = count( $this->rows );
		$pages = max( 1, (int) ceil( $total / Limits::PAGE_ROWS ) );
		$page  = max( 1, min( $pages, $page ) );
		$rows  = array_slice( array_reverse( $this->rows ), ( $page - 1 ) * Limits::PAGE_ROWS, Limits::PAGE_ROWS );

		return array(
			'rows'  => $rows,
			'total' => $total,
			'pages' => $pages,
			'page'  => $page,
		);
	}

	/**
	 * Whether a value is exactly one row.
	 *
	 * @param mixed $row The value.
	 */
	private static function row_ok( mixed $row ): bool {
		return Shape::exact( $row, array( 't', 'd', 'c', 'k', 's', 'w', 'a', 'o' ) )
			&& Shape::whole( $row['t'], 1, 4102444800 )
			&& is_string( $row['d'] ) && 1 === preg_match( '/^d[1-9][0-9]{0,8}$/D', $row['d'] )
			&& Channel::is_known( $row['c'] )
			&& Shape::word( $row['k'], array( Delivery::DIGEST, Delivery::ALERT, Delivery::MANUAL ) )
			&& Shape::word( $row['s'], Delivery::states() )
			&& ( '' === $row['w'] || Shape::token( $row['w'] ) )
			&& Shape::whole( $row['a'], 0, 100 )
			&& Shape::word( $row['o'], array( self::CRON, self::MANUAL ) );
	}
}
