<?php
/**
 * What is known locally about the target of an internal link.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Analysis\Links;

/**
 * The local state of an internal link target (LNK-08), known without any network request: published and public, published but
 * asked not to be indexed, not public (draft, private, scheduled, pending), in the trash, password protected, redirected by an
 * own rule, a file, or not known at all (no post matches: an archive, a file, or a page that no longer exists; the link may be
 * broken, but that cannot be told without a request).
 */
final class TargetInfo {

	public const LIVE        = 'p';
	public const NOINDEX     = 'n';
	public const UNPUBLISHED = 'd';
	public const TRASHED     = 't';
	public const LOCKED      = 'x';
	public const REDIRECTED  = 'r';
	public const FILE        = 'f';
	public const UNRESOLVED  = 'u';

	/**
	 * Every state code.
	 */
	public const STATES = array( self::LIVE, self::NOINDEX, self::UNPUBLISHED, self::TRASHED, self::LOCKED, self::REDIRECTED, self::FILE, self::UNRESOLVED );

	/**
	 * Creates the info.
	 *
	 * @param int    $id    Post id of the target, 0 when none is known.
	 * @param string $state One of STATES.
	 */
	public function __construct( public readonly int $id, public readonly string $state ) {
	}

	/**
	 * Whether the state is one the content owner should look at: anything but a public page or a file.
	 *
	 * @param string $state A state code.
	 */
	public static function needs_attention( string $state ): bool {
		return ! in_array( $state, array( self::LIVE, self::FILE ), true );
	}
}
