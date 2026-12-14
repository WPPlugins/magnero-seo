<?php
/**
 * The durable, owner-bound storage of the commerce outbox of one site.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Commerce;

use Closure;
use MagneroSEO\Domain\Commerce\OutboxState;
use MagneroSEO\Domain\Connections\Documents;
use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Infrastructure\WordPress\Access\AuthorityContext;
use MagneroSEO\Infrastructure\WordPress\Connections\OptionDocuments;
use Throwable;

/**
 * Keeps the one document of OutboxState (the pending commerce change events of a site) in the non-autoloaded option OwnedData::OPTION_COMMERCE_OUTBOX, through a Documents port, and changes it only by
 * compare-and-swap on the exact bytes of a fresh read. It adds no rule of its own: every change is the pure method of the model (record, ack, advance) applied to the row that was just read, and a refused
 * change is DECLINED, never a silent success. Nothing here wires a producer, a consumer, a hook or a cron job, and nothing deletes, resets, expires or repairs the row.
 *
 * What a result says. status: APPLIED (the document was written, SAVED by the port, and the origin held afterwards), DECLINED (the model refused the change against the row that was read: a duplicate or stale
 * acknowledgement, an unknown product, a newer sequence, a dirty generation, cursor or incarnation, a bad argument, an exhausted revision, or an acknowledgement or cursor step on a row that does not exist; it is
 * NOT a success and NOT an acknowledgement), CONFLICT (the row changed under four attempts in a row; nothing was written by the last one), BLOCKED (the stored value is of a newer version or is no exact document: it is
 * preserved, never replaced or deleted), UNAVAILABLE (the read, the origin, the token or the call could not be vouched for, or the store was busy; after a write that may have changed storage it means "cannot say",
 * not "unchanged") and FAILED (the port ended a write without the document stored as given, or the incarnation factory gave no valid token). state: OutboxState::ABSENT (the port positively said there is no row),
 * CURRENT, NEWER, INVALID, or UNAVAILABLE. outbox: the model that was last observed (or written by APPLIED) while the origin was still proven, else null; defaults that were never stored are never shown.
 *
 * Absence and creation. Only a port answer of Documents::ABSENT (with no document and no bytes) is absence; an unknown read is never taken for it. Only record() may create the row, and only after absence was
 * proven by the fresh read of THAT attempt: it then asks the incarnation factory (once per attempt that sees the row absent, so a row that was deleted and created again gets a new token) for 32 lowercase hexadecimal
 * characters. The token names a document incarnation; it authorizes nothing. ack() and advance() never create a row and never ask for a token.
 *
 * The origin. The store keeps its own clone of an AuthorityContext. Before and after every call that leaves this class (the port's fresh() and cached() and write(), and the incarnation factory) the whole context
 * is proven with holds(); at the first drift the later calls are not made, the model and the bytes are dropped and the answer is UNAVAILABLE. Nothing is rebound, repinned or rolled back, and a Throwable of the
 * outside code never leaves this class and never changes its answer into a success. A latch is set before the first outside call and cleared in finally: a call that arrives while another is running (for example from
 * the port or the factory) is answered UNAVAILABLE without any further call and does not clear the latch of the call that runs. Known limits, as everywhere around the context: the proofs do not see a switch away
 * and back that happens invisibly inside one outside call, and the compare-and-swap of the port is not atomic with them.
 *
 * @phpstan-type Observation array{kind: string, model: OutboxState|null, raw: string|null}
 * @phpstan-type Reading array{state: string, outbox: OutboxState|null}
 * @phpstan-type Outcome array{status: string, state: string, outbox: OutboxState|null}
 */
final class OutboxStore {

	/**
	 * The document was written.
	 */
	public const APPLIED = 'applied';

	/**
	 * The model refused the change against the row that was read; nothing was written. Not a success.
	 */
	public const DECLINED = 'declined';

	/**
	 * The row changed under every one of the attempts; nothing was written by the last one.
	 */
	public const CONFLICT = 'conflict';

	/**
	 * The stored value is newer or damaged: preserved, nothing was written.
	 */
	public const BLOCKED = 'blocked';

	/**
	 * Nothing could be vouched for: unknown read, origin drift, busy store or a failing outside call.
	 */
	public const UNAVAILABLE = 'unavailable';

	/**
	 * A write did not end as given, or the incarnation factory gave no valid token.
	 */
	public const FAILED = 'failed';

	/**
	 * The most bytes of the stored document this store takes (the model holds at most 200 small entries).
	 */
	public const MAX_BYTES = 262144;

	/**
	 * The most attempts of one change; each reads the row again.
	 */
	private const ATTEMPTS = 4;

	/**
	 * The storage of the row.
	 *
	 * @var Documents
	 */
	private Documents $docs;

