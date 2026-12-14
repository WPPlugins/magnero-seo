<?php
/**
 * The tools of the news sitemap, the video sitemap and the podcast feed.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\MCP;

use MagneroSEO\Domain\Access\Permission;
use MagneroSEO\Domain\SpecialSitemaps\Config;
use MagneroSEO\Domain\SpecialSitemaps\Fields;
use MagneroSEO\Domain\SpecialSitemaps\Limits;
use MagneroSEO\Domain\SpecialSitemaps\NewsConfig;
use MagneroSEO\Domain\SpecialSitemaps\PostDocument;

/**
 * Definitions only (see Tool). Eight fixed, typed tools over the one management service of the news sitemap, the video sitemap and the podcast feed; a handler
 * binds them by name (SpecialSitemapsHandler). Nothing in them takes an address to fetch, a path, an option name, a meta key, a query, JSON-LD or a hook as free
 * input: every field is one of the fields of the configuration or of the document of a post, each with its bound, and the answers hold fixed words and numbers,
 * never a secret, a stored option or the text a person typed in a refusal.
 *
 *  - The configuration (the permission SETTINGS, which only an administrator holds today): special-sitemaps-status (the state and the revision of the
 *    configuration, each family with its settings and the addresses of its files while it is on, whether the site is public and whether this product owns the
 *    front end, the limits the code enforces), special-sitemaps-config-get (the settings alone), special-sitemaps-config-patch (a change of the settings; dry_run
 *    supported) and special-sitemaps-diagnostics (one bounded build of a family: what it would list and, with fixed words, why posts are left out; it writes
 *    and sends nothing).
 *  - The data of one post (the permission CONTENT and the WordPress right to edit that very post, asked first by the Guard): special-sitemaps-object-get (the
 *    stored data and the revision a change has to carry), special-sitemaps-object-preview (what each output would do with the post, now or after a change;
 *    nothing is stored), special-sitemaps-object-patch (the news choice, videos, the episode fields; dry_run supported) and special-sitemaps-object-delete
 *    (removing videos or the episode data, the GUID included; destructive, confirm required).
 *
 * Every write carries "expected_revision" (the revision the read returned: 20 hexadecimal digits of the canonical document); a stored document at another
 * revision is refused as stale and nothing is written, so a newer document is never overwritten. dry_run only checks the input with the domain rules and previews;
 * it needs the read switch only. A stored document of a newer version or a damaged one is refused as blocked. One invalid field refuses the whole change.
 *
 * What no tool does or says: fetch, measure or request anything (a file size is the one the media library stored or the one that is given, never a guess and
 * never zero); make up a thumbnail, a title or a GUID outside the one write that creates an episode; state that anything is published, indexed, accepted by
 * Google or Apple, or shown by any search engine. The podcast feed is RSS 2.0 with the explicit flag as the only tag of Apple's namespace.
 */
final class SpecialSitemapsSpec {

	/**
	 * The family of the tools, the word the Services of the server bind a handler to. The tools are listed under it by name ("special-sitemaps-..."); the family
	 * constant of Tool is added by the owner of the catalog.
	 */
	public const FAMILY = 'special-sitemaps';

