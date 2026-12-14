<?php
/**
 * The encrypted store of the secrets.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Connections;

/**
 * The Google secrets (Secrets) as one authenticated ciphertext in one stored document: {v, rev, kid, n, c}, where kid is the fingerprint of the key that
 * sealed it, n the nonce and c the ciphertext (hexadecimal), and the installation scope (the blog ID and the configured origin), the row name, the
 * revision and the key id are bound into the ciphertext as associated data (the key itself is bound to the same scope, see KeyMaterial). No secret is ever stored outside c, and the document holds no hint of a value (no length, no prefix).
 *
 * This class is the typed Google adapter of the one encrypted document engine (EncryptedDocument, with GoogleSecretCodec): it keeps the public methods, the
 * words, the answer keys ("secrets") and the stored form exactly as they were, and holds no cryptography of its own. The envelope, the associated data
 * ("magneroseo-vault|1|scope|name|rev|kid"), the key derivation and the storage are unchanged, so every document this vault ever wrote still opens, and a read never rewrites it.
 *
 * What a read can say (the state): EMPTY (nothing stored and a key exists: a first save creates it), OPEN (readable), NO_KEY (no usable key, so
 * nothing can be read or written), KEY_CHANGED (stored under another key: the salts or the explicit key changed), CORRUPT (not a document this build
 * wrote, or it does not open under the right key), NEWER (a version this build does not know), NO_CIPHER (neither sodium nor its compat
 * library exists), FAILED (the storage could not be read: a failed or suppressed query, or a value too large to be read within the bound of the storage). Only EMPTY and OPEN can be written. Every other state keeps the stored value exactly as it is: nothing is ever written over an
 * unreadable ciphertext, so putting the old key back (or restoring the salts, or the database) opens it again. The one way out when the key is lost for good is
 * discard(), a separate deliberate step that deletes the row only while it still holds the exact bytes that were read, and only for KEY_CHANGED or
 * CORRUPT (never for a NEWER one, and never for NO_KEY, NO_CIPHER or FAILED, which a server that gets its key, its cipher or its database back resolves by itself); it says SAVED only when the storage proves the row absent.
 */
final class Vault {

	/**
	 * Nothing is stored and a key exists.
	 */
	public const EMPTY = EncryptedDocument::EMPTY;

	/**
	 * A ciphertext is stored and opens.
	 */
	public const OPEN = EncryptedDocument::OPEN;

	/**
	 * There is no usable key.
	 */
	public const NO_KEY = EncryptedDocument::NO_KEY;

	/**
	 * The stored ciphertext was sealed under another key.
	 */
	public const KEY_CHANGED = EncryptedDocument::KEY_CHANGED;

	/**
	 * The stored value is damaged or was not written by this build.
	 */
	public const CORRUPT = EncryptedDocument::CORRUPT;

	/**
	 * The stored value is of a newer version.
	 */
	public const NEWER = EncryptedDocument::NEWER;

	/**
	 * The cipher is not available in this PHP.
	 */
	public const NO_CIPHER = EncryptedDocument::NO_CIPHER;

	/**
	 * The change was made.
	 */
	public const SAVED = EncryptedDocument::SAVED;

	/**
	 * The stored text is not the one the change was based on: nothing was changed.
	 */
	public const STALE = EncryptedDocument::STALE;

	/**
	 * The state does not allow the change: nothing was changed.
	 */
	public const BLOCKED = EncryptedDocument::BLOCKED;

	/**
	 * As an outcome: the change did not end as given. As a state of a read: the storage could not be read, and nothing is known about the row.
	 */
	public const FAILED = EncryptedDocument::FAILED;

	/**
	 * The version of the stored document.
	 */
	public const VERSION = GoogleSecretCodec::VERSION;

	/**
	 * The one engine this store is.
	 *
	 * @var EncryptedDocument
	 */
	private EncryptedDocument $document;

	/**
	 * Creates the store.
	 *
	 * @param Documents   $store The storage of the one document.
	 * @param KeyMaterial $key   The key.
	 * @param string      $name  The name of the stored row; it is part of what the ciphertext is bound to.
	 * @param string      $scope The installation the ciphertext belongs to (the blog ID and the configured origin); it is part of what the ciphertext is bound to.
	 */
	public function __construct( Documents $store, KeyMaterial $key, string $name, string $scope ) {
		$this->document = new EncryptedDocument( $store, $key, new GoogleSecretCodec(), $name, $scope );
	}

	/**
	 * The fingerprint of the key in use, empty without a key.
	 */
	public function key_id(): string {
		return $this->document->key_id();
	}

