<?php
/**
 * Builds the schema graph of the current page from the shared context and resolution.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Domain\Schema;

use MagneroSEO\Domain\Context;
use MagneroSEO\Domain\Resolution;
use MagneroSEO\Domain\Url;

/**
 * The schema graph of a public page: a WebSite and a WebPage (or one of its more specific types), a BlogPosting (or an
 * Article or a NewsArticle) for the first page of a public post, the explicit owner of the site and the breadcrumb trail of
 * the page. It turns facts the caller already has (the request Context, the shared Resolution of the same request, the home
 * URL of the site and the switch of the module) into candidate nodes, gives them to the shared GraphValidator and returns
 * what survives. The JSON-LD writer is the only place that writes them out.
 *
 * What it is: a pure, stateless function. It reads no setting, request, clock or global, adds no hook, keeps nothing
 * between calls, calls no callback and builds fresh arrays every time. A refusal or a validator note is a fixed code that
 * holds nothing of the input (no URL, title or identifier).
 *
 * What it uses, and from where. The address of the WebPage is the URL of the shared Resolution, as given: the builder
 * computes no canonical of its own and never reads Resolution::canonical_url(). The names are the plain titles of the
 * Context (the title of the page, the title of the site); the custom SEO title and description of an editor are not
 * used, and no free-form schema payload exists. The WebSite takes the home URL it was given.
 *
 * Content gate: only the public contexts home, singular, term, post type archive, author (the last one only for an
 * eligible author) and community (a BuddyPress page the adapter proved public: it gets the generic WebSite and WebPage,
 * plus the valid explicit site-owner Person or Organization node and the WebSite publisher reference when the caller
 * passes a bound SiteEntity, as for every other context; never an article, a member Person, an article author, a trail
 * or a choice, because none of them is in TRAIL_CONTEXTS or the article rule) give a graph. Search, date, not found and every other context give none. Nothing is built for a
 * page that is not public (draft, private, password protected), for a site that asks not to be indexed, for a noindex
 * page, for a page number below one, or when the resolution has no valid URL. This is the initial gate of the product: it
 * says that the page is public, not that every optional field of a node is visible in the theme's HTML.
 *
 * Nodes: the WebSite (home URL, site title) and the WebPage (resolved URL, content title; an empty title of the home
 * page falls back to the site title, any other page without a title gets no WebPage and so no graph). The WebPage points
 * at the WebSite with "isPartOf". A public "post" with the article flag, on page one, also gets a BlogPosting (headline
 * is the title of the page) and the WebPage points at it with "mainEntity" while the BlogPosting points back with
 * "mainEntityOfPage". Pages, other post types, archives and paged posts give a WebPage only. Every reference is only
 * kept when the validator keeps the node it points at, and a graph without a WebPage is no graph.
 *
 * Dates: the BlogPosting carries "datePublished" and "dateModified" only when the Context has them (the adapter fills them
 * from the stored UTC columns, see ArticleDates, and only for the first page of a public post). They are put in as given
 * and the validator has the last word on their syntax: an invalid one is left out with a fixed note and the article, the
 * page and the references stay. A Context without dates gives the minimal BlogPosting as before. No date is ever put on a
 * WebSite, a WebPage or any other node, and a page that is refused has no node at all, so no date can leave with it.
 *
 * Author: the BlogPosting alone may carry one inline author, {"@type": "Person", "name": the public display name}, from
 * the display name the Context already holds (see ArticleAuthor; the adapter fills it from the public author of a public
 * post and leaves it empty for content that is not public). Nothing is looked up here and no other field of a user is
 * read. The result goes through the shared GraphValidator unchanged. A Context without a name gives the BlogPosting as
 * before, and a name that ArticleAuthor refuses is left out with one fixed note ("article:unsafe_name:author") while the
 * article, its dates and every reference stay. No other node gets an author, and a page that is refused has no node at
 * all, so no name can leave with it. It is the standard single-author baseline: no author URL, no separate Person node,
 * no Organization and no choice of profile.
 *
 * Image: the BlogPosting alone may carry one inline image, the optional fifth argument, given by the caller as it chose it (the
 * adapter of the media library supplies the ImageObject of ArticleImage: only "@type", "url", "width" and "height"). It is put
 * on the BlogPosting after the dates and the author and goes through the shared GraphValidator unchanged, so a malformed one is
 * left out with the validator's own finite note ("article:invalid_optional:image") while the article, its dates, its author and
 * every reference stay. Nothing is looked up here and no catalog is read: the builder never asks where an image comes from or
 * whether it exists. Without an image (the default null) the graph is byte for byte the graph of before. No other node gets an
 * image, and a page that is refused has no node at all, so no image can leave with it. It is no logo, no global or social
 * fallback and no image of the site.
 *
 * Owner: the optional sixth argument is the explicit organization or person that owns the site, a SiteEntity the caller built
 * (see SiteEntity; the builder reads no setting and looks nobody up). Without one (the default null) the graph, the notes and
 * the JSON are byte for byte those of before. The owner is judged only after every gate above, so a page that is refused has no
 * owner information at all, not even a note. An entity is bound to this site only when its identifier is exactly the
 * Identity of the given home URL under the key "owner" and its URL is the accepted home URL: an entity of another home, or
 * with an invalid one, is left out alone with the one fixed note "owner:mismatch", and the page, the article and every other
 * reference stay. A bound entity adds its own node last (the order of every other node is unchanged), and the WebSite and the
 * BlogPosting of the first page of a public post point at it with "publisher"; the BlogPosting gets the key after the image,
 * so every key of before keeps its place. The WebPage gets no publisher. The owner is not the author: the inline author of
 * the article is unchanged and is never taken from, or replaced by, the owner. The validator keeps the last word: an owner
 * node it refuses takes its references with it, with its fixed notes under the role "owner".
 *
 * Logo: the optional seventh and last argument is the logo of the owner as the caller chose it (the inline ImageObject of SiteLogo: only
 * "@type", "url", "width" and "height"). It is read only for a bound owner of the type Organization and goes on that node after
 * "url", the last key it has; the validator judges it like any other optional field, so a malformed one is left out alone with
 * its own finite note ("owner:invalid_optional:logo") while the owner, the page, the article and every reference stay. A Person
 * owner never gets a logo, and without a bound owner (none given, or one of another home) the argument is not read and gives no
 * note, so what the caller passes there is never judged. Nothing is looked up here and no catalog is read: the builder never asks
 * where a logo comes from or whether it exists. Without a logo (the default null) the graph, the notes and the JSON are byte for
 * byte those of before. It is no fallback: no site icon, no featured image, no social image and no image of the article is ever
 * taken as a logo, and the logo is never put on any other node.
 *
 * Choice: the optional eighth argument is what the owner of the page chose for it (see Choice, the stored per object fields).
 * It is data the caller read; the builder reads no setting and no stored document. Without one (the default null) nothing of
 * this paragraph happens and the graph, the notes and the JSON are byte for byte those of before. The chosen kind of page
 * (WebPage, AboutPage, ContactPage, CollectionPage or ProfilePage) is the "@type" of the page node, whose identifier, name,
 * address and references stay the same; no choice is a WebPage. The chosen article type (Article, BlogPosting or NewsArticle)
 * is the "@type" of the article node of the first page of a public standard post, and "none" removes that node (the page
 * then has no "mainEntity" and no article reference is written anywhere); no choice is a BlogPosting. An article type chosen
 * for anything that is not the first page of a public standard post (a page, a term, a custom post type, a second page) is not
 * used: those pages never get an article node, whatever was chosen. The choice never opens a page that a gate above refused.
 *
 * Trail: the optional ninth argument is the list of ancestors of the page that the caller read from the real hierarchy of the
 * content, outermost first, each an array with the keys "name" and "url" (see Breadcrumb; null for none, and an empty list is
 * a page directly under the home page). Only the first page of a home-less public context (a post, a page or another singular
 * object, a term archive, a post type archive and an eligible author) may carry one; the home page never does, and neither
 * does a paged page. The builder adds the site (its title and home URL) in front and the page itself (the name and address of
 * the WebPage) at the end, so the trail can never name another page than the one the graph describes, and writes one
 * BreadcrumbList node (identifier: the page address plus "#magneroseo-breadcrumb") that the page node points at with "breadcrumb".
 * It is written after the page and the article and before the owner. A choice that switches the trail off, a trail that is
 * not usable (fewer than two items, more than twelve, an address of another site) and a context that has none give no node
 * and no reference; an unusable one is noted once with a fixed code. A canonical of another site (the owner of the page chose it) does not make the trail
 * unusable: the trail describes the page inside THIS site, so its last item is the own address of the page (Context::$url) and only this site's addresses are written,
 * while the page node keeps the address the resolution gave. The trail is the hierarchy of the content, the path to the
 * page as the site is organised: it is not a record of how a visitor reached the page, it is not claimed to equal the
 * breadcrumb a theme shows, and it promises no rich result. Without one (the default null) the graph is what it was.
 *
 * Advanced nodes: the optional tenth argument is a list of candidate nodes the caller composed (see Advanced\Composer: the typed entries of the
 * post and of the templates, and the nodes of the shop and local modules). They are appended after the owner, in the order given, and go through the
 * shared GraphValidator like everything else, which judges their shape (Advanced\NodeShape), their identifiers (a repeated identifier excludes every
 * node that has it) and their references (to the page, to the owner, to the Organization of a provider): a node that fails is left out alone, with the
 * validator's own finite note under the role "advanced", and the page, the article, the owner and every other advanced node stay. At most as many
 * advanced nodes as fit in the 64 nodes of the validator are used, and the rest is one fixed note ("advanced:over_capacity"); nothing is cut silently.
 * Without them (the default empty list) the graph, the notes and the JSON are byte for byte those of before. They are written only for a page that
 * passed every gate above, so a page that is refused has no advanced node, not even a note.
 *
 * Not in this slice, and not invented: an author URL or profile, the custom SEO title and description, article types for
 * anything but a standard post and the Google appearance of any node. The owner, its logo, the choice and the trail are data
 * of this pure function only: no setting, no HTTP output, no media and no hierarchy are wired to it here.
 */
