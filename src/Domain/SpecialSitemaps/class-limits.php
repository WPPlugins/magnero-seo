<?php
/**
 * The fixed bounds of the news, video and podcast outputs.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\SpecialSitemaps;

/**
 * Every bound of the special sitemap family in one place, as constants. Nothing in the family cuts a value to fit: a value that is over a bound is
 * refused with a fixed code, so the numbers below are the whole capacity contract.
 *
 *  - Stored data: one configuration document of at most CONFIG_BYTES bytes of canonical JSON (one option), and one document of at most
 *    POST_DOCUMENT_BYTES bytes per post (one row of post meta). A document over its bound is refused, never cut.
 *  - News: NEWS_ENTRIES entries per file (the 1,001st goes to the next file), at most NEWS_MAX_FILES files, a rolling window of NEWS_WINDOW_SECONDS
 *    seconds, and at most NEWS_SCAN_ROWS rows looked at for one request.
 *  - Video: at most VIDEOS_PER_POST videos per page, VIDEO_POSTS_PER_FILE pages that carry videos per file and VIDEO_MAX_FILES files.
 *  - Podcast: at most EPISODES episodes in the feed, EPISODE_SCAN_ROWS rows looked at for one request and RSS_BYTES bytes of XML.
 *  - Every sitemap file stays inside the protocol maxima (FILE_ENTRIES entries, FILE_BYTES bytes of UTF-8 XML, the whole document counted).
 *  - Reading: rows of posts and stored documents are read in batches of at most BATCH_ROWS rows within ROW_BUDGET and META_BUDGET bytes.
 */
final class Limits {

	/**
	 * The version of the stored documents that this build reads and writes.
	 */
	public const DOCUMENT_VERSION = 1;

	/**
	 * Most bytes of the canonical JSON of the configuration document.
	 */
	public const CONFIG_BYTES = 262144;

	/**
	 * Most bytes of the canonical JSON of the document of one post.
	 */
	public const POST_DOCUMENT_BYTES = 65536;

	/**
	 * Most post types a family may name.
	 */
	public const POST_TYPES = 20;

	/**
	 * Most news entries of one file (the Google news sitemap limit).
	 */
	public const NEWS_ENTRIES = 1000;

	/**
	 * The rolling window of the news sitemap in seconds: two days. An article is in the file while it is younger than this.
	 */
	public const NEWS_WINDOW_SECONDS = 172800;

	/**
	 * Most news files; the walk over the window stops there and the output says it was cut.
	 */
	public const NEWS_MAX_FILES = 10;

	/**
	 * Most rows of the window one request looks at; a request that would need more fails (scan_limit), it never answers with a part of the window.
	 */
	public const NEWS_SCAN_ROWS = 5000;

	/**
	 * Longest publication name and longest news title, in characters.
	 */
	public const NEWS_NAME_CHARS  = 100;
	public const NEWS_TITLE_CHARS = 400;

	/**
	 * Most videos of one page.
	 */
	public const VIDEOS_PER_POST = 16;

	/**
	 * Most characters of a video title and of a video description (2,048, the Google video sitemap limit).
	 */
	public const VIDEO_TITLE_CHARS       = 100;
	public const VIDEO_DESCRIPTION_CHARS = 2048;

	/**
	 * The range of the duration of a video in seconds.
	 */
	public const VIDEO_DURATION_MIN = 1;
	public const VIDEO_DURATION_MAX = 28800;

	/**
	 * Most pages (posts that carry videos) one video file covers, and most video files.
	 */
	public const VIDEO_POSTS_PER_FILE = 500;
	public const VIDEO_MAX_FILES      = 100;

	/**
	 * Most episodes of the feed (a product retention, stated as one), and most posts one request looks at to find them. The scan goes through the posts that
	 * have episode fields in the order of their IDs and keeps the 500 newest by the publication date of the episode itself; when the scan limit ends it
	 * before every post was looked at, the request fails (scan_limit) instead of answering with a feed that only looks complete.
	 */
	public const EPISODES          = 500;
	public const EPISODE_SCAN_ROWS = 5000;

	/**
	 * Most bytes of the podcast feed (RSS).
	 */
	public const RSS_BYTES = 4194304;

	/**
	 * The protocol maxima of one sitemap file: entries and uncompressed UTF-8 bytes.
	 */
	public const FILE_ENTRIES = 50000;
	public const FILE_BYTES   = 52428800;

	/**
	 * Longest address (the sitemap gate writes only locations shorter than 2,048 characters).
	 */
	public const URL_CHARS = 2047;

	/**
	 * Longest channel and episode title, channel and episode description (Apple's text limits), and the longest language tag.
	 */
	public const PODCAST_TITLE_CHARS       = 255;
	public const PODCAST_DESCRIPTION_CHARS = 4000;
	public const LANGUAGE_CHARS            = 16;

	/**
	 * Longest GUID of an episode.
	 */
	public const GUID_CHARS = 255;

	/**
	 * The largest enclosure length in bytes the product accepts (a whole number a JSON client can hold).
	 */
	public const ENCLOSURE_BYTES_MAX = 9007199254740991;

	/**
	 * Rows of posts one batch reads (the most the shared bounded reader takes), and the budgets of one batch in bytes.
	 */
	public const BATCH_ROWS  = 500;
	public const ROW_BUDGET  = 8388608;
	public const META_BUDGET = 2097152;

	/**
	 * Memory a spool keeps before it moves to a temporary file.
	 */
	public const SPOOL_MEMORY = 2097152;

	/**
	 * Most diagnostics a report keeps as samples.
	 */
	public const DIAGNOSTIC_SAMPLES = 50;

	/**
	 * The limits as plain data, for a status answer.
	 *
	 * @return array<string, int>
	 */
	public static function to_array(): array {
		return array(
			'config_bytes'          => self::CONFIG_BYTES,
			'post_document_bytes'   => self::POST_DOCUMENT_BYTES,
			'news_entries_per_file' => self::NEWS_ENTRIES,
			'news_window_seconds'   => self::NEWS_WINDOW_SECONDS,
			'news_max_files'        => self::NEWS_MAX_FILES,
			'news_scan_rows'        => self::NEWS_SCAN_ROWS,
			'videos_per_post'       => self::VIDEOS_PER_POST,
			'video_posts_per_file'  => self::VIDEO_POSTS_PER_FILE,
			'video_max_files'       => self::VIDEO_MAX_FILES,
			'episodes'              => self::EPISODES,
			'episode_scan_rows'     => self::EPISODE_SCAN_ROWS,
			'rss_bytes'             => self::RSS_BYTES,
			'file_entries'          => self::FILE_ENTRIES,
			'file_bytes'            => self::FILE_BYTES,
			'batch_rows'            => self::BATCH_ROWS,
			'row_budget_bytes'      => self::ROW_BUDGET,
			'meta_budget_bytes'     => self::META_BUDGET,
		);
	}
}
