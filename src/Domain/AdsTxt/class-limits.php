<?php
/**
 * Every bound of the ads.txt file.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\AdsTxt;

/**
 * The closed bounds of the family, in one place: how much text an administrator may add to the file, how long a line is, how large the stored document may be and how long a browser or a crawler may keep the answer.
 * Nothing here grows with the size of the site: the file is one small text that is the same for everybody.
 */
final class Limits {

	/**
	 * The most bytes of the lines an administrator adds (after they were cleaned up). A big publisher's file with a few hundred lines fits; a text that is larger is refused, never cut.
	 */
	public const EXTRA_BYTES = 16384;

	/**
	 * The most lines (comments and blank lines count) an administrator may add.
	 */
	public const EXTRA_LINES = 300;

	/**
	 * The most bytes of one line.
	 */
	public const LINE_BYTES = 512;

	/**
	 * The most bytes of the stored document: the lines plus the few fixed fields and the escaped line breaks. The row is autoloaded, so it stays small.
	 */
	public const SETTINGS_BYTES = 24576;

	/**
	 * The seconds an answer may be kept by a cache (an hour: a changed file shows within the hour, and a crawler asks rarely).
	 */
	public const CACHE_SECONDS = 3600;

	/**
	 * The longest host name, the longest account identifier and the longest certification authority identifier of a record, in bytes.
	 */
	public const DOMAIN_BYTES        = 253;
	public const ACCOUNT_BYTES       = 128;
	public const CERTIFICATION_BYTES = 64;

	/**
	 * The longest value of the CONTACT variable, in bytes.
	 */
	public const CONTACT_BYTES = 256;
}
