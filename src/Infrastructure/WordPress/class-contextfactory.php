<?php
/**
 * Builder of the request context from the WordPress main query.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress;

use DateTimeZone;
use MagneroSEO\Domain\Context;
use MagneroSEO\Domain\Multilingual\Identity;
use MagneroSEO\Domain\Multilingual\Snapshot;
use MagneroSEO\Domain\PageDefaults;
use MagneroSEO\Domain\Settings;
use MagneroSEO\Domain\Text;
use MagneroSEO\Domain\Url;
use MagneroSEO\Infrastructure\WordPress\Compatibility\AmpBridge;
use MagneroSEO\Infrastructure\WordPress\Compatibility\BbPressPublication;
use MagneroSEO\Infrastructure\WordPress\Compatibility\BbPressVisibility;
use MagneroSEO\Infrastructure\WordPress\Compatibility\BuddyPress\Frame as BuddyPressFrame;
use MagneroSEO\Infrastructure\WordPress\Compatibility\BuddyPress\Projection as BuddyPressProjection;
use MagneroSEO\Infrastructure\WordPress\Compatibility\BuddyPress\Request as BuddyPressRequest;
use MagneroSEO\Infrastructure\WordPress\Compatibility\WebStories\Request as WebStoriesRequest;
use MagneroSEO\Infrastructure\WordPress\CustomFields\Provider;
use MagneroSEO\Infrastructure\WordPress\Multilingual\ContextLanguage;
use MagneroSEO\Infrastructure\WordPress\Multilingual\QueryFrame;
use Throwable;
use WeakMap;
use WP_Post;
use WP_Post_Type;
use WP_Query;
use WP_Term;
use WP_User;

/**
 * Describes the main query as a Context. This is the only place that reads WordPress conditional tags
 * and decides what may be exposed: nothing taken from the body, the author or the images of content that
 * is not public ever enters a Context. For the social images it only collects candidates (the featured image's
 * attachment ID and the first images of the body, see ContentImages) and only when the social module is on; the media
 * library decides what is usable (see MediaCatalog and SocialImage). For an author archive it only reports the facts the
 * resolver needs to decide whether the archive may be indexed (see AuthorEligibility); a query is made only when that can
 * matter.
 *
 * It is the only reader of the main query: what it takes from it (the page, its label, the URL of the page, the post
 * types of an author archive) it passes on as explicit inputs to the builders of ObjectContexts, which build the context
 * of a post, a term or an author from the objects themselves and are shared with every output that describes a stored
 * object without being the page of the main query.
 *
 * The optional defaults of the pages (PageDefaults: today the shop's cart, checkout and account pages) are asked by the ID of the
 * post only, never by a query flag, and put on the context of a singular page, so that the head and the sitemaps decide with the
 * same fact. Without them (null) nothing is asked and every context is what it always was.
 *
 * The plain text values of the ACF fields that the site mapped to template variables come from the one explicit reader it is given (CustomFields\Provider), for a
 * singular page only and only for public content; without it (null) the context carries none and no ACF function is called. The values of a page are never part
 * of cache_inputs(): a caller that keeps a result made with them must not reuse it while the mapping is on (see HeadOutput::resolution()).
 *
 * A BuddyPress page (a directory, a member, a group or a single activity item) is a COMMUNITY context, made before every native query branch except the excluded requests and a real error page (feed, embed, robots, trackback and
 * 404 keep their own contexts): the captured route (BuddyPress\Request) claims it, so a backing page, the posts page or the front page never speaks for it, and an unknown route is the generic restricted context, never
 * the metadata of a stored post. The context is public only when BuddyPress\Projection proved an anonymous visitor may see that very page (it reads the text and the address only after the anonymous proof and checks the proof
 * again afterwards) and the site is public; every other community context is the generic restricted one (no title, summary or address). No post, term or language reader is asked about the backing page. A community
 * context is never part of a resolution cache (cache_inputs() gives no scalar for it), so every operation builds it again; only the prepared PUBLIC projection may be reused inside one active wp_head generation, behind a fresh
 * Projection::stands() on every hit (see projection()); outside a head every call reads fresh. Without BuddyPress (no buddypress() function) nothing here changes.
 * community_proof() is the boundary check of a community context at an output boundary: it needs no second projection, only the frame identity it was made under and a fresh anonymous visibility read.
 */
final class ContextFactory {

	/**
	 * Longest automatic summary (an excerpt or a term description used for {excerpt}), in characters.
	 */
	private const SUMMARY_LENGTH = ObjectContexts::SUMMARY_LENGTH;

	/**
	 * The projection (the internal frame identity and the safe typed snapshot of the address, page, filter and default component) each community context was made from, by the very context object, so that it is
	 * released with the context. Never output, logged or sent out; only community_proof() uses it, to check the context again at an output boundary.
	 *
	 * @var WeakMap<Context, BuddyPressProjection>
	 */
	private WeakMap $community_tokens;

	/**
	 * The one public projection kept during an active wp_head generation (see projection()), or null. Instance memory only, never persistent, never output; it holds no permission verdict.
	 *
	 * @var array{generation: int, identity: string, page: BuddyPressProjection}|null
	 */
	private ?array $head_candidate = null;

	/**
	 * Creates the factory. Nothing is read here.
	 *
	 * @param PageDefaults|null    $defaults The defaults of single pages that optional modules know, null for none.
	 * @param Provider|null        $custom   The reader of the mapped ACF fields, null for none.
	 * @param ContextLanguage|null $language The reader of the language of an object, null for none: then no language is asked and every context is what it always was.
	 */
	public function __construct(
		private readonly ?PageDefaults $defaults = null,
		private readonly ?Provider $custom = null,
		private readonly ?ContextLanguage $language = null,
	) {
		$this->community_tokens = new WeakMap();
	}

