<?php
/**
 * The plain configuration of the connections: no secret in it.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Connections;

use InvalidArgumentException;

/**
 * The versioned document of what is connected, as plain data an administrator may be shown (apart from the stored hash of a consent in progress):
 * the Google client ID (public by design), whether a client secret is stored (a flag, never the value), and for each service the state of its
 * authorization, the property that was chosen and the properties the account listed. A secret never enters this document; the secrets are in the
 * encrypted store (Vault). The revision grows by one with every change, so a form that was opened on an older revision is refused; every writer
 * also names the exact stored text it is based on. A stored value that is not exactly what to_array() writes (another version, another shape) is
 * not a Config: from_document() answers null, and the caller keeps what is stored and refuses to replace it.
 *
 * A property can only be chosen from the list the account gave under the current authorization, and its slot is dropped as a whole when the
 * service is disconnected or connected again, so a property never outlives the authorization it was chosen under.
 */
final class Config {

	/**
	 * The version of the document.
	 */
	public const VERSION = 1;

	/**
	 * The service is connected and its tokens are in the secret store.
	 */
	public const CONNECTED = 'connected';

	/**
	 * The service was connected but Google no longer accepts the authorization: the person has to connect again.
	 */
	public const REAUTHORIZE = 'reauthorize';

	/**
	 * Most properties kept from a listing.
	 */
	public const MAX_CANDIDATES = 100;

	/**
	 * The document, normalized.
	 *
	 * @var array{version: int, revision: int, client_id: string, secret: bool, services: array<string, array<string, mixed>>, pending: array<string, mixed>|null}
	 */
	private array $data;

	/**
	 * Creates the value from normalized data.
	 *
	 * @param array{version: int, revision: int, client_id: string, secret: bool, services: array<string, array<string, mixed>>, pending: array<string, mixed>|null} $data The normalized document.
	 */
	private function __construct( array $data ) {
		$this->data = $data;
	}

	/**
	 * The configuration of a site that connected nothing.
	 */
	public static function empty(): self {
		return new self(
			array(
				'version'   => self::VERSION,
				'revision'  => 0,
				'client_id' => '',
				'secret'    => false,
				'services'  => array(),
				'pending'   => null,
			)
		);
	}

	/**
	 * Reads a stored document; null when it is not exactly what to_array() writes.
	 *
	 * @param array<array-key, mixed> $document The decoded document.
	 */
	public static function from_document( array $document ): ?self {
		$keys = array( 'version', 'revision', 'client_id', 'secret', 'services', 'pending' );

		if ( array_keys( $document ) !== $keys || self::VERSION !== $document['version'] ) {
			return null;
		}

		$revision  = $document['revision'];
		$client_id = $document['client_id'];
		$services  = $document['services'];

		if ( ! is_int( $revision ) || $revision < 0 || ! is_string( $client_id ) || ! self::is_client_id( $client_id, true ) || ! is_bool( $document['secret'] ) || ! is_array( $services ) ) {
			return null;
		}

		$clean = array();

		foreach ( $services as $id => $slot ) {
			$read = is_string( $id ) && Service::is_known( $id ) && is_array( $slot ) ? self::read_slot( $id, $slot ) : null;

			if ( null === $read ) {
				return null;
			}

			$clean[ $id ] = $read;
		}

		$pending = $document['pending'];

		if ( null !== $pending ) {
			$pending = is_array( $pending ) ? OAuthState::read( $pending ) : null;

			if ( null === $pending ) {
				return null;
			}
		}

		return new self(
			array(
				'version'   => self::VERSION,
				'revision'  => $revision,
				'client_id' => $client_id,
				'secret'    => $document['secret'],
				'services'  => $clean,
				'pending'   => $pending,
			)
		);
	}

	/**
	 * Whether a text has the shape of a Google client ID (letters, digits, dot, hyphen, underscore).
	 *
	 * @param string $value       The text.
	 * @param bool   $may_be_empty Whether an empty text is accepted (no client stored yet).
	 */
	public static function is_client_id( string $value, bool $may_be_empty = false ): bool {
		return ( $may_be_empty && '' === $value ) || 1 === preg_match( '/^[A-Za-z0-9._-]{10,256}$/D', $value );
	}

	/**
	 * The document that is stored.
	 *
	 * @return array{version: int, revision: int, client_id: string, secret: bool, services: array<string, array<string, mixed>>, pending: array<string, mixed>|null}
	 */
	public function to_array(): array {
		return $this->data;
	}

	/**
	 * The revision: grows by one with every change.
	 */
	public function revision(): int {
		return $this->data['revision'];
	}

	/**
	 * The Google client ID, empty when none is stored.
	 */
	public function client_id(): string {
		return $this->data['client_id'];
	}

	/**
	 * Whether a client secret is stored in the secret store.
	 */
	public function has_secret(): bool {
		return $this->data['secret'];
	}

