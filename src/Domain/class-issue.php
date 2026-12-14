<?php
/**
 * Validation issue value object.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain;

/**
 * One validation problem, addressed by the path of the offending input value.
 */
final class Issue {

	/**
	 * Creates an issue.
	 *
	 * @param string $path    Path of the offending input value.
	 * @param string $code    Machine readable issue code.
	 * @param string $message Human readable message.
	 */
	public function __construct(
		public readonly string $path,
		public readonly string $code,
		public readonly string $message,
	) {
	}

	/**
	 * The issue as a plain array.
	 *
	 * @return array{path: string, code: string, message: string}
	 */
	public function to_array(): array {
		return array(
			'path'    => $this->path,
			'code'    => $this->code,
			'message' => $this->message,
		);
	}
}