	/**
	 * This store's own copy of the origin that every outside call is proven against.
	 *
	 * @var AuthorityContext
	 */
	private AuthorityContext $origin;

	/**
	 * The maker of an incarnation token, null for the default (bin2hex of 16 random bytes).
	 *
	 * @var Closure|null
	 */
	private ?Closure $incarnation;

	/**
	 * Whether a call is running on this instance.
	 *
	 * @var bool
	 */
	private bool $busy = false;

	/**
	 * Creates the store. Observes no environment and calls neither the port nor the token factory.
	 *
	 * @param Documents        $docs        The storage of the row; it must work in the same origin.
	 * @param AuthorityContext $origin      The origin of every operation (a clone is kept).
	 * @param Closure|null     $incarnation Makes a token: a function with no argument that returns 32 lowercase hexadecimal characters. Null for random ones.
	 */
	public function __construct( Documents $docs, AuthorityContext $origin, ?Closure $incarnation = null ) {
		$this->docs        = $docs;
		$this->origin      = clone $origin;
		$this->incarnation = $incarnation;
	}

	/**
	 * The store of the option row of a site. Captures the environment (and nothing else): the pinned authority of the site that is current now, or the supplied context as it is (a closed one stays closed). The
	 * row is read by nothing here, no hook is installed and nothing rebinds the store to another site later.
	 *
	 * @param AuthorityContext|null $origin      The origin, or null to pin the current site.
	 * @param Closure|null          $incarnation The token maker, see the constructor.
	 */
	public static function for_site( ?AuthorityContext $origin = null, ?Closure $incarnation = null ): self {
		$context = clone ( $origin ?? AuthorityContext::pinned() );

		return new self( new OptionDocuments( OwnedData::OPTION_COMMERCE_OUTBOX, false, self::MAX_BYTES, $context->option_frame() ), $context, $incarnation );
	}

	/**
	 * What is stored, observed only: nothing is created, written, defaulted or given a token.
	 *
	 * @param bool $fresh True to read the row itself (the default), false to read through the options cache.
	 * @return array{state: string, outbox: OutboxState|null} OutboxState::ABSENT (positive absence), CURRENT (with the model), NEWER or INVALID (preserved, no model), or UNAVAILABLE (unknown, busy or origin drift).
	 */
	public function read( bool $fresh = true ): array {
		if ( $this->busy ) {
			return $this->reading( self::UNAVAILABLE, null );
		}

		$this->busy = true;

		try {
			$seen = $this->observe( $fresh );

			return $this->reading( $this->state_of( $seen['kind'] ), $seen['model'] );
		} catch ( Throwable ) {
			return $this->reading( self::UNAVAILABLE, null );
		} finally {
			$this->busy = false;
		}
	}

	/**
	 * Records that data of a product was written (OutboxState::record()). The only change that creates the row. A full list persists the dirty request of the model, not this product.
	 *
	 * @param int          $post_id  The product post ID.
	 * @param string       $provider A Dependency id.
	 * @param array<mixed> $facts    ChangeFacts words.
	 * @param array<mixed> $origins  OutboxState::ORIGINS words.
	 * @return array{status: string, state: string, outbox: OutboxState|null}
	 */
	public function record( int $post_id, string $provider, array $facts, array $origins ): array {
		return $this->mutate(
			static fn ( OutboxState $basis ): ?OutboxState => $basis->record( $post_id, $provider, $facts, $origins ),
			true
		);
	}

	/**
	 * Acknowledges one entry for one consumer (OutboxState::ack()). A bookkeeping step of an internal caller: it proves no consumer result and authorizes nothing. A missing row is DECLINED and gets no token.
	 *
	 * @param string $incarnation The incarnation the caller read the entry from.
	 * @param string $provider    A Dependency id.
	 * @param int    $post_id     The product post ID.
	 * @param int    $sequence    The sequence the caller read.
	 * @param string $consumer    OutboxState::MODIFICATION or INDEXNOW.
	 * @return array{status: string, state: string, outbox: OutboxState|null}
	 */
	public function ack( string $incarnation, string $provider, int $post_id, int $sequence, string $consumer ): array {
		return $this->mutate(
			static fn ( OutboxState $basis ): ?OutboxState => $basis->ack( $incarnation, $provider, $post_id, $sequence, $consumer ),
			false
		);
	}

	/**
	 * Moves the cursor of one consumer through the reconciliation scan (OutboxState::advance()). A missing row is DECLINED and gets no token.
	 *
	 * @param string $incarnation     The incarnation the caller read the dirty mark from.
	 * @param int    $generation      The dirty generation the caller read.
	 * @param string $consumer        OutboxState::MODIFICATION or INDEXNOW.
	 * @param int    $expected_cursor The cursor the caller read.
	 * @param int    $next_cursor     The cursor after the step.
	 * @param bool   $complete        Whether the consumer finished its scan with this step.
	 * @return array{status: string, state: string, outbox: OutboxState|null}
	 */
	public function advance( string $incarnation, int $generation, string $consumer, int $expected_cursor, int $next_cursor, bool $complete ): array {
		return $this->mutate(
			static fn ( OutboxState $basis ): ?OutboxState => $basis->advance( $incarnation, $generation, $consumer, $expected_cursor, $next_cursor, $complete ),
			false
		);
	}

