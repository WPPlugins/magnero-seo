<?php
/**
 * A short fingerprint of a settings document, to notice that it changed while a page was open.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Setup;

/**
 * The fingerprint of the settings document: the first 32 hexadecimal digits of the SHA-256 of its canonical JSON (keys in order, however nested).
 * The review of the setup guide prints the fingerprint of the settings it compared the answers with, and the apply step is refused when the
 * stored settings no longer have that fingerprint: somebody (another tab, another administrator, the REST route) changed them in between, so
 * what was reviewed is not what would be overwritten. The settings document has no revision counter of its own, and this adds none to it.
 * Not a secret and not a signature, only a change detector.
 */
final class Fingerprint {

	/**
	 * The fingerprint of a document; an empty text when the document cannot be written as JSON, which matches no fingerprint a form can post, so nothing
	 * is applied on such a document.
	 *
	 * @param array<array-key, mixed> $document The settings document.
	 */
	public static function of( array $document ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure PHP of the domain (no WordPress call there); wp_json_encode() retries a failed encoding on a sanitised copy, while a change detector must fail closed.
		$json = json_encode( self::ordered( $document ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION );

		return false === $json ? '' : substr( hash( 'sha256', $json ), 0, 32 );
	}

	/**
	 * The same value with the keys of every object in order, so that the order a document was built in does not matter.
	 *
	 * @param mixed $value Any value of a document.
	 */
	private static function ordered( mixed $value ): mixed {
		if ( ! is_array( $value ) ) {
			return $value;
		}

		$ordered = array_map( array( self::class, 'ordered' ), $value );

		if ( ! array_is_list( $ordered ) ) {
			ksort( $ordered, SORT_STRING );
		}

		return $ordered;
	}
}