	/**
	 * Describes the main query as a context.
	 *
	 * The locale of a post or a term page is the one a multilingual provider named for that very object (see ContextLanguage), taken once, in one Snapshot, for the whole operation. A caller that
	 * already holds the snapshot of its operation (the head output, which also keys its cache with it) passes it with $snapshot_provided set: it is used as it is, a null one included (the layer was
	 * not active when it was taken), and the language is never asked again. Only a call that gives no snapshot at all takes its own, once, when a language reader was given.
	 *
	 * A caller that holds the whole frame of its operation (see language_frame()) gives it as well: the context of a post, a term or the posts page is then made from the very stored object the
	 * language was asked for, never from another read of the store, and the frame's snapshot is the one used (the snapshot argument is not looked at). A frame that does not fit the page (it holds no
	 * object of the kind this page needs) makes the context of that page "other": nothing is described from an object the language was not asked for.
	 *
	 * @param Settings        $settings          Site wide settings.
	 * @param Snapshot|null   $snapshot          The snapshot of the operation, null for none.
	 * @param bool            $snapshot_provided Whether the caller settled the snapshot (null included): then nothing is asked here.
	 * @param QueryFrame|null $frame             The frame of the operation, null for none.
	 */
	public function from_main_query( Settings $settings, ?Snapshot $snapshot = null, bool $snapshot_provided = false, ?QueryFrame $frame = null ): Context {
		if ( is_feed() || is_embed() || is_robots() || is_trackback() ) {
			$this->head_candidate = null;

			return new Context( Context::OTHER );
		}

		if ( null === $frame && ! $snapshot_provided && null === $snapshot ) {
			global $wp_query;

			$frame = $wp_query instanceof WP_Query ? $this->language_frame( $wp_query ) : null;
		}

		if ( null !== $frame ) {
			$snapshot = $frame->snapshot;
		}

		$common = array(
			'site_title'  => Text::from_html( (string) get_bloginfo( 'name' ) ),
			'locale'      => get_locale(),
			'site_public' => $this->site_public(),
		);

		if ( is_404() ) {
			$this->head_candidate = null;

			return new Context(
				...$common,
				type: Context::NOT_FOUND,
				title: Text::from_html( __( 'Page not found', 'magnero-seo' ) ),
			);
		}

		// A BuddyPress page claims its route before the search, posts page, front page and singular branches below (its backing page must never speak for it); a real error page above stays an error page.
		$community = $this->community( $common );

		if ( null !== $community ) {
			return $community;
		}

		if ( is_search() ) {
			return $this->search( $common );
		}

		if ( is_front_page() && is_home() ) {
			$paged = $this->paged();

			return new Context(
				...$common,
				type: Context::HOME,
				title: $common['site_title'],
				excerpt: Text::truncate( Text::from_html( (string) get_bloginfo( 'description' ) ), self::SUMMARY_LENGTH ),
				page: $paged,
				page_text: $this->page_text( $paged ),
				url: $this->paged_url( home_url( '/' ), $paged ),
			);
		}

		if ( is_home() ) {
			$posts_page = null === $frame ? get_post( (int) get_option( 'page_for_posts' ) ) : $frame->subject;

			if ( $posts_page instanceof WP_Post ) {
				$paged = $this->paged();

				return $this->singular( $posts_page, $settings, $this->localized( $common, $snapshot ), $paged, $this->paged_url( (string) get_permalink( $posts_page ), $paged ) );
			}

			return new Context( ...$common, type: Context::OTHER );
		}

		if ( is_singular() ) {
			$post = null === $frame ? $this->current_post( get_queried_object() ) : $this->framed_post( $frame, get_queried_object() );

			if ( null === $post ) {
				return new Context( ...$common, type: Context::OTHER );
			}

			return $this->singular( $post, $settings, $this->localized( $common, $snapshot ), max( 1, (int) get_query_var( 'page' ) ), null );
		}

		if ( is_category() || is_tag() || is_tax() ) {
			$term = null === $frame ? $this->current_term( get_queried_object() ) : ( $frame->subject instanceof WP_Term ? $frame->subject : null );

			return null !== $term ? $this->term( $term, $this->localized( $common, $snapshot ) ) : new Context( ...$common, type: Context::OTHER );
		}

		if ( is_post_type_archive() ) {
			$post_type = get_queried_object();

			return $post_type instanceof WP_Post_Type ? $this->post_type_archive( $post_type, $common ) : new Context( ...$common, type: Context::OTHER );
		}

		if ( is_author() ) {
			$author = $this->current_user( get_queried_object() );

			return null !== $author ? $this->author( $author, $settings, $common ) : new Context( ...$common, type: Context::OTHER );
		}

		if ( is_date() ) {
			return $this->date( $common );
		}

		return new Context( ...$common, type: Context::OTHER );
	}

