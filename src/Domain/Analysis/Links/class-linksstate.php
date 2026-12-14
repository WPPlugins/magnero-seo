<?php
/**
 * The generation of the link scan.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\Links;

use MagneroSEO\Domain\Analysis\Document;

/**
 * The one small document of the link scan: the current generation (raised when a full scan starts), the last generation that ran
 * to the end and when. Incoming-link lists belong to a generation, so "completed" says whether the incoming counts and the orphan
 * report can be trusted. Stored as {"v":1,"g":3,"cg":2,"sat":..,"cat":..}.
 */
final class LinksState {

	public const VERSION = 1;

	/**
	 * Creates the state.
	 *
	 * @param int $generation           Current generation, 0 before the first scan.
	 * @param int $completed_generation Last generation that ran to the end, 0 for none.
	 * @param int $started_at           Unix time the current generation started.
	 * @param int $completed_at         Unix time the last completed generation ended.
	 */
	public function __construct(
		public readonly int $generation = 0,
		public readonly int $completed_generation = 0,
		public readonly int $started_at = 0,
		public readonly int $completed_at = 0,
	) {
	}

	/**
	 * The state after a full scan started.
	 *
	 * @param int $now Unix time.
	 */
	public function begin( int $now ): self {
		return new self( $this->generation + 1, $this->completed_generation, $now, $this->completed_at );
	}

	/**
	 * The state after the current generation ran to the end.
	 *
	 * @param int $now Unix time.
	 */
	public function complete( int $now ): self {
		return new self( $this->generation, $this->generation, $this->started_at, $now );
	}

	/**
	 * Whether the current generation ran to the end, so incoming counts and orphans are complete.
	 */
	public function is_complete(): bool {
		return $this->generation > 0 && $this->completed_generation === $this->generation;
	}

	/**
	 * The stored text, or null when it cannot be encoded.
	 */
	public function to_document(): ?string {
		return Document::encode(
			array(
				'v'   => self::VERSION,
				'g'   => $this->generation,
				'cg'  => $this->completed_generation,
				'sat' => $this->started_at,
				'cat' => $this->completed_at,
			)
		);
	}

	/**
	 * What a stored value is (a Document constant).
	 *
	 * @param mixed $raw Stored value, null when absent.
	 */
	public static function inspect( mixed $raw ): string {
		$document = Document::decode( $raw, self::VERSION );

		return Document::CURRENT === $document['state'] && null === self::from_document( $raw ) ? Document::INVALID : $document['state'];
	}

	/**
	 * The state of a stored value; the state before any scan for an absent one, null for one that is not exactly this format.
	 *
	 * @param mixed $raw Stored value, null when absent.
	 */
	public static function from_document( mixed $raw ): ?self {
		$document = Document::decode( $raw, self::VERSION );

		if ( Document::ABSENT === $document['state'] ) {
			return new self();
		}

		if ( Document::CURRENT !== $document['state'] ) {
			return null;
		}

		$values = array();

		foreach ( array( 'g', 'cg', 'sat', 'cat' ) as $key ) {
			$value = Document::int( $document['data'][ $key ] ?? null );

			if ( null === $value ) {
				return null;
			}

			$values[ $key ] = $value;
		}

		return $values['cg'] > $values['g'] ? null : new self( $values['g'], $values['cg'], $values['sat'], $values['cat'] );
	}
}
