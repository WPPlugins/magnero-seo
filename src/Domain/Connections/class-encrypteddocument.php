<?php
/**
 * The one encrypted document engine of the secret stores.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Connections;

/**
 * One secret payload as one authenticated ciphertext in one stored document: {v, [header], rev, kid, n, c}, where kid is the fingerprint of the key that sealed it,
 * n the nonce and c the ciphertext (hexadecimal), and the installation scope (the blog ID and the configured origin), the row name, the revision and the key id (and,
 * for a typed document, its kind and version) are bound into the ciphertext as associated data; the key itself is bound to the same scope (see KeyMaterial). No secret
 * is ever stored outside c, and the document holds no hint of a value (no length, no prefix). This is the engine that every secret store of the plugin shares: the Google
 * secrets (Vault, over GoogleSecretCodec) and the credentials of the services (CredentialVault, over ServiceCredentialCodec) differ only by the codec they give it, never
 * by a second copy of the encryption, the compare-and-swap or the states. The cipher, the key derivation and the storage are the existing ones, unchanged.
 *
 * What a read can say (the state): EMPTY (nothing stored and a key exists: a first save creates it), OPEN (readable), NO_KEY (no usable key, so nothing can be read or
 * written), KEY_CHANGED (stored under another key: the salts or the explicit key changed), CORRUPT (not a document this build wrote, written for another row, installation,
 * kind or version, or it does not open under the right key, or it is larger than any document this codec writes), NEWER (a version this build does not know), NO_CIPHER
 * (neither sodium nor its compat library exists), FAILED (the storage could not be read: a failed or suppressed query, a value too large to read within the bound of the
 * storage). Only EMPTY and OPEN can be written. Every other state keeps the stored value exactly as it is: nothing is ever written over an unreadable, newer or unavailable
 * ciphertext, so putting the old key back (or restoring the salts, or the database) opens it again. A storage that cannot be read is never "empty".
 *
 * The one way out when the key is lost for good is discard(), a separate deliberate step that deletes the row only while it still holds the exact bytes that were read,
 * and only for KEY_CHANGED or CORRUPT (never for a NEWER one, and never for NO_KEY, NO_CIPHER or FAILED, which a server that gets its key, its cipher or its database
 * back resolves by itself). remove() is the deliberate removal of a document that opens (the disconnect of a single credential). Both delete by the exact bytes, and
 * neither says that the row is gone unless a read that follows the delete proves it absent, whatever the delete itself answered: the same bytes still stored are FAILED, another
 * existing row is STALE, and a storage that cannot say is FAILED, never SAVED. The delete and the read are two statements: SAVED says the row was absent when it was read back.
 *
 * A write is based on a read(): it wins only while the stored text is the exact one the read returned (the compare-and-swap of the storage). The outcomes: SAVED, STALE
 * (the stored text is not the one the change was based on: nothing was changed), BLOCKED (the state does not allow the change: nothing was changed) and FAILED (the change did
 * not end as given). save_tracked() also gives the basis of the write that was made, read back, so that a caller who has to undo it can do so by compare-and-swap on those
 * bytes and can never overwrite what somebody else stored after it.
 */
final class EncryptedDocument {

	/**
	 * Nothing is stored and a key exists.
	 */
	public const EMPTY = 'empty';

	/**
	 * A ciphertext is stored and opens.
	 */
	public const OPEN = 'open';

	/**
	 * There is no usable key.
	 */
	public const NO_KEY = 'no_key';

	/**
	 * The stored ciphertext was sealed under another key.
	 */
	public const KEY_CHANGED = 'key_changed';

	/**
	 * The stored value is damaged, belongs to another row or kind, or was not written by this build.
	 */
	public const CORRUPT = 'corrupt';

	/**
	 * The stored value is of a newer version.
	 */
	public const NEWER = 'newer';

	/**
	 * The cipher is not available in this PHP.
	 */
	public const NO_CIPHER = 'no_cipher';

	/**
	 * The change was made.
	 */
	public const SAVED = 'saved';

	/**
	 * The stored text is not the one the change was based on: nothing was changed.
	 */
	public const STALE = 'stale';

	/**
	 * The state does not allow the change: nothing was changed.
	 */
	public const BLOCKED = 'blocked';

