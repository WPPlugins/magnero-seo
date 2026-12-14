<?php
/**
 * The answer of a connection call.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Connections;

/**
 * The answer of a connection or a report call as plain data for any transport: a fixed code and a short fixed detail word. It never holds an input
 * value, a token, a secret, a response body or a message of the other server.
 */
final class Result {

	/**
	 * It was done.
	 */
	public const OK = 'ok';

	/**
	 * The caller is not allowed; nothing was read for it and nothing was changed.
	 */
	public const FORBIDDEN = 'forbidden';

	/**
	 * The connections module is switched off; nothing was sent.
	 */
	public const DISABLED = 'disabled';

	/**
	 * The input was refused; the detail names the field. Nothing was changed.
	 */
	public const INVALID = 'invalid';

	/**
	 * The stored document is not the one the change was based on (the revision differs or somebody wrote in between). Nothing was changed.
	 */
	public const STALE = 'stale';

	/**
	 * The stored configuration is of a newer version or damaged and is never replaced. Nothing was changed.
	 */
	public const BLOCKED = 'blocked';

	/**
	 * The secret store cannot be opened (no key, another key, damaged, newer, no cipher; the detail says which). Nothing was changed.
	 */
	public const LOCKED = 'locked';

	/**
	 * The Google client (ID and secret) is not stored yet.
	 */
	public const NOT_CONFIGURED = 'not_configured';

	/**
	 * The service is not connected, or has no property selected.
	 */
	public const NOT_CONNECTED = 'not_connected';

	/**
	 * The callback address is not one Google accepts (not https and not localhost).
	 */
	public const INSECURE = 'insecure_callback';

	/**
	 * The consent callback was refused: the state is missing, used, expired, of another person or another site.
	 */
	public const STATE = 'state';

	/**
	 * The person did not give the access that was asked for.
	 */
	public const DENIED = 'denied';

	/**
	 * The authorization is no longer valid: the person must connect again.
	 */
	public const AUTH = 'auth_expired';

	/**
	 * Google does not accept the client ID or secret.
	 */
	public const CLIENT = 'client';

	/**
	 * Google answered that the quota is used up.
	 */
	public const QUOTA = 'quota';

	/**
	 * Google answered that the account may not read this (permission, or the API is not enabled).
	 */
	public const PERMISSION = 'permission';

	/**
	 * The platform says this action is part of a plan the site does not have. Nothing is wrong with the connection, and nothing of it was cleared.
	 */
	public const UPGRADE = 'upgrade_required';

	/**
	 * The platform says the keyword limit of the plan is reached. Not a wait (a retry changes nothing), and never a stale copy to fall back on; the keywords already watched stay.
	 */
	public const KEYWORD_LIMIT = 'keyword_limit';

	/**
	 * Google does not know the property or the resource.
	 */
	public const NOT_FOUND = 'not_found';

	/**
	 * The other server could not be reached or answered with a failure.
	 */
	public const UNAVAILABLE = 'unavailable';

	/**
	 * The answer of the other server is not one this build can read.
	 */
	public const MALFORMED = 'malformed';

	/**
	 * Another request is refreshing the same token right now.
	 */
	public const BUSY = 'busy';

	/**
	 * The write did not end with the data stored as given, or something else went wrong.
	 */
	public const FAILED = 'failed';

	/**
	 * The parts of the cleanup that follows a disconnect or a discard, in the order they are reported. "token" is the stored token (the secret store), "cache" the stored legacy reports of the
	 * connection, "queue" the queued work of the Google tools, "history" the keyword history and "results" the URL Inspection results of that connection, and "journal" the durable record of the
	 * identity of the disconnected connection that lets the cleanup be repeated for exactly it (it is not data that came from the connection, so it never makes a cleanup "incomplete" by itself: see
	 * cleanup_complete()). A part that cannot be made on this site is NOT left out of the answer: it says "missing".
	 */
	public const CLEANUP_PARTS = array( 'token', 'cache', 'queue', 'history', 'results', 'journal' );