final class GraphBuilder {

	/**
	 * The refusal of a switched off module.
	 */
	public const DISABLED = 'disabled';

	/**
	 * The refusal of a context that is not one of the public ones.
	 */
	public const UNSUPPORTED_CONTEXT = 'unsupported_context';

	/**
	 * The refusal of an author archive of an author who is not eligible.
	 */
	public const AUTHOR_INELIGIBLE = 'author_ineligible';

	/**
	 * The refusal of a page number below one.
	 */
	public const INVALID_PAGE = 'invalid_page';

	/**
	 * The refusal of a site that asks not to be indexed.
	 */
	public const SITE_PRIVATE = 'site_private';

	/**
	 * The refusal of content that is not public.
	 */
	public const RESTRICTED = 'restricted';

	/**
	 * The refusal of a noindex page.
	 */
	public const NOINDEX = 'noindex';

	/**
	 * The refusal of a resolution without a valid URL.
	 */
	public const URL_MISSING = 'url_missing';

	/**
	 * The refusal when the WebPage did not survive the validator.
	 */
	public const PAGE_DROPPED = 'page_dropped';

	/**
	 * The note of an owner entity that does not belong to the given home URL; only the owner is left out.
	 */
	public const OWNER_MISMATCH = 'owner:mismatch';

	/**
	 * The stable key of the WebSite identifier.
	 */
	private const SITE_KEY = 'site';

