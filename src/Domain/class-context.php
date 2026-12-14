<?php
/**
 * Request context value object.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain;

/**
 * Everything the resolver may know about the request being rendered, as plain values. The WordPress
 * adapter fills it; nothing in here reads global state.
 *
 * Values that may expose content ($excerpt, $author, $featured_image, $featured_image_id, $content_images) must
 * already be empty when the adapter knows the content is not public; the resolver additionally refuses to use them
 * for restricted content (defence in depth).
 *
 * Article dates ($published_at, $modified_at) are optional and null unless the adapter filled them: they describe only the
 * stored UTC publication and last save of a public post and are never set for restricted content, so a caller that knows
 * nothing prints no date and a draft, private, scheduled or password protected post never carries one.
 *
 * An author archive needs one more fact that only the adapter can know ($author_eligible): that the author may be offered to
 * search engines at all. It is false until the adapter says otherwise, so a caller that knows nothing never opens an index.
 *
 * A singular page can carry one more fact ($page_noindex): that an optional module knows a default which makes this very page noindex
 * (see PageDefaults; a shop's cart, checkout and account pages). It is false until the adapter says otherwise and only the indexing policy
 * reads it, as the lowest layer: the editor's explicit value, privacy and visibility decide before it.
 *
 * A singular page can carry the plain text values of the ACF fields that the site mapped to template variables ($custom, by variable name such as
 * "acf_hero"). The adapter fills it only from the validated typed reader, which reads nothing for a page that is not public; the resolver additionally
 * uses an entry only for a variable that the settings register for this post type while the mapping is switched on, so the presence of a key never makes a
 * variable known. The values are data: they are never read as template text.
 *
 * A community context ($type COMMUNITY) carries only what the adapter proved public for an anonymous visitor: the plain label or public name of the page, a short summary of a public group, the own URL of that exact page
 * (with its typed pagination) and its page number. $page_noindex is the one default it can have: a filtered or searched directory view is noindex. Anything the adapter could not prove public is the generic restricted
 * context (status other than "publish", $access_restricted true, empty title and summary, no URL), so no name, text or address of the community object can reach the resolver.
 */
final class Context {

	public const HOME = 'home';

	public const SINGULAR = 'singular';

	public const TERM = 'term';

	public const POST_TYPE_ARCHIVE = 'post_type_archive';

	public const AUTHOR = 'author';

	public const DATE = 'date';

	public const SEARCH = 'search';

	public const NOT_FOUND = 'not_found';

	public const OTHER = 'other';

	/**
	 * A community page that is not a stored post or term (today: the BuddyPress directories, member, group and single activity pages). It has no post, no term and no object ID: $object_id stays 0 and nothing
	 * of a backing page (its ID, meta, schema choices, ACF values, images) ever describes it. $subtype names the kind (see the COMMUNITY_* constants). It is public only when the adapter proved an anonymous
	 * visitor may see that very page and said so with the status "publish"; every other community context is the generic restricted one (no title, no URL, no text), which is_restricted() answers true for.
	 */
	public const COMMUNITY = 'community';

	/**
	 * The subtypes of a community context: the three BuddyPress directories, one member, one group, one single activity item, and the generic restricted page.
	 */
	public const COMMUNITY_MEMBERS_DIRECTORY  = 'buddypress_members_directory';
	public const COMMUNITY_GROUPS_DIRECTORY   = 'buddypress_groups_directory';
	public const COMMUNITY_ACTIVITY_DIRECTORY = 'buddypress_activity_directory';
	public const COMMUNITY_MEMBER             = 'buddypress_member';
	public const COMMUNITY_GROUP              = 'buddypress_group';
	public const COMMUNITY_ACTIVITY           = 'buddypress_activity';
	public const COMMUNITY_RESTRICTED         = 'buddypress_restricted';