	/**
	 * What one part of the cleanup came to, as a fixed word, never a value, a secret or a message of another server:
	 *
	 *  - "ok": it is gone, or there was nothing of that connection to remove (a row that was asked for and is known to be absent counts as nothing to remove; a row that could not be read never does);
	 *  - "unattributed": what could be attributed to the connection was removed, but entries that say nothing about which connection made them (older data, or damaged entries) stay, and are not
	 *    claimed to be gone;
	 *  - "left" (token): the token is still in the secret store; it is no longer used, but it was not removed. "locked" (token): the secret store cannot be opened, so the token is still in it;
	 *  - "newer" / "invalid" / "unavailable": the stored row is of a newer version, is damaged, or could not be read; it was preserved as it is;
	 *  - "conflict": another write kept winning, so nothing was written for it; "failed": the write did not end as given;
	 *  - "unidentified": the identity of the connection could not be made from what was stored, so nothing was removed;
	 *  - "skipped": the final check before the cleanup no longer held (the person or the connection is not the one the cleanup was made for), so nothing was removed;
	 *  - "missing": the part cannot be made on this site (the service that holds it is not wired), so nothing was removed and nothing is claimed;
	 *  - "exhausted" (history, results): the data of the connection was removed, but the number that orders a late publication against the cleanup has reached its bound, so a result that was still on its
	 *    way can no longer be proven to be refused;
	 *  - "full" (journal): the record of unfinished cleanups holds as many entries as it may, so this identity could not be recorded and the cleanup cannot be repeated for it.
	 */
	public const CLEANUP_WORDS = array( 'ok', 'unattributed', 'left', 'locked', 'newer', 'invalid', 'unavailable', 'conflict', 'failed', 'unidentified', 'skipped', 'missing', 'exhausted', 'full' );

	/**
	 * Creates the answer.
	 *
	 * @param string                $code     One of the codes above.
	 * @param string                $detail   A short fixed word that says more (a field name, a vault state), empty for none.
	 * @param int                   $revision The revision of the configuration after a write, 0 for none.
	 * @param array<string, string> $cleanup  What the parts of the cleanup after a disconnect or a discard came to, by part (CLEANUP_PARTS) and word (CLEANUP_WORDS); empty for an answer that has none. It
	 *                                        is a trailing addition: every answer made without it means what it always meant, and to_array() does not carry it.
	 */
	public function __construct(
		public readonly string $code,
		public readonly string $detail = '',
		public readonly int $revision = 0,
		public readonly array $cleanup = array(),
	) {
	}

	/**
	 * Whether it was done.
	 */
	public function ok(): bool {
		return self::OK === $this->code;
	}

	/**
	 * Whether every part of the cleanup that came from the connection (the token, the legacy reports and the data of the Google tools) came to "ok". A part that is not "ok" is never complete: that
	 * includes "missing" (the part cannot be made on this site), "unattributed" (older data without a provenance stays) and "exhausted". The part "journal" is the record that lets a cleanup be
	 * repeated; it is not data of the connection and is not looked at here (see retry_possible()). True too for an answer that has no part (there was nothing to clean). It says nothing of the
	 * authorization change itself, which is complete whenever the answer is OK: the configuration, the token and the data are separate writes and are never one atomic action.
	 */
	public function cleanup_complete(): bool {
		foreach ( $this->cleanup as $part => $word ) {
			if ( 'journal' !== $part && 'ok' !== $word ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether the cleanup is not complete, its identity is recorded ("journal" is "ok") and at least one part has a word that a repeat can still improve (left, locked, newer, invalid, unavailable,
	 * conflict, failed, skipped or missing): the retry of the cleanup of exactly this connection is then possible. It says nothing of a part that a repeat cannot change (unattributed, unidentified,
	 * exhausted), and it is false when the identity could not be recorded.
	 */
	public function retry_possible(): bool {
		if ( 'ok' !== ( $this->cleanup['journal'] ?? '' ) ) {
			return false;
		}

		foreach ( $this->cleanup as $part => $word ) {
			if ( 'journal' !== $part && in_array( $word, array( 'left', 'locked', 'newer', 'invalid', 'unavailable', 'conflict', 'failed', 'skipped', 'missing' ), true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The answer as plain data.
	 *
	 * @return array{code: string, detail: string, revision: int}
	 */
	public function to_array(): array {
		return array(
			'code'     => $this->code,
			'detail'   => $this->detail,
			'revision' => $this->revision,
		);
	}
}
