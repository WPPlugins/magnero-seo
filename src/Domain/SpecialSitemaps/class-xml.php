<?php
/**
 * The one serialization of the news sitemap, the video sitemap and the podcast feed.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\SpecialSitemaps;

use MagneroSEO\Domain\Sitemap\XmlWriter;

/**
 * Serializes the three documents and measures them with the same code (Writer measures the strings this class makes), so the bytes that are checked
 * against a limit are the bytes that are written. There is one escaping function for element text (the one of the generic sitemap) and one for
 * attribute values, one markup function per entry kind and one header and footer per document kind. Every document is UTF-8, starts with an XML
 * declaration and is made of one line per entry. Pure: no clock, no WordPress, no state.
 *
 * News sitemap (https://developers.google.com/search/docs/crawling-indexing/sitemaps/news-sitemap): a urlset with the sitemap namespace and the news
 * namespace; each url has a loc and one news:news element with the publication (name and language), the publication date in the W3C form and the
 * title. Nothing else is written.
 *
 * Video sitemap (https://developers.google.com/search/docs/crawling-indexing/sitemaps/video-sitemaps): a urlset with the sitemap namespace and the
 * video namespace; each url has a loc and one video:video element for each video: the thumbnail, the title, the description, the address of the file
 * and/or of the player, and the optional duration, expiration date, publication date and the three flags, only when they are set.
 *
 * Podcast feed (https://www.rssboard.org/rss-specification): RSS 2.0. A channel with the title, the link, the description, the language, the atom
 * self link, the last build date (the publication date of the newest item, never the time of the request) and the explicit flag; an item with the
 * title, the link, the optional description, the GUID (not a permalink), the publication date in RFC 822 form with a four digit year and the zone, the
 * enclosure (address, length, type) and the optional explicit flag. The only tag of the iTunes namespace is the explicit flag: nothing else of that
 * namespace is written and nothing here says that any directory accepts the feed.
 */
final class Xml {

	/**
	 * The namespaces.
	 */
	public const NS_SITEMAP = 'http://www.sitemaps.org/schemas/sitemap/0.9';
	public const NS_NEWS    = 'http://www.google.com/schemas/sitemap-news/0.9';
	public const NS_VIDEO   = 'http://www.google.com/schemas/sitemap-video/1.1';
	public const NS_ATOM    = 'http://www.w3.org/2005/Atom';
	public const NS_ITUNES  = 'http://www.itunes.com/dtds/podcast-1.0.dtd';

	/**
	 * The XML declaration and its line feed.
	 */
	public static function declaration(): string {
		return '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
	}

	/**
	 * Escapes text for an element: "&", "<" and ">", once.
	 *
	 * @param string $value Valid XML text.
	 */
	public static function text( string $value ): string {
		return XmlWriter::escape( $value );
	}

	/**
	 * Escapes text for an attribute value in double quotes: "&", "<", ">" and the double quote, once.
	 *
	 * @param string $value Valid XML text.
	 */
	public static function attribute( string $value ): string {
		return strtr(
			$value,
			array(
				'&' => '&amp;',
				'<' => '&lt;',
				'>' => '&gt;',
				'"' => '&quot;',
			)
		);
	}

	/**
	 * The declaration and the opening tag of the news urlset.
	 */
	public static function news_header(): string {
		return self::declaration() . '<urlset xmlns="' . self::NS_SITEMAP . '" xmlns:news="' . self::NS_NEWS . '">' . "\n";
	}

	/**
	 * The declaration and the opening tag of the video urlset.
	 */
	public static function video_header(): string {
		return self::declaration() . '<urlset xmlns="' . self::NS_SITEMAP . '" xmlns:video="' . self::NS_VIDEO . '">' . "\n";
	}

	/**
	 * The closing tag of a urlset and its line feed.
	 */
	public static function urlset_footer(): string {
		return '</urlset>' . "\n";
	}

	/**
	 * The declaration and the opening tag of a sitemap index.
	 */
	public static function index_header(): string {
		return self::declaration() . '<sitemapindex xmlns="' . self::NS_SITEMAP . '">' . "\n";
	}

	/**
	 * The closing tag of a sitemap index and its line feed.
	 */
	public static function index_footer(): string {
		return '</sitemapindex>' . "\n";
	}

	/**
	 * One sitemap element of a sitemap index and its line feed.
	 *
	 * @param string $loc The address of the file.
	 */
	public static function index_entry( string $loc ): string {
		return '<sitemap><loc>' . self::text( $loc ) . '</loc></sitemap>' . "\n";
	}

	/**
	 * One url element of the news sitemap and its line feed.
	 *
	 * @param NewsItem $item        The article.
	 * @param string   $publication The name of the publication.
	 * @param string   $language    The language of the publication.
	 */
	public static function news_url( NewsItem $item, string $publication, string $language ): string {
		return '<url><loc>' . self::text( $item->loc ) . '</loc><news:news><news:publication><news:name>' . self::text( $publication ) . '</news:name><news:language>' . self::text( $language ) . '</news:language></news:publication>'
			. '<news:publication_date>' . self::w3c( $item->published ) . '</news:publication_date><news:title>' . self::text( $item->title ) . '</news:title></news:news></url>' . "\n";
	}

