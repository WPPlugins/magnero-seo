<?php
/**
 * The owner of the Google site verification code that "add this site to Search Console" writes through.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Connections\Broker;

/**
 * The seam to the one place that stores the Google verification code of the site (the verification codes of the technical module, shown by the Manual setup card and printed on the home page by its own output). The
 * service of the broker has no storage and no meta tag of its own: it reads the saved code and, only when there is none, saves the token through this owner.
 */
interface SiteCodeOwner {

	/**
	 * The Google verification code that is saved: the empty text for none, null when the settings cannot be read or used (nothing is then written).
	 */
	public function current(): ?string;

	/**
	 * Saves the Google verification code, switching on what is needed for the home page to print its tag. One word: "ok" (saved and the tag is printed), "unchanged" (already so), "forbidden", "stale" (the settings
	 * changed meanwhile: try again), "blocked" (the settings cannot be used), "invalid" or "failed".
	 *
	 * @param string $code The token (the value of the content attribute).
	 */
	public function save( string $code ): string;
}
