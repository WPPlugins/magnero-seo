<?php
/**
 * The key two links to the same target share.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\Links;

/**
 * The key of an internal link for target lookup: "h:<id>" when the query names a post ("?p=12"), otherwise "p:<lookup path>" (the
 * decoded, lower-case path without outer slashes; see LinkClass::lookup_path()). The fragment and tracking arguments are not part
 * of it, so "/a/#x" and "/a/?utm_source=y" are the same target.
 */
final class TargetKey {

	/**
	 * The key of an internal link.
	 *
	 * @param LinkClass $link An internal link.
	 */
	public static function of( LinkClass $link ): string {
		$hint = $link->post_id_hint();

		return $hint > 0 ? 'h:' . $hint : 'p:' . $link->lookup_path();
	}
}
