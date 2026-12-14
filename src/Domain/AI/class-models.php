<?php
/**
 * The models the family may call.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AI;

/**
 * The closed table of the models the settings may name: the four API aliases that the model overview of the provider lists (read on 13 October 2026), each with the context and the largest output the provider documents
 * and whether it supports the structured output. A model that is not in the table is not supported, whatever its name looks like: support is never invented, and a model of the session that built this product is not a
 * model of the table unless the provider lists it. Whether a given account may call a model was not verified; the provider's answer to the first real call says it.
 *
 * Prices are NOT in the table: the headline prices of the provider are published per model with a "from" for the smallest one, which is no exact bound, and a price list ages. The settings may hold prices that an administrator
 * typed; they only ever make an ESTIMATE (never a guarantee of a bill), and the hard bound of the family is the budget in tokens.
 */
final class Models {

	/**
	 * The table: the model, its context in tokens, its largest output in tokens and whether it supports the structured output.
	 */
	private const TABLE = array(
		'claude-fable-5-1'  => array(
			'context'    => 1000000,
			'max_output' => 128000,
			'structured' => true,
		),
		'claude-opus-5-5'   => array(
			'context'    => 1000000,
			'max_output' => 128000,
			'structured' => true,
		),
		'claude-sonnet-5-5' => array(
			'context'    => 1000000,
			'max_output' => 128000,
			'structured' => true,
		),
		'claude-haiku-5-5'  => array(
			'context'    => 1000000,
			'max_output' => 128000,
			'structured' => true,
		),
	);

	/**
	 * The ids of the models, in the order of the table.
	 *
	 * @return list<string>
	 */
	public static function ids(): array {
		return array_keys( self::TABLE );
	}

	/**
	 * Whether a value is the id of a model of the table.
	 *
	 * @param mixed $value The value.
	 */
	public static function has( mixed $value ): bool {
		return is_string( $value ) && isset( self::TABLE[ $value ] );
	}

	/**
	 * The context of a model in tokens, 0 for a model that is not in the table.
	 *
	 * @param string $model The model.
	 */
	public static function context( string $model ): int {
		return self::TABLE[ $model ]['context'] ?? 0;
	}

	/**
	 * The largest output of a model in tokens, 0 for a model that is not in the table.
	 *
	 * @param string $model The model.
	 */
	public static function max_output( string $model ): int {
		return self::TABLE[ $model ]['max_output'] ?? 0;
	}

	/**
	 * Whether a model supports the structured output (false for a model that is not in the table).
	 *
	 * @param string $model The model.
	 */
	public static function structured( string $model ): bool {
		return self::TABLE[ $model ]['structured'] ?? false;
	}
}
