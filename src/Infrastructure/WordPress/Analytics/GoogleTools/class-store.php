<?php
/**
 * One stored document of the Google tools, read strictly and written by compare-and-swap.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analytics\GoogleTools;

use Closure;
use MagneroSEO\Domain\Analytics\GoogleTools\Document;
use MagneroSEO\Domain\Connections\Documents;

/**
 * The one engine of the five plain documents of the family (the settings, the watchlist, the history, the results and the queue), over a Documents storage (one option row, written by
 * compare-and-swap on the exact stored bytes). It keeps apart what a read can say: ABSENT (nothing is stored: the empty document of the build), CURRENT (a document of this version, read
 * strictly), NEWER (a document of a newer version), INVALID (a value that is not a document of this build: damaged, another shape, not canonical) and UNAVAILABLE (the storage could not say:
 * a failed or dropped query, a value larger than the bound). Only ABSENT and CURRENT can be written: a newer, damaged or unavailable row is never replaced, and "could not read" is never
 * "empty".
 *
 * The method update() reads the row itself, lets the caller change the document and writes back only if the stored bytes are still the ones that were read, trying again from a fresh read when they
 * are not (at most four times). The callback may therefore run more than once and has to be a pure function of the document it is given: no request, no clock of its own, no callback
 * into another store. A write is never claimed to be atomic with anything else: the documents of the family are separate rows. guarded() is update() whose change may also REFUSE with a closed word (the
 * guard of a publication by a value of the document itself); update() is unchanged.
 *
 * @template T of Document
 */
final class Store {

	/**
	 * The states of a stored row.
	 */
	public const ABSENT      = 'absent';
	public const CURRENT     = 'current';
	public const NEWER       = 'newer';
	public const INVALID     = 'invalid';
	public const UNAVAILABLE = 'unavailable';

	/**
	 * The outcomes of update().
	 */
	public const APPLIED   = 'applied';
	public const UNCHANGED = 'unchanged';
	public const CONFLICT  = 'conflict';
	public const BLOCKED   = 'blocked';
	public const FAILED    = 'failed';
	public const REFUSED   = 'refused';

	/**
	 * Most attempts of update().
	 */
	private const ATTEMPTS = 4;

	/**
	 * Creates the store.
	 *
	 * @param Documents $docs          The storage of the row.
	 * @param Closure   $absent        Gives the document of a row that is absent.
	 * @param Closure   $parse         Reads a decoded document strictly; null when it is not one of this build.
	 * @param Closure   $version_state "current", "newer" or "invalid" by the version of a decoded document.
	 *
	 * @phpstan-param Closure(): T                               $absent
	 * @phpstan-param Closure(array<array-key, mixed>): (T|null) $parse
	 * @phpstan-param Closure(array<array-key, mixed>): string   $version_state
	 */
	public function __construct(
		private readonly Documents $docs,
		private readonly Closure $absent,
		private readonly Closure $parse,
		private readonly Closure $version_state,
	) {
	}

	/**
	 * What is stored.
	 *
	 * @param bool $fresh Whether to read the database row itself (the basis of a write, and of any decision made after something was waited for) or the options cache (a page).
	 * @return array{state: string, doc: T|null, raw: string|null}
	 */
	public function read( bool $fresh = true ): array {
		$read = $fresh ? $this->docs->fresh() : $this->docs->cached();

		if ( Documents::ABSENT === $read['status'] ) {
			return array(
				'state' => self::ABSENT,
				'doc'   => ( $this->absent )(),
				'raw'   => null,
			);
		}

		if ( Documents::UNAVAILABLE === $read['status'] ) {
			return array(
				'state' => self::UNAVAILABLE,
				'doc'   => null,
				'raw'   => null,
			);
		}

		$document = Documents::PRESENT === $read['status'] ? $read['document'] : null;

		if ( null === $document ) {
			return array(
				'state' => self::INVALID,
				'doc'   => null,
				'raw'   => $read['raw'],
			);
		}

		$version = ( $this->version_state )( $document );
		$doc     = 'current' === $version ? ( $this->parse )( $document ) : null;

		if ( null === $doc ) {
			return array(
				'state' => 'newer' === $version ? self::NEWER : self::INVALID,
				'doc'   => null,
				'raw'   => $read['raw'],
			);
		}

		return array(
			'state' => self::CURRENT,
			'doc'   => $doc,
			'raw'   => $read['raw'],
		);
	}