	/**
	 * Everything besides the stored settings and the object's Magnero SEO row that decides what from_main_query()
	 * returns, as one flat list: the blog and locale, the site level options and filtered values it reads, the
	 * query (type flags, queried object, paging, search text, and for an author archive the viewable post types it
	 * lists), the signature of the page defaults of the optional modules (a changed shop preference or shop page moves it),
	 * for a bbPress object the live answer of its forum and group visibility (BbPressVisibility::signature(), absent otherwise),
	 * for a bbPress topic whose status is not "publish" the live answer of BbPressPublication::signature() (absent otherwise),
	 * with the official AMP plugin present the token of its request state (AmpBridge::request_token(), absent otherwise),
	 * with the Web Stories plugin present the token of its request state (WebStories\Request::token(), absent otherwise)
	 * and the native generations of posts, terms and users, which WordPress moves on every post, term, user and meta write
	 * (the "last_changed" of a cache group; see wp_cache_get_last_changed(), clean_post_cache() and clean_term_cache()). A
	 * result computed from this list is current for as long as the list is unchanged. Keep it in step with what
	 * from_main_query() reads.
	 *
	 * The site level inputs are options and cache entries that are normally already loaded, and it never moves a
	 * generation. For a bbPress object the live forum and group answer (BbPressVisibility) calls bbPress, BuddyPress and
	 * WordPress functions, which can perform their normal vendor reads (other posts, post meta, groups) when the object cache
	 * misses; no bound on the number of database queries is claimed for that part, and this method makes no query of its own
	 * and changes no stored value. A value that is not a scalar (a filter returned something odd) is passed on
	 * as it is: the caller refuses to cache on it.
	 *
	 * @param WP_Query $query The main query.
	 * @return array<string, mixed> Inputs keyed by name.
	 */
	public function cache_inputs( WP_Query $query ): array {
		global $wp_rewrite;

		$object = $query->get_queried_object();

		if ( $object instanceof WP_Post || $object instanceof WP_User ) {
			$kind = $object instanceof WP_Post ? 'post' : 'user';
			$id   = (int) $object->ID;
		} elseif ( $object instanceof WP_Term ) {
			$kind = 'term:' . $object->taxonomy;
			$id   = (int) $object->term_id;
		} elseif ( $object instanceof WP_Post_Type ) {
			$kind = 'type:' . $object->name;
			$id   = 0;
		} else {
			$kind = '';
			$id   = 0;
		}

		// One character per condition from_main_query() branches on (and the preview check of current_post()).
		$flags = '';

		foreach ( array( $query->is_feed(), $query->is_embed(), $query->is_robots(), $query->is_trackback(), $query->is_404(), $query->is_search(), $query->is_front_page(), $query->is_home(), $query->is_singular(), $query->is_category(), $query->is_tag(), $query->is_tax(), $query->is_post_type_archive(), $query->is_author(), $query->is_date(), $query->is_preview() ) as $flag ) {
			$flags .= $flag ? '1' : '0';
		}

		// The uploads base decides which URLs the media library can tie to an attachment (an "upload_dir" filter may move it).
		$uploads = wp_get_upload_dir();

		// The post types an author archive is judged by: the ones its own query lists that are viewable right now (one text, so
		// a changed query, or a type registered or made viewable or not later in the same request, changes the signature).
		$author_type = $query->is_author() ? implode( ',', AuthorEligibility::types( $query->get( 'post_type' ) ) ) : '';

		$inputs = array(
			'blog'        => get_current_blog_id(),
			'locale'      => get_locale(),
			'ui_locale'   => determine_locale(),
			'site_name'   => get_bloginfo( 'name' ),
			'tagline'     => get_bloginfo( 'description' ),
			'public'      => $this->site_public(),
			'home'        => home_url( '/' ),
			'posts_page'  => (int) get_option( 'page_for_posts' ),
			'date_format' => get_option( 'date_format' ),
			'permalinks'  => get_option( 'permalink_structure' ),
			'uploads'     => $uploads['baseurl'],
			'pretty'      => (bool) $wp_rewrite->using_permalinks(),
			'trailing'    => (bool) $wp_rewrite->use_trailing_slashes,
			'page_base'   => (string) $wp_rewrite->pagination_base,
			'flags'       => $flags,
			'object_kind' => $kind,
			'object_id'   => $id,
			'author_type' => $author_type,
			'defaults'    => null === $this->defaults ? '' : $this->defaults->signature(),
			'paged'       => $query->get( 'paged' ),
			'page'        => $query->get( 'page' ),
			'cpage'       => $query->get( 'cpage' ),
			'year'        => $query->get( 'year' ),
			'month'       => $query->get( 'monthnum' ),
			'day'         => $query->get( 'day' ),
			'search'      => $query->get( 's' ),
			'posts_gen'   => wp_cache_get_last_changed( 'posts' ),
			'terms_gen'   => wp_cache_get_last_changed( 'terms' ),
			'users_gen'   => wp_cache_get_last_changed( 'users' ),
		);

		// A bbPress forum, topic or reply is judged by its forums and groups as they are right now, which a forum or group write of this very
		// request can change without moving the generation of the post itself. The key exists only while that judgment applies, so a site
		// without bbPress (and every other object) keeps exactly the inputs it always had.
		$bbpress = $object instanceof WP_Post ? BbPressVisibility::signature( $object ) : '';

		if ( '' !== $bbpress ) {
			$inputs['bbpress'] = $bbpress;
		}

		// The closed status of a topic is a public publication only while bbPress names it and WordPress registers it public: that live answer is part of the
		// signature, so a registration changed in this request cannot leave a result made under the other answer. The key exists only for a topic whose status is not "publish",
		// and the status is read only for a post of the topic type of an installed bbPress: no other post, and no post of a site without bbPress, costs that read.
		$publication = $object instanceof WP_Post ? BbPressPublication::topic_signature( $object, self::status_of( ... ) ) : '';

		if ( '' !== $publication ) {
			$inputs['bbpress_publication'] = $publication;
		}

		// The state of the official AMP plugin (its Reader pages are described through the bridge, not the main head output), asked read-only: absent plugin
		// means no key at all, so such a site keeps exactly its old inputs. A present plugin gives one scalar token (pending, idle, or the AMP answer with the mode and
		// the version, "false" included); an answer that cannot be told is an array, which no cache signature accepts, so nothing is cached for that request.
		$amp = AmpBridge::request_token();

		if ( 'absent' !== $amp ) {
			$inputs['amp'] = $amp;
		}

		// The state of the Web Stories plugin (a story is described through its own DOM stages, and a revision or a preview of it is not the public story), asked read-only: no plugin means no key at all,
		// so such a site keeps exactly its old inputs. A present plugin gives one scalar token (pending, idle for every page that is not a story, or the story's version, blog, ID, mode, status and
		// protection); a story that cannot be told is an array, which no cache signature accepts, so nothing is cached for that request. The token never calls the projection.
		$stories = WebStoriesRequest::token();

		if ( 'absent' !== $stories ) {
			$inputs['webstories'] = $stories;
		}

		// The BuddyPress route (a virtual page the main query only stands in for with a backing page). Without BuddyPress there is no key at all, so such a site keeps exactly its old inputs. A request that BuddyPress says is
		// not one of its pages is one scalar (its idle token, with the blog), which keeps every native page cacheable as before. A community, unknown or not yet told route is an array, which no cache signature accepts, so nothing
		// is cached for it: the privacy, text and address of such a page are inputs no scalar covers.
		$buddypress = BuddyPressRequest::capture();

		if ( ! $buddypress->is_absent() ) {
			$token                = $buddypress->cache_token();
			$inputs['buddypress'] = $buddypress->is_idle() && null !== $token ? $token : array();
		}

		return $inputs;
	}