	/**
	 * The tools of the special sitemaps.
	 *
	 * @return list<Tool>
	 */
	public static function tools(): array {
		$settings = Permission::SETTINGS;
		$content  = Permission::CONTENT;
		$post     = array( 'post_id' => Schema::id( 'The ID of the post, page or other supported content.' ) );
		$revision = array( 'expected_revision' => Schema::revision() );

		return array(
			new Tool( 'special-sitemaps-status', self::FAMILY, Tool::MODE_READ, 'Read the news, video and podcast outputs', 'Reads the state of the three outputs: whether the stored configuration can be used and the revision every change must carry, each family (news sitemap, video sitemap, podcast feed) with its switch, its settings, whether it is complete and, while it is on and complete, the addresses of its files; whether the site is public and whether this product owns the front end (a file is written only then); and every limit the code enforces. No post is read and nothing is sent. Administrators only.', Schema::object(), $settings ),
			new Tool( 'special-sitemaps-config-get', self::FAMILY, Tool::MODE_READ, 'Read the settings of the news, video and podcast outputs', 'Reads the settings of the three families as stored (all off and empty until somebody changes them), the state of the stored document (absent, current, newer or invalid; a newer or invalid one is never used and never replaced) and the revision every change must carry. Administrators only.', Schema::object(), $settings ),
			new Tool(
				'special-sitemaps-config-patch',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Change the settings of the news, video and podcast outputs',
				'Changes the settings of one or more families; the fields that are not given stay as they are, and the whole result is judged at once: one invalid field, a post type that does not exist or has no public front end, a family that is switched on and incomplete (the news sitemap needs a publication name, a language and post types; the video sitemap post types; the podcast feed a title, a link on this site, a description, a language and the post type of the episodes) or a podcast link that is not on this site refuses the whole change, with nothing applied. The language of the news sitemap is an ISO 639 code (two or three lower case letters; zh-cn or zh-tw) and is never guessed from the locale of the site. Switching a family on publishes nothing by itself: a file is written for a page only when the site is public, this product owns the front end and the shared indexing policy accepts the page. The revision of special-sitemaps-config-get is required: a stale one is refused. With dry_run it only checks and previews. Administrators only.',
				Schema::object(
					array(
						Config::FAMILY_NEWS    => self::news_settings(),
						Config::FAMILY_VIDEO   => self::video_settings(),
						Config::FAMILY_PODCAST => self::podcast_settings(),
						'dry_run'              => Schema::dry_run(),
					) + $revision,
					array( 'expected_revision' )
				),
				$settings
			),
			new Tool(
				'special-sitemaps-diagnostics',
				self::FAMILY,
				Tool::MODE_READ,
				'Check what a news, video or podcast output would list',
				'Runs one bounded build of one family and says what came of it: how many posts it would list, how many files, how many posts it looked at, and the counted fixed words of why posts were left out (not public, noindex, a canonical address that names another page, a redirect rule, no valid date, a missing field, a duplicate GUID, two rows of the same stored data and so on). It also says when a limit would make a request fail with a fixed reason (scan_limit, capacity_files) instead of an answer that only looks complete, and, for the podcast feed, when accepted older episodes were left out by the retention of the 500 newest. The family has to have its required settings, switched on or not. It writes nothing and sends nothing. Administrators only.',
				Schema::object(
					array( 'family' => Schema::choice( Config::FAMILIES, 'The family to check.' ) ),
					array( 'family' )
				),
				$settings
			),
			new Tool(
				'special-sitemaps-object-get',
				self::FAMILY,
				Tool::MODE_READ,
				'Read the news, video and podcast data of a post',
				'Reads what is stored for one post: the news choice, the videos, the episode fields (the GUID included), what each video and the episode still lack to be listed, which families read the post type, the limits and the revision every write has to carry. Needs the right to edit that post.',
				Schema::object( $post, array( 'post_id' ) ),
				$content,
				null,
				Tool::OBJECT_POST
			),
			new Tool(
				'special-sitemaps-object-preview',
				self::FAMILY,
				Tool::MODE_READ,
				'Preview what the outputs would do with a post',
				'Shows, for each family, whether it is on, whether the post type is chosen, whether the post would be listed and the fixed words of why not, and what would be written about it. Without a change it judges the stored data; with a change (the same fields as special-sitemaps-object-patch) it is checked like a real one, every issue refuses it, and the post is judged with the data as it would be afterwards. Nothing is stored. Needs the right to edit that post.',
				Schema::object( $post + self::object_changes( true ), array( 'post_id' ) ),
				$content,
				null,
				Tool::OBJECT_POST
			),
			new Tool(
				'special-sitemaps-object-patch',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Change the news, video and podcast data of a post',
				'Sets the news choice (default, include or exclude), replaces or adds videos (a video with the identifier of a stored one replaces it, one without an identifier is added with the next free identifier; at most 16 videos and 64 KiB per post) and changes the episode fields (the ones that are given replace the stored ones, null clears an optional one; the GUID is made once, here, when an episode gets data and has none, and a GUID that is not the stored one is refused). The media library item of an episode (attachment_id) fills the address, the type and the size that the change leaves empty, from what the library stored: a size it did not store stays empty and the episode is not listed, never a zero. Every field is checked strictly and the whole change is refused on any problem: addresses must be public in form (no credentials, no private, local or numeric hosts), a video needs a thumbnail, a title, a description of at most 2,048 characters and the address of its file or of its player, a duration is 1 to 28,800 seconds. The revision of special-sitemaps-object-get is required: a stale one is refused and nothing is written. With dry_run it only checks and previews. Needs the right to edit that post.',
				Schema::object( $post + self::object_changes( false ) + $revision + array( 'dry_run' => Schema::dry_run() ), array( 'post_id', 'expected_revision' ) ),
				$content,
				null,
				Tool::OBJECT_POST
			),
			new Tool(
				'special-sitemaps-object-delete',
				self::FAMILY,
				Tool::MODE_WRITE,
				'Remove news, video or podcast data of a post',
				'Removes videos by their identifiers and/or the episode fields of a post, the GUID included: it cannot be undone, and a feed that listed the episode loses it. The revision of special-sitemaps-object-get is required. Needs confirm:true and the right to edit that post.',
				Schema::object(
					$post + $revision + array(
						'remove_videos'  => Schema::array_of( Schema::text( 16, 'The identifier of a video.', 1 ), Limits::VIDEOS_PER_POST, 'The videos to remove.', 0, true ),
						'remove_episode' => Schema::flag( 'True removes the episode fields and the GUID.' ),
						'confirm'        => Schema::confirm( 'Confirms that the data is removed for good.' ),
					),
					array( 'post_id', 'expected_revision', 'confirm' )
				),
				$content,
				null,
				Tool::OBJECT_POST,
				true
			),
		);
	}

