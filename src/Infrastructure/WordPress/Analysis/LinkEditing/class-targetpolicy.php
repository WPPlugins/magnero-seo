<?php
/**
 * Decides which posts a link may be written to.
 *
 * @package MagneroSEO
 */

declare(strict_types=1);

namespace MagneroSEO\Infrastructure\WordPress\Analysis\LinkEditing;

use Closure;
use MagneroSEO\Domain\IndexDecision;
use MagneroSEO\Domain\Indexing;
use MagneroSEO\Domain\PageDefaults;
use MagneroSEO\Infrastructure\WordPress\MetaRepository;
use MagneroSEO\Infrastructure\WordPress\ObjectContexts;
use MagneroSEO\Infrastructure\WordPress\ObjectSupport;
use MagneroSEO\Infrastructure\WordPress\SettingsRepository;
use Throwable;
use WP_Post;

/**
 * A link is only ever written to a post that a visitor and a search engine can reach and index, by the very rules the head output and the sitemaps use:
 *
 *  - the post exists, is of a supported viewable type and the current user may read it;
 *  - it is published (never a draft, pending, scheduled, private or trashed post) and has no password;
 *  - the shared indexing policy (Indexing::decide, with the editor's own value, the type default, the default of an optional module such as the pages of
 *    a shop: cart, checkout, account, and the real visibility of the site, the "blog_public" option the head output and the sitemaps read too) says it is not noindex;
 *    a site that asks search engines not to index it has no target that may be linked to, and says so (site_private) instead of calling every page noindex;
 *  - it does not declare another address as its canonical one (a link to it would point at a page that asks to be replaced by another);
 *  - no own redirect rule claims the path of its address (a link to it would be a redirect).
 *
 * No address is requested: every answer comes from stored data. The answer is a Target, or the word of the first check that failed.
 */
final class TargetPolicy {

	public const NOT_FOUND     = 'not_found';
	public const UNSUPPORTED   = 'unsupported_type';
	public const FORBIDDEN     = 'forbidden';
	public const NOT_PUBLISHED = 'not_published';
	public const PASSWORD      = 'password_protected';
	public const NOINDEX       = 'noindex';
	public const SITE_PRIVATE  = 'site_private';
	public const CANONICAL     = 'canonical_elsewhere';
	public const REDIRECTED    = 'redirected';
	public const NO_ADDRESS    = 'no_address';
	public const UNREADABLE    = 'unreadable';

	/**
	 * Creates the policy.
	 *
	 * @param ObjectSupport      $support         Supported post types.
	 * @param SettingsRepository $settings        Site settings.
	 * @param MetaRepository     $meta            Magnero SEO meta of posts.
	 * @param Closure|null       $redirect_claims Receives an absolute path and returns whether an own redirect rule claims it; null when redirects are not checked.
	 * @param PageDefaults|null  $defaults        The defaults of single pages that optional modules know (the shop's own pages); null for none.
	 *
	 * @phpstan-param (Closure(string): bool)|null $redirect_claims
	 */
	public function __construct(
		private readonly ObjectSupport $support,
		private readonly SettingsRepository $settings,
		private readonly MetaRepository $meta,
		private readonly ?Closure $redirect_claims = null,
		private readonly ?PageDefaults $defaults = null,
	) {
	}

	/**
	 * Whether own redirect rules are consulted.
	 */
	public function checks_redirects(): bool {
		return null !== $this->redirect_claims;
	}

	/**
	 * The answer for one post: a Target when a link may be written to it, otherwise the word of the first check that failed.
	 *
	 * @param int  $post_id     Post ID.
	 * @param bool $user_rights Whether the current user must also be allowed to read the post (a stored change is made by a person; the page of a visitor is not).
	 */
	public function check( int $post_id, bool $user_rights = true ): Target|string {
		$post = $post_id > 0 ? get_post( $post_id ) : null;

		if ( ! $post instanceof WP_Post ) {
			return self::NOT_FOUND;
		}

		$type = (string) $post->post_type;

		if ( ! $this->support->supports_post_type( $type ) || ! is_post_type_viewable( $type ) ) {
			return self::UNSUPPORTED;
		}

		if ( $user_rights && ! current_user_can( 'read_post', $post_id ) ) {
			return self::FORBIDDEN;
		}

		if ( 'publish' !== $post->post_status ) {
			return self::NOT_PUBLISHED;
		}

		if ( '' !== (string) $post->post_password ) {
			return self::PASSWORD;
		}

		$page = false;

		if ( null !== $this->defaults ) {
			// A default that can not be read is unknown, never "indexable": refuse before any further lookup.
			try {
				$page = $this->defaults->noindex( $post_id );
			} catch ( Throwable ) {
				return self::UNREADABLE;
			}
		}

		$decision = Indexing::decide( ObjectContexts::policy_post( $post, (bool) get_option( 'blog_public' ), $page ), $this->settings->get(), $this->meta->get( $post_id ) );

		if ( $decision->noindex ) {
			return IndexDecision::REASON_SITE_PRIVATE === $decision->reason ? self::SITE_PRIVATE : self::NOINDEX;
		}

		$own = $decision->own_url;

		if ( null === $own || '' === $own ) {
			return self::NO_ADDRESS;
		}

		if ( null !== $decision->url && rtrim( $decision->url, '/' ) !== rtrim( $own, '/' ) ) {
			return self::CANONICAL;
		}

		$path = wp_parse_url( $own, PHP_URL_PATH );

		if ( null !== $this->redirect_claims && ( $this->redirect_claims )( is_string( $path ) && '' !== $path ? $path : '/' ) ) {
			return self::REDIRECTED;
		}

		return new Target( $post_id, $own, wp_strip_all_tags( get_the_title( $post ) ) );
	}
}
