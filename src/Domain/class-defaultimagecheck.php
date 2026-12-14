<?php
/**
 * The check "the site has no default sharing image".
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain;

/**
 * A page whose own image cannot be used (no featured image, no image of its own, none in the content) falls back to the default sharing image of the site; with no default it has no og:image at all.
 * The check is true while the social module is on (with it off no sharing tag is printed, and the module's own notice says so) and the default image setting is empty. It reads the settings value
 * and nothing else: it does not fetch the image or judge its size.
 */
final class DefaultImageCheck {

	/**
	 * Whether the warning applies to these settings.
	 *
	 * @param Settings $settings The site settings.
	 */
	public static function applies( Settings $settings ): bool {
		return $settings->social_enabled() && '' === trim( $settings->default_social_image() );
	}
}