	/**
	 * The stable key of the WebPage identifier.
	 */
	private const PAGE_KEY = 'page';

	/**
	 * The note of a trail that was given and could not be used: fewer than two usable items, more than the limit, or an
	 * address of another site. The page, the article and every other node stay.
	 */
	public const TRAIL_UNUSABLE = 'breadcrumb:unusable';

	/**
	 * The stable key of the BlogPosting identifier.
	 */
	private const ARTICLE_KEY = 'article';

	/**
	 * The stable key of the BreadcrumbList identifier.
	 */
	private const TRAIL_KEY = 'breadcrumb';

	/**
	 * The role name of the owner node in the notes; the key of its identifier is the one of SiteEntity.
	 */
	private const OWNER_ROLE = 'owner';

	/**
	 * The role name of an advanced node in the notes.
	 */
	private const ADVANCED_ROLE = 'advanced';

	/**
	 * The note of advanced nodes that did not fit in the graph.
	 */
	public const ADVANCED_OVER_CAPACITY = 'advanced:over_capacity';

	/**
	 * The contexts that may have a graph.
	 */
	private const CONTEXTS = array(
		Context::HOME,
		Context::SINGULAR,
		Context::TERM,
		Context::POST_TYPE_ARCHIVE,
		Context::AUTHOR,
		Context::COMMUNITY,
	);

