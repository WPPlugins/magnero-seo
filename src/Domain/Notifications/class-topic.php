<?php
/**
 * What a notification can be about.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Notifications;

/**
 * The closed set of the topics a recipient can subscribe to. Every topic is a SUMMARY of facts the product already keeps; none of them carries a page address, a path, an IP address, a query or
 * the text of a page.
 *
 *  - SEO_ALERT: the result of the last finished site audit (the counts of the findings by severity). It can alert when a new audit finished with critical findings.
 *  - SITEMAP_ALERT: what the sitemap is doing on this site (who serves it, what robots.txt does about it), from the plain facts of the site and without any request to the network. It can alert when
 *    a warning appears (the site asks search engines to stay away, a physical robots.txt does not carry the sitemap address).
 *  - NOTFOUND: the 404 monitor, stated as it is stored: the number of stored URLs, the largest cumulative counter and when a 404 was last seen. It is a summary only: the table holds cumulative counters
 *    and the last time a path was seen, never the number of requests of a day, so it can never alert and it never says "today".
 */
final class Topic {

	public const SEO_ALERT     = 'seo_alert';
	public const SITEMAP_ALERT = 'sitemap_alert';
	public const NOTFOUND      = 'notfound_summary';

	/**
	 * The topics, in the order they are written in a message and in a stored document.
	 *
	 * @return list<string>
	 */
	public static function all(): array {
		return array( self::SEO_ALERT, self::SITEMAP_ALERT, self::NOTFOUND );
	}

	/**
	 * Whether a value is a topic.
	 *
	 * @param mixed $value The value.
	 */
	public static function is_known( mixed $value ): bool {
		return is_string( $value ) && in_array( $value, self::all(), true );
	}

	/**
	 * Whether a topic can raise an alert by itself (an event). The 404 summary cannot: its numbers are cumulative.
	 *
	 * @param string $topic The topic.
	 */
	public static function supports_event( string $topic ): bool {
		return self::SEO_ALERT === $topic || self::SITEMAP_ALERT === $topic;
	}

	/**
	 * A list of topics in its one canonical form: known topics only, each once, in the fixed order. Null when the value is not a list of one to three known topics.
	 *
	 * @param mixed $value The value as it was sent.
	 * @return list<string>|null
	 */
	public static function normalize( mixed $value ): ?array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) || array() === $value || count( $value ) > count( self::all() ) ) {
			return null;
		}

		foreach ( $value as $topic ) {
			if ( ! self::is_known( $topic ) ) {
				return null;
			}
		}

		return array_values( array_intersect( self::all(), $value ) );
	}
}