	/**
	 * Changes the document.
	 *
	 * @param Closure(T): (T|null) $change Returns the new document, or null for no change. It must be pure.
	 * @return array{status: string, state: string, doc: T|null} The outcome, the state of the stored row and the document as it is now (the new one when applied, the last one read otherwise, null when none could be read).
	 */
	public function update( Closure $change ): array {
		$last  = null;
		$state = self::ABSENT;

		for ( $try = 0; $try < self::ATTEMPTS; ++$try ) {
			$read  = $this->read( true );
			$state = $read['state'];

			if ( null === $read['doc'] ) {
				return array(
					'status' => self::BLOCKED,
					'state'  => $state,
					'doc'    => null,
				);
			}

			$last = $read['doc'];
			$next = $change( $last );

			if ( null === $next ) {
				return array(
					'status' => self::UNCHANGED,
					'state'  => $state,
					'doc'    => $last,
				);
			}

			$written = $this->docs->write( $next->to_array(), $read['raw'] );

			if ( Documents::SAVED === $written ) {
				return array(
					'status' => self::APPLIED,
					'state'  => $state,
					'doc'    => $next,
				);
			}

			if ( Documents::STALE !== $written ) {
				return array(
					'status' => self::FAILED,
					'state'  => $state,
					'doc'    => $last,
				);
			}
		}

		return array(
			'status' => self::CONFLICT,
			'state'  => $state,
			'doc'    => $last,
		);
	}

	/**
	 * Changes the document like update(), and lets the change REFUSE with a closed word instead of saying "nothing to do": the engine of a publication that is guarded by a value of the document it is
	 * given (the publication epoch, see Results and History). update() is unchanged and every caller of it means what it always meant: a null from its callback is "no change", whatever the reason, and
	 * would reach a publisher as a write that was not needed; a refusal reaches the publisher here, with its word, as the status REFUSED, so that it can never be taken for "unchanged" and reported
	 * as stored.
	 *
	 * The callback is judged on a document read fresh, in each attempt, and has to be pure (no request, no clock, no other store, no hook). It answers one of: the new document (written by one compare-and-swap
	 * on the exact bytes that were read, from a fresh read again when it loses, at most four attempts), null (UNCHANGED, as update()), or a closed lower case word (a refusal: REFUSED at once, with
	 * "reason" set to the word, nothing written and no further attempt, because the refusal was decided on the freshest document there is). A word that is not a plain lower case word of at most 30
	 * characters is replaced by "refused". A row that cannot be used is BLOCKED before the callback is called, as in update().
	 *
	 * @param Closure(T): (T|string|null) $change Returns the new document, a refusal word, or null for no change. It must be pure.
	 * @return array{status: string, state: string, doc: T|null, reason: string} The outcome, the state of the stored row, the document as it is now (the new one when applied, the last one read otherwise, null when none could be read) and the word of the refusal (empty unless REFUSED).
	 */
	public function guarded( Closure $change ): array {
		$last  = null;
		$state = self::ABSENT;

		for ( $try = 0; $try < self::ATTEMPTS; ++$try ) {
			$read  = $this->read( true );
			$state = $read['state'];

			if ( null === $read['doc'] ) {
				return array(
					'status' => self::BLOCKED,
					'state'  => $state,
					'doc'    => null,
					'reason' => '',
				);
			}

			$last = $read['doc'];
			$next = $change( $last );

			if ( is_string( $next ) ) {
				return array(
					'status' => self::REFUSED,
					'state'  => $state,
					'doc'    => $last,
					'reason' => 1 === preg_match( '/^[a-z][a-z0-9_]{0,29}$/D', $next ) ? $next : 'refused',
				);
			}

			if ( null === $next ) {
				return array(
					'status' => self::UNCHANGED,
					'state'  => $state,
					'doc'    => $last,
					'reason' => '',
				);
			}

			$written = $this->docs->write( $next->to_array(), $read['raw'] );

			if ( Documents::SAVED === $written ) {
				return array(
					'status' => self::APPLIED,
					'state'  => $state,
					'doc'    => $next,
					'reason' => '',
				);
			}

			if ( Documents::STALE !== $written ) {
				return array(
					'status' => self::FAILED,
					'state'  => $state,
					'doc'    => $last,
					'reason' => '',
				);
			}
		}

		return array(
			'status' => self::CONFLICT,
			'state'  => $state,
			'doc'    => $last,
			'reason' => '',
		);
	}
}