	/**
	 * The contexts that may carry a breadcrumb trail (every one of the above but the home page).
	 */
	private const TRAIL_CONTEXTS = array(
		Context::SINGULAR,
		Context::TERM,
		Context::POST_TYPE_ARCHIVE,
		Context::AUTHOR,
	);

	/**
	 * The article type of a standard post that chose nothing.
	 */
	private const DEFAULT_ARTICLE = 'BlogPosting';

	/**
	 * The kind of page that chose nothing.
	 */
	private const DEFAULT_PAGE = 'WebPage';

	/**
	 * Builds the graph of one page.
	 *
	 * @param Context                      $context     The context of the request.
	 * @param Resolution                   $resolution  The shared resolution of the same request.
	 * @param string                       $home_url    The home URL of the site, as WordPress reports it.
	 * @param bool                         $enabled     Whether the module is on; false returns at once and looks at nothing else.
	 * @param mixed                        $image       The optional image of the BlogPosting, as the caller chose it (an inline ImageObject); null for none. Only the validator judges it, and only a BlogPosting gets it.
	 * @param SiteEntity|null              $site_entity The optional explicit owner of the site; null for none. It is only used when its identifier and URL are those of the given home URL, and only for a page that gets a graph.
	 * @param mixed                        $logo        The optional logo of the owner, as the caller chose it (an inline ImageObject); null for none. It is read only for a bound Organization owner, and only the validator judges it.
	 * @param Choice|null                  $choice      What the owner of the page chose (the kind of page, the article type, the trail switch); null for no choice at all.
	 * @param array<array-key, mixed>|null $trail The ancestors of the page the caller read from the hierarchy of the content, outermost first, each an array with "name" and "url"; null for none, an empty list for a page directly under the home page. Only a context that may have a trail uses it.
	 * @param array<array-key, mixed>      $extra The candidate nodes of the advanced schema (typed entries, templates, shop and local nodes), appended after the owner and judged by the validator; an empty list for none.
	 * @return array{nodes: array<int, array<string, mixed>>, diagnostics: string[]} The surviving nodes, ready for the JSON-LD writer, and the fixed codes of what was refused or left out. No nodes means no output.
	 */
	public static function build( Context $context, Resolution $resolution, string $home_url, bool $enabled = true, mixed $image = null, ?SiteEntity $site_entity = null, mixed $logo = null, ?Choice $choice = null, ?array $trail = null, array $extra = array() ): array {
		if ( ! $enabled ) {
			return self::refused( self::DISABLED );
		}

		$refusal = self::refusal( $context, $resolution );

		if ( null !== $refusal ) {
			return self::refused( $refusal );
		}

		$url     = $resolution->url;
		$page_id = null === $url ? null : Identity::from_url( $url, self::PAGE_KEY );

		if ( null === $url || null === $page_id ) {
			return self::refused( self::URL_MISSING );
		}

		$site_id      = Identity::from_url( $home_url, self::SITE_KEY );
		$article_type = self::article_type( $context, $choice );
		$article_id   = null === $article_type ? null : Identity::from_url( $url, self::ARTICLE_KEY );
		$owner_id     = null === $site_entity ? null : self::owner_id( $site_entity, $home_url );
		$page_name    = Context::HOME === $context->type && '' === $context->title ? $context->site_title : $context->title;
		$trail_id     = null;
		$trail_items  = null;
		$nodes        = array();
		$roles        = array();

		// The fixed notes of the author of the article, then those of the owner, then that of an unusable trail, in front of
		// the validator's own notes.
		$author_notes = array();
		$owner_notes  = null !== $site_entity && null === $owner_id ? array( self::OWNER_MISMATCH ) : array();
		$trail_notes  = array();

		if ( null !== $trail && self::has_trail( $context, $choice ) ) {
			$trail_id    = Identity::from_url( $url, self::TRAIL_KEY );
			$trail_items = null === $trail_id ? null : Breadcrumb::items( $context->site_title, $home_url, $trail, $page_name, $url, $context->url );

			if ( null === $trail_items ) {
				$trail_id      = null;
				$trail_notes[] = self::TRAIL_UNUSABLE;
			}
		}

		if ( null !== $site_id ) {
			$site = array(
				'@id'   => $site_id,
				'@type' => 'WebSite',
				'name'  => $context->site_title,
				'url'   => $home_url,
			);

			if ( null !== $owner_id ) {
				$site['publisher'] = array( '@id' => $owner_id );
			}

			$nodes[] = $site;
			$roles[] = self::SITE_KEY;
		}

		$page = array(
			'@id'   => $page_id,
			'@type' => null !== $choice && null !== $choice->page ? $choice->page : self::DEFAULT_PAGE,
			'name'  => $page_name,
			'url'   => $url,
		);

		if ( null !== $site_id ) {
			$page['isPartOf'] = array( '@id' => $site_id );
		}

		if ( null !== $article_id ) {
			$page['mainEntity'] = array( '@id' => $article_id );
		}

		if ( null !== $trail_id ) {
			$page['breadcrumb'] = array( '@id' => $trail_id );
		}

		$nodes[] = $page;
		$roles[] = self::PAGE_KEY;

		if ( null !== $article_id ) {
			$article = array(
				'@id'              => $article_id,
				'@type'            => $article_type,
				'headline'         => $context->title,
				'mainEntityOfPage' => array( '@id' => $page_id ),
			);

			if ( null !== $context->published_at ) {
				$article['datePublished'] = $context->published_at;
			}

			if ( null !== $context->modified_at ) {
				$article['dateModified'] = $context->modified_at;
			}

			$author = ArticleAuthor::from_display_name( $context->author );

			if ( null !== $author['author'] ) {
				$article['author'] = $author['author'];
			}

			foreach ( $author['diagnostics'] as $code ) {
				$author_notes[] = self::ARTICLE_KEY . ':' . $code . ':author';
			}

			if ( null !== $image ) {
				$article['image'] = $image;
			}

			if ( null !== $owner_id ) {
				$article['publisher'] = array( '@id' => $owner_id );
			}

			$nodes[] = $article;
			$roles[] = self::ARTICLE_KEY;
		}

		if ( null !== $trail_id && null !== $trail_items ) {
			$nodes[] = array(
				'@id'             => $trail_id,
				'@type'           => 'BreadcrumbList',
				'itemListElement' => $trail_items,
			);
			$roles[] = self::TRAIL_KEY;
		}

		if ( null !== $site_entity && null !== $owner_id ) {
			$owner = $site_entity->node();

			if ( null !== $logo && SiteEntity::ORGANIZATION === $site_entity->type() ) {
				$owner['logo'] = $logo;
			}

			$nodes[] = $owner;
			$roles[] = self::OWNER_ROLE;
		}

		$extra_notes = array();
		$candidates  = array_values( $extra );
		$room        = max( 0, GraphValidator::MAX_NODES - count( $nodes ) );

		foreach ( array_slice( $candidates, 0, $room ) as $candidate ) {
			$nodes[] = $candidate;
			$roles[] = self::ADVANCED_ROLE;
		}

		if ( count( $candidates ) > $room ) {
			$extra_notes[] = self::ADVANCED_OVER_CAPACITY;
		}

		$result      = GraphValidator::validate( $nodes );
		$diagnostics = array_merge( $author_notes, $owner_notes, $trail_notes, $extra_notes );

		foreach ( $result['diagnostics'] as $note ) {
			$diagnostics[] = ( $roles[ $note['node'] ] ?? 'graph' ) . ':' . $note['code'] . ( '' === $note['field'] ? '' : ':' . $note['field'] );
		}

		foreach ( $result['nodes'] as $node ) {
			if ( in_array( $node['@type'], GraphValidator::PAGE_TYPES, true ) ) {
				return array(
					'nodes'       => $result['nodes'],
					'diagnostics' => $diagnostics,
				);
			}
		}

		return array(
			'nodes'       => array(),
			'diagnostics' => array( self::PAGE_DROPPED, ...$diagnostics ),
		);
	}

