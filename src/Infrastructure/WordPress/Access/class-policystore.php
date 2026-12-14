<?php
/**
 * The option that holds the role policy: reads it leniently, writes it by compare-and-swap.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Access;

use MagneroSEO\Domain\Access\Policy;
use MagneroSEO\Domain\OwnedData;

/**
 * The option "magneroseo_access_policy" (OwnedData::OPTION_ACCESS_POLICY): the role policy as one canonical JSON text, not autoloaded and blog scoped
 * (a plain option of the current site, never a network option). Nothing reads it on the front end or at boot: it is read when a screen, a form or a
 * service asks whether somebody who is not an administrator holds a permission. get() never writes and never throws; a missing, newer or damaged
 * document reads as the policy of nothing granted (access fails closed), and save() never writes over a newer or damaged document, so what is stored
 * is preserved as it is. A write names the revision it was based on and replaces the row only while that is still what is stored.
 */
final class PolicyStore {

	public const OPTION = OwnedData::OPTION_ACCESS_POLICY;

	/**
	 * The state word of proven() when the database did not answer provably (see proven()).
	 */
	public const UNAVAILABLE = 'unavailable';

	/**
	 * Outcomes of save().
	 */
	public const SAVED   = 'saved';
	public const STALE   = 'stale';
	public const BLOCKED = 'blocked';
	public const FAILED  = 'failed';

	/**
	 * The storage of the option.
	 *
	 * @var DocumentStore
	 */
	private DocumentStore $storage;

	/**
	 * The read the cached policy was built from.
	 *
	 * @var array{status: string, document: array<array-key, mixed>|null, raw: string|null}|null
	 */
	private ?array $last_read = null;

	/**
	 * The policy built from that read, with its state.
	 *
	 * @var array{state: string, policy: Policy}|null
	 */
	private ?array $last = null;

	/**
	 * Creates the store.
	 *
	 * @param DocumentStore|null $document The storage of the option; the real one when null.
	 */
	public function __construct( ?DocumentStore $document = null ) {
		$this->storage = $document ?? new JsonDocument( self::OPTION );
	}

	/**
	 * The policy that is in force: the stored one, or the empty one when nothing readable is stored.
	 */
	public function get(): Policy {
		return $this->inspect()['policy'];
	}

	/**
	 * What is stored and the policy it gives, from the option cache.
	 *
	 * @return array{state: string, policy: Policy}
	 */
	public function inspect(): array {
		$read = $this->storage->cached();

		// The same read is the same policy.
		if ( null !== $this->last && $read === $this->last_read ) {
			return $this->last;
		}

		$this->last_read = $read;
		$this->last      = self::interpret( $read );

		return $this->last;
	}

	/**
	 * The policy as the storage holds it right now, for the final authority check of a write: read by the proven read of the storage (ProvenDocumentStore::proven(), which for the real store is a
	 * bounded statement that proves it ran), never from the option cache and never from the memo of inspect(). Nothing is written and nothing is cached.
	 *
	 * The state is the one of inspect() (absent, current, newer, invalid: a missing, newer or damaged document reads as the policy of nothing granted, as it does everywhere) or UNAVAILABLE: the
	 * storage did not answer provably, so nothing is known about the policy and `available` is false; the policy is then the empty one, which a caller must not take for "nothing is granted"
	 * (it is "not known"). A storage that is only a DocumentStore (a test's memory document) can not prove a read: it answers UNAVAILABLE here, and cached() and fresh() are never used in its place.
	 *
	 * @return array{state: string, policy: Policy, available: bool}
	 */
	public function proven(): array {
		// The status words of the contract are the ones of JsonDocument (absent, present, invalid, unavailable); a storage that does not prove reads has no answer, and no answer is "unavailable".
		$read = $this->storage instanceof ProvenDocumentStore ? $this->storage->proven() : array(
			'status'   => JsonDocument::UNAVAILABLE,
			'document' => null,
			'raw'      => null,
		);

		if ( JsonDocument::UNAVAILABLE === $read['status'] ) {
			return array(
				'state'     => self::UNAVAILABLE,
				'policy'    => Policy::empty(),
				'available' => false,
			);
		}

		$interpreted = self::interpret( $read );

		return array(
			'state'     => $interpreted['state'],
			'policy'    => $interpreted['policy'],
			'available' => true,
		);
	}

	/**
	 * The state word of what is stored: absent, current, newer or invalid.
	 */
	public function state(): string {
		return $this->inspect()['state'];
	}

	/**
	 * The state word when a write is refused because the stored value is of a newer version or is no document of this format; null when writes
	 * are allowed (nothing stored, or a current document).
	 */
	public function blocker(): ?string {
		$state = $this->state();

		return Policy::STATE_NEWER === $state || Policy::STATE_INVALID === $state ? $state : null;
	}

	/**
	 * Replaces the policy, but only while the stored one is the revision the caller based the change on.
	 *
	 * @param Policy $next              The policy to store (made by Policy::with_grants() from the one that was read).
	 * @param int    $expected_revision The revision of the policy the change is based on, 0 when nothing was stored.
	 * @return string One of SAVED, STALE, BLOCKED, FAILED.
	 */
	public function save( Policy $next, int $expected_revision ): string {
		$read  = $this->storage->fresh();
		$basis = self::interpret( $read );

		if ( Policy::STATE_NEWER === $basis['state'] || Policy::STATE_INVALID === $basis['state'] ) {
			return self::BLOCKED;
		}

		if ( $basis['policy']->revision() !== $expected_revision || $next->revision() !== $expected_revision + 1 ) {
			return self::STALE;
		}

		return match ( $this->storage->write( $next->to_array(), $read['raw'] ) ) {
			JsonDocument::SAVED => self::SAVED,
			JsonDocument::STALE => self::STALE,
			default => self::FAILED,
		};
	}

	/**
	 * The policy a read gives.
	 *
	 * @param array{status: string, document: array<array-key, mixed>|null, raw: string|null} $read A read of the storage.
	 * @return array{state: string, policy: Policy}
	 */
	private static function interpret( array $read ): array {
		if ( JsonDocument::ABSENT === $read['status'] ) {
			return Policy::inspect( null );
		}

		// A value that is not a canonical document is damaged: it reads as "nothing granted" and a write refuses it.
		return JsonDocument::PRESENT === $read['status'] ? Policy::inspect( $read['document'] ) : Policy::inspect( false );
	}
}