	/**
	 * The community context of the request, or null when the request is not a BuddyPress page that claims its route (BuddyPress absent, or not one of its pages: native behavior is unchanged then).
	 *
	 * A route that is not told yet (pending: WordPress or BuddyPress have not finished parsing it) describes nothing ("other"): it can never authorize output. A claimed route (a told community one or an unknown one) is
	 * public only when the site is public and BuddyPress\Projection proved the very page public; a private site reads nothing of the page. Anything else is the generic restricted context: no title, summary or address, noindex
	 * and nofollow by the shared indexing policy, no graph. The frame identity the context was made under is kept (internally) for community_proof().
	 *
	 * @param array{site_title: string, locale: string, site_public: bool} $common Values every context shares: site title, locale and site visibility.
	 */
	private function community( array $common ): ?Context {
		$frame = BuddyPressRequest::capture();

		if ( $frame->is_pending() ) {
			$this->head_candidate = null;

			return new Context( ...$common, type: Context::OTHER );
		}

		if ( ! $frame->claims_route() ) {
			$this->head_candidate = null;

			return null;
		}

		// A private site reads nothing of the page; the generic projection only keeps the identity of the route.
		if ( ! $common['site_public'] ) {
			$this->head_candidate = null;
			$page                 = BuddyPressProjection::withheld( $frame );
		} else {
			$page = $this->projection( $frame );
		}

		if ( $page->is_public() ) {
			$context = new Context(
				...$common,
				type: Context::COMMUNITY,
				subtype: $page->subtype(),
				title: $page->title(),
				excerpt: $page->excerpt(),
				page: $page->page(),
				page_text: $this->page_text( $page->page() ),
				url: $page->url(),
				page_noindex: $page->noindex(),
			);
		} else {
			$context = new Context(
				...$common,
				type: Context::COMMUNITY,
				subtype: Context::COMMUNITY_RESTRICTED,
				status: 'private',
				access_restricted: true,
			);
		}

		if ( null !== $page->identity() ) {
			$this->community_tokens[ $context ] = $page;
		}

		return $context;
	}

	/**
	 * The projection of a claimed route on a public site: the prepared public one of this very head generation when it still stands, else a fresh read.
	 *
	 * Reuse is bounded: at most one PUBLIC projection is kept, in this instance only, and only while a real wp_head action is active (doing_action() strictly true and did_action() a strictly positive int, which is
	 * the generation: a nested or a new head has another number even when the call stack returns to the same outer hook). A candidate is used only when its generation equals the one read now and its frame identity equals the
	 * identity of the frame just captured, and on EVERY hit Projection::stands() runs again (fresh capture, route, type, address, page, filter, default component, blog and a fresh anonymous visibility read); the
	 * generation is read once more after that callback producing proof. Any difference, failure or missing or wrongly shaped probe discards the candidate and takes the fresh Projection::read() path; there is no stale
	 * fallback. A generic, restricted, unavailable or unknown projection is never kept (a denial is never cached), no permission verdict is kept, and outside a head every call reads fresh. What may stay the same within one
	 * generation is only the prepared public text (title, summary, address): a display name or label that changes during that generation shows from the next one. The context made from it takes the current common
	 * fields and page text, is bound to the projection in the WeakMap, and still gets every output boundary proof.
	 *
	 * @param BuddyPressFrame $frame The captured claimed frame.
	 */
	private function projection( BuddyPressFrame $frame ): BuddyPressProjection {
		$generation = self::head_generation();
		$candidate  = $this->head_candidate;

		$this->head_candidate = null;

		if ( null !== $generation && null !== $candidate && $candidate['generation'] === $generation && $candidate['identity'] === $frame->cache_token() && $candidate['page']->stands() && self::head_generation() === $generation ) {
			$this->head_candidate = $candidate;

			return $candidate['page'];
		}

		$page = BuddyPressProjection::read( $frame );

		if ( null !== $generation && $page->is_public() && null !== $page->identity() && self::head_generation() === $generation ) {
			$this->head_candidate = array(
				'generation' => $generation,
				'identity'   => $page->identity(),
				'page'       => $page,
			);
		}

		return $page;
	}