	/**
	 * As a state of a read: the storage could not be read (nothing is known about the row). As an outcome: the change did not end as given.
	 */
	public const FAILED = 'failed';

	/**
	 * The bytes of the authentication tag that a ciphertext carries on top of its plain text.
	 */
	private const TAG_BYTES = 16;

	/**
	 * Creates the engine.
	 *
	 * @param Documents   $store The storage of the one document.
	 * @param KeyMaterial $key   The key.
	 * @param SecretCodec $codec What the payload is: its envelope, its associated data and its schema.
	 * @param string      $name  The name of the stored row; it is part of what the ciphertext is bound to.
	 * @param string      $scope The installation the ciphertext belongs to (the blog ID and the configured origin); it is part of what the ciphertext is bound to.
	 */
	public function __construct(
		private readonly Documents $store,
		private readonly KeyMaterial $key,
		private readonly SecretCodec $codec,
		private readonly string $name,
		private readonly string $scope,
	) {
	}

	/**
	 * The fingerprint of the key in use, empty without a key.
	 */
	public function key_id(): string {
		return $this->key->id();
	}

	/**
	 * Where the key comes from (a KeyMaterial word).
	 */
	public function key_source(): string {
		return $this->key->source();
	}

	/**
	 * Why an explicit key was set aside, empty when it was not.
	 */
	public function key_problem(): string {
		return $this->key->problem();
	}

	/**
	 * Reads the stored payload from the storage itself.
	 *
	 * @return array{state: string, payload: object|null, raw: string|null, rev: int}
	 */
	public function read(): array {
		$stored = $this->store->fresh();
		$raw    = $stored['raw'];

		if ( ! Cipher::available() ) {
			return self::answer( self::NO_CIPHER, null, $raw, 0 );
		}

		if ( Documents::ABSENT === $stored['status'] ) {
			$usable = $this->key->usable();

			return self::answer( $usable ? self::EMPTY : self::NO_KEY, $usable ? $this->codec->empty() : null, null, 0 );
		}

		// A storage that could not be read says nothing about the row: not empty, not damaged, and never a reason to write or to delete.
		if ( Documents::UNAVAILABLE === $stored['status'] ) {
			return self::answer( self::FAILED, null, null, 0 );
		}

		$document = $stored['document'];

		if ( Documents::PRESENT !== $stored['status'] || null === $document ) {
			return self::answer( self::CORRUPT, null, $raw, 0 );
		}

		if ( $this->codec->newer( $document ) ) {
			return self::answer( self::NEWER, null, $raw, 0 );
		}

		$envelope = $this->envelope( $document );

		if ( null === $envelope ) {
			return self::answer( self::CORRUPT, null, $raw, 0 );
		}

		$key = $this->key->key();

		if ( null === $key ) {
			return self::answer( self::NO_KEY, null, $raw, $envelope['rev'] );
		}

		if ( $envelope['kid'] !== $this->key->id() ) {
			return self::answer( self::KEY_CHANGED, null, $raw, $envelope['rev'] );
		}

		// The size of a ciphertext is bounded before anything is decrypted or decoded: no document this codec writes is larger.
		if ( strlen( $envelope['c'] ) > 2 * ( $this->codec->max_plain() + self::TAG_BYTES ) ) {
			return self::answer( self::CORRUPT, null, $raw, $envelope['rev'] );
		}

		$plain   = Cipher::open( $envelope['n'], $envelope['c'], $key, $this->codec->aad( $this->scope, $this->name, $envelope['rev'], $envelope['kid'] ) );
		$payload = null === $plain || strlen( $plain ) > $this->codec->max_plain() ? null : $this->codec->decode( $plain );

		return null === $payload ? self::answer( self::CORRUPT, null, $raw, $envelope['rev'] ) : self::answer( self::OPEN, $payload, $raw, $envelope['rev'] );
	}