	/**
	 * The settings of the news sitemap.
	 *
	 * @return array<string, mixed>
	 */
	private static function news_settings(): array {
		return Schema::object(
			array(
				'enabled'    => Schema::flag( 'Serve the news sitemap.' ),
				'name'       => Schema::text( Limits::NEWS_NAME_CHARS, 'The name of the publication as it should appear, plain text. Required while the sitemap is on.' ),
				'language'   => Schema::text( 5, 'The language of the publication: an ISO 639 code of two or three lower case letters (en, tr), or zh-cn or zh-tw. A locale such as en_US is refused. Required while the sitemap is on.' ),
				'post_types' => Schema::array_of( Schema::text( 32, 'A post type key.', 1 ), Limits::POST_TYPES, 'The post types whose posts may be news. At least one while the sitemap is on.', 0, true ),
				'inclusion'  => Schema::choice( array( NewsConfig::INCLUSION_MARKED, NewsConfig::INCLUSION_ALL ), 'marked: only the posts marked "include" are news; all: every eligible post of the chosen types that is not marked "exclude".' ),
				'when_empty' => Schema::choice( array( NewsConfig::EMPTY_FILE, NewsConfig::EMPTY_NOT_FOUND ), 'empty: a valid file without any article while there is no news; not_found: the file answers not found and the index lists nothing.' ),
			),
			array(),
			'Changes to the news sitemap; the fields that are not given stay.'
		);
	}

	/**
	 * The settings of the video sitemap.
	 *
	 * @return array<string, mixed>
	 */
	private static function video_settings(): array {
		return Schema::object(
			array(
				'enabled'     => Schema::flag( 'Serve the video sitemap.' ),
				'post_types'  => Schema::array_of( Schema::text( 32, 'A post type key.', 1 ), Limits::POST_TYPES, 'The post types whose posts may have videos. At least one while the sitemap is on.', 0, true ),
				'from_schema' => Schema::flag( 'Also list the VideoObject entries of the stored schema document of a post, under the same rules; it does not say that the page prints them as structured data.' ),
			),
			array(),
			'Changes to the video sitemap; the fields that are not given stay.'
		);
	}

	/**
	 * The settings of the podcast feed.
	 *
	 * @return array<string, mixed>
	 */
	private static function podcast_settings(): array {
		return Schema::object(
			array(
				'enabled'     => Schema::flag( 'Serve the podcast feed.' ),
				'title'       => Schema::text( Limits::PODCAST_TITLE_CHARS, 'The title of the channel, plain text. Required while the feed is on.' ),
				'link'        => Schema::text( Limits::URL_CHARS, 'The address of the page of the podcast on this site (absolute, http or https). Required while the feed is on.' ),
				'description' => Schema::text( Limits::PODCAST_DESCRIPTION_CHARS, 'The description of the channel, plain text. Required while the feed is on.' ),
				'language'    => Schema::text( Limits::LANGUAGE_CHARS, 'A lower case language tag (en, en-us). A locale such as en_US is refused. Required while the feed is on.' ),
				'post_type'   => Schema::text( 32, 'The one post type whose posts are the episodes. Required while the feed is on.' ),
				'explicit'    => Schema::flag( 'The channel as a whole is explicit.' ),
			),
			array(),
			'Changes to the podcast feed; the fields that are not given stay.'
		);
	}

