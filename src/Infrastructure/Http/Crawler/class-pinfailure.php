<?php
/**
 * The pin of a connection could not be applied, so no request is made.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\Http\Crawler;

use RuntimeException;

/**
 * Thrown from the hook that receives the cURL handle of one request, before the handle is executed, when an option that keeps the request safe (the pinned
 * address, the protocols, the redirects, the proxy, the certificate checks) could not be set. It carries no message of the other server and no address: the
 * transport catches it and answers "unsupported_transport" for the request, which was never sent.
 */
final class PinFailure extends RuntimeException {
}