	/**
	 * Creates the request context.
	 *
	 * @param string                                  $type               One of the type constants.
	 * @param string                                  $subtype            Post type (singular, post type archive) or taxonomy (term) slug.
	 * @param int                                     $object_id          Post or term ID, 0 when the context has no single object.
	 * @param string                                  $title              Plain title of the object the page is about (post title, term name, ...).
	 * @param string                                  $excerpt            Plain summary: post excerpt, term description, site tagline for the home page.
	 * @param string                                  $term               Plain term name (term archives only).
	 * @param string                                  $author             Public display name only (never e-mail or profile fields).
	 * @param int                                     $page               1-based page of paged content or an archive.
	 * @param string                                  $page_text          Human label of $page ("Page 2"), empty on page one.
	 * @param string|null                             $url                Own absolute URL of this exact page including pagination, null when there is none.
	 * @param string                                  $site_title         Plain site title.
	 * @param string                                  $locale             WordPress locale such as "en_US".
	 * @param string                                  $status             Effective post status; non-singular contexts are "publish".
	 * @param bool                                    $password_protected Whether a post password is set.
	 * @param bool                                    $site_public        False when the site/environment asks not to be indexed.
	 * @param string|null                             $featured_image     Absolute URL of the content's featured image, when the adapter already knows it and the content is public. The WordPress adapter passes the attachment ID instead (see $featured_image_id), so that the media library can answer for it together with every other candidate.
	 * @param bool                                    $article            Whether Open Graph should say "article".
	 * @param int                                     $featured_image_id  Attachment ID of the featured image of public content, 0 for none.
	 * @param array<int, array{url: string, id: int}> $content_images     The first images found in the body of public content, in document order: the "src" as written and the attachment ID the image claims through its "wp-image-ID" class (0 for none); both are only candidates.
	 * @param bool                                    $author_eligible    Author archives only, ignored by every other type: whether the author may be indexed, that is a public display name that is safe to show and at least one published, password free, publicly viewable post of a type the archive lists. False when the author is not eligible and also when the adapter did not say, so an unknown answer never opens an index.
	 * @param string|null                             $published_at       Stored UTC publication time of a public post as "YYYY-MM-DDTHH:MM:SSZ" (see ArticleDates), null when unknown, not an article page or the content is not public. Never a local time and never the current time.
	 * @param string|null                             $modified_at        Stored UTC last save time of a public post in the same form, null when unknown, invalid, before the publication or the content is not public.
	 * @param bool                                    $page_noindex       Singular and community pages only, ignored by every other type: whether a default of an optional module (PageDefaults) or, for a community page, the adapter (a filtered or searched directory view) makes this page noindex. False when nothing says so and also when the adapter did not ask.
	 * @param array<string, string>                   $custom             Singular pages only: the plain text values of the mapped ACF fields that the typed reader returned for this public post, by variable name ("acf_" and the alias). Empty for every other context and when nothing was read.
	 * @param bool                                    $access_restricted  Singular and community pages only: whether an optional compatibility (bbPress: a private or hidden forum, a group forum, a broken link; for a community page, the generic restricted BuddyPress context) cannot prove that an anonymous visitor may read this published object. It never changes $status or $password_protected; it only makes is_restricted() true. False until the adapter says otherwise.
	 * @param bool                                    $public_status      Singular pages only: whether an optional compatibility confirmed that the stored $status, which is not "publish", is a publicly readable publication (bbPress: the closed status of a topic, registered public). It never changes $status; it only stops that status alone from making is_restricted() true. False until the adapter says otherwise.
	 */
	public function __construct(
		public readonly string $type,
		public readonly string $subtype = '',
		public readonly int $object_id = 0,
		public readonly string $title = '',
		public readonly string $excerpt = '',
		public readonly string $term = '',
		public readonly string $author = '',
		public readonly int $page = 1,
		public readonly string $page_text = '',
		public readonly ?string $url = null,
		public readonly string $site_title = '',
		public readonly string $locale = '',
		public readonly string $status = 'publish',
		public readonly bool $password_protected = false,
		public readonly bool $site_public = true,
		public readonly ?string $featured_image = null,
		public readonly bool $article = false,
		public readonly int $featured_image_id = 0,
		public readonly array $content_images = array(),
		public readonly bool $author_eligible = false,
		public readonly ?string $published_at = null,
		public readonly ?string $modified_at = null,
		public readonly bool $page_noindex = false,
		public readonly array $custom = array(),
		public readonly bool $access_restricted = false,
		public readonly bool $public_status = false,
	) {
	}

	/**
	 * Content that is not publicly readable (draft, pending, private, future, trash, password protected, or a published
	 * object whose access an adapter could not prove public). Nothing derived from its body or its custom SEO data is ever output.
	 *
	 * A status other than "publish" is public only when the adapter confirmed it ($public_status, which only a singular context honours and never
	 * without a status text): the status itself is still the stored one. Password protection and $access_restricted decide exactly as before.
	 */
	public function is_restricted(): bool {
		$published = 'publish' === $this->status || ( $this->public_status && self::SINGULAR === $this->type && '' !== $this->status );

		return ! $published || $this->password_protected || $this->access_restricted;
	}
}
