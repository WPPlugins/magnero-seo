<?php
/**
 * A versioned document of the link checker that is stored as canonical JSON.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Crawler;

/**
 * The shape every stored document of the link checker has (the configuration, the queue, the results, the robots library and the host rates): an
 * immutable value of one version that reads only the exact canonical form it writes. A stored value is one of four things for this build: absent
 * (the defaults are used), current, newer (written by a later version) or invalid (damaged). A newer or an invalid value is never replaced: the
 * store answers "blocked" and leaves it as it is.
 */
interface Document {

	/**
	 * Nothing is stored.
	 */
	public const ABSENT = 'absent';

	/**
	 * A document of this version that reads back exactly is stored.
	 */
	public const CURRENT = 'current';

	/**
	 * The stored value carries a version newer than this build knows.
	 */
	public const NEWER = 'newer';

	/**
	 * The stored value is not a document this build can read.
	 */
	public const INVALID = 'invalid';

	/**
	 * The document a site has before anything is stored. An implementation is a final class that answers with its own type (self); one that is not final may answer with static.
	 */
	public static function defaults(): self;

	/**
	 * What a stored value is for this version.
	 *
	 * @param mixed $stored The stored value, null when nothing is stored.
	 * @return string One of ABSENT, CURRENT, NEWER, INVALID.
	 */
	public static function inspect( mixed $stored ): string;

	/**
	 * Reads a stored document of this version that is exactly the canonical one.
	 *
	 * @param mixed $stored The stored value, any type.
	 */
	public static function from_stored( mixed $stored ): ?self;

	/**
	 * The stored form.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array;
}
