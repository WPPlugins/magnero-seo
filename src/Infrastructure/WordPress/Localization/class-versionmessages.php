<?php
/**
 * The words of a blocked stored document, in the language of the person.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Localization;

use MagneroSEO\Domain\VersionDecision;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The WordPress side of VersionDecision::message(): the domain keeps its fixed English sentences and stays free of WordPress, and this class gives each of the five known reason codes its sentence as ONE literal text of the
 * plugin domain, so the extractor and the catalog see it. The English of every sentence is exactly the English of the domain. A code that is not one of the five (and a decision that blocks nothing) gets the empty string, as in the
 * domain; nothing else is ever handed to gettext, and the decision, its code and its data are never changed.
 */
final class VersionMessages {

	/**
	 * The sentence of a decision, translated.
	 *
	 * @param VersionDecision $decision The decision.
	 */
	public static function message( VersionDecision $decision ): string {
		return match ( $decision->code ) {
			VersionDecision::FUTURE_VERSION => __( 'The stored data was written by a newer version of Magnero SEO, so it was left unchanged.', 'magnero-seo' ),
			VersionDecision::INVALID_VERSION => __( 'The stored data has an invalid version marker, so it was left unchanged.', 'magnero-seo' ),
			VersionDecision::CORRUPT_DOCUMENT => __( 'The stored value is not a document Magnero SEO can read, so it was left unchanged.', 'magnero-seo' ),
			VersionDecision::UNKNOWN_FIELD => __( 'The stored data has fields this version does not know, so it was left unchanged.', 'magnero-seo' ),
			VersionDecision::INVALID_FIELD => __( 'The stored data has values this version cannot convert without changing them, so it was left unchanged.', 'magnero-seo' ),
			default => '',
		};
	}
}
