<?php
/**
 * The text before and after the content of an entry of a feed, and the robots header of a feed.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Technical;

use Closure;
use MagneroSEO\Domain\Technical\FeedTemplate;
use MagneroSEO\Domain\Text;
use MagneroSEO\Infrastructure\WordPress\AuthorEligibility;
use MagneroSEO\Infrastructure\WordPress\ObjectFacts;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use Throwable;
use WP_Post;
use WP_User;

/**
 * Two independent choices about feeds, both off by default; with both off (or the module off) nothing is hooked.
 *
 * The text of an entry (FeedTemplate): a short template before and a short template after the content of every entry of an RSS or Atom feed, with six placeholders ({title}, {permalink},
 * {site_title}, {site_url}, {author}, {author_url}). It is added with the filters core made for it: "the_content_feed" (the full content of an entry) and "the_excerpt_rss" (the summary,
 * and only when the site's own setting makes the feed a summary feed: in a full feed the summary of an entry is left as core wrote it). Nothing here renders the content of a post again:
 * the text core already made is returned with the two small pieces of HTML around it, so there is no loop to start. An entry is decorated only when the post of the entry is published, has no
 * password and is of a type that can be viewed; every other entry, a comment feed and every request that is not a feed come back exactly as they came, and so does everything when the
 * template is empty. The author is the PUBLIC display name only (never an e-mail address or another field of the user), and the address of the page of the author is given only when
 * that page is one the site offers to search engines under the shared author policy (AuthorEligibility), else it is empty; no address is ever made up.
 *
 * The robots header of a feed: when the owner chose "noindex", a feed response carries its own general header X-Robots-Tag: noindex. It is ADDED (the header function is told not to replace),
 * always and without reading what other sources sent (a header scoped to one crawler, such as "googlebot: noindex", is not a general one, so it is never taken for it; a general one is only
 * repeated, which does no harm), never written into the XML or the body, and never sent when the headers are already sent or the request is not a feed. Every other header, a foreign nofollow or
 * nosnippet included, stays exactly as it is. The choice "inherit" (the default) adds nothing: what the site says about itself is not weakened or changed, and a site that discourages search engines
 * is not made more permissive by this class (it never sends a permissive value).
 *
 * Who owns the request: neither choice acts unless the request is a real feed of the public front end that Magnero SEO owns. That is decided by an injected closure (the last constructor
 * argument; the composition builds it from the answer of the head, HeadOutput::should_run(), which is false in the admin, before the main query exists and while another full SEO plugin owns
 * the front end, and from the guards that make a feed safe: a read request, and no REST, AJAX, cron, command line, JSON, embed, trackback, preview or robots.txt request). The HTML-page gate of
 * the other outputs (FrontGate::html_page()) is not used on purpose: it refuses feeds. The closure is asked at every use, at the moment of the entry that is decorated and at the moment the
 * header is about to be sent, together with the stored switches, so a module switched off, a choice changed or a foreign SEO owner that appeared after the callback was hooked sends nothing.
 * Without the closure (null) there is no proof of ownership and the class fails closed: no entry is decorated and no header is sent; a closure that throws or answers anything but true counts as no.
 */
final class FeedOutput {

	/**
	 * The authors seen in this request: user ID => the address of the author's page, an empty text when the page is not offered.
	 *
	 * @var array<int, string>
	 */
	private array $authors = array();

	/**
	 * Creates the output.
	 *
	 * @param SettingsStore      $store    The settings of the module.
	 * @param SettingsRepository $settings The site settings (the author policy reads them).
	 * @param Closure|null       $frontend Receives nothing and answers whether this request is a real feed of the public front end that Magnero SEO owns (see the class comment). Null means no proof of ownership: nothing is decorated and no header is sent.
	 */
	public function __construct(
		private readonly SettingsStore $store,
		private readonly SettingsRepository $settings,
		private readonly ?Closure $frontend = null,
	) {
	}

	/**
	 * Hooks what the stored choices ask for.
	 */
	public function register(): void {
		$settings = $this->store->settings();

		if ( null === $settings || ! $settings->enabled() ) {
			return;
		}

		if ( $settings->feed_content() && ( '' !== $settings->feed_before() || '' !== $settings->feed_after() ) ) {
			add_filter( 'the_content_feed', array( $this, 'content' ), 20, 2 );
			add_filter( 'the_excerpt_rss', array( $this, 'excerpt' ), 20 );
		}

		if ( FeedTemplate::ROBOTS_NOINDEX === $settings->feed_robots() ) {
			add_action( 'template_redirect', array( $this, 'send_robots' ), 1 );
		}
	}

	/**
	 * Adds the text to the full content of an entry.
	 *
	 * @param mixed $content   The content of the entry, as core made it.
	 * @param mixed $feed_type The type of the feed (not looked at).
	 */
	public function content( mixed $content, mixed $feed_type = null ): mixed {
		unset( $feed_type );

		return is_string( $content ) ? $this->decorate( $content ) : $content;
	}

