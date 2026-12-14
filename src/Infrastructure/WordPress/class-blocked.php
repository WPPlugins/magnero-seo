<?php
/**
 * Defined error for writes over an unsupported stored document.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress;

use MagneroSEO\Domain\VersionDecision;
use MagneroSEO\Infrastructure\WordPress\Localization\VersionMessages;
use WP_Error;

/**
 * The one defined answer to a write that would touch a stored document of a newer, unknown or damaged
 * version: HTTP 409, a fixed code, the document kind and the reason code. No stored content is echoed.
 */
final class Blocked {

	public const CODE = 'magneroseo_unsupported_document';

	/**
	 * Builds the 409 error for a write over an unsupported stored document.
	 *
	 * @param 'settings'|'meta' $document Document kind: settings or meta.
	 * @param VersionDecision   $decision The blocking decision.
	 */
	public static function error( string $document, VersionDecision $decision ): WP_Error {
		return new WP_Error(
			self::CODE,
			VersionMessages::message( $decision ),
			array(
				'status'   => 409,
				'document' => $document,
				'reason'   => $decision->code,
			)
		);
	}
}
