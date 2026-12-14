<?php
/**
 * The schema of the stored credential of one external service.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Connections;

use InvalidArgumentException;

/**
 * What a single-credential store (CredentialVault) is to the encrypted document engine, for one service of the closed set of ServiceCredential:
 *
 *  - the envelope {v, t, pv, rev, kid, n, c} of version 2, whose visible header names the kind and the payload version ("t": the service, "pv": the version of the payload),
 *    so that a row of another service, or a payload this build does not know, is told apart from a damaged one and never opened as something it is not;
 *  - the associated data "magneroseo-vault|2|<scope>|<row name>|<rev>|<kid>|<service>|<payload version>": it differs from the associated data of the Google secrets
 *    ("magneroseo-vault|1|...") in its version and carries the kind and the payload version, so a ciphertext of the Google store cannot be opened as a credential and a
 *    credential cannot be opened by the Google store, by another service's store, under another row name or after a change of the payload version, even with the same key;
 *  - at most 4096 bytes of plain text: the compact JSON {"provider", "version", "binding", "secret"} of one ServiceCredential, nothing else.
 *
 * Version 2 of the envelope is not version 1 with extra fields: the Google vault reads a document of version 2 as a newer one and leaves it exactly as it is, and this codec
 * reads a document of version 1 as damaged (it is not a credential) and leaves it exactly as it is. The payload of a Slack webhook never meets the schema of the Google secrets.
 * The codec is bound to one service when it is built: no input chooses another one.
 */
final class ServiceCredentialCodec implements SecretCodec {

	/**
	 * The version of the envelope of a credential (the "v"); the Google secrets are version 1.
	 */
	public const VERSION = 2;

	/**
	 * Most bytes of the plain text of a credential.
	 */
	public const MAX_PLAIN = 4096;

	/**
	 * Creates the codec of one service.
	 *
	 * @param string $provider The service: one of ServiceCredential::PROVIDERS.
	 * @throws InvalidArgumentException When the service is not one of the closed set.
	 */
	public function __construct( private readonly string $provider ) {
		if ( ! ServiceCredential::is_provider( $provider ) ) {
			$error = new InvalidArgumentException( 'A credential store needs one of the services that have a credential.' );

			throw $error;
		}
	}

	/**
	 * The version of the envelope.
	 */
	public function version(): int {
		return self::VERSION;
	}

	/**
	 * The kind and the payload version of the document, in the clear.
	 *
	 * @return array<string, int|string>
	 */
	public function header(): array {
		return array(
			't'  => $this->provider,
			'pv' => ServiceCredential::PAYLOAD_VERSION,
		);
	}

	/**
	 * Whether the document was written by a newer version of the envelope or of the payload.
	 *
	 * @param array<array-key, mixed> $document The decoded stored document.
	 */
	public function newer( array $document ): bool {
		return ( is_int( $document['v'] ?? null ) && $document['v'] > self::VERSION ) || ( self::VERSION === ( $document['v'] ?? null ) && is_int( $document['pv'] ?? null ) && $document['pv'] > ServiceCredential::PAYLOAD_VERSION );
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
		return 'magneroseo-vault|' . self::VERSION . '|' . $scope . '|' . $name . '|' . $rev . '|' . $kid . '|' . $this->provider . '|' . ServiceCredential::PAYLOAD_VERSION;
	}

	/**
	 * Most bytes of the plain text.
	 */
	public function max_plain(): int {
		return self::MAX_PLAIN;
	}

	/**
	 * There is no empty credential: a store with a key and nothing stored holds none.
	 */
	public function empty(): ?object {
		return null;
	}

	/**
	 * The plain text of a credential of this codec's service.
	 *
	 * @param object $payload The credential.
	 */
	public function encode( #[\SensitiveParameter] object $payload ): ?string {
		if ( ! $payload instanceof ServiceCredential || $this->provider !== $payload->provider() ) {
			return null;
		}

		return EncryptedDocument::json( $payload->to_array(), self::MAX_PLAIN );
	}

	/**
	 * The credential of a plain text, only when it is exactly the payload of this codec's service.
	 *
	 * @param string $plain The opened plain text.
	 */
	public function decode( #[\SensitiveParameter] string $plain ): ?object {
		$decoded    = json_decode( $plain, true, 3 );
		$credential = is_array( $decoded ) ? ServiceCredential::from_array( $decoded ) : null;

		return null !== $credential && $this->provider === $credential->provider() ? $credential : null;
	}
}
