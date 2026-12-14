<?php
/**
 * The Slack webhook: its encrypted row and its pairing with the settings.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Notifications;

use MagneroSEO\Domain\Connections\CredentialVault;
use MagneroSEO\Domain\Connections\ServiceCredential;
use MagneroSEO\Domain\Notifications\Result;
use MagneroSEO\Domain\Notifications\Settings;
use MagneroSEO\Infrastructure\WordPress\Connections\Context;

/**
 * The incoming webhook of the Slack workspace lives in the typed credential store of the plugin (the same cipher, the same server key bound to the same installation scope and the same compare-and-swap on the
 * exact stored bytes as the Google secrets, in one encrypted row of its own for this service: ServiceCredential::SLACK_WEBHOOK, whose shape is the exact host and path of a Slack webhook and nothing else) and is
 * paired with the settings by a binding: the credential carries the binding of the settings it was saved for, and the settings carry the same binding and a flag that a webhook is stored. A credential whose binding is not
 * the one the settings hold is never used, so a save that reached only one of the two rows fails closed instead of pairing the webhook of one setting with the settings of another. The webhook is write-only: nothing
 * here returns, logs, exports or stores it anywhere else, and nothing tells its length, its prefix or a digest of it; the screens and the tools say "stored" or "not stored" from the state alone.
 *
 * A save is made in this order: the webhook is sealed and written (tracked), then the settings take the binding (compare-and-swap on the revision the caller saw; this also moves the revision of the Slack channel, so
 * a delivery planned under another webhook is never sent under this one); when the settings do not take it, the webhook is taken back only while the store still holds exactly the bytes this save wrote, and when that
 * cannot be done the answer says "vault_left" (the webhook stays in the store, unpaired, and is never used). A removal is made the other way round: the settings drop the pairing first (which also switches the Slack channel
 * off), then the stored webhook is removed by its exact bytes; when that fails the webhook stays in the store, unpaired and never used, and the answer says so. Known limit: the two rows are two statements, so a request
 * that dies between them leaves the two disagreeing (state "mismatch" or "unpaired"), which fails closed and is repaired by saving the webhook again.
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
	 * @param CredentialVault $vault    The typed store of the one credential of the Slack service.
	 * @param Store           $settings The store of the settings.
	 * @param Context         $context  The request facts (the source of the binding).
	 *
	 * @phpstan-param Store<Settings> $settings
	 */
	public function __construct(
		private readonly CredentialVault $vault,
		private readonly Store $settings,
		private readonly Context $context,
	) {
	}

	/**
	 * What may be said about the webhook, without any secret: its state, the state word of the store when it is locked, where the encryption key comes from and why an explicit one was set aside.
	 *
	 * @param Settings $settings The settings.
	 * @return array{state: string, vault: string, source: string, problem: string}
	 */
	public function status( Settings $settings ): array {
		$vault = $this->vault->read();
		$pair  = $settings->slack()['key'];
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
	 * The webhook for one request: opened, and only while it is the one the settings are paired with. The answer carries what the request has to be PINNED to (see proves()): the binding the webhook was opened for,
	 * the fingerprint of the encryption key it was opened under and the exact stored bytes of the row it was read from (the sealed text, never the secret).
	 *
	 * @param Settings $settings The settings as they are now.
	 * @return array{word: string, credential: ServiceCredential|null, key_id: string, binding: string, raw: string|null} The word is empty when the webhook can be used; otherwise "key_missing", "key_locked" or "key_mismatch".
	 */
	public function open( Settings $settings ): array {
		$none = static fn ( string $word ): array => array(
			'word'       => $word,
			'credential' => null,
			'key_id'     => '',
			'binding'    => '',
			'raw'        => null,
		);
		$pair = $settings->slack()['key'];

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
	 * Whether the webhook a run opened is STILL the one that may be posted to, right before the request: not only that the pair of settings and store that stands NOW belongs together (a webhook that was written again, or a
	 * pair that was replaced together without a change of the revision of the channel, makes the new pair valid and the old webhook would still be posted to), but that nothing of what the run opened moved. The settings
	 * still carry the binding the webhook was opened for, the store opens, its credential is bound to that binding, the encryption key is the one it was read under, and the row holds exactly the bytes it was read as (a row
	 * written again, even under the same binding, is another row). Any change fails the proof, and the request is not made with the old webhook.
	 *
	 * @param Settings $settings The settings as they are now.
	 * @param array    $opened   What open() answered for this request.
	 *
	 * @phpstan-param array{word: string, credential: ServiceCredential|null, key_id: string, binding: string, raw: string|null} $opened
	 */
	public function proves( Settings $settings, array $opened ): bool {
		$binding = $opened['binding'];
		$raw     = $opened['raw'];

		if ( '' === $binding || '' === $opened['key_id'] || null === $raw || '' !== $opened['word'] || null === $opened['credential'] ) {
			return false;
		}

		$pair  = $settings->slack()['key'];
		$vault = $this->vault->read();

		return $pair['stored'] && $pair['binding'] === $binding && CredentialVault::OPEN === $vault['state'] && null !== $vault['credential'] && $vault['credential']->bound_to( $binding ) && $this->vault->key_id() === $opened['key_id'] && $vault['raw'] === $raw;
	}

	/**
	 * Stores a webhook (the first one, or a new one in place of the old). The channel is NOT switched on by it: that is a choice of its own.
	 *
	 * @param string $secret   The webhook address, typed by an administrator.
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
		$credential = ServiceCredential::create( ServiceCredential::SLACK_WEBHOOK, $secret, $binding );

		if ( null === $credential ) {
			return new Result( Result::INVALID, 'webhook' );
		}

		$saved = $this->vault->save_tracked( $credential, $vault );

		if ( CredentialVault::SAVED !== $saved['outcome'] ) {
			return self::vault_result( $saved['outcome'] );
		}

		$done = $this->settings->update(
			static fn ( Settings $current ): ?Settings => $current->revision() === $revision ? $current->with_slack_key( true, $binding, $now ) : null
		);

		if ( Store::APPLIED === $done['status'] && null !== $done['doc'] ) {
			return new Result( Result::OK, '', $done['doc']->revision() );
		}

		// The settings did not take the pairing: the webhook saved for it is taken back, only while the store still holds exactly that write.
		$left = ! $this->undo( $vault, $saved['basis'] );

		return new Result( self::code_of( $done['status'] ), $left ? 'vault_left' : '' );
	}

	/**
	 * Removes the webhook: the settings drop the pairing first (which switches the Slack channel off), then the stored webhook is removed by its exact bytes.
	 *
	 * @param int $revision The revision of the settings the caller saw.
	 * @param int $now      The time.
	 */
	public function remove( int $revision, int $now ): Result {
		$basis    = $this->settings->read( true );
		$settings = $basis['doc'];

		if ( null === $settings ) {
			return self::unreadable( $basis['state'] );
		}

		if ( $settings->revision() !== $revision ) {
			return new Result( Result::STALE );
		}

		$vault  = $this->vault->read();
		$stored = $settings->slack()['key']['stored'];
		$open   = CredentialVault::OPEN === $vault['state'];

		if ( ! $stored && ! $open ) {
			return new Result( Result::NOT_FOUND, 'no_webhook' );
		}

		$current = $revision;

		if ( $stored ) {
			$done = $this->settings->update(
				static fn ( Settings $found ): ?Settings => $found->revision() === $revision ? $found->with_slack_key( false, '', $now ) : null
			);

			if ( Store::APPLIED !== $done['status'] || null === $done['doc'] ) {
				return new Result( self::code_of( $done['status'] ) );
			}

			$current = $done['doc']->revision();
		}

		if ( $open && CredentialVault::SAVED !== $this->vault->remove( $vault ) ) {
			// The pairing is gone, so the webhook in the store is never used; it could not be removed and says so.
			return new Result( Result::OK, 'vault_left', $current );
		}

		return new Result( Result::OK, in_array( $vault['state'], array( CredentialVault::KEY_CHANGED, CredentialVault::CORRUPT ), true ) ? 'vault_locked' : '', $current );
	}

	/**
	 * Deletes a webhook row that can never be opened again (the encryption key is lost for good, or the row is damaged), after an explicit confirmation, and drops the pairing.
	 *
	 * @param int  $revision The revision of the settings the caller saw.
	 * @param bool $confirm  Whether the caller confirmed.
	 * @param int  $now      The time.
	 */
	public function discard( int $revision, bool $confirm, int $now ): Result {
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

		if ( $settings->slack()['key']['stored'] ) {
			$done = $this->settings->update(
				static fn ( Settings $found ): ?Settings => $found->slack()['key']['stored'] ? $found->with_slack_key( false, '', $now ) : null
			);

			$current = null !== $done['doc'] ? $done['doc']->revision() : $revision;
		}

		return new Result( Result::OK, '', $current );
	}

	/**
	 * Takes back the webhook a save wrote, only while the store still holds exactly the bytes of that write: the webhook that was there before is written again, or (when there was none) the row is removed.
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
