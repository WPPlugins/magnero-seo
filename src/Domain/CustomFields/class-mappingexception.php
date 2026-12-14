<?php
/**
 * Refusal of an invalid mapping.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\CustomFields;

use InvalidArgumentException;

/**
 * Thrown when a mapping or a value map is refused. Only the fixed code is carried; the offending input is never echoed.
 */
final class MappingException extends InvalidArgumentException {

	/**
	 * The fixed refusal code.
	 *
	 * @var string
	 */
	private string $reason;

	/**
	 * Creates the refusal.
	 *
	 * @param string $reason One of the MAPPING_* or VALUES_INVALID codes of Code.
	 */
	public function __construct( string $reason ) {
		parent::__construct( $reason );

		$this->reason = $reason;
	}

	/**
	 * The fixed refusal code.
	 */
	public function reason(): string {
		return $this->reason;
	}
}
