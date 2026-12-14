<?php
/**
 * The encrypted store of the IndexNow key.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\IndexNow;

use MagneroSEO\Domain\Connections\Cipher;
use MagneroSEO\Domain\Connections\Documents;
use MagneroSEO\Domain\Connections\KeyMaterial;

/**
 * The key as one authenticated ciphertext in one stored document {v, rev, kid, n, c} of a row of its own, sealed with the very key material and
 * cipher the secret store of the connections uses (the server key or the six salts of wp-config.php, bound to the blog and the configured origin;
 * never the salts WordPress keeps in the database). The row name, the scope, the revision and the key id are bound into the ciphertext as
 * associated data, so a ciphertext moved to another row, another site or another revision does not open.
 *
 * Why an encrypted store for a key that is served to anyone who asks for its exact address: because the site must be the one to decide when that
 * address exists. A copy of the database, an export or a backup does not reveal which key is active, and a restored copy on another site (another
 * configured origin) cannot serve it. While the key file is served the key is public by design; nothing here is a claim that it is confidential.
 *
 * What a read can say (the state): EMPTY (nothing stored and a server key exists), OPEN (readable), NO_KEY (no usable server key), KEY_CHANGED (stored
 * under another server key or scope), CORRUPT (not a document this build wrote), NEWER (a version this build does not know), NO_CIPHER (no libsodium),
 * FAILED (the storage could not say what is stored: a failed or dropped query, or a value too large to be read within the bound of the storage; the key and the raw
 * text are null, and nothing is known about the row).
 * Only EMPTY and OPEN can be written; every other state (FAILED included) keeps the stored value exactly as it is, and nothing is ever written over an unreadable
 * ciphertext. The one way out is discard(), a separate deliberate step that deletes the row only while it still holds the exact bytes that were read,
 * and only for KEY_CHANGED or CORRUPT (a damaged row whose bytes the read did not give is not discarded). remove() ends a key that opens, by the same exact bytes. Neither says
 * that the row is gone unless a read that follows the delete proves it absent, whatever the delete itself answered (SAVED), and neither calls a delete that did not end as given
 * undone or done: the same bytes still stored are FAILED, another existing row is STALE, and a storage that cannot say is FAILED. The delete and the read are two statements, so
 * SAVED says that the row was absent when it was read back.
 */
final class KeyVault {

	public const EMPTY       = 'empty';
	public const OPEN        = 'open';
	public const NO_KEY      = 'no_key';
	public const KEY_CHANGED = 'key_changed';
	public const CORRUPT     = 'corrupt';
	public const NEWER       = 'newer';
	public const NO_CIPHER   = 'no_cipher';

	public const SAVED   = 'saved';
	public const STALE   = 'stale';
	public const BLOCKED = 'blocked';
	public const FAILED  = 'failed';

	/**
	 * The version of the stored document.
	 */
	public const VERSION = 1;

	/**
	 * Creates the store.
	 *
	 * @param Documents   $store The storage of the one document.
	 * @param KeyMaterial $key   The server key material.
	 * @param string      $name  The name of the stored row; it is part of what the ciphertext is bound to.
	 * @param string      $scope The installation the ciphertext belongs to (the blog ID and the configured origin).
	 */
	public function __construct(
		private readonly Documents $store,
		private readonly KeyMaterial $key,
		private readonly string $name,
		private readonly string $scope,
	) {
	}

	/**
	 * Where the server key comes from (a KeyMaterial word).
	 */
	public function key_source(): string {
		return $this->key->source();
	}

	/**
	 * Why an explicit server key was set aside, an empty text when it was not.
	 */
	public function key_problem(): string {
		return $this->key->problem();
	}