	/**
	 * The number of the wp_head action that is running now, or null when none is (or when the probes answer a wrong shape): doing_action( 'wp_head' ) must be a real true and did_action( 'wp_head' ) a positive int.
	 */
	private static function head_generation(): ?int {
		if ( ! function_exists( 'doing_action' ) || ! function_exists( 'did_action' ) ) {
			return null;
		}

		try {
			if ( true !== doing_action( 'wp_head' ) ) {
				return null;
			}

			$count = did_action( 'wp_head' );
		} catch ( Throwable ) {
			return null;
		}

		return is_int( $count ) && $count > 0 ? $count : null;
	}

	/**
	 * The boundary check of a context at an output boundary, after code that is not ours ran (the wp_robots filters, the composition of a graph): the empty text for a context that is not a community one (nothing to prove),
	 * the frame identity (an internal text, never output) when the community context still stands, null when it does not.
	 *
	 * It needs no second projection and reads no text. The context must be one this factory made. A PUBLIC context is checked by the projection it was made from (Projection::stands(): the identity of a fresh capture,
	 * then the safe typed state its tags rest on, the member's default component pair, the page one address, the typed page, the filtered state and the address of that page, and only then a fresh public
	 * VisibilityReader read), so a callback that made the page private, moved the route, changed the page or the filter, or changed the address never releases the old text or canonical. The generic restricted context has no
	 * text to release, so only the identity is compared. An unknown route has no identity and is never proven. This is a boundary check, not atomicity or a rollback of what a third party callback did.
	 *
	 * @param Context $context A context this factory made.
	 */
	public function community_proof( Context $context ): ?string {
		if ( Context::COMMUNITY !== $context->type ) {
			return '';
		}

		if ( ! isset( $this->community_tokens[ $context ] ) ) {
			return null;
		}

		$page  = $this->community_tokens[ $context ];
		$token = $page->identity();

		if ( null === $token ) {
			return null;
		}

		if ( ! $context->is_restricted() ) {
			return $page->stands() ? $token : null;
		}

		$fresh = BuddyPressRequest::capture();

		return $fresh->is_community() && $fresh->cache_token() === $token ? $token : null;
	}

	/**
	 * The effective status of a post as WordPress reports it, the stored column when WordPress gives no text.
	 *
	 * @param WP_Post $post A post.
	 */
	private static function status_of( WP_Post $post ): string {
		$status = get_post_status( $post );

		return is_string( $status ) ? $status : (string) $post->post_status;
	}

	/**
	 * The stored post a queried post stands for. The object a query holds can predate a save made later in the
	 * same request, so the current one is read through WordPress's post cache (a fresh copy: the query object and
	 * the cached row are never changed). A preview shows the autosaved title, excerpt and body that its query
	 * object carries, so those three come from the query object; everything that decides what may be exposed
	 * (status, password, type, author, whether the post still exists) is always the stored, current state.
	 *
	 * @param mixed $queried What get_queried_object() returned.
	 * @return WP_Post|null Null when it is not a post or the post is gone.
	 */
	private function current_post( mixed $queried ): ?WP_Post {
		$post = $this->stored_post( $queried );

		return null === $post ? null : $this->previewed( $post, $queried );
	}

	/**
	 * The post of a frame, as a copy of the object the language was asked for (with the preview fields of the query put on the copy, see current_post()), or null when the frame holds no post.
	 *
	 * @param QueryFrame $frame   The frame of the operation.
	 * @param mixed      $queried What get_queried_object() returned.
	 */
	private function framed_post( QueryFrame $frame, mixed $queried ): ?WP_Post {
		return $frame->subject instanceof WP_Post ? $this->previewed( clone $frame->subject, $queried ) : null;
	}

	/**
	 * The post with the title, excerpt and body of the query object put on it when the page is a preview (see current_post()).
	 *
	 * @param WP_Post $post    The stored post (a copy that may be changed).
	 * @param mixed   $queried What get_queried_object() returned.
	 */
	private function previewed( WP_Post $post, mixed $queried ): WP_Post {
		if ( $queried instanceof WP_Post && is_preview() ) {
			$post->post_title   = $queried->post_title;
			$post->post_excerpt = $queried->post_excerpt;
			$post->post_content = $queried->post_content;
		}

		return $post;
	}

	/**
	 * The stored post a queried post stands for, as WordPress's post cache holds it now, with nothing of the query object put on it. The language of a page is asked
	 * for this object (the same one the context is built from), never for the raw one of the query.
	 *
	 * @param mixed $queried What get_queried_object() returned.
	 * @return WP_Post|null Null when it is not a post or the post is gone.
	 */
	private function stored_post( mixed $queried ): ?WP_Post {
		if ( ! $queried instanceof WP_Post ) {
			return null;
		}

		$post = get_post( (int) $queried->ID );

		// The post must be the one that was asked for: a store that hands out another post for an ID is no post for it.
		return $post instanceof WP_Post && (int) $post->ID === (int) $queried->ID ? $post : null;
	}