	/**
	 * The one writer of the plain text of a payload: compact JSON with unescaped slashes and Unicode, exactly what the Google store has always sealed, for every codec. It fails
	 * closed: a payload that cannot be encoded as it is, or whose text is longer than the bound, gives null and nothing is sealed.
	 *
	 * @param array<array-key, mixed> $payload The payload as an array.
	 * @param int                     $max     The most bytes of the text.
	 */
	public static function json( #[\SensitiveParameter] array $payload, int $max ): ?string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure writer of the payload that is sealed on the next line of the caller (no WordPress call in the domain); wp_json_encode() retries a failed encoding on a sanitised copy, which would seal something other than what was given, while this must fail closed.
		$plain = json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

		return is_string( $plain ) && strlen( $plain ) <= $max ? $plain : null;
	}

	/**
	 * Seals and stores a payload, based on a read().
	 *
	 * @param object                                                                 $payload The payload to store.
	 * @param array{state: string, payload: object|null, raw: string|null, rev: int} $basis   What read() returned before the change was made.
	 * @return string One of SAVED, STALE, BLOCKED, FAILED.
	 */
	public function save( #[\SensitiveParameter] object $payload, array $basis ): string {
		return $this->put( $payload, $basis )['outcome'];
	}

	/**
	 * Like save(), and for a write that was made it also gives the basis of that very write: the state OPEN, the payload that was stored, the exact stored bytes and the
	 * revision, as read back, so that a caller who has to undo the write can do it by compare-and-swap on those bytes and can never overwrite what somebody else stored
	 * after it. The basis is null when the row does not hold this write any more by the time it is read back (a newer write, a damaged or newer value, a storage that
	 * cannot be read): such a write must not be undone, because undoing it would erase what came after it.
	 *
	 * @param object                                                                 $payload The payload to store.
	 * @param array{state: string, payload: object|null, raw: string|null, rev: int} $basis   What read() returned before the change was made.
	 * @return array{outcome: string, basis: array{state: string, payload: object|null, raw: string|null, rev: int}|null} The outcome of save() and the basis of the write.
	 */
	public function save_tracked( #[\SensitiveParameter] object $payload, array $basis ): array {
		$put = $this->put( $payload, $basis );

		if ( self::SAVED !== $put['outcome'] || null === $put['document'] ) {
			return array(
				'outcome' => $put['outcome'],
				'basis'   => null,
			);
		}

		// The stored document is this write only while it is, field by field, the one that was written: it carries a fresh nonce and the next
		// revision, so no other write can be mistaken for it.
		$stored = $this->store->fresh();
		$mine   = Documents::PRESENT === $stored['status'] && $stored['document'] === $put['document'] && is_string( $stored['raw'] );

		return array(
			'outcome' => self::SAVED,
			'basis'   => $mine ? self::answer( self::OPEN, $payload, (string) $stored['raw'], (int) $put['document']['rev'] ) : null,
		);
	}

	/**
	 * Removes the stored document that opens (the deliberate end of a single credential), while the row still holds exactly the bytes of the read. It is never a way past a
	 * store that cannot be opened (that is discard()).
	 *
	 * @param array{state: string, payload: object|null, raw: string|null, rev: int} $basis What read() returned.
	 * @return string SAVED when the storage proves the row absent afterwards, otherwise STALE, BLOCKED or FAILED.
	 */
	public function remove( array $basis ): string {
		if ( self::OPEN !== $basis['state'] || null === $basis['raw'] ) {
			return self::BLOCKED;
		}

		return $this->delete_exact( $basis['raw'] );
	}