	/**
	 * Whether the client ID and the client secret are both stored.
	 */
	public function has_client(): bool {
		return '' !== $this->data['client_id'] && $this->data['secret'];
	}

	/**
	 * The slot of a service, null when it is not connected.
	 *
	 * @param string $service The service id.
	 * @return array{status: string, authorization: string, scope: string, connected_at: int, property: array{id: string, label: string}|null, candidates: list<array{id: string, label: string}>, listed_at: int}|null
	 */
	public function service( string $service ): ?array {
		$slot = $this->data['services'][ $service ] ?? null;

		return is_array( $slot ) ? self::read_slot( $service, $slot ) : null;
	}

	/**
	 * Whether a service is connected with an authorization Google still accepts.
	 *
	 * @param string $service The service id.
	 */
	public function is_connected( string $service ): bool {
		return self::CONNECTED === ( $this->service( $service )['status'] ?? '' );
	}

	/**
	 * The property chosen for a service, null when none is chosen, the service is not connected or the property is not in the list the account gave.
	 *
	 * @param string $service The service id.
	 * @return array{id: string, label: string}|null
	 */
	public function property( string $service ): ?array {
		$slot = $this->service( $service );

		if ( null === $slot || self::CONNECTED !== $slot['status'] || null === $slot['property'] ) {
			return null;
		}

		foreach ( $slot['candidates'] as $candidate ) {
			if ( $candidate['id'] === $slot['property']['id'] ) {
				return $slot['property'];
			}
		}

		return null;
	}

	/**
	 * The consent in progress, null when none is.
	 *
	 * @return array{state: string, user: int, site: int, service: string, redirect: string, expires: int, origin?: string}|null
	 */
	public function pending(): ?array {
		$pending = $this->data['pending'];

		return is_array( $pending ) ? OAuthState::read( $pending ) : null;
	}

	/**
	 * With another client ID and secret flag.
	 *
	 * @param string $client_id The client ID, empty for none.
	 * @param bool   $secret    Whether a client secret is stored.
	 * @throws InvalidArgumentException When the client ID has not the shape of one.
	 */
	public function with_client( string $client_id, bool $secret ): self {
		if ( ! self::is_client_id( $client_id, true ) ) {
			throw new InvalidArgumentException( 'The client ID has not the shape of one.' );
		}

		return $this->changed(
			array(
				'client_id' => $client_id,
				'secret'    => $secret,
			)
		);
	}

	/**
	 * With a consent in progress, or none.
	 *
	 * @param array{state: string, user: int, site: int, service: string, redirect: string, expires: int, origin?: string}|null $pending The consent in progress.
	 * @throws InvalidArgumentException When the consent is not in the shape OAuthState writes.
	 */
	public function with_pending( ?array $pending ): self {
		if ( null !== $pending && null === OAuthState::read( $pending ) ) {
			throw new InvalidArgumentException( 'The consent is not in the shape of one.' );
		}

		return $this->changed( array( 'pending' => $pending ) );
	}

	/**
	 * With the slot of a service, or without it.
	 *
	 * @param string                    $service The service id.
	 * @param array<string, mixed>|null $slot    The slot, null to drop it.
	 * @throws InvalidArgumentException When the service is unknown or the slot is not in the shape of one.
	 */
	public function with_service( string $service, ?array $slot ): self {
		if ( ! Service::is_known( $service ) ) {
			throw new InvalidArgumentException( 'The service is unknown.' );
		}

		$services = $this->data['services'];

		if ( null === $slot ) {
			unset( $services[ $service ] );
		} else {
			$read = self::read_slot( $service, $slot );

			if ( null === $read ) {
				throw new InvalidArgumentException( 'The slot is not in the shape of one.' );
			}

			$services[ $service ] = $read;
		}

		return $this->changed( array( 'services' => $services ) );
	}

	/**
	 * A slot of a connected service.
	 *
	 * @param string                                 $status        CONNECTED or REAUTHORIZE.
	 * @param string                                 $authorization The 16 hexadecimal characters that name this authorization.
	 * @param string                                 $scope         The scope Google granted.
	 * @param int                                    $connected_at  The time it was connected.
	 * @param array{id: string, label: string}|null  $property      The property that was chosen.
	 * @param list<array{id: string, label: string}> $candidates    The properties the account listed.
	 * @param int                                    $listed_at     The time they were listed, 0 for never.
	 * @return array<string, mixed>
	 */
	public static function slot( string $status, string $authorization, string $scope, int $connected_at, ?array $property, array $candidates, int $listed_at ): array {
		return array(
			'status'        => $status,
			'authorization' => $authorization,
			'scope'         => $scope,
			'connected_at'  => $connected_at,
			'property'      => $property,
			'candidates'    => $candidates,
			'listed_at'     => $listed_at,
		);
	}