	/**
	 * The frame of the language of the page a query describes, made once for one operation: the snapshot and the stored object it was asked for (see QueryFrame), or null when no language reader was
	 * given or the layer is not active (nothing else is read then: no post, no term, no provider). The object is read through the WordPress cache, and the one the frame ends with is the one the
	 * context is made from when the frame is given back to from_main_query(): the post of the posts page, the stored post of a singular page, the stored term of a term archive, and none for the
	 * archives. The raw queried object is never given to a provider, so an ID or a term taxonomy ID that the query held and the store no longer agrees with never reaches one. A page the context does
	 * not describe (a feed, an embed, a robots file, a trackback, an object that is gone) asks no language at all and has the unlocalized snapshot.
	 *
	 * A language is not a permission, and a provider can run code of other plugins while it is asked. So when a provider was asked about an object, the object is read a second time as soon as it
	 * answered (two bounded reads of the store for an object whose language was asked, none for the others), by the identifiers noted before the question, and what decides what may be exposed (the
	 * identity, the type, the status, the protection by a password, for a term the three identifiers) is compared with what it was when the question was put (scalars noted before, never the object
	 * that was held, which a hook could have changed in place). The frame carries a copy of the object of that second read, and:
	 *  - the object read is not the one that was named (another post ID, another term ID or taxonomy) or is gone: the page is not described (the context is "other"), whatever else the store holds;
	 *  - nothing that decides what may be exposed changed: the language and the object belong together, as they were asked;
	 *  - the object became restricted: the restricted snapshot, so the page is the restricted baseline (no row of the object is read, no language is applied) and it is kept under the key of a
	 *    restricted page;
	 *  - anything else changed: the locale of the site and no cache (the unresolved snapshot of the same provider), from the object as it is now. The provider is never asked again.
	 * The cost is that second bounded read of the store (the WordPress object cache) for an object whose language was asked.
	 *
	 * @param WP_Query $query The main query.
	 */
	public function language_frame( WP_Query $query ): ?QueryFrame {
		if ( null === $this->language || ! $this->language->active() ) {
			return null;
		}

		$target = $this->language_target( $query );

		if ( false === $target ) {
			return new QueryFrame( Snapshot::unlocalized(), false );
		}

		$basis    = null === $target ? null : self::basis_of( $target );
		$snapshot = $this->language->snapshot_for_request_object( $target );

		// The layer went inactive between the probe and the answer: the operation has no language.
		if ( null === $snapshot ) {
			return null;
		}

		// No object, or an object nobody was asked about (restricted): nothing was asked that could change under the question.
		if ( null === $target || $snapshot->is_restricted() ) {
			return new QueryFrame( $snapshot, null === $target ? null : clone $target );
		}

		// The object is looked up again by the identifiers noted before the question, never by the ones the (mutable) object holds now, and it must still be that very object.
		$after = null === $basis ? null : $this->stored_again( $basis );

		if ( null === $after || ! self::is_identity_of( $after, $basis ) ) {
			return new QueryFrame( Snapshot::unlocalized(), false );
		}

		if ( self::basis_of( $after ) === $basis ) {
			return new QueryFrame( $snapshot, clone $after );
		}

		if ( $after instanceof WP_Post && ObjectFacts::visibility( $after )['restricted'] ) {
			return new QueryFrame( Snapshot::restricted(), clone $after );
		}

		$asked = $snapshot->object_identity();

		return new QueryFrame( null === $asked ? Snapshot::unlocalized() : Snapshot::of_object( Identity::unresolved( $asked->provider ) ), clone $after );
	}

	/**
	 * What decides what may be exposed about a stored object, as plain values: for a post the ID, the type, the status and whether a password protects it; for a term the three identifiers.
	 *
	 * @param WP_Post|WP_Term $object_of The stored object.
	 * @return array<string, bool|int|string>
	 */
	private static function basis_of( WP_Post|WP_Term $object_of ): array {
		if ( $object_of instanceof WP_Post ) {
			$visibility = ObjectFacts::facts( $object_of );

			return array(
				'kind'        => 'post',
				'id'          => (int) $object_of->ID,
				'type'        => (string) $object_of->post_type,
				'status'      => $visibility['status'],
				'protected'   => $visibility['protected'],
				'access'      => $visibility['access_restricted'],
				'publication' => $visibility['publication'],
			);
		}

		return array(
			'kind'     => 'term',
			'id'       => (int) $object_of->term_id,
			'tax_id'   => (int) $object_of->term_taxonomy_id,
			'taxonomy' => (string) $object_of->taxonomy,
		);
	}

	/**
	 * The stored object read once more by the identifiers noted before (see basis_of()), through the WordPress cache. Null when it is gone.
	 *
	 * @param array<string, bool|int|string> $basis What basis_of() noted.
	 */
	private function stored_again( array $basis ): WP_Post|WP_Term|null {
		if ( 'post' === $basis['kind'] ) {
			$post = get_post( (int) $basis['id'] );

			return $post instanceof WP_Post ? $post : null;
		}

		$term = get_term( (int) $basis['id'], (string) $basis['taxonomy'] );

		return $term instanceof WP_Term ? $term : null;
	}

	/**
	 * Whether an object read from the store is the very object that the identifiers noted before name: the same kind, the same post ID, or the same term ID and taxonomy (the term taxonomy ID is not
	 * an identity: it can change for the same term). Whatever else it is, it is another object and is never described in its place.
	 *
	 * @param WP_Post|WP_Term                $object_of The object that was read.
	 * @param array<string, bool|int|string> $basis     What basis_of() noted.
	 */
	private static function is_identity_of( WP_Post|WP_Term $object_of, array $basis ): bool {
		if ( $object_of instanceof WP_Post ) {
			return 'post' === $basis['kind'] && (int) $object_of->ID === $basis['id'];
		}

		return 'term' === $basis['kind'] && (int) $object_of->term_id === $basis['id'] && (string) $object_of->taxonomy === $basis['taxonomy'];
	}

	/**
	 * The snapshot of a frame (see language_frame()), null when there is none.
	 *
	 * @param WP_Query $query The main query.
	 */
	public function language_snapshot( WP_Query $query ): ?Snapshot {
		return $this->language_frame( $query )?->snapshot;
	}

