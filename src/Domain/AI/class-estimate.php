<?php
/**
 * The guarded estimate of the tokens and of the cost of a call.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AI;

/**
 * Pure arithmetic of the budget, in one place. The hard bound of the family is the budget in TOKENS; a number of money is only ever an estimate made from the prices an administrator typed (the product knows no price), shown
 * as such and never used to decide whether a call may be sent.
 *
 *  - guarded(): the tokens that are RESERVED for a call once the provider has counted its input: the count, plus a margin laid over it (Limits::MARGIN_PERCENT of it and Limits::MARGIN_FIXED), plus the whole output the
 *    call may produce. The count of the provider is an estimate and says nothing certain about a bill, which is why the margin exists; it is a guard of this product, not a promise that the real use stays under it, and a
 *    call that uses more is recorded as an overrun (Ledger) and counted in full.
 *  - money(): the estimate of the cost of a number of input and output tokens from typed prices (micro dollars for a million tokens), null when no price was typed. Rounded up to a whole micro dollar.
 */
final class Estimate {

	/**
	 * The tokens to reserve for a call whose input the provider counted.
	 *
	 * @param int $counted    The input tokens the provider counted, at least 0.
	 * @param int $max_tokens The ceiling of the output tokens of the call.
	 */
	public static function guarded( int $counted, int $max_tokens ): int {
		$counted = max( 0, $counted );

		return $counted + intdiv( $counted * Limits::MARGIN_PERCENT + 99, 100 ) + Limits::MARGIN_FIXED + max( 0, $max_tokens );
	}

	/**
	 * The estimate of the cost of a number of tokens, in micro dollars, null when no price was typed for the direction that has tokens.
	 *
	 * @param int      $input    The input tokens.
	 * @param int      $output   The output tokens.
	 * @param Settings $settings The settings that hold the typed prices.
	 */
	public static function money( int $input, int $output, Settings $settings ): ?int {
		if ( ( $input > 0 && $settings->price_in() < 1 ) || ( $output > 0 && $settings->price_out() < 1 ) ) {
			return null;
		}

		if ( 0 === $settings->price_in() && 0 === $settings->price_out() ) {
			return null;
		}

		return intdiv( max( 0, $input ) * $settings->price_in() + 999999, 1000000 ) + intdiv( max( 0, $output ) * $settings->price_out() + 999999, 1000000 );
	}
}