	/**
	 * One url element of the video sitemap and its line feed.
	 *
	 * @param VideoPage $page The page with its videos.
	 */
	public static function video_url( VideoPage $page ): string {
		$xml = '<url><loc>' . self::text( $page->loc ) . '</loc>';

		foreach ( $page->videos as $video ) {
			$xml .= self::video( $video );
		}

		return $xml . '</url>' . "\n";
	}

	/**
	 * The declaration and the opening of the feed, with the channel up to its last element before the items.
	 *
	 * @param PodcastConfig $channel    The channel.
	 * @param string        $feed_url   The address of the feed itself.
	 * @param int|null      $last_build The moment of the newest item, null for no item (no last build date is written then).
	 */
	public static function rss_header( PodcastConfig $channel, string $feed_url, ?int $last_build ): string {
		$xml  = self::declaration() . '<rss version="2.0" xmlns:atom="' . self::NS_ATOM . '" xmlns:itunes="' . self::NS_ITUNES . '">' . "\n<channel>\n";
		$xml .= '<title>' . self::text( $channel->title ) . '</title>' . "\n";
		$xml .= '<link>' . self::text( $channel->link ) . '</link>' . "\n";
		$xml .= '<description>' . self::text( $channel->description ) . '</description>' . "\n";
		$xml .= '<language>' . self::text( $channel->language ) . '</language>' . "\n";
		$xml .= '<atom:link href="' . self::attribute( $feed_url ) . '" rel="self" type="application/rss+xml"/>' . "\n";

		if ( null !== $last_build ) {
			$xml .= '<lastBuildDate>' . self::rfc822( $last_build ) . '</lastBuildDate>' . "\n";
		}

		return $xml . '<itunes:explicit>' . ( $channel->explicit ? 'true' : 'false' ) . '</itunes:explicit>' . "\n";
	}

	/**
	 * The end of the channel and of the feed.
	 */
	public static function rss_footer(): string {
		return "</channel>\n</rss>\n";
	}

	/**
	 * One item of the feed and its line feed.
	 *
	 * @param EpisodeItem $item The episode.
	 */
	public static function rss_item( EpisodeItem $item ): string {
		$xml = '<item><title>' . self::text( $item->title ) . '</title><link>' . self::text( $item->link ) . '</link>';

		if ( null !== $item->summary && '' !== $item->summary ) {
			$xml .= '<description>' . self::text( $item->summary ) . '</description>';
		}

		$xml .= '<guid isPermaLink="false">' . self::text( $item->guid ) . '</guid><pubDate>' . self::rfc822( $item->published ) . '</pubDate>';
		$xml .= '<enclosure url="' . self::attribute( $item->audio_url ) . '" length="' . $item->length . '" type="' . self::attribute( $item->mime ) . '"/>';

		if ( null !== $item->explicit ) {
			$xml .= '<itunes:explicit>' . ( $item->explicit ? 'true' : 'false' ) . '</itunes:explicit>';
		}

		return $xml . '</item>' . "\n";
	}

	/**
	 * A moment in the W3C form with the zone, for the sitemaps: 2026-10-13T10:00:00+00:00.
	 *
	 * @param int $at Unix seconds UTC.
	 */
	public static function w3c( int $at ): string {
		return gmdate( 'Y-m-d\TH:i:sP', $at );
	}

	/**
	 * A moment in the RFC 822 form with a four digit year and the numeric zone, for the feed: Tue, 13 Oct 2026 10:00:00 +0000. The names of the day and
	 * of the month are the English ones whatever the language of the site.
	 *
	 * @param int $at Unix seconds UTC.
	 */
	public static function rfc822( int $at ): string {
		return gmdate( 'D, d M Y H:i:s', $at ) . ' +0000';
	}

	/**
	 * One video element.
	 *
	 * @param Video $video A complete video.
	 */
	private static function video( Video $video ): string {
		$xml = '<video:video><video:thumbnail_loc>' . self::text( (string) $video->thumbnail_url ) . '</video:thumbnail_loc><video:title>' . self::text( (string) $video->title ) . '</video:title><video:description>' . self::text( (string) $video->description ) . '</video:description>';

		if ( null !== $video->content_url ) {
			$xml .= '<video:content_loc>' . self::text( $video->content_url ) . '</video:content_loc>';
		}

		if ( null !== $video->player_url ) {
			$xml .= '<video:player_loc>' . self::text( $video->player_url ) . '</video:player_loc>';
		}

		if ( null !== $video->duration ) {
			$xml .= '<video:duration>' . $video->duration . '</video:duration>';
		}

		if ( null !== $video->expires ) {
			$xml .= '<video:expiration_date>' . self::text( $video->expires ) . '</video:expiration_date>';
		}

		if ( null !== $video->published ) {
			$xml .= '<video:publication_date>' . self::text( $video->published ) . '</video:publication_date>';
		}

		$flags = array(
			'family_friendly'       => $video->family_friendly,
			'requires_subscription' => $video->requires_subscription,
			'live'                  => $video->live,
		);

		foreach ( $flags as $name => $flag ) {
			if ( null !== $flag ) {
				$xml .= '<video:' . $name . '>' . ( $flag ? 'yes' : 'no' ) . '</video:' . $name . '>';
			}
		}

		return $xml . '</video:video>';
	}
}