	/**
	 * The stored object a language is asked for, in the order from_main_query() chooses its page: null when the page has no object (the language of the request alone is read), false when the page
	 * is not described at all (no language is asked).
	 *
	 * @param WP_Query $query The main query.
	 */
	private function language_target( WP_Query $query ): WP_Post|WP_Term|null|false {
		if ( $query->is_feed() || $query->is_embed() || $query->is_robots() || $query->is_trackback() ) {
			return false;
		}

		if ( $query->is_404() || $query->is_search() || ( $query->is_front_page() && $query->is_home() ) ) {
			return null;
		}

		// A BuddyPress page has no stored object: the language of the request alone is read, never the language of its backing page (an unrelated post).
		if ( BuddyPressRequest::capture()->claims_route() ) {
			return null;
		}

		if ( $query->is_home() ) {
			$posts_page_id = (int) get_option( 'page_for_posts' );
			$posts_page    = get_post( $posts_page_id );

			return $posts_page instanceof WP_Post && (int) $posts_page->ID === $posts_page_id ? $posts_page : false;
		}

		if ( $query->is_singular() ) {
			return $this->stored_post( $query->get_queried_object() ) ?? false;
		}

		if ( $query->is_category() || $query->is_tag() || $query->is_tax() ) {
			return $this->current_term( $query->get_queried_object() ) ?? false;
		}

		if ( $query->is_post_type_archive() ) {
			return $query->get_queried_object() instanceof WP_Post_Type ? null : false;
		}

		if ( $query->is_author() ) {
			return null !== $this->current_user( $query->get_queried_object() ) ? null : false;
		}

		return $query->is_date() ? null : false;
	}

	/**
	 * The common values with the locale of the snapshot (the authoritative locale of a resolved object, else the one given). Without a snapshot they are as they are.
	 *
	 * @param array{site_title: string, locale: string, site_public: bool} $common   Values every context shares: site title, locale and site visibility.
	 * @param Snapshot|null                                                $snapshot The snapshot of the operation, null for none.
	 * @return array{site_title: string, locale: string, site_public: bool}
	 */
	private function localized( array $common, ?Snapshot $snapshot ): array {
		if ( null !== $snapshot ) {
			$common['locale'] = $snapshot->locale( $common['locale'] );
		}

		return $common;
	}

	/**
	 * The stored term a queried term stands for, read through WordPress's term cache (see current_post()).
	 *
	 * @param mixed $queried What get_queried_object() returned.
	 * @return WP_Term|null Null when it is not a term or the term is gone.
	 */
	private function current_term( mixed $queried ): ?WP_Term {
		if ( ! $queried instanceof WP_Term ) {
			return null;
		}

		$term = get_term( (int) $queried->term_id, (string) $queried->taxonomy );

		// The term must be the one that was asked for (the term taxonomy ID is the store's to say, it may differ from the one the query held).
		return $term instanceof WP_Term && (int) $term->term_id === (int) $queried->term_id && (string) $term->taxonomy === (string) $queried->taxonomy ? $term : null;
	}

	/**
	 * The stored user a queried author stands for, read through WordPress's user cache (see current_post()).
	 *
	 * @param mixed $queried What get_queried_object() returned.
	 * @return WP_User|null Null when it is not a user or the user is gone.
	 */
	private function current_user( mixed $queried ): ?WP_User {
		if ( ! $queried instanceof WP_User ) {
			return null;
		}

		$user = get_userdata( (int) $queried->ID );

		return $user instanceof WP_User ? $user : null;
	}

	/**
	 * The context of a singular post or page, as the main query describes it.
	 *
	 * @param WP_Post                                                      $post         The queried post.
	 * @param Settings                                                     $settings     Site wide settings.
	 * @param array{site_title: string, locale: string, site_public: bool} $common       Values every context shares: site title, locale and site visibility.
	 * @param int                                                          $page         Page of paged content, 1-based.
	 * @param string|null                                                  $url_override URL to use instead of the canonical one, null to derive it.
	 */
	private function singular( WP_Post $post, Settings $settings, array $common, int $page, ?string $url_override ): Context {
		// The derived URL is core's own for the page being queried, with the pagination of the main query: the head wants that.
		return ObjectContexts::singular( $post, $settings, $common, $page, $this->page_text( $page ), $url_override, true, null !== $this->defaults && $this->defaults->noindex( (int) $post->ID ), $this->custom );
	}

	/**
	 * The context the social image policy needs for one stored post: the real status and password of the post, and
	 * (for public posts, social module on) the same featured image and content images candidates the main query
	 * context carries. Nothing else of the post is read. The REST diagnostics ask for it; it never touches the main
	 * query or any global.
	 *
	 * @param WP_Post  $post     The stored post.
	 * @param Settings $settings Site wide settings.
	 */
	public function for_social_images( WP_Post $post, Settings $settings ): Context {
		$visibility = ObjectFacts::facts( $post );
		$images     = $visibility['restricted']
			? array(
				'featured' => 0,
				'content'  => array(),
			)
			: ContentImages::of( $post, $settings );

		return new Context(
			type: Context::SINGULAR,
			subtype: (string) $post->post_type,
			object_id: (int) $post->ID,
			status: $visibility['status'],
			password_protected: $visibility['protected'],
			featured_image_id: $images['featured'],
			content_images: $images['content'],
			access_restricted: $visibility['access_restricted'],
			public_status: $visibility['publication'],
		);
	}

	/**
	 * The context of a term archive.
	 *
	 * @param WP_Term                                                      $term   The queried term.
	 * @param array{site_title: string, locale: string, site_public: bool} $common Values every context shares: site title, locale and site visibility.
	 */
	private function term( WP_Term $term, array $common ): Context {
		$paged = $this->paged();
		$link  = get_term_link( $term );

		return ObjectContexts::term( $term, $common, $paged, $this->page_text( $paged ), is_string( $link ) ? $this->paged_url( $link, $paged ) : null );
	}