	/**
	 * Reads the stored key.
	 *
	 * @param bool $fresh Whether to read the database row itself (the basis of a write) or the options cache (the route that serves the file).
	 * @return array{state: string, key: string|null, raw: string|null, rev: int}
	 */
	public function read( bool $fresh = true ): array {
		$stored = $fresh ? $this->store->fresh() : $this->store->cached();
		$raw    = $stored['raw'];

		if ( ! Cipher::available() ) {
			return self::answer( self::NO_CIPHER, null, $raw, 0 );
		}

		if ( Documents::ABSENT === $stored['status'] ) {
			return self::answer( $this->key->usable() ? self::EMPTY : self::NO_KEY, null, null, 0 );
		}

		// A storage that could not say what is stored says nothing about the row: not empty, not damaged, and never the basis of a write or of a delete.
		if ( Documents::UNAVAILABLE === $stored['status'] ) {
			return self::answer( self::FAILED, null, null, 0 );
		}

		$document = $stored['document'];

		if ( Documents::PRESENT !== $stored['status'] || null === $document ) {
			return self::answer( self::CORRUPT, null, $raw, 0 );
		}

		if ( is_int( $document['v'] ?? null ) && $document['v'] > self::VERSION ) {
			return self::answer( self::NEWER, null, $raw, 0 );
		}

		$envelope = self::envelope( $document );

		if ( null === $envelope ) {
			return self::answer( self::CORRUPT, null, $raw, 0 );
		}

		$material = $this->key->key();

		if ( null === $material ) {
			return self::answer( self::NO_KEY, null, $raw, $envelope['rev'] );
		}

		if ( $envelope['kid'] !== $this->key->id() ) {
			return self::answer( self::KEY_CHANGED, null, $raw, $envelope['rev'] );
		}

		$plain = Cipher::open( $envelope['n'], $envelope['c'], $material, $this->aad( $envelope['rev'], $envelope['kid'] ) );

		return null === $plain || ! Key::is_valid( $plain ) ? self::answer( self::CORRUPT, null, $raw, $envelope['rev'] ) : self::answer( self::OPEN, $plain, $raw, $envelope['rev'] );
	}

	/**
	 * Seals and stores a key, based on a read(). The state of the basis must be EMPTY or OPEN.
	 *
	 * @param string                                                             $key   The key.
	 * @param array{state: string, key: string|null, raw: string|null, rev: int} $basis What read() returned before the change was made.
	 * @return string One of SAVED, STALE, BLOCKED, FAILED.
	 */
	public function put( #[\SensitiveParameter] string $key, array $basis ): string {
		$material = $this->key->key();

		if ( null === $material || ! in_array( $basis['state'], array( self::EMPTY, self::OPEN ), true ) || ! Key::is_valid( $key ) ) {
			return self::BLOCKED;
		}

		$rev    = $basis['rev'] + 1;
		$kid    = $this->key->id();
		$sealed = Cipher::seal( $key, $material, $this->aad( $rev, $kid ) );

		if ( null === $sealed ) {
			return self::FAILED;
		}

		$document = array(
			'v'   => self::VERSION,
			'rev' => $rev,
			'kid' => $kid,
			'n'   => $sealed['n'],
			'c'   => $sealed['c'],
		);

		return match ( $this->store->write( $document, $basis['raw'] ) ) {
			Documents::SAVED => self::SAVED,
			Documents::STALE => self::STALE,
			default => self::FAILED,
		};
	}

	/**
	 * Removes the stored key (the row is deleted) while it still holds exactly the bytes of the read and opens. It is the undo of a first key whose
	 * configuration row could not be written, never a way past a store that cannot be opened (that is discard()). A delete that did not end as given is not reported as
	 * done: SAVED only when a read that follows the delete proves the row absent, whatever the delete itself answered.
	 *
	 * @param array{state: string, key: string|null, raw: string|null, rev: int} $basis What read() returned.
	 * @return string One of SAVED (the storage proved the row absent after the delete), STALE (another existing row), BLOCKED, FAILED (the same bytes are still stored, or the storage cannot say).
	 */
	public function remove( array $basis ): string {
		if ( self::OPEN !== $basis['state'] || null === $basis['raw'] ) {
			return self::BLOCKED;
		}

		return $this->delete_exact( $basis['raw'] );
	}

