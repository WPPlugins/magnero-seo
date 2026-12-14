<?php
/**
 * One request for a message, as the gateway and the client see it.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AI;

/**
 * What the gateway and the client need to know of ONE call, whatever it is for (a suggestion for a post, one prompt of the brand sampling): the word of its kind (it names the call in the ledger), the model, the ceiling
 * of the output tokens, the exact bodies of the two requests (the count and the message), the digest that names both, and the worst case of the tokens the call can take. An implementation is immutable, builds its bodies
 * once and never sends anything itself; what a person consented to is the digest, and what is sent is the text the digest was taken of.
 */
interface MessageRequest {

	/**
	 * The short fixed word of the kind of the call (a plain lower case word of at most 20 characters).
	 */
	public function kind(): string;

	/**
	 * The model.
	 */
	public function model(): string;

	/**
	 * The ceiling of the output tokens.
	 */
	public function max_tokens(): int;

	/**
	 * The exact body of the message request.
	 */
	public function create_json(): string;

	/**
	 * The exact body of the count request.
	 */
	public function count_json(): string;

	/**
	 * The digest that names both bodies (64 hexadecimal characters).
	 */
	public function digest(): string;

	/**
	 * The worst case of all the tokens of the call: every byte of the request a token, the framing, and the whole output.
	 */
	public function ceiling(): int;
}
