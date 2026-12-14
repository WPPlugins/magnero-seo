<?php
/**
 * The encrypted store of the credential of one external service.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Connections;

use InvalidArgumentException;

/**
 * The typed API of the credentials of the services: one store for ONE service of the closed set (ServiceCredential::PROVIDERS), over the one encrypted document engine
 * (EncryptedDocument, with ServiceCredentialCodec), the same cipher, the same key (KeyMaterial) bound to the same installation scope, and the same compare-and-swap on the exact
 * stored text as the Google secrets. There is no copy of the cryptography here, no free form value and no way to name a different service, associated data or schema: the service
 * is fixed when the store is built, a credential of another service is refused (BLOCKED), and the stored document names its service and its payload version in the clear and in
 * the associated data of the ciphertext.
 *
 * Each service has a row of its own, which the code that builds the store registers (the name is the row; it is also part of what the ciphertext is bound to), and so a Slack
 * store never reads a PageSpeed row and none of them ever reads the row of the Google secrets: reading one service reveals nothing of any other credential and nothing of the OAuth
 * payload. A store never writes unless the caller proves it with a read() of the same store (the basis), and never writes over an unreadable, damaged, newer or unavailable row.
 *
 * What a read can say is the state of the engine: EMPTY (nothing stored and a key exists), OPEN (the credential is readable), NO_KEY, KEY_CHANGED, CORRUPT (also: a row of another service
 * or another payload shape), NEWER, NO_CIPHER and FAILED (the storage could not be read). The outcomes of a change are SAVED, STALE (a competing write won: nothing was changed), BLOCKED and
 * FAILED. Only EMPTY and OPEN can be written. A state is not a mask: nothing here tells the length, the prefix or the digest of a secret, and the caller shows "stored" or "not stored"
 * from the state alone.
 *
 * The caller holds the rest of the contract: it checks, before it uses a credential and again before it publishes the result of a call made with it, that the credential is bound to the
 * configuration that is in use now (ServiceCredential::bound_to()) and that the key id of the store is still the one it read under (key_id()); it saves a credential only after the
 * administrator gate of its own management path; and it never copies a row to another site or into an export.
 */
final class CredentialVault {

	/**
	 * Nothing is stored and a key exists.
	 */
	public const EMPTY = EncryptedDocument::EMPTY;

	/**
	 * A credential is stored and opens.
	 */
	public const OPEN = EncryptedDocument::OPEN;

	/**
	 * There is no usable key.
	 */
	public const NO_KEY = EncryptedDocument::NO_KEY;

	/**
	 * The stored credential was sealed under another key.
	 */
	public const KEY_CHANGED = EncryptedDocument::KEY_CHANGED;

	/**
	 * The stored value is damaged, belongs to another service, or was not written by this build.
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
	 * As an outcome: the change did not end as given. As a state of a read: the storage could not be read.
	 */
	public const FAILED = EncryptedDocument::FAILED;

	/**
	 * The one engine this store is.
	 *
	 * @var EncryptedDocument
	 */
	private EncryptedDocument $document;

	/**
	 * Creates the store of one service.
	 *
	 * @param Documents   $store    The storage of the one document.
	 * @param KeyMaterial $key      The key (the one of the secret stores of the installation).
	 * @param string      $provider The service: one of ServiceCredential::PROVIDERS.
	 * @param string      $name     The name of the stored row, a registered one of its own for this service; it is part of what the ciphertext is bound to.
	 * @param string      $scope    The installation the ciphertext belongs to (the blog ID and the configured origin); it is part of what the ciphertext is bound to.
	 * @throws InvalidArgumentException When the service is not one of the closed set or the row name is not the name of a row of the plugin.
	 */
	public function __construct( Documents $store, KeyMaterial $key, private readonly string $provider, string $name, string $scope ) {
		if ( 1 !== preg_match( '/^magneroseo_[a-z0-9_]{1,64}$/D', $name ) ) {
			$error = new InvalidArgumentException( 'A credential store needs the name of a row of the plugin.' );

			throw $error;
		}

		$this->document = new EncryptedDocument( $store, $key, new ServiceCredentialCodec( $provider ), $name, $scope );
	}