	/**
	 * Applies a pure model operation to the freshly read row, at most ATTEMPTS times, and writes the result by compare-and-swap on the exact bytes of that read.
	 *
	 * @param Closure $apply  Receives the basis (the stored model, or in-memory defaults for a proven-absent row when creating) and returns the next state, or null for a refusal. Pure.
	 * @param bool    $create Whether a proven-absent row may be created.
	 * @return array{status: string, state: string, outbox: OutboxState|null}
	 */
	private function mutate( Closure $apply, bool $create ): array {
		if ( $this->busy ) {
			return $this->outcome( self::UNAVAILABLE, self::UNAVAILABLE, null );
		}

		$this->busy = true;

		try {
			return $this->attempt( $apply, $create );
		} catch ( Throwable ) {
			return $this->outcome( self::UNAVAILABLE, self::UNAVAILABLE, null );
		} finally {
			$this->busy = false;
		}
	}

	/**
	 * The attempts of one change. The latch is already set.
	 *
	 * @param Closure $apply  See mutate().
	 * @param bool    $create See mutate().
	 * @return array{status: string, state: string, outbox: OutboxState|null}
	 */
	private function attempt( Closure $apply, bool $create ): array {
		$state = self::UNAVAILABLE;
		$model = null;

		for ( $try = 0; $try < self::ATTEMPTS; ++$try ) {
			$seen  = $this->observe( true );
			$state = $this->state_of( $seen['kind'] );
			$model = $seen['model'];

			if ( 'unavailable' === $seen['kind'] ) {
				return $this->outcome( self::UNAVAILABLE, self::UNAVAILABLE, null );
			}

			if ( 'newer' === $seen['kind'] || 'invalid' === $seen['kind'] ) {
				return $this->outcome( self::BLOCKED, $state, null );
			}

			if ( 'absent' === $seen['kind'] ) {
				if ( ! $create ) {
					return $this->outcome( self::DECLINED, OutboxState::ABSENT, null );
				}

				$token = $this->token();

				if ( null === $token['value'] ) {
					return $this->outcome( $token['status'], self::UNAVAILABLE === $token['status'] ? self::UNAVAILABLE : OutboxState::ABSENT, null );
				}

				$basis    = OutboxState::defaults( $token['value'] );
				$expected = null;
			} else {
				$basis    = $seen['model'];
				$expected = $seen['raw'];
			}

			if ( null === $basis ) {
				return $this->outcome( self::UNAVAILABLE, self::UNAVAILABLE, null );
			}

			$next = $apply( $basis );

			if ( null === $next ) {
				return $this->outcome( self::DECLINED, $state, $model );
			}

			if ( ! $this->proven() ) {
				return $this->outcome( self::UNAVAILABLE, self::UNAVAILABLE, null );
			}

			$written = $this->docs->write( $next->to_array(), $expected );

			if ( ! $this->proven() ) {
				return $this->outcome( self::UNAVAILABLE, self::UNAVAILABLE, null );
			}

			if ( Documents::SAVED === $written ) {
				return $this->outcome( self::APPLIED, OutboxState::CURRENT, $next );
			}

			if ( Documents::STALE !== $written ) {
				return $this->outcome( self::FAILED, $state, $model );
			}
		}

		return $this->outcome( self::CONFLICT, $state, $model );
	}

