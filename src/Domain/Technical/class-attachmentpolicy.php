<?php
/**
 * What happens to the page of a media attachment.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Technical;

/**
 * The choice about the page that WordPress can show for a media file (the "attachment page") and what it leads to. Three policies, off by default:
 *
 *  - OFF: nothing is done, WordPress and the other settings decide as they always did;
 *  - REDIRECT: the page is sent (301) to the page the file belongs to, its parent, when that parent can be read by anybody: published, without a password, of a publicly
 *    viewable type, on a site that is public, and the address of the parent is on this very site. The destination is decided by the caller from the shared indexing policy and
 *    given here as an address, or as null when there is none;
 *  - NOINDEX: the page stays and is asked not to be indexed (its canonical link goes with it, as with every noindex page).
 *
 * When the redirect has no destination (no parent, a parent that is not public, a destination that would be the page itself, a loop, the address of the file) the
 * fallback decides, explicitly: FALLBACK_NOINDEX keeps the page and makes it noindex (the safe default), FALLBACK_NOT_FOUND answers 404. A redirect to a draft, a private
 * post or a password protected post never happens, and a redirect to another site never happens. Pure.
 */
final class AttachmentPolicy {

	public const OFF      = 'off';
	public const REDIRECT = 'redirect_parent';
	public const NOINDEX  = 'noindex';
	public const POLICIES = array( self::OFF, self::REDIRECT, self::NOINDEX );

	public const FALLBACK_NOINDEX   = 'noindex';
	public const FALLBACK_NOT_FOUND = 'not_found';
	public const FALLBACKS          = array( self::FALLBACK_NOINDEX, self::FALLBACK_NOT_FOUND );

	public const ACTION_NONE      = 'none';
	public const ACTION_REDIRECT  = 'redirect';
	public const ACTION_NOINDEX   = 'noindex';
	public const ACTION_NOT_FOUND = 'not_found';

	/**
	 * What to do with the page of an attachment.
	 *
	 * @param string      $policy      One of POLICIES.
	 * @param string      $fallback    One of FALLBACKS: what to do when the redirect has no destination.
	 * @param string|null $destination The address of the parent page the redirect would go to, null when there is none that may be used.
	 * @param string      $page_url    The address of the page that is being asked.
	 * @param string      $file_url    The address of the media file itself (never a destination).
	 * @return array{action: string, url: string|null} The action (one of the ACTION constants) and, for a redirect, its address.
	 */
	public static function decide( string $policy, string $fallback, ?string $destination, string $page_url, string $file_url ): array {
		if ( self::NOINDEX === $policy ) {
			return self::answer( self::ACTION_NOINDEX );
		}

		if ( self::REDIRECT !== $policy ) {
			return self::answer( self::ACTION_NONE );
		}

		if ( null === $destination || '' === $destination || self::same( $destination, $page_url ) || self::same( $destination, $file_url ) ) {
			return self::answer( self::FALLBACK_NOT_FOUND === $fallback ? self::ACTION_NOT_FOUND : self::ACTION_NOINDEX );
		}

		return self::answer( self::ACTION_REDIRECT, $destination );
	}

	/**
	 * Whether two addresses are the same page: equal, or equal but for the slash at the end.
	 *
	 * @param string $left  An address.
	 * @param string $right An address.
	 */
	private static function same( string $left, string $right ): bool {
		return '' !== $right && rtrim( $left, '/' ) === rtrim( $right, '/' );
	}

	/**
	 * The answer.
	 *
	 * @param string      $action One of the ACTION constants.
	 * @param string|null $url    The address of a redirect.
	 * @return array{action: string, url: string|null}
	 */
	private static function answer( string $action, ?string $url = null ): array {
		return array(
			'action' => $action,
			'url'    => $url,
		);
	}
}