	/**
	 * The fields of a change of the data of one post.
	 *
	 * @param bool $with_removals Whether the removals are among them (the preview takes them, the patch does not: removing is a tool of its own).
	 * @return array<string, array<string, mixed>>
	 */
	private static function object_changes( bool $with_removals ): array {
		$changes = array(
			'news'          => Schema::choice( PostDocument::NEWS_CHOICES, 'default: the setting of the news sitemap decides; include: this post is news; exclude: this post is never news.' ),
			'upsert_videos' => Schema::array_of( self::video(), Limits::VIDEOS_PER_POST, 'Whole videos to add or replace.' ),
			'episode'       => self::episode(),
		);

		if ( $with_removals ) {
			$changes['remove_videos']  = Schema::array_of( Schema::text( 16, 'The identifier of a video.', 1 ), Limits::VIDEOS_PER_POST, 'The videos to remove.', 0, true );
			$changes['remove_episode'] = Schema::flag( 'True removes the episode fields and the GUID.' );
		}

		return $changes;
	}

	/**
	 * One video.
	 *
	 * @return array<string, mixed>
	 */
	private static function video(): array {
		return Schema::object(
			array(
				'id'                    => Schema::text( 16, 'The identifier of a stored video to replace; leave it out for a new video.', 1 ),
				'title'                 => Schema::text( Limits::VIDEO_TITLE_CHARS, 'The title of the video, plain text.' ),
				'description'           => Schema::text( Limits::VIDEO_DESCRIPTION_CHARS, 'The description of the video, plain text, at most 2,048 characters.' ),
				'thumbnail_url'         => Schema::text( Limits::URL_CHARS, 'The address of the thumbnail (public, http or https).' ),
				'content_url'           => Schema::text( Limits::URL_CHARS, 'The address of the video file (public, not the page itself).' ),
				'player_url'            => Schema::text( Limits::URL_CHARS, 'The address of the player (public, not the page itself). At least one of the file and the player is needed.' ),
				'duration'              => Schema::whole( Limits::VIDEO_DURATION_MIN, Limits::VIDEO_DURATION_MAX, 'The duration in whole seconds.' ),
				'published'             => Schema::text( 32, 'The publication date: YYYY-MM-DD, or with time and zone (2026-10-13T10:00:00+00:00).' ),
				'expires'               => Schema::text( 32, 'The expiration date: YYYY-MM-DD, or with time and zone.' ),
				'family_friendly'       => Schema::flag( 'Suitable for all ages.' ),
				'requires_subscription' => Schema::flag( 'Needs a subscription.' ),
				'live'                  => Schema::flag( 'Is a live stream.' ),
			),
			array(),
			'A video of the page.'
		);
	}

	/**
	 * The change of the episode fields: the fields that are given replace the stored ones, and null clears an optional one.
	 *
	 * @return array<string, mixed>
	 */
	private static function episode(): array {
		return Schema::object(
			array(
				'title'         => Schema::nullable( Schema::text( Limits::PODCAST_TITLE_CHARS, 'The title of the episode, plain text.' ) ),
				'summary'       => Schema::nullable( Schema::text( Limits::PODCAST_DESCRIPTION_CHARS, 'The summary of the episode, plain text.' ) ),
				'audio_url'     => Schema::nullable( Schema::text( Limits::URL_CHARS, 'The address of the audio file (public, http or https).' ) ),
				'length'        => Schema::nullable( Schema::whole( 1, Limits::ENCLOSURE_BYTES_MAX, 'The size of the audio file in bytes: known and positive, never a guess.' ) ),
				'mime'          => Schema::nullable( Schema::choice( Fields::ENCLOSURE_TYPES, 'The media type of the audio file.' ) ),
				'published'     => Schema::nullable( Schema::text( 32, 'The publication date with time and zone (2026-10-13T10:00:00+00:00).' ) ),
				'explicit'      => Schema::nullable( Schema::flag( 'The episode is explicit.' ) ),
				'attachment_id' => Schema::nullable( Schema::whole( 1, Limits::ENCLOSURE_BYTES_MAX, 'The ID of an audio file of the media library: fills the address, the type and the size that this change leaves empty.' ) ),
				'guid'          => Schema::text( Limits::GUID_CHARS, 'The GUID of an episode that has none yet (an earlier feed used it). It cannot be changed once it exists; leave it out to have one made.', 1 ),
			),
			array(),
			'The change of the episode fields.'
		);
	}
}