	/**
	 * Where the key comes from (a KeyMaterial word).
	 */
	public function key_source(): string {
		return $this->document->key_source();
	}

	/**
	 * Why an explicit key was set aside, empty when it was not.
	 */
	public function key_problem(): string {
		return $this->document->key_problem();
	}

	/**
	 * Reads the stored secrets from the storage itself.
	 *
	 * @return array{state: string, secrets: Secrets|null, raw: string|null, rev: int}
	 */
	public function read(): array {
		$read = $this->document->read();

		return self::answer( $read['state'], $read['payload'] instanceof Secrets ? $read['payload'] : null, $read['raw'], $read['rev'] );
	}

	/**
	 * Seals and stores the secrets, based on a read().
	 *
	 * @param Secrets                                                                 $secrets The secrets to store.
	 * @param array{state: string, secrets: Secrets|null, raw: string|null, rev: int} $basis   What read() returned before the change was made.
	 * @return string One of SAVED, STALE, BLOCKED, FAILED.
	 */
	public function save( Secrets $secrets, array $basis ): string {
		return $this->document->save( $secrets, self::basis( $basis ) );
	}

	/**
	 * Like save(), and for a write that was made it also gives the basis of that very write: the state OPEN, the secrets that were stored, the exact
	 * stored bytes and the revision, as read back, so that a caller who has to undo the write can do it by compare-and-swap on those bytes and can never
	 * overwrite what somebody else stored after it. The basis is null when the row does not hold this write any more by the time it is read back (a
	 * newer write, a damaged or newer value): such a write must not be undone, because undoing it would erase what came after it.
	 *
	 * @param Secrets                                                                 $secrets The secrets to store.
	 * @param array{state: string, secrets: Secrets|null, raw: string|null, rev: int} $basis   What read() returned before the change was made.
	 * @return array{outcome: string, basis: array{state: string, secrets: Secrets|null, raw: string|null, rev: int}|null} The outcome of save() and the basis of the write.
	 */
	public function save_tracked( Secrets $secrets, array $basis ): array {
		$put   = $this->document->save_tracked( $secrets, self::basis( $basis ) );
		$mine  = $put['basis'];
		$right = null !== $mine && $mine['payload'] instanceof Secrets ? self::answer( $mine['state'], $mine['payload'], $mine['raw'], $mine['rev'] ) : null;

		return array(
			'outcome' => $put['outcome'],
			'basis'   => $right,
		);
	}

	/**
	 * Deletes the stored row while it still holds exactly the bytes of the read, for a store whose key is gone for good (KEY_CHANGED) or whose
	 * value is damaged (CORRUPT). Nothing is ever deleted that opens, that a newer build wrote, that cannot be read, or that is locked only because this server has no
	 * key or no cipher right now (NO_KEY, NO_CIPHER, FAILED): there the right step is to give the server its key back, after which the store opens (or reads as
	 * KEY_CHANGED, and then it may be discarded). An open store changes through save() (without the secret that goes), and a newer one is left alone. A damaged row whose
	 * bytes the read did not give is not discarded (BLOCKED), and SAVED is said only when the storage proves the row absent, never because the read held no bytes.
	 *
	 * @param array{state: string, secrets: Secrets|null, raw: string|null, rev: int} $basis What read() returned.
	 * @return string SAVED when the row is gone (proven by the storage) or an empty store has nothing to discard, otherwise STALE, BLOCKED or FAILED.
	 */
	public function discard( array $basis ): string {
		return $this->document->discard( self::basis( $basis ) );
	}

	/**
	 * The basis of the engine from a basis of this store (the same answer, with the payload under its own name).
	 *
	 * @param array{state: string, secrets: Secrets|null, raw: string|null, rev: int} $basis What read() returned.
	 * @return array{state: string, payload: object|null, raw: string|null, rev: int}
	 */
	private static function basis( array $basis ): array {
		return array(
			'state'   => $basis['state'],
			'payload' => $basis['secrets'],
			'raw'     => $basis['raw'],
			'rev'     => $basis['rev'],
		);
	}

	/**
	 * One answer of read().
	 *
	 * @param string       $state   The state.
	 * @param Secrets|null $secrets The secrets, only when the state is EMPTY or OPEN.
	 * @param string|null  $raw     The exact stored text.
	 * @param int          $rev     The revision of the stored envelope, 0 when none could be read.
	 * @return array{state: string, secrets: Secrets|null, raw: string|null, rev: int}
	 */
	private static function answer( string $state, ?Secrets $secrets, ?string $raw, int $rev ): array {
		return array(
			'state'   => $state,
			'secrets' => $secrets,
			'raw'     => $raw,
			'rev'     => $rev,
		);
	}
}