	/**
	 * Deletes the stored row while it still holds exactly the bytes of the read, for a store whose server key is gone for good (KEY_CHANGED) or
	 * whose value is damaged (CORRUPT). Nothing that opens, that a newer build wrote, that the storage could not read (FAILED) or that is locked only because the server has
	 * no key or no cipher right now is ever deleted. A damaged row whose bytes the read did not give (raw is null) is not discarded: without the exact bytes there is nothing to
	 * delete "while it still holds". A store that was read as EMPTY has nothing to discard, and that is said only after the storage proves the row absent now.
	 *
	 * @param array{state: string, key: string|null, raw: string|null, rev: int} $basis What read() returned.
	 * @return string SAVED when the storage proves the row absent, otherwise STALE, BLOCKED or FAILED.
	 */
	public function discard( array $basis ): string {
		if ( self::EMPTY === $basis['state'] ) {
			return $this->absent( null );
		}

		if ( ! in_array( $basis['state'], array( self::KEY_CHANGED, self::CORRUPT ), true ) || null === $basis['raw'] ) {
			return self::BLOCKED;
		}

		return $this->delete_exact( $basis['raw'] );
	}

	/**
	 * Deletes the row by its exact bytes and says SAVED only when a read that follows proves it absent. What the delete itself answers (true when it counted a deleted row, false
	 * for everything else) is not taken for the proof in either case. The two statements are not one transaction: SAVED says the row was absent when it was read back.
	 *
	 * @param string $raw The exact stored text that was read.
	 * @return string SAVED, STALE (the read back found another existing row) or FAILED (it found the same bytes still stored, or could not say).
	 */
	private function delete_exact( string $raw ): string {
		$this->store->delete( $raw );

		return $this->absent( $raw );
	}

	/**
	 * What the storage says now about a row that was deleted, or that was read as empty: SAVED only for a row that the storage proves absent; the same bytes still stored are
	 * FAILED, another existing row is STALE, and a storage that cannot say (UNAVAILABLE, or an answer that is none of the four statuses it knows) is FAILED.
	 *
	 * @param string|null $raw The bytes the delete was based on, null for a store that was read as empty.
	 */
	private function absent( ?string $raw ): string {
		$now = $this->store->fresh();

		if ( Documents::ABSENT === $now['status'] ) {
			return self::SAVED;
		}

		if ( Documents::PRESENT === $now['status'] || Documents::INVALID === $now['status'] ) {
			return null !== $raw && $now['raw'] === $raw ? self::FAILED : self::STALE;
		}

		return self::FAILED;
	}

	/**
	 * The associated data a ciphertext is bound to.
	 *
	 * @param int    $rev The revision.
	 * @param string $kid The key id.
	 */
	private function aad( int $rev, string $kid ): string {
		return 'magneroseo-indexnow-key|' . self::VERSION . '|' . $this->scope . '|' . $this->name . '|' . $rev . '|' . $kid;
	}

	/**
	 * Reads the envelope fields; null when the document is not exactly {v, rev, kid, n, c} of version 1.
	 *
	 * @param array<array-key, mixed> $document The decoded document.
	 * @return array{rev: int, kid: string, n: string, c: string}|null
	 */
	private static function envelope( array $document ): ?array {
		if ( array_keys( $document ) !== array( 'v', 'rev', 'kid', 'n', 'c' ) || self::VERSION !== $document['v'] ) {
			return null;
		}

		$valid = is_int( $document['rev'] ) && $document['rev'] >= 1
			&& is_string( $document['kid'] ) && 1 === preg_match( '/^[0-9a-f]{16}$/D', $document['kid'] )
			&& is_string( $document['n'] ) && is_string( $document['c'] );

		return $valid
			? array(
				'rev' => (int) $document['rev'],
				'kid' => (string) $document['kid'],
				'n'   => (string) $document['n'],
				'c'   => (string) $document['c'],
			)
			: null;
	}

	/**
	 * One answer of read().
	 *
	 * @param string      $state The state.
	 * @param string|null $key   The key, only when the state is OPEN.
	 * @param string|null $raw   The exact stored text.
	 * @param int         $rev   The revision of the stored envelope, 0 when none could be read.
	 * @return array{state: string, key: string|null, raw: string|null, rev: int}
	 */
	private static function answer( string $state, #[\SensitiveParameter] ?string $key, ?string $raw, int $rev ): array {
		return array(
			'state' => $state,
			'key'   => $key,
			'raw'   => $raw,
			'rev'   => $rev,
		);
	}
}