	/**
	 * Deletes the stored row while it still holds exactly the bytes of the read, for a store whose key is gone for good (KEY_CHANGED) or whose value is damaged (CORRUPT).
	 * Nothing is ever deleted that opens, that a newer build wrote, that cannot be read, or that is locked only because this server has no key or no cipher right now
	 * (NO_KEY, NO_CIPHER, FAILED): there the right step is to give the server its key, its cipher or its database back. A damaged row whose bytes the read did not give
	 * (raw is null) is not discarded: without the exact bytes there is nothing to delete "while it still holds". A store that was read as EMPTY has nothing to discard, and
	 * that is said only after the storage proves the row absent now.
	 *
	 * @param array{state: string, payload: object|null, raw: string|null, rev: int} $basis What read() returned.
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
	 * Seals and stores a payload, based on a read(), and says what was written.
	 *
	 * @param object                                                                 $payload The payload to store.
	 * @param array{state: string, payload: object|null, raw: string|null, rev: int} $basis   What read() returned before the change was made.
	 * @return array{outcome: string, document: array<string, int|string>|null} One of SAVED, STALE, BLOCKED, FAILED and the document that was written (SAVED only).
	 */
	private function put( #[\SensitiveParameter] object $payload, array $basis ): array {
		$key = $this->key->key();

		if ( null === $key || ! in_array( $basis['state'], array( self::EMPTY, self::OPEN ), true ) ) {
			return array(
				'outcome'  => self::BLOCKED,
				'document' => null,
			);
		}

		$plain = $this->codec->encode( $payload );

		if ( null === $plain || strlen( $plain ) > $this->codec->max_plain() ) {
			return array(
				'outcome'  => self::FAILED,
				'document' => null,
			);
		}

		$rev    = $basis['rev'] + 1;
		$kid    = $this->key->id();
		$sealed = Cipher::seal( $plain, $key, $this->codec->aad( $this->scope, $this->name, $rev, $kid ) );

		if ( null === $sealed ) {
			return array(
				'outcome'  => self::FAILED,
				'document' => null,
			);
		}

		$document = array( 'v' => $this->codec->version() ) + $this->codec->header() + array(
			'rev' => $rev,
			'kid' => $kid,
			'n'   => $sealed['n'],
			'c'   => $sealed['c'],
		);

		return match ( $this->store->write( $document, $basis['raw'] ) ) {
			Documents::SAVED => array(
				'outcome'  => self::SAVED,
				'document' => $document,
			),
			Documents::STALE => array(
				'outcome'  => self::STALE,
				'document' => null,
			),
			default => array(
				'outcome'  => self::FAILED,
				'document' => null,
			),
		};
	}

	/**
	 * Deletes the row by its exact bytes and says SAVED only when a read that follows proves it absent. What the delete itself answers (the storage says true when it
	 * counted a deleted row, false for everything else) is not taken for the proof in either case: the row is read again through the storage, and that read decides. The two
	 * statements are not one transaction, so SAVED says "the row was absent when it was read back", never that nothing could have been written between the two.
	 *
	 * @param string $raw The exact stored text that was read.
	 * @return string SAVED (the read back found no row), STALE (it found another existing row) or FAILED (it found the same bytes still stored, or could not say).
	 */
	private function delete_exact( string $raw ): string {
		$this->store->delete( $raw );

		return $this->absent( $raw );
	}

	/**
	 * What the storage says now about a row that was deleted, or that was read as empty: SAVED only for a row that the storage proves absent. A row that still holds the bytes that
	 * were to be deleted is FAILED (the delete did not end as given, whatever it answered), a row that holds anything else that exists is STALE (somebody else changed or
	 * created it), and a storage that cannot say (UNAVAILABLE, or any answer that is not one of the four statuses it knows) is FAILED: the claim "gone" is never made from a
	 * missing or unknown answer.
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
	 * Reads the envelope fields; null when the document is not exactly the envelope of this codec: its keys in order, its version and its header values.
	 *
	 * @param array<array-key, mixed> $document The decoded document.
	 * @return array{rev: int, kid: string, n: string, c: string}|null
	 */
	private function envelope( array $document ): ?array {
		$header = $this->codec->header();

		if ( array_keys( $document ) !== array_merge( array( 'v' ), array_keys( $header ), array( 'rev', 'kid', 'n', 'c' ) ) || $this->codec->version() !== $document['v'] ) {
			return null;
		}

		foreach ( $header as $field => $value ) {
			if ( $document[ $field ] !== $value ) {
				return null;
			}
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
	 * @param string      $state   The state.
	 * @param object|null $payload The payload, only when the state is EMPTY (the empty payload of a kind that has one) or OPEN.
	 * @param string|null $raw     The exact stored text.
	 * @param int         $rev     The revision of the stored envelope, 0 when none could be read.
	 * @return array{state: string, payload: object|null, raw: string|null, rev: int}
	 */
	private static function answer( string $state, #[\SensitiveParameter] ?object $payload, ?string $raw, int $rev ): array {
		return array(
			'state'   => $state,
			'payload' => $payload,
			'raw'     => $raw,
			'rev'     => $rev,
		);
	}
}
