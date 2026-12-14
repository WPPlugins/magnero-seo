<?php
/**
 * Every bound of the visitor measurement.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Tracking;

/**
 * The closed bounds of the family, in one place, as constants: how large the stored document may be, how long an identifier is, how large the bootstrap that is printed on a page may be and how long the script of the
 * browser waits. Nothing here grows with the size of the site, the number of pages or the number of visitors: the family keeps one small document and prints one small, identical bootstrap.
 */
final class Limits {

	/**
	 * The most bytes of the stored document.
	 */
	public const SETTINGS_BYTES = 8192;

	/**
	 * The most bytes of the bootstrap that a page carries (the same text for every visitor).
	 */
	public const BOOTSTRAP_BYTES = 4096;

	/**
	 * The longest GA4 measurement identifier, the longest Clarity project identifier and the longest Matomo origin, in characters.
	 */
	public const GA4_ID_CHARS  = 20;
	public const CLARITY_CHARS = 16;
	public const ORIGIN_CHARS  = 253;

	/**
	 * The longest AdSense publisher identifier ("ca-pub-" and sixteen digits) and the longest Google Ads tag identifier ("AW-" and up to twelve digits), in characters.
	 */
	public const ADSENSE_CHARS = 23;
	public const GADS_ID_CHARS = 15;

	/**
	 * The largest Matomo site number.
	 */
	public const MATOMO_SITE_MAX = 999999999;

	/**
	 * The longest name of a service of the consent source (the name a consent management plugin registers a provider under), in characters.
	 */
	public const SERVICE_CHARS = 64;

	/**
	 * What the browser script does: milliseconds between two reads of the consent source while a provider is loading or running, and milliseconds a provider script may take to load before the attempt is
	 * given up (it is never tried again on the same page view).
	 */
	public const POLL_MS = 2000;
	public const LOAD_MS = 10000;
}
