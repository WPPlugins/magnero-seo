<?php
/**
 * What one kind of secret document says about itself to the encrypted document engine.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Connections;

/**
 * The contract between the one envelope engine (EncryptedDocument) and a kind of secret it stores: the Google secrets (GoogleSecretCodec) and, as a
 * closed set, the single credentials of the services (ServiceCredentialCodec). The engine owns everything that is the same for every kind (the key,
 * the cipher, the compare-and-swap on the exact stored text, the states, the tracked write and the removal); a codec owns only what differs: the
 * version and the visible header of the envelope, the exact associated data the ciphertext is bound to, the bound of the plain text, and the one
 * schema of the payload. A codec is an internal object that code of this plugin builds for a fixed purpose: no request, setting or caller of the
 * public API chooses a codec, an associated data or a header.
 *
 * A codec never throws and never returns a partial payload: decode() answers a payload only for a text that is exactly what encode() writes (and
 * null for anything else, which the engine reports as a damaged document), and encode() answers null for anything it will not write. Nothing here
 * logs, masks or measures a secret.
 */
interface SecretCodec {

	/**
	 * The version of the envelope this codec reads and writes (the "v" of the stored document).
	 */
	public function version(): int;

	/**
	 * The visible header of the envelope: the fields, in order, that stand between "v" and "rev" in the stored document, each with the exact value this
	 * codec writes and accepts. Nothing secret: it names the kind of the document. An empty array is the envelope {v, rev, kid, n, c} that every
	 * Google secret document has.
	 *
	 * @return array<string, int|string>
	 */
	public function header(): array;

	/**
	 * Whether a decoded document was written by a newer version than this codec knows (it is then left exactly as it is, never opened, never replaced).
	 *
	 * @param array<array-key, mixed> $document The decoded stored document.
	 */
	public function newer( array $document ): bool;

	/**
	 * The associated data a ciphertext is bound to: the installation, the row, the revision and the key id, and for a typed document its kind and
	 * version. A ciphertext that is moved to another row, revision, key, installation or kind does not open.
	 *
	 * @param string $scope The installation scope (see Scope).
	 * @param string $name  The name of the stored row.
	 * @param int    $rev   The revision of the envelope.
	 * @param string $kid   The key id of the envelope.
	 */
	public function aad( string $scope, string $name, int $rev, string $kid ): string;

	/**
	 * The most bytes of the plain text of a payload, before it is sealed and after it is opened.
	 */
	public function max_plain(): int;

	/**
	 * The payload of a store with a key and nothing stored (the empty Google secrets), null for a kind that has no empty payload.
	 */
	public function empty(): ?object;

	/**
	 * The plain text of a payload, null when it is not a payload of this codec or cannot be written within the bound.
	 *
	 * @param object $payload The payload.
	 */
	public function encode( #[\SensitiveParameter] object $payload ): ?string;

	/**
	 * The payload of a plain text, null when the text is not exactly what encode() writes.
	 *
	 * @param string $plain The opened plain text.
	 */
	public function decode( #[\SensitiveParameter] string $plain ): ?object;
}
