<?php
/**
 * What a call of the link editing service came to.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing;

use MagneroSEO\Domain\Analysis\LinkEditing\Operation;

/**
 * The answer of every operation of the service: whether it worked, a Code word when it did not (and a fixed detail word when there is one), the operation it
 * is about and, for a preview, the plan. It carries no text of a post, no address typed by a person and no message of an exception.
 */
final class EditOutcome {

	/**
	 * Creates the outcome; ok() and refused() are the way in.
	 *
	 * @param bool                 $ok        Whether the call worked.
	 * @param string               $code      A Code word, empty when it worked.
	 * @param string               $detail    A fixed word that says more, empty for none.
	 * @param Operation|null       $operation The operation the call is about.
	 * @param Plan|null            $plan      The plan, for a preview.
	 * @param array<string, mixed> $data      What else the call has to say (counters, flags), fixed keys and scalar values.
	 */
	private function __construct(
		public readonly bool $ok,
		public readonly string $code,
		public readonly string $detail,
		public readonly ?Operation $operation,
		public readonly ?Plan $plan,
		public readonly array $data,
	) {
	}

	/**
	 * A call that worked.
	 *
	 * @param Operation|null       $operation The operation the call is about.
	 * @param Plan|null            $plan      The plan, for a preview.
	 * @param array<string, mixed> $data      What else the call has to say.
	 */
	public static function ok( ?Operation $operation = null, ?Plan $plan = null, array $data = array() ): self {
		return new self( true, '', '', $operation, $plan, $data );
	}

	/**
	 * A call that was refused or failed.
	 *
	 * @param string               $code      A Code word.
	 * @param string               $detail    A fixed word that says more, empty for none.
	 * @param Operation|null       $operation The operation the call is about, when known.
	 * @param Plan|null            $plan      The plan that was refused, to show why.
	 * @param array<string, mixed> $data      What else the refusal has to say (the refused fields of a request), fixed keys and fixed words.
	 */
	public static function refused( string $code, string $detail = '', ?Operation $operation = null, ?Plan $plan = null, array $data = array() ): self {
		return new self( false, $code, $detail, $operation, $plan, $data );
	}
}
