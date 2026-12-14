<?php
/**
 * The signing authority of this site for the central Google broker: the one implementation of the transport's seam.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Platform;

use Closure;
use MagneroSEO\Infrastructure\WordPress\Access\AuthorityContext;
use MagneroSEO\Infrastructure\WordPress\Connections\Broker\BrokerAuthority;
use MagneroSEO\Infrastructure\WordPress\Connections\Broker\BrokerInstallation;
use MagneroSEO\Infrastructure\WordPress\Connections\Broker\BrokerRoute;
use MagneroSEO\Infrastructure\WordPress\Connections\Broker\BrokerSigningRequest;
use Throwable;

/**
 * Wraps a PlatformService built for ONE site frame (PlatformServices::broker_authority()) and answers the two questions of the broker transport: who is this site right now (installation()), and the signature
 * of one fixed request (sign()). It adds what the key holder cannot know: who is asking and for which operation, and whether the request is one the broker table can express. It sends nothing, stores
 * nothing, changes no premium or connection state, reads no key itself and returns no key: the secret is opened and wiped inside PlatformService, which answers this class with an identity value or a signature only.
 *
 * The permission policy ($permit) is a trusted callable that only the composition supplies, never a request: function ( string $operation, int $actor ): bool, asked with one of the five BrokerRoute operations
 * (installation() asks for BrokerRoute::STATUS, because it has no operation of its own; the policy must therefore allow the status to every actor that may use any other operation, or the identity
 * check that follows each answer would end a legitimate call) and the person on whose behalf the call is made. It must decide the module switch, the selected backend, and the report or tool right of the product
 * for that fixed operation, from the actor id alone and without reading the request, a cookie or any parameter; it must not write, and it must not grant the settings permission of the connection. It answers exactly
 * true to allow; false, anything else or an exception is a refusal. With no policy (null) every method refuses: there is no default and no "administrator" fallback. The actor comes from a closure the composition
 * supplies too (the current person of a request, or the recorded person of a queued unit after its own lease check): it must be a positive user id, there is no system or anonymous actor here and nothing a browser
 * sends selects one, and the same actor must still be the current one at every later check of the call (inside the permission closure, after the policy, so that no actor callback runs after the key holder's last
 * read of the row). The default actor closure is get_current_user_id(), which is WordPress' pluggable current-user initialization (it may run determine_current_user filters and load the user) and so is code outside of this class too.
 * That the policy and the actor closure are pure and write nothing is a CONTRACT of the composition, not something this class enforces: a callback that changes the same site's state is caught only by the
 * key holder's second read of the row (byte equality), and only for state that is in that row. A later composition that needs a system path must add it as an explicit decision.
 *
 * What is checked, at the very moment of each call and never from a value kept from an earlier one (the object keeps no identity, no fingerprint and no answer):
 *
 * - installation(): the pinned site frame holds (AuthorityContext, before and after); the policy allows STATUS for the actor; and PlatformService::broker_identity() derives the identity from fresh state (see there:
 *   READ, configuration, home, product, instance, grant row, no denial, genuine token, key pair, fingerprint of the public key read now) with the frame and the policy checked around each outside read.
 * - sign(): the same, with the operation of the request; plus the request itself is re-judged: a known operation whose method and path are exactly the table's for its installation, a nonce of 32 base64url
 *   bytes, a timestamp within MAX_SKEW seconds of the clock now (the transport signs the very instant it reads it; the broker's own window is wider), and the blog of the pinned installation is the blog of the frame. Only then does
 *   the key holder compare the fresh identity with $request->installation field by field and sign exactly message(), nothing else.
 *
 * The frame is a pinned AuthorityContext captured when the composition was made (the database object, the blog, the options and user tables): the authority and the store of its PlatformService both work only in that
 * site and refuse in any other (and work again when it is back); nothing is rebound. The ambient PlatformState of PlatformServices::service() is not used here.
 *
 * Honest limits: the check immediately before the signature and the signature are not atomic, and the interval between the signature and the effect at the broker is not closed by anything (the transport asks
 * installation() again after the answer and discards it when the identity changed, which does not unsend the request); a frame that moves away and back inside one outside call, two sites that one database
 * object routes under the same blog and table names, the physical database, and code that can run anything in this process (including the policy closure) are not seen; the last-check time of the grant is the
 * saved one (no remote check happens here); the installation id of the grant is not a claim of the signed token, so it is trusted from the saved state, and a wrong one fails at the broker, which verifies the signature against the
 * key registered for that installation. Nothing calls this class yet: no hook, route, screen, command, tool or job reaches it.
 */
final class PlatformBrokerAuthority implements BrokerAuthority {

	/**
	 * The most seconds the timestamp of a request may differ from the clock at the moment it is signed.
	 */
	public const MAX_SKEW = 60;

	/**
	 * The intended site, an owned copy of the context the composition pinned.
	 *
	 * @var AuthorityContext
	 */
	private readonly AuthorityContext $context;

