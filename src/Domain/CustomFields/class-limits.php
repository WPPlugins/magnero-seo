<?php
/**
 * Fixed limits of the custom field mapping.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\CustomFields;

/**
 * The limits of the ACF field mapping, in one place. Nothing here is configurable.
 */
final class Limits {

	public const MAX_MAPPINGS   = 32;
	public const MAX_ALIAS      = 32;
	public const MAX_KEY        = 128;
	public const MAX_POST_TYPES = 20;
	public const MAX_RAW_BYTES  = 65536;
	public const MAX_CHARS      = 2048;
	public const MAX_RELATION   = 32;
	public const MAX_GROUPS     = 64;
	public const MAX_FIELDS     = 512;
}
