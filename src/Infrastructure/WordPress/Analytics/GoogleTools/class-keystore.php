<?php
/**
 * The PageSpeed API key: its encrypted row and its pairing with the settings.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analytics\GoogleTools;

use MagneroSEO\Domain\Analytics\GoogleTools\Settings;
use MagneroSEO\Domain\Connections\CredentialVault;
use MagneroSEO\Domain\Connections\Result;
use MagneroSEO\Domain\Connections\ServiceCredential;
use MagneroSEO\Infrastructure\WordPress\Connections\Context;

/**
 * The key of the PageSpeed Insights API lives in the typed credential store of the plugin (the same cipher, the same server key bound to the same installation scope and the same
 * compare-and-swap on the exact stored bytes as the Google secrets, in one encrypted row of its own for this service) and is paired with the settings by a binding: the credential carries the
 * binding of the settings it was saved for, and the settings carry the same binding and a flag that a key is stored. A credential whose binding is not the one the settings hold is never used,
 * so a save that reached only one of the two rows fails closed instead of pairing the key of one setting with the settings of another. The key is write-only: nothing here returns, logs,
 * exports or stores it anywhere else, and nothing tells its length, its prefix or a digest of it; the screens and the tools say "stored" or "not stored" from the state alone.
 *
 * A save is made in this order: the key is sealed and written (tracked), then the settings take the binding (compare-and-swap on the revision the caller saw); when the settings do not take it,
 * the key is taken back only while the store still holds exactly the bytes this save wrote (so a newer write, whatever it is, is never erased), and when that cannot be done the answer says
 * "vault_left" (the key stays in the store, unpaired, and is never used). A removal is made the other way round: the settings drop the binding first (at once every stored result and queued job of
 * that key is another identity), then the stored key is removed by its exact bytes; when that fails the key stays in the store, unpaired and never used, and the answer says so. Known limit:
 * the two rows are two statements, so a request that dies between them leaves the two disagreeing (state "mismatch" or "unpaired"), which fails closed and is repaired by saving the key again.
 */
final class KeyStore {

	/**
	 * The states a screen is told.
	 */
	public const STORED     = 'stored';
	public const NOT_STORED = 'not_stored';
	public const UNPAIRED   = 'unpaired';
	public const MISMATCH   = 'mismatch';
	public const LOCKED     = 'locked';

	/**
	 * Creates the store.
	 *
	 * @param CredentialVault $vault    The typed store of the one credential of the PageSpeed service.
	 * @param Store           $settings The store of the settings.
	 * @param Context         $context  The request facts (the source of the binding).
	 * @phpstan-param Store<Settings> $settings
	 */
	public function __construct(
		private readonly CredentialVault $vault,
		private readonly Store $settings,
		private readonly Context $context,
	) {
	}

	/**
	 * What may be said about the key, without any secret: its state, the state word of the store when it is locked, where the encryption key comes from and why an explicit one was set aside.
	 *
	 * @param Settings $settings The settings.
	 * @return array{state: string, vault: string, source: string, problem: string}
	 */
	public function status( Settings $settings ): array {
		$vault = $this->vault->read();
		$pair  = $settings->key();
		$state = self::NOT_STORED;

		if ( ! in_array( $vault['state'], array( CredentialVault::EMPTY, CredentialVault::OPEN ), true ) ) {
			$state = self::LOCKED;
		} elseif ( $pair['stored'] ) {
			$state = CredentialVault::OPEN === $vault['state'] && null !== $vault['credential'] && $vault['credential']->bound_to( $pair['binding'] ) ? self::STORED : self::MISMATCH;
		} elseif ( CredentialVault::OPEN === $vault['state'] ) {
			$state = self::UNPAIRED;
		}

		return array(
			'state'   => $state,
			'vault'   => $vault['state'],
			'source'  => $this->vault->key_source(),
			'problem' => $this->vault->key_problem(),
		);
	}