	/**
	 * Adds the text to the summary of an entry, only in a feed that the site's own setting made a summary feed.
	 *
	 * @param mixed $excerpt The summary of the entry, as core made it.
	 */
	public function excerpt( mixed $excerpt ): mixed {
		return is_string( $excerpt ) && (bool) get_option( 'rss_use_excerpt' ) ? $this->decorate( $excerpt ) : $excerpt;
	}

	/**
	 * Adds the robots header to a feed response. Every condition is asked again now, at the moment the header would be sent, and not when the callback was hooked: the module must still be on, the
	 * choice must still be "noindex", the request must still be a real feed of the front end that Magnero SEO owns, and the headers must not be sent yet.
	 */
	public function send_robots(): void {
		$settings = $this->store->settings();

		if ( null === $settings || ! $settings->enabled() || FeedTemplate::ROBOTS_NOINDEX !== $settings->feed_robots() || ! $this->frontend_feed() || ! is_feed() || headers_sent() ) {
			return;
		}

		// Always the feed's own general header, added and never replacing: a header another source sent is not read or interpreted here (one that is scoped to a crawler, "googlebot: noindex",
		// says nothing about the others, and one that is general only repeats this), so every header of another source stays exactly as it is.
		header( 'X-Robots-Tag: noindex', false );
	}

	/**
	 * The text with the two pieces of HTML around it, for the entry that is being written; the text as it came when this is not an entry that may be decorated.
	 *
	 * @param string $text The content or the summary of the entry.
	 */
	private function decorate( string $text ): string {
		$settings = $this->store->settings();
		$post     = get_post();

		if ( null === $settings || ! $settings->enabled() || ! $settings->feed_content() || ! $this->frontend_feed() || ! is_feed() || is_comment_feed() || ! self::eligible( $post ) ) {
			return $text;
		}

		$values = $this->values( $post );
		$before = FeedTemplate::render( $settings->feed_before(), $values );
		$after  = FeedTemplate::render( $settings->feed_after(), $values );

		return ( '' === $before ? '' : '<p>' . $before . '</p>' ) . $text . ( '' === $after ? '' : '<p>' . $after . '</p>' );
	}

	/**
	 * Whether the injected proof says that this request is a real feed of the public front end that Magnero SEO owns. False without the closure, when it throws and when it answers anything but
	 * true: an output that cannot prove it owns the request does nothing.
	 */
	private function frontend_feed(): bool {
		if ( null === $this->frontend ) {
			return false;
		}

		try {
			return true === ( $this->frontend )();
		} catch ( Throwable ) {
			return false;
		}
	}

	/**
	 * Whether the post of an entry may be decorated: published, no password, a type that can be viewed. What the current visitor may see plays no part: a feed is public.
	 *
	 * @param mixed $post The post.
	 * @phpstan-assert-if-true WP_Post $post
	 */
	private static function eligible( mixed $post ): bool {
		return $post instanceof WP_Post
			&& 'publish' === get_post_status( $post )
			&& '' === (string) $post->post_password
			&& is_post_type_viewable( (string) $post->post_type );
	}

	/**
	 * The value of each placeholder for a post: plain text for the text ones, an address for the link ones.
	 *
	 * @param WP_Post $post The post of the entry.
	 * @return array<string, string>
	 */
	private function values( WP_Post $post ): array {
		$permalink = get_permalink( $post );

		return array(
			'title'      => Text::from_html( (string) get_the_title( $post ) ),
			'permalink'  => is_string( $permalink ) ? $permalink : '',
			'site_title' => Text::from_html( (string) get_bloginfo( 'name' ) ),
			'site_url'   => home_url( '/' ),
			'author'     => ObjectFacts::public_author_name( (int) $post->post_author ),
			'author_url' => $this->author_url( (int) $post->post_author ),
		);
	}

	/**
	 * The address of the page of an author, empty unless that page is one the site offers to search engines (the shared author policy: archives opened in the settings, a public display
	 * name that is safe to show, a public site, a published post without a password of a type the archive lists). Asked once per author per request.
	 *
	 * @param int $user_id The author.
	 */
	private function author_url( int $user_id ): string {
		if ( isset( $this->authors[ $user_id ] ) ) {
			return $this->authors[ $user_id ];
		}

		$user = $user_id > 0 ? get_userdata( $user_id ) : false;
		$url  = '';

		if ( $user instanceof WP_User ) {
			$name = ObjectFacts::public_author_name( $user_id );

			if ( AuthorEligibility::eligible( $user, $name, $this->settings->get(), (bool) get_option( 'blog_public' ), '' ) ) {
				$url = (string) ( ObjectFacts::author_url( $user ) ?? '' );
			}
		}

		$this->authors[ $user_id ] = $url;

		return $url;
	}
}
