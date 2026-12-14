<?php
/**
 * The stored SEO document of an object as the file, the list and the revisions show it.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Portability;

use MagneroSEO\Domain\MetaSchema;
use MagneroSEO\Domain\OwnedData;
use MagneroSEO\Domain\Versioning;

/**
 * One reader of what SourceDb::meta() found for the SEO document key of one object, shared by the CSV export and the bulk list, so that the two never disagree
 * about what an object holds. The answer is the document (only the fields that are set, normalised as the product reads them), an EMPTY list for an object that
 * has no row of the key (nothing is set: a genuine absence), or null for a document that must not be shown as if it were an empty one: more than one row, a value
 * that is NULL, a document of a newer or an unknown version, a damaged one, a value over the bound of the read, a page whose rows overflowed, or a read that
 * failed (the pseudo keys of SourceDb). Nothing is written.
 */
final class SeoDocs {

	/**
	 * The document of an object.
	 *
	 * @param array<string, list<string|null>> $found What SourceDb::meta() found for the object (its entry in the result; an empty array when it found nothing).
	 * @return array<string, string|bool>|null
	 */
	public static function read( array $found ): ?array {
		if ( isset( $found['~err'] ) || isset( $found['~big'] ) || isset( $found['~overflow'] ) ) {
			return null;
		}

		$values = $found[ OwnedData::META_KEY ] ?? array();

		if ( array() === $values ) {
			return array();
		}

		if ( count( $values ) > 1 || null === $values[0] ) {
			return null;
		}

		// The stored text is decoded as plain data (no class is ever built from it) BEFORE the version and the schema are looked at; a text that cannot be read as
		// plain data is a document that must not be shown, never an empty one.
		$decoded = SafeData::stored( $values[0] );

		if ( ! $decoded['ok'] || Versioning::meta( $decoded['value'], false )->is_blocked() ) {
			return null;
		}

		return MetaSchema::from_stored( $decoded['value'] );
	}
}
