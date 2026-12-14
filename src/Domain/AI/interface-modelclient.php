<?php
/**
 * The one door to the model.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AI;

use MagneroSEO\Domain\Connections\ServiceCredential;

/**
 * What the gateway needs from a provider: to count the input tokens of a request and to ask for the message, each as ONE request of the exact bytes the request holds, with the credential it is given for the length of the
 * call only. An implementation never throws, never follows a redirect, never retries, never sends anything but the two requests of the payload to the two addresses of the contract, and never returns, logs or stores the
 * key, the request or the message of an error: its answers hold fixed words and numbers (Counted, Answer).
 */
interface ModelClient {

	/**
	 * Asks the provider to count the input tokens of a payload (a disclosure of the content, made only after the consent of a person).
	 *
	 * @param MessageRequest    $payload The request; its count body is sent as it is.
	 * @param ServiceCredential $key     The credential of the provider.
	 */
	public function count( MessageRequest $payload, ServiceCredential $key ): Counted;

	/**
	 * Asks the provider for the message (a disclosure of the content and a cost, made only after the consent of a person and the reservation of its tokens).
	 *
	 * @param MessageRequest    $payload The request; its message body is sent as it is.
	 * @param ServiceCredential $key     The credential of the provider.
	 */
	public function complete( MessageRequest $payload, ServiceCredential $key ): Answer;
}
