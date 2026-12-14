<?php
/**
 * Head tag list built from a resolution.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain;

/**
 * Turns a Resolution into head tags as plain data, in two independent lists: the metadata tags (description,
 * canonical) and the social tags (Open Graph, Twitter). Rendering (and the escaping that goes with it) belongs to the
 * WordPress adapter; keeping the tag lists here makes "one description, one canonical, unique Open Graph/Twitter
 * properties" testable without WordPress.
 */
final class TagBuilder {

	/**
	 * The Open Graph properties in print order. The three structured properties of the image ("image:type",
	 * "image:width", "image:height") follow it and are only ever there together with a verified image.
	 */
	private const OG_ORDER = array( 'locale', 'type', 'title', 'description', 'url', 'site_name', 'image', 'image:type', 'image:width', 'image:height' );

	private const TWITTER_ORDER = array( 'card', 'title', 'description', 'image' );

	private const URL_KEYS = array( 'url', 'image' );

	/**
	 * Builds the ordered head tag list for a resolution: the metadata tags and then the social tags, which is the
	 * output of both modules together.
	 *
	 * @param Resolution $resolution The resolved values of the request.
	 * @param bool       $noindex    The final robots decision after WordPress and other code had their say; a noindex page never gets a canonical link.
	 * @return array<int, array{tag: string, attrs: array<string, string>, url: string|null}> "url" names the attribute whose value is a URL (escaped as one), or null.
	 */
	public static function build( Resolution $resolution, bool $noindex ): array {
		return array_merge( self::metadata( $resolution, $noindex ), self::social( $resolution ) );
	}

	/**
	 * The metadata module's tags: the meta description and the canonical link (title and robots are not tags of
	 * this list; they go through the document title and wp_robots).
	 *
	 * @param Resolution $resolution The resolved values of the request.
	 * @param bool       $noindex    The final robots decision after WordPress and other code had their say; a noindex page never gets a canonical link.
	 * @return array<int, array{tag: string, attrs: array<string, string>, url: string|null}> "url" names the attribute whose value is a URL (escaped as one), or null.
	 */
	public static function metadata( Resolution $resolution, bool $noindex ): array {
		$tags = array();

		if ( '' !== $resolution->description ) {
			$tags[] = self::tag(
				'meta',
				array(
					'name'    => 'description',
					'content' => $resolution->description,
				)
			);
		}

		$canonical = $noindex ? null : $resolution->url;

		if ( null !== $canonical && '' !== $canonical ) {
			$tags[] = self::tag(
				'link',
				array(
					'rel'  => 'canonical',
					'href' => $canonical,
				),
				'href'
			);
		}

		return $tags;
	}

	/**
	 * The social module's tags: Open Graph and then Twitter. Nothing here depends on robots or the canonical link.
	 *
	 * @param Resolution $resolution The resolved values of the request.
	 * @return array<int, array{tag: string, attrs: array<string, string>, url: string|null}> "url" names the attribute whose value is a URL (escaped as one), or null.
	 */
	public static function social( Resolution $resolution ): array {
		$tags = array();

		$has_image = '' !== ( $resolution->og['image'] ?? '' );

		foreach ( self::OG_ORDER as $key ) {
			$value = $resolution->og[ $key ] ?? '';

			// The structured image properties describe the image tag; without that tag they print nothing.
			if ( '' !== $value && ( $has_image || ! str_starts_with( $key, 'image:' ) ) ) {
				$tags[] = self::tag(
					'meta',
					array(
						'property' => 'og:' . $key,
						'content'  => $value,
					),
					in_array( $key, self::URL_KEYS, true ) ? 'content' : null
				);
			}
		}

		foreach ( self::TWITTER_ORDER as $key ) {
			$value = $resolution->twitter[ $key ] ?? '';

			if ( '' !== $value ) {
				$tags[] = self::tag(
					'meta',
					array(
						'name'    => 'twitter:' . $key,
						'content' => $value,
					),
					'image' === $key ? 'content' : null
				);
			}
		}

		return $tags;
	}

	/**
	 * Builds one tag entry.
	 *
	 * @param string                $tag           Tag name, meta or link.
	 * @param array<string, string> $attrs         Attribute name to value map.
	 * @param string|null           $url_attribute Name of the attribute whose value is a URL, if any.
	 * @return array{tag: string, attrs: array<string, string>, url: string|null}
	 */
	private static function tag( string $tag, array $attrs, ?string $url_attribute = null ): array {
		return array(
			'tag'   => $tag,
			'attrs' => $attrs,
			'url'   => $url_attribute,
		);
	}
}
