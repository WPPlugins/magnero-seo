<?php
/**
 * The schema of the Google secrets document, exactly as the vault has always stored it.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Connections;

/**
 * What the Google secret store (Vault) is to the encrypted document engine: the envelope {v, rev, kid, n, c} of version 1 with no header, the associated data
 * "magneroseo-vault|1|<scope>|<row name>|<rev>|<kid>", at most 32768 bytes of plain text, and the payload Secrets (Secrets::from_array() on the way in, to_array() as compact
 * JSON with unescaped slashes and Unicode on the way out). Every one of these is what the vault did before the engine was shared, byte for byte: a document that was sealed
 * by the earlier code opens under this codec, and a document sealed under this codec opens under the earlier code. Nothing is migrated and nothing is rewritten on a read.
 */
final class GoogleSecretCodec implements SecretCodec {

	/**
	 * The version of the stored document (the "v"), and the number inside the associated data.
	 */
	public const VERSION = 1;

	/**
	 * Most bytes of the secrets before they are sealed.
	 */
	public const MAX_PLAIN = 32768;

	/**
	 * The version of the envelope.
	 */
	public function version(): int {
		return self::VERSION;
	}

	/**
	 * No header: the envelope is {v, rev, kid, n, c}.
	 *
	 * @return array<string, int|string>
	 */
	public function header(): array {
		return array();
	}

	/**
	 * Whether the document was written by a newer version.
	 *
	 * @param array<array-key, mixed> $document The decoded stored document.
	 */
	public function newer( array $document ): bool {
		return is_int( $document['v'] ?? null ) && $document['v'] > self::VERSION;
	}

	/**
	 * The associated data a ciphertext is bound to.
	 *
	 * @param string $scope The installation scope.
	 * @param string $name  The row name.
	 * @param int    $rev   The revision.
	 * @param string $kid   The key id.
	 */
	public function aad( string $scope, string $name, int $rev, string $kid ): string {
		return 'magneroseo-vault|' . self::VERSION . '|' . $scope . '|' . $name . '|' . $rev . '|' . $kid;
	}

	/**
	 * Most bytes of the plain text.
	 */
	public function max_plain(): int {
		return self::MAX_PLAIN;
	}

	/**
	 * The empty secrets of a store with a key and nothing stored.
	 */
	public function empty(): object {
		return Secrets::empty();
	}

	/**
	 * The plain text of the secrets.
	 *
	 * @param object $payload The secrets.
	 */
	public function encode( #[\SensitiveParameter] object $payload ): ?string {
		if ( ! $payload instanceof Secrets ) {
			return null;
		}

		return EncryptedDocument::json( $payload->to_array(), self::MAX_PLAIN );
	}

	/**
	 * The secrets of a plain text.
	 *
	 * @param string $plain The opened plain text.
	 */
	public function decode( #[\SensitiveParameter] string $plain ): ?object {
		$decoded = json_decode( $plain, true, 6 );

		return is_array( $decoded ) ? Secrets::from_array( $decoded ) : null;
	}
}
