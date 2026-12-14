<?php
/**
 * The outcome of verifying a signed entitlement.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Licensing;

/**
 * Either "verified", with the allowlisted claims that were checked, or "invalid", with one stable reason code. Nothing else is ever exposed: the raw
 * token, the signature, the public keys, the expected identities and the payload text are never part of a result, so a result can be logged or shown.
 *
 * A verified result only says that one signed grant was genuine and in its window at the moment it was checked. It is not a stored licence, grants no
 * offline grace and knows nothing about revocation.
 */
final class EntitlementResult {

	public const MALFORMED_TOKEN       = 'malformed_token';
	public const TOKEN_TOO_LARGE       = 'token_too_large';
	public const MALFORMED_SEGMENT     = 'malformed_segment';
	public const HEADER_INVALID        = 'header_invalid';
	public const ALGORITHM_UNSUPPORTED = 'algorithm_unsupported';
	public const KEY_UNKNOWN           = 'key_unknown';
	public const SODIUM_UNAVAILABLE    = 'sodium_unavailable';
	public const SIGNATURE_INVALID     = 'signature_invalid';
	public const PAYLOAD_INVALID       = 'payload_invalid';
	public const CLAIM_MISSING         = 'claim_missing';
	public const CLAIM_UNEXPECTED      = 'claim_unexpected';
	public const CLAIM_INVALID         = 'claim_invalid';
	public const ISSUER_MISMATCH       = 'issuer_mismatch';
	public const AUDIENCE_MISMATCH     = 'audience_mismatch';
	public const ORIGIN_MISMATCH       = 'origin_mismatch';
	public const INSTANCE_MISMATCH     = 'instance_mismatch';
	public const NOT_YET_VALID         = 'not_yet_valid';
	public const EXPIRED               = 'expired';
	public const CONFIGURATION_INVALID = 'configuration_invalid';

	/**
	 * Whether the grant verified.
	 *
	 * @var bool
	 */
	private bool $verified;

	/**
	 * Stable reason code of a refusal, empty for a verified grant.
	 *
	 * @var string
	 */
	private string $code;

	/**
	 * The checked claims of a verified grant, empty for a refusal.
	 *
	 * @var array<string,mixed>
	 */
	private array $claims;

	/**
	 * Use verified() or invalid().
	 *
	 * @param bool                $verified Whether the grant verified.
	 * @param string              $code     Reason code of a refusal.
	 * @param array<string,mixed> $claims   Checked claims of a verified grant.
	 */
	private function __construct( bool $verified, string $code, array $claims ) {
		$this->verified = $verified;
		$this->code     = $code;
		$this->claims   = $claims;
	}

	/**
	 * A genuine grant.
	 *
	 * @param array<string,mixed> $claims The claims the verifier checked: license_id, plan, issued_at, not_before, expires_at, features, quota.
	 */
	public static function verified( array $claims ): self {
		return new self( true, '', $claims );
	}

	/**
	 * A refused grant.
	 *
	 * @param string $code One of the reason constants of this class.
	 */
	public static function invalid( string $code ): self {
		return new self( false, $code, array() );
	}

	/**
	 * Whether the grant verified.
	 */
	public function is_verified(): bool {
		return $this->verified;
	}

	/**
	 * Reason code of a refusal; an empty string for a verified grant.
	 */
	public function code(): string {
		return $this->code;
	}

	/**
	 * The checked claims; an empty array for a refusal.
	 *
	 * @return array<string,mixed>
	 */
	public function claims(): array {
		return $this->claims;
	}
}