	/**
	 * The identifier of the WebPage node of a page address, the one build() gives its page node: the advanced nodes point at it.
	 *
	 * @param string $url The address of the page, as the shared Resolution gives it.
	 */
	public static function page_id( string $url ): ?string {
		return Identity::from_url( $url, self::PAGE_KEY );
	}

	/**
	 * The reason a page gets no graph, or null when it may have one.
	 *
	 * @param Context    $context    The context of the request.
	 * @param Resolution $resolution The shared resolution of the same request.
	 */
	private static function refusal( Context $context, Resolution $resolution ): ?string {
		if ( ! in_array( $context->type, self::CONTEXTS, true ) ) {
			return self::UNSUPPORTED_CONTEXT;
		}

		if ( Context::AUTHOR === $context->type && ! $context->author_eligible ) {
			return self::AUTHOR_INELIGIBLE;
		}

		if ( $context->page < 1 ) {
			return self::INVALID_PAGE;
		}

		if ( ! $context->site_public ) {
			return self::SITE_PRIVATE;
		}

		if ( $context->is_restricted() ) {
			return self::RESTRICTED;
		}

		return $resolution->noindex ? self::NOINDEX : null;
	}

	/**
	 * The identifier of the owner node when the entity belongs to this site, or null.
	 *
	 * The entity is bound only when its identifier is the one the shared Identity gives for the home URL under the key
	 * "owner" and its URL is the accepted home URL. A home URL that is not valid binds nothing.
	 *
	 * @param SiteEntity $site_entity The owner the caller chose.
	 * @param string     $home_url    The home URL of the site, as WordPress reports it.
	 */
	private static function owner_id( SiteEntity $site_entity, string $home_url ): ?string {
		$expected = Identity::from_url( $home_url, SiteEntity::OWNER_KEY );

		if ( null === $expected || $expected !== $site_entity->id() || Url::sanitize( $home_url ) !== $site_entity->url() ) {
			return null;
		}

		return $expected;
	}

