<?php
/**
 * Builders of the page context of a stored post, term or author.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress;

use MagneroSEO\Domain\Context;
use MagneroSEO\Domain\Schema\ArticleDates;
use MagneroSEO\Domain\Settings;
use MagneroSEO\Domain\Text;
use MagneroSEO\Infrastructure\WordPress\CustomFields\Provider;
use WP_Post;
use WP_Term;
use WP_User;

/**
 * Builds the Context of a singular post, a term archive or an author archive from the objects themselves and from inputs
 * that are given explicitly (the page, its label, the URL, the post types an author archive lists), never from the main
 * query: nothing in here reads or changes a global query object, a query variable, the queried object or the global post.
 *
 * Two kinds of builder:
 *  - the full ones (singular(), term(), author()) are what the head output describes a page with. ContextFactory is the
 *    only place that knows the main query; it reads the page, the label and the URL from it and passes them in.
 *  - the policy ones (policy_post(), policy_term(), policy_author()) are for an output that has to AGREE with the head
 *    about a stored object without being that page: page one, the address of page one (see ObjectFacts), no title, summary,
 *    body or image candidates, so nothing is read that the indexing decision does not rest on. The one name a policy context
 *    carries is the public author name of an author archive: the very name that the author policy had to compute to judge
 *    the author, handed on so that an output that shows the author (the HTML sitemap) does not ask for it a second time. Decide on the
 *    result with Indexing::decide(), never with the resolver (which would also render text and look at the media library).
 *
 * Nothing in here makes a query beyond what the facts it reads need (ObjectFacts, AuthorEligibility), and nothing is kept
 * between two calls, so a change is seen by the very next call.
 */
final class ObjectContexts {

	/**
	 * Longest automatic summary (an excerpt or a term description used for {excerpt}), in characters.
	 */
	public const SUMMARY_LENGTH = 160;

	/**
	 * Content that is looked at when an excerpt has to be derived from the body, in characters.
	 */
	private const BODY_SAMPLE = 10000;

	/**
	 * The context of a singular post or page, as the head output describes it.
	 *
	 * Only when the schema module is on, for the first page of a public post on a public site, the two stored UTC dates of the
	 * post are put on the context (see ArticleDates); every other post, page and state gets none.
	 *
	 * @param WP_Post                                                      $post              The stored post (for a preview its queried title, excerpt and body are put on it by the caller).
	 * @param Settings                                                     $settings          Site wide settings.
	 * @param array{site_title: string, locale: string, site_public: bool} $common            Values every context shares: site title, locale and site visibility.
	 * @param int                                                          $page              Page of paged content, 1-based.
	 * @param string                                                       $page_text         The human label of $page, empty on page one.
	 * @param string|null                                                  $url_override      URL to use instead of the canonical one, null to derive it.
	 * @param bool                                                         $follow_main_query Whether the derived URL is the one core builds for the page being queried (with its pagination), as the head wants it; false for page one of the post whatever the request is.
	 * @param bool                                                         $page_noindex      Whether a default of an optional module (PageDefaults) makes this page noindex; the caller asks the module by the ID of the post, false for none.
	 * @param Provider|null                                                $custom            The reader of the mapped ACF fields (the one explicit dependency for them), null for none: then the context carries no custom value and no ACF function is called. It is only asked for a public post, and it reads nothing while the mapping is off or no mapping applies to the post type.
	 */
	public static function singular( WP_Post $post, Settings $settings, array $common, int $page, string $page_text, ?string $url_override, bool $follow_main_query, bool $page_noindex = false, ?Provider $custom = null ): Context {
		$visibility = ObjectFacts::facts( $post );
		$status     = $visibility['status'];

		$excerpt = '';
		$author  = '';
		$values  = array();
		$images  = array(
			'featured' => 0,
			'content'  => array(),
		);

		if ( ! $visibility['restricted'] ) {
			$excerpt = self::post_summary( $post, $settings );
			$author  = ObjectFacts::public_author_name( (int) $post->post_author );
			$images  = ContentImages::of( $post, $settings );
			$values  = null === $custom ? array() : $custom->values( $settings, (int) $post->ID, (string) $post->post_type );
		}

		// The article dates are only for the schema output: the first page of a public post on a public site, read from the
		// two stored UTC columns of the post as given (no query, no local column, no clock), and nothing for anything else.
		$dates = array(
			'published' => null,
			'modified'  => null,
		);

		if ( $settings->schema_enabled() && 'post' === $post->post_type && 1 === $page && $common['site_public'] && ! $visibility['restricted'] ) {
			$dates = ArticleDates::from_stored( $post->post_date_gmt, $post->post_modified_gmt );
		}

		// An object that an anonymous visitor may not read has no address of its own on its context, whatever the caller offers.
		$url = $visibility['access_restricted'] ? null : $url_override;

		if ( null === $url && 'publish' === $status && ! $visibility['access_restricted'] ) {
			$canonical = $follow_main_query ? wp_get_canonical_url( $post ) : ObjectFacts::post_url( $post );
			$url       = is_string( $canonical ) && '' !== $canonical ? $canonical : null;
		} elseif ( null === $url && $visibility['publication'] && ! $visibility['access_restricted'] ) {
			// A confirmed public closed topic: core's wp_get_canonical_url() answers false for it (publish only), so the same address is built here, with the pagination of the main query when asked.
			$url = $follow_main_query ? ObjectFacts::closed_canonical_url( $post ) : ObjectFacts::post_url( $post );
		}

		return new Context(
			...$common,
			type: Context::SINGULAR,
			subtype: (string) $post->post_type,
			object_id: (int) $post->ID,
			// The title of a community restricted object (a private forum's topic) is its own content: only the public site title stands in for it.
			title: $visibility['access_restricted'] ? $common['site_title'] : Text::from_html( (string) $post->post_title ),
			excerpt: $excerpt,
			author: $author,
			page: $page,
			page_text: $page_text,
			url: $url,
			status: $status,
			password_protected: $visibility['protected'],
			article: 'post' === $post->post_type,
			featured_image_id: $images['featured'],
			content_images: $images['content'],
			published_at: $dates['published'],
			modified_at: $dates['modified'],
			page_noindex: $page_noindex,
			custom: $values,
			access_restricted: $visibility['access_restricted'],
			public_status: $visibility['publication'],
		);
	}

