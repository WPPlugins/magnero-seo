<?php
/**
 * One finding of one live check on one object.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Diagnostics;

use MagneroSEO\Domain\Analysis\Audit\AuditCatalog;

/**
 * The outcome of one live rule (one of the AuditCatalog rules of the HTTP phase) for one observed object: the rule, its status (Status), a fixed code that says what was
 * seen or why nothing could be said, and a short cleaned detail (an observed value such as the canonical address a page printed, or a count). Immutable; the stored form is
 * {"r":"live_canonical","s":"attention","c":"canonical_differs","d":"https://..."}.
 */
final class Finding {

	/**
	 * Creates the finding.
	 *
	 * @param string $rule   A live rule id (AuditCatalog::PHASE_HTTP).
	 * @param string $status A Status word.
	 * @param string $code   A fixed word that says what was seen (an empty text for a plain pass).
	 * @param string $detail A cleaned observed value, at most Status::DETAIL_CHARS characters.
	 */
	public function __construct(
		public readonly string $rule,
		public readonly string $status,
		public readonly string $code = '',
		public readonly string $detail = '',
	) {
	}

	/**
	 * Whether the finding is one that asks for attention.
	 */
	public function attention(): bool {
		return Status::ATTENTION === $this->status;
	}

	/**
	 * The stored form.
	 *
	 * @return array{r: string, s: string, c: string, d: string}
	 */
	public function to_array(): array {
		return array(
			'r' => $this->rule,
			's' => $this->status,
			'c' => $this->code,
			'd' => $this->detail,
		);
	}

	/**
	 * A finding read from its stored form, or null when the value is not exactly that form.
	 *
	 * @param mixed $raw The decoded value.
	 */
	public static function from_array( mixed $raw ): ?self {
		if ( ! is_array( $raw ) || array( 'r', 's', 'c', 'd' ) !== array_keys( $raw ) ) {
			return null;
		}

		$rule   = $raw['r'];
		$status = $raw['s'];
		$code   = $raw['c'];
		$detail = $raw['d'];

		if ( ! is_string( $rule ) || AuditCatalog::PHASE_HTTP !== AuditCatalog::phase( $rule ) || ! Status::is_status( $status ) ) {
			return null;
		}

		if ( ! is_string( $code ) || ( '' !== $code && ! Status::is_word( $code ) ) || ! is_string( $detail ) || mb_strlen( $detail, 'UTF-8' ) > Status::DETAIL_CHARS ) {
			return null;
		}

		return new self( $rule, $status, $code, $detail );
	}
}