	/**
	 * The service of this store.
	 */
	public function provider(): string {
		return $this->provider;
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
	 * Reads the stored credential from the storage itself.
	 *
	 * @return array{state: string, credential: ServiceCredential|null, raw: string|null, rev: int} The credential only when the state is OPEN.
	 */
	public function read(): array {
		$read = $this->document->read();

		return self::answer( $read['state'], $read['payload'] instanceof ServiceCredential ? $read['payload'] : null, $read['raw'], $read['rev'] );
	}

	/**
	 * Seals and stores the credential of this service, based on a read().
	 *
	 * @param ServiceCredential                                                                    $credential The credential to store.
	 * @param array{state: string, credential: ServiceCredential|null, raw: string|null, rev: int} $basis      What read() returned before the change was made.
	 * @return string One of SAVED, STALE, BLOCKED, FAILED.
	 */
	public function save( ServiceCredential $credential, array $basis ): string {
		return $credential->provider() === $this->provider ? $this->document->save( $credential, self::basis( $basis ) ) : self::BLOCKED;
	}

	/**
	 * Like save(), and for a write that was made it also gives the basis of that very write (see EncryptedDocument::save_tracked()), so that a caller who has to undo it can do so by
	 * compare-and-swap on those bytes and can never overwrite what somebody else stored after it. The basis is null when the row does not hold this write any more.
	 *
	 * @param ServiceCredential                                                                    $credential The credential to store.
	 * @param array{state: string, credential: ServiceCredential|null, raw: string|null, rev: int} $basis      What read() returned before the change was made.
	 * @return array{outcome: string, basis: array{state: string, credential: ServiceCredential|null, raw: string|null, rev: int}|null} The outcome of save() and the basis of the write.
	 */
	public function save_tracked( ServiceCredential $credential, array $basis ): array {
		if ( $credential->provider() !== $this->provider ) {
			return array(
				'outcome' => self::BLOCKED,
				'basis'   => null,
			);
		}

		$put  = $this->document->save_tracked( $credential, self::basis( $basis ) );
		$mine = $put['basis'];

		return array(
			'outcome' => $put['outcome'],
			'basis'   => null !== $mine && $mine['payload'] instanceof ServiceCredential ? self::answer( $mine['state'], $mine['payload'], $mine['raw'], $mine['rev'] ) : null,
		);
	}

	/**
	 * Removes the stored credential that opens (the end of the connection of this service), while the row still holds exactly the bytes of the read.
	 *
	 * @param array{state: string, credential: ServiceCredential|null, raw: string|null, rev: int} $basis What read() returned.
	 * @return string SAVED when the storage proves the row absent afterwards, otherwise STALE, BLOCKED or FAILED.
	 */
	public function remove( array $basis ): string {
		return $this->document->remove( self::basis( $basis ) );
	}

	/**
	 * Deletes the stored row while it still holds exactly the bytes of the read, for a store whose key is gone for good (KEY_CHANGED) or whose value is damaged (CORRUPT); never one that
	 * opens, a newer one, or one that is locked only because the server has no key, no cipher or no database answer right now (see EncryptedDocument::discard()).
	 *
	 * @param array{state: string, credential: ServiceCredential|null, raw: string|null, rev: int} $basis What read() returned.
	 * @return string SAVED when the storage proves the row absent, otherwise STALE, BLOCKED or FAILED.
	 */
	public function discard( array $basis ): string {
		return $this->document->discard( self::basis( $basis ) );
	}

	/**
	 * The basis of the engine from a basis of this store.
	 *
	 * @param array{state: string, credential: ServiceCredential|null, raw: string|null, rev: int} $basis What read() returned.
	 * @return array{state: string, payload: object|null, raw: string|null, rev: int}
	 */
	private static function basis( array $basis ): array {
		return array(
			'state'   => $basis['state'],
			'payload' => $basis['credential'],
			'raw'     => $basis['raw'],
			'rev'     => $basis['rev'],
		);
	}

	/**
	 * One answer of read().
	 *
	 * @param string                 $state      The state.
	 * @param ServiceCredential|null $credential The credential, only when the state is OPEN.
	 * @param string|null            $raw        The exact stored text.
	 * @param int                    $rev        The revision of the stored envelope, 0 when none could be read.
	 * @return array{state: string, credential: ServiceCredential|null, raw: string|null, rev: int}
	 */
	private static function answer( string $state, ?ServiceCredential $credential, ?string $raw, int $rev ): array {
		return array(
			'state'      => $state,
			'credential' => $credential,
			'raw'        => $raw,
			'rev'        => $rev,
		);
	}
}
