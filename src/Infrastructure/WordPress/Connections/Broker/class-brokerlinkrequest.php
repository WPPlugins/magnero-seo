<?php
/**
 * The exact JSON bodies of the connect and account routes of the central Google broker.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

/**
 * Pure builders of the three request bodies of CONTRACT.md §1, §4 and §6 (the other routes have none). Each answers the exact bytes that are signed and sent, or null when a member is not what the contract says: a lowercase
 * UUID attempt id, the SHA-256 hex of the binding secret, the binding secret itself (base64url of exactly 32 bytes), the return URL (the WordPress admin address, at most 2048 characters, no control character, userinfo or
 * fragment; the broker judges its origin), the property ids (text of at most 512 characters) and the revision (a positive whole number or null). Nothing is repaired, cut or defaulted. The bytes are compact JSON with the
 * members in the contract's order, slashes and Unicode unescaped.
 */
final class BrokerLinkRequest {

	/**
	 * Longest return URL the broker accepts.
	 */
	public const MAX_RETURN_URL = 2048;

	private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

	/**
	 * The body that starts an authorization: {"attempt_id", "binding_hash", "return_url"}.
	 *
	 * @param string $attempt_id   The attempt id, a lowercase UUID.
	 * @param string $binding_hash The SHA-256 hex (64 lowercase characters) of the binding secret.
	 * @param string $return_url   The WordPress admin address the browser comes back to.
	 */
	public static function authorize( string $attempt_id, string $binding_hash, string $return_url ): ?string {
		if ( null === BrokerShape::uuid( $attempt_id ) || 1 !== preg_match( '/^[0-9a-f]{64}$/D', $binding_hash ) || ! self::is_return_url( $return_url ) ) {
			return null;
		}

		return self::encode(
			array(
				'attempt_id'   => $attempt_id,
				'binding_hash' => $binding_hash,
				'return_url'   => $return_url,
			)
		);
	}

	/**
	 * The body that finalizes an authorization: {"attempt_id", "binding_secret"}.
	 *
	 * @param string $attempt_id     The attempt id of the authorization.
	 * @param string $binding_secret The binding secret, base64url of exactly 32 bytes (43 characters).
	 */
	public static function finalize( string $attempt_id, #[\SensitiveParameter] string $binding_secret ): ?string {
		if ( null === BrokerShape::uuid( $attempt_id ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{43}$/D', $binding_secret ) ) {
			return null;
		}

		return self::encode(
			array(
				'attempt_id'     => $attempt_id,
				'binding_secret' => $binding_secret,
			)
		);
	}

	/**
	 * The body that saves the mapping: {"search_console", "analytics", "revision"}, and "adsense" between them when the choice of an AdSense account is part of the save (CONTRACT.md §6).
	 *
	 * @param string|null       $search_console The Search Console property id, or null for none.
	 * @param string|null       $analytics      The Analytics property id, or null for none.
	 * @param int|null          $revision       The revision of the mapping the choice was made on, or null for none yet.
	 * @param string|false|null $adsense        The AdSense account name (accounts/pub-…) or null for none; false leaves the member out (the AdSense mapping then stays as it is at the broker).
	 */
	public static function mapping( ?string $search_console, ?string $analytics, ?int $revision, string|false|null $adsense = false ): ?string {
		foreach ( array( $search_console, $analytics ) as $id ) {
			if ( null !== $id && null === BrokerShape::text( $id, 512 ) ) {
				return null;
			}
		}

		if ( is_string( $adsense ) && 1 !== preg_match( BrokerAdsenseReader::ACCOUNT, $adsense ) ) {
			return null;
		}

		if ( null !== $revision && ( $revision < 1 || $revision > BrokerStore::MAX_REVISION ) ) {
			return null;
		}

		$members = array(
			'search_console' => $search_console,
			'analytics'      => $analytics,
		);

		if ( false !== $adsense ) {
			$members['adsense'] = $adsense;
		}

		$members['revision'] = $revision;

		return self::encode( $members );
	}

	/**
	 * Whether a text is a return URL the request may carry: an http or https address, 2048 characters at most, printable ASCII only (a longer or odder address would be refused by the broker), no userinfo and no fragment.
	 *
	 * @param string $url The address.
	 */
	public static function is_return_url( string $url ): bool {
		return strlen( $url ) <= self::MAX_RETURN_URL
			&& 1 === preg_match( '#^https?://[^\s/?\#@]+(?:[/?][\x21-\x7E]*)?$#D', $url )
			&& ! str_contains( $url, '#' );
	}

	/**
	 * Compact JSON of a member list; null when it cannot be encoded.
	 *
	 * @param array<string, mixed> $members The members.
	 */
	private static function encode( array $members ): ?string {
		$text = wp_json_encode( $members, self::JSON );

		return is_string( $text ) ? $text : null;
	}
}