	/**
	 * The "@type" of the article node of the page, or null when the page has none: only the first page of a public standard post
	 * (the singular context of a post, with the article flag, on page one) has one. The chosen type is used when there is one
	 * ("none" gives no article), a standard post that chose nothing is a BlogPosting, and nothing chosen for any other page is
	 * ever looked at.
	 *
	 * @param Context     $context The context of the request.
	 * @param Choice|null $choice  What the owner of the page chose, or null.
	 */
	private static function article_type( Context $context, ?Choice $choice ): ?string {
		if ( Context::SINGULAR !== $context->type || 'post' !== $context->subtype || ! $context->article || 1 !== $context->page ) {
			return null;
		}

		if ( null === $choice || null === $choice->article ) {
			return self::DEFAULT_ARTICLE;
		}

		return 'none' === $choice->article ? null : $choice->article;
	}

	/**
	 * Whether the page may carry a breadcrumb trail: a context that has one, the first page, and the owner of the page did not
	 * switch it off.
	 *
	 * @param Context     $context The context of the request.
	 * @param Choice|null $choice  What the owner of the page chose, or null.
	 */
	private static function has_trail( Context $context, ?Choice $choice ): bool {
		return in_array( $context->type, self::TRAIL_CONTEXTS, true ) && 1 === $context->page && ( null === $choice || $choice->breadcrumb );
	}

	/**
	 * The result of a page without a graph.
	 *
	 * @param string $code The fixed code of the refusal.
	 * @return array{nodes: array<int, array<string, mixed>>, diagnostics: string[]}
	 */
	private static function refused( string $code ): array {
		return array(
			'nodes'       => array(),
			'diagnostics' => array( $code ),
		);
	}
}