	/**
	 * The key for one request: opened, and only while it is the one the settings are paired with. What it answers is also what the request is PINNED to: the binding the settings carried, the fingerprint of the
	 * encryption key and the exact stored bytes of the sealed row that were read (proves() asks for all of them again). Without a usable key the three are empty, in every refusal alike.
	 *
	 * @param Settings $settings The settings as they are now.
	 * @return array{word: string, credential: ServiceCredential|null, key_id: string, binding: string, raw: string|null} The word is empty when the key can be used; otherwise "key_missing", "key_locked" or "key_mismatch".
	 */
	public function open( Settings $settings ): array {
		$none = static fn ( string $word ): array => array(
			'word'       => $word,
			'credential' => null,
			'key_id'     => '',
			'binding'    => '',
			'raw'        => null,
		);
		$pair = $settings->key();

		if ( ! $pair['stored'] ) {
			return $none( 'key_missing' );
		}

		$vault = $this->vault->read();

		if ( CredentialVault::EMPTY === $vault['state'] ) {
			return $none( 'key_missing' );
		}

		if ( CredentialVault::OPEN !== $vault['state'] || null === $vault['credential'] ) {
			return $none( 'key_locked' );
		}

		if ( ! $vault['credential']->bound_to( $pair['binding'] ) ) {
			return $none( 'key_mismatch' );
		}

		return array(
			'word'       => '',
			'credential' => $vault['credential'],
			'key_id'     => $this->vault->key_id(),
			'binding'    => $pair['binding'],
			'raw'        => $vault['raw'],
		);
	}

	/**
	 * Whether the credential a unit opened is STILL the one that may be sent, before each step of that unit that sends or stores: not only that the pair of settings and row that stands NOW belongs together (a
	 * row written again under the same binding, with another secret or with the very same one, leaves the new pair valid, and the secret that was opened would still be sent and its answer still be stored), but that
	 * nothing of what the unit was opened with moved. The settings still carry the binding the credential was opened for, the store opens, its credential is bound to that binding, the encryption key is the one
	 * it was read under, and the row holds exactly the bytes it was read as (a row written again is another row). Any change fails the proof closed, and the secret that was opened is not sent.
	 *
	 * @param Settings $settings The settings as they are now.
	 * @param array    $opened   What open() answered for this unit.
	 *
	 * @phpstan-param array{credential: ServiceCredential|null, key_id: string, binding: string, raw: string|null} $opened
	 */
	public function proves( Settings $settings, array $opened ): bool {
		$binding = $opened['binding'];
		$raw     = $opened['raw'];

		if ( '' === $binding || '' === $opened['key_id'] || null === $raw || null === $opened['credential'] ) {
			return false;
		}

		$pair  = $settings->key();
		$vault = $this->vault->read();

		return $pair['stored'] && $pair['binding'] === $binding && CredentialVault::OPEN === $vault['state'] && null !== $vault['credential'] && $vault['credential']->bound_to( $binding ) && $this->vault->key_id() === $opened['key_id'] && $vault['raw'] === $raw;
	}

	/**
	 * Stores a key (the first one, or a new one in place of the old).
	 *
	 * @param string $secret   The key, typed by an administrator.
	 * @param int    $revision The revision of the settings the caller saw.
	 * @param int    $now      The time.
	 */
	public function save( #[\SensitiveParameter] string $secret, int $revision, int $now ): Result {
		$basis    = $this->settings->read( true );
		$settings = $basis['doc'];

		if ( null === $settings ) {
			return self::unreadable( $basis['state'] );
		}

		if ( $settings->revision() !== $revision ) {
			return new Result( Result::STALE );
		}

		$vault = $this->vault->read();

		if ( ! in_array( $vault['state'], array( CredentialVault::EMPTY, CredentialVault::OPEN ), true ) ) {
			return new Result( Result::LOCKED, $vault['state'] );
		}

		$binding    = $this->context->random( 8 );
		$credential = ServiceCredential::create( ServiceCredential::PAGESPEED, $secret, $binding );

		if ( null === $credential ) {
			return new Result( Result::INVALID, 'key' );
		}

		$saved = $this->vault->save_tracked( $credential, $vault );

		if ( CredentialVault::SAVED !== $saved['outcome'] ) {
			return self::vault_result( $saved['outcome'] );
		}

		$done = $this->settings->update(
			static fn ( Settings $current ): ?Settings => $current->revision() === $revision ? $current->with_key( true, $binding, $now ) : null
		);

		if ( Store::APPLIED === $done['status'] && null !== $done['doc'] ) {
			return new Result( Result::OK, '', $done['doc']->revision() );
		}

		// The settings did not take the pairing: the key saved for it is taken back, only while the store still holds exactly that write.
		$left = ! $this->undo( $vault, $saved['basis'] );

		return new Result( self::code_of( $done['status'] ), $left ? 'vault_left' : '' );
	}

