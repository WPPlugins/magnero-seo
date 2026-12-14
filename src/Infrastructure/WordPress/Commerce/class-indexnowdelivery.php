<?php
/**
 * Hands one commerce page to the shared IndexNow intake and says honestly what happened.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Commerce;

use MagneroSEO\Domain\Commerce\DeliveryResult;
use MagneroSEO\Domain\IndexNow\Config;
use MagneroSEO\Domain\IndexNow\Result;
use MagneroSEO\Infrastructure\WordPress\Access\AuthorityContext;
use MagneroSEO\Infrastructure\WordPress\IndexNow\ConfigStore;
use MagneroSEO\Infrastructure\WordPress\IndexNow\Intake;
use Throwable;

/**
 * The consumer of one page ID of a commerce outbox. It uses the very ConfigStore and Intake of the product (no queue, cron, network or query of its own) and answers with a DeliveryResult, never with the
 * "ok" of the intake alone: that answer may carry a page that did not fit under the capacity or that is not eligible, so its counters for this one page are read, bounded and checked before anything counts
 * as settled or skipped. The current configuration is read fresh before and after the intake call: the module must be on and automatic, and the configuration must be exactly the same after the call;
 * otherwise the page is kept (retry). Every explicit call of the configuration and of the intake is fenced by the same whole site of the owner (the AuthorityContext holds before and after it); the first
 * refusal or throw ends the call as retry "unavailable" and nothing outside is called afterwards. A retry after the intake already queued the page does not undo it, the next call sees a duplicate.
 *
 * This is the hand-off to the local queue and nothing else: no delivery to a search engine, no indexing, no acknowledgement of any store and no wiring is made here. A site that is switched away and back
 * inside one call of a store, and the internals of the intake and of the stores, are not seen and not atomic.
 */
final class IndexNowDelivery {

	/**
	 * The counters an "ok" answer of the intake must carry for one page.
	 */
	private const COUNTERS = array( 'judged', 'eligible', 'added', 'duplicate', 'over_capacity', 'not_eligible' );

	/**
	 * The owner site, a clone of what the constructor was given.
	 *
	 * @var AuthorityContext
	 */
	private AuthorityContext $origin;

	/**
	 * Whether a call of this instance is running.
	 *
	 * @var bool
	 */
	private bool $busy = false;

	/**
	 * Creates the consumer. Nothing is read.
	 *
	 * @param ConfigStore      $config The stored configuration of IndexNow.
	 * @param Intake           $intake The shared intake of the queue.
	 * @param AuthorityContext $origin The site of the owner (this object keeps a clone).
	 */
	public function __construct(
		private readonly ConfigStore $config,
		private readonly Intake $intake,
		AuthorityContext $origin,
	) {
		$this->origin = clone $origin;
	}

	/**
	 * Hands one page to the shared intake, or says why it was not.
	 *
	 * @param int $post_id The ID of the page.
	 */
	public function deliver( int $post_id ): DeliveryResult {
		if ( $this->busy ) {
			return DeliveryResult::retry( 'busy' );
		}

		$this->busy = true;

		try {
			return $this->run( $post_id );
		} catch ( Throwable ) {
			return DeliveryResult::retry( 'unavailable' );
		} finally {
			$this->busy = false;
		}
	}

	/**
	 * The one flow of a call.
	 *
	 * @param int $post_id The ID of the page.
	 */
	private function run( int $post_id ): DeliveryResult {
		if ( $post_id < 1 ) {
			return DeliveryResult::retry( 'invalid' );
		}

		$config = $this->current();

		if ( null === $config ) {
			return DeliveryResult::retry( 'unavailable' );
		}

		if ( ! $config->enabled ) {
			return DeliveryResult::skipped( 'module_off' );
		}

		if ( ! $config->auto ) {
			return DeliveryResult::skipped( 'automatic_off' );
		}

		$snapshot = $config->to_array();

		if ( ! $this->origin->holds() ) {
			return DeliveryResult::retry( 'unavailable' );
		}

		$answer = $this->intake->add( array( $post_id ), Intake::EVENT, false );

		if ( ! $this->origin->holds() ) {
			return DeliveryResult::retry( 'unavailable' );
		}

		$again = $this->current();

		if ( null === $again ) {
			return DeliveryResult::retry( 'unavailable' );
		}

		if ( $again->to_array() !== $snapshot ) {
			return DeliveryResult::retry( 'changed' );
		}

		if ( Result::OK !== $answer->code ) {
			return self::refused( $answer->code );
		}

		return self::counted( $answer->data );
	}

	/**
	 * The current configuration, read fresh and fenced by the owner site; null when the site is not held, the state is not current or absent, or the model is not a Config.
	 */
	private function current(): ?Config {
		if ( ! $this->origin->holds() ) {
			return null;
		}

		$read = $this->config->fresh();

		if ( ! $this->origin->holds() ) {
			return null;
		}

		$config = $read['config'];

		if ( ! in_array( $read['state'], array( ConfigStore::CURRENT, ConfigStore::ABSENT ), true ) || ! $config instanceof Config ) {
			return null;
		}

		return $config;
	}

	/**
	 * The receipt of an answer of the intake that is not "ok": details and data of a failure are never read.
	 *
	 * @param string $code The code of the answer.
	 */
	private static function refused( string $code ): DeliveryResult {
		return match ( $code ) {
			Result::BUSY => DeliveryResult::retry( 'busy' ),
			Result::STALE, Result::DISABLED => DeliveryResult::retry( 'changed' ),
			Result::INVALID => DeliveryResult::retry( 'invalid' ),
			default => DeliveryResult::retry( 'unavailable' ),
		};
	}

	/**
	 * The receipt of an "ok" answer, from its counters for the one page. Each of the six counters must be an int of 0 or 1 (checked one by one before any sum); anything missing, of another type, out of range
	 * or inconsistent is unresolved.
	 *
	 * @param array<array-key, mixed> $data The data of the answer.
	 */
	private static function counted( array $data ): DeliveryResult {
		$count = array();

		foreach ( self::COUNTERS as $name ) {
			$value = $data[ $name ] ?? null;

			if ( ! is_int( $value ) || $value < 0 || $value > 1 ) {
				return DeliveryResult::retry( 'unresolved' );
			}

			$count[ $name ] = $value;
		}

		if ( 1 !== $count['judged'] || 1 !== $count['eligible'] + $count['not_eligible'] ) {
			return DeliveryResult::retry( 'unresolved' );
		}

		$placed = $count['added'] + $count['duplicate'] + $count['over_capacity'];

		if ( 1 === $count['eligible'] ) {
			if ( 1 !== $placed ) {
				return DeliveryResult::retry( 'unresolved' );
			}

			if ( 1 === $count['over_capacity'] ) {
				return DeliveryResult::retry( 'capacity' );
			}

			return DeliveryResult::settled( 1 === $count['added'] ? 'queued' : 'duplicate' );
		}

		if ( 0 !== $placed || ( array_key_exists( 'refused_unreadable', $data ) && 0 !== $data['refused_unreadable'] ) ) {
			return DeliveryResult::retry( 'unresolved' );
		}

		return DeliveryResult::skipped( 'not_eligible' );
	}
}