	/**
	 * The context of a term archive, as the head output describes it.
	 *
	 * @param WP_Term                                                      $term      The stored term.
	 * @param array{site_title: string, locale: string, site_public: bool} $common    Values every context shares: site title, locale and site visibility.
	 * @param int                                                          $page      Page of the archive, 1-based.
	 * @param string                                                       $page_text The human label of $page, empty on page one.
	 * @param string|null                                                  $url       Own URL of this exact page including pagination, null when there is none.
	 */
	public static function term( WP_Term $term, array $common, int $page, string $page_text, ?string $url ): Context {
		$name = Text::from_html( (string) $term->name );

		return new Context(
			...$common,
			type: Context::TERM,
			subtype: (string) $term->taxonomy,
			object_id: (int) $term->term_id,
			title: $name,
			excerpt: Text::truncate( Text::from_html( (string) $term->description ), self::SUMMARY_LENGTH ),
			term: $name,
			page: $page,
			page_text: $page_text,
			url: $url,
		);
	}

	/**
	 * The context of an author archive, as the head output describes it.
	 *
	 * @param WP_User                                                      $user            The stored user.
	 * @param Settings                                                     $settings        Site wide settings.
	 * @param array{site_title: string, locale: string, site_public: bool} $common          Values every context shares: site title, locale and site visibility.
	 * @param int                                                          $page            Page of the archive, 1-based.
	 * @param string                                                       $page_text       The human label of $page, empty on page one.
	 * @param string|null                                                  $url             Own URL of this exact page including pagination, null when there is none.
	 * @param mixed                                                        $requested_types The "post_type" query variable of the query that shows the archive (see AuthorEligibility::types()).
	 */
	public static function author( WP_User $user, Settings $settings, array $common, int $page, string $page_text, ?string $url, mixed $requested_types ): Context {
		$name = ObjectFacts::public_author_name( (int) $user->ID );

		return new Context(
			...$common,
			type: Context::AUTHOR,
			object_id: (int) $user->ID,
			title: $name,
			author: $name,
			page: $page,
			page_text: $page_text,
			url: $url,
			author_eligible: AuthorEligibility::eligible( $user, $name, $settings, $common['site_public'], $requested_types ),
		);
	}

