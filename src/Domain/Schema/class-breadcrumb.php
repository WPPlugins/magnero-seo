<?php
/**
 * The breadcrumb trail of one page as schema list items.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Schema;

use MagneroSEO\Domain\Text;
use MagneroSEO\Domain\Url;

/**
 * Turns the explicit facts of a trail (the name and address of the site, the ancestors the caller found, the name and
 * address of the page) into the list of ListItem values of a BreadcrumbList. The ancestors come from the caller, who read
 * them from the real hierarchy of the content: nothing is looked up, guessed or invented here.
 *
 * What it is: a pure, stateless function. It reads no setting, request, clock or global, adds no hook, calls no method of
 * anything it receives (a value is only looked at with type checks, so an object is never converted) and keeps nothing
 * between calls. A name is the plain text of Text::from_html(); an address is accepted by Url::sanitize() and must be on the
 * origin of the home address (the same scheme, host and port, the host compared in lower case): another site is never put in
 * a trail.
 *
 * The trail: the site first, then the ancestors from the outermost to the nearest, then the page itself, positions 1 to n with
 * an address on each item (the last one is the address of the page). An ancestor that has no usable name or address, that is on
 * another origin, or whose address is the one of the site, of the page or of an ancestor before it, is left out and the rest
 * stays; the order is never changed. A trail needs the site name and address and the page name and address: when any of those
 * is not usable, when the page is the home page itself or on another origin, or more than MAX_ITEMS would be needed, there is
 * no trail (null), and nothing is cut to make a long one fit. The one exception is the own address of the page: when the address given for the page is on another origin
 * (a canonical of another site) and the caller also gives the own address of the page on this site, that one is the last item, so the trail keeps describing the page
 * inside this site and writes only this site's addresses.
 *
 * What it is not: it does not decide that the page may have a trail (the context gate belongs to the graph builder), that the
 * trail is the one the theme shows its visitors, or that a search engine uses it. It promises no rich result.
 */
final class Breadcrumb {

	/**
	 * The most items a trail may have, the site and the page included. It is the same limit the graph validator applies.
	 */
	public const MAX_ITEMS = GraphValidator::MAX_TRAIL_ITEMS;

	/**
	 * The least items a trail needs: the site and the page.
	 */
	public const MIN_ITEMS = 2;

	/**
	 * The list items of the trail of a page, or null when there is none.
	 *
	 * @param string                  $site_name The plain name of the site (the first item).
	 * @param string                  $site_url  The home address of the site, an absolute http(s) address.
	 * @param array<array-key, mixed> $ancestors The ancestors of the page, outermost first: each an array with the string keys "name" and "url". Anything else is left out.
	 * @param string                  $page_name The plain name of the page (the last item).
	 * @param string                  $page_url  The address of the page, on the origin of the site address.
	 * @param string|null             $own_url   The own address of the page on this site, used for the last item when $page_url is on another origin (the owner of the page chose a canonical of another site: the trail still says where the page sits in THIS site). Null for none.
	 * @return array<int, array{'@type': string, position: int, name: string, item: string}>|null The items in order, or null.
	 */
	public static function items( string $site_name, string $site_url, array $ancestors, string $page_name, string $page_url, ?string $own_url = null ): ?array {
		$home = self::crumb( $site_name, $site_url );
		$page = self::crumb( $page_name, $page_url );

		if ( null === $home || null === $page ) {
			return null;
		}

		$origin = self::origin( $home['item'] );

		if ( self::origin( $page['item'] ) !== $origin && null !== $own_url ) {
			$own  = self::crumb( $page_name, $own_url );
			$page = null !== $own && self::origin( $own['item'] ) === $origin ? $own : $page;
		}

		// The home page has no trail, and a page on another site is no page of this one.
		if ( $page['item'] === $home['item'] || self::origin( $page['item'] ) !== $origin ) {
			return null;
		}

		$crumbs = array( $home );
		$seen   = array(
			$home['item'] => true,
			$page['item'] => true,
		);

		foreach ( $ancestors as $ancestor ) {
			$crumb = is_array( $ancestor ) ? self::crumb( $ancestor['name'] ?? null, $ancestor['url'] ?? null ) : null;

			if ( null === $crumb || isset( $seen[ $crumb['item'] ] ) || self::origin( $crumb['item'] ) !== $origin ) {
				continue;
			}

			$seen[ $crumb['item'] ] = true;

			$crumbs[] = $crumb;
		}

		$crumbs[] = $page;

		if ( count( $crumbs ) < self::MIN_ITEMS || count( $crumbs ) > self::MAX_ITEMS ) {
			return null;
		}

		$items = array();

		foreach ( $crumbs as $index => $crumb ) {
			$items[] = array(
				'@type'    => 'ListItem',
				'position' => $index + 1,
				'name'     => $crumb['name'],
				'item'     => $crumb['item'],
			);
		}

		return $items;
	}

	/**
	 * One name and address as a crumb, or null when either is not usable.
	 *
	 * @param mixed $name The candidate name, any type.
	 * @param mixed $url  The candidate address, any type.
	 * @return array{name: string, item: string}|null
	 */
	private static function crumb( mixed $name, mixed $url ): ?array {
		if ( ! is_string( $name ) || ! mb_check_encoding( $name, 'UTF-8' ) ) {
			return null;
		}

		$text    = Text::from_html( $name );
		$address = Url::sanitize( $url );

		return '' === $text || null === $address ? null : array(
			'name' => $text,
			'item' => $address,
		);
	}

	/**
	 * The origin of an accepted address: the scheme, the host and the port, with the scheme and the host in lower case.
	 *
	 * @param string $url An address that Url::sanitize() accepted.
	 */
	private static function origin( string $url ): string {
		$end = strpos( $url, '/', 8 );
		$end = false === $end ? strlen( $url ) : $end;
		$raw = substr( $url, 0, $end );
		$cut = strpos( $raw, '?' );
		$raw = false === $cut ? $raw : substr( $raw, 0, $cut );
		$cut = strpos( $raw, '#' );

		return strtolower( false === $cut ? $raw : substr( $raw, 0, $cut ) );
	}
}