	/**
	 * The context of a post type archive.
	 *
	 * @param WP_Post_Type                                                 $post_type The queried post type.
	 * @param array{site_title: string, locale: string, site_public: bool} $common    Values every context shares: site title, locale and site visibility.
	 */
	private function post_type_archive( WP_Post_Type $post_type, array $common ): Context {
		$paged = $this->paged();
		$link  = get_post_type_archive_link( $post_type->name );

		return new Context(
			...$common,
			type: Context::POST_TYPE_ARCHIVE,
			subtype: (string) $post_type->name,
			title: Text::from_html( (string) ( $post_type->labels->name ?? $post_type->label ) ),
			page: $paged,
			page_text: $this->page_text( $paged ),
			url: is_string( $link ) ? $this->paged_url( $link, $paged ) : null,
		);
	}

	/**
	 * The context of an author archive.
	 *
	 * @param WP_User                                                      $user     The queried author.
	 * @param Settings                                                     $settings Site wide settings.
	 * @param array{site_title: string, locale: string, site_public: bool} $common   Values every context shares: site title, locale and site visibility.
	 */
	private function author( WP_User $user, Settings $settings, array $common ): Context {
		$paged = $this->paged();

		// The post types the archive lists are the ones of the main query; the policy sanitizes them (see AuthorEligibility::types()).
		return ObjectContexts::author(
			$user,
			$settings,
			$common,
			$paged,
			$this->page_text( $paged ),
			$this->paged_url( get_author_posts_url( (int) $user->ID, (string) $user->user_nicename ), $paged ),
			get_query_var( 'post_type' )
		);
	}

	/**
	 * The context of a date archive.
	 *
	 * @param array{site_title: string, locale: string, site_public: bool} $common Values every context shares: site title, locale and site visibility.
	 */
	private function date( array $common ): Context {
		$paged = $this->paged();
		$year  = (int) get_query_var( 'year' );
		$month = (int) get_query_var( 'monthnum' );
		$day   = (int) get_query_var( 'day' );
		$utc   = new DateTimeZone( 'UTC' );
		$title = '';
		$link  = null;

		if ( $year > 0 && $month > 0 && $day > 0 ) {
			$title = (string) wp_date( (string) get_option( 'date_format' ), gmmktime( 0, 0, 0, $month, $day, $year ), $utc );
			$link  = get_day_link( $year, $month, $day );
		} elseif ( $year > 0 && $month > 0 ) {
			/* translators: monthly archives date format, see https://www.php.net/manual/datetime.format.php */
			$title = (string) wp_date( _x( 'F Y', 'monthly archives date format', 'magnero-seo' ), gmmktime( 0, 0, 0, $month, 1, $year ), $utc );
			$link  = get_month_link( $year, $month );
		} elseif ( $year > 0 ) {
			/* translators: yearly archives date format, see https://www.php.net/manual/datetime.format.php */
			$title = (string) wp_date( _x( 'Y', 'yearly archives date format', 'magnero-seo' ), gmmktime( 0, 0, 0, 1, 1, $year ), $utc );
			$link  = get_year_link( $year );
		}

		return new Context(
			...$common,
			type: Context::DATE,
			title: Text::from_html( $title ),
			page: $paged,
			page_text: $this->page_text( $paged ),
			url: is_string( $link ) && '' !== $link ? $this->paged_url( $link, $paged ) : null,
		);
	}

	/**
	 * The context of the search results.
	 *
	 * @param array{site_title: string, locale: string, site_public: bool} $common Values every context shares: site title, locale and site visibility.
	 */
	private function search( array $common ): Context {
		$paged = $this->paged();
		$query = Text::from_html( (string) get_search_query( false ) );

		$title = Text::from_html(
			sprintf(
			// translators: %s: search query.
				__( 'Search Results for &#8220;%s&#8221;', 'magnero-seo' ),
				esc_html( $query ),
			)
		);

		return new Context(
			...$common,
			type: Context::SEARCH,
			title: $title,
			page: $paged,
			page_text: $this->page_text( $paged ),
			url: $this->paged_url( get_search_link( $query ), $paged ),
		);
	}

	/**
	 * Site level privacy as WordPress itself reports it: the "discourage search engines" setting. Environment
	 * tooling such as Bedrock's disallow-indexing plugin acts through this same option (pre_option_blog_public),
	 * so reading the option, not a constant, keeps WordPress the single authority.
	 */
	private function site_public(): bool {
		return (bool) get_option( 'blog_public' );
	}

	/**
	 * The current page of an archive, 1-based.
	 */
	private function paged(): int {
		return max( 1, (int) get_query_var( 'paged' ) );
	}

	/**
	 * The human label of a page, empty on page one.
	 *
	 * @param int $page Page number, 1-based.
	 */
	private function page_text( int $page ): string {
		if ( $page <= 1 ) {
			return '';
		}

		return sprintf(
			// translators: %s: page number.
			__( 'Page %s', 'magnero-seo' ),
			$page,
		);
	}

	/**
	 * The URL of one page of an archive, null when there is no base.
	 *
	 * @param string $base URL of page one.
	 * @param int    $page Page number, 1-based.
	 */
	private function paged_url( string $base, int $page ): ?string {
		global $wp_rewrite;

		if ( '' === $base ) {
			return null;
		}

		return Url::paged(
			$base,
			$page,
			(bool) $wp_rewrite->using_permalinks(),
			(bool) $wp_rewrite->use_trailing_slashes,
			(string) $wp_rewrite->pagination_base,
		);
	}
}
