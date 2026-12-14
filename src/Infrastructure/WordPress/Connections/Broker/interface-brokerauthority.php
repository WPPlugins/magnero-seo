<?php
/**
 * The seam between the broker transport and whatever holds the identity and the signing key of this site.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

/**
 * Implemented later by the platform service of the plugin (the only code that may open the sealed key of the installation); the transport never sees the key, the state or the salts, and nothing here
 * reads an option or sends anything when an object is made. Both methods are called only while a request is being made (at the actual send and just after the answer), never at construction.
 *
 * What an implementation has to do, and why it is not a signing oracle:
 *
 * - installation() answers the CURRENT identity of this site as the broker knows it, or null when the site cannot act as that installation right now: no pairing or installation id, the state is unreadable
 *   (salts changed, copied row), the key does not open or is not the pair of the stored public key (PlatformCrypto::is_pair()), the canonical home address is not the one the installation was paired for
 *   ("moved", another product), the current blog is not the one of the state, the configuration is not usable, the installation was reset, released or re-paired. The key fingerprint of the answer
 *   (BrokerInstallation::fingerprint_of() of the public key stored NOW) is derived fresh at every call and never kept from an earlier one: it is what makes a key that was reset or replaced under the same
 *   installation id a different identity. It reads fresh state, sends nothing and returns no secret. It may also refuse when the current caller has no right to read reports or run tools: that is how "the
 *   caller" is authorized at the moment of the send.
 *
 * - sign() receives ONE BrokerSigningRequest (a fixed route for the pinned installation; see there) and either returns the base64url Ed25519 signature of exactly message(), or null to refuse. Before it signs it
 *   has to read the state fresh and check, at this very moment: that installation() would still answer the same identity as $request->installation (field by field, BrokerInstallation::same_as(), the key
 *   fingerprint included); that the current caller still holds the capability the operation needs (the report or tool right of the product, not the settings right of the connection: a delegated report user is
 *   not made an administrator and is never handed the key); and that the key opens, is whole, and is the pair of the public key whose fingerprint is the one pinned in $request->installation. It signs nothing but
 *   $request->message(), never a text it was handed some other way, and it wipes the plain key after use. A caller that is not allowed, a site that moved, a reset or a replaced key therefore make it return
 *   null and nothing is sent. The transport treats null, an exception and a malformed signature alike as a refusal, and after the answer it asks installation() again: an identity that is no longer the
 *   pinned one (the key fingerprint included) discards the answer.
 *
 * Whether the installation may keep asking after its entitlement ran out is the implementation's decision and a documented one: the broker needs a verified, active installation and no paid license.
 */
interface BrokerAuthority {

	/**
	 * The current identity of this site, or null when it cannot act as an installation now. Pure read: no network, no secret in the answer.
	 */
	public function installation(): ?BrokerInstallation;

	/**
	 * The base64url signature of exactly $request->message(), or null to refuse.
	 *
	 * @param BrokerSigningRequest $request The one fixed request to sign.
	 */
	public function sign( BrokerSigningRequest $request ): ?string;
}