	/**
	 * The properties of a listing as the document keeps them: only those that have the shape of a property of the service, each once, with a clean
	 * label, at most MAX_CANDIDATES.
	 *
	 * @param string                  $service The service id.
	 * @param array<array-key, mixed> $listing The properties as read from a response: each an array with "id" and "label".
	 * @return list<array{id: string, label: string}>
	 */
	public static function candidates( string $service, array $listing ): array {
		$clean = array();

		foreach ( $listing as $entry ) {
			if ( ! is_array( $entry ) || ! is_string( $entry['id'] ?? null ) || ! Service::is_property( $service, $entry['id'] ) || isset( $clean[ $entry['id'] ] ) ) {
				continue;
			}

			$clean[ $entry['id'] ] = array(
				'id'    => $entry['id'],
				'label' => self::label( $entry['label'] ?? '' ),
			);

			if ( count( $clean ) >= self::MAX_CANDIDATES ) {
				break;
			}
		}

		return array_values( $clean );
	}

	/**
	 * A label as the document keeps it: valid UTF-8, no control or format character, no angle bracket, runs of spaces made one, at most 200 characters. It is escaped wherever it is printed.
	 *
	 * @param mixed $value The label as read.
	 */
	public static function label( mixed $value ): string {
		$text = is_string( $value ) && mb_check_encoding( $value, 'UTF-8' ) ? (string) preg_replace( '/[\p{Cc}\p{Cf}\p{Z}<>]+/u', ' ', $value ) : '';

		return trim( mb_substr( $text, 0, 200, 'UTF-8' ) );
	}

	/**
	 * A copy with some fields replaced and the revision raised by one.
	 *
	 * @param array<string, mixed> $patch The replaced fields.
	 */
	private function changed( array $patch ): self {
		$data             = array_merge( $this->data, $patch );
		$data['revision'] = $this->data['revision'] + 1;

		/**
		 * The patch only holds fields of the document.
		 *
		 * @var array{version: int, revision: int, client_id: string, secret: bool, services: array<string, array<string, mixed>>, pending: array<string, mixed>|null} $data
		 */
		return new self( $data );
	}

	/**
	 * Reads one slot; null when it is not exactly what slot() writes.
	 *
	 * @param string                  $service The service id.
	 * @param array<array-key, mixed> $slot    The slot.
	 * @return array{status: string, authorization: string, scope: string, connected_at: int, property: array{id: string, label: string}|null, candidates: list<array{id: string, label: string}>, listed_at: int}|null
	 */
	private static function read_slot( string $service, array $slot ): ?array {
		$keys = array( 'status', 'authorization', 'scope', 'connected_at', 'property', 'candidates', 'listed_at' );

		if ( array_keys( $slot ) !== $keys ) {
			return null;
		}

		$property = $slot['property'];
		$listed   = $slot['candidates'];

		$shape = in_array( $slot['status'], array( self::CONNECTED, self::REAUTHORIZE ), true )
			&& is_string( $slot['authorization'] ) && 1 === preg_match( '/^[0-9a-f]{16}$/D', $slot['authorization'] )
			&& is_string( $slot['scope'] ) && 1 === preg_match( '#^[\x21-\x7e ]{0,300}$#D', $slot['scope'] )
			&& is_int( $slot['connected_at'] ) && $slot['connected_at'] >= 0
			&& is_int( $slot['listed_at'] ) && $slot['listed_at'] >= 0
			&& is_array( $listed ) && count( $listed ) <= self::MAX_CANDIDATES;

		if ( ! $shape || ! is_string( $slot['status'] ) || ! is_string( $slot['authorization'] ) || ! is_string( $slot['scope'] ) ) {
			return null;
		}

		$candidates = array();

		foreach ( $listed as $entry ) {
			$one = self::read_property( $service, $entry );

			if ( null === $one ) {
				return null;
			}

			$candidates[] = $one;
		}

		if ( null !== $property ) {
			$property = self::read_property( $service, $property );

			if ( null === $property ) {
				return null;
			}
		}

		return array(
			'status'        => $slot['status'],
			'authorization' => $slot['authorization'],
			'scope'         => $slot['scope'],
			'connected_at'  => $slot['connected_at'],
			'property'      => $property,
			'candidates'    => $candidates,
			'listed_at'     => $slot['listed_at'],
		);
	}

	/**
	 * Reads one property entry; null when it is not exactly {id, label} with an id of the service and a label that is already clean.
	 *
	 * @param string $service The service id.
	 * @param mixed  $entry   The entry.
	 * @return array{id: string, label: string}|null
	 */
	private static function read_property( string $service, mixed $entry ): ?array {
		if ( ! is_array( $entry ) || array( 'id', 'label' ) !== array_keys( $entry ) || ! is_string( $entry['id'] ) || ! is_string( $entry['label'] ) ) {
			return null;
		}

		return Service::is_property( $service, $entry['id'] ) && self::label( $entry['label'] ) === $entry['label']
			? array(
				'id'    => $entry['id'],
				'label' => $entry['label'],
			)
			: null;
	}
}
