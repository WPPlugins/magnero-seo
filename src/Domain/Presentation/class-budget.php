<?php
/**
 * The size checks of a projection.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Presentation;

/**
 * The pure checks that keep a projection inside its bounds (see Limits): every typed text and address, the HTML of the head, the structured data (its nodes and the bytes of its one
 * script) and the encoded answer as a whole. A projection that is over any of them is refused as a whole (Reason::OVER_BUDGET): nothing is cut, shortened or repaired, because a cut
 * script, a half tag or a shortened title would be a different answer from the one the page gives. Lengths are measured in bytes, as the bounds are written.
 */
final class Budget {

	/**
	 * Whether every text of a list is within Limits::TEXT_BYTES.
	 *
	 * @param array<array-key, mixed> $texts The values; anything that is not a text is not counted.
	 */
	public static function texts_fit( array $texts ): bool {
		foreach ( $texts as $text ) {
			if ( is_string( $text ) && strlen( $text ) > Limits::TEXT_BYTES ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether every address of a list is within Limits::VALUE_URL_BYTES.
	 *
	 * @param array<array-key, mixed> $urls The values; anything that is not a text is not counted.
	 */
	public static function urls_fit( array $urls ): bool {
		foreach ( $urls as $url ) {
			if ( is_string( $url ) && strlen( $url ) > Limits::VALUE_URL_BYTES ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether the head tags are within Limits::HTML_BYTES.
	 *
	 * @param string $html The head tags.
	 */
	public static function html_fits( string $html ): bool {
		return strlen( $html ) <= Limits::HTML_BYTES;
	}

	/**
	 * Whether a graph is within Limits::SCHEMA_NODES nodes.
	 *
	 * @param array<array-key, mixed> $nodes The nodes of the graph.
	 */
	public static function nodes_fit( array $nodes ): bool {
		return count( $nodes ) <= Limits::SCHEMA_NODES;
	}

	/**
	 * Whether the one structured data script is within Limits::SCHEMA_BYTES.
	 *
	 * @param string $script The script, the whole tag.
	 */
	public static function script_fits( string $script ): bool {
		return strlen( $script ) <= Limits::SCHEMA_BYTES;
	}

	/**
	 * Whether an encoded answer is within Limits::RESPONSE_BYTES.
	 *
	 * @param string $encoded The encoded answer.
	 */
	public static function response_fits( string $encoded ): bool {
		return strlen( $encoded ) <= Limits::RESPONSE_BYTES;
	}
}
