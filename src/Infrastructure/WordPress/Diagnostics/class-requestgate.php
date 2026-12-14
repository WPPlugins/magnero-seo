<?php
/**
 * What a request of the diagnostics has to prove before it is sent.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Diagnostics;

use Closure;
use MagneroSEO\Domain\Crawler\Budget;

/**
 * The facts a caller binds to every request it makes through the Requester: for whom it is made (a person, never nobody), the configuration epoch it started under (a switch
 * of the module or of the opt-in since then ends it), the one origin it may talk to (null only for the import of rules from an address, whose every hop the caller judges itself),
 * the token of the worker (the same token names the lease and the hold on the host rate), the budget of the tick (every hop, retry and fallback spends from it) and an optional
 * check that the person still has the right to work on the object, asked again before EVERY request. Immutable.
 */
final class RequestGate {

	/**
	 * Creates the gate.
	 *
	 * @param int          $user    The person the request is made for.
	 * @param int|null     $epoch   The configuration epoch that must still hold, null for none.
	 * @param string|null  $origin  The only origin (scheme and host) the request may go to, null for none.
	 * @param string       $token   The token of the worker: 32 lower-case hexadecimal characters.
	 * @param Budget       $budget  What the tick may still spend.
	 * @param Closure|null $allowed Called before every request, returns true while the person may still work on the object; null for none.
	 * @param bool         $leased  Whether the worker must hold the network lease (a live run and every explicit check do).
	 *
	 * @phpstan-param (Closure(): bool)|null $allowed
	 */
	public function __construct(
		public readonly int $user,
		public readonly ?int $epoch,
		public readonly ?string $origin,
		public readonly string $token,
		public readonly Budget $budget,
		public readonly ?Closure $allowed = null,
		public readonly bool $leased = true,
	) {
	}
}
