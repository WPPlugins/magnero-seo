<?php
/**
 * The key by which an address is recognised as the address of a target.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing;

use MagneroSEO\Domain\Analysis\Links\LinkClass;
use MagneroSEO\Domain\Analysis\Links\LinkClassifier;

/**
 * Two addresses are the same target when their keys are equal: for an address of this site the path (without its trailing slash, percent encodings in their one
 * canonical form, dot segments resolved, relative addresses read against the page they stand on) and the query as written; for an address of another site the whole
 * address (scheme, host, port, path, query) without its trailing slash. The fragment is never part of a key. Nothing is requested and nothing is looked up: the key
 * comes from the text of the address alone (LinkClassifier), so the preview, the apply and the output-time linking recognise the same links.
 */
final class LinkKey {

	/**
	 * The key of a classified address, empty when it is not a page address (a fragment, a mail or phone link, an unsafe or an empty one).
	 *
	 * @param LinkClass $classified The classification of an address.
	 */
	public static function of( LinkClass $classified ): string {
		if ( LinkClass::INTERNAL === $classified->kind ) {
			return 'i:' . rtrim( $classified->path, '/' ) . ( '' === $classified->query ? '' : '?' . $classified->query );
		}

		return LinkClass::EXTERNAL === $classified->kind ? 'e:' . rtrim( $classified->url, '/' ) : '';
	}

	/**
	 * The key of an href as written in a body.
	 *
	 * @param string $href The decoded href.
	 * @param string $page The address of the page it stands on, empty when unknown (the site address is used).
	 * @param string $home The address of the site.
	 */
	public static function from_href( string $href, string $page, string $home ): string {
		return self::of( LinkClassifier::classify( $href, $page, $home ) );
	}
}
