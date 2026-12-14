<?php
/**
 * The payment methods a location can say it accepts.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Local;

/**
 * The closed list of payment methods a location can say it accepts, with their English schema.org text. Only a ticked method is ever
 * stated. Pure and stateless.
 */
final class Payments {

	/**
	 * Id to the text of the method.
	 */
	private const METHODS = array(
		'cash'          => 'Cash',
		'credit_card'   => 'Credit Card',
		'debit_card'    => 'Debit Card',
		'bank_transfer' => 'Bank Transfer',
		'mobile'        => 'Mobile Payment',
		'cheque'        => 'Cheque',
	);

	/**
	 * The ids of the methods, in the order they are offered.
	 *
	 * @return string[]
	 */
	public static function ids(): array {
		return array_keys( self::METHODS );
	}

	/**
	 * Whether the value is the id of a method.
	 *
	 * @param mixed $id Candidate, any type.
	 */
	public static function is_valid( mixed $id ): bool {
		return is_string( $id ) && isset( self::METHODS[ $id ] );
	}

	/**
	 * The English text of a method, or an empty string for an id that is not one.
	 *
	 * @param string $id Method id.
	 */
	public static function text( string $id ): string {
		return self::METHODS[ $id ] ?? '';
	}
}