	/**
	 * Creates the authority; reads no option, opens no key and sends nothing.
	 *
	 * @param PlatformService  $platform The service built for the same pinned context (the only holder of the key).
	 * @param AuthorityContext $context  The pinned intended site; copied.
	 * @param Closure|null     $permit   function ( string $operation, int $actor ): bool, the trusted policy; null refuses everything.
	 * @param Closure          $actor    function (): int, the person the call is made for (a positive user id; anything else refuses).
	 * @param Closure|null     $clock    function (): int, Unix time; time() when null.
	 */
	public function __construct(
		private readonly PlatformService $platform,
		AuthorityContext $context,
		private readonly ?Closure $permit,
		private readonly Closure $actor,
		private readonly ?Closure $clock = null
	) {
		$this->context = clone $context;
	}

	/**
	 * The current identity of this site as the broker knows it, or null when it cannot act as an installation now. Fresh state, no network, no secret in the answer.
	 */
	public function installation(): ?BrokerInstallation {
		try {
			$actor = $this->actor_now();
			$blog  = $this->blog();

			if ( null === $actor || null === $blog ) {
				return null;
			}

			$installation = $this->platform->broker_identity( $this->allowing( BrokerRoute::STATUS, $actor ) );

			// No callback runs here: the actor and the policy were asked inside the key holder, before its last read of the row.
			return null !== $installation && $installation->blog_id === $blog && $this->context->holds() ? $installation : null;
		} catch ( Throwable ) {
			return null;
		}
	}

	/**
	 * The base64url signature of exactly $request->message(), or null to refuse.
	 *
	 * @param BrokerSigningRequest $request The one fixed request to sign.
	 */
	public function sign( BrokerSigningRequest $request ): ?string {
		try {
			$actor = $this->actor_now();
			$blog  = $this->blog();

			if ( null === $actor || null === $blog || $request->installation->blog_id !== $blog || ! $this->fixed( $request ) ) {
				return null;
			}

			$signature = $this->platform->broker_sign( $request, $this->allowing( $request->operation, $actor ) );

			// A signature made while the person, the site or the stored row changed was already discarded inside the key holder (its last permission, with the actor asked after the policy, and the last read of the
			// row). No callback runs here: only the environment-only frame is proven once more.
			return null !== $signature && $this->context->holds() ? $signature : null;
		} catch ( Throwable ) {
			return null;
		}
	}

	/**
	 * The permission of one call for the key holder to ask again around each outside read and immediately before and after the key is used: the same person, and the policy for the fixed operation. The
	 * actor is compared before the policy (to refuse early) and AGAIN AFTER it, so that the last callback of every check is the actor closure and nothing is asked of this class once the key holder has made its
	 * last read of the row: it is the key holder that reads the row after this closure returned (see PlatformService::broker_fresh()), so a change that either callback makes to the same site's state is seen there.
	 *
	 * @param string $operation One of the BrokerRoute operations.
	 * @param int    $actor     The person the call was started for.
	 */
	private function allowing( string $operation, int $actor ): Closure {
		$permit = $this->permit;

		return function () use ( $permit, $operation, $actor ): bool {
			return null !== $permit && $this->actor_is( $actor ) && true === $permit( $operation, $actor ) && $this->actor_is( $actor );
		};
	}

	/**
	 * The person this call is made for; null with no policy, or when the actor is not a positive user id (nothing anonymous or system is accepted).
	 */
	private function actor_now(): ?int {
		if ( null === $this->permit ) {
			return null;
		}

		$actor = ( $this->actor )();

		return is_int( $actor ) && $actor >= 1 ? $actor : null;
	}

	/**
	 * Whether the current person is still the one the call was started for. The actor closure is asked afresh at every call, and the policy that runs between two asks may change the current person, so
	 * this is impure: the comparison after the policy is a real second question, not the answer of the first.
	 *
	 * @phpstan-impure
	 *
	 * @param int $actor The person the call was started for.
	 */
	private function actor_is( int $actor ): bool {
		return ( $this->actor )() === $actor;
	}

	/**
	 * The blog of the pinned frame while it holds; null when the current site is not it.
	 */
	private function blog(): ?int {
		$entered = $this->context->enter();

		return null === $entered ? null : $entered['blog'];
	}

	/**
	 * Whether a request is exactly one the broker table can express for its installation, and made just now: the method and the path are the table's (never taken on trust from the value), the nonce is 32
	 * base64url bytes and the timestamp is close to the clock.
	 *
	 * @param BrokerSigningRequest $request The request.
	 */
	private function fixed( BrokerSigningRequest $request ): bool {
		$method = BrokerRoute::method( $request->operation );
		$path   = BrokerRoute::path( $request->operation, $request->installation->installation_id, $request->subject );
		$now    = null === $this->clock ? time() : ( $this->clock )();

		return null !== $method && $method === $request->method
			&& null !== $path && $path === $request->path
			&& $request->timestamp >= 1000000000 && abs( $request->timestamp - $now ) <= self::MAX_SKEW
			&& null !== PlatformCrypto::decode_exact( $request->nonce, 32 );
	}
}