	/**
	 * Removes the key: the settings drop the pairing first, then the stored key is removed by its exact bytes.
	 *
	 * @param int $revision The revision of the settings the caller saw.
	 */
	public function remove( int $revision ): Result {
		$basis    = $this->settings->read( true );
		$settings = $basis['doc'];

		if ( null === $settings ) {
			return self::unreadable( $basis['state'] );
		}

		if ( $settings->revision() !== $revision ) {
			return new Result( Result::STALE );
		}

		$vault  = $this->vault->read();
		$stored = $settings->key()['stored'];
		$open   = CredentialVault::OPEN === $vault['state'];

		if ( ! $stored && ! $open ) {
			return new Result( Result::INVALID, 'no_key' );
		}

		$current = $revision;

		if ( $stored ) {
			$done = $this->settings->update(
				static fn ( Settings $found ): ?Settings => $found->revision() === $revision ? $found->with_key( false, '', 0 ) : null
			);

			if ( Store::APPLIED !== $done['status'] || null === $done['doc'] ) {
				return new Result( self::code_of( $done['status'] ) );
			}

			$current = $done['doc']->revision();
		}

		if ( $open && CredentialVault::SAVED !== $this->vault->remove( $vault ) ) {
			// The pairing is gone, so the key in the store is never used; it could not be removed and says so.
			return new Result( Result::OK, 'vault_left', $current );
		}

		return new Result( Result::OK, in_array( $vault['state'], array( CredentialVault::KEY_CHANGED, CredentialVault::CORRUPT ), true ) ? 'vault_locked' : '', $current );
	}

	/**
	 * Deletes a key row that can never be opened again (the encryption key is lost for good, or the row is damaged), after an explicit confirmation, and drops the pairing.
	 *
	 * @param int  $revision The revision of the settings the caller saw.
	 * @param bool $confirm  Whether the caller confirmed.
	 */
	public function discard( int $revision, bool $confirm ): Result {
		if ( ! $confirm ) {
			return new Result( Result::INVALID, 'confirm' );
		}

		$basis    = $this->settings->read( true );
		$settings = $basis['doc'];

		if ( null === $settings ) {
			return self::unreadable( $basis['state'] );
		}

		if ( $settings->revision() !== $revision ) {
			return new Result( Result::STALE );
		}

		$vault = $this->vault->read();

		if ( ! in_array( $vault['state'], array( CredentialVault::KEY_CHANGED, CredentialVault::CORRUPT ), true ) ) {
			return new Result( Result::INVALID, 'not_locked' );
		}

		$outcome = $this->vault->discard( $vault );

		if ( CredentialVault::SAVED !== $outcome ) {
			return self::vault_result( $outcome );
		}

		$current = $revision;

		if ( $settings->key()['stored'] ) {
			$done = $this->settings->update(
				static fn ( Settings $found ): ?Settings => $found->key()['stored'] ? $found->with_key( false, '', 0 ) : null
			);

			$current = null !== $done['doc'] ? $done['doc']->revision() : $revision;
		}

		return new Result( Result::OK, '', $current );
	}

	/**
	 * Takes back the key a save wrote, only while the store still holds exactly the bytes of that write: the key that was there before is written again, or (when there was none) the row is removed.
	 *
	 * @param array{state: string, credential: ServiceCredential|null, raw: string|null, rev: int}      $before What read() returned before the save.
	 * @param array{state: string, credential: ServiceCredential|null, raw: string|null, rev: int}|null $own    The basis of the write the save made, null when it could not be confirmed.
	 */
	private function undo( array $before, ?array $own ): bool {
		if ( null === $own ) {
			return false;
		}

		return $before['credential'] instanceof ServiceCredential
			? CredentialVault::SAVED === $this->vault->save( $before['credential'], $own )
			: CredentialVault::SAVED === $this->vault->remove( $own );
	}

	/**
	 * The code of a change of the settings that was not applied.
	 *
	 * @param string $status An outcome of Store::update().
	 */
	private static function code_of( string $status ): string {
		return match ( $status ) {
			Store::UNCHANGED, Store::CONFLICT => Result::STALE,
			Store::BLOCKED => Result::BLOCKED,
			default => Result::FAILED,
		};
	}

	/**
	 * The answer for settings that cannot be read.
	 *
	 * @param string $state The state of the row.
	 */
	private static function unreadable( string $state ): Result {
		return Store::UNAVAILABLE === $state ? new Result( Result::FAILED, 'unavailable' ) : new Result( Result::BLOCKED, $state );
	}

	/**
	 * The answer for a write of the credential store that did not end with SAVED.
	 *
	 * @param string $outcome A word of the store: STALE, BLOCKED or FAILED.
	 */
	private static function vault_result( string $outcome ): Result {
		return match ( $outcome ) {
			CredentialVault::STALE => new Result( Result::STALE ),
			CredentialVault::BLOCKED => new Result( Result::LOCKED, 'blocked' ),
			default => new Result( Result::FAILED, 'vault' ),
		};
	}
}
