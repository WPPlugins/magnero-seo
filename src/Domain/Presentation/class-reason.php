<?php
/**
 * Why a projection was refused, in fixed words.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Presentation;

/**
 * The closed list of the reasons a page cannot be projected, and what each of them is called outside. Inside (the diagnostics of an authorized tool) the reason is
 * exact; outside (the public route) every reason that could tell a visitor something about a page they may not see collapses into ONE answer, NOT_FOUND, with one status
 * and one text, so that a draft, a private post, a password protected post, a trashed post, a type the product does not describe, an address of another site, a closed
 * site and an address that does not exist cannot be told apart. Only an input that is wrong whatever the site holds (INVALID_URL) and a state of the service itself
 * (PROVIDER_ACTIVE, UNAVAILABLE) keep their own word. A reason is a word, never a message: it holds nothing of the input.
 */
final class Reason {

	/**
	 * The address is not one bounded, strict http(s) address (control characters, userinfo, a backslash, an ambiguous number, too long, a query the route does not take).
	 */
	public const INVALID_URL = 'invalid_url';

	/**
	 * The address names another site: another scheme, host, port or a path outside the home address.
	 */
	public const FOREIGN_ORIGIN = 'foreign_origin';

	/**
	 * The address is an admin, REST, login, feed, embed or other internal path.
	 */
	public const INTERNAL_PATH = 'internal_path';

	/**
	 * The address asks for a preview (the public route has no preview switch).
	 */
	public const PREVIEW_URL = 'preview_url';

	/**
	 * The address carries a query argument the route does not take.
	 */
	public const UNSUPPORTED_QUERY = 'unsupported_query';

	/**
	 * The address is a kind of page the projection does not describe (search, feed, attachment, comments page, a date archive page, several terms at once).
	 */
	public const UNSUPPORTED_CONTEXT = 'unsupported_context';

	/**
	 * The post type or taxonomy is not one the product describes.
	 */
	public const UNSUPPORTED_TYPE = 'unsupported_type';

	/**
	 * The address names nothing that exists (or nothing that resolves to exactly that address).
	 */
	public const NOT_FOUND = 'not_found';

	/**
	 * The object exists and is not public: a draft, pending, scheduled, private or trashed post or a password protected one.
	 */
	public const NOT_PUBLIC = 'not_public';

	/**
	 * The page number is beyond the last page.
	 */
	public const OUT_OF_RANGE = 'out_of_range';

	/**
	 * The site asks not to be indexed: a closed site gives nothing.
	 */
	public const SITE_PRIVATE = 'site_private';

	/**
	 * Another full SEO plugin owns the head of the site, so this product does not describe it as its own output.
	 */
	public const PROVIDER_ACTIVE = 'provider_active';

	/**
	 * The feature is switched off.
	 */
	public const DISABLED = 'disabled';

	/**
	 * An output or an input is over its bound.
	 */
	public const OVER_BUDGET = 'over_budget';

	/**
	 * Anything else that stopped the answer (a failure of a read or of a service).
	 */
	public const UNAVAILABLE = 'unavailable';

	/**
	 * The words of the public answer.
	 */
	public const PUBLIC_INVALID = 'invalid_url';

	public const PUBLIC_NOT_FOUND = 'not_found';

	public const PUBLIC_PROVIDER = 'provider_active';

	public const PUBLIC_UNAVAILABLE = 'unavailable';

	/**
	 * Every reason.
	 */
	public const ALL = array(
		self::INVALID_URL,
		self::FOREIGN_ORIGIN,
		self::INTERNAL_PATH,
		self::PREVIEW_URL,
		self::UNSUPPORTED_QUERY,
		self::UNSUPPORTED_CONTEXT,
		self::UNSUPPORTED_TYPE,
		self::NOT_FOUND,
		self::NOT_PUBLIC,
		self::OUT_OF_RANGE,
		self::SITE_PRIVATE,
		self::PROVIDER_ACTIVE,
		self::DISABLED,
		self::OVER_BUDGET,
		self::UNAVAILABLE,
	);

	/**
	 * The word the public route answers with for a reason. Anything that is not exactly one of the fixed reasons is unavailable.
	 *
	 * @param string $reason One of the reason constants.
	 * @return string One of the PUBLIC_ constants.
	 */
	public static function public_word( string $reason ): string {
		return match ( $reason ) {
			self::INVALID_URL, self::PREVIEW_URL, self::UNSUPPORTED_QUERY => self::PUBLIC_INVALID,
			self::FOREIGN_ORIGIN, self::INTERNAL_PATH, self::UNSUPPORTED_CONTEXT, self::UNSUPPORTED_TYPE, self::NOT_FOUND, self::NOT_PUBLIC, self::OUT_OF_RANGE, self::SITE_PRIVATE => self::PUBLIC_NOT_FOUND,
			self::PROVIDER_ACTIVE => self::PUBLIC_PROVIDER,
			default => self::PUBLIC_UNAVAILABLE,
		};
	}

	/**
	 * The HTTP status of the public answer for a reason.
	 *
	 * @param string $reason One of the reason constants.
	 */
	public static function public_status( string $reason ): int {
		return match ( self::public_word( $reason ) ) {
			self::PUBLIC_INVALID => 400,
			self::PUBLIC_NOT_FOUND => 404,
			default => 503,
		};
	}
}