	/**
	 * The context of page one of a stored post, for the indexing decision only: its type, status, password, own address
	 * and the site privacy, and nothing the decision does not rest on (no title, summary, author name, body or image
	 * candidates). The address is the one of page one whatever request is running (see ObjectFacts::post_url()).
	 *
	 * @param WP_Post $post         The stored post.
	 * @param bool    $site_public  Whether the site is public.
	 * @param bool    $page_noindex Whether a default of an optional module (PageDefaults) makes this page noindex, asked by the ID of the post; false for none.
	 */
	public static function policy_post( WP_Post $post, bool $site_public, bool $page_noindex = false ): Context {
		$visibility = ObjectFacts::facts( $post );

		return new Context(
			type: Context::SINGULAR,
			subtype: (string) $post->post_type,
			object_id: (int) $post->ID,
			url: ( 'publish' === $visibility['status'] || $visibility['publication'] ) && ! $visibility['access_restricted'] ? ObjectFacts::post_url( $post ) : null,
			status: $visibility['status'],
			password_protected: $visibility['protected'],
			site_public: $site_public,
			page_noindex: $page_noindex,
			access_restricted: $visibility['access_restricted'],
			public_status: $visibility['publication'],
		);
	}

	/**
	 * The context of page one of a stored term, for the indexing decision only.
	 *
	 * @param WP_Term $term        The stored term.
	 * @param bool    $site_public Whether the site is public.
	 */
	public static function policy_term( WP_Term $term, bool $site_public ): Context {
		return new Context(
			type: Context::TERM,
			subtype: (string) $term->taxonomy,
			object_id: (int) $term->term_id,
			url: ObjectFacts::term_url( $term ),
			site_public: $site_public,
		);
	}

	/**
	 * The context of page one of the archive of a stored user, for the indexing decision only. Whether the author may be
	 * offered at all is the author archive policy's answer (AuthorEligibility): the archives must be opened in the
	 * settings (an external choice this does not change), the name must be safe, the site public and the author must own a
	 * published, password free post of a publicly viewable type that the archive lists. Without a given list that type is
	 * "post", the type of the default author archive.
	 *
	 * The last argument is for an output that has to measure the row of the candidate post before it is loaded: it is given to
	 * AuthorEligibility::eligible() as it is (see its "candidate_reader") and changes nothing else; without it the answer is the
	 * one of the default query.
	 *
	 * The "author" of the context is the public display name that this very call computed for the policy (ObjectFacts::public_author_name():
	 * never an e-mail address, empty when the name is not usable and then the author is not eligible); it is not read twice and not
	 * a second name, and it changes no decision (the indexing decision reads only the eligibility).
	 *
	 * @param WP_User       $user             The stored user.
	 * @param Settings      $settings         Site wide settings.
	 * @param bool          $site_public      Whether the site is public.
	 * @param mixed         $requested_types  The "post_type" query variable of the query that shows the archive; empty for the default archive.
	 * @param callable|null $candidate_reader Reader of the candidate post of the author policy, null for its default query.
	 */
	public static function policy_author( WP_User $user, Settings $settings, bool $site_public, mixed $requested_types = '', ?callable $candidate_reader = null ): Context {
		$name = ObjectFacts::public_author_name( (int) $user->ID );

		return new Context(
			type: Context::AUTHOR,
			object_id: (int) $user->ID,
			author: $name,
			url: ObjectFacts::author_url( $user ),
			site_public: $site_public,
			author_eligible: AuthorEligibility::eligible( $user, $name, $settings, $site_public, $requested_types, $candidate_reader ),
		);
	}

	/**
	 * Summary of a public post: its excerpt, or (when enabled) the start of its body.
	 *
	 * @param WP_Post  $post     A public post.
	 * @param Settings $settings Site wide settings.
	 */
	private static function post_summary( WP_Post $post, Settings $settings ): string {
		$summary = Text::from_html( (string) $post->post_excerpt );

		if ( '' === $summary && $settings->description_from_content() ) {
			$body    = mb_substr( (string) $post->post_content, 0, self::BODY_SAMPLE, 'UTF-8' );
			$summary = Text::from_html( strip_shortcodes( excerpt_remove_blocks( $body ) ) );
		}

		return Text::truncate( $summary, self::SUMMARY_LENGTH );
	}
}