	/**
	 * One guarded observation of the row. The origin is proven before and after the port call; at the first drift or any malformed answer nothing is kept.
	 *
	 * @param bool $fresh Whether to read the row itself (the basis of a write) or through the cache.
	 * @return array{kind: string, model: OutboxState|null, raw: string|null} kind is absent, current, newer, invalid or unavailable; model only for current; raw (the exact stored text) only for current.
	 */
	private function observe( bool $fresh ): array {
		$none = array(
			'kind'  => 'unavailable',
			'model' => null,
			'raw'   => null,
		);

		if ( ! $this->proven() ) {
			return $none;
		}

		try {
			$read = $fresh ? $this->docs->fresh() : $this->docs->cached();
		} catch ( Throwable ) {
			return $none;
		}

		if ( ! $this->proven() ) {
			return $none;
		}

		// The reply must be the complete envelope of the port: exactly the keys status, document and raw (the count is bound first). A missing key, an extra one or a status that is no string is
		// a malformed reply: never read as an absent row. The port returns an array by its native type, so a non-array answer is a TypeError, caught above as unavailable.
		if ( 3 !== count( $read ) || ! array_key_exists( 'status', $read ) || ! array_key_exists( 'document', $read ) || ! array_key_exists( 'raw', $read ) || ! is_string( $read['status'] ) ) {
			return $none;
		}

		$status   = $read['status'];
		$document = $read['document'];
		$raw      = $read['raw'];

		if ( Documents::ABSENT === $status ) {
			return null === $document && null === $raw ? array(
				'kind'  => 'absent',
				'model' => null,
				'raw'   => null,
			) : $none;
		}

		if ( Documents::INVALID === $status ) {
			return is_array( $document ) && OutboxState::NEWER === OutboxState::inspect( $document ) ? array(
				'kind'  => 'newer',
				'model' => null,
				'raw'   => null,
			) : array(
				'kind'  => 'invalid',
				'model' => null,
				'raw'   => null,
			);
		}

		if ( Documents::PRESENT !== $status || ! is_array( $document ) || ! is_string( $raw ) || '' === $raw || strlen( $raw ) > self::MAX_BYTES ) {
			return $none;
		}

		$inspected = OutboxState::inspect( $document );

		if ( OutboxState::NEWER === $inspected || OutboxState::INVALID === $inspected ) {
			return array(
				'kind'  => OutboxState::NEWER === $inspected ? 'newer' : 'invalid',
				'model' => null,
				'raw'   => null,
			);
		}

		try {
			$model = OutboxState::from_stored( $document );
		} catch ( Throwable ) {
			return $none;
		}

		return array(
			'kind'  => 'current',
			'model' => $model,
			'raw'   => $raw,
		);
	}

	/**
	 * A fresh incarnation token, asked of the factory once. The origin is proven before and after the call.
	 *
	 * @return array{status: string, value: string|null} A valid token with status APPLIED, or no token with FAILED (the factory gave nothing valid or threw while the origin held) or UNAVAILABLE (the origin drifted).
	 */
	private function token(): array {
		$unavailable = array(
			'status' => self::UNAVAILABLE,
			'value'  => null,
		);

		if ( ! $this->proven() ) {
			return $unavailable;
		}

		$factory = $this->incarnation ?? static fn (): string => bin2hex( random_bytes( 16 ) );
		$failed  = false;
		$value   = null;

		try {
			$value = $factory();
		} catch ( Throwable ) {
			$failed = true;
		}

		if ( ! $this->proven() ) {
			return $unavailable;
		}

		if ( $failed || ! is_string( $value ) || 1 !== preg_match( '/\A[0-9a-f]{32}\z/', $value ) ) {
			return array(
				'status' => self::FAILED,
				'value'  => null,
			);
		}

		return array(
			'status' => self::APPLIED,
			'value'  => $value,
		);
	}

	/**
	 * Whether the whole cloned origin holds now. Any Throwable is "no".
	 *
	 * @phpstan-impure
	 */
	private function proven(): bool {
		try {
			return true === $this->origin->holds();
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * The public state word of an observation kind.
	 *
	 * @param string $kind absent, current, newer, invalid or unavailable.
	 */
	private function state_of( string $kind ): string {
		return match ( $kind ) {
			'absent'  => OutboxState::ABSENT,
			'current' => OutboxState::CURRENT,
			'newer'   => OutboxState::NEWER,
			'invalid' => OutboxState::INVALID,
			default   => self::UNAVAILABLE,
		};
	}

	/**
	 * A read result. Unless the origin holds now, the model is dropped and the state is UNAVAILABLE.
	 *
	 * @param string           $state The state word.
	 * @param OutboxState|null $model The observed model.
	 * @return array{state: string, outbox: OutboxState|null}
	 */
	private function reading( string $state, ?OutboxState $model ): array {
		if ( self::UNAVAILABLE !== $state && ! $this->proven() ) {
			return array(
				'state'  => self::UNAVAILABLE,
				'outbox' => null,
			);
		}

		return array(
			'state'  => $state,
			'outbox' => $model,
		);
	}

	/**
	 * A change result. A model is shown only while the origin still holds; otherwise the answer is UNAVAILABLE with no model, whatever happened before (it cannot be vouched for).
	 *
	 * @param string           $status The status word.
	 * @param string           $state  The state word.
	 * @param OutboxState|null $model  The model to show.
	 * @return array{status: string, state: string, outbox: OutboxState|null}
	 */
	private function outcome( string $status, string $state, ?OutboxState $model ): array {
		if ( self::UNAVAILABLE !== $status && ! $this->proven() ) {
			return array(
				'status' => self::UNAVAILABLE,
				'state'  => self::UNAVAILABLE,
				'outbox' => null,
			);
		}

		return array(
			'status' => $status,
			'state'  => $state,
			'outbox' => $model,
		);
	}
}
